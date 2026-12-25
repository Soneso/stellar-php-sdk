<?php  declare(strict_types=1);

// Copyright 2023 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDKTests\Integration;

use Exception;
use GuzzleHttp\Exception\GuzzleException;
use PHPUnit\Framework\TestCase;
use Soneso\StellarSDK\AssetTypeCreditAlphanum4;
use Soneso\StellarSDK\AssetTypeCreditAlphanum12;
use Soneso\StellarSDK\ExtendFootprintTTLOperationBuilder;
use Soneso\StellarSDK\ChangeTrustOperationBuilder;
use Soneso\StellarSDK\CreateContractHostFunction;
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\Crypto\StrKey;
use Soneso\StellarSDK\DeploySACWithAssetHostFunction;
use Soneso\StellarSDK\InvokeContractHostFunction;
use Soneso\StellarSDK\InvokeHostFunctionOperationBuilder;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\PaymentOperationBuilder;
use Soneso\StellarSDK\Responses\Operations\InvokeHostFunctionOperationResponse;
use Soneso\StellarSDK\RestoreFootprintOperationBuilder;
use Soneso\StellarSDK\Soroban\Address;
use Soneso\StellarSDK\Soroban\Requests\GetLedgersRequest;
use Soneso\StellarSDK\Soroban\Requests\GetTransactionsRequest;
use Soneso\StellarSDK\Soroban\Requests\PaginationOptions;
use Soneso\StellarSDK\Soroban\Requests\SimulateTransactionRequest;
use Soneso\StellarSDK\Soroban\Requests\TopicFilter;
use Soneso\StellarSDK\Soroban\Requests\TopicFilters;
use Soneso\StellarSDK\Soroban\Responses\GetHealthResponse;
use Soneso\StellarSDK\Soroban\Requests\EventFilter;
use Soneso\StellarSDK\Soroban\Requests\EventFilters;
use Soneso\StellarSDK\Soroban\Requests\GetEventsRequest;
use Soneso\StellarSDK\Soroban\Responses\SendTransactionResponse;
use Soneso\StellarSDK\Soroban\SorobanServer;
use Soneso\StellarSDK\StellarSDK;
use Soneso\StellarSDK\Transaction;
use Soneso\StellarSDK\TransactionBuilder;
use Soneso\StellarSDK\UploadContractWasmHostFunction;
use Soneso\StellarSDKTests\TestUtils;
use Soneso\StellarSDK\Xdr\XdrContractDataDurability;
use Soneso\StellarSDK\Xdr\XdrDiagnosticEvent;
use Soneso\StellarSDK\Xdr\XdrHostFunctionType;
use Soneso\StellarSDK\Xdr\XdrLedgerEntryType;
use Soneso\StellarSDK\Xdr\XdrLedgerFootprint;
use Soneso\StellarSDK\Xdr\XdrLedgerKey;
use Soneso\StellarSDK\Xdr\XdrLedgerKeyContractCode;
use Soneso\StellarSDK\Xdr\XdrSCVal;
use Soneso\StellarSDK\Xdr\XdrSCValType;
use Soneso\StellarSDK\Xdr\XdrSorobanResources;
use Soneso\StellarSDK\Xdr\XdrSorobanTransactionData;
use Soneso\StellarSDK\Xdr\XdrSorobanTransactionDataExt;
use Soneso\StellarSDK\Xdr\XdrTransactionMeta;
use function PHPUnit\Framework\assertNotNull;

class SorobanTest extends TestCase
{

    const HELLO_CONTRACT_PATH = './../wasm/soroban_hello_world_contract.wasm';
    const EVENTS_CONTRACT_PATH = './../wasm/soroban_events_contract.wasm';

    const TESTNET_SERVER_URL = "https://soroban-testnet.stellar.org";
    const FUTURENET_SERVER_URL = "https://rpc-futurenet.stellar.org";

    private string $testOn = 'testnet'; // 'futurenet'
    private Network $network;
    private KeyPair $accountAKeyPair;
    private string $accountAId;
    private SorobanServer $server;
    private StellarSDK $sdk;
    public function setUp(): void
    {
        // Turn on error reporting
        error_reporting(E_ALL);
        $this->accountAKeyPair = KeyPair::random();
        $this->accountAId = $this->accountAKeyPair->getAccountId();
        if ($this->testOn === 'testnet') {
            $this->network = Network::testnet();
            $this->server = new SorobanServer(self::TESTNET_SERVER_URL);
            $this->sdk = StellarSDK::getTestNetInstance();
        } elseif ($this->testOn === 'futurenet') {
            $this->network = Network::futurenet();
            $this->server = new SorobanServer(self::FUTURENET_SERVER_URL);
            $this->sdk = StellarSDK::getFutureNetInstance();
        }
        TestUtils::fundTestAccountAndAwaitVisibility(
            $this->accountAId,
            rpc: $this->server,
            horizon: $this->sdk,
            useFuturenet: $this->testOn !== 'testnet',
        );
    }

    /**
     * @throws GuzzleException
     * @throws Exception
     */
    public function testSoroban(): void
    {
        // get health
        $getHealthResponse = $this->server->getHealth();
        $this->assertEquals(GetHealthResponse::HEALTHY, $getHealthResponse->status);
        $this->assertNotNull($getHealthResponse->ledgerRetentionWindow);
        $this->assertNotNull($getHealthResponse->latestLedger);
        $this->assertNotNull($getHealthResponse->oldestLedger);

        // get network info
        $getNetworkResponse = $this->server->getNetwork();
        if ($this->testOn === 'testnet') {
            $this->assertEquals("https://friendbot.stellar.org/", $getNetworkResponse->friendbotUrl);
            $this->assertEquals("Test SDF Network ; September 2015", $getNetworkResponse->passphrase);
        } elseif ($this->testOn === 'futurenet') {
            $this->assertEquals("https://friendbot-futurenet.stellar.org/", $getNetworkResponse->friendbotUrl);
            $this->assertEquals("Test SDF Future Network ; October 2022", $getNetworkResponse->passphrase);
        }

        $this->assertNotNull($getNetworkResponse->protocolVersion);

        // get fee stats
        $getFeeStatsResponse = $this->server->getFeeStats();
        $this->assertNotNull($getFeeStatsResponse->sorobanInclusionFee);
        $this->assertNotNull($getFeeStatsResponse->inclusionFee);
        $this->assertNotNull($getFeeStatsResponse->latestLedger);

        // get version info
        $getVersionInfoResponse = $this->server->getVersionInfo();
        $this->assertNotNull($getVersionInfoResponse->version);
        $this->assertNotNull($getVersionInfoResponse->commitHash);
        $this->assertNotNull($getVersionInfoResponse->buildTimeStamp);
        $this->assertNotNull($getVersionInfoResponse->captiveCoreVersion);
        $this->assertNotNull($getVersionInfoResponse->protocolVersion);

        // get transactions
        $latestLedgerResponse = $this->server->getLatestLedger();
        $this->assertNotNull($latestLedgerResponse->sequence);
        $this->assertNotNull($latestLedgerResponse->id);
        $this->assertNotNull($latestLedgerResponse->protocolVersion);
        // New fields added in RPC v25.0.0
        $this->assertNotNull($latestLedgerResponse->closeTime);
        $this->assertGreaterThan(0, $latestLedgerResponse->closeTime);
        $this->assertNotNull($latestLedgerResponse->headerXdr);
        $this->assertNotEmpty($latestLedgerResponse->headerXdr);
        $this->assertNotNull($latestLedgerResponse->metadataXdr);
        $this->assertNotEmpty($latestLedgerResponse->metadataXdr);
        $startLedger = $latestLedgerResponse->sequence - 200;
        $paginationOptions = new PaginationOptions(limit: 2);
        $getTransactionsRequest = new GetTransactionsRequest(
            startLedger: $startLedger,
            paginationOptions: $paginationOptions,
        );
        $firstPage = $this->server->getTransactions($getTransactionsRequest);
        $this->assertNull($firstPage->error);
        $this->assertNotNull($firstPage->transactions);
        $this->assertNotNull($firstPage->latestLedger);
        $this->assertNotNull($firstPage->oldestLedger);
        $this->assertNotNull($firstPage->latestLedgerCloseTimestamp);
        $this->assertNotNull($firstPage->oldestLedgerCloseTimestamp);
        $this->assertNotNull($firstPage->cursor);
        $this->assertGreaterThan(0, count($firstPage->transactions));

        $paginationOptions = new PaginationOptions(
            cursor: $firstPage->cursor,
            limit: 2,
        );
        $getTransactionsRequest = new GetTransactionsRequest(paginationOptions: $paginationOptions);
        $secondPage = $this->server->getTransactions($getTransactionsRequest);
        $this->assertNull($secondPage->error);
        $this->assertNotNull($secondPage->transactions);
        $this->assertCount(2, $secondPage->transactions);

        $allTransactions = array_merge($firstPage->transactions, $secondPage->transactions);
        for ($i = 1; $i < count($allTransactions); $i++) {
            $prev = $allTransactions[$i - 1];
            $curr = $allTransactions[$i];
            $this->assertTrue(
                $prev->ledger < $curr->ledger
                || ($prev->ledger === $curr->ledger && $prev->applicationOrder < $curr->applicationOrder),
                sprintf(
                    'Expected transaction (%d, %d) to follow (%d, %d) strictly',
                    $curr->ledger,
                    $curr->applicationOrder,
                    $prev->ledger,
                    $prev->applicationOrder,
                ),
            );
        }

        // upload contract wasm
        $contractCode = file_get_contents(self::HELLO_CONTRACT_PATH, false);
        $uploadContractHostFunction = new UploadContractWasmHostFunction($contractCode);
        $op = (new InvokeHostFunctionOperationBuilder($uploadContractHostFunction))->build();

        sleep(5);
        $account = $this->server->getAccount($this->accountAId);
        assertNotNull($account);
        $transaction = (new TransactionBuilder($account))
            ->addOperation($op)->build();

        // simulate first to get the transaction data and fee
        $request = new SimulateTransactionRequest($transaction);
        $simulateResponse = $this->server->simulateTransaction($request);

        $this->assertNull($simulateResponse->error);
        $this->assertNull($simulateResponse->resultError);
        $this->assertNotNull($simulateResponse->results);
        $this->assertNotNull($simulateResponse->latestLedger);
        $this->assertEquals(1, $simulateResponse->results->count());
        $this->assertNotNull($simulateResponse->getTransactionData());
        $this->assertNotNull($simulateResponse->getFootprint());
        $this->assertGreaterThan(1, $simulateResponse->minResourceFee);

        $transactionData = $simulateResponse->transactionData;
        $minResourceFee = $simulateResponse->minResourceFee;

        // set the transaction data + fee and sign
        $transaction->setSorobanTransactionData($transactionData);
        $transaction->addResourceFee($minResourceFee);
        $transaction->sign($this->accountAKeyPair, $this->network);

        // check transaction xdr encoding back and forth
        $transctionEnvelopeXdr = $transaction->toEnvelopeXdrBase64();
        $this->assertEquals($transctionEnvelopeXdr,
            Transaction::fromEnvelopeBase64XdrString($transctionEnvelopeXdr)->toEnvelopeXdrBase64());

        // send the transaction
        $sendResponse = $this->server->sendTransaction($transaction);
        $this->assertNull($sendResponse->error);
        $this->assertNotNull($sendResponse->hash);
        $this->assertNotNull($sendResponse->status);
        $this->assertNotEquals(SendTransactionResponse::STATUS_ERROR, $sendResponse->status);

        $statusResponse = TestUtils::waitForSuccessfulTransaction($this->server, $sendResponse->hash);
        $helloContractWasmId = $statusResponse->getWasmId();
        $this->assertNotNull($helloContractWasmId);

        $contractCodeEntry = $this->server->loadContractCodeForWasmId($helloContractWasmId);
        $this->assertNotNull($contractCodeEntry);
        $loadedSourceCode = $contractCodeEntry->code->value;
        $this->assertEquals($contractCode, $loadedSourceCode);

        // check horizon response decoding.
        sleep(5);
        $transactionResponse = $this->sdk->requestTransaction($sendResponse->hash);
        $this->assertEquals(1, $transactionResponse->getOperationCount());
        $this->assertEquals($transctionEnvelopeXdr, $transactionResponse->getEnvelopeXdr()->toBase64Xdr());
        $meta = $transactionResponse->getResultMetaXdrBase64();

        // parsing meta is working
        if ($meta !== null) {
            $metaXdr = XdrTransactionMeta::fromBase64Xdr($meta);
            $this->assertEquals($meta, $metaXdr->toBase64Xdr());
        }

        // check horizon operation response
        $operationsResponse = $this->sdk->operations()->forTransaction($sendResponse->hash)->limit(10)->order("desc")->execute();
        $this->assertTrue($operationsResponse->getOperations()->count() == 1);
        $firstOp = $operationsResponse->getOperations()->toArray()[0];
        if ($firstOp instanceof InvokeHostFunctionOperationResponse) {
            $hostFunctionType = $firstOp->function;
            $this->assertEquals("HostFunctionTypeHostFunctionTypeUploadContractWasm", $hostFunctionType);
        } else {
            $this->fail();
        }

        $this->bumpContractCodeFootprint($this->server, $this->accountAKeyPair, $helloContractWasmId, 100000);

        // create contract
        $createContractHostFunction = new CreateContractHostFunction(Address::fromAccountId($this->accountAId), $helloContractWasmId);
        $builder = new InvokeHostFunctionOperationBuilder($createContractHostFunction);
        $op = $builder->build();
        sleep(5);
        $accountA = $this->server->getAccount($this->accountAId);
        assertNotNull($accountA);
        $transaction = (new TransactionBuilder($accountA))
            ->addOperation($op)->build();

        // simulate first to get the transaction data + fee
        $request = new SimulateTransactionRequest($transaction);
        $simulateResponse = $this->server->simulateTransaction($request);

        $this->assertNull($simulateResponse->error);
        $this->assertNull($simulateResponse->resultError);
        $this->assertNotNull($simulateResponse->results);
        $this->assertNotNull($simulateResponse->latestLedger);
        $this->assertEquals(1, $simulateResponse->results->count());
        $this->assertNotNull($simulateResponse->getTransactionData());
        $this->assertNotNull($simulateResponse->getSorobanAuth());
        $this->assertNotNull($simulateResponse->getFootprint());
        $this->assertGreaterThan(1, $simulateResponse->minResourceFee);

        // set the transaction data + fee  + auth and sign
        $transaction->setSorobanTransactionData($simulateResponse->transactionData);
        $transaction->setSorobanAuth($simulateResponse->getSorobanAuth());
        $transaction->addResourceFee($simulateResponse->minResourceFee);
        $transaction->sign($this->accountAKeyPair, $this->network);

        // check transaction xdr encoding back and forth
        $transctionEnvelopeXdr = $transaction->toEnvelopeXdrBase64();
        $this->assertEquals($transctionEnvelopeXdr,
            Transaction::fromEnvelopeBase64XdrString($transctionEnvelopeXdr)->toEnvelopeXdrBase64());

        // send the transaction
        $sendResponse = $this->server->sendTransaction($transaction);
        $this->assertNull($sendResponse->error);
        $this->assertNotNull($sendResponse->hash);
        $this->assertNotNull($sendResponse->status);
        $this->assertNotEquals(SendTransactionResponse::STATUS_ERROR, $sendResponse->status);

        $statusResponse = TestUtils::waitForSuccessfulTransaction($this->server, $sendResponse->hash);
        $helloContractId = $statusResponse->getCreatedContractId();
        $this->assertNotNull($helloContractId);

        $contractCodeEntry =  $this->server->loadContractCodeForContractId($helloContractId);
        $this->assertNotNull($contractCodeEntry);
        $loadedSourceCode = $contractCodeEntry->code->value;
        $this->assertEquals($contractCode, $loadedSourceCode);

        $contractInfo = $this->server->loadContractInfoForContractId($helloContractId);
        $this->assertNotNull($contractInfo);
        $this->assertTrue(count($contractInfo->specEntries) > 0);
        $this->assertTrue(count($contractInfo->metaEntries) > 0);

        $contractInfo = $this->server->loadContractInfoForWasmId($helloContractWasmId);
        $this->assertNotNull($contractInfo);
        $this->assertTrue(count($contractInfo->specEntries) > 0);
        $this->assertTrue(count($contractInfo->metaEntries) > 0);

        sleep(5);

        // check horizon response decoding.
        $transactionResponse = $this->sdk->requestTransaction($sendResponse->hash);
        $this->assertEquals(1, $transactionResponse->getOperationCount());
        $this->assertEquals($transctionEnvelopeXdr, $transactionResponse->getEnvelopeXdr()->toBase64Xdr());
        $meta = $transactionResponse->getResultMetaXdrBase64();

        // parsing meta is working
        if ($meta !== null) {
            $metaXdr = XdrTransactionMeta::fromBase64Xdr($meta);
            $this->assertEquals($meta, $metaXdr->toBase64Xdr());
        }

        // check horizon operation response
        $operationsResponse = $this->sdk->operations()->forTransaction($sendResponse->hash)->limit(10)->order("desc")->execute();
        $this->assertTrue($operationsResponse->getOperations()->count() == 1);
        $firstOp = $operationsResponse->getOperations()->toArray()[0];
        if ($firstOp instanceof InvokeHostFunctionOperationResponse) {
            $hostFunctionType = $firstOp->function;
            $this->assertEquals("HostFunctionTypeHostFunctionTypeCreateContract", $hostFunctionType);
        } else {
            $this->fail();
        }

        // test get ledger entry
        $footprint = $simulateResponse->getFootprint();
        $contractCodeKey = $footprint->getContractCodeLedgerKey();
        $this->assertNotNull($contractCodeKey);
        $contractDataKey = $footprint->getContractDataLedgerKey();
        $this->assertNotNull($contractDataKey);

        $contractCodeEntryResponse = $this->server->getLedgerEntries([$contractCodeKey]);
        $this->assertNotNull($contractCodeEntryResponse->entries);
        $this->assertCount(1,$contractCodeEntryResponse->entries);
        $this->assertNotNull($contractCodeEntryResponse->latestLedger);
        $this->assertNotNull($contractCodeEntryResponse->entries[0]->key);
        $this->assertNotNull($contractCodeEntryResponse->entries[0]->lastModifiedLedgerSeq);
        $this->assertNotNull($contractCodeEntryResponse->entries[0]->getLedgerEntryDataXdr());

        $contractDataEntryResponse = $this->server->getLedgerEntries([$contractDataKey]);
        $this->assertNotNull($contractDataEntryResponse->entries);
        $this->assertCount(1,$contractDataEntryResponse->entries);
        $this->assertNotNull($contractDataEntryResponse->latestLedger);
        $this->assertNotNull($contractDataEntryResponse->entries[0]->key);
        $this->assertNotNull($contractDataEntryResponse->entries[0]->lastModifiedLedgerSeq);
        $this->assertNotNull($contractDataEntryResponse->entries[0]->getLedgerEntryDataXdr());

        // test restore
        $this->restoreContractFootprint($this->server, $this->accountAKeyPair, self::HELLO_CONTRACT_PATH);

        // invoke contract
        $argVal = XdrSCVal::forSymbol("friend");
        $accountA = $this->server->getAccount($this->accountAId);
        assertNotNull($accountA);

        $invokeContractHostFunction = new InvokeContractHostFunction($helloContractId, "hello", [$argVal]);
        $builder = new InvokeHostFunctionOperationBuilder($invokeContractHostFunction);
        $op = $builder->build();

        $transaction = (new TransactionBuilder($accountA))
            ->addOperation($op)->build();

        // simulate first to get the transaction data + fee
        $request = new SimulateTransactionRequest($transaction);
        $simulateResponse = $this->server->simulateTransaction($request);

        $this->assertNull($simulateResponse->error);
        $this->assertNull($simulateResponse->resultError);
        $this->assertNotNull($simulateResponse->results);
        $this->assertNotNull($simulateResponse->latestLedger);
        $this->assertEquals(1, $simulateResponse->results->count());
        $this->assertNotNull($simulateResponse->getTransactionData());
        $this->assertNotNull($simulateResponse->getFootprint());
        $this->assertGreaterThan(1, $simulateResponse->minResourceFee);

        // set the transaction data  + fee and sign
        $transaction->setSorobanTransactionData($simulateResponse->getTransactionData());
        $transaction->addResourceFee($simulateResponse->minResourceFee);
        $transaction->sign($this->accountAKeyPair, $this->network);

        // check transaction xdr encoding back and forth
        $transctionEnvelopeXdr = $transaction->toEnvelopeXdrBase64();
        $this->assertEquals($transctionEnvelopeXdr,
            Transaction::fromEnvelopeBase64XdrString($transctionEnvelopeXdr)->toEnvelopeXdrBase64());

        // send the transaction
        $sendResponse = $this->server->sendTransaction($transaction);
        $this->assertNull($sendResponse->error);
        $this->assertNotNull($sendResponse->hash);
        $this->assertNotNull($sendResponse->status);
        $this->assertNotEquals(SendTransactionResponse::STATUS_ERROR, $sendResponse->status);

        $statusResponse = TestUtils::waitForSuccessfulTransaction($this->server, $sendResponse->hash);

        $resultValue = $statusResponse->getResultValue();
        $this->assertNotNull($resultValue);
        $vec = $resultValue->getVec();
        $this->assertSame(['Hello', 'friend'], array_map(static fn(XdrSCVal $value) => $value->sym, $vec));

        // get transactions lists the invocation with its diagnostic events.
        // A page holds at most 200 transactions, so the loop pages on when the
        // start ledger holds more than one page.
        $invokeTxInfo = null;
        $getTransactionsRequest = new GetTransactionsRequest(
            startLedger: $statusResponse->ledger,
            paginationOptions: new PaginationOptions(limit: 200),
        );
        for ($page = 0; $page < 5 && $invokeTxInfo === null; $page++) {
            $getTransactionsResponse = $this->server->getTransactions($getTransactionsRequest);
            $this->assertNotNull($getTransactionsResponse->transactions);
            foreach ($getTransactionsResponse->transactions as $txInfo) {
                if ($txInfo->txHash === $sendResponse->hash) {
                    $invokeTxInfo = $txInfo;
                }
            }
            $getTransactionsRequest = new GetTransactionsRequest(
                paginationOptions: new PaginationOptions(cursor: $getTransactionsResponse->cursor, limit: 200),
            );
        }
        $this->assertNotNull($invokeTxInfo);
        $this->assertNotEmpty($invokeTxInfo->diagnosticEventsXdr);
        foreach ($invokeTxInfo->diagnosticEventsXdr as $eventXdr) {
            XdrDiagnosticEvent::fromBase64Xdr($eventXdr);
        }

        sleep(5);
        // check horizon response decoding.
        $transactionResponse = $this->sdk->requestTransaction($sendResponse->hash);
        $this->assertEquals(1, $transactionResponse->getOperationCount());
        $this->assertEquals($transctionEnvelopeXdr, $transactionResponse->getEnvelopeXdr()->toBase64Xdr());
        $meta = $transactionResponse->getResultMetaXdrBase64();

        // parsing meta is working
        if ($meta !== null) {
            $metaXdr = XdrTransactionMeta::fromBase64Xdr($meta);
            $this->assertEquals($meta, $metaXdr->toBase64Xdr());
        }

        // check horizon operation response
        $operationsResponse = $this->sdk->operations()->forTransaction($sendResponse->hash)->limit(10)->order("desc")->execute();
        $this->assertTrue($operationsResponse->getOperations()->count() == 1);
        $firstOp = $operationsResponse->getOperations()->toArray()[0];
        if ($firstOp instanceof InvokeHostFunctionOperationResponse) {
            $hostFunctionType = $firstOp->function;
            $this->assertEquals("HostFunctionTypeHostFunctionTypeInvokeContract", $hostFunctionType);
            $parameters = $firstOp->getParameters()->toArray();
            $this->assertSame(['Address', 'Sym', 'Sym'], array_column($parameters, 'type'));
            $this->assertSame([
                Address::fromContractId($helloContractId)->toXdrSCVal()->toBase64Xdr(),
                XdrSCVal::forSymbol('hello')->toBase64Xdr(),
                $argVal->toBase64Xdr(),
            ], array_column($parameters, 'value'));
        } else {
            $this->fail();
        }

        // test deploy create token contract with asset

        // prepare account and asset
        $accountBKeyPair = KeyPair::random();
        $accountBId = $accountBKeyPair->getAccountId();
        // fund account
        TestUtils::fundTestAccountAndAwaitVisibility(
            $accountBId,
            rpc: $this->server,
            horizon: $this->sdk,
            useFuturenet: $this->testOn !== 'testnet',
        );

        $accountB = $this->server->getAccount($accountBId);
        assertNotNull($accountB);
        $iomAsset = new AssetTypeCreditAlphanum4("IOM", $this->accountAId);
        $changeTrustBOperation = (new ChangeTrustOperationBuilder($iomAsset, "200999"))
            ->setSourceAccount($accountBId)->build();
        $paymentOperation = (new PaymentOperationBuilder($accountBId, $iomAsset, "100"))->setSourceAccount($this->accountAId)->build();
        $transaction = (new TransactionBuilder($accountB))
            ->addOperation($changeTrustBOperation)
            ->addOperation($paymentOperation)
            ->build();
        $transaction->sign($this->accountAKeyPair, $this->network);
        $transaction->sign($accountBKeyPair, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());

        // simulate
        sleep(5);
        $accountB = $this->server->getAccount($accountBId);
        assertNotNull($accountB);

        $deploySACWithAssetHostFunction = new DeploySACWithAssetHostFunction($iomAsset);
        $builder = new InvokeHostFunctionOperationBuilder($deploySACWithAssetHostFunction);
        $op = $builder->build();

        $transaction = (new TransactionBuilder($accountB))
            ->addOperation($op)->build();

        // simulate first to get the transaction data + fee
        $request = new SimulateTransactionRequest($transaction);
        $simulateResponse = $this->server->simulateTransaction($request);

        $this->assertNull($simulateResponse->error);
        $this->assertNull($simulateResponse->resultError);
        $this->assertNotNull($simulateResponse->results);
        $this->assertNotNull($simulateResponse->latestLedger);
        $this->assertEquals(1, $simulateResponse->results->count());
        $this->assertNotNull($simulateResponse->results->toArray()[0]->getResultValue());
        $this->assertNotNull($simulateResponse->getTransactionData());
        $this->assertNotNull($simulateResponse->getFootprint());
        $this->assertGreaterThan(1, $simulateResponse->minResourceFee);

        // set the transaction data + fee and sign
        $transaction->setSorobanTransactionData($simulateResponse->getTransactionData());
        $transaction->addResourceFee($simulateResponse->minResourceFee);
        $transaction->sign($accountBKeyPair, $this->network);

        // check transaction xdr encoding back and forth
        $transctionEnvelopeXdr = $transaction->toEnvelopeXdrBase64();
        $this->assertEquals($transctionEnvelopeXdr,
            Transaction::fromEnvelopeBase64XdrString($transctionEnvelopeXdr)->toEnvelopeXdrBase64());

        // send the transaction
        $sendResponse = $this->server->sendTransaction($transaction);
        $this->assertNull($sendResponse->error);
        $this->assertNotNull($sendResponse->hash);
        $this->assertNotNull($sendResponse->status);
        $this->assertNotEquals(SendTransactionResponse::STATUS_ERROR, $sendResponse->status);

        $statusResponse = TestUtils::waitForSuccessfulTransaction($this->server, $sendResponse->hash);
        $ctcId = $statusResponse->getCreatedContractId();
        $this->assertNotNull($ctcId);

        sleep(5);

        // check horizon response decoding.
        $transactionResponse = $this->sdk->requestTransaction($sendResponse->hash);
        $this->assertEquals(1, $transactionResponse->getOperationCount());
        $this->assertEquals($transctionEnvelopeXdr, $transactionResponse->getEnvelopeXdr()->toBase64Xdr());
        $meta = $transactionResponse->getResultMetaXdrBase64();

        // parsing meta is working
        if ($meta !== null) {
            $metaXdr = XdrTransactionMeta::fromBase64Xdr($meta);
            $this->assertEquals($meta, $metaXdr->toBase64Xdr());
        }

        // check horizon operation response
        $operationsResponse = $this->sdk->operations()->forTransaction($sendResponse->hash)->limit(10)->order("desc")->execute();
        $this->assertTrue($operationsResponse->getOperations()->count() == 1);
        $firstOp = $operationsResponse->getOperations()->toArray()[0];
        if ($firstOp instanceof InvokeHostFunctionOperationResponse) {
            $hostFunctionType =  $firstOp->function;
            $this->assertEquals("HostFunctionTypeHostFunctionTypeCreateContract", $hostFunctionType);
        } else {
            $this->fail();
        }

        // deploy the asset contract of another asset as CREATE_CONTRACT_V2 with an empty argument list
        $accountB = $this->server->getAccount($accountBId);
        assertNotNull($accountB);
        $sacV2Asset = new AssetTypeCreditAlphanum12("IOMSACV2", $this->accountAId);
        $sacV2Op = (new InvokeHostFunctionOperationBuilder(new DeploySACWithAssetHostFunction($sacV2Asset, [])))->build();
        $sacV2HostFunction = $sacV2Op->toOperationBody()->getInvokeHostFunctionOperation()?->hostFunction;
        $this->assertEquals(XdrHostFunctionType::HOST_FUNCTION_TYPE_CREATE_CONTRACT_V2, $sacV2HostFunction?->type->value);
        $this->assertSame([], $sacV2HostFunction->createContractV2?->constructorArgs);
        $transaction = (new TransactionBuilder($accountB))->addOperation($sacV2Op)->build();
        $simulateResponse = $this->server->simulateTransaction(new SimulateTransactionRequest($transaction));
        $this->assertNull($simulateResponse->error);
        $this->assertNull($simulateResponse->resultError);
        $transaction->setSorobanTransactionData($simulateResponse->getTransactionData());
        $transaction->addResourceFee($simulateResponse->minResourceFee);
        $transaction->sign($accountBKeyPair, $this->network);
        $sacV2EnvelopeXdr = $transaction->toEnvelopeXdrBase64();
        $this->assertEquals($sacV2EnvelopeXdr,
            Transaction::fromEnvelopeBase64XdrString($sacV2EnvelopeXdr)->toEnvelopeXdrBase64());
        $sendResponse = $this->server->sendTransaction($transaction);
        $this->assertNull($sendResponse->error);
        $this->assertSame(bin2hex($transaction->hash($this->network)), $sendResponse->hash);
        $statusResponse = TestUtils::waitForSuccessfulTransaction($this->server, $sendResponse->hash);
        $this->assertNotNull($statusResponse->getCreatedContractId());

        // test contract data fetching
        $entry = $this->server->getContractData(
            $helloContractId,
            XdrSCVal::forLedgerKeyContractInstance(),
            XdrContractDataDurability::PERSISTENT(),
        );
        assertNotNull($entry);
    }

    public function testSorobanEvents(): void
    {

        $contractId = $this->deployContract($this->server, self::EVENTS_CONTRACT_PATH, $this->accountAKeyPair);

        $contractInfo = $this->server->loadContractInfoForContractId(StrKey::encodeContractIdHex($contractId));
        $this->assertNotNull($contractInfo);
        $this->assertTrue(count($contractInfo->specEntries) > 0);
        $this->assertTrue(count($contractInfo->metaEntries) > 0);

        sleep(3);

        // invoke
        $fnName = "increment";
        $accountA = $this->server->getAccount($this->accountAId);
        assertNotNull($accountA);

        $invokeContractHostFunction = new InvokeContractHostFunction($contractId, $fnName);
        $builder = new InvokeHostFunctionOperationBuilder($invokeContractHostFunction);
        $op = $builder->build();

        $transaction = (new TransactionBuilder($accountA))
            ->addOperation($op)->build();

        // simulate first to get the transaction data and fee
        $request = new SimulateTransactionRequest($transaction);
        $simulateResponse = $this->server->simulateTransaction($request);

        $this->assertNull($simulateResponse->error);
        $this->assertNull($simulateResponse->resultError);
        $this->assertNotNull($simulateResponse->events);
        $this->assertCount(3, $simulateResponse->events);
        $xdrEvent = XdrDiagnosticEvent::fromBase64Xdr($simulateResponse->events[0]);
        $this->assertNotNull($xdrEvent);

        // set the transaction data  + fee and sign
        $transaction->setSorobanTransactionData($simulateResponse->getTransactionData());
        $transaction->addResourceFee($simulateResponse->minResourceFee);
        $transaction->sign($this->accountAKeyPair, $this->network);

        // send the transaction
        $sendResponse = $this->server->sendTransaction($transaction);
        $this->assertNull($sendResponse->error);
        $this->assertNotEquals(SendTransactionResponse::STATUS_ERROR, $sendResponse->status);

        TestUtils::waitForSuccessfulTransaction($this->server, $sendResponse->hash);

        sleep(5);
        $transactionResponse = $this->sdk->requestTransaction($sendResponse->hash);
        $this->assertEquals(1, $transactionResponse->getOperationCount());

        // get events
        $ledger = $transactionResponse->getLedger();
        $startLedger = $ledger;

        // seams that position of the topic in the filter must match event topics ...
        $topicFilter = new TopicFilter(["*", XdrSCVal::forSymbol("increment")->toBase64Xdr()]);
        //$topicFilter = new TopicFilter([XdrSCVal::forSymbol("COUNTER")->toBase64Xdr(), "*"]);
        $topicFilters = new TopicFilters($topicFilter);

        $contractAddress = StrKey::encodeContractIdHex($contractId);
        $eventFilter = new EventFilter("contract", [$contractAddress], $topicFilters);
        $eventFilters = new EventFilters();
        $eventFilters->add($eventFilter);

        $paginationOptions = new PaginationOptions(limit: 2);
        $request = new GetEventsRequest(
            startLedger: $startLedger,
            endLedger: $startLedger + 5,
            filters: $eventFilters,
            paginationOptions: $paginationOptions,
        );
        $response = $this->server->getEvents($request);
        $this->assertNull($response->error);
        $this->assertNotNull($response->events);
        $this->assertGreaterThan(0, count($response->events));

        $matchedEvent = null;
        foreach ($response->events as $event) {
            if ($event->txHash === $sendResponse->hash) {
                $matchedEvent = $event;
                break;
            }
        }
        $this->assertNotNull($matchedEvent, 'Expected event for invocation transaction ' . $sendResponse->hash);
        $this->assertSame('contract', $matchedEvent->type);
        $this->assertSame($contractAddress, $matchedEvent->contractId);
        $this->assertSame($ledger, $matchedEvent->ledger);
        $this->assertCount(2, $matchedEvent->topic);
        $topic0 = XdrSCVal::fromBase64Xdr($matchedEvent->topic[0]);
        $topic1 = XdrSCVal::fromBase64Xdr($matchedEvent->topic[1]);
        $this->assertSame(XdrSCValType::SCV_SYMBOL, $topic0->type->value);
        $this->assertSame('COUNTER', $topic0->sym);
        $this->assertSame(XdrSCValType::SCV_SYMBOL, $topic1->type->value);
        $this->assertSame('increment', $topic1->sym);
        $eventValue = XdrSCVal::fromBase64Xdr($matchedEvent->value);
        $this->assertSame(XdrSCValType::SCV_U32, $eventValue->type->value);
        $this->assertSame(1, $eventValue->u32);

        // Verify the new fields are populated
        $this->assertNotNull($response->oldestLedger);
        $this->assertGreaterThan(0, $response->oldestLedger);
        $this->assertNotNull($response->latestLedgerCloseTime);
        $this->assertGreaterThan(0, $response->latestLedgerCloseTime);
        $this->assertNotNull($response->oldestLedgerCloseTime);
        $this->assertGreaterThan(0, $response->oldestLedgerCloseTime);
        $this->assertLessThanOrEqual($response->latestLedger, $response->oldestLedger);
    }

    private function deployContract(SorobanServer $server, String $pathToCode, KeyPair $submitterKp) : String {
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
        $simulateResponse = $this->server->simulateTransaction($request);

        // set the transaction data + fee and sign
        $transaction->setSorobanTransactionData($simulateResponse->getTransactionData());
        $transaction->addResourceFee($simulateResponse->minResourceFee);
        $transaction->sign($submitterKp, $this->network);

        // send the transaction
        $sendResponse = $this->server->sendTransaction($transaction);
        $this->assertNotEquals(SendTransactionResponse::STATUS_ERROR, $sendResponse->status);

        $statusResponse = TestUtils::waitForSuccessfulTransaction($this->server, $sendResponse->hash);
        $wasmId = $statusResponse->getWasmId();
        $this->assertNotNull($wasmId);

        $this->bumpContractCodeFootprint($this->server, $submitterKp, $wasmId, 100000);

        // create contract
        $createContractHostFunction = new CreateContractHostFunction(Address::fromAccountId($submitterId), $wasmId);
        $builder = new InvokeHostFunctionOperationBuilder($createContractHostFunction);
        $op = $builder->build();

        sleep(5);
        $account = $this->server->getAccount($submitterId);
        assertNotNull($account);

        $transaction = (new TransactionBuilder($account))
            ->addOperation($op)->build();

        // simulate first to get the transaction data and resource fee
        $request = new SimulateTransactionRequest($transaction);
        $simulateResponse = $this->server->simulateTransaction($request);

        // set the transaction data + fee and sign
        $transaction->setSorobanTransactionData($simulateResponse->getTransactionData());
        $transaction->addResourceFee($simulateResponse->minResourceFee);
        $transaction->setSorobanAuth($simulateResponse->getSorobanAuth());
        $transaction->sign($submitterKp, $this->network);

        // send the transaction
        $sendResponse = $this->server->sendTransaction($transaction);
        $this->assertNotEquals(SendTransactionResponse::STATUS_ERROR, $sendResponse->status);

        $statusResponse = TestUtils::waitForSuccessfulTransaction($this->server, $sendResponse->hash);
        $contractId = $statusResponse->getCreatedContractId();
        $this->assertNotNull($contractId);
        return $contractId;
    }

    private function restoreContractFootprint(SorobanServer $server, KeyPair $accountKeyPair, string $contractCodePath) : void {
        sleep(5);

        $contractCode = file_get_contents($contractCodePath, false);
        $uploadContractHostFunction = new UploadContractWasmHostFunction($contractCode);
        $op = (new InvokeHostFunctionOperationBuilder($uploadContractHostFunction))->build();

        $this->accountAId = $accountKeyPair->getAccountId();
        //$account = $this->sdk->requestAccount($this->accountAId);
        $account = $this->server->getAccount($this->accountAId);
        assertNotNull($account);

        $transaction = (new TransactionBuilder($account))
            ->addOperation($op)->build();

        $request = new SimulateTransactionRequest($transaction);
        $simulateResponse = $this->server->simulateTransaction($request);

        $this->assertNull($simulateResponse->error);
        $this->assertNull($simulateResponse->resultError);
        $this->assertNotNull($simulateResponse->getTransactionData());

        $transactionData = $simulateResponse->getTransactionData();
        $transactionData->resources->footprint->readWrite = $transactionData->resources->footprint->readWrite + $transactionData->resources->footprint->readOnly;
        $transactionData->resources->footprint->readOnly = array();

        $account = $this->server->getAccount($this->accountAId);
        assertNotNull($account);
        $restoreOp = (new RestoreFootprintOperationBuilder())->build();
        $transaction = (new TransactionBuilder($account))
            ->addOperation($restoreOp)->build();

        $transaction->setSorobanTransactionData($transactionData) ;
        $request = new SimulateTransactionRequest($transaction);
        $simulateResponse = $this->server->simulateTransaction($request);

        $this->assertNull($simulateResponse->error);
        $this->assertNull($simulateResponse->resultError);
        $this->assertNotNull($simulateResponse->getTransactionData());
        $this->assertNotNull($simulateResponse->getMinResourceFee());

        // set the transaction data + fee and sign
        $transaction->setSorobanTransactionData($simulateResponse->getTransactionData());
        $transaction->addResourceFee($simulateResponse->getMinResourceFee());
        $transaction->sign($accountKeyPair, $this->network);

        // check transaction xdr encoding back and forth
        $transctionEnvelopeXdr = $transaction->toEnvelopeXdrBase64();
        $this->assertEquals($transctionEnvelopeXdr,
            Transaction::fromEnvelopeBase64XdrString($transctionEnvelopeXdr)->toEnvelopeXdrBase64());

        // send the transaction
        $sendResponse = $this->server->sendTransaction($transaction);
        $this->assertNull($sendResponse->error);
        $this->assertNotNull($sendResponse->hash);
        $this->assertNotNull($sendResponse->status);
        $this->assertNotEquals(SendTransactionResponse::STATUS_ERROR, $sendResponse->status);

        TestUtils::waitForSuccessfulTransaction($this->server, $sendResponse->hash);
    }

    private function bumpContractCodeFootprint(SorobanServer $server, KeyPair $accountKeyPair, string $wasmId, int $extendTo) : void {
        sleep(5);

        $builder = new ExtendFootprintTTLOperationBuilder($extendTo);
        $bumpOp = $builder->build();

        $this->accountAId = $accountKeyPair->getAccountId();
        $account = $this->server->getAccount($this->accountAId);
        assertNotNull($account);
        $transaction = (new TransactionBuilder($account))
            ->addOperation($bumpOp)->build();

        $readOnly = array();
        $readWrite = array();
        $codeKey = new XdrLedgerKey(XdrLedgerEntryType::CONTRACT_CODE());
        $codeKey->contractCode = new XdrLedgerKeyContractCode(hex2bin($wasmId));
        array_push($readOnly, $codeKey);

        $footprint = new XdrLedgerFootprint($readOnly, $readWrite);
        $resources = new XdrSorobanResources($footprint, 0,0,0);
        $transactionData = new XdrSorobanTransactionData(new XdrSorobanTransactionDataExt(0), $resources, 0);

        $transaction->setSorobanTransactionData($transactionData) ;
        //$resourceConfig = new ResourceConfig(4000000);
        //$request = new SimulateTransactionRequest($transaction, $resourceConfig);
        $request = new SimulateTransactionRequest($transaction);
        $simulateResponse = $this->server->simulateTransaction($request);

        $this->assertNull($simulateResponse->error);
        $this->assertNull($simulateResponse->resultError);
        $this->assertNotNull($simulateResponse->getTransactionData());
        $this->assertNotNull($simulateResponse->getMinResourceFee());

        // set the transaction data + fee and sign
        $transaction->setSorobanTransactionData($simulateResponse->getTransactionData());
        $transaction->addResourceFee($simulateResponse->getMinResourceFee());
        $transaction->sign($accountKeyPair, $this->network);

        // check transaction xdr encoding back and forth
        $transctionEnvelopeXdr = $transaction->toEnvelopeXdrBase64();
        $this->assertEquals($transctionEnvelopeXdr,
            Transaction::fromEnvelopeBase64XdrString($transctionEnvelopeXdr)->toEnvelopeXdrBase64());

        // send the transaction
        $sendResponse = $this->server->sendTransaction($transaction);
        $this->assertNull($sendResponse->error);
        $this->assertNotNull($sendResponse->hash);
        $this->assertNotNull($sendResponse->status);
        $this->assertNotEquals(SendTransactionResponse::STATUS_ERROR, $sendResponse->status);

        TestUtils::waitForSuccessfulTransaction($this->server, $sendResponse->hash);
    }

    public function testGetLedgers(): void
    {
        // Get the latest ledger first
        $latestLedgerResponse = $this->server->getLatestLedger();
        $this->assertNotNull($latestLedgerResponse);
        $this->assertNotNull($latestLedgerResponse->sequence);
        $this->assertNull($latestLedgerResponse->error);

        // Assert new fields added in RPC v25.0.0
        $this->assertNotNull($latestLedgerResponse->closeTime, 'closeTime should not be null');
        $this->assertIsInt($latestLedgerResponse->closeTime, 'closeTime should be an integer');
        $this->assertGreaterThan(0, $latestLedgerResponse->closeTime, 'closeTime should be a valid Unix timestamp');

        $this->assertNotNull($latestLedgerResponse->headerXdr, 'headerXdr should not be null');
        $this->assertIsString($latestLedgerResponse->headerXdr, 'headerXdr should be a string');
        $this->assertNotEmpty($latestLedgerResponse->headerXdr, 'headerXdr should not be empty');

        $this->assertNotNull($latestLedgerResponse->metadataXdr, 'metadataXdr should not be null');
        $this->assertIsString($latestLedgerResponse->metadataXdr, 'metadataXdr should be a string');
        $this->assertNotEmpty($latestLedgerResponse->metadataXdr, 'metadataXdr should not be empty');

        // Calculate a start ledger a few ledgers back
        $startLedger = $latestLedgerResponse->sequence - 10;

        // Test basic getLedgers request with pagination limit
        $paginationOptions = new PaginationOptions(limit: 3);
        $request = new GetLedgersRequest(
            startLedger: $startLedger,
            paginationOptions: $paginationOptions
        );
        $response = $this->server->getLedgers($request);

        // Assert response is not null and has no error
        $this->assertNotNull($response);
        $this->assertNull($response->error);

        // Assert ledgers array is not empty and respects limit
        $this->assertNotNull($response->ledgers);
        $this->assertIsArray($response->ledgers);
        $this->assertCount(3, $response->ledgers);

        // Assert all required fields are populated
        $this->assertNotNull($response->latestLedger);
        $this->assertGreaterThan(0, $response->latestLedger);
        $this->assertNotNull($response->latestLedgerCloseTime);
        $this->assertGreaterThan(0, $response->latestLedgerCloseTime);
        $this->assertNotNull($response->oldestLedger);
        $this->assertGreaterThan(0, $response->oldestLedger);
        $this->assertNotNull($response->oldestLedgerCloseTime);
        $this->assertGreaterThan(0, $response->oldestLedgerCloseTime);
        $this->assertNotNull($response->cursor);

        // Assert each LedgerInfo has required fields
        foreach ($response->ledgers as $ledgerInfo) {
            $this->assertNotNull($ledgerInfo->hash);
            $this->assertIsString($ledgerInfo->hash);
            $this->assertGreaterThan(0, strlen($ledgerInfo->hash));

            $this->assertNotNull($ledgerInfo->sequence);
            $this->assertGreaterThan(0, $ledgerInfo->sequence);

            $this->assertNotNull($ledgerInfo->ledgerCloseTime);
            $this->assertIsString($ledgerInfo->ledgerCloseTime);
            $this->assertGreaterThan(0, strlen($ledgerInfo->ledgerCloseTime));
        }

        $paginationOptions = new PaginationOptions(
            cursor: $response->cursor,
            limit: 2,
        );
        $paginatedRequest = new GetLedgersRequest(
            paginationOptions: $paginationOptions,
        );
        $paginatedResponse = $this->server->getLedgers($paginatedRequest);

        $this->assertNotNull($paginatedResponse);
        $this->assertNull($paginatedResponse->error);
        $this->assertNotNull($paginatedResponse->ledgers);
        $this->assertCount(2, $paginatedResponse->ledgers);

        $allLedgers = array_merge($response->ledgers, $paginatedResponse->ledgers);
        $this->assertSame($startLedger, $allLedgers[0]->sequence);
        for ($i = 1; $i < count($allLedgers); $i++) {
            $this->assertSame($allLedgers[$i - 1]->sequence + 1, $allLedgers[$i]->sequence);
        }
    }
}