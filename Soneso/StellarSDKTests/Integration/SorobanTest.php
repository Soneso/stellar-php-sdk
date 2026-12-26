<?php  declare(strict_types=1);

// Copyright 2023 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDKTests\Integration;

use PHPUnit\Framework\TestCase;
use Soneso\StellarSDK\AssetTypeCreditAlphanum12;
use Soneso\StellarSDK\AssetTypeCreditAlphanum4;
use Soneso\StellarSDK\CreateContractHostFunction;
use Soneso\StellarSDK\CreateContractWithConstructorHostFunction;
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\Crypto\StrKey;
use Soneso\StellarSDK\DeploySACWithAssetHostFunction;
use Soneso\StellarSDK\ExtendFootprintTTLOperationBuilder;
use Soneso\StellarSDK\HostFunction;
use Soneso\StellarSDK\InvokeContractHostFunction;
use Soneso\StellarSDK\InvokeHostFunctionOperation;
use Soneso\StellarSDK\InvokeHostFunctionOperationBuilder;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\Responses\Operations\InvokeHostFunctionOperationResponse;
use Soneso\StellarSDK\RestoreFootprintOperationBuilder;
use Soneso\StellarSDK\Soroban\Address;
use Soneso\StellarSDK\Soroban\Requests\EventFilter;
use Soneso\StellarSDK\Soroban\Requests\EventFilters;
use Soneso\StellarSDK\Soroban\Requests\GetEventsRequest;
use Soneso\StellarSDK\Soroban\Requests\GetLedgersRequest;
use Soneso\StellarSDK\Soroban\Requests\GetTransactionsRequest;
use Soneso\StellarSDK\Soroban\Requests\PaginationOptions;
use Soneso\StellarSDK\Soroban\Requests\TopicFilter;
use Soneso\StellarSDK\Soroban\Requests\TopicFilters;
use Soneso\StellarSDK\Soroban\Responses\GetEventsResponse;
use Soneso\StellarSDK\Soroban\Responses\GetHealthResponse;
use Soneso\StellarSDK\Soroban\Responses\GetTransactionResponse;
use Soneso\StellarSDK\Soroban\Responses\TransactionInfo;
use Soneso\StellarSDK\Soroban\SorobanServer;
use Soneso\StellarSDK\StellarSDK;
use Soneso\StellarSDK\UploadContractWasmHostFunction;
use Soneso\StellarSDK\Xdr\XdrContractDataDurability;
use Soneso\StellarSDK\Xdr\XdrContractEventType;
use Soneso\StellarSDK\Xdr\XdrDiagnosticEvent;
use Soneso\StellarSDK\Xdr\XdrHostFunctionType;
use Soneso\StellarSDK\Xdr\XdrLedgerFootprint;
use Soneso\StellarSDK\Xdr\XdrLedgerKey;
use Soneso\StellarSDK\Xdr\XdrSCVal;
use Soneso\StellarSDK\Xdr\XdrSorobanResources;
use Soneso\StellarSDK\Xdr\XdrSorobanTransactionData;
use Soneso\StellarSDK\Xdr\XdrSorobanTransactionDataExt;
use Soneso\StellarSDK\Xdr\XdrTransactionMeta;
use Soneso\StellarSDKTests\TestUtils;

/**
 * Tests SorobanServer and the Soroban operations of TransactionBuilder on testnet. The contract client
 * only deploys the events contract.
 */
class SorobanTest extends TestCase
{
    use HorizonReads;
    use SorobanTestHelpers;

    private const TESTNET_SERVER_URL = "https://soroban-testnet.stellar.org";
    private const WASM_DIR = __DIR__ . '/../wasm/';

    private static KeyPair $source;

    /** @var array{code: string, instance: string}|null Base64 ledger keys of the contract of the lifetime tests */
    private static ?array $lifetimeKeys = null;

    private Network $network;
    private SorobanServer $server;
    private StellarSDK $sdk;

    public static function setUpBeforeClass(): void
    {
        self::$source = KeyPair::random();
        TestUtils::fundTestAccountAndAwaitVisibility(
            self::$source->getAccountId(),
            rpc: new SorobanServer(self::TESTNET_SERVER_URL),
        );
    }

    public function setUp(): void
    {
        error_reporting(E_ALL);
        $this->network = Network::testnet();
        $this->server = new SorobanServer(self::TESTNET_SERVER_URL);
        $this->sdk = $this->sdkRepeatingStaleReads(StellarSDK::$TEST_NET_HORIZON_URL);
    }

    public function testNetworkReads(): void
    {
        $health = $this->server->getHealth();
        $this->assertEquals(GetHealthResponse::HEALTHY, $health->status);
        $this->assertNotNull($health->ledgerRetentionWindow);
        $this->assertNotNull($health->latestLedger);
        $this->assertNotNull($health->oldestLedger);

        $network = $this->server->getNetwork();
        $this->assertEquals("https://friendbot.stellar.org/", $network->friendbotUrl);
        $this->assertEquals("Test SDF Network ; September 2015", $network->passphrase);
        $this->assertNotNull($network->protocolVersion);

        $feeStats = $this->server->getFeeStats();
        $this->assertNotNull($feeStats->sorobanInclusionFee);
        $this->assertNotNull($feeStats->inclusionFee);
        $this->assertNotNull($feeStats->latestLedger);

        $versionInfo = $this->server->getVersionInfo();
        $this->assertNotNull($versionInfo->version);
        $this->assertNotNull($versionInfo->commitHash);
        $this->assertNotNull($versionInfo->buildTimeStamp);
        $this->assertNotNull($versionInfo->captiveCoreVersion);
        $this->assertNotNull($versionInfo->protocolVersion);

        $latestLedger = $this->server->getLatestLedger();
        $this->assertNotNull($latestLedger->sequence);
        $this->assertNotNull($latestLedger->id);
        $this->assertNotNull($latestLedger->protocolVersion);
        $this->assertGreaterThan(0, $latestLedger->closeTime);
        $this->assertNotEmpty($latestLedger->headerXdr);
        $this->assertNotEmpty($latestLedger->metadataXdr);
    }

    public function testGetTransactions(): void
    {
        // Far enough back that the closed ledgers fill both pages.
        $startLedger = $this->server->getLatestLedger()->sequence - 200;
        $firstPage = $this->server->getTransactions(new GetTransactionsRequest(
            startLedger: $startLedger,
            paginationOptions: new PaginationOptions(limit: 2),
        ));
        $this->assertNull($firstPage->error);
        $this->assertNotNull($firstPage->latestLedger);
        $this->assertNotNull($firstPage->oldestLedger);
        $this->assertNotNull($firstPage->latestLedgerCloseTimestamp);
        $this->assertNotNull($firstPage->oldestLedgerCloseTimestamp);
        $this->assertNotNull($firstPage->cursor);
        $this->assertCount(2, $firstPage->transactions);

        $secondPage = $this->server->getTransactions(new GetTransactionsRequest(
            paginationOptions: new PaginationOptions(cursor: $firstPage->cursor, limit: 2),
        ));
        $this->assertNull($secondPage->error);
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
    }

    public function testGetLedgers(): void
    {
        // Get the latest ledger first
        $latestLedgerResponse = $this->server->getLatestLedger();
        $this->assertNotNull($latestLedgerResponse);
        $this->assertNotNull($latestLedgerResponse->sequence);
        $this->assertNull($latestLedgerResponse->error);

        // Assert the close time, the header and the metadata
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

    public function testContractLifecycle(): void
    {
        $wasm = self::helloContractWithNewCode();
        $uploaded = $this->sendHostFunction(new UploadContractWasmHostFunction($wasm));
        $wasmId = $uploaded->getWasmId();
        $this->assertSame(hash('sha256', $wasm), $wasmId);

        $deployer = Address::fromAccountId(self::$source->getAccountId());
        $createFunction = new CreateContractHostFunction($deployer, $wasmId);
        $transaction = $this->buildTransaction(self::operation($createFunction), self::$source);
        $simulation = $this->simulateHostFunction($transaction);
        $auth = $simulation->getSorobanAuth();
        $this->assertCount(1, $auth);
        $this->assertTrue($auth[0]->credentials->isSourceAccount());
        $created = $this->signAndSend($transaction, $simulation, self::$source);
        $contractId = $created->getCreatedContractId();
        $this->assertNotNull($contractId);
        $this->assertSame(
            Address::deriveContractId($deployer, $createFunction->getSalt(), $this->network),
            StrKey::encodeContractIdHex($contractId),
        );

        // The code and what the SDK parses from it, by wasm id and by contract id.
        $this->assertSame($wasm, $this->server->loadContractCodeForWasmId($wasmId)?->code->value);
        $this->assertSame($wasm, $this->server->loadContractCodeForContractId($contractId)?->code->value);
        $contractInfos = [
            $this->server->loadContractInfoForWasmId($wasmId),
            $this->server->loadContractInfoForContractId($contractId),
        ];
        foreach ($contractInfos as $contractInfo) {
            $this->assertNotNull($contractInfo);
            $this->assertCount(1, $contractInfo->specEntries);
            $this->assertSame('hello', $contractInfo->specEntries[0]->functionV0?->name);
            $this->assertSame([
                'rsver' => '1.74.1',
                'rssdkver' => '20.0.0#822ce6cc3e461ccc925275b472d77b6ca35b2cd9',
            ], $contractInfo->metaEntries);
        }

        // The ledger entries behind the keys of the footprint.
        $footprint = $simulation->getFootprint();
        $keys = [$footprint->getContractCodeLedgerKey(), $footprint->getContractDataLedgerKey()];
        $response = $this->server->getLedgerEntries($keys);
        $this->assertGreaterThanOrEqual($this->ledgerOf($created), $response->latestLedger);
        $this->assertSame($keys, array_column($response->entries, 'key'));
        [$codeEntry, $instanceEntry] = $response->entries;
        $this->assertSame($this->ledgerOf($uploaded), $codeEntry->lastModifiedLedgerSeq);
        $this->assertSame($wasm, $codeEntry->getLedgerEntryDataXdr()->contractCode?->code->value);
        $this->assertSame($this->ledgerOf($created), $instanceEntry->lastModifiedLedgerSeq);
        $this->assertSame(
            $wasmId,
            $instanceEntry->getLedgerEntryDataXdr()->contractData?->val->instance?->executable->wasmIdHex,
        );
        $this->assertEquals($instanceEntry, $this->server->getContractData(
            $contractId,
            XdrSCVal::forLedgerKeyContractInstance(),
            XdrContractDataDurability::PERSISTENT(),
        ));

        $friend = XdrSCVal::forSymbol('friend');
        $invoked = $this->sendHostFunction(new InvokeContractHostFunction($contractId, 'hello', [$friend]));
        $this->assertSame(
            ['Hello', 'friend'],
            array_map(static fn(XdrSCVal $value) => $value->sym, $invoked->getResultValue()?->getVec()),
        );

        $diagnosticEvents = $this->findInTransactionPages($invoked)->diagnosticEventsXdr;
        $this->assertNotEmpty($diagnosticEvents);
        foreach ($diagnosticEvents as $eventXdr) {
            $this->assertSame($eventXdr, XdrDiagnosticEvent::fromBase64Xdr($eventXdr)->toBase64Xdr());
        }

        foreach ([$uploaded, $created, $invoked] as $response) {
            $this->assertSame(
                $response->resultMetaXdr,
                XdrTransactionMeta::fromBase64Xdr($response->resultMetaXdr)->toBase64Xdr(),
            );
        }

        $this->assertSame(
            'HostFunctionTypeHostFunctionTypeUploadContractWasm',
            $this->horizonOperation($uploaded)->function,
        );
        $this->assertSame(
            'HostFunctionTypeHostFunctionTypeCreateContract',
            $this->horizonOperation($created)->function,
        );
        $invokeOperation = $this->horizonOperation($invoked);
        $this->assertSame('HostFunctionTypeHostFunctionTypeInvokeContract', $invokeOperation->function);
        $parameters = $invokeOperation->getParameters()?->toArray();
        $this->assertSame(['Address', 'Sym', 'Sym'], array_column($parameters, 'type'));
        $this->assertSame([
            Address::fromContractId($contractId)->toXdrSCVal()->toBase64Xdr(),
            XdrSCVal::forSymbol('hello')->toBase64Xdr(),
            $friend->toBase64Xdr(),
        ], array_column($parameters, 'value'));
    }

    public function testCreateContractWithConstructor(): void
    {
        $wasm = file_get_contents(self::WASM_DIR . 'soroban_token_contract.wasm');
        $wasmId = $this->sendHostFunction(new UploadContractWasmHostFunction($wasm))->getWasmId();
        $this->assertNotNull($wasmId);
        $admin = Address::fromAccountId(self::$source->getAccountId());
        $contractId = $this->sendHostFunction(new CreateContractWithConstructorHostFunction($admin, $wasmId, [
            $admin->toXdrSCVal(),
            XdrSCVal::forU32(8),
            XdrSCVal::forString('Test Token'),
            XdrSCVal::forString('TTK'),
        ]))->getCreatedContractId();
        $this->assertNotNull($contractId);

        $this->assertSame(8, $this->simulatedValue($contractId, 'decimals')->u32);
        $this->assertSame('Test Token', $this->simulatedValue($contractId, 'name')->str);
        $this->assertSame('TTK', $this->simulatedValue($contractId, 'symbol')->str);
    }

    public function testDeployAssetContract(): void
    {
        $issuerId = self::$source->getAccountId();
        $asset = new AssetTypeCreditAlphanum4('IOM', $issuerId);
        $response = $this->sendHostFunction(new DeploySACWithAssetHostFunction($asset));
        $this->assertSame(
            $asset->getContractId($this->network),
            StrKey::encodeContractIdHex($response->getCreatedContractId()),
        );
        $this->assertSame(
            'HostFunctionTypeHostFunctionTypeCreateContract',
            $this->horizonOperation($response)->function,
        );

        // An argument list, also an empty one, selects CREATE_CONTRACT_V2.
        $assetV2 = new AssetTypeCreditAlphanum12('IOMSACV2', $issuerId);
        $operation = self::operation(new DeploySACWithAssetHostFunction($assetV2, []));
        $hostFunction = $operation->toOperationBody()->getInvokeHostFunctionOperation()?->hostFunction;
        $this->assertSame(XdrHostFunctionType::HOST_FUNCTION_TYPE_CREATE_CONTRACT_V2, $hostFunction?->type->value);
        $this->assertSame([], $hostFunction->createContractV2?->constructorArgs);
        $this->assertSame(
            $assetV2->getContractId($this->network),
            StrKey::encodeContractIdHex($this->simulateAndSend($operation, self::$source)->getCreatedContractId()),
        );
    }

    public function testExtendFootprintTtl(): void
    {
        $keys = $this->lifetimeKeys();
        $before = $this->server->getLedgerEntries(array_values($keys));
        $longestLifetime = max(array_column($before->entries, 'liveUntilLedgerSeq')) - $before->latestLedger;
        // The network ignores a value that does not reach beyond the current lifetime.
        $extendTo = $longestLifetime + 10000;

        $transaction = $this->buildTransaction(
            (new ExtendFootprintTTLOperationBuilder($extendTo))->build(),
            self::$source,
        );
        $transaction->setSorobanTransactionData(self::footprintData(readOnly: [
            XdrLedgerKey::fromBase64Xdr($keys['code']),
            XdrLedgerKey::fromBase64Xdr($keys['instance']),
        ]));
        $response = $this->signAndSend($transaction, $this->simulate($transaction), self::$source);

        $liveUntil = $this->ledgerOf($response) + $extendTo;
        $this->assertSame(
            [$liveUntil, $liveUntil],
            array_column($this->server->getLedgerEntries(array_values($keys))->entries, 'liveUntilLedgerSeq'),
        );
    }

    /**
     * Restores a live entry. The shortest lifetime of a persistent entry is about seven days, so
     * no entry of a test run is archived.
     */
    public function testRestoreFootprint(): void
    {
        $codeKey = $this->lifetimeKeys()['code'];
        $before = $this->server->getLedgerEntries([$codeKey]);
        $liveUntil = $before->entries[0]->liveUntilLedgerSeq;
        $this->assertGreaterThan($before->latestLedger, $liveUntil);

        $transaction = $this->buildTransaction((new RestoreFootprintOperationBuilder())->build(), self::$source);
        $transaction->setSorobanTransactionData(self::footprintData(
            readWrite: [XdrLedgerKey::fromBase64Xdr($codeKey)],
        ));
        $simulation = $this->simulate($transaction);
        // The simulation keeps only archived entries in the footprint.
        $this->assertSame([], $simulation->transactionData->resources->footprint->readWrite);
        $this->signAndSend($transaction, $simulation, self::$source);

        $this->assertSame($liveUntil, $this->server->getLedgerEntries([$codeKey])->entries[0]->liveUntilLedgerSeq);
    }

    public function testGetEvents(): void
    {
        $contractId = self::deployContract('soroban_events_contract.wasm', self::$source)->getContractId();
        $increment = new InvokeContractHostFunction($contractId, 'increment');
        $transaction = $this->buildTransaction(self::operation($increment), self::$source);
        $simulation = $this->simulateHostFunction($transaction);
        $contractEvents = array_values(array_filter(
            array_map(static fn(string $xdr) => XdrDiagnosticEvent::fromBase64Xdr($xdr)->event, $simulation->events),
            static fn($event) => $event->type->value === XdrContractEventType::CONTRACT_EVENT_TYPE_CONTRACT,
        ));
        $topics = [XdrSCVal::forSymbol('COUNTER')->toBase64Xdr(), XdrSCVal::forSymbol('increment')->toBase64Xdr()];
        $this->assertCount(1, $contractEvents);
        $this->assertSame(
            $topics,
            array_map(static fn(XdrSCVal $topic) => $topic->toBase64Xdr(), $contractEvents[0]->body->v0?->topics),
        );
        $this->assertSame(1, $contractEvents[0]->body->v0->data->u32);

        $first = $this->signAndSend($transaction, $simulation, self::$source);
        $second = $this->sendHostFunction($increment);

        $filters = new EventFilters(new EventFilter(
            'contract',
            [$contractId],
            new TopicFilters(new TopicFilter(['*', $topics[1]])),
        ));
        $firstPage = $this->server->getEvents(new GetEventsRequest(
            startLedger: $this->ledgerOf($first),
            // The end ledger is exclusive, so the range holds both events.
            endLedger: $this->ledgerOf($second) + 1,
            filters: $filters,
            paginationOptions: new PaginationOptions(limit: 1),
        ));
        $this->assertHoldsCounterEvent($firstPage, $first, $contractId, $topics, 1);
        $this->assertGreaterThan(0, $firstPage->oldestLedger);
        $this->assertGreaterThan(0, $firstPage->latestLedgerCloseTime);
        $this->assertGreaterThan(0, $firstPage->oldestLedgerCloseTime);
        $this->assertLessThanOrEqual($firstPage->latestLedger, $firstPage->oldestLedger);

        $secondPage = $this->server->getEvents(new GetEventsRequest(
            filters: $filters,
            paginationOptions: new PaginationOptions(cursor: $firstPage->cursor, limit: 1),
        ));
        $this->assertHoldsCounterEvent($secondPage, $second, $contractId, $topics, 2);
    }

    /**
     * @param array<string> $topics Expected topics as base64 XDR
     */
    private function assertHoldsCounterEvent(
        GetEventsResponse $page,
        GetTransactionResponse $invocation,
        string $contractId,
        array $topics,
        int $counter,
    ): void {
        $this->assertNull($page->error);
        $this->assertCount(1, $page->events);
        $event = $page->events[0];
        $this->assertSame($invocation->txHash, $event->txHash);
        $this->assertSame($this->ledgerOf($invocation), $event->ledger);
        $this->assertSame('contract', $event->type);
        $this->assertSame($contractId, $event->contractId);
        $this->assertSame($topics, $event->topic);
        $this->assertSame(XdrSCVal::forU32($counter)->toBase64Xdr(), $event->value);
    }

    private static function operation(HostFunction $function): InvokeHostFunctionOperation
    {
        return (new InvokeHostFunctionOperationBuilder($function))->build();
    }

    private function sendHostFunction(HostFunction $function): GetTransactionResponse
    {
        return $this->simulateAndSend(self::operation($function), self::$source);
    }

    /**
     * Returns what a contract function without arguments returns in a simulation.
     */
    private function simulatedValue(string $contractId, string $functionName): XdrSCVal
    {
        $operation = self::operation(new InvokeContractHostFunction($contractId, $functionName));
        $simulation = $this->simulateHostFunction($this->buildTransaction($operation, self::$source));
        return $simulation->results->toArray()[0]->getResultValue();
    }

    /**
     * Returns the hello contract with a random custom section. The network stores code by its hash,
     * and the section gives each upload a hash of its own.
     */
    private static function helloContractWithNewCode(): string
    {
        return file_get_contents(self::WASM_DIR . 'soroban_hello_world_contract.wasm')
            . TestUtils::wasmCustomSection('test_run', random_bytes(16));
    }

    /**
     * Returns the ledger keys of the contract the lifetime tests share. The first call deploys it, with
     * new code, because the network limits the lifetime that repeated runs add to the same code.
     *
     * @return array{code: string, instance: string}
     */
    private function lifetimeKeys(): array
    {
        if (self::$lifetimeKeys === null) {
            $wasm = self::helloContractWithNewCode();
            $wasmId = $this->sendHostFunction(new UploadContractWasmHostFunction($wasm))->getWasmId();
            $deployer = Address::fromAccountId(self::$source->getAccountId());
            $created = $this->sendHostFunction(new CreateContractHostFunction($deployer, $wasmId));
            self::$lifetimeKeys = [
                'code' => XdrLedgerKey::forContractCode(hex2bin($wasmId))->toBase64Xdr(),
                'instance' => XdrLedgerKey::forContractData(
                    Address::fromContractId($created->getCreatedContractId())->toXdr(),
                    XdrSCVal::forLedgerKeyContractInstance(),
                    XdrContractDataDurability::PERSISTENT(),
                )->toBase64Xdr(),
            ];
        }
        return self::$lifetimeKeys;
    }

    /**
     * Returns transaction data that names only the footprint; the simulation fills in resources and fee.
     *
     * @param array<XdrLedgerKey> $readOnly
     * @param array<XdrLedgerKey> $readWrite
     */
    private static function footprintData(array $readOnly = [], array $readWrite = []): XdrSorobanTransactionData
    {
        $resources = new XdrSorobanResources(new XdrLedgerFootprint($readOnly, $readWrite), 0, 0, 0);
        return new XdrSorobanTransactionData(new XdrSorobanTransactionDataExt(0), $resources, 0);
    }

    /**
     * Finds a transaction in the getTransactions() pages that start at its ledger. A page holds at most
     * 200 transactions, and the ledger can hold more.
     */
    private function findInTransactionPages(GetTransactionResponse $response): TransactionInfo
    {
        $maxPages = 5;
        $request = new GetTransactionsRequest(
            startLedger: $this->ledgerOf($response),
            paginationOptions: new PaginationOptions(limit: 200),
        );
        for ($page = 0; $page < $maxPages; $page++) {
            $transactionsPage = $this->server->getTransactions($request);
            $this->assertNull($transactionsPage->error, $transactionsPage->error->message ?? '');
            $this->assertNotNull($transactionsPage->transactions);
            foreach ($transactionsPage->transactions as $transaction) {
                if ($transaction->txHash === $response->txHash) {
                    return $transaction;
                }
            }
            $request = new GetTransactionsRequest(
                paginationOptions: new PaginationOptions(cursor: $transactionsPage->cursor, limit: 200),
            );
        }
        $this->fail("getTransactions() did not list {$response->txHash} within {$maxPages} pages");
    }

    /**
     * Returns the only operation of a transaction from Horizon, after a check of the envelope Horizon holds.
     */
    private function horizonOperation(GetTransactionResponse $response): InvokeHostFunctionOperationResponse
    {
        $transaction = $this->sdk->requestTransaction($response->txHash);
        $this->assertSame(1, $transaction->getOperationCount());
        $this->assertSame($response->envelopeXdr, $transaction->getEnvelopeXdr()->toBase64Xdr());
        $operations = $this->sdk->operations()->forTransaction($response->txHash)->execute()->getOperations()->toArray();
        $this->assertCount(1, $operations);
        $this->assertInstanceOf(InvokeHostFunctionOperationResponse::class, $operations[0]);
        return $operations[0];
    }
}
