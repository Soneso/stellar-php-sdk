<?php  declare(strict_types=1);

// Copyright 2023 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDKTests\Integration;

use GuzzleHttp\Exception\GuzzleException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\InvokeContractHostFunction;
use Soneso\StellarSDK\InvokeHostFunctionOperationBuilder;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\Soroban\Address;
use Soneso\StellarSDK\Soroban\Requests\SimulateTransactionRequest;
use Soneso\StellarSDK\Soroban\SorobanAuthorizationEntry;
use Soneso\StellarSDK\Soroban\SorobanDelegateDescriptor;
use Soneso\StellarSDK\Soroban\SorobanServer;
use Soneso\StellarSDK\Transaction;
use Soneso\StellarSDK\Xdr\XdrSCVal;
use Soneso\StellarSDK\Xdr\XdrSCValType;
use Soneso\StellarSDK\Xdr\XdrSorobanCredentialsType;

/**
 * Signs authorization entries between the simulation and the sending of a transaction on testnet.
 *
 * @see https://developers.stellar.org/docs/learn/smart-contract-internals/authorization
 * @see https://developers.stellar.org/docs/smart-contracts/example-contracts/auth
 */
class SorobanAuthTest extends TestCase
{
    use SorobanTestHelpers;

    private const TESTNET_SERVER_URL = "https://soroban-testnet.stellar.org";

    /** The contract returns the sum per user, so a new user gets this value back. */
    private const INCREMENT_VALUE = 4;

    /** Ledgers from the simulation until a signature expires. */
    private const SIGNATURE_LIFETIME = 100;

    private static KeyPair $submitter;
    private static string $authContractId;

    private Network $network;
    private SorobanServer $server;

    public static function setUpBeforeClass(): void
    {
        self::$submitter = self::fundedKeyPair(new SorobanServer(self::TESTNET_SERVER_URL));
        self::$authContractId = self::deployContract('soroban_auth_contract.wasm', self::$submitter)->getContractId();
    }

    public function setUp(): void
    {
        error_reporting(E_ALL);
        $this->network = Network::testnet();
        $this->server = new SorobanServer(self::TESTNET_SERVER_URL);
    }

    /**
     * @return array<string, array{int, array<string, bool>}> Expected credential type and the options of
     * the simulation request that ask for it
     */
    public static function credentialTypeProvider(): array
    {
        return [
            'ADDRESS_V2' => [XdrSorobanCredentialsType::SOROBAN_CREDENTIALS_ADDRESS_V2, []],
            'ADDRESS' => [XdrSorobanCredentialsType::SOROBAN_CREDENTIALS_ADDRESS, ['useUpgradedAuth' => false]],
        ];
    }

    /**
     * @param int $credentialType Credential type the simulation returns
     * @param array<string, bool> $requestOptions Named arguments of the simulation request
     * @throws GuzzleException On transport failure
     */
    #[DataProvider('credentialTypeProvider')]
    public function testSignAuthEntry(int $credentialType, array $requestOptions): void
    {
        $user = self::fundedKeyPair($this->server);
        $transaction = $this->incrementTransaction(Address::fromAccountId($user->getAccountId()));
        $simulation = $this->simulateRequest(new SimulateTransactionRequest($transaction, ...$requestOptions));

        $auth = $simulation->getSorobanAuth();
        $this->assertCount(1, $auth);
        $credentials = $auth[0]->credentials;
        $this->assertSame($credentialType, $credentials->credentialType);
        $this->assertSame($user->getAccountId(), $credentials->addressCredentials->address->toStrKey());

        $expirationLedger = $simulation->latestLedger + self::SIGNATURE_LIFETIME;
        $auth[0]->sign($user, $this->network, signatureExpirationLedger: $expirationLedger);
        $signedCredentials = $auth[0]->credentials;
        $this->assertSame($credentialType, $signedCredentials->credentialType);
        $this->assertSame($expirationLedger, $signedCredentials->addressCredentials->signatureExpirationLedger);
        $this->assertCount(1, $signedCredentials->addressCredentials->signature->getVec());

        $transaction->setSorobanTransactionData($simulation->transactionData);
        $transaction->addResourceFee($simulation->minResourceFee);
        $transaction->setSorobanAuth($auth);
        $response = $this->signAndSendPrepared($transaction, self::$submitter);
        $this->assertSame(self::INCREMENT_VALUE, $response->getResultValue()?->u32);
    }

    /**
     * The `__check_auth` of the modular account verifies no signature of its own. It accepts a call that
     * one of the signers from its constructor authorizes as delegate.
     *
     * @throws GuzzleException On transport failure
     */
    public function testDelegatedAuthorization(): void
    {
        $delegate = self::fundedKeyPair($this->server);
        $delegateId = $delegate->getAccountId();
        $accountId = self::deployContract('soroban_modular_account_contract.wasm', self::$submitter, [
            XdrSCVal::forVec([Address::fromAccountId($delegateId)->toXdrSCVal()]),
        ])->getContractId();

        $transaction = $this->incrementTransaction(Address::fromContractId($accountId));
        $feeBeforeSimulation = $transaction->getFee();
        $simulation = $this->simulateHostFunction($transaction);
        $simulatedAuth = $simulation->getSorobanAuth();
        $this->assertCount(1, $simulatedAuth);
        $simulatedCredentials = $simulatedAuth[0]->credentials->addressCredentials;
        $this->assertSame($accountId, $simulatedCredentials->address->toStrKey());

        $expirationLedger = $simulation->latestLedger + self::SIGNATURE_LIFETIME;
        $entry = SorobanAuthorizationEntry::withDelegates(
            $simulatedAuth[0],
            $expirationLedger,
            [new SorobanDelegateDescriptor($delegateId)],
        );
        $entry->sign($delegate, $this->network, forAddress: $delegateId);

        $this->assertSame(
            XdrSorobanCredentialsType::SOROBAN_CREDENTIALS_ADDRESS_WITH_DELEGATES,
            $entry->credentials->credentialType,
        );
        $accountCredentials = $entry->credentials->addressWithDelegates->addressCredentials;
        $this->assertSame($simulatedCredentials->nonce, $accountCredentials->nonce);
        $this->assertSame($expirationLedger, $accountCredentials->signatureExpirationLedger);
        $this->assertSame(XdrSCValType::SCV_VOID, $accountCredentials->signature->type->value);
        $delegateNodes = $entry->credentials->addressWithDelegates->delegates;
        $this->assertCount(1, $delegateNodes);
        $this->assertSame($delegateId, $delegateNodes[0]->address->toStrKey());
        $this->assertCount(1, $delegateNodes[0]->signature->getVec());

        // Only the enforcing simulation runs __check_auth, so only its footprint and resources cover
        // what the account and its delegate read.
        $transaction->setSorobanAuth([$entry]);
        $enforcedSimulation = $this->simulateRequest(
            new SimulateTransactionRequest($transaction, authMode: 'enforce'),
        );
        $transaction->setSorobanTransactionData($enforcedSimulation->transactionData);
        $transaction->addResourceFee($enforcedSimulation->minResourceFee);
        $this->assertSame($feeBeforeSimulation + $enforcedSimulation->minResourceFee, $transaction->getFee());

        $response = $this->signAndSendPrepared($transaction, self::$submitter);
        $this->assertSame(self::INCREMENT_VALUE, $response->getResultValue()?->u32);
    }

    /**
     * @param Address $user Address whose counter grows and whose authorization the contract requires
     * @return Transaction Unsigned transaction of the submitter
     * @throws GuzzleException On transport failure
     */
    private function incrementTransaction(Address $user): Transaction
    {
        $arguments = [$user->toXdrSCVal(), XdrSCVal::forU32(self::INCREMENT_VALUE)];
        $increment = new InvokeContractHostFunction(self::$authContractId, 'increment', $arguments);
        return $this->buildTransaction((new InvokeHostFunctionOperationBuilder($increment))->build(), self::$submitter);
    }
}
