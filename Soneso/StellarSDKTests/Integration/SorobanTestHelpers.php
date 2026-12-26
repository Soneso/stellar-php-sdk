<?php declare(strict_types=1);

// Copyright 2026 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDKTests\Integration;

use Exception;
use GuzzleHttp\Exception\GuzzleException;
use RuntimeException;
use Soneso\StellarSDK\AbstractOperation;
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\Soroban\Address;
use Soneso\StellarSDK\Soroban\Contract\ClientOptions;
use Soneso\StellarSDK\Soroban\Contract\DeployRequest;
use Soneso\StellarSDK\Soroban\Contract\InstallRequest;
use Soneso\StellarSDK\Soroban\Contract\SorobanClient;
use Soneso\StellarSDK\Soroban\Requests\SimulateTransactionRequest;
use Soneso\StellarSDK\Soroban\Responses\GetTransactionResponse;
use Soneso\StellarSDK\Soroban\Responses\SendTransactionResponse;
use Soneso\StellarSDK\Soroban\Responses\SimulateTransactionResponse;
use Soneso\StellarSDK\Soroban\SorobanServer;
use Soneso\StellarSDK\Transaction;
use Soneso\StellarSDK\TransactionBuilder;
use Soneso\StellarSDK\Xdr\XdrContractDataDurability;
use Soneso\StellarSDK\Xdr\XdrLedgerKey;
use Soneso\StellarSDK\Xdr\XdrSCVal;
use Soneso\StellarSDKTests\TestUtils;

/**
 * Deploys contracts and sends Soroban operations on testnet.
 *
 * A test class that calls buildTransaction(), simulateRequest(), signAndSendPrepared() or a method
 * built on them provides the properties `SorobanServer $server` and `Network $network`.
 */
trait SorobanTestHelpers
{
    private static string $testnetRpcUrl = 'https://soroban-testnet.stellar.org';

    /**
     * @param SorobanServer $server RPC that must serve the account
     * @return KeyPair Key pair of a new account that the RPC serves
     */
    private static function fundedKeyPair(SorobanServer $server): KeyPair
    {
        $keyPair = KeyPair::random();
        TestUtils::fundTestAccountAndAwaitVisibility($keyPair->getAccountId(), rpc: $server);
        return $keyPair;
    }

    /**
     * Installs a test contract on testnet, deploys an instance of it and waits until the RPC serves it.
     *
     * @param string $wasmFile File name in StellarSDKTests/wasm
     * @param KeyPair $source Funded account that signs and pays for both transactions
     * @param array<XdrSCVal> $constructorArgs Arguments of the contract's `__constructor`
     * @return SorobanClient Client of the new instance with $source as source account
     * @throws Exception When the installation or the deployment fails
     * @throws GuzzleException On transport failure
     */
    private static function deployContract(string $wasmFile, KeyPair $source, array $constructorArgs = []): SorobanClient
    {
        $wasmPath = __DIR__ . '/../wasm/' . $wasmFile;
        self::assertFileExists($wasmPath);
        $network = Network::testnet();
        $server = new SorobanServer(self::$testnetRpcUrl);

        $wasmHash = SorobanClient::install(new InstallRequest(
            wasmBytes: file_get_contents($wasmPath),
            rpcUrl: self::$testnetRpcUrl,
            network: $network,
            sourceAccountKeyPair: $source,
        ));
        self::awaitLedgerEntry($server, XdrLedgerKey::forContractCode(hex2bin($wasmHash)));

        $client = SorobanClient::deploy(new DeployRequest(
            rpcUrl: self::$testnetRpcUrl,
            network: $network,
            sourceAccountKeyPair: $source,
            wasmHash: $wasmHash,
            constructorArgs: $constructorArgs,
        ));
        self::awaitLedgerEntry($server, XdrLedgerKey::forContractData(
            Address::fromContractId($client->getContractId())->toXdr(),
            XdrSCVal::forLedgerKeyContractInstance(),
            XdrContractDataDurability::PERSISTENT(),
        ));
        return $client;
    }

    /**
     * Deploys a token contract with 8 decimals.
     *
     * @param string $name Name and symbol of the token
     * @param KeyPair $admin Funded account that deploys the token and may mint it
     * @return SorobanClient Client of the token with $admin as source account
     * @throws Exception When the installation or the deployment fails
     * @throws GuzzleException On transport failure
     */
    private static function deployToken(string $name, KeyPair $admin): SorobanClient
    {
        $decimals = 8;
        return self::deployContract('soroban_token_contract.wasm', $admin, [
            Address::fromAccountId($admin->getAccountId())->toXdrSCVal(),
            XdrSCVal::forU32($decimals),
            XdrSCVal::forString($name),
            XdrSCVal::forString($name),
        ]);
    }

    /**
     * Opens a deployed contract with a client that uses the given RPC server.
     *
     * @param string $contractId Contract on testnet
     * @param KeyPair $source Funded account that signs and pays for the transactions of the client
     * @param SorobanServer $server RPC server for every request of the client
     * @return SorobanClient Client of the contract
     * @throws Exception When the contract cannot be loaded
     * @throws GuzzleException On transport failure
     */
    private static function openClient(string $contractId, KeyPair $source, SorobanServer $server): SorobanClient
    {
        return SorobanClient::forClientOptions(new ClientOptions(
            sourceAccountKeyPair: $source,
            contractId: $contractId,
            network: Network::testnet(),
            rpcUrl: self::$testnetRpcUrl,
            server: $server,
        ));
    }

    /**
     * Mints tokens and waits until the RPC serves the new balance.
     *
     * @param SorobanServer $server RPC that must serve the new balance
     * @param SorobanClient $token Client of a token with its admin as source account
     * @param string $holderId Account (G...) or contract (C...) that receives the tokens
     * @param string $amount Amount in the smallest unit of the token
     * @throws Exception When the transaction cannot be built, signed or sent
     * @throws GuzzleException On transport failure
     */
    private static function mint(SorobanServer $server, SorobanClient $token, string $holderId, string $amount): void
    {
        $args = $token->getContractSpec()->funcArgsToXdrSCValues("mint", ["to" => $holderId, "amount" => $amount]);
        self::awaitSuccess($server, $token->buildInvokeMethodTx(name: "mint", args: $args)->signAndSend());
    }

    /**
     * @param SorobanClient $token Client of the token
     * @param string $holderId Account (G...) or contract (C...) that holds the tokens
     * @return string Balance in the smallest unit of the token
     * @throws Exception When the simulation of the call fails
     * @throws GuzzleException On transport failure
     */
    private static function tokenBalance(SorobanClient $token, string $holderId): string
    {
        $args = $token->getContractSpec()->funcArgsToXdrSCValues("balance", ["id" => $holderId]);
        return gmp_strval($token->invokeMethod(name: "balance", args: $args)->toBigInt());
    }

    /**
     * Sends a host function operation and waits until the RPC serves the ledger of the transaction.
     *
     * @param AbstractOperation $operation Operation that invokes a host function
     * @param KeyPair $source Funded account that signs and pays
     * @return GetTransactionResponse The successful transaction
     * @throws GuzzleException On transport failure
     */
    private function simulateAndSend(AbstractOperation $operation, KeyPair $source): GetTransactionResponse
    {
        $transaction = $this->buildTransaction($operation, $source);
        return $this->signAndSend($transaction, $this->simulateHostFunction($transaction), $source);
    }

    /**
     * @param AbstractOperation $operation Only operation of the transaction
     * @param KeyPair $source Funded source account
     * @return Transaction Unsigned transaction with the sequence number the RPC reports
     * @throws GuzzleException On transport failure
     */
    private function buildTransaction(AbstractOperation $operation, KeyPair $source): Transaction
    {
        $account = $this->server->getAccount($source->getAccountId());
        $this->assertNotNull($account);
        return (new TransactionBuilder($account))->addOperation($operation)->build();
    }

    /**
     * Simulates a transaction that invokes a host function. Only such a simulation has a result.
     *
     * @param Transaction $transaction Transaction with a host function operation
     * @return SimulateTransactionResponse Successful simulation with one result
     * @throws GuzzleException On transport failure
     */
    private function simulateHostFunction(Transaction $transaction): SimulateTransactionResponse
    {
        $simulation = $this->simulate($transaction);
        $this->assertSame(1, $simulation->results?->count());
        return $simulation;
    }

    /**
     * @param Transaction $transaction Transaction with one Soroban operation
     * @return SimulateTransactionResponse Successful simulation with transaction data and resource fee
     * @throws GuzzleException On transport failure
     */
    private function simulate(Transaction $transaction): SimulateTransactionResponse
    {
        return $this->simulateRequest(new SimulateTransactionRequest($transaction));
    }

    /**
     * @param SimulateTransactionRequest $request Simulation of a transaction with one Soroban operation
     * @return SimulateTransactionResponse Successful simulation with transaction data and resource fee
     * @throws GuzzleException On transport failure
     */
    private function simulateRequest(SimulateTransactionRequest $request): SimulateTransactionResponse
    {
        $simulation = $this->server->simulateTransaction($request);
        $this->assertNull($simulation->error, $simulation->error->message ?? '');
        $this->assertNull($simulation->resultError);
        $this->assertGreaterThan(0, $simulation->latestLedger);
        $this->assertNotNull($simulation->getFootprint());
        $this->assertGreaterThan(0, $simulation->minResourceFee);
        return $simulation;
    }

    /**
     * Applies a simulation to its transaction, sends it and waits until the RPC serves its ledger.
     *
     * @param Transaction $transaction Unsigned transaction
     * @param SimulateTransactionResponse $simulation Simulation of this transaction
     * @param KeyPair $source Source account of the transaction
     * @return GetTransactionResponse The successful transaction
     * @throws GuzzleException On transport failure
     * @throws RuntimeException When the RPC does not serve the ledger of the transaction in time
     */
    private function signAndSend(
        Transaction $transaction,
        SimulateTransactionResponse $simulation,
        KeyPair $source,
    ): GetTransactionResponse {
        $transaction->setSorobanTransactionData($simulation->transactionData);
        $transaction->setSorobanAuth($simulation->getSorobanAuth());
        $transaction->addResourceFee($simulation->minResourceFee);
        return $this->signAndSendPrepared($transaction, $source);
    }

    /**
     * Sends a transaction that lacks only the signature of its source account, and waits until the RPC
     * serves its ledger.
     *
     * @param Transaction $transaction Unsigned transaction
     * @param KeyPair $source Source account of the transaction
     * @return GetTransactionResponse The successful transaction
     * @throws GuzzleException On transport failure
     * @throws RuntimeException When the RPC does not serve the ledger of the transaction in time
     */
    private function signAndSendPrepared(Transaction $transaction, KeyPair $source): GetTransactionResponse
    {
        $transaction->sign($source, $this->network);
        $envelopeXdr = $transaction->toEnvelopeXdrBase64();
        $this->assertSame(
            $envelopeXdr,
            Transaction::fromEnvelopeBase64XdrString($envelopeXdr)->toEnvelopeXdrBase64(),
        );

        $sendResponse = $this->server->sendTransaction($transaction);
        $this->assertNull($sendResponse->error, $sendResponse->error->message ?? '');
        $this->assertSame(
            SendTransactionResponse::STATUS_PENDING,
            $sendResponse->status,
            "Error result XDR: {$sendResponse->errorResultXdr}",
        );
        $this->assertSame(bin2hex($transaction->hash($this->network)), $sendResponse->hash);

        $response = TestUtils::waitForSuccessfulTransaction($this->server, $sendResponse->hash);
        $this->assertSame($sendResponse->hash, $response->txHash);
        $this->assertSame($envelopeXdr, $response->envelopeXdr);
        self::awaitRpcLedger($this->server, self::ledgerOf($response));
        return $response;
    }

    private static function ledgerOf(GetTransactionResponse $response): int
    {
        $ledger = $response->getLedger();
        self::assertNotNull($ledger);
        return $ledger;
    }

    /**
     * Checks that a transaction succeeded and waits until the RPC serves its ledger. This is for the
     * contract client, which returns the response of a failed transaction as well.
     */
    private static function awaitSuccess(SorobanServer $server, GetTransactionResponse $response): void
    {
        self::assertSame(
            GetTransactionResponse::STATUS_SUCCESS,
            $response->status,
            "Result XDR: {$response->resultXdr}",
        );
        self::awaitRpcLedger($server, self::ledgerOf($response));
    }

    /**
     * Waits until the RPC serves the ledger that last wrote the given entry. This is for SDK calls
     * that send a transaction without returning its ledger.
     */
    private static function awaitLedgerEntry(SorobanServer $server, XdrLedgerKey $key, int $timeoutSeconds = 60): void
    {
        $base64Key = $key->toBase64Xdr();
        $start = microtime(true);
        while (true) {
            $entry = $server->getLedgerEntries([$base64Key])->entries[0] ?? null;
            if ($entry !== null) {
                self::awaitRpcLedger($server, $entry->lastModifiedLedgerSeq);
                return;
            }
            if (microtime(true) - $start >= $timeoutSeconds) {
                throw new RuntimeException("The RPC did not serve ledger entry {$base64Key} within {$timeoutSeconds} s");
            }
            sleep(1);
        }
    }

    /**
     * Waits until the RPC serves the given ledger in consecutive rounds, so that the next read
     * or account lookup sees the state a transaction of that ledger wrote.
     */
    private static function awaitRpcLedger(SorobanServer $server, int $ledger, int $timeoutSeconds = 60): void
    {
        $streak = 0;
        $start = microtime(true);
        while (true) {
            $latest = $server->getLatestLedger()->sequence;
            $streak = ($latest !== null && $latest >= $ledger) ? $streak + 1 : 0;
            if ($streak >= 3) {
                return;
            }
            if (microtime(true) - $start >= $timeoutSeconds) {
                throw new RuntimeException("The RPC did not serve ledger {$ledger} within {$timeoutSeconds} s");
            }
            sleep(1);
        }
    }
}
