<?php declare(strict_types=1);

// Copyright 2026 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDKTests\Unit\Soroban;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Soneso\StellarSDK\Crypto\StrKey;
use Soneso\StellarSDK\Soroban\Address;
use Soneso\StellarSDK\Soroban\Exceptions\SorobanRpcException;
use Soneso\StellarSDK\Soroban\Requests\GetEventsRequest;
use Soneso\StellarSDK\Soroban\Requests\GetLedgersRequest;
use Soneso\StellarSDK\Soroban\Requests\GetTransactionsRequest;
use Soneso\StellarSDK\Soroban\Requests\SimulateTransactionRequest;
use Soneso\StellarSDK\Soroban\Requests\PaginationOptions;
use Soneso\StellarSDK\Soroban\Responses\GetEventsResponse;
use Soneso\StellarSDK\Soroban\Responses\GetFeeStatsResponse;
use Soneso\StellarSDK\Soroban\Responses\GetHealthResponse;
use Soneso\StellarSDK\Soroban\Responses\GetLatestLedgerResponse;
use Soneso\StellarSDK\Soroban\Responses\GetLedgerEntriesResponse;
use Soneso\StellarSDK\Soroban\Responses\GetLedgersResponse;
use Soneso\StellarSDK\Soroban\Responses\GetNetworkResponse;
use Soneso\StellarSDK\Soroban\Responses\GetTransactionResponse;
use Soneso\StellarSDK\Soroban\Responses\GetTransactionsResponse;
use Soneso\StellarSDK\Soroban\Responses\GetVersionInfoResponse;
use Soneso\StellarSDK\Soroban\Responses\SendTransactionResponse;
use Soneso\StellarSDK\Soroban\Responses\SimulateTransactionResponse;
use Soneso\StellarSDK\Soroban\Responses\SorobanRpcErrorResponse;
use Soneso\StellarSDK\Soroban\SorobanServer;
use Soneso\StellarSDK\Transaction;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\TransactionBuilder;
use Soneso\StellarSDK\Account;
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\Xdr\XdrContractCodeEntry;
use Soneso\StellarSDK\Xdr\XdrContractCodeEntryExt;
use Soneso\StellarSDK\Xdr\XdrContractDataEntry;
use Soneso\StellarSDK\Xdr\XdrContractExecutable;
use Soneso\StellarSDK\Xdr\XdrDataValueMandatory;
use Soneso\StellarSDK\Xdr\XdrExtensionPoint;
use Soneso\StellarSDK\Xdr\XdrLedgerEntryData;
use Soneso\StellarSDK\Xdr\XdrLedgerEntryType;
use Soneso\StellarSDK\Xdr\XdrLedgerKey;
use Soneso\StellarSDK\Xdr\XdrSCContractInstance;
use Soneso\StellarSDK\Xdr\XdrSCMapEntry;
use Soneso\StellarSDK\Xdr\XdrSCEnvMetaEntry;
use Soneso\StellarSDK\Xdr\XdrSCEnvMetaEntryInterfaceVersion;
use Soneso\StellarSDK\Xdr\XdrSCEnvMetaKind;
use Soneso\StellarSDK\Xdr\XdrSCSpecEntry;
use Soneso\StellarSDK\Xdr\XdrSCSpecEntryKind;
use Soneso\StellarSDK\Xdr\XdrSCSpecFunctionV0;
use Soneso\StellarSDK\Xdr\XdrSCSpecType;
use Soneso\StellarSDK\Xdr\XdrSCSpecTypeDef;
use Soneso\StellarSDK\Xdr\XdrSCVal;
use Soneso\StellarSDK\Xdr\XdrSCValType;
use Soneso\StellarSDK\Xdr\XdrContractDataDurability;
use Soneso\StellarSDK\PaymentOperationBuilder;
use Soneso\StellarSDK\Asset;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use phpseclib3\Math\BigInteger;
use Soneso\StellarSDKTests\TestUtils;

/**
 * Unit tests for SorobanServer class
 *
 * Tests all public methods of the SorobanServer class using mocked HTTP responses,
 * served by a Guzzle client that the tests pass to the SorobanServer constructor.
 */
class SorobanServerTest extends TestCase
{
    private const TEST_ENDPOINT = 'https://soroban-testnet.stellar.org';
    private const TEST_ACCOUNT_ID = 'GAAZI4TCR3TY5OJHCTJC2A4QSY6CJWJH5IAJTGKIN2ER7LBNVKOCCWN7';
    private const TEST_CONTRACT_ID = 'CAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD2KM';
    private const TEST_WASM_ID = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';
    private const TEST_TRANSACTION_HASH = 'a12b3c4d5e6f7890abcdef1234567890abcdef1234567890abcdef1234567890';
    private const TEST_OWNER_CONTRACT_ID_HEX = 'c0decafec0decafec0decafec0decafec0decafec0decafec0decafec0decafe';
    private const TEST_EXECUTABLE_TAG = 'token-v1';

    /**
     * Helper method to create a mocked SorobanServer with predefined responses
     * The server sends its requests through a Guzzle client backed by a mock handler.
     * When a history container is passed, every request the server sends is recorded into it.
     */
    private function createMockedSorobanServer(array $responses, array &$requestHistory = []): SorobanServer
    {
        $mock = new MockHandler($responses);
        $handlerStack = HandlerStack::create($mock);
        $handlerStack->push(Middleware::history($requestHistory));
        return new SorobanServer(self::TEST_ENDPOINT, new Client(['handler' => $handlerStack]));
    }

    /**
     * Helper method to create a sample transaction for testing
     */
    private function createSampleTransaction(): Transaction
    {
        $sourceAccount = new Account(self::TEST_ACCOUNT_ID, new BigInteger('123456789'));
        $paymentOp = (new PaymentOperationBuilder(
            'GBVKI23OQZCANDUZ2SI7XU7W6ICYKYT74JBXDD2CYRDAFZHZNRPASSQK',
            Asset::native(),
            '10'
        ))->build();

        $builder = new TransactionBuilder($sourceAccount);
        $builder->addOperation($paymentOp);
        $builder->setMaxOperationFee(100);
        return $builder->build();
    }

    // getHealth() Tests

    public function testGetHealthSuccess(): void
    {
        // Full v27.1.0+ response shape: the ledger close times are int64 values
        // serialized as JSON strings.
        $mockResponse = new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [
                'status' => 'healthy',
                'ledgerRetentionWindow' => 17280,
                'oldestLedger' => 100000,
                'oldestLedgerCloseTime' => '1783345758',
                'latestLedger' => 117280,
                'latestLedgerCloseTime' => '1783951566'
            ]
        ]));

        $server = $this->createMockedSorobanServer([$mockResponse]);
        $response = $server->getHealth();

        $this->assertInstanceOf(GetHealthResponse::class, $response);
        $this->assertEquals('healthy', $response->getStatus());
        $this->assertEquals(17280, $response->getLedgerRetentionWindow());
        $this->assertEquals(100000, $response->getOldestLedger());
        $this->assertEquals(117280, $response->getLatestLedger());
        $this->assertSame('1783951566', $response->getLatestLedgerCloseTime());
        $this->assertSame('1783345758', $response->getOldestLedgerCloseTime());
        $this->assertNull($response->error);
    }

    public function testGetHealthCloseTimesNullWhenAbsent(): void
    {
        // RPC servers below v27.1.0 do not return the ledger close-time fields.
        $mockResponse = new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [
                'status' => 'healthy',
                'ledgerRetentionWindow' => 17280,
                'oldestLedger' => 100000,
                'latestLedger' => 117280
            ]
        ]));

        $server = $this->createMockedSorobanServer([$mockResponse]);
        $response = $server->getHealth();

        $this->assertInstanceOf(GetHealthResponse::class, $response);
        $this->assertEquals('healthy', $response->getStatus());
        $this->assertNull($response->getLatestLedgerCloseTime());
        $this->assertNull($response->getOldestLedgerCloseTime());
        $this->assertNull($response->error);
    }

    public function testGetHealthError(): void
    {
        $mockResponse = new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'error' => [
                'code' => -32603,
                'message' => 'Internal error',
                'data' => ['details' => 'Health check failed']
            ]
        ]));

        $server = $this->createMockedSorobanServer([$mockResponse]);
        $response = $server->getHealth();

        $this->assertInstanceOf(GetHealthResponse::class, $response);
        $this->assertNotNull($response->error);
        $this->assertEquals(-32603, $response->error->getCode());
        $this->assertEquals('Internal error', $response->error->getMessage());
    }

    // getNetwork() Tests

    public function testGetNetworkSuccess(): void
    {
        $mockResponse = new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [
                'friendbotUrl' => 'https://friendbot.stellar.org',
                'passphrase' => 'Test SDF Network ; September 2015',
                'protocolVersion' => 21
            ]
        ]));

        $server = $this->createMockedSorobanServer([$mockResponse]);
        $response = $server->getNetwork();

        $this->assertInstanceOf(GetNetworkResponse::class, $response);
        $this->assertEquals('https://friendbot.stellar.org', $response->getFriendbotUrl());
        $this->assertEquals('Test SDF Network ; September 2015', $response->getPassphrase());
        $this->assertEquals(21, $response->getProtocolVersion());
        $this->assertNull($response->error);
    }

    public function testGetNetworkError(): void
    {
        $mockResponse = new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'error' => [
                'code' => -32600,
                'message' => 'Invalid Request'
            ]
        ]));

        $server = $this->createMockedSorobanServer([$mockResponse]);
        $response = $server->getNetwork();

        $this->assertInstanceOf(GetNetworkResponse::class, $response);
        $this->assertNotNull($response->error);
        $this->assertEquals(-32600, $response->error->getCode());
    }

    // getLatestLedger() Tests

    public function testGetLatestLedgerSuccess(): void
    {
        $mockResponse = new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [
                'id' => 'ledger_id_123',
                'protocolVersion' => 21,
                'sequence' => 123456
            ]
        ]));

        $server = $this->createMockedSorobanServer([$mockResponse]);
        $response = $server->getLatestLedger();

        $this->assertInstanceOf(GetLatestLedgerResponse::class, $response);
        $this->assertEquals('ledger_id_123', $response->getId());
        $this->assertEquals(21, $response->getProtocolVersion());
        $this->assertEquals(123456, $response->getSequence());
        $this->assertNull($response->error);
    }

    public function testGetLatestLedgerError(): void
    {
        $mockResponse = new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'error' => [
                'code' => -32603,
                'message' => 'Internal error'
            ]
        ]));

        $server = $this->createMockedSorobanServer([$mockResponse]);
        $response = $server->getLatestLedger();

        $this->assertInstanceOf(GetLatestLedgerResponse::class, $response);
        $this->assertNotNull($response->error);
    }

    // getLedgerEntries() Tests

    public function testGetLedgerEntriesSuccess(): void
    {
        $mockResponse = new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [
                'entries' => [
                    [
                        'key' => 'AAAABgAAAAA=',
                        'xdr' => 'AAAABgAAAAE=',
                        'extXdr' => 'AAAAAA==',
                        'lastModifiedLedgerSeq' => 123456
                    ]
                ],
                'latestLedger' => 123456
            ]
        ]));

        $server = $this->createMockedSorobanServer([$mockResponse]);
        $response = $server->getLedgerEntries(['AAAABgAAAAA=']);

        $this->assertInstanceOf(GetLedgerEntriesResponse::class, $response);
        $this->assertNotNull($response->entries);
        $this->assertCount(1, $response->entries);
        $this->assertSame('AAAAAA==', $response->entries[0]->ext);
        $this->assertEquals(123456, $response->getLatestLedger());
        $this->assertNull($response->error);
    }

    public function testGetLedgerEntriesEmpty(): void
    {
        $mockResponse = new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [
                'entries' => [],
                'latestLedger' => 123456
            ]
        ]));

        $server = $this->createMockedSorobanServer([$mockResponse]);
        $response = $server->getLedgerEntries(['NONEXISTENT']);

        $this->assertInstanceOf(GetLedgerEntriesResponse::class, $response);
        $this->assertIsArray($response->entries);
        $this->assertCount(0, $response->entries);
    }

    // getTransaction() Tests

    public function testGetTransactionSuccess(): void
    {
        $mockResponse = new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [
                'status' => 'SUCCESS',
                'latestLedger' => 123456,
                'latestLedgerCloseTime' => '1234567890',
                'oldestLedger' => 123400,
                'oldestLedgerCloseTime' => '1234567800',
                'ledger' => 123450,
                'createdAt' => '1234567850',
                'applicationOrder' => 1,
                'feeBump' => false,
                'envelopeXdr' => 'AAAAAgAAAAA=',
                'resultXdr' => 'AAAAAAAAAGQAAAAAAAAAAQAAAAAAAAABAAAAAAAAAAA=',
                'resultMetaXdr' => 'AAAAAwAAAAA='
            ]
        ]));

        $server = $this->createMockedSorobanServer([$mockResponse]);
        $response = $server->getTransaction(self::TEST_TRANSACTION_HASH);

        $this->assertInstanceOf(GetTransactionResponse::class, $response);
        $this->assertEquals('SUCCESS', $response->getStatus());
        $this->assertEquals(123456, $response->getLatestLedger());
        $this->assertEquals('1234567890', $response->getLatestLedgerCloseTime());
        $this->assertNull($response->error);
    }

    public function testGetTransactionNotFound(): void
    {
        $mockResponse = new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [
                'status' => 'NOT_FOUND',
                'latestLedger' => 123456,
                'latestLedgerCloseTime' => '1234567890',
                'oldestLedger' => 123400,
                'oldestLedgerCloseTime' => '1234567800'
            ]
        ]));

        $server = $this->createMockedSorobanServer([$mockResponse]);
        $response = $server->getTransaction('nonexistent_hash');

        $this->assertInstanceOf(GetTransactionResponse::class, $response);
        $this->assertEquals('NOT_FOUND', $response->getStatus());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('getTransactionClientTimeouts')]
    public function testGetTransactionWithTimeoutRespectsClientTimeouts(array $limits, float $timeout, float $connectTimeout): void
    {
        $mock = new MockHandler([new Response(200, [], '{"result":{"status":"SUCCESS"}}')]);
        $server = new SorobanServer(self::TEST_ENDPOINT, new Client(['handler' => $mock] + $limits));
        $this->assertSame(GetTransactionResponse::STATUS_SUCCESS, $server->getTransactionWithTimeout('hash', 100.0)->status);
        $options = $mock->getLastOptions();
        $this->assertArrayHasKey('timeout', $options);
        $this->assertArrayHasKey('connect_timeout', $options);
        $this->assertSame($timeout, $options['timeout']);
        $this->assertSame($connectTimeout, $options['connect_timeout']);
    }

    public static function getTransactionClientTimeouts(): array
    {
        return [
            'tighter client' => [['timeout' => 5.0, 'connect_timeout' => 2.0], 5.0, 2.0],
            'no client limits' => [[], 100.0, 100.0],
            'looser client' => [['timeout' => 200.0, 'connect_timeout' => 150.0], 100.0, 100.0],
        ];
    }

    public function testGetTransactionOneArgumentOverrideKeepsClientTimeouts(): void
    {
        $mock = new MockHandler([new Response(200, [], '{"result":{"status":"SUCCESS"}}')]);
        $client = new Client(['handler' => $mock, 'timeout' => 9.0, 'connect_timeout' => 8.0]);
        $server = new class(self::TEST_ENDPOINT, $client) extends SorobanServer {
            public function getTransaction(string $transactionId): GetTransactionResponse
            {
                return parent::getTransaction($transactionId);
            }
        };
        $this->assertSame(GetTransactionResponse::STATUS_SUCCESS, $server->getTransaction('hash')->status);
        $this->assertSame(9.0, $mock->getLastOptions()['timeout']);
        $this->assertSame(8.0, $mock->getLastOptions()['connect_timeout']);
    }

    // getTransactions() Tests

    public function testGetTransactionsSuccess(): void
    {
        $mockResponse = new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [
                'transactions' => [
                    [
                        'status' => 'SUCCESS',
                        'ledger' => 123450,
                        'createdAt' => '1234567850',
                        'applicationOrder' => 1,
                        'feeBump' => false,
                        'envelopeXdr' => 'AAAAAgAAAAA=',
                        'resultXdr' => 'AAAAAAAAAGQ=',
                        'resultMetaXdr' => 'AAAAAwAAAAA='
                    ]
                ],
                'latestLedger' => 123456,
                'latestLedgerCloseTimestamp' => 1234567890,
                'oldestLedger' => 123400,
                'oldestLedgerCloseTimestamp' => 1234567800,
                'cursor' => 'cursor123'
            ]
        ]));

        $paginationOptions = new PaginationOptions(null, 10);
        $request = new GetTransactionsRequest(123400, $paginationOptions);

        $server = $this->createMockedSorobanServer([$mockResponse]);
        $response = $server->getTransactions($request);

        $this->assertInstanceOf(GetTransactionsResponse::class, $response);
        $this->assertNotNull($response->transactions);
        $this->assertCount(1, $response->transactions);
        $this->assertEquals(123456, $response->latestLedger);
        $this->assertNull($response->error);
    }

    // getEvents() Tests

    public function testGetEventsSuccess(): void
    {
        $mockResponse = new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [
                'events' => [
                    [
                        'type' => 'contract',
                        'ledger' => 123450,
                        'ledgerClosedAt' => '2024-01-20T12:00:00Z',
                        'contractId' => self::TEST_CONTRACT_ID,
                        'id' => 'event_id_1',
                        'pagingToken' => 'token_1',
                        'topic' => ['AAAADwAAAAdmbl9jYWxs'],
                        'value' => 'AAAABQAAAAk=',
                        'txHash' => self::TEST_TRANSACTION_HASH
                    ]
                ],
                'latestLedger' => 123456
            ]
        ]));

        $request = new GetEventsRequest(123400, 123500);
        $server = $this->createMockedSorobanServer([$mockResponse]);
        $response = $server->getEvents($request);

        $this->assertInstanceOf(GetEventsResponse::class, $response);
        $this->assertNotNull($response->events);
        $this->assertCount(1, $response->events);
        $this->assertEquals(123456, $response->getLatestLedger());
        $this->assertNull($response->error);
    }

    // getFeeStats() Tests

    public function testGetFeeStatsSuccess(): void
    {
        $mockResponse = new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [
                'sorobanInclusionFee' => [
                    'max' => '1000',
                    'min' => '100',
                    'mode' => '500',
                    'p10' => '200',
                    'p20' => '300',
                    'p30' => '350',
                    'p40' => '400',
                    'p50' => '500',
                    'p60' => '600',
                    'p70' => '700',
                    'p80' => '800',
                    'p90' => '900',
                    'p95' => '950',
                    'p99' => '990',
                    'transactionCount' => '100',
                    'ledgerCount' => 20
                ],
                'inclusionFee' => [
                    'max' => '2000',
                    'min' => '200',
                    'mode' => '1000',
                    'p10' => '400',
                    'p20' => '600',
                    'p30' => '700',
                    'p40' => '800',
                    'p50' => '1000',
                    'p60' => '1200',
                    'p70' => '1400',
                    'p80' => '1600',
                    'p90' => '1800',
                    'p95' => '1900',
                    'p99' => '1980',
                    'transactionCount' => '200',
                    'ledgerCount' => 20
                ],
                'latestLedger' => 123456
            ]
        ]));

        $server = $this->createMockedSorobanServer([$mockResponse]);
        $response = $server->getFeeStats();

        $this->assertInstanceOf(GetFeeStatsResponse::class, $response);
        $this->assertNotNull($response->sorobanInclusionFee);
        $this->assertNotNull($response->inclusionFee);
        $this->assertEquals('1000', $response->sorobanInclusionFee->max);
        $this->assertEquals('100', $response->sorobanInclusionFee->min);
        $this->assertEquals(123456, $response->latestLedger);
        $this->assertNull($response->error);
    }

    // getVersionInfo() Tests

    public function testGetVersionInfoSuccess(): void
    {
        $mockResponse = new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [
                'version' => '21.0.0',
                'commitHash' => 'abc123def456',
                'buildTimestamp' => '2024-01-15T10:00:00Z',
                'captiveCoreVersion' => '21.0.0',
                'protocolVersion' => 21
            ]
        ]));

        $server = $this->createMockedSorobanServer([$mockResponse]);
        $response = $server->getVersionInfo();

        $this->assertInstanceOf(GetVersionInfoResponse::class, $response);
        $this->assertEquals('21.0.0', $response->version);
        $this->assertEquals('abc123def456', $response->commitHash);
        $this->assertEquals('2024-01-15T10:00:00Z', $response->buildTimeStamp);
        $this->assertEquals('21.0.0', $response->captiveCoreVersion);
        $this->assertEquals(21, $response->protocolVersion);
        $this->assertNull($response->error);
    }

    // simulateTransaction() Tests

    public function testSimulateTransactionSuccess(): void
    {
        $mockResponse = new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [
                'minResourceFee' => '100',
                'latestLedger' => 123456,
                'results' => [
                    [
                        'auth' => [],
                        'xdr' => 'AAAAAwAAAAA='
                    ]
                ]
            ]
        ]));

        $transaction = $this->createSampleTransaction();
        $request = new SimulateTransactionRequest($transaction);

        $server = $this->createMockedSorobanServer([$mockResponse]);
        $response = $server->simulateTransaction($request);

        $this->assertInstanceOf(SimulateTransactionResponse::class, $response);
        $this->assertEquals(100, $response->minResourceFee);
        $this->assertEquals(123456, $response->latestLedger);
        $this->assertNotNull($response->results);
        $this->assertEquals(1, $response->results->count());
        $this->assertNull($response->error);
    }

    public function testSimulateTransactionError(): void
    {
        $mockResponse = new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [
                'error' => 'Transaction simulation failed',
                'latestLedger' => 123456
            ]
        ]));

        $transaction = $this->createSampleTransaction();
        $request = new SimulateTransactionRequest($transaction);

        $server = $this->createMockedSorobanServer([$mockResponse]);
        $response = $server->simulateTransaction($request);

        $this->assertInstanceOf(SimulateTransactionResponse::class, $response);
        $this->assertEquals('Transaction simulation failed', $response->resultError);
    }

    // sendTransaction() Tests

    public function testSendTransactionSuccess(): void
    {
        $mockResponse = new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [
                'status' => 'PENDING',
                'hash' => self::TEST_TRANSACTION_HASH,
                'latestLedger' => 123456,
                'latestLedgerCloseTime' => '1234567890'
            ]
        ]));

        $transaction = $this->createSampleTransaction();
        $server = $this->createMockedSorobanServer([$mockResponse]);
        $response = $server->sendTransaction($transaction);

        $this->assertInstanceOf(SendTransactionResponse::class, $response);
        $this->assertEquals('PENDING', $response->getStatus());
        $this->assertEquals(self::TEST_TRANSACTION_HASH, $response->getHash());
        $this->assertEquals(123456, $response->getLatestLedger());
        $this->assertNull($response->error);
    }

    public function testSendTransactionDuplicate(): void
    {
        $mockResponse = new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [
                'status' => 'DUPLICATE',
                'hash' => self::TEST_TRANSACTION_HASH,
                'latestLedger' => 123456,
                'latestLedgerCloseTime' => '1234567890'
            ]
        ]));

        $transaction = $this->createSampleTransaction();
        $server = $this->createMockedSorobanServer([$mockResponse]);
        $response = $server->sendTransaction($transaction);

        $this->assertInstanceOf(SendTransactionResponse::class, $response);
        $this->assertEquals('DUPLICATE', $response->getStatus());
    }

    // getLedgers() Tests

    public function testGetLedgersSuccess(): void
    {
        $mockResponse = new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [
                'ledgers' => [
                    [
                        'hash' => 'ledger_hash_123',
                        'sequence' => 123450,
                        'ledgerCloseTime' => '1234567850',
                        'headerXdr' => 'AAAABgAAAAA=',
                        'metadataXdr' => 'AAAAAwAAAAA='
                    ]
                ],
                'latestLedger' => 123456,
                'oldestLedger' => 123400,
                'cursor' => 'cursor123'
            ]
        ]));

        $paginationOptions = new PaginationOptions(null, 10);
        $request = new GetLedgersRequest(123400, $paginationOptions);

        $server = $this->createMockedSorobanServer([$mockResponse]);
        $response = $server->getLedgers($request);

        $this->assertInstanceOf(GetLedgersResponse::class, $response);
        $this->assertNotNull($response->ledgers);
        $this->assertCount(1, $response->ledgers);
        $this->assertEquals(123456, $response->getLatestLedger());
        $this->assertEquals(123400, $response->getOldestLedger());
        $this->assertNull($response->error);
    }

    // getAccount() Tests

    public function testGetAccountSuccess(): void
    {
        // Valid account entry XDR with proper structure
        $accountXdr = 'AAAAAAAAAACPKa/Vp1t+FMYwKPTSEcxhN/V7mPCMmEzEGhDwl+DKwwAAAAAAAHOQAAAAAAAAAAEAAAAAAAAAAAAAAAAAAAAAAQAAAAAAAAAAAAABAAAAAAAAAAAAAAAAAAAAAAAAAAIAAAAAAAAAAAAAAAAAAAADAAAAAAAAAAAAAAwcAAAAAA==';

        $mockResponse = new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [
                'entries' => [
                    [
                        'key' => 'AAAABgAAAAA=',
                        'xdr' => $accountXdr,
                        'lastModifiedLedgerSeq' => 123456
                    ]
                ],
                'latestLedger' => 123456
            ]
        ]));

        $server = $this->createMockedSorobanServer([$mockResponse]);
        $account = $server->getAccount(self::TEST_ACCOUNT_ID);

        $this->assertNotNull($account);
        $this->assertSame('GCHSTL6VU5NX4FGGGAUPJUQRZRQTP5L3TDYIZGCMYQNBB4EX4DFMG3PW', $account->getAccountId());
        $this->assertSame('1', $account->getSequenceNumber()->toString());
    }

    public function testGetAccountNotFound(): void
    {
        $mockResponse = new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [
                'entries' => [],
                'latestLedger' => 123456
            ]
        ]));

        $server = $this->createMockedSorobanServer([$mockResponse]);
        $account = $server->getAccount(self::TEST_ACCOUNT_ID);

        $this->assertNull($account);
    }

    // getContractData() Tests

    public function testGetContractDataSuccess(): void
    {
        $mockResponse = new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [
                'entries' => [
                    [
                        'key' => 'AAAABgAAAAA=',
                        'xdr' => 'AAAABgAAAAE=',
                        'lastModifiedLedgerSeq' => 123456
                    ]
                ],
                'latestLedger' => 123456
            ]
        ]));

        // Account and contract addresses inside a vector and a map pass the muxed address guard.
        $key = XdrSCVal::forVec([
            XdrSCVal::forSymbol('test_key'),
            Address::fromAccountId(self::TEST_ACCOUNT_ID)->toXdrSCVal(),
            XdrSCVal::forMap([new XdrSCMapEntry(XdrSCVal::forSymbol('owner'),
                Address::fromContractId(self::TEST_CONTRACT_ID)->toXdrSCVal())]),
        ]);
        $durability = XdrContractDataDurability::PERSISTENT();

        $requestHistory = [];
        $server = $this->createMockedSorobanServer([$mockResponse], $requestHistory);
        $ledgerEntry = $server->getContractData(self::TEST_CONTRACT_ID, $key, $durability);

        $this->assertNotNull($ledgerEntry);
        $contractData = $this->requestedLedgerKey($requestHistory, 0)->contractData;
        $this->assertSame(self::TEST_CONTRACT_ID, $contractData?->contract->toStrKey());
        $this->assertSame($key->toBase64Xdr(), $contractData?->key->toBase64Xdr());
        $this->assertSame($durability->getValue(), $contractData?->durability->getValue());
    }

    public function testGetContractDataRejectsNonContractOwnerAndMuxedKeysBeforeAnyRequest(): void
    {
        $requestHistory = [];
        $server = $this->createMockedSorobanServer([], $requestHistory);
        $contract = 'CA3D5KRYM6CB7OWQ6TWYRR3Z4T7GNZLKERYNZGGA5SOAOPIFY6YQGAXE';
        $muxed = 'WA3D5KRYM6CB7OWQ6TWYRR3Z4T7GNZLKERYNZGGA5SOAOPIFY6YQGAAAAAAAAAPCIA6IG';
        $muxedAccount = 'MA7QYNF7SOWQ3GLR2BGMZEHXAVIRZA4KVWLTJJFC7MGXUA74P7UJUAAAAAAAAAAAACJUQ';
        $prefix = 'The contract data owner must be a contract (C...) address';
        $keyMessage = 'Contract data keys cannot contain muxed account (M...) or muxed contract (W...) addresses';
        $symbol = XdrSCVal::forSymbol('test_key');
        $cases = [
            [$muxed, $symbol, "$prefix, got a muxed contract (W...) address: $muxed; use its base contract (C...) address"],
            [$muxedAccount, $symbol, "$prefix, got a muxed account (M...) address: $muxedAccount"],
            [$contract, XdrSCVal::forVec([$symbol, Address::fromMuxedContractId($muxed)->toXdrSCVal()]), $keyMessage],
            [$contract, XdrSCVal::forMap([new XdrSCMapEntry($symbol,
                Address::fromMuxedAccountId($muxedAccount)->toXdrSCVal())]), $keyMessage],
            [$contract, XdrSCVal::forMap([new XdrSCMapEntry(
                XdrSCVal::forVec([Address::fromMuxedContractId($muxed)->toXdrSCVal()]), $symbol)]), $keyMessage],
        ];
        foreach ($cases as [$owner, $key, $message]) {
            try {
                $server->getContractData($owner, $key, XdrContractDataDurability::PERSISTENT());
                $this->fail('Accepted ' . $owner . ' ' . $key->toBase64Xdr());
            } catch (InvalidArgumentException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }
        $seed = 'SAMKI63THJER2XVJA5LQXIPBWIV6FEFSS5ILURYGSCHFKZVDE5YVQWC7';
        try {
            $server->getContractData($seed, $symbol, XdrContractDataDurability::PERSISTENT());
            $this->fail('Accepted a secret seed as the owner');
        } catch (InvalidArgumentException $e) {
            $this->assertSame("$prefix, got a secret seed (S...) instead of an address", $e->getMessage());
            $this->assertStringNotContainsString($seed, $e->getMessage());
        }
        $this->assertCount(0, $requestHistory);
    }

    public function testGetContractDataNotFound(): void
    {
        $mockResponse = new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [
                'entries' => [],
                'latestLedger' => 123456
            ]
        ]));

        $key = XdrSCVal::forSymbol('nonexistent_key');
        $durability = XdrContractDataDurability::TEMPORARY();

        $server = $this->createMockedSorobanServer([$mockResponse]);
        $ledgerEntry = $server->getContractData(self::TEST_CONTRACT_ID, $key, $durability);

        $this->assertNull($ledgerEntry);
    }

    // loadContractCodeForWasmId() Tests

    public function testLoadContractCodeForWasmIdSuccess(): void
    {
        // Test just the RPC call behavior, not XDR parsing (tested separately)
        // Empty entries means contract code not found
        $mockResponse = new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [
                'entries' => [],
                'latestLedger' => 123456
            ]
        ]));

        $server = $this->createMockedSorobanServer([$mockResponse]);
        $contractCode = $server->loadContractCodeForWasmId(self::TEST_WASM_ID);

        // With empty entries, should return null
        $this->assertNull($contractCode);
    }

    public function testLoadContractCodeForWasmIdNotFound(): void
    {
        $mockResponse = new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [
                'entries' => [],
                'latestLedger' => 123456
            ]
        ]));

        $server = $this->createMockedSorobanServer([$mockResponse]);
        $contractCode = $server->loadContractCodeForWasmId(self::TEST_WASM_ID);

        $this->assertNull($contractCode);
    }

    // loadContractCodeForContractId() Tests

    public function testLoadContractCodeForContractIdSuccess(): void
    {
        // Test just the RPC call behavior, not XDR parsing
        // Empty entries means contract instance not found
        $mockResponse = new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [
                'entries' => [],
                'latestLedger' => 123456
            ]
        ]));

        $server = $this->createMockedSorobanServer([$mockResponse]);
        $contractCode = $server->loadContractCodeForContractId(self::TEST_CONTRACT_ID);

        // With empty entries, should return null
        $this->assertNull($contractCode);
    }

    public function testLoadContractCodeForContractIdNotFound(): void
    {
        $mockResponse = new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [
                'entries' => [],
                'latestLedger' => 123456
            ]
        ]));

        $server = $this->createMockedSorobanServer([$mockResponse]);
        $contractCode = $server->loadContractCodeForContractId(self::TEST_CONTRACT_ID);

        $this->assertNull($contractCode);
    }

    public function testContractLoadersRejectNonContractIdBeforeAnyRequest(): void
    {
        $requestHistory = [];
        $server = $this->createMockedSorobanServer([], $requestHistory);
        $muxed = 'WA3D5KRYM6CB7OWQ6TWYRR3Z4T7GNZLKERYNZGGA5SOAOPIFY6YQGAAAAAAAAAPCIA6IG';
        $muxedAccount = 'MA7QYNF7SOWQ3GLR2BGMZEHXAVIRZA4KVWLTJJFC7MGXUA74P7UJUAAAAAAAAAAAACJUQ';
        $prefix = 'The contract to load must be a contract (C...) address';
        $cases = [
            $muxed => "$prefix, got a muxed contract (W...) address: $muxed; use its base contract (C...) address",
            $muxedAccount => "$prefix, got a muxed account (M...) address: $muxedAccount",
        ];
        foreach (['loadContractCodeForContractId', 'loadContractInfoForContractId'] as $loader) {
            foreach ($cases as $id => $message) {
                try {
                    $server->$loader($id);
                    $this->fail($loader . ' accepted ' . $id);
                } catch (InvalidArgumentException $e) {
                    $this->assertSame($message, $e->getMessage());
                }
            }
        }
        $this->assertCount(0, $requestHistory);
    }

    // Error Response Tests

    public function testJsonRpcErrorResponse(): void
    {
        $mockResponse = new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'error' => [
                'code' => -32601,
                'message' => 'Method not found',
                'data' => ['method' => 'unknownMethod']
            ]
        ]));

        $server = $this->createMockedSorobanServer([$mockResponse]);
        $response = $server->getHealth();

        $this->assertNotNull($response->error);
        $this->assertEquals(-32601, $response->error->getCode());
        $this->assertEquals('Method not found', $response->error->getMessage());
        $this->assertIsArray($response->error->getData());
    }

    public static function ledgerEntryReaders(): array
    {
        $ref = XdrContractExecutable::forExternalRef(
            Address::fromContractId(self::TEST_OWNER_CONTRACT_ID_HEX)->toXdr(), self::TEST_EXECUTABLE_TAG);
        return [
            'getAccount' => ['getAccount', [self::TEST_ACCOUNT_ID]],
            'getContractData' => ['getContractData',
                [self::TEST_CONTRACT_ID, XdrSCVal::forSymbol('key'), XdrContractDataDurability::PERSISTENT()]],
            'loadContractCodeForWasmId' => ['loadContractCodeForWasmId', [self::TEST_WASM_ID]],
            'loadContractCodeForContractId' => ['loadContractCodeForContractId', [self::TEST_CONTRACT_ID]],
            'loadContractCodeForContractId, code read' => ['loadContractCodeForContractId', [self::TEST_CONTRACT_ID],
                XdrContractExecutable::forWasmId(self::TEST_WASM_ID)],
            'loadContractCodeForContractId, tag read' => ['loadContractCodeForContractId', [self::TEST_CONTRACT_ID], $ref],
            'loadContractInfoForWasmId' => ['loadContractInfoForWasmId', [self::TEST_WASM_ID]],
            'loadContractInfoForContractId' => ['loadContractInfoForContractId', [self::TEST_CONTRACT_ID]],
            'loadWasmIdForExternalRef' => ['loadWasmIdForExternalRef', [$ref->externalRef]],
        ];
    }

    /**
     * @param array<mixed> $arguments
     * @param XdrContractExecutable|null $instance the executable of a contract instance that is read before the error
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('ledgerEntryReaders')]
    public function testLedgerEntryReadersThrowTheRpcError(string $method, array $arguments, ?XdrContractExecutable $instance = null): void
    {
        $instanceReads = $instance === null ? [] : [$this->ledgerEntryResponse($this->instanceEntryData($instance))];
        $requestHistory = [];
        $server = $this->createMockedSorobanServer([...$instanceReads, $this->rpcErrorResponse()], $requestHistory);

        try {
            $server->$method(...$arguments);
            $this->fail($method . ' did not throw');
        } catch (SorobanRpcException $e) {
            $this->assertSame(-32603, $e->getCode());
            $this->assertSame('JSON-RPC error -32603: could not obtain ledger entries', $e->getMessage());
            $this->assertSame(-32603, $e->getError()->getCode());
            $this->assertSame('could not obtain ledger entries', $e->getError()->getMessage());
        }
        $this->assertCount(count($instanceReads) + 1, $requestHistory);
    }

    public function testRpcExceptionWithoutAnErrorCodeHasTheCodeZero(): void
    {
        $error = SorobanRpcErrorResponse::fromJson(['error' => ['message' => 'unavailable']]);

        $exception = new SorobanRpcException($error);

        $this->assertSame(0, $exception->getCode());
        $this->assertSame('JSON-RPC error null: unavailable', $exception->getMessage());
        $this->assertSame($error, $exception->getError());
    }

    public function testGetLedgerEntriesReturnsTheRpcErrorInTheResponse(): void
    {
        $response = $this->createMockedSorobanServer([$this->rpcErrorResponse()])->getLedgerEntries(['AAAABgAAAAA=']);

        $this->assertNull($response->entries);
        $this->assertSame(-32603, $response->error?->getCode());
        $this->assertSame('could not obtain ledger entries', $response->error->getMessage());
    }

    private function rpcErrorResponse(): Response
    {
        return new Response(200, [], json_encode(['jsonrpc' => '2.0', 'id' => 1,
            'error' => ['code' => -32603, 'message' => 'could not obtain ledger entries']]));
    }

    public function testHttpErrorResponse(): void
    {
        $this->expectException(GuzzleException::class);

        $mockResponse = new Response(500, [], 'Internal Server Error');

        $server = $this->createMockedSorobanServer([$mockResponse]);
        $server->getHealth();
    }

    // Integration Test - Multiple Sequential Calls

    public function testMultipleSequentialCalls(): void
    {
        $healthResponse = new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [
                'status' => 'healthy',
                'latestLedger' => 123456
            ]
        ]));

        $networkResponse = new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [
                'passphrase' => 'Test SDF Network ; September 2015',
                'protocolVersion' => 21
            ]
        ]));

        $latestLedgerResponse = new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [
                'id' => 'ledger_id',
                'protocolVersion' => 21,
                'sequence' => 123456
            ]
        ]));

        $server = $this->createMockedSorobanServer([
            $healthResponse,
            $networkResponse,
            $latestLedgerResponse
        ]);

        $health = $server->getHealth();
        $this->assertEquals('healthy', $health->getStatus());

        $network = $server->getNetwork();
        $this->assertEquals('Test SDF Network ; September 2015', $network->getPassphrase());

        $latest = $server->getLatestLedger();
        $this->assertEquals(123456, $latest->getSequence());
    }

    // Logger Tests

    public function testSetLoggerReceivesDebugCalls(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->atLeastOnce())
            ->method('debug')
            ->with(
                $this->stringContains('response'),
                $this->arrayHasKey('body')
            );

        $mockResponse = new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [
                'status' => 'healthy',
                'latestLedger' => 123456
            ]
        ]));

        $server = $this->createMockedSorobanServer([$mockResponse]);
        $server->setLogger($logger);
        $server->getHealth();
    }

    public function testNoLoggerDoesNotThrow(): void
    {
        $mockResponse = new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [
                'status' => 'healthy',
                'latestLedger' => 123456
            ]
        ]));

        $server = $this->createMockedSorobanServer([$mockResponse]);
        // No logger set — should not throw
        $response = $server->getHealth();
        $this->assertEquals('healthy', $response->getStatus());
    }

    // HTTPS Enforcement Tests

    public function testConstructorRejectsHttpUrl(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Service URL must use HTTPS');
        new SorobanServer('http://soroban-testnet.stellar.org');
    }

    // HTTP Client Injection Tests

    public function testInjectedHttpClientSendsRpcRequestsWithItsOptions(): void
    {
        // The host never resolves (RFC 6761), so a request that bypasses the injected client
        // fails without reaching a server.
        $endpoint = 'https://soroban-rpc.invalid';
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => ['status' => 'healthy', 'ledgerRetentionWindow' => 17280, 'oldestLedger' => 100000, 'latestLedger' => 117280],
        ]))]));
        $stack->push(Middleware::history($history));
        $client = new Client([
            'handler' => $stack,
            'timeout' => 12.5,
            'connect_timeout' => 3.0,
            'proxy' => 'http://proxy.example.com:3128',
        ]);

        $response = (new SorobanServer($endpoint, $client))->getHealth();

        $this->assertSame('healthy', $response->getStatus());
        $this->assertCount(1, $history);
        $request = $history[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame($endpoint, (string)$request->getUri());
        $this->assertSame('application/json', $request->getHeaderLine('Content-Type'));
        $this->assertSame('getHealth', json_decode((string)$request->getBody(), true)['method']);
        $this->assertSame(12.5, $history[0]['options']['timeout']);
        $this->assertSame(3.0, $history[0]['options']['connect_timeout']);
        $this->assertSame('http://proxy.example.com:3128', $history[0]['options']['proxy']);
    }

    // External reference executable (CAP-85) tests

    /**
     * getLedgerEntries response containing the given ledger entry as its single result.
     */
    private function ledgerEntryResponse(XdrLedgerEntryData $entryData): Response
    {
        return new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [
                'entries' => [
                    [
                        'key' => 'AAAABgAAAAA=',
                        'xdr' => $entryData->toBase64Xdr(),
                        'lastModifiedLedgerSeq' => 1000,
                    ],
                ],
                'latestLedger' => 1000,
            ]
        ]));
    }

    /**
     * getLedgerEntries response with no entries, as returned when the queried key does
     * not exist on the ledger.
     */
    private function emptyLedgerEntriesResponse(): Response
    {
        return new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [
                'entries' => [],
                'latestLedger' => 1000,
            ]
        ]));
    }

    /**
     * CONTRACT_DATA ledger entry holding the contract instance with a wasm executable.
     */
    private function wasmInstanceEntryData(string $wasmIdHex): XdrLedgerEntryData
    {
        return $this->instanceEntryData(XdrContractExecutable::forWasmId($wasmIdHex));
    }

    /**
     * CONTRACT_DATA ledger entry holding the contract instance with an external
     * reference executable pointing at the given owner contract and tag.
     */
    private function externalRefInstanceEntryData(string $ownerContractIdHex, string $tag): XdrLedgerEntryData
    {
        return $this->instanceEntryData(XdrContractExecutable::forExternalRef(
            Address::fromContractId($ownerContractIdHex)->toXdr(),
            $tag,
        ));
    }

    private function instanceEntryData(XdrContractExecutable $executable): XdrLedgerEntryData
    {
        $dataEntry = new XdrContractDataEntry(
            new XdrExtensionPoint(0),
            Address::fromContractId(self::TEST_CONTRACT_ID)->toXdr(),
            XdrSCVal::forLedgerKeyContractInstance(),
            XdrContractDataDurability::PERSISTENT(),
            XdrSCVal::forContractInstance(new XdrSCContractInstance($executable)),
        );
        $entryData = new XdrLedgerEntryData(XdrLedgerEntryType::CONTRACT_DATA());
        $entryData->contractData = $dataEntry;
        return $entryData;
    }

    /**
     * CONTRACT_DATA ledger entry holding the executable tag entry on the owner
     * contract: keyed by the tag, PERSISTENT, with the given value.
     */
    private function executableTagEntryData(string $ownerContractIdHex, string $tag, XdrSCVal $value): XdrLedgerEntryData
    {
        $dataEntry = new XdrContractDataEntry(
            new XdrExtensionPoint(0),
            Address::fromContractId($ownerContractIdHex)->toXdr(),
            XdrSCVal::forExecutableTag($tag),
            XdrContractDataDurability::PERSISTENT(),
            $value,
        );
        $entryData = new XdrLedgerEntryData(XdrLedgerEntryType::CONTRACT_DATA());
        $entryData->contractData = $dataEntry;
        return $entryData;
    }

    /**
     * CONTRACT_CODE ledger entry holding the given byte code under the given wasm hash.
     */
    private function contractCodeEntryData(string $wasmIdHex, string $byteCode): XdrLedgerEntryData
    {
        $codeEntry = new XdrContractCodeEntry(
            new XdrContractCodeEntryExt(0),
            hex2bin($wasmIdHex),
            new XdrDataValueMandatory($byteCode),
        );
        $entryData = new XdrLedgerEntryData(XdrLedgerEntryType::CONTRACT_CODE());
        $entryData->contractCode = $codeEntry;
        return $entryData;
    }

    /**
     * Synthetic contract byte code containing an env meta section followed by a spec
     * section with a single function entry, as parsed by SorobanContractParser.
     */
    private function specTestByteCode(string $functionName): string
    {
        $envMeta = new XdrSCEnvMetaEntry(new XdrSCEnvMetaKind(XdrSCEnvMetaKind::SC_ENV_META_KIND_INTERFACE_VERSION));
        $envMeta->interfaceVersion = new XdrSCEnvMetaEntryInterfaceVersion(23, 0);
        $specEntry = new XdrSCSpecEntry(new XdrSCSpecEntryKind(XdrSCSpecEntryKind::SC_SPEC_ENTRY_FUNCTION_V0));
        $specEntry->functionV0 = new XdrSCSpecFunctionV0(
            '',
            $functionName,
            [],
            [new XdrSCSpecTypeDef(XdrSCSpecType::VOID())],
        );
        return TestUtils::wasmModule([
            'contractenvmetav0' => $envMeta->encode(),
            'contractspecv0' => $specEntry->encode(),
        ]);
    }

    /**
     * The ledger key of the recorded getLedgerEntries request at the given position.
     */
    private function requestedLedgerKey(array $requestHistory, int $index): XdrLedgerKey
    {
        $body = json_decode((string)$requestHistory[$index]['request']->getBody(), true);
        $this->assertSame('getLedgerEntries', $body['method']);
        $this->assertCount(1, $body['params']['keys']);
        return XdrLedgerKey::fromBase64Xdr($body['params']['keys'][0]);
    }

    public function testLoadContractCodeForContractIdWasmArm(): void
    {
        $byteCode = 'test wasm byte code';
        $server = $this->createMockedSorobanServer([
            $this->ledgerEntryResponse($this->wasmInstanceEntryData(self::TEST_WASM_ID)),
            $this->ledgerEntryResponse($this->contractCodeEntryData(self::TEST_WASM_ID, $byteCode)),
        ]);

        $codeEntry = $server->loadContractCodeForContractId(self::TEST_CONTRACT_ID);

        $this->assertNotNull($codeEntry);
        $this->assertSame($byteCode, $codeEntry->code->value);
    }

    public function testLoadContractCodeForContractIdExternalRefArm(): void
    {
        $byteCode = 'external ref wasm byte code';
        $requestHistory = [];
        $server = $this->createMockedSorobanServer([
            $this->ledgerEntryResponse($this->externalRefInstanceEntryData(
                self::TEST_OWNER_CONTRACT_ID_HEX, self::TEST_EXECUTABLE_TAG)),
            $this->ledgerEntryResponse($this->executableTagEntryData(
                self::TEST_OWNER_CONTRACT_ID_HEX, self::TEST_EXECUTABLE_TAG,
                XdrSCVal::forBytes(hex2bin(self::TEST_WASM_ID)))),
            $this->ledgerEntryResponse($this->contractCodeEntryData(self::TEST_WASM_ID, $byteCode)),
        ], $requestHistory);

        $codeEntry = $server->loadContractCodeForContractId(self::TEST_CONTRACT_ID);

        $this->assertNotNull($codeEntry);
        $this->assertSame($byteCode, $codeEntry->code->value);

        $this->assertCount(3, $requestHistory);
        $tagKey = $this->requestedLedgerKey($requestHistory, 1);
        $this->assertSame(XdrLedgerEntryType::CONTRACT_DATA, $tagKey->type->value);
        $this->assertNotNull($tagKey->contractData);
        $this->assertSame(self::TEST_OWNER_CONTRACT_ID_HEX, $tagKey->contractData->contract->contractId);
        $this->assertSame(XdrSCValType::SCV_EXECUTABLE_TAG, $tagKey->contractData->key->type->value);
        $this->assertSame(self::TEST_EXECUTABLE_TAG, $tagKey->contractData->key->executableTag);
        $this->assertSame(XdrContractDataDurability::PERSISTENT, $tagKey->contractData->durability->value);
        $codeKey = $this->requestedLedgerKey($requestHistory, 2);
        $this->assertNotNull($codeKey->contractCode);
        $this->assertSame(self::TEST_WASM_ID, bin2hex($codeKey->contractCode->hash));
    }

    public function testExternalRefMissingTagEntryReturnsNull(): void
    {
        $directServer = $this->createMockedSorobanServer([$this->emptyLedgerEntriesResponse()]);
        $ref = XdrContractExecutable::forExternalRef(
            Address::fromContractId(self::TEST_OWNER_CONTRACT_ID_HEX)->toXdr(),
            self::TEST_EXECUTABLE_TAG,
        )->externalRef;
        $this->assertNotNull($ref);
        $this->assertNull($directServer->loadWasmIdForExternalRef($ref));

        $loadServer = $this->createMockedSorobanServer([
            $this->ledgerEntryResponse($this->externalRefInstanceEntryData(
                self::TEST_OWNER_CONTRACT_ID_HEX, self::TEST_EXECUTABLE_TAG)),
            $this->emptyLedgerEntriesResponse(),
        ]);
        $this->assertNull($loadServer->loadContractCodeForContractId(self::TEST_CONTRACT_ID));
    }

    public function testLoadWasmIdForExternalRefRejectsNonBytesValue(): void
    {
        $server = $this->createMockedSorobanServer([
            $this->ledgerEntryResponse($this->executableTagEntryData(
                self::TEST_OWNER_CONTRACT_ID_HEX, self::TEST_EXECUTABLE_TAG,
                XdrSCVal::forSymbol('not-a-hash'))),
        ]);
        $ref = XdrContractExecutable::forExternalRef(
            Address::fromContractId(self::TEST_OWNER_CONTRACT_ID_HEX)->toXdr(),
            self::TEST_EXECUTABLE_TAG,
        )->externalRef;
        $this->assertNotNull($ref);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The executable tag entry on contract '
            . StrKey::encodeContractIdHex(self::TEST_OWNER_CONTRACT_ID_HEX)
            . ' does not hold a 32-byte wasm hash');
        $server->loadWasmIdForExternalRef($ref);
    }

    public function testLoadWasmIdForExternalRefRejectsWrongLengthBytes(): void
    {
        $server = $this->createMockedSorobanServer([
            $this->ledgerEntryResponse($this->executableTagEntryData(
                self::TEST_OWNER_CONTRACT_ID_HEX, self::TEST_EXECUTABLE_TAG,
                XdrSCVal::forBytes(hex2bin('e3b0c44298fc1c149afbf4c8996fb924')))),
        ]);
        $ref = XdrContractExecutable::forExternalRef(
            Address::fromContractId(self::TEST_OWNER_CONTRACT_ID_HEX)->toXdr(),
            self::TEST_EXECUTABLE_TAG,
        )->externalRef;
        $this->assertNotNull($ref);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not hold a 32-byte wasm hash');
        $server->loadWasmIdForExternalRef($ref);
    }

    public function testLoadWasmIdForExternalRefRejectsNonContractDataEntry(): void
    {
        $server = $this->createMockedSorobanServer([
            $this->ledgerEntryResponse($this->contractCodeEntryData(self::TEST_WASM_ID, 'x')),
        ]);
        $ref = XdrContractExecutable::forExternalRef(
            Address::fromContractId(self::TEST_OWNER_CONTRACT_ID_HEX)->toXdr(),
            self::TEST_EXECUTABLE_TAG,
        )->externalRef;
        $this->assertNotNull($ref);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The executable tag entry on contract '
            . StrKey::encodeContractIdHex(self::TEST_OWNER_CONTRACT_ID_HEX)
            . ' is not a contract data ledger entry');
        $server->loadWasmIdForExternalRef($ref);
    }

    public function testLoadWasmIdForExternalRefRejectsNonContractOwner(): void
    {
        $requestHistory = [];
        $server = $this->createMockedSorobanServer([], $requestHistory);
        $ref = XdrContractExecutable::forExternalRef(
            Address::fromAccountId(self::TEST_ACCOUNT_ID)->toXdr(),
            self::TEST_EXECUTABLE_TAG,
        )->externalRef;
        $this->assertNotNull($ref);

        $caught = null;
        try {
            $server->loadWasmIdForExternalRef($ref);
        } catch (InvalidArgumentException $e) {
            $caught = $e;
        }

        $this->assertNotNull($caught);
        $this->assertSame('External reference owner ' . self::TEST_ACCOUNT_ID
            . ' is not a contract address; only a contract can hold the executable tag entry',
            $caught->getMessage());
        $this->assertCount(0, $requestHistory);
    }

    public function testLoadWasmIdForExternalRefBinaryTag(): void
    {
        $binaryTag = "\x00\x01\x02\xff\xfe\x80token";
        $requestHistory = [];
        $server = $this->createMockedSorobanServer([
            $this->ledgerEntryResponse($this->executableTagEntryData(
                self::TEST_OWNER_CONTRACT_ID_HEX, $binaryTag,
                XdrSCVal::forBytes(hex2bin(self::TEST_WASM_ID)))),
        ], $requestHistory);
        $ref = XdrContractExecutable::forExternalRef(
            Address::fromContractId(self::TEST_OWNER_CONTRACT_ID_HEX)->toXdr(),
            $binaryTag,
        )->externalRef;
        $this->assertNotNull($ref);

        $this->assertSame(self::TEST_WASM_ID, $server->loadWasmIdForExternalRef($ref));

        $this->assertCount(1, $requestHistory);
        $tagKey = $this->requestedLedgerKey($requestHistory, 0);
        $this->assertNotNull($tagKey->contractData);
        $this->assertSame($binaryTag, $tagKey->contractData->key->executableTag);
    }

    public function testLoadContractInfoForContractIdExternalRefArm(): void
    {
        $server = $this->createMockedSorobanServer([
            $this->ledgerEntryResponse($this->externalRefInstanceEntryData(
                self::TEST_OWNER_CONTRACT_ID_HEX, self::TEST_EXECUTABLE_TAG)),
            $this->ledgerEntryResponse($this->executableTagEntryData(
                self::TEST_OWNER_CONTRACT_ID_HEX, self::TEST_EXECUTABLE_TAG,
                XdrSCVal::forBytes(hex2bin(self::TEST_WASM_ID)))),
            $this->ledgerEntryResponse($this->contractCodeEntryData(
                self::TEST_WASM_ID, $this->specTestByteCode('hello'))),
        ]);

        $info = $server->loadContractInfoForContractId(self::TEST_CONTRACT_ID);

        $this->assertNotNull($info);
        $this->assertSame(23, $info->envMetaProtocol);
        $this->assertCount(1, $info->funcs);
        $this->assertSame('hello', $info->funcs[0]->name);
    }

    public function testLoadContractCodeForContractIdStellarAssetArm(): void
    {
        $requestHistory = [];
        $server = $this->createMockedSorobanServer([
            $this->ledgerEntryResponse($this->instanceEntryData(XdrContractExecutable::forToken())),
        ], $requestHistory);

        $this->assertNull($server->loadContractCodeForContractId(self::TEST_CONTRACT_ID));
        $this->assertCount(1, $requestHistory);
    }

    public function testContractInfoLoadersReturnNullWithoutCode(): void
    {
        $server = $this->createMockedSorobanServer([
            $this->emptyLedgerEntriesResponse(),
            $this->emptyLedgerEntriesResponse(),
            $this->ledgerEntryResponse($this->instanceEntryData(XdrContractExecutable::forToken())),
        ]);

        $this->assertNull($server->loadContractInfoForWasmId(self::TEST_WASM_ID));
        $this->assertNull($server->loadContractInfoForContractId(self::TEST_CONTRACT_ID));
        $this->assertNull($server->loadContractInfoForContractId(self::TEST_CONTRACT_ID));
    }

    public static function invalidWasmIdProvider(): array
    {
        $invalidIds = [
            'non-hexadecimal' => 'zz',
            'odd length' => 'abc',
            'empty string' => '',
            '62 hex digits' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b8',
            '66 hex digits' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855aa',
            '64 chars non-hex' => 'z3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
        ];
        $cases = [];
        foreach (['loadContractCodeForWasmId', 'loadContractInfoForWasmId'] as $loader) {
            foreach ($invalidIds as $label => $wasmId) {
                $cases[$loader . ' with ' . $label] = [$loader, $wasmId];
            }
        }
        return $cases;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidWasmIdProvider')]
    public function testWasmLoadersRejectInvalidWasmIdBeforeAnyRequest(string $loader, string $wasmId): void
    {
        $requestHistory = [];
        $server = $this->createMockedSorobanServer([], $requestHistory);
        $diagnostics = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$diagnostics): bool {
            $diagnostics[] = $errstr;
            return true;
        });
        try {
            $server->$loader($wasmId);
            $this->fail($loader . ' accepted invalid wasmId');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('$wasmId must be a 64-character hexadecimal string', $e->getMessage());
        } finally {
            restore_error_handler();
        }
        $this->assertSame([], $diagnostics);
        $this->assertCount(0, $requestHistory);
    }

    public function testWasmLoadersAcceptLowercaseAndUppercaseHex(): void
    {
        $upperWasmId = strtoupper(self::TEST_WASM_ID);
        $byteCode = $this->specTestByteCode('ping');

        $codeHistory = [];
        $codeServer = $this->createMockedSorobanServer([
            $this->ledgerEntryResponse($this->contractCodeEntryData(self::TEST_WASM_ID, 'wasm-bytes-lower')),
            $this->ledgerEntryResponse($this->contractCodeEntryData(self::TEST_WASM_ID, 'wasm-bytes-upper')),
        ], $codeHistory);

        $lowerEntry = $codeServer->loadContractCodeForWasmId(self::TEST_WASM_ID);
        $upperEntry = $codeServer->loadContractCodeForWasmId($upperWasmId);
        $this->assertNotNull($lowerEntry);
        $this->assertNotNull($upperEntry);
        $this->assertSame('wasm-bytes-lower', $lowerEntry->code->value);
        $this->assertSame('wasm-bytes-upper', $upperEntry->code->value);
        $this->assertCount(2, $codeHistory);
        $this->assertSame(self::TEST_WASM_ID, bin2hex($this->requestedLedgerKey($codeHistory, 0)->contractCode->hash));
        $this->assertSame(self::TEST_WASM_ID, bin2hex($this->requestedLedgerKey($codeHistory, 1)->contractCode->hash));

        $infoHistory = [];
        $infoServer = $this->createMockedSorobanServer([
            $this->ledgerEntryResponse($this->contractCodeEntryData(self::TEST_WASM_ID, $byteCode)),
            $this->ledgerEntryResponse($this->contractCodeEntryData(self::TEST_WASM_ID, $byteCode)),
        ], $infoHistory);

        $lowerInfo = $infoServer->loadContractInfoForWasmId(self::TEST_WASM_ID);
        $upperInfo = $infoServer->loadContractInfoForWasmId($upperWasmId);
        $this->assertNotNull($lowerInfo);
        $this->assertNotNull($upperInfo);
        $this->assertSame(23, $lowerInfo->envMetaProtocol);
        $this->assertSame('ping', $lowerInfo->funcs[0]->name);
        $this->assertSame(23, $upperInfo->envMetaProtocol);
        $this->assertSame('ping', $upperInfo->funcs[0]->name);
        $this->assertCount(2, $infoHistory);
    }
}
