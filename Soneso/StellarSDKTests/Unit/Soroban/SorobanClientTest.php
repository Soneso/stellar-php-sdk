<?php declare(strict_types=1);

// Copyright 2026 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDKTests\Unit\Soroban;

use Exception;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use phpseclib3\Math\BigInteger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionClass;
use Soneso\StellarSDK\AbstractTransaction;
use Soneso\StellarSDK\CreateContractFromExternalRefWithConstructorHostFunction;
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\HostFunction;
use Soneso\StellarSDK\InvokeContractHostFunction;
use Soneso\StellarSDK\InvokeHostFunctionOperation;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\Crypto\StrKey;
use Soneso\StellarSDK\Soroban\Address;
use Soneso\StellarSDK\Soroban\Contract\AssembledTransaction;
use Soneso\StellarSDK\Soroban\Contract\ClientOptions;
use Soneso\StellarSDK\Soroban\Contract\ContractSpec;
use Soneso\StellarSDK\Soroban\Contract\DeployFromExternalRefRequest;
use Soneso\StellarSDK\Soroban\Contract\DeployRequest;
use Soneso\StellarSDK\Soroban\Contract\InstallRequest;
use Soneso\StellarSDK\Soroban\Contract\MethodOptions;
use Soneso\StellarSDK\Soroban\Contract\SACClient;
use Soneso\StellarSDK\Soroban\Contract\SorobanClient;
use Soneso\StellarSDK\Soroban\Exceptions\SorobanContractParserException;
use Soneso\StellarSDK\Soroban\Exceptions\SorobanTransactionFailedException;
use Soneso\StellarSDK\Soroban\Responses\GetTransactionResponse;
use Soneso\StellarSDK\Soroban\Responses\RestorePreamble;
use Soneso\StellarSDK\Soroban\Responses\SorobanRpcErrorResponse;
use Soneso\StellarSDK\Soroban\SorobanContractInfo;
use Soneso\StellarSDK\Soroban\SorobanServer;
use Soneso\StellarSDK\Transaction;
use Soneso\StellarSDK\Xdr\XdrAccountEntry;
use Soneso\StellarSDK\Xdr\XdrAccountEntryExt;
use Soneso\StellarSDK\Xdr\XdrAccountID;
use Soneso\StellarSDK\Xdr\XdrBuffer;
use Soneso\StellarSDK\Xdr\XdrContractCodeEntry;
use Soneso\StellarSDK\Xdr\XdrContractCodeEntryExt;
use Soneso\StellarSDK\Xdr\XdrContractDataDurability;
use Soneso\StellarSDK\Xdr\XdrContractDataEntry;
use Soneso\StellarSDK\Xdr\XdrContractExecutable;
use Soneso\StellarSDK\Xdr\XdrDataValueMandatory;
use Soneso\StellarSDK\Xdr\XdrExtensionPoint;
use Soneso\StellarSDK\Xdr\XdrLedgerEntryData;
use Soneso\StellarSDK\Xdr\XdrLedgerEntryType;
use Soneso\StellarSDK\Xdr\XdrLedgerFootprint;
use Soneso\StellarSDK\Xdr\XdrLedgerKey;
use Soneso\StellarSDK\Xdr\XdrLedgerKeyAccount;
use Soneso\StellarSDK\Xdr\XdrSCContractInstance;
use Soneso\StellarSDK\Xdr\XdrSCEnvMetaEntry;
use Soneso\StellarSDK\Xdr\XdrSCEnvMetaEntryInterfaceVersion;
use Soneso\StellarSDK\Xdr\XdrSCEnvMetaKind;
use Soneso\StellarSDK\Xdr\XdrSCSpecEntry;
use Soneso\StellarSDK\Xdr\XdrSCSpecEntryKind;
use Soneso\StellarSDK\Xdr\XdrSCSpecFunctionV0;
use Soneso\StellarSDK\Xdr\XdrSCSpecTypeDef;
use Soneso\StellarSDK\Xdr\XdrSCSpecType;
use Soneso\StellarSDK\Xdr\XdrSCSpecUDTStructV0;
use Soneso\StellarSDK\Xdr\XdrSCVal;
use Soneso\StellarSDK\Xdr\XdrSCValType;
use Soneso\StellarSDK\Xdr\XdrSequenceNumber;
use Soneso\StellarSDK\Xdr\XdrSorobanResources;
use Soneso\StellarSDK\Xdr\XdrSorobanTransactionData;
use Soneso\StellarSDK\Xdr\XdrSorobanTransactionDataExt;
use Soneso\StellarSDK\Xdr\XdrSorobanTransactionMeta;
use Soneso\StellarSDK\Xdr\XdrSorobanTransactionMetaExt;
use Soneso\StellarSDK\Xdr\XdrTransactionMeta;
use Soneso\StellarSDK\Xdr\XdrTransactionMetaV3;
use Soneso\StellarSDKTests\TestUtils;

/**
 * Unit tests for the SorobanClient high-level contract client.
 *
 * All RPC interactions are mocked with Guzzle MockHandler responses; no network access is required.
 * A SorobanServer constructed with a mock-backed Guzzle client is passed through the server
 * option of ClientOptions, InstallRequest and DeployRequest. The MockHandler
 * queue doubles as a guard: any HTTP request beyond the queued responses fails the test, and an
 * exhausted queue (count 0) proves that exactly the expected requests were made.
 */
class SorobanClientTest extends TestCase
{
    private const TEST_ACCOUNT_ID = "GD56FXQWEQ34GBKJLU52QD3YB4CJSJCVPLOKISGZDRCYVIWZK5TMVDT3";
    private const TEST_SECRET_SEED = "SAMKI63THJER2XVJA5LQXIPBWIV6FEFSS5ILURYGSCHFKZVDE5YVQWC7";
    private const TEST_CONTRACT_ID = "CA7QYNF7SOWQ3GLR2BGMZEHXAVIRZA4KVWLTJJFC7MGXUA74P7UJUWDA";
    // Unroutable on purpose: all HTTP is served by the injected mock handler, and
    // if injection ever fails the request errors out locally instead of reaching
    // a live server.
    private const TEST_RPC_URL = "http://localhost:1";
    private const TEST_TX_HASH = "a4721e2a61e9a6b3f97c6b06427a2f8aacbdcbdbf30bbf52a4ce2c8fcbd2fc10";
    private const FAILED_RESULT_XDR = 'AAAAAAAAAGT////7AAAAAA==';
    private const TEST_WASM_HASH = "e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855";
    private const TEST_OWNER_ID_HEX = "cdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcd";
    private const TEST_EXECUTABLE_TAG = "token-v1";

    private Network $testNetwork;

    public function setUp(): void
    {
        error_reporting(E_ALL);
        $this->testNetwork = Network::testnet();
    }

    /** @dataProvider simulationFailureRoutes */
    public function testSimulationFailurePropagatesThroughClientRoutes(string $route, array $json, int $count, ?array $expected, string $suffix): void
    {
        $failure = new Response(200, [], json_encode($json, JSON_THROW_ON_ERROR));
        $success = $this->simulateResponse(XdrSCVal::forVoid(), true);
        $successResult = json_decode((string)$success->getBody(), true)['result'];
        $restorePreamble = ['transactionData' => $successResult['transactionData'], 'minResourceFee' => '100'];
        $queue = [$this->accountEntryResponse(), $failure];
        $methods = ['getLedgerEntries', 'simulateTransaction'];
        if ($route === 'deploy') {
            array_unshift($queue, $this->ledgerEntryResponse($this->contractCodeEntryData(
                hex2bin(self::TEST_WASM_HASH), $this->createContractByteCode('hello'))));
            array_unshift($methods, 'getLedgerEntries');
        } elseif ($route === 'balance') {
            $queue = [$failure];
            $methods = ['simulateTransaction'];
        } elseif ($route === 'resimulate') {
            $queue = [$this->accountEntryResponse(), $success, $failure];
            $methods[] = 'simulateTransaction';
        } elseif ($route === 'restoreFootprint') {
            $queue = [$this->accountEntryResponse(), $this->accountEntryResponse(), $failure];
            array_unshift($methods, 'getLedgerEntries');
        } elseif ($route === 'automatic restore') {
            $queue = [$this->accountEntryResponse(), $this->jsonRpcResponse($successResult + ['restorePreamble' => $restorePreamble]),
                $this->accountEntryResponse(), $success, $this->sendTransactionResponse(),
                $this->getTransactionRpcResponse(GetTransactionResponse::STATUS_SUCCESS, XdrSCVal::forVoid()),
                $this->accountEntryResponse(), $failure];
            $methods = ['getLedgerEntries', 'simulateTransaction', 'getLedgerEntries', 'simulateTransaction',
                'sendTransaction', 'getTransaction', 'getLedgerEntries', 'simulateTransaction'];
        }
        $mock = new MockHandler($queue);
        $history = [];
        $server = $this->createMockedServer($mock, $history);
        $keyPair = KeyPair::fromSeed(self::TEST_SECRET_SEED);
        $client = SorobanClient::forSpecEntries($this->createSpecEntries(), $this->createClientOptions($keyPair, $server));
        $error = null;
        try {
            if ($route === 'install' || $route === 'forced install') {
                SorobanClient::install($this->createInstallRequest($keyPair, $server), $route === 'forced install');
            } elseif ($route === 'deploy') {
                SorobanClient::deploy(new DeployRequest(sourceAccountKeyPair: $keyPair, network: $this->testNetwork,
                    rpcUrl: self::TEST_RPC_URL, wasmHash: self::TEST_WASM_HASH, server: $server));
            } elseif ($route === 'invokeMethod' || $route === 'forced invokeMethod') {
                $client->invokeMethod('hello', force: $route === 'forced invokeMethod');
            } elseif ($route === 'balance') {
                SACClient::readOnlyForContractId(self::TEST_CONTRACT_ID, $this->testNetwork, self::TEST_RPC_URL,
                    server: $server)->balance(Address::fromAccountId(self::TEST_ACCOUNT_ID));
            } else {
                $tx = $client->buildInvokeMethodTx('hello', methodOptions: new MethodOptions(simulate: $route !== 'restoreFootprint'));
                if ($route === 'restoreFootprint') {
                    $tx->restoreFootprint(RestorePreamble::fromJson($restorePreamble));
                } elseif ($route === 'resimulate') {
                    $this->assertSame(XdrSCValType::SCV_VOID, $tx->getSimulationData()->returnedValue->type->getValue());
                    $tx->simulate();
                    $tx->getSimulationData();
                } elseif ($route === 'automatic restore') {
                    $tx->getSimulationData();
                } else {
                    $tx->$route();
                }
            }
        } catch (Exception $caught) {
            $error = $caught;
        }
        $this->assertNotNull($error);
        $this->assertCount($count, $json['result']['events']);
        SimulationFailureFixtures::assertFailure($error, $json['result']['events'], $expected,
            'Transaction simulation failed: ' . $json['result']['error'] . $suffix);
        $this->assertSame($methods, $this->requestMethods($history));
        $this->assertSame(0, $mock->count());
        $submissions = array_filter($history, fn($item) => json_decode((string)$item['request']->getBody(), true)['method'] === 'sendTransaction');
        $this->assertCount($route === 'automatic restore' ? 1 : 0, $submissions);
        foreach ($submissions as $item) {
            $envelope = json_decode((string)$item['request']->getBody(), true)['params']['transaction'];
            $this->assertInstanceOf(\Soneso\StellarSDK\RestoreFootprintOperation::class,
                AbstractTransaction::fromEnvelopeBase64XdrString($envelope)->getOperations()[0]);
        }
    }

    public static function simulationFailureRoutes(): iterable
    {
        $captures = iterator_to_array(SimulationFailureFixtures::captures());
        foreach (['getSimulationData', 'isReadCall', 'sign', 'signAndSend', 'resimulate', 'install', 'deploy',
                  'invokeMethod', 'forced install', 'forced invokeMethod', 'balance', 'restoreFootprint',
                  'automatic restore'] as $route) {
            $capture = $route === 'balance' ? 'asset header' :
                (in_array($route, ['resimulate', 'invokeMethod', 'forced invokeMethod', 'automatic restore'], true) ? 'registered signature' : 'constructor');
            yield $route => [$route, ...$captures[$capture . ' 30.0.1']];
        }
    }

    // ---------------------------------------------------------------------
    // Constructor and getters
    // ---------------------------------------------------------------------

    public function testConstructorExtractsMethodNamesAndSkipsConstructorAndNonFunctionEntries(): void
    {
        $client = $this->createClient();

        $this->assertSame(['hello', 'add'], $client->getMethodNames());
    }

    public function testGetters(): void
    {
        $specEntries = $this->createSpecEntries();
        $options = $this->createClientOptions();
        $client = $this->createClient($options, $specEntries);

        $this->assertSame(self::TEST_CONTRACT_ID, $client->getContractId());
        $this->assertSame($options, $client->getOptions());
        $this->assertSame($specEntries, $client->getSpecEntries());

        $contractSpec = $client->getContractSpec();
        $this->assertInstanceOf(ContractSpec::class, $contractSpec);
        $funcNames = array_map(fn($func) => $func->name, $contractSpec->funcs());
        $this->assertSame(['hello', 'add', '__constructor'], $funcNames);
    }

    // ---------------------------------------------------------------------
    // buildInvokeMethodTx
    // ---------------------------------------------------------------------

    public function testBuildInvokeMethodTxThrowsForUnknownMethod(): void
    {
        $client = $this->createClient();

        $this->expectException(Exception::class);
        $this->expectExceptionMessage("Method 'transfer' does not exist");

        $client->buildInvokeMethodTx('transfer');
    }

    public function testInvokeMethodThrowsForUnknownMethod(): void
    {
        $client = $this->createClient();

        $this->expectException(Exception::class);
        $this->expectExceptionMessage("Method 'burn' does not exist");

        $client->invokeMethod('burn');
    }

    public function testBuildInvokeMethodTxBuildsAndSimulatesTransaction(): void
    {
        $mock = new MockHandler([
            $this->accountEntryResponse(),
            $this->simulateResponse(XdrSCVal::forSymbol('ok')),
        ]);
        $server = $this->createMockedServer($mock);
        $keyPair = KeyPair::fromAccountId(self::TEST_ACCOUNT_ID);
        $client = $this->createClient($this->createClientOptions($keyPair, $server));

        $args = [XdrSCVal::forU32(42)];
        $tx = $client->buildInvokeMethodTx('hello', $args);

        $this->assertSame('hello', $tx->options->method);
        $this->assertSame($args, $tx->options->arguments);

        $this->assertNotNull($tx->tx);
        $operations = $tx->tx->getOperations();
        $this->assertCount(1, $operations);
        $operation = $operations[0];
        $this->assertInstanceOf(InvokeHostFunctionOperation::class, $operation);
        $hostFunction = $operation->function;
        $this->assertInstanceOf(InvokeContractHostFunction::class, $hostFunction);
        $this->assertSame(self::TEST_CONTRACT_ID, $hostFunction->contractId);
        $this->assertSame('hello', $hostFunction->functionName);
        $this->assertNotNull($hostFunction->arguments);
        $this->assertCount(1, $hostFunction->arguments);
        $this->assertSame(42, $hostFunction->arguments[0]->getU32());

        $this->assertNotNull($tx->simulationResponse);
        $this->assertSame('ok', $tx->getSimulationData()->returnedValue->getSym());

        // exactly getAccount + simulateTransaction were requested
        $this->assertSame(0, $mock->count());
    }

    public function testBuildInvokeMethodTxHonorsMethodOptionsWithoutSimulation(): void
    {
        // only getAccount is expected; with simulate=false no simulateTransaction request may happen
        $mock = new MockHandler([$this->accountEntryResponse()]);
        $server = $this->createMockedServer($mock);
        $keyPair = KeyPair::fromAccountId(self::TEST_ACCOUNT_ID);
        $client = $this->createClient($this->createClientOptions($keyPair, $server));

        $methodOptions = new MethodOptions(fee: 500, timeoutInSeconds: 60, simulate: false);
        $tx = $client->buildInvokeMethodTx('add', null, $methodOptions);

        $this->assertSame($methodOptions, $tx->options->methodOptions);
        $this->assertNotNull($tx->raw);
        $this->assertNull($tx->tx);
        $this->assertNull($tx->simulationResponse);
        $this->assertSame(0, $mock->count());
    }

    // ---------------------------------------------------------------------
    // invokeMethod
    // ---------------------------------------------------------------------

    public function testInvokeMethodReadCallReturnsSimulationResultWithoutSending(): void
    {
        // a read call must trigger exactly getAccount + simulateTransaction, never sendTransaction
        $mock = new MockHandler([
            $this->accountEntryResponse(),
            $this->simulateResponse(XdrSCVal::forU32(1234)),
        ]);
        $server = $this->createMockedServer($mock);
        $keyPair = KeyPair::fromAccountId(self::TEST_ACCOUNT_ID);
        $client = $this->createClient($this->createClientOptions($keyPair, $server));

        $result = $client->invokeMethod('hello');

        $this->assertSame(1234, $result->getU32());
        $this->assertSame(0, $mock->count());
    }

    public function testInvokeMethodWriteCallSignsAndSends(): void
    {
        $args = [XdrSCVal::forU32(7)];
        $response = $this->getTransactionResponse(
            GetTransactionResponse::STATUS_SUCCESS,
            XdrSCVal::forU32(99),
        );

        $tx = $this->createMock(AssembledTransaction::class);
        $tx->method('isReadCall')->willReturn(false);
        $tx->expects($this->once())->method('signAndSend')->with(null, false)->willReturn($response);

        $client = $this->createClientWithStubbedBuild('hello', $args, null, $tx);

        $result = $client->invokeMethod('hello', $args);

        $this->assertSame(99, $result->getU32());
    }

    public function testInvokeMethodForceSkipsReadCallCheck(): void
    {
        $response = $this->getTransactionResponse(
            GetTransactionResponse::STATUS_SUCCESS,
            XdrSCVal::forSymbol('forced'),
        );

        $tx = $this->createMock(AssembledTransaction::class);
        $tx->expects($this->never())->method('isReadCall');
        $tx->expects($this->once())->method('signAndSend')->with(null, true)->willReturn($response);

        $client = $this->createClientWithStubbedBuild('hello', null, null, $tx);

        $result = $client->invokeMethod('hello', null, true);

        $this->assertSame('forced', $result->getSym());
    }

    public function testInvokeMethodThrowsOnErrorResponse(): void
    {
        $response = new GetTransactionResponse([]);
        $error = new SorobanRpcErrorResponse([]);
        $error->code = -32600;
        $error->message = 'simulated failure';
        $response->error = $error;

        $tx = $this->createMock(AssembledTransaction::class);
        $tx->method('isReadCall')->willReturn(false);
        $tx->method('signAndSend')->willReturn($response);

        $client = $this->createClientWithStubbedBuild('hello', null, null, $tx);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('invoke hello failed with message: simulated failure and code: -32600');

        $client->invokeMethod('hello');
    }

    public function testInvokeMethodThrowsOnNonSuccessStatus(): void
    {
        $response = $this->getTransactionResponse(GetTransactionResponse::STATUS_FAILED, null);
        $response->resultXdr = 'AAAAFAILEDRESULT';

        $tx = $this->createMock(AssembledTransaction::class);
        $tx->method('isReadCall')->willReturn(false);
        $tx->method('signAndSend')->willReturn($response);

        $client = $this->createClientWithStubbedBuild('hello', null, null, $tx);

        try {
            $client->invokeMethod('hello');
            $this->fail('Expected the invocation to fail');
        } catch (Exception $e) {
            $this->assertSame(SorobanTransactionFailedException::class, get_class($e));
            $this->assertSame(0, $e->getCode());
            $this->assertSame('invoke hello failed with result: AAAAFAILEDRESULT', $e->getMessage());
            $this->assertSame($response, $e->getResponse());
        }
    }

    public function testInvokeMethodThrowsWhenResultValueMissing(): void
    {
        // status SUCCESS but no resultMetaXdr, so no return value can be extracted
        $response = $this->getTransactionResponse(GetTransactionResponse::STATUS_SUCCESS, null);

        $tx = $this->createMock(AssembledTransaction::class);
        $tx->method('isReadCall')->willReturn(false);
        $tx->method('signAndSend')->willReturn($response);

        $client = $this->createClientWithStubbedBuild('hello', null, null, $tx);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('could not extract return value from hello invocation');

        $client->invokeMethod('hello');
    }

    public function testInvokeMethodPassesMethodOptionsToBuild(): void
    {
        $methodOptions = new MethodOptions(fee: 1000);
        $response = $this->getTransactionResponse(
            GetTransactionResponse::STATUS_SUCCESS,
            XdrSCVal::forU32(1),
        );

        $tx = $this->createMock(AssembledTransaction::class);
        $tx->method('isReadCall')->willReturn(false);
        $tx->method('signAndSend')->willReturn($response);

        $client = $this->createClientWithStubbedBuild('add', null, $methodOptions, $tx);

        $result = $client->invokeMethod('add', null, false, $methodOptions);

        $this->assertSame(1, $result->getU32());
    }

    // ---------------------------------------------------------------------
    // install
    // ---------------------------------------------------------------------

    public function testInstallReturnsWasmHashFromSimulationWhenAlreadyInstalled(): void
    {
        // upload simulation of already installed code is a read call returning the wasm hash;
        // no transaction may be submitted, so only getAccount + simulateTransaction are queued
        $mock = new MockHandler([
            $this->accountEntryResponse(),
            $this->simulateResponse(XdrSCVal::forBytes(hex2bin(self::TEST_WASM_HASH))),
        ]);
        $server = $this->createMockedServer($mock);
        $keyPair = KeyPair::fromAccountId(self::TEST_ACCOUNT_ID);

        $wasmHash = SorobanClient::install($this->createInstallRequest($keyPair, $server));

        $this->assertSame(self::TEST_WASM_HASH, $wasmHash);
        $this->assertSame(0, $mock->count());
    }

    public function testInstallThrowsWhenSimulationReturnsNoBytes(): void
    {
        $mock = new MockHandler([
            $this->accountEntryResponse(),
            $this->simulateResponse(XdrSCVal::forU32(5)),
        ]);
        $server = $this->createMockedServer($mock);
        $keyPair = KeyPair::fromAccountId(self::TEST_ACCOUNT_ID);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Could not extract wasm hash from simulation result');

        SorobanClient::install($this->createInstallRequest($keyPair, $server));
    }

    public function testInstallForceSubmitsTransaction(): void
    {
        $mock = new MockHandler([
            $this->accountEntryResponse(),
            $this->simulateResponse(XdrSCVal::forBytes(hex2bin(self::TEST_WASM_HASH))),
            $this->sendTransactionResponse(),
            $this->getTransactionRpcResponse(
                GetTransactionResponse::STATUS_SUCCESS,
                XdrSCVal::forBytes(hex2bin(self::TEST_WASM_HASH)),
            ),
        ]);
        $server = $this->createMockedServer($mock);
        $keyPair = KeyPair::fromSeed(self::TEST_SECRET_SEED);

        $wasmHash = SorobanClient::install($this->createInstallRequest($keyPair, $server), true);

        $this->assertSame(self::TEST_WASM_HASH, $wasmHash);
        $this->assertSame(0, $mock->count());
    }

    public function testInstallForcePollsUntilTransactionFound(): void
    {
        // The first getTransaction poll reports NOT_FOUND; the status polling
        // retries with backoff until the transaction is found.
        $mock = new MockHandler([
            $this->accountEntryResponse(),
            $this->simulateResponse(XdrSCVal::forBytes(hex2bin(self::TEST_WASM_HASH))),
            $this->sendTransactionResponse(),
            $this->getTransactionRpcResponse(GetTransactionResponse::STATUS_NOT_FOUND, null),
            $this->getTransactionRpcResponse(
                GetTransactionResponse::STATUS_SUCCESS,
                XdrSCVal::forBytes(hex2bin(self::TEST_WASM_HASH)),
            ),
        ]);
        $server = $this->createMockedServer($mock);
        $keyPair = KeyPair::fromSeed(self::TEST_SECRET_SEED);

        $wasmHash = SorobanClient::install($this->createInstallRequest($keyPair, $server), true);

        $this->assertSame(self::TEST_WASM_HASH, $wasmHash);
        $this->assertSame(0, $mock->count());
    }

    /** @return array<string, array{string}> */
    public static function missingResultStatuses(): array
    {
        return [
            'failed transaction' => [GetTransactionResponse::STATUS_FAILED],
            'success without result metadata' => [GetTransactionResponse::STATUS_SUCCESS],
        ];
    }

    private function assertMissingResult(string $status, string $message, callable $submit): void
    {
        try {
            $submit();
            $this->fail('Expected a missing transaction result');
        } catch (Exception $e) {
            $this->assertSame($message, $e->getMessage());
            $this->assertSame(0, $e->getCode());
            if ($status === GetTransactionResponse::STATUS_FAILED) {
                $this->assertSame(SorobanTransactionFailedException::class, get_class($e));
                $this->assertSame($status, $e->getResponse()->status);
                $this->assertSame(self::FAILED_RESULT_XDR, $e->getResponse()->resultXdr);
            } else {
                $this->assertSame(Exception::class, get_class($e));
            }
        }
    }

    #[DataProvider('missingResultStatuses')]
    public function testInstallForceThrowsWhenWasmHashMissing(string $status): void
    {
        $mock = new MockHandler([
            $this->accountEntryResponse(),
            $this->simulateResponse(XdrSCVal::forBytes(hex2bin(self::TEST_WASM_HASH))),
            $this->sendTransactionResponse(),
            $this->getTransactionRpcResponse($status, null),
        ]);
        $server = $this->createMockedServer($mock);
        $keyPair = KeyPair::fromSeed(self::TEST_SECRET_SEED);

        $this->assertMissingResult($status, 'Could not get wasm hash for installed contract',
            fn () => SorobanClient::install($this->createInstallRequest($keyPair, $server), true));
    }

    // ---------------------------------------------------------------------
    // deploy
    // ---------------------------------------------------------------------

    #[DataProvider('missingResultStatuses')]
    public function testDeployThrowsWhenNoContractIdReturned(string $status): void
    {
        $mock = new MockHandler([
            // deploy loads the spec from the uploaded code before deploying;
            // an empty result leaves the client on the forClientOptions fallback.
            $this->emptyLedgerEntriesResponse(),
            $this->accountEntryResponse(),
            $this->simulateResponse(XdrSCVal::forVoid(), true),
            $this->sendTransactionResponse(),
            $this->getTransactionRpcResponse($status, null),
        ]);
        $server = $this->createMockedServer($mock);
        $keyPair = KeyPair::fromSeed(self::TEST_SECRET_SEED);

        $deployRequest = new DeployRequest(
            rpcUrl: self::TEST_RPC_URL,
            network: $this->testNetwork,
            sourceAccountKeyPair: $keyPair,
            wasmHash: self::TEST_WASM_HASH,
            constructorArgs: [XdrSCVal::forU32(1)],
            server: $server,
        );

        $this->assertMissingResult($status, 'Could not get contract id for deployed contract',
            fn () => SorobanClient::deploy($deployRequest));
    }

    public function testDeployLoadsSpecBeforeDeploying(): void
    {
        $wasmHash = hash('sha256', 'test-wasm', true);
        $byteCode = $this->createContractByteCode('hello');
        $createdContract = Address::fromContractId(StrKey::decodeContractIdHex(self::TEST_CONTRACT_ID))->toXdrSCVal();

        // The spec loads from the uploaded code before the deployment; the
        // returned client carries it without reading back the instance entry
        // the deployment just wrote (an exhausted mock proves no such read).
        $mock = new MockHandler([
            $this->ledgerEntryResponse($this->contractCodeEntryData($wasmHash, $byteCode)),
            $this->accountEntryResponse(),
            $this->simulateResponse(XdrSCVal::forVoid(), true),
            $this->sendTransactionResponse(),
            $this->getTransactionRpcResponse(GetTransactionResponse::STATUS_SUCCESS, $createdContract),
        ]);
        $server = $this->createMockedServer($mock);
        $keyPair = KeyPair::fromSeed(self::TEST_SECRET_SEED);

        $deployRequest = new DeployRequest(
            rpcUrl: self::TEST_RPC_URL,
            network: $this->testNetwork,
            sourceAccountKeyPair: $keyPair,
            wasmHash: bin2hex($wasmHash),
            constructorArgs: [XdrSCVal::forU32(1)],
            server: $server,
        );

        $client = SorobanClient::deploy($deployRequest);

        $this->assertContains('hello', $client->getMethodNames());
        $this->assertSame(self::TEST_CONTRACT_ID, $client->getContractId());
        $this->assertSame(0, $mock->count());
    }

    // ---------------------------------------------------------------------
    // deployFromExternalRef
    // ---------------------------------------------------------------------

    public function testDeployFromExternalRefResolvesAndDeploys(): void
    {
        $wasmHash = hash('sha256', 'test-wasm', true);
        $byteCode = $this->createContractByteCode('hello');
        $createdContract = Address::fromContractId(StrKey::decodeContractIdHex(self::TEST_CONTRACT_ID))->toXdrSCVal();
        $salt = str_repeat("\x11", 32);

        // Resolution reads the tag entry, the spec loads from the resolved code,
        // then the usual deploy flow follows.
        $mock = new MockHandler([
            $this->ledgerEntryResponse($this->executableTagEntryData(
                self::TEST_OWNER_ID_HEX, self::TEST_EXECUTABLE_TAG, XdrSCVal::forBytes($wasmHash))),
            $this->ledgerEntryResponse($this->contractCodeEntryData($wasmHash, $byteCode)),
            $this->accountEntryResponse(),
            $this->simulateResponse(XdrSCVal::forVoid(), true),
            $this->sendTransactionResponse(),
            $this->getTransactionRpcResponse(GetTransactionResponse::STATUS_SUCCESS, $createdContract),
        ]);
        $history = [];
        $server = $this->createMockedServer($mock, $history);
        $keyPair = KeyPair::fromSeed(self::TEST_SECRET_SEED);

        $deployRequest = new DeployFromExternalRefRequest(
            rpcUrl: self::TEST_RPC_URL,
            network: $this->testNetwork,
            sourceAccountKeyPair: $keyPair,
            executableOwner: Address::fromContractId(self::TEST_OWNER_ID_HEX),
            tag: self::TEST_EXECUTABLE_TAG,
            constructorArgs: [XdrSCVal::forU32(1)],
            salt: $salt,
            server: $server,
        );

        $client = SorobanClient::deployFromExternalRef($deployRequest);

        $this->assertContains('hello', $client->getMethodNames());
        $this->assertSame(self::TEST_CONTRACT_ID, $client->getContractId());
        $this->assertSame(0, $mock->count());

        // The resolution asks for the owner's executable tag entry and the preload
        // for the code entry under the exact hash the resolver returned.
        $tagKey = $this->requestedLedgerKey($history, 0);
        $this->assertSame(self::TEST_OWNER_ID_HEX, $tagKey->contractData->contract->contractId);
        $this->assertSame(self::TEST_EXECUTABLE_TAG, $tagKey->contractData->key->executableTag);
        $codeKey = $this->requestedLedgerKey($history, 1);
        $this->assertSame($wasmHash, $codeKey->contractCode->hash);

        $hostFunction = $this->capturedCreateHostFunction($history);
        $this->assertInstanceOf(CreateContractFromExternalRefWithConstructorHostFunction::class, $hostFunction);
        $this->assertSame(self::TEST_ACCOUNT_ID, $hostFunction->getAddress()->accountId);
        $this->assertSame(self::TEST_OWNER_ID_HEX, $hostFunction->getExecutableOwner()->contractId);
        $this->assertSame(self::TEST_EXECUTABLE_TAG, $hostFunction->getTag());
        $this->assertSame($salt, $hostFunction->getSalt());
        $this->assertCount(1, $hostFunction->getConstructorArgs());
        $this->assertEquals(1, $hostFunction->getConstructorArgs()[0]->u32);
    }

    public function testDeployFromExternalRefWithoutConstructorArgsUsesV2WithEmptyVector(): void
    {
        $wasmHash = hash('sha256', 'test-wasm', true);
        $byteCode = $this->createContractByteCode('hello');
        $createdContract = Address::fromContractId(StrKey::decodeContractIdHex(self::TEST_CONTRACT_ID))->toXdrSCVal();

        $mock = new MockHandler([
            $this->ledgerEntryResponse($this->executableTagEntryData(
                self::TEST_OWNER_ID_HEX, self::TEST_EXECUTABLE_TAG, XdrSCVal::forBytes($wasmHash))),
            $this->ledgerEntryResponse($this->contractCodeEntryData($wasmHash, $byteCode)),
            $this->accountEntryResponse(),
            $this->simulateResponse(XdrSCVal::forVoid(), true),
            $this->sendTransactionResponse(),
            $this->getTransactionRpcResponse(GetTransactionResponse::STATUS_SUCCESS, $createdContract),
        ]);
        $history = [];
        $server = $this->createMockedServer($mock, $history);
        $keyPair = KeyPair::fromSeed(self::TEST_SECRET_SEED);

        $deployRequest = new DeployFromExternalRefRequest(
            rpcUrl: self::TEST_RPC_URL,
            network: $this->testNetwork,
            sourceAccountKeyPair: $keyPair,
            executableOwner: Address::fromContractId(self::TEST_OWNER_ID_HEX),
            tag: self::TEST_EXECUTABLE_TAG,
            server: $server,
        );

        $client = SorobanClient::deployFromExternalRef($deployRequest);

        $this->assertSame(self::TEST_CONTRACT_ID, $client->getContractId());
        $this->assertSame(0, $mock->count());

        $hostFunction = $this->capturedCreateHostFunction($history);
        $this->assertInstanceOf(CreateContractFromExternalRefWithConstructorHostFunction::class, $hostFunction);
        $this->assertSame(self::TEST_ACCOUNT_ID, $hostFunction->getAddress()->accountId);
        $this->assertSame(self::TEST_OWNER_ID_HEX, $hostFunction->getExecutableOwner()->contractId);
        $this->assertSame(self::TEST_EXECUTABLE_TAG, $hostFunction->getTag());
        $this->assertSame(32, strlen($hostFunction->getSalt()));
        $this->assertCount(0, $hostFunction->getConstructorArgs());
    }

    public function testDeployFromExternalRefWithEmptyConstructorArgsUsesV2WithEmptyVector(): void
    {
        $wasmHash = hash('sha256', 'test-wasm', true);
        $byteCode = $this->createContractByteCode('hello');
        $createdContract = Address::fromContractId(StrKey::decodeContractIdHex(self::TEST_CONTRACT_ID))->toXdrSCVal();

        $mock = new MockHandler([
            $this->ledgerEntryResponse($this->executableTagEntryData(
                self::TEST_OWNER_ID_HEX, self::TEST_EXECUTABLE_TAG, XdrSCVal::forBytes($wasmHash))),
            $this->ledgerEntryResponse($this->contractCodeEntryData($wasmHash, $byteCode)),
            $this->accountEntryResponse(),
            $this->simulateResponse(XdrSCVal::forVoid(), true),
            $this->sendTransactionResponse(),
            $this->getTransactionRpcResponse(GetTransactionResponse::STATUS_SUCCESS, $createdContract),
        ]);
        $history = [];
        $server = $this->createMockedServer($mock, $history);
        $keyPair = KeyPair::fromSeed(self::TEST_SECRET_SEED);

        $deployRequest = new DeployFromExternalRefRequest(
            rpcUrl: self::TEST_RPC_URL,
            network: $this->testNetwork,
            sourceAccountKeyPair: $keyPair,
            executableOwner: Address::fromContractId(self::TEST_OWNER_ID_HEX),
            tag: self::TEST_EXECUTABLE_TAG,
            constructorArgs: [],
            server: $server,
        );

        $client = SorobanClient::deployFromExternalRef($deployRequest);

        $this->assertSame(self::TEST_CONTRACT_ID, $client->getContractId());
        $this->assertSame(0, $mock->count());

        $hostFunction = $this->capturedCreateHostFunction($history);
        $this->assertInstanceOf(CreateContractFromExternalRefWithConstructorHostFunction::class, $hostFunction);
        $this->assertCount(0, $hostFunction->getConstructorArgs());
    }

    public function testDeployFromExternalRefThrowsWhenTagEntryMissing(): void
    {
        $mock = new MockHandler([
            $this->emptyLedgerEntriesResponse(),
        ]);
        $server = $this->createMockedServer($mock);
        $keyPair = KeyPair::fromSeed(self::TEST_SECRET_SEED);

        $deployRequest = new DeployFromExternalRefRequest(
            rpcUrl: self::TEST_RPC_URL,
            network: $this->testNetwork,
            sourceAccountKeyPair: $keyPair,
            executableOwner: Address::fromContractId(self::TEST_OWNER_ID_HEX),
            tag: self::TEST_EXECUTABLE_TAG,
            server: $server,
        );

        $caught = null;
        try {
            SorobanClient::deployFromExternalRef($deployRequest);
        } catch (Exception $e) {
            $caught = $e;
        }
        $this->assertNotNull($caught, 'expected an exception for an unresolvable reference');
        $this->assertStringContainsString('does not resolve', $caught->getMessage());
        $this->assertStringContainsString(
            StrKey::encodeContractIdHex(self::TEST_OWNER_ID_HEX), $caught->getMessage());
        $this->assertStringContainsString(self::TEST_EXECUTABLE_TAG, $caught->getMessage());
        $this->assertSame(0, $mock->count());
    }

    public function testDeployFromExternalRefPropagatesMalformedReferenceError(): void
    {
        // A tag entry whose value is not a 32-byte SCV_BYTES makes the resolver throw
        // InvalidArgumentException; deployFromExternalRef passes it through unchanged.
        $mock = new MockHandler([
            $this->ledgerEntryResponse($this->executableTagEntryData(
                self::TEST_OWNER_ID_HEX, self::TEST_EXECUTABLE_TAG, XdrSCVal::forSymbol('nope'))),
        ]);
        $server = $this->createMockedServer($mock);
        $keyPair = KeyPair::fromSeed(self::TEST_SECRET_SEED);

        $deployRequest = new DeployFromExternalRefRequest(
            rpcUrl: self::TEST_RPC_URL,
            network: $this->testNetwork,
            sourceAccountKeyPair: $keyPair,
            executableOwner: Address::fromContractId(self::TEST_OWNER_ID_HEX),
            tag: self::TEST_EXECUTABLE_TAG,
            server: $server,
        );

        try {
            SorobanClient::deployFromExternalRef($deployRequest);
            $this->fail('expected InvalidArgumentException for a malformed reference');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('does not hold a 32-byte wasm hash', $e->getMessage());
        }
        $this->assertSame(0, $mock->count());
    }

    public function testDeployFromExternalRefRejectsNonContractOwnerBeforeAnyRequest(): void
    {
        // The resolver rejects a non-contract owner before issuing any request; an
        // empty mock queue turns any request into a different failure than the one
        // expected here.
        $mock = new MockHandler([]);
        $server = $this->createMockedServer($mock);
        $keyPair = KeyPair::fromSeed(self::TEST_SECRET_SEED);

        $deployRequest = new DeployFromExternalRefRequest(
            rpcUrl: self::TEST_RPC_URL,
            network: $this->testNetwork,
            sourceAccountKeyPair: $keyPair,
            executableOwner: Address::fromAccountId(self::TEST_ACCOUNT_ID),
            tag: self::TEST_EXECUTABLE_TAG,
            server: $server,
        );

        try {
            SorobanClient::deployFromExternalRef($deployRequest);
            $this->fail('expected InvalidArgumentException for a non-contract owner');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('is not a contract address', $e->getMessage());
            $this->assertStringContainsString(self::TEST_ACCOUNT_ID, $e->getMessage());
        }
    }

    public function testDeployFromExternalRefFallsBackWhenCodeEntryMissing(): void
    {
        $wasmHash = hash('sha256', 'test-wasm', true);
        $createdContract = Address::fromContractId(StrKey::decodeContractIdHex(self::TEST_CONTRACT_ID))->toXdrSCVal();

        // Without a code entry, the deployed contract is loaded by its id.
        $mock = new MockHandler([
            $this->ledgerEntryResponse($this->executableTagEntryData(
                self::TEST_OWNER_ID_HEX, self::TEST_EXECUTABLE_TAG, XdrSCVal::forBytes($wasmHash))),
            $this->emptyLedgerEntriesResponse(),
            $this->accountEntryResponse(),
            $this->simulateResponse(XdrSCVal::forVoid(), true),
            $this->sendTransactionResponse(),
            $this->getTransactionRpcResponse(GetTransactionResponse::STATUS_SUCCESS, $createdContract),
            $this->ledgerEntryResponse($this->contractInstanceEntryData($wasmHash)),
            $this->ledgerEntryResponse($this->contractCodeEntryData($wasmHash, $this->createContractByteCode('hello'))),
        ]);
        $history = [];
        $server = $this->createMockedServer($mock, $history);
        $keyPair = KeyPair::fromSeed(self::TEST_SECRET_SEED);

        $deployRequest = new DeployFromExternalRefRequest(
            rpcUrl: self::TEST_RPC_URL,
            network: $this->testNetwork,
            sourceAccountKeyPair: $keyPair,
            executableOwner: Address::fromContractId(self::TEST_OWNER_ID_HEX),
            tag: self::TEST_EXECUTABLE_TAG,
            logger: new NullLogger(),
            server: $server,
        );

        $client = SorobanClient::deployFromExternalRef($deployRequest);

        $this->assertSame(['hello'], $client->getMethodNames());
        $this->assertSame(self::TEST_CONTRACT_ID, $client->getContractId());
        $this->assertSame(0, $mock->count());
        $methods = array_map(static fn($item) => json_decode((string)$item['request']->getBody(), true)['method'], $history);
        $this->assertSame([
            'getLedgerEntries', 'getLedgerEntries', 'getLedgerEntries', 'simulateTransaction',
            'sendTransaction', 'getTransaction', 'getLedgerEntries', 'getLedgerEntries',
        ], $methods);
        $instanceKey = $this->requestedLedgerKey($history, 6);
        $this->assertNotNull($instanceKey->contractData);
        $this->assertSame(StrKey::decodeContractIdHex(self::TEST_CONTRACT_ID), $instanceKey->contractData->contract->contractId);
        $this->assertSame(XdrSCValType::SCV_LEDGER_KEY_CONTRACT_INSTANCE, $instanceKey->contractData->key->type->value);
    }

    public function testDeployRejectsInvalidSpecBeforeDeployment(): void
    {
        $wasmHash = hash('sha256', 'test-wasm', true);
        $mock = new MockHandler([
            $this->ledgerEntryResponse($this->contractCodeEntryData($wasmHash, $this->contractByteCodeWithInvalidSpec())),
        ]);
        $history = [];
        $server = $this->createMockedServer($mock, $history);
        $request = new DeployRequest(
            rpcUrl: self::TEST_RPC_URL,
            network: $this->testNetwork,
            sourceAccountKeyPair: KeyPair::fromSeed(self::TEST_SECRET_SEED),
            wasmHash: bin2hex($wasmHash),
            server: $server,
        );

        try {
            SorobanClient::deploy($request);
            $this->fail('Expected a parser exception before deployment');
        } catch (SorobanContractParserException $e) {
            $this->assertSame(
                'invalid byte code: the contractspecv0 entry at byte offset 342 does not decode: Unknown enum value: 6',
                $e->getMessage(),
            );
        }
        $methods = array_map(static fn($item) => json_decode((string)$item['request']->getBody(), true)['method'], $history);
        $this->assertSame(['getLedgerEntries'], $methods);
    }

    public function testDeployFromExternalRefRejectsInvalidSpecBeforeDeployment(): void
    {
        $wasmHash = hash('sha256', 'test-wasm', true);
        $mock = new MockHandler([
            $this->ledgerEntryResponse($this->executableTagEntryData(
                self::TEST_OWNER_ID_HEX, self::TEST_EXECUTABLE_TAG, XdrSCVal::forBytes($wasmHash))),
            $this->ledgerEntryResponse($this->contractCodeEntryData($wasmHash, $this->contractByteCodeWithInvalidSpec())),
        ]);
        $history = [];
        $server = $this->createMockedServer($mock, $history);
        $request = new DeployFromExternalRefRequest(
            rpcUrl: self::TEST_RPC_URL,
            network: $this->testNetwork,
            sourceAccountKeyPair: KeyPair::fromSeed(self::TEST_SECRET_SEED),
            executableOwner: Address::fromContractId(self::TEST_OWNER_ID_HEX),
            tag: self::TEST_EXECUTABLE_TAG,
            server: $server,
        );

        try {
            SorobanClient::deployFromExternalRef($request);
            $this->fail('Expected a parser exception before deployment');
        } catch (SorobanContractParserException $e) {
            $this->assertSame(
                'invalid byte code: the contractspecv0 entry at byte offset 342 does not decode: Unknown enum value: 6',
                $e->getMessage(),
            );
        }
        $methods = array_map(static fn($item) => json_decode((string)$item['request']->getBody(), true)['method'], $history);
        $this->assertSame(['getLedgerEntries', 'getLedgerEntries'], $methods);
    }

    public function testDeployReusesEmptySpecWithoutReadingContract(): void
    {
        $wasmHash = hash('sha256', 'test-wasm', true);
        $mock = new MockHandler([
            $this->ledgerEntryResponse($this->contractCodeEntryData($wasmHash, $this->contractByteCodeWithEmptySpec())),
            $this->accountEntryResponse(),
            $this->simulateResponse(XdrSCVal::forVoid(), true),
            $this->sendTransactionResponse(),
            $this->getTransactionRpcResponse(GetTransactionResponse::STATUS_SUCCESS,
                Address::fromContractId(self::TEST_CONTRACT_ID)->toXdrSCVal()),
        ]);
        $history = [];
        $server = $this->createMockedServer($mock, $history);
        $request = new DeployRequest(
            rpcUrl: self::TEST_RPC_URL,
            network: $this->testNetwork,
            sourceAccountKeyPair: KeyPair::fromSeed(self::TEST_SECRET_SEED),
            wasmHash: bin2hex($wasmHash),
            server: $server,
        );

        $client = SorobanClient::deploy($request);

        $this->assertSame(self::TEST_CONTRACT_ID, $client->getContractId());
        $this->assertSame([], $client->getMethodNames());
        $methods = array_map(static fn($item) => json_decode((string)$item['request']->getBody(), true)['method'], $history);
        $this->assertSame([
            'getLedgerEntries', 'getLedgerEntries', 'simulateTransaction', 'sendTransaction', 'getTransaction',
        ], $methods);
    }

    public function testDeployFromExternalRefReusesEmptySpecWithoutReadingContract(): void
    {
        $wasmHash = hash('sha256', 'test-wasm', true);
        $mock = new MockHandler([
            $this->ledgerEntryResponse($this->executableTagEntryData(
                self::TEST_OWNER_ID_HEX, self::TEST_EXECUTABLE_TAG, XdrSCVal::forBytes($wasmHash))),
            $this->ledgerEntryResponse($this->contractCodeEntryData($wasmHash, $this->contractByteCodeWithEmptySpec())),
            $this->accountEntryResponse(),
            $this->simulateResponse(XdrSCVal::forVoid(), true),
            $this->sendTransactionResponse(),
            $this->getTransactionRpcResponse(GetTransactionResponse::STATUS_SUCCESS,
                Address::fromContractId(self::TEST_CONTRACT_ID)->toXdrSCVal()),
        ]);
        $history = [];
        $server = $this->createMockedServer($mock, $history);
        $request = new DeployFromExternalRefRequest(
            rpcUrl: self::TEST_RPC_URL,
            network: $this->testNetwork,
            sourceAccountKeyPair: KeyPair::fromSeed(self::TEST_SECRET_SEED),
            executableOwner: Address::fromContractId(self::TEST_OWNER_ID_HEX),
            tag: self::TEST_EXECUTABLE_TAG,
            server: $server,
        );

        $client = SorobanClient::deployFromExternalRef($request);

        $this->assertSame(self::TEST_CONTRACT_ID, $client->getContractId());
        $this->assertSame([], $client->getMethodNames());
        $methods = array_map(static fn($item) => json_decode((string)$item['request']->getBody(), true)['method'], $history);
        $this->assertSame([
            'getLedgerEntries', 'getLedgerEntries', 'getLedgerEntries', 'simulateTransaction',
            'sendTransaction', 'getTransaction',
        ], $methods);
    }

    public function testDeployFallsBackWhenCodeEntryMissing(): void
    {
        $wasmHash = hash('sha256', 'test-wasm', true);
        $mock = new MockHandler([
            $this->emptyLedgerEntriesResponse(),
            $this->accountEntryResponse(),
            $this->simulateResponse(XdrSCVal::forVoid(), true),
            $this->sendTransactionResponse(),
            $this->getTransactionRpcResponse(GetTransactionResponse::STATUS_SUCCESS,
                Address::fromContractId(self::TEST_CONTRACT_ID)->toXdrSCVal()),
            $this->ledgerEntryResponse($this->contractInstanceEntryData($wasmHash)),
            $this->ledgerEntryResponse($this->contractCodeEntryData($wasmHash, $this->createContractByteCode('hello'))),
        ]);
        $history = [];
        $server = $this->createMockedServer($mock, $history);
        $request = new DeployRequest(
            rpcUrl: self::TEST_RPC_URL,
            network: $this->testNetwork,
            sourceAccountKeyPair: KeyPair::fromSeed(self::TEST_SECRET_SEED),
            wasmHash: bin2hex($wasmHash),
            server: $server,
        );

        $client = SorobanClient::deploy($request);

        $this->assertSame(self::TEST_CONTRACT_ID, $client->getContractId());
        $this->assertSame(['hello'], $client->getMethodNames());
        $methods = array_map(static fn($item) => json_decode((string)$item['request']->getBody(), true)['method'], $history);
        $this->assertSame([
            'getLedgerEntries', 'getLedgerEntries', 'simulateTransaction', 'sendTransaction',
            'getTransaction', 'getLedgerEntries', 'getLedgerEntries',
        ], $methods);
        $instanceKey = $this->requestedLedgerKey($history, 5);
        $this->assertNotNull($instanceKey->contractData);
        $this->assertSame(StrKey::decodeContractIdHex(self::TEST_CONTRACT_ID), $instanceKey->contractData->contract->contractId);
        $this->assertSame(XdrSCValType::SCV_LEDGER_KEY_CONTRACT_INSTANCE, $instanceKey->contractData->key->type->value);
    }

    #[DataProvider('missingResultStatuses')]
    public function testDeployFromExternalRefThrowsWhenNoContractIdReturned(string $status): void
    {
        $wasmHash = hash('sha256', 'test-wasm', true);
        $byteCode = $this->createContractByteCode('hello');

        $mock = new MockHandler([
            $this->ledgerEntryResponse($this->executableTagEntryData(
                self::TEST_OWNER_ID_HEX, self::TEST_EXECUTABLE_TAG, XdrSCVal::forBytes($wasmHash))),
            $this->ledgerEntryResponse($this->contractCodeEntryData($wasmHash, $byteCode)),
            $this->accountEntryResponse(),
            $this->simulateResponse(XdrSCVal::forVoid(), true),
            $this->sendTransactionResponse(),
            $this->getTransactionRpcResponse($status, null),
        ]);
        $server = $this->createMockedServer($mock);
        $keyPair = KeyPair::fromSeed(self::TEST_SECRET_SEED);

        $deployRequest = new DeployFromExternalRefRequest(
            rpcUrl: self::TEST_RPC_URL,
            network: $this->testNetwork,
            sourceAccountKeyPair: $keyPair,
            executableOwner: Address::fromContractId(self::TEST_OWNER_ID_HEX),
            tag: self::TEST_EXECUTABLE_TAG,
            server: $server,
        );

        $this->assertMissingResult($status, 'Could not get contract id for deployed contract',
            fn () => SorobanClient::deployFromExternalRef($deployRequest));
    }

    // ---------------------------------------------------------------------
    // forClientOptions
    // ---------------------------------------------------------------------

    public function testForClientOptionsLoadsSpecFromChain(): void
    {
        $wasmHash = hash('sha256', 'test-wasm', true);
        $byteCode = $this->createContractByteCode('hello');

        // forClientOptions loads the contract instance entry first to resolve the wasm id,
        // then the contract code entry containing the byte code with the embedded spec
        $mock = new MockHandler([
            $this->ledgerEntryResponse($this->contractInstanceEntryData($wasmHash)),
            $this->ledgerEntryResponse($this->contractCodeEntryData($wasmHash, $byteCode)),
        ]);
        $server = $this->createMockedServer($mock);

        $client = SorobanClient::forClientOptions($this->createClientOptions(server: $server));

        $this->assertContains('hello', $client->getMethodNames());
        $this->assertSame(self::TEST_CONTRACT_ID, $client->getContractId());
        $this->assertSame(0, $mock->count());
    }

    public function testForClientOptionsThrowsWhenContractNotFound(): void
    {
        $mock = new MockHandler([
            $this->emptyLedgerEntriesResponse(),
            $this->emptyLedgerEntriesResponse(),
        ]);
        $history = [];
        $server = $this->createMockedServer($mock, $history);

        try {
            SorobanClient::forClientOptions($this->createClientOptions(server: $server));
            $this->fail('Expected an exception');
        } catch (Exception $e) {
            $this->assertSame('Could not load contract info for the contract: ' . self::TEST_CONTRACT_ID,
                $e->getMessage());
        }
        $this->assertCount(2, $history);
        $this->assertInstanceKeyRequest($history, 0);
        $this->assertInstanceKeyRequest($history, 1);
        $this->assertSame(0, $mock->count());
    }

    public function testForClientOptionsRejectsNonContractIdBeforeAnyRequest(): void
    {
        $mock = new MockHandler([]);
        $server = $this->createMockedServer($mock);
        $muxed = 'WA3D5KRYM6CB7OWQ6TWYRR3Z4T7GNZLKERYNZGGA5SOAOPIFY6YQGAAAAAAAAAPCIA6IG';
        $muxedAccount = 'MA7QYNF7SOWQ3GLR2BGMZEHXAVIRZA4KVWLTJJFC7MGXUA74P7UJUAAAAAAAAAAAACJUQ';
        $prefix = 'The contract to load must be a contract (C...) address';
        $cases = [
            $muxed => "$prefix, got a muxed contract (W...) address: $muxed; use its base contract (C...) address",
            $muxedAccount => "$prefix, got a muxed account (M...) address: $muxedAccount",
        ];
        foreach ($cases as $id => $message) {
            $options = new ClientOptions(sourceAccountKeyPair: KeyPair::fromAccountId(self::TEST_ACCOUNT_ID),
                contractId: $id, network: $this->testNetwork, rpcUrl: self::TEST_RPC_URL, server: $server);
            try {
                SorobanClient::forClientOptions($options);
                $this->fail('Accepted ' . $id);
            } catch (InvalidArgumentException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }
        $this->assertNull($mock->getLastRequest());
    }

    public function testForClientOptionsOpensStellarAssetContractAfterTwoInstanceReads(): void
    {
        $mock = new MockHandler([
            $this->ledgerEntryResponse($this->instanceEntryDataWithExecutable(XdrContractExecutable::forToken())),
            $this->ledgerEntryResponse($this->instanceEntryDataWithExecutable(XdrContractExecutable::forToken())),
        ]);
        $history = [];
        $server = $this->createMockedServer($mock, $history);
        $options = $this->createClientOptions(KeyPair::random(), $server);

        $client = SorobanClient::forClientOptions($options);

        $names = $client->getMethodNames();
        sort($names, SORT_STRING);
        $this->assertSame([
            'admin', 'allowance', 'approve', 'authorized', 'balance', 'burn', 'burn_from', 'clawback',
            'decimals', 'mint', 'name', 'set_admin', 'set_authorized', 'symbol', 'transfer',
            'transfer_from', 'trust',
        ], $names);
        $this->assertCount(30, $client->getSpecEntries());
        $this->assertSame($options, $client->getOptions());
        $this->assertSame(0, $mock->count());
        $this->assertCount(2, $history);
        $this->assertInstanceKeyRequest($history, 0);
        $this->assertInstanceKeyRequest($history, 1);
    }

    public function testForClientOptionsCallsTheServersContractInfoLoader(): void
    {
        $mock = new MockHandler([]);
        $server = new class(self::TEST_RPC_URL, new Client(['handler' => HandlerStack::create($mock)]))
            extends SorobanServer {
            public ?SorobanContractInfo $info = null;
            /** @var array<string> */
            public array $loadedContractIds = [];

            public function loadContractInfoForContractId(string $contractId): ?SorobanContractInfo
            {
                $this->loadedContractIds[] = $contractId;
                return $this->info;
            }
        };
        $server->info = new SorobanContractInfo(0, 0, $this->createSpecEntries(), []);

        $client = SorobanClient::forClientOptions($this->createClientOptions(server: $server));

        $this->assertSame(['hello', 'add'], $client->getMethodNames());
        $this->assertSame([self::TEST_CONTRACT_ID], $server->loadedContractIds);
        $this->assertNull($mock->getLastRequest());
    }

    public function testForClientOptionsWasmInstanceRequestsInstanceThenCode(): void
    {
        $wasmHash = hash('sha256', 'test-wasm', true);
        $mock = new MockHandler([
            $this->ledgerEntryResponse($this->contractInstanceEntryData($wasmHash)),
            $this->ledgerEntryResponse($this->contractCodeEntryData($wasmHash, $this->createContractByteCode('hello'))),
        ]);
        $history = [];
        $server = $this->createMockedServer($mock, $history);

        $client = SorobanClient::forClientOptions($this->createClientOptions(server: $server));

        $this->assertSame(['hello'], $client->getMethodNames());
        $this->assertCount(2, $history);
        $this->assertInstanceKeyRequest($history, 0);
        $this->assertSame($wasmHash, $this->requestedLedgerKey($history, 1)->contractCode->hash);
        $this->assertSame(0, $mock->count());
    }

    public function testForClientOptionsExternalRefInstanceRequestsInstanceTagEntryAndCode(): void
    {
        $wasmHash = hash('sha256', 'test-wasm', true);
        $executable = XdrContractExecutable::forExternalRef(
            Address::fromContractId(self::TEST_OWNER_ID_HEX)->toXdr(), self::TEST_EXECUTABLE_TAG);
        $mock = new MockHandler([
            $this->ledgerEntryResponse($this->instanceEntryDataWithExecutable($executable)),
            $this->ledgerEntryResponse($this->executableTagEntryData(
                self::TEST_OWNER_ID_HEX, self::TEST_EXECUTABLE_TAG, XdrSCVal::forBytes($wasmHash))),
            $this->ledgerEntryResponse($this->contractCodeEntryData($wasmHash, $this->createContractByteCode('hello'))),
        ]);
        $history = [];
        $server = $this->createMockedServer($mock, $history);

        $client = SorobanClient::forClientOptions($this->createClientOptions(server: $server));

        $this->assertSame(['hello'], $client->getMethodNames());
        $this->assertCount(3, $history);
        $this->assertInstanceKeyRequest($history, 0);
        $tagKey = $this->requestedLedgerKey($history, 1);
        $this->assertSame(self::TEST_OWNER_ID_HEX, $tagKey->contractData->contract->contractId);
        $this->assertSame(self::TEST_EXECUTABLE_TAG, $tagKey->contractData->key->executableTag);
        $this->assertSame($wasmHash, $this->requestedLedgerKey($history, 2)->contractCode->hash);
        $this->assertSame(0, $mock->count());
    }

    public function testForClientOptionsThrowsWhenExternalRefDoesNotResolve(): void
    {
        $executable = XdrContractExecutable::forExternalRef(
            Address::fromContractId(self::TEST_OWNER_ID_HEX)->toXdr(), self::TEST_EXECUTABLE_TAG);
        $mock = new MockHandler([
            $this->ledgerEntryResponse($this->instanceEntryDataWithExecutable($executable)),
            $this->emptyLedgerEntriesResponse(),
            $this->ledgerEntryResponse($this->instanceEntryDataWithExecutable($executable)),
        ]);
        $history = [];
        $server = $this->createMockedServer($mock, $history);

        try {
            SorobanClient::forClientOptions($this->createClientOptions(server: $server));
            $this->fail('Expected an exception');
        } catch (Exception $e) {
            $this->assertSame('Could not load contract info for the contract: ' . self::TEST_CONTRACT_ID,
                $e->getMessage());
        }
        $this->assertCount(3, $history);
        $this->assertInstanceKeyRequest($history, 0);
        $tagKey = $this->requestedLedgerKey($history, 1);
        $this->assertSame(self::TEST_OWNER_ID_HEX, $tagKey->contractData->contract->contractId);
        $this->assertSame(self::TEST_EXECUTABLE_TAG, $tagKey->contractData->key->executableTag);
        $this->assertInstanceKeyRequest($history, 2);
        $this->assertSame(0, $mock->count());
    }

    public function testForClientOptionsThrowsForInstanceWithoutExecutable(): void
    {
        $mock = new MockHandler([
            $this->ledgerEntryResponse($this->instanceKeyEntryData(XdrSCVal::forU32(1))),
            $this->ledgerEntryResponse($this->instanceKeyEntryData(XdrSCVal::forU32(1))),
        ]);
        $history = [];
        $server = $this->createMockedServer($mock, $history);

        try {
            SorobanClient::forClientOptions($this->createClientOptions(server: $server));
            $this->fail('Expected an exception');
        } catch (Exception $e) {
            $this->assertSame('Could not load contract info for the contract: ' . self::TEST_CONTRACT_ID,
                $e->getMessage());
        }
        $this->assertCount(2, $history);
        $this->assertInstanceKeyRequest($history, 0);
        $this->assertInstanceKeyRequest($history, 1);
        $this->assertSame(0, $mock->count());
    }

    public function testForSpecEntriesSendsNoRequestAndCarriesEntriesAndOptions(): void
    {
        $mock = new MockHandler([]);
        $server = $this->createMockedServer($mock);
        $specEntries = $this->createSpecEntries();
        $options = $this->createClientOptions(KeyPair::random(), $server);

        $client = SorobanClient::forSpecEntries($specEntries, $options);

        $this->assertSame($specEntries, $client->getSpecEntries());
        $this->assertSame($options, $client->getOptions());
        $this->assertSame(['hello', 'add'], $client->getMethodNames());
        $this->assertNull($mock->getLastRequest());
    }

    public function testForSpecEntriesReadOnlyReachesTransactionOptions(): void
    {
        $mock = new MockHandler([$this->simulateResponse(XdrSCVal::forVoid())]);
        $history = [];
        $server = $this->createMockedServer($mock, $history);
        $client = SorobanClient::forSpecEntries($this->createSpecEntries(),
            $this->createClientOptions(KeyPair::fromAccountId(SACClient::READ_ONLY_SOURCE_ACCOUNT_ID), $server), true);

        $tx = $client->buildInvokeMethodTx('hello');

        $this->assertTrue($tx->options->readOnly);
        $this->assertSame(['simulateTransaction'], $this->requestMethods($history));
        $this->assertSame(0, $mock->count());
    }

    public function testForSpecEntriesReadOnlyDefaultsToFalse(): void
    {
        $mock = new MockHandler([
            $this->accountEntryResponse(),
            $this->simulateResponse(XdrSCVal::forVoid()),
        ]);
        $history = [];
        $server = $this->createMockedServer($mock, $history);
        $client = SorobanClient::forSpecEntries($this->createSpecEntries(), $this->createClientOptions(server: $server));

        $tx = $client->buildInvokeMethodTx('hello');

        $this->assertFalse($tx->options->readOnly);
        $this->assertSame(['getLedgerEntries', 'simulateTransaction'], $this->requestMethods($history));
        $this->assertSame(0, $mock->count());
    }

    // ---------------------------------------------------------------------
    // helpers
    // ---------------------------------------------------------------------

    /**
     * Asserts that the recorded request at the given position reads the persistent
     * contract instance entry of the test contract.
     */
    private function assertInstanceKeyRequest(array $history, int $index): void
    {
        $key = $this->requestedLedgerKey($history, $index);
        $this->assertNotNull($key->contractData);
        $this->assertSame(StrKey::decodeContractIdHex(self::TEST_CONTRACT_ID),
            $key->contractData->contract->getCanonicalContractIdHex());
        $this->assertSame(XdrSCValType::SCV_LEDGER_KEY_CONTRACT_INSTANCE, $key->contractData->key->type->value);
        $this->assertSame(XdrContractDataDurability::PERSISTENT, $key->contractData->durability->value);
    }

    /**
     * The JSON-RPC method names of the recorded requests, in order.
     *
     * @return array<string>
     */
    private function requestMethods(array $history): array
    {
        return array_map(
            fn (array $entry) => json_decode((string)$entry['request']->getBody(), true)['method'],
            $history,
        );
    }

    /**
     * CONTRACT_DATA ledger entry holding the test contract's instance with the given executable.
     */
    private function instanceEntryDataWithExecutable(XdrContractExecutable $executable): XdrLedgerEntryData
    {
        return $this->instanceKeyEntryData(XdrSCVal::forContractInstance(new XdrSCContractInstance($executable)));
    }

    /**
     * CONTRACT_DATA ledger entry under the test contract's instance key holding the given value.
     */
    private function instanceKeyEntryData(XdrSCVal $instanceValue): XdrLedgerEntryData
    {
        $dataEntry = new XdrContractDataEntry(
            new XdrExtensionPoint(0),
            Address::fromContractId(self::TEST_CONTRACT_ID)->toXdr(),
            XdrSCVal::forLedgerKeyContractInstance(),
            XdrContractDataDurability::PERSISTENT(),
            $instanceValue,
        );
        $entryData = new XdrLedgerEntryData(XdrLedgerEntryType::CONTRACT_DATA());
        $entryData->contractData = $dataEntry;
        return $entryData;
    }

    /**
     * Creates a SorobanClient through its private constructor.
     *
     * @param ClientOptions|null $options client options, defaults to createClientOptions()
     * @param array<XdrSCSpecEntry>|null $specEntries spec entries, defaults to createSpecEntries()
     */
    private function createClient(?ClientOptions $options = null, ?array $specEntries = null): SorobanClient
    {
        $reflection = new ReflectionClass(SorobanClient::class);
        $client = $reflection->newInstanceWithoutConstructor();
        $constructor = $reflection->getConstructor();
        $constructor->invoke($client, $specEntries ?? $this->createSpecEntries(), $options ?? $this->createClientOptions());
        return $client;
    }

    /**
     * Creates a partial SorobanClient mock whose buildInvokeMethodTx returns the given transaction,
     * so that invokeMethod can be exercised without any RPC interaction.
     *
     * @param string $method expected method name
     * @param array<XdrSCVal>|null $args expected arguments
     * @param MethodOptions|null $methodOptions expected method options
     * @param AssembledTransaction $tx transaction to return from buildInvokeMethodTx
     */
    private function createClientWithStubbedBuild(
        string $method,
        ?array $args,
        ?MethodOptions $methodOptions,
        AssembledTransaction $tx,
    ): SorobanClient {
        $client = $this->getMockBuilder(SorobanClient::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['buildInvokeMethodTx'])
            ->getMock();
        $client->expects($this->once())
            ->method('buildInvokeMethodTx')
            ->with($method, $args, $methodOptions)
            ->willReturn($tx);
        return $client;
    }

    private function createClientOptions(?KeyPair $keyPair = null, ?SorobanServer $server = null): ClientOptions
    {
        return new ClientOptions(
            sourceAccountKeyPair: $keyPair ?? KeyPair::fromAccountId(self::TEST_ACCOUNT_ID),
            contractId: self::TEST_CONTRACT_ID,
            network: $this->testNetwork,
            rpcUrl: self::TEST_RPC_URL,
            server: $server,
        );
    }

    private function createInstallRequest(KeyPair $keyPair, ?SorobanServer $server = null): InstallRequest
    {
        return new InstallRequest(
            wasmBytes: "\x00asm\x01\x00\x00\x00",
            rpcUrl: self::TEST_RPC_URL,
            network: $this->testNetwork,
            sourceAccountKeyPair: $keyPair,
            server: $server,
        );
    }

    /**
     * SorobanServer that sends its RPC requests through a Guzzle client backed by the given
     * mock handler, so that all RPC requests are served from the queued responses.
     * When $history is given, every request/response pair is also recorded into it via
     * Guzzle's history middleware, so tests can decode what was submitted.
     *
     * @param array<array{request: \Psr\Http\Message\RequestInterface}>|null $history
     */
    private function createMockedServer(MockHandler $mock, ?array &$history = null): SorobanServer
    {
        $stack = HandlerStack::create($mock);
        if ($history !== null) {
            $stack->push(Middleware::history($history));
        }
        return new SorobanServer(self::TEST_RPC_URL, new Client(['handler' => $stack]));
    }

    /**
     * The ledger key of the recorded getLedgerEntries request at the given position.
     */
    private function requestedLedgerKey(array $history, int $index): XdrLedgerKey
    {
        $body = json_decode((string)$history[$index]['request']->getBody(), true);
        $this->assertSame('getLedgerEntries', $body['method']);
        $this->assertCount(1, $body['params']['keys']);
        return XdrLedgerKey::fromBase64Xdr($body['params']['keys'][0]);
    }

    /**
     * Decodes the transaction envelope submitted via sendTransaction from the recorded
     * request history and returns the host function of its invoke host function operation.
     */
    private function capturedCreateHostFunction(array $history): HostFunction
    {
        foreach ($history as $entry) {
            $body = json_decode((string)$entry['request']->getBody(), true);
            if (($body['method'] ?? null) === 'sendTransaction') {
                $tx = AbstractTransaction::fromEnvelopeBase64XdrString($body['params']['transaction']);
                $this->assertInstanceOf(Transaction::class, $tx);
                $op = $tx->getOperations()[0];
                $this->assertInstanceOf(InvokeHostFunctionOperation::class, $op);
                return $op->getFunction();
            }
        }
        $this->fail('no sendTransaction request captured');
    }

    /**
     * CONTRACT_DATA ledger entry holding the given value under the owner's executable
     * tag key, as served for a CAP-85 external reference resolution.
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
     * Spec entries with the functions hello and add, an UDT struct entry and a __constructor
     * function entry. SorobanClient must expose only hello and add as method names.
     *
     * @return array<XdrSCSpecEntry>
     */
    private function createSpecEntries(): array
    {
        return [
            $this->createFunctionEntry('hello'),
            $this->createStructEntry('TestStruct'),
            $this->createFunctionEntry('add'),
            $this->createFunctionEntry('__constructor'),
        ];
    }

    private function createFunctionEntry(string $name): XdrSCSpecEntry
    {
        $entry = new XdrSCSpecEntry(new XdrSCSpecEntryKind(XdrSCSpecEntryKind::SC_SPEC_ENTRY_FUNCTION_V0));
        $entry->functionV0 = new XdrSCSpecFunctionV0(
            '',
            $name,
            [],
            [new XdrSCSpecTypeDef(XdrSCSpecType::VOID())],
        );
        return $entry;
    }

    private function createStructEntry(string $name): XdrSCSpecEntry
    {
        $entry = new XdrSCSpecEntry(new XdrSCSpecEntryKind(XdrSCSpecEntryKind::SC_SPEC_ENTRY_UDT_STRUCT_V0));
        $entry->udtStructV0 = new XdrSCSpecUDTStructV0('', '', $name, []);
        return $entry;
    }

    /**
     * Synthetic contract byte code containing an env meta section followed by a spec section
     * with a single function entry, as parsed by SorobanContractParser.
     */
    private function createContractByteCode(string $functionName): string
    {
        $envMeta = new XdrSCEnvMetaEntry(new XdrSCEnvMetaKind(XdrSCEnvMetaKind::SC_ENV_META_KIND_INTERFACE_VERSION));
        $envMeta->interfaceVersion = new XdrSCEnvMetaEntryInterfaceVersion(23, 0);
        $specEntry = $this->createFunctionEntry($functionName);
        return TestUtils::wasmModule([
            'contractenvmetav0' => $envMeta->encode(),
            'contractspecv0' => $specEntry->encode(),
        ]);
    }

    private function contractByteCodeWithInvalidSpec(): string
    {
        $byteCode = file_get_contents(__DIR__ . '/../../wasm/soroban_hello_world_contract.wasm');
        $specStart = strpos($byteCode, 'contractspecv0') + strlen('contractspecv0');
        return substr_replace($byteCode, pack('N', 6), $specStart, 4);
    }

    private function contractByteCodeWithEmptySpec(): string
    {
        $byteCode = file_get_contents(__DIR__ . '/../../wasm/soroban_hello_world_contract.wasm');
        $specStart = strpos($byteCode, 'contractspecv0') + strlen('contractspecv0');
        $spec = XdrSCSpecEntry::decode(new XdrBuffer(substr($byteCode, $specStart)));
        // The fixture's spec has one entry and one-byte section and name lengths.
        return substr($byteCode, 0, $specStart - 17) . TestUtils::wasmCustomSection('contractspecv0', '')
            . substr($byteCode, $specStart + strlen($spec->encode()));
    }

    /**
     * CONTRACT_DATA ledger entry holding the contract instance with a wasm executable.
     */
    private function contractInstanceEntryData(string $wasmHash): XdrLedgerEntryData
    {
        $instance = new XdrSCContractInstance(XdrContractExecutable::forWasmId(bin2hex($wasmHash)));
        $dataEntry = new XdrContractDataEntry(
            new XdrExtensionPoint(0),
            Address::fromContractId(self::TEST_CONTRACT_ID)->toXdr(),
            XdrSCVal::forLedgerKeyContractInstance(),
            XdrContractDataDurability::PERSISTENT(),
            XdrSCVal::forContractInstance($instance),
        );
        $entryData = new XdrLedgerEntryData(XdrLedgerEntryType::CONTRACT_DATA());
        $entryData->contractData = $dataEntry;
        return $entryData;
    }

    /**
     * CONTRACT_CODE ledger entry holding the given byte code under the given wasm hash.
     */
    private function contractCodeEntryData(string $wasmHash, string $byteCode): XdrLedgerEntryData
    {
        $codeEntry = new XdrContractCodeEntry(
            new XdrContractCodeEntryExt(0),
            $wasmHash,
            new XdrDataValueMandatory($byteCode),
        );
        $entryData = new XdrLedgerEntryData(XdrLedgerEntryType::CONTRACT_CODE());
        $entryData->contractCode = $codeEntry;
        return $entryData;
    }

    /**
     * getLedgerEntries response with no entries, as returned when the queried
     * key does not exist on the ledger.
     */
    private function emptyLedgerEntriesResponse(): Response
    {
        return $this->jsonRpcResponse([
            'entries' => [],
            'latestLedger' => 1000,
        ]);
    }

    /**
     * getLedgerEntries response containing the given ledger entry as its single result.
     */
    private function ledgerEntryResponse(XdrLedgerEntryData $entryData): Response
    {
        return $this->jsonRpcResponse([
            'entries' => [
                [
                    'key' => 'AAAABgAAAAA=',
                    'xdr' => $entryData->toBase64Xdr(),
                    'lastModifiedLedgerSeq' => 1000,
                ],
            ],
            'latestLedger' => 1000,
        ]);
    }

    /**
     * getLedgerEntries response containing the source account entry, as fetched by
     * AssembledTransaction::getSourceAccount() via SorobanServer::getAccount().
     */
    private function accountEntryResponse(): Response
    {
        $accountEntry = new XdrAccountEntry(
            accountID: new XdrAccountID(self::TEST_ACCOUNT_ID),
            balance: new BigInteger(100000000),
            seqNum: new XdrSequenceNumber(new BigInteger(123456789)),
            numSubEntries: 0,
            flags: 0,
            homeDomain: '',
            thresholds: "\x01\x00\x00\x00",
            signers: [],
            ext: new XdrAccountEntryExt(0),
        );
        $entryData = new XdrLedgerEntryData(XdrLedgerEntryType::ACCOUNT());
        $entryData->account = $accountEntry;

        return $this->jsonRpcResponse([
            'entries' => [
                [
                    'key' => 'AAAAAA==',
                    'xdr' => $entryData->toBase64Xdr(),
                    'lastModifiedLedgerSeq' => 1000,
                ],
            ],
            'latestLedger' => 1000,
        ]);
    }

    /**
     * simulateTransaction response. With $writeCall=false the footprint is empty, so the
     * transaction is detected as a read call; with $writeCall=true the read-write footprint
     * contains one entry, so signing and sending is required.
     */
    private function simulateResponse(XdrSCVal $returnedValue, bool $writeCall = false): Response
    {
        $readWrite = [];
        if ($writeCall) {
            $ledgerKey = new XdrLedgerKey(XdrLedgerEntryType::ACCOUNT());
            $ledgerKey->account = new XdrLedgerKeyAccount(new XdrAccountID(self::TEST_ACCOUNT_ID));
            $readWrite[] = $ledgerKey;
        }
        $footprint = new XdrLedgerFootprint([], $readWrite);
        $resources = new XdrSorobanResources($footprint, 0, 0, 0);
        $transactionData = new XdrSorobanTransactionData(new XdrSorobanTransactionDataExt(0), $resources, 0);

        return $this->jsonRpcResponse([
            'minResourceFee' => '100',
            'latestLedger' => 1000,
            'transactionData' => $transactionData->toBase64Xdr(),
            'results' => [
                [
                    'auth' => [],
                    'xdr' => $returnedValue->toBase64Xdr(),
                ],
            ],
        ]);
    }

    private function sendTransactionResponse(): Response
    {
        return $this->jsonRpcResponse([
            'status' => 'PENDING',
            'hash' => self::TEST_TX_HASH,
            'latestLedger' => 1000,
            'latestLedgerCloseTime' => '1700000000',
        ]);
    }

    /**
     * getTransaction RPC response with the given status. If a return value is provided, it is
     * wrapped in a TransactionMeta v3 sorobanMeta so that getResultValue() can extract it.
     */
    private function getTransactionRpcResponse(string $status, ?XdrSCVal $returnValue): Response
    {
        $result = [
            'status' => $status,
            'latestLedger' => 1001,
            'latestLedgerCloseTime' => '1700000001',
            'oldestLedger' => 990,
            'oldestLedgerCloseTime' => '1699999000',
        ];
        if ($status === GetTransactionResponse::STATUS_FAILED) {
            $result['resultXdr'] = self::FAILED_RESULT_XDR;
        }
        if ($returnValue !== null) {
            $result['resultMetaXdr'] = $this->transactionMetaXdr($returnValue);
        }
        return $this->jsonRpcResponse($result);
    }

    /**
     * GetTransactionResponse object with the given status, for stubbing AssembledTransaction::signAndSend.
     */
    private function getTransactionResponse(string $status, ?XdrSCVal $returnValue): GetTransactionResponse
    {
        $response = new GetTransactionResponse([]);
        $response->status = $status;
        if ($returnValue !== null) {
            $response->resultMetaXdr = $this->transactionMetaXdr($returnValue);
        }
        return $response;
    }

    private function transactionMetaXdr(XdrSCVal $returnValue): string
    {
        $sorobanMeta = new XdrSorobanTransactionMeta(
            new XdrSorobanTransactionMetaExt(0),
            [],
            $returnValue,
            [],
        );
        $meta = new XdrTransactionMeta(3);
        $meta->v3 = new XdrTransactionMetaV3(new XdrExtensionPoint(0), [], [], [], $sorobanMeta);
        return $meta->toBase64Xdr();
    }

    private function jsonRpcResponse(array $result): Response
    {
        return new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => $result,
        ]));
    }
}
