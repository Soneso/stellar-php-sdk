<?php  declare(strict_types=1);

// Copyright 2025 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDKTests\Integration;

use Exception;
use GuzzleHttp\Exception\GuzzleException;
use PHPUnit\Framework\TestCase;
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\Soroban\Address;
use Soneso\StellarSDK\Soroban\Contract\ClientOptions;
use Soneso\StellarSDK\Soroban\Contract\DeployRequest;
use Soneso\StellarSDK\Soroban\Contract\InstallRequest;
use Soneso\StellarSDK\Soroban\Contract\MethodOptions;
use Soneso\StellarSDK\Soroban\Contract\SorobanClient;
use Soneso\StellarSDK\Soroban\Exceptions\SorobanSignaturesRequiredException;
use Soneso\StellarSDK\Soroban\Exceptions\SorobanSimulationException;
use Soneso\StellarSDK\Soroban\SorobanAuthorizationEntry;
use Soneso\StellarSDK\Transaction;
use Soneso\StellarSDK\TransactionBuilder;
use Soneso\StellarSDK\Xdr\XdrContractDataDurability;
use Soneso\StellarSDK\Xdr\XdrLedgerKey;
use Soneso\StellarSDK\Xdr\XdrSCVal;
use Soneso\StellarSDK\Xdr\XdrSCValType;
use Soneso\StellarSDKTests\TestUtils;
use function PHPUnit\Framework\assertCount;
use function PHPUnit\Framework\assertEqualsCanonicalizing;
use function PHPUnit\Framework\assertInstanceOf;
use function PHPUnit\Framework\assertNotEmpty;
use function PHPUnit\Framework\assertNull;
use function PHPUnit\Framework\assertSame;
use function PHPUnit\Framework\assertStringContainsString;
use function PHPUnit\Framework\assertTrue;

/**
 * Integration tests for installing, deploying and calling contracts with SorobanClient on testnet.
 */
class SorobanClientTest extends TestCase
{
    use SorobanTestHelpers;

    private const TESTNET_RPC_URL = "https://soroban-testnet.stellar.org";

    /** The hello contract has no state, so the tests that only call it share one instance. */
    private static ?string $helloContractId = null;

    private SendCountingServer $server;
    private KeyPair $source;

    public function setUp(): void
    {
        $this->server = new SendCountingServer(self::TESTNET_RPC_URL);
        $this->source = self::fundedKeyPair($this->server);
    }

    /**
     * @throws Exception
     * @throws GuzzleException
     */
    public function testInstallAndDeploy(): void
    {
        // The random section makes this code that the network does not have.
        $wasm = file_get_contents(__DIR__ . '/../wasm/soroban_hello_world_contract.wasm')
            . TestUtils::wasmCustomSection('test_run', random_bytes(32));
        $wasmHash = hash('sha256', $wasm);
        $installRequest = new InstallRequest(
            wasmBytes: $wasm,
            rpcUrl: self::TESTNET_RPC_URL,
            network: Network::testnet(),
            sourceAccountKeyPair: $this->source,
            server: $this->server,
        );

        assertSame($wasmHash, SorobanClient::install($installRequest));
        assertSame(1, $this->server->sentTransactions);
        self::awaitLedgerEntry($this->server, XdrLedgerKey::forContractCode(hex2bin($wasmHash)));

        assertSame($wasmHash, SorobanClient::install($installRequest));
        assertSame(1, $this->server->sentTransactions);

        $salt = random_bytes(32);
        $client = SorobanClient::deploy(new DeployRequest(
            rpcUrl: self::TESTNET_RPC_URL,
            network: Network::testnet(),
            sourceAccountKeyPair: $this->source,
            wasmHash: $wasmHash,
            salt: $salt,
            server: $this->server,
        ));
        $sourceAddress = Address::fromAccountId($this->source->getAccountId());
        assertSame(
            Address::deriveContractId($sourceAddress, $salt, Network::testnet()),
            $client->getContractId(),
        );
        assertSame(2, $this->server->sentTransactions);
        self::awaitLedgerEntry($this->server, XdrLedgerKey::forContractData(
            Address::fromContractId($client->getContractId())->toXdr(),
            XdrSCVal::forLedgerKeyContractInstance(),
            XdrContractDataDurability::PERSISTENT(),
        ));

        // Comes last because it creates no ledger entry that a following transaction could wait for.
        assertSame($wasmHash, SorobanClient::install($installRequest, force: true));
        assertSame(3, $this->server->sentTransactions);
    }

    /**
     * @throws Exception
     * @throws GuzzleException
     */
    public function testInvokeWithContractSpec(): void
    {
        $client = $this->helloClient();
        assertSame(["hello"], $client->getMethodNames());

        $spec = $client->getContractSpec();
        assertSame(["hello"], array_column($spec->funcs(), 'name'));
        $helloFunction = $spec->getFunc("hello");
        assertSame("hello", $helloFunction?->name);
        assertSame(["to"], array_column($helloFunction->inputs, 'name'));

        $greeting = $client->invokeMethod(name: "hello", args: [XdrSCVal::forSymbol("John")]);
        assertSame(["Hello", "John"], $this->symbolsOf($greeting));

        $args = $spec->funcArgsToXdrSCValues("hello", ["to" => "Maria"]);
        assertCount(1, $args);
        $greeting = $client->invokeMethod(name: "hello", args: $args);
        assertSame(["Hello", "Maria"], $this->symbolsOf($greeting));
    }

    /**
     * @throws Exception
     * @throws GuzzleException
     */
    public function testAuthContract(): void
    {
        $contractId = self::deployContract('soroban_auth_contract.wasm', $this->source)->getContractId();
        $client = $this->openClient($contractId);
        assertSame($contractId, $client->getContractId());
        assertSame(["increment"], $client->getMethodNames());

        // The signature of the source account on the transaction covers its own authorization.
        $args = $this->incrementArgs($client, $this->source, 3);
        $response = $client->buildInvokeMethodTx(name: "increment", args: $args)->signAndSend();
        assertSame(3, $response->getResultValue()?->u32);
        self::awaitRpcLedger($this->server, $this->ledgerOf($response));

        // Another account has to sign its authorization entry.
        $user = self::fundedKeyPair($this->server);
        $args = $this->incrementArgs($client, $user, 4);
        try {
            $client->invokeMethod(name: "increment", args: $args);
            self::fail("The call was accepted without the signature of the user");
        } catch (SorobanSignaturesRequiredException $e) {
            assertStringContainsString('requires signatures from multiple signers', $e->getMessage());
        }
        assertSame(1, $this->server->sentTransactions);

        $tx = $client->buildInvokeMethodTx(name: "increment", args: $args);
        assertSame([$user->getAccountId()], $tx->needsNonInvokerSigningBy());
        $tx->signAuthEntries(signerKeyPair: $user);
        $response = $tx->signAndSend();
        assertSame(4, $response->getResultValue()?->u32);
        self::awaitRpcLedger($this->server, $this->ledgerOf($response));

        // The contract keeps one counter per user and adds each value to it.
        $args = $this->incrementArgs($client, $this->source, 5);
        assertSame(8, $client->invokeMethod(name: "increment", args: $args)->u32);
        assertSame(3, $this->server->sentTransactions);
    }

    /**
     * Alice and Bob swap tokens in a transaction that a third account submits.
     *
     * @throws Exception
     * @throws GuzzleException
     */
    public function testAtomicSwap(): void
    {
        $alice = self::fundedKeyPair($this->server);
        $aliceId = $alice->getAccountId();
        $bob = self::fundedKeyPair($this->server);
        $bobId = $bob->getAccountId();

        $swapClient = self::deployContract('soroban_atomic_swap_contract.wasm', $this->source);
        $tokenA = self::deployToken("TokenA", $this->source);
        $tokenB = self::deployToken("TokenB", $this->source);
        foreach ([$swapClient, $tokenA] as $client) {
            $contractInfo = $this->server->loadContractInfoForContractId($client->getContractId());
            assertNotEmpty($contractInfo?->specEntries);
            assertNotEmpty($contractInfo->metaEntries);
        }
        $tokenSpec = $tokenA->getContractSpec();
        assertEqualsCanonicalizing([
            '__constructor', 'allowance', 'approve', 'balance', 'burn', 'burn_from', 'decimals',
            'mint', 'name', 'set_admin', 'symbol', 'transfer', 'transfer_from',
        ], array_column($tokenSpec->funcs(), 'name'));
        assertSame("mint", $tokenSpec->getFunc("mint")?->name);

        $this->mint($tokenA, $aliceId, "10000000000000");
        $this->mint($tokenB, $bobId, "10000000000000");
        assertSame("10000000000000", $this->balance($tokenA, $aliceId));
        assertSame("10000000000000", $this->balance($tokenB, $bobId));

        $args = $swapClient->getContractSpec()->funcArgsToXdrSCValues("swap", [
            "a" => $aliceId,
            "b" => $bobId,
            "token_a" => $tokenA->getContractId(),
            "token_b" => $tokenB->getContractId(),
            "amount_a" => 1000,
            "min_b_for_a" => 4500,
            "amount_b" => 5000,
            "min_a_for_b" => 950,
        ]);
        $argsBuiltByHand = [
            Address::fromAccountId($aliceId)->toXdrSCVal(),
            Address::fromAccountId($bobId)->toXdrSCVal(),
            Address::fromContractId($tokenA->getContractId())->toXdrSCVal(),
            Address::fromContractId($tokenB->getContractId())->toXdrSCVal(),
            XdrSCVal::forI128BigInt(1000),
            XdrSCVal::forI128BigInt(4500),
            XdrSCVal::forI128BigInt(5000),
            XdrSCVal::forI128BigInt(950),
        ];
        $encode = static fn(XdrSCVal $arg): string => $arg->toBase64Xdr();
        assertSame(array_map($encode, $argsBuiltByHand), array_map($encode, $args));

        $tx = $swapClient->buildInvokeMethodTx(name: "swap", args: $args);
        assertCount(2, $tx->getSimulationData()->auth);
        assertEqualsCanonicalizing([$aliceId, $bobId], $tx->needsNonInvokerSigningBy());

        $tx->signAuthEntries(signerKeyPair: $alice);
        // Bob signs elsewhere: the entry travels to the signer and back as base64 XDR.
        $tx->signAuthEntries(
            signerKeyPair: KeyPair::fromAccountId($bobId),
            authorizeEntryCallback: static function (SorobanAuthorizationEntry $entry, Network $network) use ($bob): SorobanAuthorizationEntry {
                $receivedEntry = SorobanAuthorizationEntry::fromBase64Xdr($entry->toBase64Xdr());
                $receivedEntry->sign($bob, $network);
                return SorobanAuthorizationEntry::fromBase64Xdr($receivedEntry->toBase64Xdr());
            },
        );

        $tx->sign();
        $envelope = $tx->signed->toEnvelopeXdrBase64();
        assertSame($envelope, Transaction::fromEnvelopeBase64XdrString($envelope)->toEnvelopeXdrBase64());

        $response = $tx->send();
        assertSame(XdrSCValType::SCV_VOID, $response->getResultValue()?->type->value);
        self::awaitRpcLedger($this->server, $this->ledgerOf($response));

        // The example swap contract transfers the minimum amounts (950 of Token A, 4500 of Token B).
        assertSame("9999999999050", $this->balance($tokenA, $aliceId));
        assertSame("4500", $this->balance($tokenB, $aliceId));
        assertSame("950", $this->balance($tokenA, $bobId));
        assertSame("9999999995500", $this->balance($tokenB, $bobId));
    }

    /**
     * @throws Exception
     * @throws GuzzleException
     */
    public function testBuildWithoutSimulation(): void
    {
        $client = self::deployContract('soroban_auth_contract.wasm', $this->source);
        $fee = 2500;
        $value = 6;

        $tx = $client->buildInvokeMethodTx(
            name: "increment",
            args: $this->incrementArgs($client, $this->source, $value),
            methodOptions: new MethodOptions(fee: $fee, simulate: false),
        );
        assertInstanceOf(TransactionBuilder::class, $tx->raw);
        assertNull($tx->tx);
        assertNull($tx->simulationResponse);

        $tx->simulate();
        $tx->sign();
        $response = $tx->send();

        assertSame($value, $response->getResultValue()?->u32);
        assertSame(
            $fee + $tx->simulationResponse->minResourceFee,
            $response->getXdrTransactionEnvelope()?->v1->tx->fee,
        );
    }

    /**
     * @throws Exception
     * @throws GuzzleException
     */
    public function testForceSendReadCall(): void
    {
        $client = $this->helloClient();
        $args = $client->getContractSpec()->funcArgsToXdrSCValues("hello", ["to" => "Maria"]);

        $tx = $client->buildInvokeMethodTx(name: "hello", args: $args);
        assertTrue($tx->isReadCall());
        $refusal = null;
        try {
            $tx->sign();
        } catch (Exception $e) {
            $refusal = $e->getMessage();
        }
        assertSame(
            "This is a read call. It requires no signature or sending. Use `force: true` to sign and send anyway.",
            $refusal,
        );

        assertSame(["Hello", "Maria"], $this->symbolsOf($client->invokeMethod(name: "hello", args: $args)));
        assertSame(0, $this->server->sentTransactions);

        assertSame(["Hello", "Maria"], $this->symbolsOf($client->invokeMethod(name: "hello", args: $args, force: true)));
        assertSame(1, $this->server->sentTransactions);
    }

    /**
     * @throws Exception
     * @throws GuzzleException
     */
    public function testSimulationFailure(): void
    {
        $client = $this->openClient(
            self::deployContract('soroban_bindings_spec_test_contract.wasm', $this->source)->getContractId());
        $spec = $client->getContractSpec();
        $numberMustBeOdd = 1;

        try {
            $client->invokeMethod(
                name: "u32_fail_on_even",
                args: $spec->funcArgsToXdrSCValues("u32_fail_on_even", ["u32_" => 2]),
            );
            self::fail("The contract accepted an even number");
        } catch (SorobanSimulationException $e) {
            assertSame($numberMustBeOdd, $e->getReportedContractError()?->getCode());
        }
        assertSame(0, $this->server->sentTransactions);

        $result = $client->invokeMethod(
            name: "u32_fail_on_even",
            args: $spec->funcArgsToXdrSCValues("u32_fail_on_even", ["u32_" => 3]),
        );
        assertSame(3, $result->u32);
    }

    /**
     * Opens a deployed contract with a client that sends through the counting server.
     *
     * @throws Exception
     * @throws GuzzleException
     */
    private function openClient(string $contractId): SorobanClient
    {
        return SorobanClient::forClientOptions(new ClientOptions(
            sourceAccountKeyPair: $this->source,
            contractId: $contractId,
            network: Network::testnet(),
            rpcUrl: self::TESTNET_RPC_URL,
            server: $this->server,
        ));
    }

    /**
     * @throws Exception
     * @throws GuzzleException
     */
    private function helloClient(): SorobanClient
    {
        self::$helloContractId ??= self::deployContract('soroban_hello_world_contract.wasm', $this->source)->getContractId();
        return $this->openClient(self::$helloContractId);
    }

    /**
     * @return array<string> Symbols of a vector value in order
     */
    private function symbolsOf(XdrSCVal $value): array
    {
        return array_column($value->vec, 'sym');
    }

    /**
     * @return array<XdrSCVal> Arguments that add $value to the counter of $user in the auth contract
     * @throws Exception
     */
    private function incrementArgs(SorobanClient $client, KeyPair $user, int $value): array
    {
        return $client->getContractSpec()->funcArgsToXdrSCValues("increment", [
            "user" => $user->getAccountId(),
            "value" => $value,
        ]);
    }

    /**
     * @throws Exception
     * @throws GuzzleException
     */
    private function mint(SorobanClient $token, string $accountId, string $amount): void
    {
        $args = $token->getContractSpec()->funcArgsToXdrSCValues("mint", ["to" => $accountId, "amount" => $amount]);
        $response = $token->buildInvokeMethodTx(name: "mint", args: $args)->signAndSend();
        self::awaitRpcLedger($this->server, $this->ledgerOf($response));
    }

    /**
     * @throws Exception
     * @throws GuzzleException
     */
    private function balance(SorobanClient $token, string $accountId): string
    {
        $args = $token->getContractSpec()->funcArgsToXdrSCValues("balance", ["id" => $accountId]);
        return gmp_strval($token->invokeMethod(name: "balance", args: $args)->toBigInt());
    }
}
