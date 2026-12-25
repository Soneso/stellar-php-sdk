<?php declare(strict_types=1);

// Copyright 2026 The Stellar PHP SDK Authors. All rights reserved.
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
use Soneso\StellarSDK\Soroban\SorobanServer;
use Soneso\StellarSDK\Xdr\XdrSCVal;
use Soneso\StellarSDK\Xdr\XdrSCValType;
use Soneso\StellarSDKTests\TestUtils;
use Soneso\StellarSDKTests\bindings\AtomicSwapContract;
use Soneso\StellarSDKTests\bindings\AuthContract;
use Soneso\StellarSDKTests\bindings\BindingsSpecTestContract;
use Soneso\StellarSDKTests\bindings\BindingsSpecTestContractComplexEnum;
use Soneso\StellarSDKTests\bindings\BindingsSpecTestContractRoyalCard;
use Soneso\StellarSDKTests\bindings\BindingsSpecTestContractSimpleEnum;
use Soneso\StellarSDKTests\bindings\BindingsSpecTestContractSimpleStruct;
use Soneso\StellarSDKTests\bindings\OptionShapesContract;
use Soneso\StellarSDKTests\bindings\OptionShapesContractMaybeStruct;
use Soneso\StellarSDKTests\bindings\OptionShapesContractOptUnion;
use Soneso\StellarSDKTests\bindings\TokenContract;
use function PHPUnit\Framework\assertEqualsCanonicalizing;
use function PHPUnit\Framework\assertNotNull;
use function PHPUnit\Framework\assertNull;
use function PHPUnit\Framework\assertSame;

/**
 * Integration tests for the generated contract clients in StellarSDKTests/bindings.
 *
 * Each test deploys the contract of a generated client on testnet and calls it through that client.
 */
class ContractBindingsTest extends TestCase
{
    use SorobanTestHelpers;

    private const TESTNET_RPC_URL = "https://soroban-testnet.stellar.org";

    private SorobanServer $server;
    private KeyPair $source;

    public function setUp(): void
    {
        $this->server = new SorobanServer(self::TESTNET_RPC_URL);
        $this->source = $this->fundedKeyPair();
    }

    /**
     * @throws Exception
     * @throws GuzzleException
     */
    public function testAuthContract(): void
    {
        $contractId = self::deployContract('soroban_auth_contract.wasm', $this->source)->getContractId();
        $contract = AuthContract::forClientOptions($this->clientOptions($contractId));
        assertSame($contractId, $contract->getContractId());

        $user = Address::fromAccountId($this->source->getAccountId());
        $response = $contract->buildIncrementTx(user: $user, value: 5)->signAndSend();
        assertSame(5, $response->getResultValue()?->u32);
        self::awaitRpcLedger($this->server, $this->ledgerOf($response));

        // The contract adds each value to the counter of the user.
        assertSame(12, $contract->increment(user: $user, value: 7));
    }

    /**
     * @throws Exception
     * @throws GuzzleException
     */
    public function testAtomicSwap(): void
    {
        $alice = $this->fundedKeyPair();
        $bob = $this->fundedKeyPair();
        $aliceAddress = Address::fromAccountId($alice->getAccountId());
        $bobAddress = Address::fromAccountId($bob->getAccountId());

        $swapContract = AtomicSwapContract::forClientOptions($this->clientOptions(
            self::deployContract('soroban_atomic_swap_contract.wasm', $this->source)->getContractId()));
        $tokenA = $this->deployToken("TokenA");
        $tokenB = $this->deployToken("TokenB");

        $mintResponse = $tokenA->buildMintTx(to: $aliceAddress, amount: "10000000000000")->signAndSend();
        self::awaitRpcLedger($this->server, $this->ledgerOf($mintResponse));
        $mintResponse = $tokenB->buildMintTx(to: $bobAddress, amount: "10000000000000")->signAndSend();
        self::awaitRpcLedger($this->server, $this->ledgerOf($mintResponse));
        assertSame("10000000000000", $tokenA->balance(id: $aliceAddress));
        assertSame("10000000000000", $tokenB->balance(id: $bobAddress));

        $swapTx = $swapContract->buildSwapTx(
            a: $aliceAddress,
            b: $bobAddress,
            token_a: Address::fromContractId($tokenA->getContractId()),
            token_b: Address::fromContractId($tokenB->getContractId()),
            amount_a: "1000",
            min_b_for_a: "4500",
            amount_b: "5000",
            min_a_for_b: "950",
        );
        assertEqualsCanonicalizing(
            [$alice->getAccountId(), $bob->getAccountId()],
            $swapTx->needsNonInvokerSigningBy(),
        );
        $swapTx->signAuthEntries(signerKeyPair: $alice);
        $swapTx->signAuthEntries(signerKeyPair: $bob);
        $swapResponse = $swapTx->signAndSend();
        $result = $swapResponse->getResultValue();
        assertNotNull($result);
        assertSame(XdrSCValType::SCV_VOID, $result->type->value);
        self::awaitRpcLedger($this->server, $this->ledgerOf($swapResponse));

        // The example swap contract transfers the minimum amounts (950 of Token A, 4500 of Token B).
        assertSame("9999999999050", $tokenA->balance(id: $aliceAddress));
        assertSame("4500", $tokenB->balance(id: $aliceAddress));
        assertSame("950", $tokenA->balance(id: $bobAddress));
        assertSame("9999999995500", $tokenB->balance(id: $bobAddress));
    }

    /**
     * Covers the types the bindings generator encodes and decodes: wide integers, timepoint and
     * duration, bytes, map, tuple, vec, option, struct, union and address.
     *
     * @throws Exception
     * @throws GuzzleException
     */
    public function testSpecContractTypes(): void
    {
        $contractId = self::deployContract('soroban_bindings_spec_test_contract.wasm', $this->source)->getContractId();
        $contract = BindingsSpecTestContract::forClientOptions($this->clientOptions($contractId));
        assertSame($contractId, $contract->getContractId());

        // u64 above 2^53
        $u64 = 4611686018427387904;
        assertSame($u64, $contract->u64($u64));

        // i64 negative
        $i64 = -4611686018427387904;
        assertSame($i64, $contract->i64($i64));

        // i32 at its most negative value (-2^31)
        $i32 = -2147483648;
        assertSame($i32, $contract->i32($i32));

        // timepoint
        $timepoint = 1700000000;
        assertSame($timepoint, $contract->timepoint($timepoint));

        // duration
        $duration = 3600;
        assertSame($duration, $contract->duration($duration));

        // bytes
        $bytes = hex2bin("deadbeef");
        assertSame($bytes, $contract->bytes($bytes));

        // map<u32, bool>: map entries are encoded as XdrSCMapEntry objects sorted
        // ascending by key (Soroban rejects an unsorted ScMap). Keys are supplied out
        // of order to confirm the encoder sorts them.
        $map = [7 => true, 1 => true, 2 => false];
        $mapResult = $contract->map($map);
        assertSame([1 => true, 2 => false, 7 => true], $mapResult);

        // tuple (Symbol, u32): tuples encode as an SCV_VEC
        $tuple = ["hello", 42];
        assertSame($tuple, $contract->tuple($tuple));

        // vec<u32>: element order is preserved
        $vec = [3, 1, 2];
        assertSame($vec, $contract->vec($vec));

        // card: RoyalCard is an integer-discriminant enum encoded as SCV_U32
        $card = BindingsSpecTestContractRoyalCard::Queen;
        assertSame($card, $contract->card($card));

        // option some + none
        assertSame(5, $contract->option(5));
        assertNull($contract->option(null));

        // struct round trip
        $struct = new BindingsSpecTestContractSimpleStruct(a: 11, b: true, c: "world");
        $structResult = $contract->strukt($struct);
        assertSame(11, $structResult->a);
        assertSame(true, $structResult->b);
        assertSame("world", $structResult->c);

        // vec<Symbol>: strukt_hel greets with the symbol of the struct
        assertSame(["Hello", "world"], $contract->struktHel($struct));

        // union round trip (unit variant union)
        $simple = new BindingsSpecTestContractSimpleEnum(BindingsSpecTestContractSimpleEnum::SECOND);
        $simpleResult = $contract->simple($simple);
        assertSame(BindingsSpecTestContractSimpleEnum::SECOND, $simpleResult->kind);

        // union round trip (void case)
        $complexVoid = new BindingsSpecTestContractComplexEnum(BindingsSpecTestContractComplexEnum::VOID);
        $complexVoidResult = $contract->complex($complexVoid);
        assertSame(BindingsSpecTestContractComplexEnum::VOID, $complexVoidResult->kind);

        // union round trip (tuple case with nested struct)
        $complexStruct = new BindingsSpecTestContractComplexEnum(
            BindingsSpecTestContractComplexEnum::STRUCT,
            struct: new BindingsSpecTestContractSimpleStruct(a: 3, b: false, c: "nested")
        );
        $complexStructResult = $contract->complex($complexStruct);
        assertSame(BindingsSpecTestContractComplexEnum::STRUCT, $complexStructResult->kind);
        assertSame(3, $complexStructResult->struct->a);
        assertSame(false, $complexStructResult->struct->b);
        assertSame("nested", $complexStructResult->struct->c);

        // union round trip (tuple case with Address + i128)
        $assetAddress = Address::fromAccountId($this->source->getAccountId());
        $complexAsset = new BindingsSpecTestContractComplexEnum(
            BindingsSpecTestContractComplexEnum::ASSET,
            asset: [$assetAddress, "1000000"]
        );
        $complexAssetResult = $contract->complex($complexAsset);
        assertSame(BindingsSpecTestContractComplexEnum::ASSET, $complexAssetResult->kind);
        assertSame(
            $this->source->getAccountId(),
            $complexAssetResult->asset[0]->getAccountId()
        );
        assertSame("1000000", $complexAssetResult->asset[1]);

        // i128 (big int as string)
        $i128 = "170141183460469231731687303715884105727";
        assertSame($i128, $contract->i128($i128));

        // u128 at its maximum value (2^128 - 1), passed and returned as a decimal string
        $u128Max = "340282366920938463463374607431768211455";
        assertSame($u128Max, $contract->u128($u128Max));

        // u256 at its maximum value (2^256 - 1), passed and returned as a decimal string
        $u256Max = "115792089237316195423570985008687907853269984665640564039457584007913129639935";
        assertSame($u256Max, $contract->u256($u256Max));

        // i256 at both signed extremes (-2^255 and 2^255 - 1), as decimal strings
        $i256Min = "-57896044618658097711785492504343953926634992332820282019728792003956564819968";
        assertSame($i256Min, $contract->i256($i256Min));

        $i256Max = "57896044618658097711785492504343953926634992332820282019728792003956564819967";
        assertSame($i256Max, $contract->i256($i256Max));

        // address round trip: decodes an SCV_ADDRESS value returned by the contract
        $address = Address::fromAccountId($this->source->getAccountId());
        $addressResult = $contract->address($address);
        assertSame($this->source->getAccountId(), $addressResult->getAccountId());

        // reserved-word method and parameter names: the contract's `from` method
        // takes a Symbol argument named `finally`; the binding escapes both the
        // method and the argument. Confirms a Symbol round trips through them.
        $symbol = "from_kw";
        assertSame($symbol, $contract->from($symbol));
    }

    /**
     * Covers the positions of an Option: in a tuple, a struct field, map values and a union
     * payload. Also calls a method named with a PHP keyword.
     *
     * @throws Exception
     * @throws GuzzleException
     */
    public function testOptionShapes(): void
    {
        $contractId = self::deployContract('soroban_bindings_option_shapes_contract.wasm', $this->source)->getContractId();
        $contract = OptionShapesContract::forClientOptions($this->clientOptions($contractId));
        assertSame($contractId, $contract->getContractId());

        // `default` is a PHP keyword but a valid method name, so the binding keeps
        // the contract's function name unchanged
        $defaultValue = 77;
        assertSame($defaultValue, $contract->default($defaultValue));

        // tuple (Option<u32>, u32): a null option slot encodes as SCV_VOID; a set
        // slot keeps its integer type
        assertSame([9, 4], $contract->optTuple([9, 4]));
        assertSame([null, 4], $contract->optTuple([null, 4]));

        // struct with an Option<u32> field: only SCV_VOID decodes to null, a set
        // value keeps its integer type
        $struktSome = $contract->optStrukt(new OptionShapesContractMaybeStruct(flag: 1, maybe: 8));
        assertSame(1, $struktSome->flag);
        assertSame(8, $struktSome->maybe);
        $struktNone = $contract->optStrukt(new OptionShapesContractMaybeStruct(flag: 2, maybe: null));
        assertSame(2, $struktNone->flag);
        assertNull($struktNone->maybe);

        // map<u32, Option<u32>>: null values encode as SCV_VOID and decode back to
        // null; entries come back sorted ascending by key
        $optMapResult = $contract->optMap([5 => null, 1 => 10, 3 => null, 2 => 20]);
        assertSame([1 => 10, 2 => 20, 3 => null, 5 => null], $optMapResult);

        // union with an Option payload: Maybe(null) encodes as [Maybe, SCV_VOID]
        // and stays distinct from the payload-less Nothing arm
        $nothingResult = $contract->optUnion(
            new OptionShapesContractOptUnion(OptionShapesContractOptUnion::NOTHING)
        );
        assertSame(OptionShapesContractOptUnion::NOTHING, $nothingResult->kind);
        assertNull($nothingResult->maybe);
        $maybeSomeResult = $contract->optUnion(
            new OptionShapesContractOptUnion(OptionShapesContractOptUnion::MAYBE, maybe: 21)
        );
        assertSame(OptionShapesContractOptUnion::MAYBE, $maybeSomeResult->kind);
        assertSame(21, $maybeSomeResult->maybe);
        $maybeNoneResult = $contract->optUnion(
            new OptionShapesContractOptUnion(OptionShapesContractOptUnion::MAYBE, maybe: null)
        );
        assertSame(OptionShapesContractOptUnion::MAYBE, $maybeNoneResult->kind);
        assertNull($maybeNoneResult->maybe);
    }

    private function fundedKeyPair(): KeyPair
    {
        $keyPair = KeyPair::random();
        TestUtils::fundTestAccountAndAwaitVisibility($keyPair->getAccountId(), rpc: $this->server);
        return $keyPair;
    }

    private function clientOptions(string $contractId): ClientOptions
    {
        return new ClientOptions(
            sourceAccountKeyPair: $this->source,
            contractId: $contractId,
            network: Network::testnet(),
            rpcUrl: self::TESTNET_RPC_URL,
        );
    }

    /**
     * Deploys a token contract with the source account as admin.
     *
     * @param string $name Name and symbol of the token
     * @return TokenContract Generated client of the token
     * @throws Exception
     * @throws GuzzleException
     */
    private function deployToken(string $name): TokenContract
    {
        $decimals = 8;
        $client = self::deployContract('soroban_token_contract.wasm', $this->source, [
            Address::fromAccountId($this->source->getAccountId())->toXdrSCVal(),
            XdrSCVal::forU32($decimals),
            XdrSCVal::forString($name),
            XdrSCVal::forString($name),
        ]);
        return TokenContract::forClientOptions($this->clientOptions($client->getContractId()));
    }
}
