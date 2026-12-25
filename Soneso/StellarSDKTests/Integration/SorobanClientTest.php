<?php  declare(strict_types=1);

// Copyright 2025 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDKTests\Integration;

use GuzzleHttp\Exception\GuzzleException;
use PHPUnit\Framework\TestCase;
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\Soroban\Address;
use Soneso\StellarSDK\Soroban\Contract\ClientOptions;
use Soneso\StellarSDK\Soroban\Contract\ContractSpec;
use Soneso\StellarSDK\Soroban\Contract\DeployRequest;
use Soneso\StellarSDK\Soroban\Contract\InstallRequest;
use Soneso\StellarSDK\Soroban\Contract\SorobanClient;
use Soneso\StellarSDK\Soroban\Exceptions\SorobanSignaturesRequiredException;
use Soneso\StellarSDK\Soroban\SorobanAuthorizationEntry;
use Soneso\StellarSDK\Soroban\SorobanServer;
use Soneso\StellarSDKTests\TestUtils;
use Soneso\StellarSDK\Xdr\XdrSCVal;
use Soneso\StellarSDK\Xdr\XdrSCValType;
use Soneso\StellarSDKTests\bindings\AtomicSwapContract;
use Soneso\StellarSDKTests\bindings\AuthContract;
use Soneso\StellarSDKTests\bindings\HelloContract;
use Soneso\StellarSDKTests\bindings\TokenContract;
use function PHPUnit\Framework\assertEquals;
use function PHPUnit\Framework\assertNotNull;

class SorobanClientTest  extends TestCase
{
    const HELLO_CONTRACT_PATH = './../wasm/soroban_hello_world_contract.wasm';
    const AUTH_CONTRACT_PATH = './../wasm/soroban_auth_contract.wasm';
    const SWAP_CONTRACT_PATH = './../wasm/soroban_atomic_swap_contract.wasm';
    const TOKEN_CONTRACT_PATH = './../wasm/soroban_token_contract.wasm';
    const TESTNET_RPC_URL = "https://soroban-testnet.stellar.org";
    const FUTURENET_RPC_URL = "https://rpc-futurenet.stellar.org";

    private string $testOn = 'testnet'; // 'futurenet'
    private Network $network;
    private SorobanServer $server;
    private KeyPair $sourceAccountKeyPair;

    public function setUp(): void
    {
        // Turn on error reporting
        error_reporting(E_ALL);
        $this->sourceAccountKeyPair = KeyPair::random();
        if ($this->testOn === 'testnet') {
            $this->network = Network::testnet();
        } elseif ($this->testOn === 'futurenet') {
            $this->network = Network::futurenet();
        }
        $rpcUrl = $this->testOn == "testnet" ? self::TESTNET_RPC_URL: self::FUTURENET_RPC_URL;
        $this->server = new SorobanServer($rpcUrl);
        TestUtils::fundTestAccountAndAwaitVisibility(
            $this->sourceAccountKeyPair->getAccountId(),
            rpc: $this->server,
            useFuturenet: $this->testOn !== 'testnet',
        );
    }

    public function testHelloContract() {

        $helloContractWasmHash = $this->installContract(self::HELLO_CONTRACT_PATH);

        $client = $this->deployContract($helloContractWasmHash);

        $methodNames = $client->getMethodNames();
        self::assertCount(1, $methodNames);
        assertEquals("hello", $methodNames[0]);

        $result = $client->invokeMethod(name: "hello", args: [XdrSCVal::forSymbol("John")]);
        assertNotNull($result->vec);
        self::assertCount(2, $result->vec);
        $resultVal = $result->vec[0]->sym . ", " . $result->vec[1]->sym;
        self::assertEquals("Hello, John", $resultVal);

        // contract spec test
        $spec = new ContractSpec($client->getSpecEntries());
        $args = $spec->funcArgsToXdrSCValues(name: "hello",args: ["to" => "Maria"]);
        self::assertCount(1, $args);
        $result = $client->invokeMethod(name: "hello", args: $args);
        assertNotNull($result->vec);
        self::assertCount(2, $result->vec);
        $resultVal = $result->vec[0]->sym . ", " . $result->vec[1]->sym;
        self::assertEquals("Hello, Maria", $resultVal);
    }

    public function testAuthContract()
    {
        $authContractWasmHash = $this->installContract(self::AUTH_CONTRACT_PATH);

        $deployedClient = $this->deployContract($authContractWasmHash);

        // just a small test to check if it can load by contract id
        $rpcUrl = $this->testOn == "testnet" ? self::TESTNET_RPC_URL: self::FUTURENET_RPC_URL;
        $client = SorobanClient::forClientOptions(new ClientOptions(
            sourceAccountKeyPair: $this->sourceAccountKeyPair,
            contractId: $deployedClient->getContractId(),
            network: $this->network,
            rpcUrl: $rpcUrl,
        ));
        assertEquals($deployedClient->getContractId(), $client->getContractId());

        $methodName = "increment";

        $methodNames = $client->getMethodNames();
        self::assertCount(1, $methodNames);
        assertEquals($methodName, $methodNames[0]);

        // submitter and invoker use are the same
        // no need to sign auth

        $invokerAccountId = $this->sourceAccountKeyPair->getAccountId();
        $spec = new ContractSpec($client->getSpecEntries());
        $args = $spec->funcArgsToXdrSCValues(name: $methodName, args: ["user" => $invokerAccountId, "value" => 3]);
        $result = $client->invokeMethod(name: $methodName, args: $args);
        assertEquals(3, $result->u32);

        // submitter and invoker use are NOT the same
        // we need to sign the auth entry

        $invokerKeyPair = KeyPair::random();
        TestUtils::fundTestAccountAndAwaitVisibility(
            $invokerKeyPair->getAccountId(),
            rpc: $this->server,
            useFuturenet: $this->testOn !== 'testnet',
        );

        $invokerAccountId = $invokerKeyPair->getAccountId();
        $args = $spec->funcArgsToXdrSCValues(name: $methodName,
            args: ["user" => $invokerAccountId, "value" => 4]);

        try {
            $client->invokeMethod(name: $methodName, args: $args);
            self::fail("should not reach here!");
        } catch (SorobanSignaturesRequiredException $e) {
            self::assertStringContainsString('requires signatures from multiple signers', $e->getMessage());
        }

        $tx = $client->buildInvokeMethodTx(name: $methodName, args: $args);
        self::assertSame([$invokerAccountId], $tx->needsNonInvokerSigningBy());
        $tx->signAuthEntries(signerKeyPair: $invokerKeyPair);
        $response = $tx->signAndSend();

        $result = $response->getResultValue();
        assertNotNull($result);
        assertEquals(4, $result->u32);
    }

    public function testAtomicSwap()
    {
        $swapContractWasmHash = $this->installContract(self::SWAP_CONTRACT_PATH);

        $tokenContractWasmHash = $this->installContract(self::TOKEN_CONTRACT_PATH);

        $adminKeyPair = KeyPair::random();
        $aliceKeyPair = KeyPair::random();
        $aliceId = $aliceKeyPair->getAccountId();
        $bobKeyPair = KeyPair::random();
        $bobId = $bobKeyPair->getAccountId();

        $useFuturenet = $this->testOn !== 'testnet';
        TestUtils::fundTestAccountAndAwaitVisibility($adminKeyPair->getAccountId(), rpc: $this->server, useFuturenet: $useFuturenet);
        TestUtils::fundTestAccountAndAwaitVisibility($aliceId, rpc: $this->server, useFuturenet: $useFuturenet);
        TestUtils::fundTestAccountAndAwaitVisibility($bobId, rpc: $this->server, useFuturenet: $useFuturenet);

        $atomicSwapClient = $this->deployContract($swapContractWasmHash);

        $adminAddress = Address::fromAccountId($adminKeyPair->getAccountId())->toXdrSCVal();
        $tokenName = XdrSCVal::forString("TokenA");
        $tokenSymbol = XdrSCVal::forString("TokenA");
        $decimal = XdrSCVal::forU32(8);

        $tokenAClient = $this->deployContract($tokenContractWasmHash, constructorArgs: [$adminAddress, $decimal, $tokenName, $tokenSymbol]);
        $tokenAContractId = $tokenAClient->getContractId();

        $tokenName = XdrSCVal::forString("TokenB");
        $tokenSymbol = XdrSCVal::forString("TokenB");
        $tokenBClient = $this->deployContract($tokenContractWasmHash, constructorArgs: [$adminAddress, $decimal, $tokenName, $tokenSymbol]);
        $tokenBContractId = $tokenBClient->getContractId();

        $this->mint($tokenAClient, $adminKeyPair, $aliceId, 10000000000000);
        $this->mint($tokenBClient, $adminKeyPair, $bobId, 10000000000000);

        $aliceTokenABalance = $this->readBalance($aliceId, $tokenAClient);
        $this->assertSame("10000000000000", $aliceTokenABalance);

        $bobTokenBBalance = $this->readBalance($bobId, $tokenBClient);
        $this->assertSame("10000000000000", $bobTokenBBalance);

        $swapMethodName = "swap";

        $spec = new ContractSpec($atomicSwapClient->getSpecEntries());
        $args = $spec->funcArgsToXdrSCValues(name: $swapMethodName, args: [
            "a" => $aliceId,
            "b" => $bobId,
            "token_a" => $tokenAContractId,
            "token_b" => $tokenBContractId,
            "amount_a" => 1000,
            "min_b_for_a" => 4500,
            "amount_b" => 5000,
            "min_a_for_b" => 950
        ]);

        $tx = $atomicSwapClient->buildInvokeMethodTx(name: $swapMethodName, args: $args);

        $whoElseNeedsToSign = $tx->needsNonInvokerSigningBy();
        self::assertCount(2, $whoElseNeedsToSign);
        self::assertContains($aliceId, $whoElseNeedsToSign);
        self::assertContains($bobId, $whoElseNeedsToSign);

        $tx->signAuthEntries(signerKeyPair: $aliceKeyPair);

        // test signing via callback
        $bobPublicKeyKeyPair = KeyPair::fromAccountId($bobId);
        $tx->signAuthEntries(signerKeyPair: $bobPublicKeyKeyPair, authorizeEntryCallback: function (SorobanAuthorizationEntry $entry, Network $network) use ($bobKeyPair): SorobanAuthorizationEntry  {
                // You can send it to some other server for signing by encoding it as a base64xdr string
                $base64Entry = $entry->toBase64Xdr();
                // send for signing ...
                // and on the other server you can decode it:
                $entryToSign = SorobanAuthorizationEntry::fromBase64Xdr($base64Entry);
                // sign it
                $entryToSign->sign($bobKeyPair, $network);
                // encode as a base64xdr string and send it back
                $signedBase64Entry = $entryToSign->toBase64Xdr();
                // here you can now decode it and return it
                return SorobanAuthorizationEntry::fromBase64Xdr($signedBase64Entry);
            },
        );
        $response = $tx->signAndSend();
        $result = $response->getResultValue();
        $this->assertEquals(XdrSCValType::SCV_VOID, $result->type->value);

        // The example swap contract transfers the minimum amounts (950 of Token A, 4500 of Token B).
        $this->assertSame("9999999999050", $this->readBalance($aliceId, $tokenAClient));
        $this->assertSame("4500", $this->readBalance($aliceId, $tokenBClient));
        $this->assertSame("950", $this->readBalance($bobId, $tokenAClient));
        $this->assertSame("9999999995500", $this->readBalance($bobId, $tokenBClient));

        // small spec functions test
        $spec = new ContractSpec($tokenAClient->getSpecEntries());
        $functions = $spec->funcs();
        $this->assertCount(13, $functions);
        $func = $spec->getFunc("mint");
        $this->assertEquals("mint", $func->name);
    }

    /**
     * @throws GuzzleException
     */
    private function installContract(string $path): string {
        $contractCode = file_get_contents($path, false);

        $rpcUrl = $this->testOn == "testnet" ? self::TESTNET_RPC_URL: self::FUTURENET_RPC_URL;
        $installRequest = new InstallRequest(
            wasmBytes: $contractCode,
            rpcUrl: $rpcUrl,
            network: $this->network,
            sourceAccountKeyPair: $this->sourceAccountKeyPair,
        );

        return SorobanClient::install($installRequest);
    }

    /**
     * @param string $wasmHash wasm id
     * @param array<XdrSCVal>|null $constructorArgs Constructor/Initialization Args for the contract's `__constructor` method.
     * @return SorobanClient
     * @throws GuzzleException
     */
    private function deployContract(string $wasmHash, ?array $constructorArgs = null): SorobanClient {
        $rpcUrl = $this->testOn == "testnet" ? self::TESTNET_RPC_URL: self::FUTURENET_RPC_URL;
        $deployRequest = new DeployRequest(
            rpcUrl: $rpcUrl,
            network: $this->network,
            sourceAccountKeyPair: $this->sourceAccountKeyPair,
            wasmHash: $wasmHash,
            constructorArgs: $constructorArgs,
        );
        return SorobanClient::deploy($deployRequest);
    }

    /**
     * Test hello contract with ContractSpec
     */
    public function testHelloContractWithContractSpec() {
        $helloContractWasmHash = $this->installContract(self::HELLO_CONTRACT_PATH);

        $client = $this->deployContract($helloContractWasmHash);

        $methodNames = $client->getMethodNames();
        self::assertCount(1, $methodNames);
        assertEquals("hello", $methodNames[0]);

        $contractSpec = $client->getContractSpec();
        
        $functions = $contractSpec->funcs();
        self::assertSame(["hello"], array_map(static fn($function) => $function->name, $functions));
        
        $helloFunc = $contractSpec->getFunc("hello");
        assertNotNull($helloFunc);
        assertEquals("hello", $helloFunc->name);
        self::assertCount(1, $helloFunc->inputs);
        
        $args = $contractSpec->funcArgsToXdrSCValues("hello", ["to" => "Maria"]);
        
        $result = $client->invokeMethod(name: "hello", args: $args);
        assertNotNull($result->vec);
        self::assertCount(2, $result->vec);
        assertNotNull($result->vec[0]->sym);
        assertNotNull($result->vec[1]->sym);
        $resultValue = $result->vec[0]->sym . ", " . $result->vec[1]->sym;
        assertEquals("Hello, Maria", $resultValue);
        
    }

    /**
     * Test hello contract with contract binding
     * Uses generated PHP binding for the hello contract
     */
    public function testHelloContractWithBinding() {
        $helloContractWasmHash = $this->installContract(self::HELLO_CONTRACT_PATH);
        
        $deployedClient = $this->deployContract($helloContractWasmHash);
        
        // Create HelloContract instance using the contract binding
        $rpcUrl = $this->testOn == "testnet" ? self::TESTNET_RPC_URL : self::FUTURENET_RPC_URL;
        $helloContract = HelloContract::forClientOptions(new ClientOptions(
            sourceAccountKeyPair: $this->sourceAccountKeyPair,
            contractId: $deployedClient->getContractId(),
            network: $this->network,
            rpcUrl: $rpcUrl,
        ));
        
        // Verify contract ID matches
        assertEquals($deployedClient->getContractId(), $helloContract->getContractId());
        
        // Call hello method using the contract binding
        $result = $helloContract->hello(to: "ContractBinding");
        
        // Verify the result
        self::assertCount(2, $result);
        $resultValue = $result[0] . ", " . $result[1];
        assertEquals("Hello, ContractBinding", $resultValue);
        
    }

    /**
     * Test auth contract with ContractSpec
     */
    public function testAuthContractWithContractSpec() {
        $authContractWasmHash = $this->installContract(self::AUTH_CONTRACT_PATH);

        $client = $this->deployContract($authContractWasmHash);

        $methodNames = $client->getMethodNames();
        self::assertCount(1, $methodNames);
        assertEquals("increment", $methodNames[0]);

        $contractSpec = $client->getContractSpec();
        $invokerAddress = Address::fromAccountId($this->sourceAccountKeyPair->getAccountId());
        $manualArgs = [$invokerAddress->toXdrSCVal(), XdrSCVal::forU32(5)];
        $manualResult = $client->invokeMethod(name: "increment", args: $manualArgs);
        assertNotNull($manualResult->u32);
        assertEquals(5, $manualResult->u32);

        $specArgs = $contractSpec->funcArgsToXdrSCValues("increment", [
            "user" => $this->sourceAccountKeyPair->getAccountId(),  // String account ID -> automatically converts to Address
            "value" => 7                                            // int -> automatically converts to u32
        ]);
        $specResult = $client->invokeMethod(name: "increment", args: $specArgs);
        assertNotNull($specResult->u32);
        assertEquals(12, $specResult->u32); // 5 + 7
    }

    /**
     * Test auth contract with contract binding
     * Uses generated PHP binding for the auth contract
     */
    public function testAuthContractWithBinding() {
        $authContractWasmHash = $this->installContract(self::AUTH_CONTRACT_PATH);
        
        $deployedClient = $this->deployContract($authContractWasmHash);
        
        // Create AuthContract instance using the contract binding
        $rpcUrl = $this->testOn == "testnet" ? self::TESTNET_RPC_URL : self::FUTURENET_RPC_URL;
        $authContract = AuthContract::forClientOptions(new ClientOptions(
            sourceAccountKeyPair: $this->sourceAccountKeyPair,
            contractId: $deployedClient->getContractId(),
            network: $this->network,
            rpcUrl: $rpcUrl,
        ));
        
        // Verify contract ID matches
        assertEquals($deployedClient->getContractId(), $authContract->getContractId());
        
        // Test 1: submitter and invoker are the same (no need to sign auth)
        $user = Address::fromAccountId($this->sourceAccountKeyPair->getAccountId());
        $value = 5;
        $result = $authContract->increment(user: $user, value: $value);
        
        assertEquals(5, $result);
        
        // Test 2: increment again
        $result2 = $authContract->increment(user: $user, value: 7);
        
        assertEquals(12, $result2); // 5 + 7
        
    }

    /**
     * Test atomic swap with ContractSpec
     */
    public function testAtomicSwapWithContractSpec() {
        $swapContractWasmHash = $this->installContract(self::SWAP_CONTRACT_PATH);

        $tokenContractWasmHash = $this->installContract(self::TOKEN_CONTRACT_PATH);

        $adminKeyPair = KeyPair::random();
        $aliceKeyPair = KeyPair::random();
        $aliceId = $aliceKeyPair->getAccountId();
        $bobKeyPair = KeyPair::random();
        $bobId = $bobKeyPair->getAccountId();

        $useFuturenet = $this->testOn !== 'testnet';
        TestUtils::fundTestAccountAndAwaitVisibility($adminKeyPair->getAccountId(), rpc: $this->server, useFuturenet: $useFuturenet);
        TestUtils::fundTestAccountAndAwaitVisibility($aliceId, rpc: $this->server, useFuturenet: $useFuturenet);
        TestUtils::fundTestAccountAndAwaitVisibility($bobId, rpc: $this->server, useFuturenet: $useFuturenet);

        $atomicSwapClient = $this->deployContract($swapContractWasmHash);

        $adminAddress = Address::fromAccountId($adminKeyPair->getAccountId())->toXdrSCVal();
        $tokenName = XdrSCVal::forString("TokenA");
        $tokenSymbol = XdrSCVal::forString("TokenA");
        $decimal = XdrSCVal::forU32(8);

        $tokenAClient = $this->deployContract($tokenContractWasmHash, constructorArgs: [$adminAddress, $decimal, $tokenName, $tokenSymbol]);
        $tokenAContractId = $tokenAClient->getContractId();

        $tokenName = XdrSCVal::forString("TokenB");
        $tokenSymbol = XdrSCVal::forString("TokenB");
        $tokenBClient = $this->deployContract($tokenContractWasmHash, constructorArgs: [$adminAddress, $decimal, $tokenName, $tokenSymbol]);
        $tokenBContractId = $tokenBClient->getContractId();

        // Use ContractSpec for token operations

        $this->mintWithSpec($tokenAClient, $adminKeyPair, $aliceId, "10000000000000");
        $this->mintWithSpec($tokenBClient, $adminKeyPair, $bobId, "10000000000000");

        $aliceTokenABalance = $this->readBalance($aliceId, $tokenAClient);
        self::assertSame("10000000000000", $aliceTokenABalance);

        $bobTokenBBalance = $this->readBalance($bobId, $tokenBClient);
        self::assertSame("10000000000000", $bobTokenBBalance);

        $manualAmountA = XdrSCVal::forI128BigInt(1000);
        $manualMinBForA = XdrSCVal::forI128BigInt(4500);
        $manualAmountB = XdrSCVal::forI128BigInt(5000);
        $manualMinAForB = XdrSCVal::forI128BigInt(950);

        $manualArgs = [
            Address::fromAccountId($aliceId)->toXdrSCVal(),
            Address::fromAccountId($bobId)->toXdrSCVal(),
            Address::fromContractId($tokenAContractId)->toXdrSCVal(),
            Address::fromContractId($tokenBContractId)->toXdrSCVal(),
            $manualAmountA,
            $manualMinBForA,
            $manualAmountB,
            $manualMinAForB
        ];

        $contractSpec = $atomicSwapClient->getContractSpec();
        $specArgs = $contractSpec->funcArgsToXdrSCValues("swap", [
            "a" => $aliceId,                    // String -> Address (automatic)
            "b" => $bobId,                      // String -> Address (automatic)
            "token_a" => $tokenAContractId,     // String -> Address (automatic)
            "token_b" => $tokenBContractId,     // String -> Address (automatic)
            "amount_a" => 1000,                 // int -> i128 (automatic)
            "min_b_for_a" => 4500,             // int -> i128 (automatic)
            "amount_b" => 5000,                 // int -> i128 (automatic)
            "min_a_for_b" => 950                // int -> i128 (automatic)
        ]);
        self::assertCount(8, $specArgs);
        $encode = static fn(XdrSCVal $arg): string => $arg->toBase64Xdr();
        self::assertSame(array_map($encode, $manualArgs), array_map($encode, $specArgs));

        // Build and execute the transaction using ContractSpec args
        $tx = $atomicSwapClient->buildInvokeMethodTx(name: "swap", args: $specArgs);

        $whoElseNeedsToSign = $tx->needsNonInvokerSigningBy();
        self::assertCount(2, $whoElseNeedsToSign);
        self::assertContains($aliceId, $whoElseNeedsToSign);
        self::assertContains($bobId, $whoElseNeedsToSign);

        $tx->signAuthEntries(signerKeyPair: $aliceKeyPair);

        $tx->signAuthEntries(signerKeyPair: $bobKeyPair);

        $response = $tx->signAndSend();
        $result = $response->getResultValue();
        assertNotNull($result);
        assertEquals(XdrSCValType::SCV_VOID, $result->type->value);

        // The example swap contract transfers the minimum amounts (950 of Token A, 4500 of Token B).
        self::assertSame("9999999999050", $this->readBalance($aliceId, $tokenAClient));
        self::assertSame("4500", $this->readBalance($aliceId, $tokenBClient));
        self::assertSame("950", $this->readBalance($bobId, $tokenAClient));
        self::assertSame("9999999995500", $this->readBalance($bobId, $tokenBClient));
    }

    /**
     * Test atomic swap with contract bindings
     * Uses generated PHP bindings for token and atomic swap contracts
     * Demonstrates the use of build methods for transaction manipulation
     */
    public function testAtomicSwapContractWithBinding() {
        $swapContractWasmHash = $this->installContract(self::SWAP_CONTRACT_PATH);
        
        $tokenContractWasmHash = $this->installContract(self::TOKEN_CONTRACT_PATH);
        
        $adminKeyPair = KeyPair::random();
        $aliceKeyPair = KeyPair::random();
        $aliceId = $aliceKeyPair->getAccountId();
        $bobKeyPair = KeyPair::random();
        $bobId = $bobKeyPair->getAccountId();
        
        $useFuturenet = $this->testOn !== 'testnet';
        TestUtils::fundTestAccountAndAwaitVisibility($adminKeyPair->getAccountId(), rpc: $this->server, useFuturenet: $useFuturenet);
        TestUtils::fundTestAccountAndAwaitVisibility($aliceId, rpc: $this->server, useFuturenet: $useFuturenet);
        TestUtils::fundTestAccountAndAwaitVisibility($bobId, rpc: $this->server, useFuturenet: $useFuturenet);
        
        // Deploy contracts
        $atomicSwapDeployed = $this->deployContract($swapContractWasmHash);

        $adminAddress = Address::fromAccountId($adminKeyPair->getAccountId())->toXdrSCVal();
        $tokenName = XdrSCVal::forString("TokenA");
        $tokenSymbol = XdrSCVal::forString("TokenA");
        $decimal = XdrSCVal::forU32(8);

        $tokenADeployed = $this->deployContract($tokenContractWasmHash, constructorArgs: [$adminAddress, $decimal, $tokenName, $tokenSymbol]);
        $tokenAContractId = $tokenADeployed->getContractId();

        $tokenName = XdrSCVal::forString("TokenB");
        $tokenSymbol = XdrSCVal::forString("TokenB");
        $tokenBDeployed = $this->deployContract($tokenContractWasmHash, constructorArgs: [$adminAddress, $decimal, $tokenName, $tokenSymbol]);
        $tokenBContractId = $tokenBDeployed->getContractId();
        
        // Create contract binding instances
        $rpcUrl = $this->testOn == "testnet" ? self::TESTNET_RPC_URL : self::FUTURENET_RPC_URL;
        
        $atomicSwapContract = AtomicSwapContract::forClientOptions(new ClientOptions(
            sourceAccountKeyPair: $this->sourceAccountKeyPair,
            contractId: $atomicSwapDeployed->getContractId(),
            network: $this->network,
            rpcUrl: $rpcUrl,
        ));
        
        $tokenAContract = TokenContract::forClientOptions(new ClientOptions(
            sourceAccountKeyPair: $adminKeyPair,
            contractId: $tokenAContractId,
            network: $this->network,
            rpcUrl: $rpcUrl,
        ));
        
        $tokenBContract = TokenContract::forClientOptions(new ClientOptions(
            sourceAccountKeyPair: $adminKeyPair,
            contractId: $tokenBContractId,
            network: $this->network,
            rpcUrl: $rpcUrl,
        ));
        
        // Mint tokens using bindings with build methods
        $aliceAddress = Address::fromAccountId($aliceId);
        $bobAddress = Address::fromAccountId($bobId);
        
        // Build mint transaction for Alice
        $mintAliceTx = $tokenAContract->buildMintTx(
            to: $aliceAddress,
            amount: "10000000000000"
        );
        $mintAliceTx->signAndSend();
        
        // Build mint transaction for Bob
        $mintBobTx = $tokenBContract->buildMintTx(
            to: $bobAddress,
            amount: "10000000000000"
        );
        $mintBobTx->signAndSend();
        
        sleep(5); // Wait for state to settle
        
        // Check with direct method
        $aliceTokenABalance = $tokenAContract->balance(id: $aliceAddress);
        assertEquals("10000000000000", $aliceTokenABalance);
        
        $bobTokenBBalance = $tokenBContract->balance(id: $bobAddress);
        assertEquals("10000000000000", $bobTokenBBalance);
        
        // Prepare addresses for the swap
        $tokenAAddress = Address::fromContractId($tokenAContractId);
        $tokenBAddress = Address::fromContractId($tokenBContractId);
        
        $swapTx = $atomicSwapContract->buildSwapTx(
            a: $aliceAddress,
            b: $bobAddress,
            token_a: $tokenAAddress,
            token_b: $tokenBAddress,
            amount_a: "1000",
            min_b_for_a: "4500",
            amount_b: "5000",
            min_a_for_b: "950"
        );
        
        // Check who needs to sign
        $whoElseNeedsToSign = $swapTx->needsNonInvokerSigningBy();
        self::assertCount(2, $whoElseNeedsToSign);
        self::assertContains($aliceId, $whoElseNeedsToSign);
        self::assertContains($bobId, $whoElseNeedsToSign);
        
        // Sign auth entries
        $swapTx->signAuthEntries(signerKeyPair: $aliceKeyPair);
        
        $swapTx->signAuthEntries(signerKeyPair: $bobKeyPair);
        
        // Send the transaction
        $response = $swapTx->signAndSend();
        $result = $response->getResultValue();
        assertNotNull($result);
        assertEquals(XdrSCValType::SCV_VOID, $result->type->value);
        
        sleep(5); // Wait for state to settle
        
        // The example swap contract transfers the minimum amounts (950 of Token A, 4500 of Token B).
        $aliceTokenBBalance = $tokenBContract->balance(id: $aliceAddress);
        self::assertSame("4500", $aliceTokenBBalance);

        $bobTokenABalance = $tokenAContract->balance(id: $bobAddress);
        self::assertSame("950", $bobTokenABalance);

        $aliceTokenAFinal = $tokenAContract->balance(id: $aliceAddress);
        self::assertSame("9999999999050", $aliceTokenAFinal);

        $bobTokenBFinal = $tokenBContract->balance(id: $bobAddress);
        self::assertSame("9999999995500", $bobTokenBFinal);
    }

    private function mintWithSpec(SorobanClient $tokenClient, KeyPair $adminKp, string $toAccountId, string $amount): void {
        $args = $tokenClient->getContractSpec()->funcArgsToXdrSCValues("mint", [
            "to" => $toAccountId,
            "amount" => $amount,
        ]);

        $tx = $tokenClient->buildInvokeMethodTx(name: "mint", args: $args);
        $tx->signAuthEntries(signerKeyPair: $adminKp);
        $tx->signAndSend();
    }

    /**
     * @throws GuzzleException
     */
    private function mint(SorobanClient $tokenClient, Keypair $adminKp, String $toAccountId, int $amount) : void
    {
        sleep(5);

        $methodName = "mint";

        $spec = new ContractSpec($tokenClient->getSpecEntries());
        $args = $spec->funcArgsToXdrSCValues(name: $methodName, args: [
            "to" => $toAccountId,
            "amount" => $amount
        ]);

        $tx = $tokenClient->buildInvokeMethodTx(name: $methodName, args: $args);
        $tx->signAuthEntries(signerKeyPair: $adminKp);
        $tx->signAndSend();
    }

    private function readBalance(string $forAccountId, SorobanClient $tokenClient): string
    {
        // The simulation can reach a server that has not ingested the preceding transaction yet.
        sleep(5);

        $args = $tokenClient->getContractSpec()->funcArgsToXdrSCValues(name: "balance", args: [
            "id" => $forAccountId,
        ]);

        $resultVal = $tokenClient->invokeMethod(name: "balance", args: $args);
        assertNotNull($resultVal->i128);
        return gmp_strval($resultVal->toBigInt());
    }
}