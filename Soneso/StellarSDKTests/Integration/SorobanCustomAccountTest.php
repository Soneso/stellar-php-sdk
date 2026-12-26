<?php  declare(strict_types=1);

// Copyright 2023 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDKTests\Integration;

use Exception;
use GuzzleHttp\Exception\GuzzleException;
use PHPUnit\Framework\TestCase;
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\SetOptionsOperationBuilder;
use Soneso\StellarSDK\Signer;
use Soneso\StellarSDK\Soroban\AccountEd25519Signature;
use Soneso\StellarSDK\Soroban\Contract\AssembledTransaction;
use Soneso\StellarSDK\Soroban\Contract\SorobanClient;
use Soneso\StellarSDK\Soroban\Exceptions\SorobanSimulationException;
use Soneso\StellarSDK\Soroban\Responses\ContractErrorProvenance;
use Soneso\StellarSDK\Soroban\SorobanAuthorizationEntry;
use Soneso\StellarSDK\Soroban\SorobanServer;
use Soneso\StellarSDK\Xdr\XdrSCVal;

/**
 * Sends tokens from a smart wallet, and from an account with two signers, with the contract client on
 * testnet. The source account of every transfer is a third party that owns none of the tokens.
 *
 * Alice and Bob own the wallet. One of them alone can transfer up to the limit, both together any amount.
 *
 * @see https://github.com/Soneso/as-soroban-examples/tree/main/custom_account
 */
class SorobanCustomAccountTest extends TestCase
{
    use SorobanTestHelpers;

    private const MINTED_AMOUNT = "10000000000000";
    private const SINGLE_SIGNER_LIMIT = 100;
    private const AMOUNT_ABOVE_LIMIT = self::SINGLE_SIGNER_LIMIT + 1;

    private static KeyPair $source;
    private static KeyPair $alice;
    private static KeyPair $bob;
    private static string $walletId;
    private static string $tokenId;

    private Network $network;
    private SendCountingServer $server;
    private SorobanClient $token;

    /**
     * @throws Exception
     * @throws GuzzleException
     */
    public static function setUpBeforeClass(): void
    {
        $server = new SorobanServer(self::$testnetRpcUrl);
        self::$source = self::fundedKeyPair($server);
        self::$alice = KeyPair::random();
        self::$bob = KeyPair::random();

        $wallet = self::deployContract('soroban_custom_account.wasm', self::$source);
        self::$walletId = $wallet->getContractId();
        $contractInfo = $server->loadContractInfoForContractId(self::$walletId);
        self::assertNotEmpty($contractInfo?->specEntries);
        self::assertNotEmpty($contractInfo->metaEntries);

        $token = self::deployToken("TokenA", self::$source);
        self::$tokenId = $token->getContractId();
        self::mint($server, $token, self::$walletId, self::MINTED_AMOUNT);
        self::assertSame(self::MINTED_AMOUNT, self::tokenBalance($token, self::$walletId));

        $walletSpec = $wallet->getContractSpec();
        $args = $walletSpec->funcArgsToXdrSCValues("init", [
            "owners" => [self::$bob->getPublicKey(), self::$alice->getPublicKey()],
        ]);
        self::awaitSuccess($server, $wallet->buildInvokeMethodTx(name: "init", args: $args)->signAndSend());

        $args = $walletSpec->funcArgsToXdrSCValues("add_limit", [
            "token" => self::$tokenId,
            "limit" => self::SINGLE_SIGNER_LIMIT,
        ]);
        $tx = $wallet->buildInvokeMethodTx(name: "add_limit", args: $args);
        $tx->signAuthEntriesFor(self::$walletId, self::$alice);
        $tx->signAuthEntriesFor(self::$walletId, self::$bob);
        self::awaitSuccess($server, $tx->signAndSend());
    }

    /**
     * @throws Exception
     * @throws GuzzleException
     */
    public function setUp(): void
    {
        $this->network = Network::testnet();
        $this->server = new SendCountingServer(self::$testnetRpcUrl);
        $this->token = self::openClient(self::$tokenId, self::$source, $this->server);
    }

    /**
     * @throws Exception
     * @throws GuzzleException
     */
    public function testTransferWithOneAndTwoSigners(): void
    {
        $recipientId = KeyPair::random()->getAccountId();
        [$walletBalance, $recipientBalance] = $this->balances(self::$walletId, $recipientId);

        $amount = 10;
        $tx = $this->buildTransfer($this->token, self::$walletId, $recipientId, $amount);
        $tx->signAuthEntriesFor(self::$walletId, self::$alice);
        self::awaitSuccess($this->server, $tx->signAndSend());
        $this->assertSame(1, $this->server->sentTransactions);
        $walletBalance -= $amount;
        $recipientBalance += $amount;
        $this->assertSame([$walletBalance, $recipientBalance], $this->balances(self::$walletId, $recipientId));

        $tx = $this->buildTransfer($this->token, self::$walletId, $recipientId, self::AMOUNT_ABOVE_LIMIT);
        $tx->signAuthEntriesFor(self::$walletId, self::$alice);
        try {
            $tx->signAndSend();
            self::fail("The wallet accepted one signature for an amount above the limit");
        } catch (SorobanSimulationException $e) {
            $notEnoughSigners = 3;
            $contractError = $e->getReportedContractError();
            $this->assertSame($notEnoughSigners, $contractError?->getCode());
            $this->assertSame(ContractErrorProvenance::DIAGNOSTIC_EVENTS, $contractError->getProvenance());
            $this->assertSame(self::$walletId, $contractError->getContractId());
        }
        $this->assertNull($tx->simulationResponse->error);
        $this->assertStringStartsWith(
            'HostError: Error(Auth, InvalidAction)',
            $tx->simulationResponse->resultError,
        );
        $this->assertSame(1, $this->server->sentTransactions);
        $this->assertSame([$walletBalance, $recipientBalance], $this->balances(self::$walletId, $recipientId));

        $tx->signAuthEntriesFor(self::$walletId, self::$bob);
        self::awaitSuccess($this->server, $tx->signAndSend());
        $this->assertSame(2, $this->server->sentTransactions);
        $walletBalance -= self::AMOUNT_ABOVE_LIMIT;
        $recipientBalance += self::AMOUNT_ABOVE_LIMIT;
        $this->assertSame([$walletBalance, $recipientBalance], $this->balances(self::$walletId, $recipientId));
    }

    /**
     * The network refuses the signatures of an account unless they are sorted by raw public key. The
     * wallet contract accepts any order.
     *
     * @throws Exception
     * @throws GuzzleException
     */
    public function testTransferFromAccountWithTwoSigners(): void
    {
        $account = self::fundedKeyPair($this->server);
        $accountId = $account->getAccountId();
        $secondSigner = KeyPair::random();
        $signerWeight = 1;
        $setOptions = (new SetOptionsOperationBuilder())
            ->setMasterKeyWeight($signerWeight)
            ->setSigner(Signer::ed25519PublicKey($secondSigner), $signerWeight)
            ->setMediumThreshold(2 * $signerWeight)
            ->build();
        $this->signAndSendPrepared($this->buildTransaction($setOptions, $account), $account);
        self::mint($this->server, $this->token, $accountId, self::MINTED_AMOUNT);

        $recipientId = KeyPair::random()->getAccountId();
        [$accountBalance, $recipientBalance] = $this->balances($accountId, $recipientId);

        $amount = 10;
        $tx = $this->buildTransfer($this->token, $accountId, $recipientId, $amount);
        $signers = [$account, $secondSigner];
        usort($signers, static fn(KeyPair $a, KeyPair $b): int => strcmp($b->getPublicKey(), $a->getPublicKey()));
        foreach ($signers as $signer) {
            $tx->signAuthEntriesFor($accountId, $signer);
        }
        self::awaitSuccess($this->server, $tx->signAndSend());
        $this->assertSame(
            [$accountBalance - $amount, $recipientBalance + $amount],
            $this->balances($accountId, $recipientId),
        );
    }

    /**
     * @throws Exception
     * @throws GuzzleException
     */
    public function testSignatureInALaterRequest(): void
    {
        $recipientId = KeyPair::random()->getAccountId();
        [$walletBalance, $recipientBalance] = $this->balances(self::$walletId, $recipientId);

        $stored = $this->prepareTransferForLaterSignature($recipientId);
        $signature = XdrSCVal::forVec(array_map(
            static fn(KeyPair $signer): XdrSCVal => (new AccountEd25519Signature(
                $signer->getPublicKey(),
                $signer->sign(hex2bin($stored['payload'])),
            ))->toXdrSCVal(),
            [self::$alice, self::$bob],
        ));

        $token = self::openClient(self::$tokenId, self::$source, $this->server);
        $tx = $this->buildTransfer($token, self::$walletId, $recipientId, self::AMOUNT_ABOVE_LIMIT);
        // The payload covers the nonce of the stored entry; the new simulation recorded another one.
        $tx->tx->setSorobanAuth([SorobanAuthorizationEntry::fromBase64Xdr($stored['entry'])]);
        $payloadToSign = null;
        $tx->signAuthEntriesFor(
            self::$walletId,
            static function (string $payload) use (&$payloadToSign, $signature): XdrSCVal {
                $payloadToSign = bin2hex($payload);
                return $signature;
            },
            $stored['validUntilLedger'],
        );
        $this->assertSame($stored['payload'], $payloadToSign);
        self::awaitSuccess($this->server, $tx->signAndSend());
        $this->assertSame(
            [$walletBalance - self::AMOUNT_ABOVE_LIMIT, $recipientBalance + self::AMOUNT_ABOVE_LIMIT],
            $this->balances(self::$walletId, $recipientId),
        );
    }

    /**
     * Builds a transfer from the wallet above the limit and returns what an app keeps until the owners
     * have signed.
     *
     * @param string $recipientId Account that receives the tokens
     * @return array{entry: string, payload: string, validUntilLedger: int} The unsigned authorization entry
     * as base64 XDR, the bytes to sign in hexadecimal form and the last ledger of the signature
     * @throws Exception
     * @throws GuzzleException
     */
    private function prepareTransferForLaterSignature(string $recipientId): array
    {
        $ledgersPerHour = 720;
        $tx = $this->buildTransfer($this->token, self::$walletId, $recipientId, self::AMOUNT_ABOVE_LIMIT);
        $validUntilLedger = $tx->simulationResponse->latestLedger + $ledgersPerHour;
        $payloadToSign = '';
        $tx->signAuthEntriesFor(
            self::$walletId,
            static function (string $payload) use (&$payloadToSign): XdrSCVal {
                $payloadToSign = bin2hex($payload);
                return XdrSCVal::forVoid();
            },
            $validUntilLedger,
        );
        return [
            'entry' => $tx->tx->getOperations()[0]->auth[0]->toBase64Xdr(),
            'payload' => $payloadToSign,
            'validUntilLedger' => $validUntilLedger,
        ];
    }

    /**
     * @param SorobanClient $token Client of the token
     * @param string $fromId Account (G...) or contract (C...) that sends the tokens
     * @param string $toId Account that receives them
     * @param int $amount Amount in the smallest unit of the token
     * @return AssembledTransaction Simulated transfer without signatures
     * @throws Exception
     * @throws GuzzleException
     */
    private function buildTransfer(SorobanClient $token, string $fromId, string $toId, int $amount): AssembledTransaction
    {
        $args = $token->getContractSpec()->funcArgsToXdrSCValues("transfer", [
            "from" => $fromId,
            "to_muxed" => $toId,
            "amount" => $amount,
        ]);
        return $token->buildInvokeMethodTx(name: "transfer", args: $args);
    }

    /**
     * @return array{int, int} Token balances of the sender and the recipient
     * @throws Exception
     * @throws GuzzleException
     */
    private function balances(string $senderId, string $recipientId): array
    {
        return [(int)self::tokenBalance($this->token, $senderId), (int)self::tokenBalance($this->token, $recipientId)];
    }
}
