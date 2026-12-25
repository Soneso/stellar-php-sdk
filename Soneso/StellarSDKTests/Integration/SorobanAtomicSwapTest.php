<?php  declare(strict_types=1);

// Copyright 2023 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDKTests\Integration;

use PHPUnit\Framework\TestCase;
use Soneso\StellarSDK\CreateContractWithConstructorHostFunction;
use Soneso\StellarSDK\CreateContractHostFunction;
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\InvokeContractHostFunction;
use Soneso\StellarSDK\InvokeHostFunctionOperationBuilder;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\Soroban\Address;
use Soneso\StellarSDK\Soroban\Requests\SimulateTransactionRequest;
use Soneso\StellarSDK\Soroban\SorobanAuthorizationEntry;
use Soneso\StellarSDK\Soroban\Responses\SendTransactionResponse;
use Soneso\StellarSDK\Soroban\SorobanServer;
use Soneso\StellarSDK\Transaction;
use Soneso\StellarSDK\TransactionBuilder;
use Soneso\StellarSDK\UploadContractWasmHostFunction;
use Soneso\StellarSDKTests\TestUtils;
use Soneso\StellarSDK\Xdr\XdrInt128Parts;
use Soneso\StellarSDK\Xdr\XdrSCVal;
use Soneso\StellarSDK\Xdr\XdrSCValType;
use function PHPUnit\Framework\assertNotNull;

// See https://developers.stellar.org/docs/smart-contracts/example-contracts/atomic-swap
// See: https://developers.stellar.org/docs/learn/smart-contract-internals/authorization
class SorobanAtomicSwapTest extends TestCase
{

    const SWAP_CONTRACT_PATH = './../wasm/soroban_atomic_swap_contract.wasm';
    const TOKEN_CONTRACT_PATH = './../wasm/soroban_token_contract.wasm';

    const TESTNET_SERVER_URL = "https://soroban-testnet.stellar.org";
    const FUTURENET_SERVER_URL = "https://rpc-futurenet.stellar.org";

    private string $testOn = 'testnet'; // 'futurenet'
    private Network $network;
    private SorobanServer $server;

    public function setUp(): void
    {
        // Turn on error reporting
        error_reporting(E_ALL);
        if ($this->testOn === 'testnet') {
            $this->network = Network::testnet();
            $this->server = new SorobanServer(self::TESTNET_SERVER_URL);
        } elseif ($this->testOn === 'futurenet') {
            $this->network = Network::futurenet();
            $this->server = new SorobanServer(self::FUTURENET_SERVER_URL);
        }
        sleep(5);
    }

    public function testAtomicSwap() {

        $adminKeyPair = KeyPair::random();
        $adminId = $adminKeyPair->getAccountId();
        $aliceKeyPair = KeyPair::random();
        $aliceId = $aliceKeyPair->getAccountId();
        $bobKeyPair = KeyPair::random();
        $bobId = $bobKeyPair->getAccountId();

        TestUtils::fundTestAccountAndAwaitVisibility(
            $adminId,
            rpc: $this->server,
            useFuturenet: $this->testOn !== 'testnet',
        );
        TestUtils::fundTestAccountAndAwaitVisibility(
            $aliceId,
            rpc: $this->server,
            useFuturenet: $this->testOn !== 'testnet',
        );
        TestUtils::fundTestAccountAndAwaitVisibility(
            $bobId,
            rpc: $this->server,
            useFuturenet: $this->testOn !== 'testnet',
        );

        $atomicSwapContractId = $this->deployContract($this->server,self::SWAP_CONTRACT_PATH, $adminKeyPair);

        $contractInfo = $this->server->loadContractInfoForContractId($atomicSwapContractId);
        $this->assertNotNull($contractInfo);
        $this->assertTrue(count($contractInfo->specEntries) > 0);
        $this->assertTrue(count($contractInfo->metaEntries) > 0);

        $adminAddress = Address::fromAccountId($adminKeyPair->getAccountId())->toXdrSCVal();
        $tokenName = XdrSCVal::forString("TokenA");
        $tokenSymbol = XdrSCVal::forString("TokenA");
        $decimal = XdrSCVal::forU32(8);

        $tokenAContractId = $this->deployContract($this->server,self::TOKEN_CONTRACT_PATH, $adminKeyPair,
            constructorArgs: [$adminAddress, $decimal, $tokenName, $tokenSymbol]);

        $tokenName = XdrSCVal::forString("TokenB");
        $tokenSymbol = XdrSCVal::forString("TokenB");
        $tokenBContractId = $this->deployContract($this->server,self::TOKEN_CONTRACT_PATH, $adminKeyPair,
            constructorArgs: [$adminAddress, $decimal, $tokenName, $tokenSymbol]);

        $contractInfo = $this->server->loadContractInfoForContractId($tokenBContractId);
        $this->assertNotNull($contractInfo);
        $this->assertTrue(count($contractInfo->specEntries) > 0);
        $this->assertTrue(count($contractInfo->metaEntries) > 0);

        $this->mint($this->server, $adminKeyPair, $tokenAContractId, $aliceId, 10000000000000);
        $this->mint($this->server, $adminKeyPair, $tokenBContractId, $bobId, 10000000000000);

        $aliceTokenABalance = $this->balance($this->server, $adminKeyPair, $tokenAContractId, $aliceId);
        $this->assertSame("10000000000000", $aliceTokenABalance);

        $bobTokenBBalance = $this->balance($this->server, $adminKeyPair, $tokenBContractId, $bobId);
        $this->assertSame("10000000000000", $bobTokenBBalance);

        $addressAlice = Address::fromAccountId($aliceId)->toXdrSCVal();
        $addressBob = Address::fromAccountId($bobId)->toXdrSCVal();

        $amountA = XdrSCVal::forI128(new XdrInt128Parts(0,1000));
        $minBForA = XdrSCVal::forI128(new XdrInt128Parts(0,4500));

        $amountB = XdrSCVal::forI128(new XdrInt128Parts(0,5000));
        $minAForB = XdrSCVal::forI128(new XdrInt128Parts(0,950));

        $swapFunctionName = "swap";

        $invokeContract = [
            $addressAlice,
            $addressBob,
            Address::fromContractId($tokenAContractId)->toXdrSCVal(),
            Address::fromContractId($tokenBContractId)->toXdrSCVal(),
            $amountA,
            $minBForA,
            $amountB,
            $minAForB
         ];

        $invokeContractHostFunction = new InvokeContractHostFunction($atomicSwapContractId, $swapFunctionName, $invokeContract);
        $builder = new InvokeHostFunctionOperationBuilder($invokeContractHostFunction);
        $op = $builder->build();

        $source = $this->server->getAccount($adminId);
        assertNotNull($source);
        $transaction = (new TransactionBuilder($source))->addOperation($op)->build();

        $request = new SimulateTransactionRequest($transaction);
        $simulateResponse = $this->server->simulateTransaction($request);

        $transactionData = $simulateResponse->getTransactionData();

        $transaction->setSorobanTransactionData($transactionData);
        $transaction->addResourceFee($simulateResponse->minResourceFee);

        // sign auth
        $auth = $simulateResponse->getSorobanAuth();
        $this->assertNotNull($auth);

        $latestLedgerResponse = $this->server->getLatestLedger();
        $this->assertNotNull($latestLedgerResponse->sequence);
        $signers = [];
        foreach ($auth as $a) {
            if ($a instanceof SorobanAuthorizationEntry) {
                $addressCredentials = $a->credentials->getAddressCredentials();
                $this->assertNotNull($addressCredentials);
                // increase signature expiration ledger
                $addressCredentials->signatureExpirationLedger = $latestLedgerResponse->sequence + 10;
                $signerId = $addressCredentials->address->accountId;
                $this->assertNotNull($signerId);
                $signers[] = $signerId;
                // sign
                if ($signerId === $aliceId) {
                    $a->sign($aliceKeyPair, $this->network);
                } elseif ($signerId === $bobId) {
                    $a->sign($bobKeyPair, $this->network);
                } else {
                    self::fail("Unexpected auth signer: {$signerId}");
                }
            } else {
                self::fail("invalid auth");
            }
        }
        $expectedSigners = [$aliceId, $bobId];
        sort($expectedSigners);
        sort($signers);
        $this->assertSame($expectedSigners, $signers);
        $transaction->setSorobanAuth($auth);

        // sign transaction
        $transaction->sign($adminKeyPair, $this->network);

        // check transaction xdr encoding back and forth
        $transctionEnvelopeXdr = $transaction->toEnvelopeXdrBase64();
        $this->assertEquals($transctionEnvelopeXdr, Transaction::fromEnvelopeBase64XdrString($transctionEnvelopeXdr)->toEnvelopeXdrBase64());

        // send the transaction
        $sendResponse = $this->server->sendTransaction($transaction);
        $this->assertNull($sendResponse->error);
        $this->assertNotEquals(SendTransactionResponse::STATUS_ERROR, $sendResponse->status);

        $statusResponse = TestUtils::waitForSuccessfulTransaction($this->server, $sendResponse->hash);
        $this->assertNotNull($statusResponse->getResultValue());
        $result = $statusResponse->getResultValue();
        $this->assertEquals(XdrSCValType::SCV_VOID, $result->type->value);

        // The example swap contract transfers the minimum amounts (950 of Token A, 4500 of Token B).
        $this->assertSame("9999999999050", $this->balance($this->server, $adminKeyPair, $tokenAContractId, $aliceId));
        $this->assertSame("4500", $this->balance($this->server, $adminKeyPair, $tokenBContractId, $aliceId));
        $this->assertSame("950", $this->balance($this->server, $adminKeyPair, $tokenAContractId, $bobId));
        $this->assertSame("9999999995500", $this->balance($this->server, $adminKeyPair, $tokenBContractId, $bobId));
    }

    private function deployContract(SorobanServer $server, String $pathToCode, KeyPair $submitterKp, ?array $constructorArgs = null) : String {
        sleep(5);

        // upload contract wasm
        $contractCode = file_get_contents($pathToCode, false);

        $uploadContractHostFunction = new UploadContractWasmHostFunction($contractCode);
        $builder = new InvokeHostFunctionOperationBuilder($uploadContractHostFunction);
        $op = $builder->build();

        sleep(5);
        $submitterId = $submitterKp->getAccountId();
        $account = $this->server->getAccount($submitterId);
        assertNotNull($account);
        $transaction = (new TransactionBuilder($account))->addOperation($op)->build();

        // simulate first to get the transaction data and resource fee
        $request = new SimulateTransactionRequest($transaction);
        $simulateResponse = $server->simulateTransaction($request);

        // set the transaction data + fee and sign
        $transaction->setSorobanTransactionData($simulateResponse->getTransactionData());
        $transaction->addResourceFee($simulateResponse->minResourceFee);
        $transaction->sign($submitterKp, $this->network);

        // send the transaction
        $sendResponse = $server->sendTransaction($transaction);
        $this->assertNotEquals(SendTransactionResponse::STATUS_ERROR, $sendResponse->status);

        $statusResponse = TestUtils::waitForSuccessfulTransaction($server, $sendResponse->hash);
        $wasmId = $statusResponse->getWasmId();
        $this->assertNotNull($wasmId);

        // create contract
        if ($constructorArgs != null) {
            $createContractHostFunction = new CreateContractWithConstructorHostFunction(Address::fromAccountId($submitterId), $wasmId, $constructorArgs);
        } else {
            $createContractHostFunction = new CreateContractHostFunction(Address::fromAccountId($submitterId), $wasmId);
        }

        $builder = new InvokeHostFunctionOperationBuilder($createContractHostFunction);
        $op = $builder->build();

        sleep(5);
        $account = $this->server->getAccount($submitterId);
        assertNotNull($account);
        $transaction = (new TransactionBuilder($account))
            ->addOperation($op)->build();

        // simulate first to get the transaction data and resource fee
        $request = new SimulateTransactionRequest($transaction);
        $simulateResponse = $server->simulateTransaction($request);

        // set the transaction data + fee and sign
        $transaction->setSorobanTransactionData($simulateResponse->getTransactionData());
        $transaction->addResourceFee($simulateResponse->minResourceFee);
        $transaction->setSorobanAuth($simulateResponse->getSorobanAuth());
        $transaction->sign($submitterKp, $this->network);

        // send the transaction
        $sendResponse = $server->sendTransaction($transaction);
        $this->assertNotEquals(SendTransactionResponse::STATUS_ERROR, $sendResponse->status);

        $statusResponse = TestUtils::waitForSuccessfulTransaction($server, $sendResponse->hash);
        $contractId = $statusResponse->getCreatedContractId();
        $this->assertNotNull($contractId);
        return $contractId;
    }

    private function mint(SorobanServer $server, Keypair $submitterKp, String $contractId, String $toAccountId, int $amount) : void
    {
        sleep(5);

        // see https://soroban.stellar.org/docs/reference/interfaces/token-interface
        $submitterId = $submitterKp->getAccountId();

        $adminAddress = Address::fromAccountId($submitterId)->toXdrSCVal();
        $toAddress = Address::fromAccountId($toAccountId)->toXdrSCVal();
        $amountValue = XdrSCVal::forI128(new XdrInt128Parts(0,$amount));
        $functionName = "mint";

        $args = [$toAddress, $amountValue];

        $invokeContractHostFunction = new InvokeContractHostFunction($contractId, $functionName, $args);
        $builder = new InvokeHostFunctionOperationBuilder($invokeContractHostFunction);
        $op = $builder->build();

        // reload account for sequence number
        $account = $this->server->getAccount($submitterId);
        assertNotNull($account);
        $transaction = (new TransactionBuilder($account))->addOperation($op)->build();

        $request = new SimulateTransactionRequest($transaction);
        $simulateResponse = $server->simulateTransaction($request);
        // set the transaction data  + fee and sign
        $transaction->setSorobanTransactionData($simulateResponse->getTransactionData());
        $transaction->addResourceFee($simulateResponse->minResourceFee);
        $transaction->setSorobanAuth($simulateResponse->getSorobanAuth());
        $transaction->sign($submitterKp, $this->network);

        // send the transaction
        $sendResponse = $server->sendTransaction($transaction);
        $this->assertNotEquals(SendTransactionResponse::STATUS_ERROR, $sendResponse->status);

        TestUtils::waitForSuccessfulTransaction($server, $sendResponse->hash);
    }

    private function balance(SorobanServer $server, Keypair $submitterKp, String $contractId, String $accountId) : string
    {
        sleep(5);

        // see https://soroban.stellar.org/docs/reference/interfaces/token-interface
        $submitterId = $submitterKp->getAccountId();

        $address = Address::fromAccountId($accountId)->toXdrSCVal();
        $functionName = "balance";

        $args = [$address];

        $invokeContractHostFunction = new InvokeContractHostFunction($contractId, $functionName, $args);
        $builder = new InvokeHostFunctionOperationBuilder($invokeContractHostFunction);
        $op = $builder->build();

        $account = $this->server->getAccount($submitterId);
        assertNotNull($account);
        $transaction = (new TransactionBuilder($account))
            ->addOperation($op)->build();

        $request = new SimulateTransactionRequest($transaction);
        $simulateResponse = $server->simulateTransaction($request);
        // set the transaction data  + fee and sign
        $transaction->setSorobanTransactionData($simulateResponse->getTransactionData());
        $transaction->addResourceFee($simulateResponse->minResourceFee);
        $transaction->sign($submitterKp, $this->network);

        // send the transaction
        $sendResponse = $server->sendTransaction($transaction);
        $this->assertNotEquals(SendTransactionResponse::STATUS_ERROR, $sendResponse->status);

        $statusResponse = TestUtils::waitForSuccessfulTransaction($server, $sendResponse->hash);
        $resultVal = $statusResponse->getResultValue();
        $this->assertNotNull($resultVal);
        $this->assertNotNull($resultVal->getI128());
        return gmp_strval($resultVal->toBigInt());
    }

}