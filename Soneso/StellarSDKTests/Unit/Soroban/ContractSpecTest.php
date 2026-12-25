<?php declare(strict_types=1);

// Copyright 2026 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDKTests\Unit\Soroban;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Soneso\StellarSDK\Soroban\Address;
use Soneso\StellarSDK\Soroban\Contract\ContractSpec;
use Soneso\StellarSDK\Soroban\Contract\NativeUnionVal;
use Soneso\StellarSDK\Xdr\XdrInt128Parts;
use Soneso\StellarSDK\Xdr\XdrInt256Parts;
use Soneso\StellarSDK\Xdr\XdrSCSpecEntry;
use Soneso\StellarSDK\Xdr\XdrSCSpecEntryKind;
use Soneso\StellarSDK\Xdr\XdrSCSpecEventV0;
use Soneso\StellarSDK\Xdr\XdrSCSpecEventDataFormat;
use Soneso\StellarSDK\Xdr\XdrSCSpecFunctionInputV0;
use Soneso\StellarSDK\Xdr\XdrSCSpecFunctionV0;
use Soneso\StellarSDK\Xdr\XdrSCSpecType;
use Soneso\StellarSDK\Xdr\XdrSCSpecTypeDef;
use Soneso\StellarSDK\Xdr\XdrSCSpecTypeBytesN;
use Soneso\StellarSDK\Xdr\XdrSCSpecTypeOption;
use Soneso\StellarSDK\Xdr\XdrSCSpecTypeVec;
use Soneso\StellarSDK\Xdr\XdrSCSpecTypeTuple;
use Soneso\StellarSDK\Xdr\XdrSCSpecTypeMap;
use Soneso\StellarSDK\Xdr\XdrSCSpecTypeUDT;
use Soneso\StellarSDK\Xdr\XdrSCSpecUDTEnumCaseV0;
use Soneso\StellarSDK\Xdr\XdrSCSpecUDTEnumV0;
use Soneso\StellarSDK\Xdr\XdrSCSpecUDTErrorEnumCaseV0;
use Soneso\StellarSDK\Xdr\XdrSCSpecUDTErrorEnumV0;
use Soneso\StellarSDK\Xdr\XdrSCSpecUDTStructFieldV0;
use Soneso\StellarSDK\Xdr\XdrSCSpecUDTStructV0;
use Soneso\StellarSDK\Xdr\XdrSCSpecUDTUnionCaseV0;
use Soneso\StellarSDK\Xdr\XdrSCSpecUDTUnionCaseTupleV0;
use Soneso\StellarSDK\Xdr\XdrSCSpecUDTUnionCaseVoidV0;
use Soneso\StellarSDK\Xdr\XdrSCSpecUDTUnionV0;
use Soneso\StellarSDK\Xdr\XdrSCVal;
use Soneso\StellarSDK\Xdr\XdrSCValType;
use Soneso\StellarSDK\Xdr\XdrUInt128Parts;
use Soneso\StellarSDK\Xdr\XdrUInt256Parts;

class ContractSpecTest extends TestCase
{
    private const TEST_ACCOUNT_ID = "GBRPYHIL2CI3FNQ4BXLFMNDLFJUNPU2HY3ZMFSHONUCEOASW7QC7OX2H";
    private const TEST_CONTRACT_ID = "CA7QYNF7SOWQ3GLR2BGMZEHXAVIRZA4KVWLTJJFC7MGXUA74P7UJUWDA";
    private const MUXED_ACCOUNT_ID = 'MA7QYNF7SOWQ3GLR2BGMZEHXAVIRZA4KVWLTJJFC7MGXUA74P7UJVAAAAAAAAAAAAAJLK';
    private const MUXED_CONTRACT_ID = 'WA7QYNF7SOWQ3GLR2BGMZEHXAVIRZA4KVWLTJJFC7MGXUA74P7UJVAAAAAAAAAAAACWJY';
    private const CLAIMABLE_BALANCE_ID = 'BAAD6DBUX6J22DMZOHIEZTEQ64CVCHEDRKWZONFEUL5Q26QD7R76RGR4TU';
    private const LIQUIDITY_POOL_ID = 'LA7QYNF7SOWQ3GLR2BGMZEHXAVIRZA4KVWLTJJFC7MGXUA74P7UJUPJN';
    private const TAKES_ADDRESS = 'Address takes an account (G...) or contract (C...) address';
    private const TAKES_MUXED_ADDRESS = 'MuxedAddress takes an account (G...), muxed account (M...), contract (C...) or muxed contract (W...) address';
    private const HOST_PRODUCED = ' is produced by the host and is not a contract input';

    public function setUp(): void
    {
        error_reporting(E_ALL);
    }

    public function testFuncsReturnsAllFunctions(): void
    {
        $func1 = $this->createFunction('hello', [], new XdrSCSpecTypeDef(XdrSCSpecType::STRING()));
        $func2 = $this->createFunction('world', [], new XdrSCSpecTypeDef(XdrSCSpecType::U32()));
        $struct = $this->createStruct('TestStruct', []);

        $entries = [
            $this->createFunctionEntry($func1),
            $this->createStructEntry($struct),
            $this->createFunctionEntry($func2),
        ];

        $spec = new ContractSpec($entries);
        $funcs = $spec->funcs();

        $this->assertCount(2, $funcs);
        $this->assertEquals('hello', $funcs[0]->name);
        $this->assertEquals('world', $funcs[1]->name);
    }

    public function testGetFuncReturnsCorrectFunction(): void
    {
        $func1 = $this->createFunction('transfer', [], new XdrSCSpecTypeDef(XdrSCSpecType::VOID()));
        $func2 = $this->createFunction('balance', [], new XdrSCSpecTypeDef(XdrSCSpecType::I128()));

        $entries = [
            $this->createFunctionEntry($func1),
            $this->createFunctionEntry($func2),
        ];

        $spec = new ContractSpec($entries);

        $found = $spec->getFunc('balance');
        $this->assertNotNull($found);
        $this->assertEquals('balance', $found->name);

        $notFound = $spec->getFunc('nonexistent');
        $this->assertNull($notFound);
    }

    public function testUdtStructsReturnsAllStructs(): void
    {
        $struct1 = $this->createStruct('Point', []);
        $struct2 = $this->createStruct('Vector', []);
        $func = $this->createFunction('test', [], new XdrSCSpecTypeDef(XdrSCSpecType::VOID()));

        $entries = [
            $this->createStructEntry($struct1),
            $this->createFunctionEntry($func),
            $this->createStructEntry($struct2),
        ];

        $spec = new ContractSpec($entries);
        $structs = $spec->udtStructs();

        $this->assertCount(2, $structs);
        $this->assertEquals('Point', $structs[0]->name);
        $this->assertEquals('Vector', $structs[1]->name);
    }

    public function testUdtUnionsReturnsAllUnions(): void
    {
        $union1 = $this->createUnion('Result', []);
        $union2 = $this->createUnion('Option', []);

        $entries = [
            $this->createUnionEntry($union1),
            $this->createUnionEntry($union2),
        ];

        $spec = new ContractSpec($entries);
        $unions = $spec->udtUnions();

        $this->assertCount(2, $unions);
        $this->assertEquals('Result', $unions[0]->name);
        $this->assertEquals('Option', $unions[1]->name);
    }

    public function testUdtEnumsReturnsAllEnums(): void
    {
        $enum1 = $this->createEnum('Status', [
            new XdrSCSpecUDTEnumCaseV0('', 'Active', 0),
            new XdrSCSpecUDTEnumCaseV0('', 'Inactive', 1),
        ]);
        $enum2 = $this->createEnum('Color', [
            new XdrSCSpecUDTEnumCaseV0('', 'Red', 0),
        ]);

        $entries = [
            $this->createEnumEntry($enum1),
            $this->createEnumEntry($enum2),
        ];

        $spec = new ContractSpec($entries);
        $enums = $spec->udtEnums();

        $this->assertCount(2, $enums);
        $this->assertEquals('Status', $enums[0]->name);
        $this->assertEquals('Color', $enums[1]->name);
    }

    public function testUdtErrorEnumsReturnsAllErrorEnums(): void
    {
        $errorEnum = $this->createErrorEnum('MyError', []);

        $entries = [
            $this->createErrorEnumEntry($errorEnum),
        ];

        $spec = new ContractSpec($entries);
        $errorEnums = $spec->udtErrorEnums();

        $this->assertCount(1, $errorEnums);
        $this->assertEquals('MyError', $errorEnums[0]->name);
    }

    public function testEventsReturnsAllEvents(): void
    {
        $event1 = $this->createEvent('Transfer', []);
        $event2 = $this->createEvent('Approval', []);

        $entries = [
            $this->createEventEntry($event1),
            $this->createEventEntry($event2),
        ];

        $spec = new ContractSpec($entries);
        $events = $spec->events();

        $this->assertCount(2, $events);
        $this->assertEquals('Transfer', $events[0]->name);
        $this->assertEquals('Approval', $events[1]->name);
    }

    public function testFuncArgsToXdrSCValuesConvertsArguments(): void
    {
        $inputs = [
            new XdrSCSpecFunctionInputV0('', 'amount', new XdrSCSpecTypeDef(XdrSCSpecType::U64())),
            new XdrSCSpecFunctionInputV0('', 'recipient', new XdrSCSpecTypeDef(XdrSCSpecType::ADDRESS())),
        ];
        $func = $this->createFunction('transfer', $inputs, new XdrSCSpecTypeDef(XdrSCSpecType::VOID()));

        $entries = [$this->createFunctionEntry($func)];
        $spec = new ContractSpec($entries);

        $args = [
            'amount' => 1000,
            'recipient' => self::TEST_ACCOUNT_ID,
        ];

        $result = $spec->funcArgsToXdrSCValues('transfer', $args);

        $this->assertCount(2, $result);
        $this->assertEquals(XdrSCValType::SCV_U64, $result[0]->type->value);
        $this->assertEquals(1000, $result[0]->u64);
        $this->assertEquals(XdrSCValType::SCV_ADDRESS, $result[1]->type->value);
    }

    public function testFuncArgsToXdrSCValuesThrowsForMissingFunction(): void
    {
        $spec = new ContractSpec([]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Function nonexistent does not exist');

        $spec->funcArgsToXdrSCValues('nonexistent', []);
    }

    public function testFuncArgsToXdrSCValuesThrowsForMissingArgument(): void
    {
        $inputs = [
            new XdrSCSpecFunctionInputV0('', 'amount', new XdrSCSpecTypeDef(XdrSCSpecType::U64())),
        ];
        $func = $this->createFunction('test', $inputs, new XdrSCSpecTypeDef(XdrSCSpecType::VOID()));

        $entries = [$this->createFunctionEntry($func)];
        $spec = new ContractSpec($entries);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Arg not found for function input: amount');

        $spec->funcArgsToXdrSCValues('test', []);
    }

    public function testFindEntryFindsFunction(): void
    {
        $func = $this->createFunction('hello', [], new XdrSCSpecTypeDef(XdrSCSpecType::VOID()));
        $entries = [$this->createFunctionEntry($func)];
        $spec = new ContractSpec($entries);

        $found = $spec->findEntry('hello');
        $this->assertNotNull($found);
        $this->assertEquals(XdrSCSpecEntryKind::SC_SPEC_ENTRY_FUNCTION_V0, $found->type->value);
    }

    public function testFindEntryFindsStruct(): void
    {
        $struct = $this->createStruct('Point', []);
        $entries = [$this->createStructEntry($struct)];
        $spec = new ContractSpec($entries);

        $found = $spec->findEntry('Point');
        $this->assertNotNull($found);
        $this->assertEquals(XdrSCSpecEntryKind::SC_SPEC_ENTRY_UDT_STRUCT_V0, $found->type->value);
    }

    public function testFindEntryReturnsNullForMissing(): void
    {
        $spec = new ContractSpec([]);
        $found = $spec->findEntry('nonexistent');
        $this->assertNull($found);
    }

    public function testNativeToXdrSCValConvertsBool(): void
    {
        $spec = new ContractSpec([]);
        $typeDef = new XdrSCSpecTypeDef(XdrSCSpecType::BOOL());

        $trueVal = $spec->nativeToXdrSCVal(true, $typeDef);
        $this->assertEquals(XdrSCValType::SCV_BOOL, $trueVal->type->value);
        $this->assertTrue($trueVal->b);

        $falseVal = $spec->nativeToXdrSCVal(false, $typeDef);
        $this->assertEquals(XdrSCValType::SCV_BOOL, $falseVal->type->value);
        $this->assertFalse($falseVal->b);
    }

    public function testNativeToXdrSCValConvertsVoid(): void
    {
        $spec = new ContractSpec([]);
        $typeDef = new XdrSCSpecTypeDef(XdrSCSpecType::VOID());

        $result = $spec->nativeToXdrSCVal(null, $typeDef);
        $this->assertEquals(XdrSCValType::SCV_VOID, $result->type->value);
    }

    public function testNativeToXdrSCValConvertsU32(): void
    {
        $spec = new ContractSpec([]);
        $typeDef = new XdrSCSpecTypeDef(XdrSCSpecType::U32());

        $result = $spec->nativeToXdrSCVal(42, $typeDef);
        $this->assertEquals(XdrSCValType::SCV_U32, $result->type->value);
        $this->assertEquals(42, $result->u32);
        foreach ([0 => '0000000300000000', 4294967295 => '00000003ffffffff'] as $input => $hex) {
            $result = $spec->nativeToXdrSCVal($input, $typeDef);
            self::assertSame($input, $result->u32);
            self::assertSame($hex, bin2hex($result->encode()));
        }
    }

    public function testNativeToXdrSCValConvertsI32(): void
    {
        $spec = new ContractSpec([]);
        $typeDef = new XdrSCSpecTypeDef(XdrSCSpecType::I32());

        $result = $spec->nativeToXdrSCVal(-42, $typeDef);
        $this->assertEquals(XdrSCValType::SCV_I32, $result->type->value);
        $this->assertEquals(-42, $result->i32);
        foreach ([-2147483648 => '0000000480000000', 2147483647 => '000000047fffffff'] as $input => $hex) {
            $result = $spec->nativeToXdrSCVal($input, $typeDef);
            self::assertSame($input, $result->i32);
            self::assertSame($hex, bin2hex($result->encode()));
        }
    }

    /** @dataProvider unsigned64Values */
    public function testNativeToXdrSCValConvertsUnsigned64(
        string $type, int|string $input, int|string $native, string $hex,
    ): void {
        $spec = new ContractSpec([]);
        $typeDef = new XdrSCSpecTypeDef(XdrSCSpecType::$type());
        $decoded = XdrSCVal::fromBase64Xdr(base64_encode(hex2bin($hex)));
        $this->assertSame($native, $decoded->toNative());
        $this->assertSame($decoded, $spec->nativeToXdrSCVal($decoded, $typeDef));
        $this->assertSame($hex, bin2hex($spec->nativeToXdrSCVal($decoded->toNative(), $typeDef)->encode()));
        $result = $spec->nativeToXdrSCVal($input, $typeDef);
        $this->assertSame($hex, bin2hex($result->encode()));
        $this->assertSame($native, $result->toNative());
    }

    /** @return array<string, array{string, int|string, int|string, string}> */
    public static function unsigned64Values(): array
    {
        $data = [];
        foreach (['U64' => '00000005', 'TIMEPOINT' => '00000007', 'DURATION' => '00000008'] as $type => $tag) {
            foreach ([
                [0, 0, '0000000000000000'],
                [PHP_INT_MAX, PHP_INT_MAX, '7fffffffffffffff'],
                ['9223372036854775808', '9223372036854775808', '8000000000000000'],
                ['18446744073709551615', '18446744073709551615', 'ffffffffffffffff'],
                ['0', 0, '0000000000000000'],
                [(string)PHP_INT_MAX, PHP_INT_MAX, '7fffffffffffffff'],
                ['000001', 1, '0000000000000001'],
            ] as $i => [$input, $native, $bytes]) {
                $data[$type . $i] = [$type, $input, $native, $tag . $bytes];
            }
        }
        return $data;
    }

    public function testNativeToXdrSCValConvertsI64(): void
    {
        $spec = new ContractSpec([]);
        $typeDef = new XdrSCSpecTypeDef(XdrSCSpecType::I64());

        $result = $spec->nativeToXdrSCVal(-1000, $typeDef);
        $this->assertEquals(XdrSCValType::SCV_I64, $result->type->value);
        $this->assertEquals(-1000, $result->i64);
    }

    public function testNativeToXdrSCValConvertsU128FromInt(): void
    {
        $spec = new ContractSpec([]);
        $typeDef = new XdrSCSpecTypeDef(XdrSCSpecType::U128());

        $result = $spec->nativeToXdrSCVal(1000, $typeDef);
        $this->assertEquals(XdrSCValType::SCV_U128, $result->type->value);
        $this->assertNotNull($result->u128);
    }

    public function testNativeToXdrSCValConvertsI128FromInt(): void
    {
        $spec = new ContractSpec([]);
        foreach ([
            2112 => '0000000a00000000000000000000000000000840',
            -12345 => '0000000affffffffffffffffffffffffffffcfc7',
        ] as $input => $hex) {
            self::assertSame($hex, bin2hex($spec->nativeToXdrSCVal($input, XdrSCSpecTypeDef::I128())->encode()));
        }
    }

    public function testNativeToXdrSCValConvertsU256FromInt(): void
    {
        $result = (new ContractSpec([]))->nativeToXdrSCVal(3112, XdrSCSpecTypeDef::U256());
        self::assertSame('0000000b0000000000000000000000000000000000000000000000000000000000000c28', bin2hex($result->encode()));
    }

    public function testNativeToXdrSCValConvertsI256FromInt(): void
    {
        $spec = new ContractSpec([]);
        foreach ([
            3112 => '0000000c0000000000000000000000000000000000000000000000000000000000000c28',
            -999999 => '0000000cfffffffffffffffffffffffffffffffffffffffffffffffffffffffffff0bdc1',
        ] as $input => $hex) {
            self::assertSame($hex, bin2hex($spec->nativeToXdrSCVal($input, XdrSCSpecTypeDef::I256())->encode()));
        }
    }

    public function testNativeToXdrSCValConvertsU128FromGMP(): void
    {
        $gmp = gmp_init('123456789012345678901234567890');
        $result = (new ContractSpec([]))->nativeToXdrSCVal($gmp, XdrSCSpecTypeDef::U128());
        self::assertSame('00000009000000018ee90ff6c373e0ee4e3f0ad2', bin2hex($result->encode()));
    }

    public function testNativeToXdrSCValConvertsI128FromGMP(): void
    {
        $spec = new ContractSpec([]);
        $typeDef = new XdrSCSpecTypeDef(XdrSCSpecType::I128());

        $gmp = gmp_init('-1000000000000000000');
        $result = $spec->nativeToXdrSCVal($gmp, $typeDef);
        $this->assertEquals(XdrSCValType::SCV_I128, $result->type->value);
        $this->assertNotNull($result->i128);
    }

    public function testNativeToXdrSCValConvertsU128FromString(): void
    {
        $spec = new ContractSpec([]);
        $typeDef = new XdrSCSpecTypeDef(XdrSCSpecType::U128());

        $result = $spec->nativeToXdrSCVal('1000000000000000000', $typeDef);
        $this->assertEquals(XdrSCValType::SCV_U128, $result->type->value);
        $this->assertNotNull($result->u128);
    }

    public function testNativeToXdrSCValConvertsI128FromString(): void
    {
        $spec = new ContractSpec([]);
        $typeDef = new XdrSCSpecTypeDef(XdrSCSpecType::I128());

        $result = $spec->nativeToXdrSCVal('-1000000000000000000', $typeDef);
        $this->assertEquals(XdrSCValType::SCV_I128, $result->type->value);
        $this->assertNotNull($result->i128);

        $result = $spec->nativeToXdrSCVal('99999999999999999999999999999', $typeDef);
        self::assertSame('0000000a00000001431e0fae6d7217ca9fffffff', bin2hex($result->encode()));
    }

    public function testNativeToXdrSCValConvertsU256FromString(): void
    {
        $value = '99999999999999999999999999999999999999999999999999999999999999999999999999';
        $result = (new ContractSpec([]))->nativeToXdrSCVal($value, XdrSCSpecTypeDef::U256());
        self::assertSame(
            '0000000b003899162693736ac531a5a58f1fbb4b746504382ca7e3ffffffffffffffffff',
            bin2hex($result->encode()),
        );
    }

    public function testNativeToXdrSCValConvertsU128FromXdrUInt128Parts(): void
    {
        $spec = new ContractSpec([]);
        $typeDef = new XdrSCSpecTypeDef(XdrSCSpecType::U128());

        $parts = new XdrUInt128Parts(0, 1000);
        $result = $spec->nativeToXdrSCVal($parts, $typeDef);
        $this->assertEquals(XdrSCValType::SCV_U128, $result->type->value);
        $this->assertNotNull($result->u128);
    }

    public function testNativeToXdrSCValConvertsI128FromXdrInt128Parts(): void
    {
        $spec = new ContractSpec([]);
        $typeDef = new XdrSCSpecTypeDef(XdrSCSpecType::I128());

        $parts = new XdrInt128Parts(0, 1000);
        $result = $spec->nativeToXdrSCVal($parts, $typeDef);
        $this->assertEquals(XdrSCValType::SCV_I128, $result->type->value);
        $this->assertNotNull($result->i128);
    }

    public function testNativeToXdrSCValConvertsU256FromXdrUInt256Parts(): void
    {
        $spec = new ContractSpec([]);
        $typeDef = new XdrSCSpecTypeDef(XdrSCSpecType::U256());

        $parts = new XdrUInt256Parts(0, 0, 0, 1000);
        $result = $spec->nativeToXdrSCVal($parts, $typeDef);
        $this->assertEquals(XdrSCValType::SCV_U256, $result->type->value);
        $this->assertNotNull($result->u256);
    }

    public function testNativeToXdrSCValConvertsI256FromXdrInt256Parts(): void
    {
        $spec = new ContractSpec([]);
        $typeDef = new XdrSCSpecTypeDef(XdrSCSpecType::I256());

        $parts = new XdrInt256Parts(0, 0, 0, 1000);
        $result = $spec->nativeToXdrSCVal($parts, $typeDef);
        $this->assertEquals(XdrSCValType::SCV_I256, $result->type->value);
        $this->assertNotNull($result->i256);
    }

    public function testNativeToXdrSCValConvertsString(): void
    {
        $spec = new ContractSpec([]);
        $typeDef = new XdrSCSpecTypeDef(XdrSCSpecType::STRING());

        $result = $spec->nativeToXdrSCVal('hello', $typeDef);
        $this->assertEquals(XdrSCValType::SCV_STRING, $result->type->value);
        $this->assertEquals('hello', $result->str);
    }

    public function testNativeToXdrSCValConvertsSymbol(): void
    {
        $spec = new ContractSpec([]);
        $typeDef = new XdrSCSpecTypeDef(XdrSCSpecType::SYMBOL());

        $result = $spec->nativeToXdrSCVal('symbol', $typeDef);
        $this->assertEquals(XdrSCValType::SCV_SYMBOL, $result->type->value);
        $this->assertEquals('symbol', $result->sym);
    }

    public function testNativeToXdrSCValConvertsBytes(): void
    {
        $spec = new ContractSpec([]);
        $typeDef = new XdrSCSpecTypeDef(XdrSCSpecType::BYTES());

        $result = $spec->nativeToXdrSCVal('data', $typeDef);
        $this->assertEquals(XdrSCValType::SCV_BYTES, $result->type->value);
        $this->assertEquals('data', $result->bytes->value);
    }

    public function testNativeToXdrSCValConvertsAddressFromObject(): void
    {
        $spec = new ContractSpec([]);
        $typeDef = new XdrSCSpecTypeDef(XdrSCSpecType::ADDRESS());

        $address = Address::fromAccountId(self::TEST_ACCOUNT_ID);
        $result = $spec->nativeToXdrSCVal($address, $typeDef);
        $this->assertEquals(XdrSCValType::SCV_ADDRESS, $result->type->value);
    }

    public function testNativeToXdrSCValConvertsAddressFromAccountString(): void
    {
        $spec = new ContractSpec([]);
        $typeDef = new XdrSCSpecTypeDef(XdrSCSpecType::ADDRESS());

        $result = $spec->nativeToXdrSCVal(self::TEST_ACCOUNT_ID, $typeDef);
        $this->assertEquals(XdrSCValType::SCV_ADDRESS, $result->type->value);
    }

    public function testNativeToXdrSCValConvertsAddressFromContractString(): void
    {
        $spec = new ContractSpec([]);
        $typeDef = new XdrSCSpecTypeDef(XdrSCSpecType::ADDRESS());

        $result = $spec->nativeToXdrSCVal(self::TEST_CONTRACT_ID, $typeDef);
        $this->assertEquals(XdrSCValType::SCV_ADDRESS, $result->type->value);
    }

    /** @return array<string, array{0: XdrSCSpecTypeDef, 1: string}> */
    public static function acceptedAddressProvider(): array
    {
        $rows = [];
        foreach ([self::TEST_ACCOUNT_ID, self::TEST_CONTRACT_ID] as $strKey) {
            $rows['Address ' . $strKey[0]] = [new XdrSCSpecTypeDef(XdrSCSpecType::ADDRESS()), $strKey];
        }
        foreach ([self::TEST_ACCOUNT_ID, self::MUXED_ACCOUNT_ID, self::TEST_CONTRACT_ID, self::MUXED_CONTRACT_ID] as $strKey) {
            $rows['MuxedAddress ' . $strKey[0]] = [new XdrSCSpecTypeDef(XdrSCSpecType::MUXED_ADDRESS()), $strKey];
        }
        return $rows;
    }

    /**
     * A strkey or an Address object of a kind the parameter takes converts to an address
     * SCVal that renders as the strkey given.
     * @dataProvider acceptedAddressProvider
     */
    public function testNativeToXdrSCValAcceptsTheAddressKindsOfTheSpecType(XdrSCSpecTypeDef $typeDef, string $strKey): void
    {
        $spec = new ContractSpec([]);
        foreach ([$strKey, Address::fromStrKey($strKey)] as $value) {
            $result = $spec->nativeToXdrSCVal($value, $typeDef);
            $this->assertSame(XdrSCValType::SCV_ADDRESS, $result->type->value);
            $this->assertSame($strKey, $result->address->toStrKey());
        }
    }

    /** @return array<string, array{0: XdrSCSpecTypeDef, 1: mixed, 2: string}> */
    public static function rejectedAddressProvider(): array
    {
        $address = new XdrSCSpecTypeDef(XdrSCSpecType::ADDRESS());
        $muxedAddress = new XdrSCSpecTypeDef(XdrSCSpecType::MUXED_ADDRESS());
        $muxedNeedsParameter = ': a muxed address needs a MuxedAddress parameter';
        $rows = [
            'Address M' => [$address, self::MUXED_ACCOUNT_ID,
                self::TAKES_ADDRESS . ', got ' . self::MUXED_ACCOUNT_ID . $muxedNeedsParameter],
            'Address W' => [$address, self::MUXED_CONTRACT_ID,
                self::TAKES_ADDRESS . ', got ' . self::MUXED_CONTRACT_ID . $muxedNeedsParameter],
            'Address W object' => [$address, Address::fromMuxedContractId(self::MUXED_CONTRACT_ID),
                self::TAKES_ADDRESS . ', got ' . self::MUXED_CONTRACT_ID . $muxedNeedsParameter],
            'Address M object' => [$address, Address::fromMuxedAccountId(self::MUXED_ACCOUNT_ID),
                self::TAKES_ADDRESS . ', got ' . self::MUXED_ACCOUNT_ID . $muxedNeedsParameter],
            'Address malformed account object' => [$address, Address::fromAccountId('GBAD'), self::TAKES_ADDRESS
                . ', got an Address that does not encode: G-strkey must be 56 characters long, 4 characters given'],
            'Address malformed' => [$address, 'GBAD', 'Invalid address format: GBAD; ' . self::TAKES_ADDRESS],
            'MuxedAddress malformed' => [$muxedAddress, 'WBAD', 'Invalid address format: WBAD; ' . self::TAKES_MUXED_ADDRESS],
            'Address int' => [$address, 42, self::TAKES_ADDRESS . ', got int'],
            'MuxedAddress int' => [$muxedAddress, 42, self::TAKES_MUXED_ADDRESS . ', got int'],
        ];
        foreach (['Address' => [$address, self::TAKES_ADDRESS], 'MuxedAddress' => [$muxedAddress, self::TAKES_MUXED_ADDRESS]]
                 as $name => [$typeDef, $takes]) {
            $rows[$name . ' B'] = [$typeDef, self::CLAIMABLE_BALANCE_ID, $takes . ', got ' . self::CLAIMABLE_BALANCE_ID
                . ': a claimable balance address' . self::HOST_PRODUCED];
            $rows[$name . ' L'] = [$typeDef, self::LIQUIDITY_POOL_ID, $takes . ', got ' . self::LIQUIDITY_POOL_ID
                . ': a liquidity pool address' . self::HOST_PRODUCED];
            $rows[$name . ' B object'] = [$typeDef, Address::fromStrKey(self::CLAIMABLE_BALANCE_ID),
                $takes . ', got ' . self::CLAIMABLE_BALANCE_ID . ': a claimable balance address' . self::HOST_PRODUCED];
            $rows[$name . ' L object'] = [$typeDef, Address::fromStrKey(self::LIQUIDITY_POOL_ID),
                $takes . ', got ' . self::LIQUIDITY_POOL_ID . ': a liquidity pool address' . self::HOST_PRODUCED];
            $rows[$name . ' incomplete object'] = [$typeDef, new Address(Address::TYPE_MUXED_CONTRACT),
                $takes . ', got an Address that does not encode: muxedContractId is null'];
        }
        return $rows;
    }

    /**
     * @dataProvider rejectedAddressProvider
     */
    public function testNativeToXdrSCValRejectsWhatTheAddressSpecTypeDoesNotTake(
        XdrSCSpecTypeDef $typeDef,
        mixed $value,
        string $expectedMessage
    ): void {
        try {
            (new ContractSpec([]))->nativeToXdrSCVal($value, $typeDef);
            $this->fail('accepted ' . get_debug_type($value));
        } catch (InvalidArgumentException $e) {
            $this->assertSame($expectedMessage, $e->getMessage());
        }
    }

    public function testNativeToXdrSCValRejectsAnAddressForANonAddressType(): void
    {
        try {
            (new ContractSpec([]))->nativeToXdrSCVal(
                Address::fromAccountId(self::TEST_ACCOUNT_ID),
                new XdrSCSpecTypeDef(XdrSCSpecType::STRING())
            );
            $this->fail('accepted an Address for a String parameter');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Type was not address but val was address.', $e->getMessage());
        }
    }

    public function testFuncArgsToXdrSCValuesTransfersToAMuxedContract(): void
    {
        $inputs = [
            new XdrSCSpecFunctionInputV0('', 'from', new XdrSCSpecTypeDef(XdrSCSpecType::ADDRESS())),
            new XdrSCSpecFunctionInputV0('', 'to', new XdrSCSpecTypeDef(XdrSCSpecType::MUXED_ADDRESS())),
            new XdrSCSpecFunctionInputV0('', 'amount', new XdrSCSpecTypeDef(XdrSCSpecType::I128())),
        ];
        $spec = new ContractSpec([
            $this->createFunctionEntry($this->createFunction('transfer', $inputs, new XdrSCSpecTypeDef(XdrSCSpecType::VOID()))),
        ]);

        $result = $spec->funcArgsToXdrSCValues('transfer', [
            'from' => self::TEST_ACCOUNT_ID,
            'to' => self::MUXED_CONTRACT_ID,
            'amount' => 1000,
        ]);

        $this->assertCount(3, $result);
        $this->assertSame(self::TEST_ACCOUNT_ID, $result[0]->address->toStrKey());
        $this->assertSame(self::MUXED_CONTRACT_ID, $result[1]->address->toStrKey());
        $this->assertSame(XdrSCValType::SCV_I128, $result[2]->type->value);
    }

    public function testNativeToXdrSCValConvertsVec(): void
    {
        $spec = new ContractSpec([]);
        $elementType = new XdrSCSpecTypeDef(XdrSCSpecType::U32());
        $vecType = new XdrSCSpecTypeVec($elementType);
        $typeDef = new XdrSCSpecTypeDef(XdrSCSpecType::VEC());
        $typeDef->vec = $vecType;

        $result = $spec->nativeToXdrSCVal([1, 2, 3], $typeDef);
        $this->assertEquals(XdrSCValType::SCV_VEC, $result->type->value);
        $this->assertCount(3, $result->vec);
        $this->assertEquals(1, $result->vec[0]->u32);
        $this->assertEquals(2, $result->vec[1]->u32);
        $this->assertEquals(3, $result->vec[2]->u32);
    }

    public function testNativeToXdrSCValConvertsTuple(): void
    {
        $spec = new ContractSpec([]);
        $valueTypes = [
            new XdrSCSpecTypeDef(XdrSCSpecType::U32()),
            new XdrSCSpecTypeDef(XdrSCSpecType::STRING()),
        ];
        $tupleType = new XdrSCSpecTypeTuple($valueTypes);
        $typeDef = new XdrSCSpecTypeDef(XdrSCSpecType::TUPLE());
        $typeDef->tuple = $tupleType;

        $result = $spec->nativeToXdrSCVal([42, 'hello'], $typeDef);
        $this->assertEquals(XdrSCValType::SCV_VEC, $result->type->value);
        $this->assertCount(2, $result->vec);
        $this->assertEquals(42, $result->vec[0]->u32);
        $this->assertEquals('hello', $result->vec[1]->str);
    }

    public function testNativeToXdrSCValConvertsMap(): void
    {
        $spec = new ContractSpec([]);
        $keyType = new XdrSCSpecTypeDef(XdrSCSpecType::STRING());
        $valueType = new XdrSCSpecTypeDef(XdrSCSpecType::U32());
        $mapType = new XdrSCSpecTypeMap($keyType, $valueType);
        $typeDef = new XdrSCSpecTypeDef(XdrSCSpecType::MAP());
        $typeDef->map = $mapType;

        $result = $spec->nativeToXdrSCVal(['key1' => 1, 'key2' => 2], $typeDef);
        $this->assertEquals(XdrSCValType::SCV_MAP, $result->type->value);
        $this->assertCount(2, $result->map);
    }

    public function testNativeToXdrSCValConvertsOption(): void
    {
        $spec = new ContractSpec([]);
        $valueType = new XdrSCSpecTypeDef(XdrSCSpecType::U32());
        $optionType = new XdrSCSpecTypeOption($valueType);
        $typeDef = new XdrSCSpecTypeDef(XdrSCSpecType::OPTION());
        $typeDef->option = $optionType;

        $resultSome = $spec->nativeToXdrSCVal(42, $typeDef);
        $this->assertEquals(XdrSCValType::SCV_U32, $resultSome->type->value);
        $this->assertEquals(42, $resultSome->u32);

        $resultNone = $spec->nativeToXdrSCVal(null, $typeDef);
        $this->assertEquals(XdrSCValType::SCV_VOID, $resultNone->type->value);
    }

    public function testNativeToXdrSCValConvertsEnum(): void
    {
        $enum = $this->createEnum('Status', [
            new XdrSCSpecUDTEnumCaseV0('', 'Active', 0),
            new XdrSCSpecUDTEnumCaseV0('', 'Inactive', 1),
        ]);
        $entries = [$this->createEnumEntry($enum)];
        $spec = new ContractSpec($entries);

        $udtType = new XdrSCSpecTypeUDT('Status');
        $typeDef = new XdrSCSpecTypeDef(XdrSCSpecType::UDT());
        $typeDef->udt = $udtType;

        $result = $spec->nativeToXdrSCVal(1, $typeDef);
        $this->assertEquals(XdrSCValType::SCV_U32, $result->type->value);
        $this->assertEquals(1, $result->u32);
    }

    public function testNativeToXdrSCValConvertsStructWithNamedFields(): void
    {
        $fields = [
            new XdrSCSpecUDTStructFieldV0('', 'x', new XdrSCSpecTypeDef(XdrSCSpecType::U32())),
            new XdrSCSpecUDTStructFieldV0('', 'y', new XdrSCSpecTypeDef(XdrSCSpecType::U32())),
        ];
        $struct = $this->createStruct('Point', $fields);
        $entries = [$this->createStructEntry($struct)];
        $spec = new ContractSpec($entries);

        $udtType = new XdrSCSpecTypeUDT('Point');
        $typeDef = new XdrSCSpecTypeDef(XdrSCSpecType::UDT());
        $typeDef->udt = $udtType;

        $result = $spec->nativeToXdrSCVal(['x' => 10, 'y' => 20], $typeDef);
        $this->assertEquals(XdrSCValType::SCV_MAP, $result->type->value);
        $this->assertCount(2, $result->map);
    }

    public function testNativeToXdrSCValConvertsStructWithNumericFields(): void
    {
        $udtType = new XdrSCSpecTypeUDT('Tuple');
        $typeDef = new XdrSCSpecTypeDef(XdrSCSpecType::UDT());
        $typeDef->udt = $udtType;

        foreach ([['0', '1'], ['1', '2']] as [$first, $second]) {
            $struct = $this->createStruct('Tuple', [
                new XdrSCSpecUDTStructFieldV0('', $first, new XdrSCSpecTypeDef(XdrSCSpecType::U32())),
                new XdrSCSpecUDTStructFieldV0('', $second, new XdrSCSpecTypeDef(XdrSCSpecType::U32())),
            ]);
            $spec = new ContractSpec([$this->createStructEntry($struct)]);

            $result = $spec->nativeToXdrSCVal([10, 20], $typeDef);
            $this->assertEquals(XdrSCValType::SCV_VEC, $result->type->value);
            $this->assertSame([10, 20], array_map(static fn(XdrSCVal $value) => $value->u32, $result->vec));
        }
    }

    public function testNativeToXdrSCValConvertsUnionVoidCase(): void
    {
        $cases = [
            $this->createUnionVoidCase('None'),
        ];
        $union = $this->createUnion('Option', $cases);
        $entries = [$this->createUnionEntry($union)];
        $spec = new ContractSpec($entries);

        $udtType = new XdrSCSpecTypeUDT('Option');
        $typeDef = new XdrSCSpecTypeDef(XdrSCSpecType::UDT());
        $typeDef->udt = $udtType;

        $nativeUnion = new NativeUnionVal('None');
        $result = $spec->nativeToXdrSCVal($nativeUnion, $typeDef);
        $this->assertEquals(XdrSCValType::SCV_VEC, $result->type->value);
        $this->assertCount(1, $result->vec);
        $this->assertEquals('None', $result->vec[0]->sym);
    }

    public function testNativeToXdrSCValConvertsUnionTupleCase(): void
    {
        $cases = [
            $this->createUnionVoidCase('None'),
            $this->createUnionTupleCase('Some', [
                new XdrSCSpecTypeDef(XdrSCSpecType::U32()),
                new XdrSCSpecTypeDef(XdrSCSpecType::STRING()),
            ]),
        ];
        $union = $this->createUnion('Option', $cases);
        $entries = [$this->createUnionEntry($union)];
        $spec = new ContractSpec($entries);

        $udtType = new XdrSCSpecTypeUDT('Option');
        $typeDef = new XdrSCSpecTypeDef(XdrSCSpecType::UDT());
        $typeDef->udt = $udtType;

        $nativeUnion = new NativeUnionVal('Some', [42, 'hello']);
        $result = $spec->nativeToXdrSCVal($nativeUnion, $typeDef);
        $this->assertEquals(XdrSCValType::SCV_VEC, $result->type->value);
        $this->assertCount(3, $result->vec);
        $this->assertEquals('Some', $result->vec[0]->sym);
        $this->assertEquals(42, $result->vec[1]->u32);
        $this->assertEquals('hello', $result->vec[2]->str);
    }

    /** @dataProvider invalid32Values */
    public function testNativeToXdrSCValRejectsOutOfRange32(string $type, int $value, string $range): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(strtolower($type) . " value $value is outside $range");
        (new ContractSpec([]))->nativeToXdrSCVal($value, new XdrSCSpecTypeDef(XdrSCSpecType::$type()));
    }

    public static function invalid32Values(): array
    {
        return [['U32', -1, '[0, 4294967295]'], ['U32', 4294967296, '[0, 4294967295]'],
            ['I32', -2147483649, '[-2147483648, 2147483647]'],
            ['I32', 2147483648, '[-2147483648, 2147483647]']];
    }

    public function testNativeToXdrSCValChecksBytesNLength(): void
    {
        $spec = new ContractSpec([]);
        foreach ([0 => [1], 32 => [31, 33]] as $length => $badLengths) {
            $type = XdrSCSpecTypeDef::forBytesN(new XdrSCSpecTypeBytesN($length));
            foreach ([str_repeat("\xA5", $length), str_repeat('é', intdiv($length, 2))] as $input) {
                $value = $spec->nativeToXdrSCVal($input, $type);
                self::assertSame(pack('N*', 13, $length) . $input, $value->encode());
            }
            foreach ($badLengths as $badLength) {
                try {
                    $spec->nativeToXdrSCVal(str_repeat('a', $badLength), $type);
                    self::fail('Expected BytesN length rejection');
                } catch (InvalidArgumentException $e) {
                    self::assertSame("BytesN value has $badLength bytes, expected $length", $e->getMessage());
                }
            }
        }
    }

    /** @dataProvider invalidUnsigned64Values */
    public function testNativeToXdrSCValRejectsInvalidUnsigned64(string $type, mixed $input, string $display): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid ' . strtolower($type) . ' value ' . $display
            . '; expected an integer or decimal string in [0, 18446744073709551615]');
        (new ContractSpec([]))->nativeToXdrSCVal($input, new XdrSCSpecTypeDef(XdrSCSpecType::$type()));
    }

    /** @return array<string, array{string, mixed, string}> */
    public static function invalidUnsigned64Values(): array
    {
        $data = [];
        foreach (['U64', 'TIMEPOINT', 'DURATION'] as $type) {
            foreach ([-1, '-1', '18446744073709551616', 'not-a-number', '', '1.5', '1e2', '+1', ' 1', "1\n", 1.5, true, null] as $i => $input) {
                $data[$type . $i] = [$type, $input, var_export($input, true)];
            }
            $data[$type . ' array'] = [$type, [], 'array'];
        }
        return $data;
    }

    public function testUnsigned64ErrorRedactsSecretSeed(): void
    {
        $seed = \Soneso\StellarSDK\Crypto\StrKey::encodeSeed(str_repeat("\x01", 32));
        try {
            (new ContractSpec([]))->nativeToXdrSCVal('invalid ' . $seed, XdrSCSpecTypeDef::TIMEPOINT());
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Invalid timepoint value', $e->getMessage());
            $this->assertSame("Invalid timepoint value 'invalid a secret seed (S...)'; expected an integer or decimal "
                . 'string in [0, 18446744073709551615]', $e->getMessage());
            $this->assertStringNotContainsString($seed, $e->getMessage());
            $this->assertNull($e->getPrevious());
            return;
        }
        $this->fail('Expected an invalid timepoint exception');
    }

    public function testNativeToXdrSCValThrowsForInvalidBoolType(): void
    {
        $spec = new ContractSpec([]);
        $typeDef = new XdrSCSpecTypeDef(XdrSCSpecType::U32());

        $this->expectException(InvalidArgumentException::class);

        $spec->nativeToXdrSCVal(true, $typeDef);
    }

    public function testNativeToXdrSCValThrowsForInvalidStringType(): void
    {
        $spec = new ContractSpec([]);
        $typeDef = new XdrSCSpecTypeDef(XdrSCSpecType::U32());

        $this->expectException(InvalidArgumentException::class);

        $spec->nativeToXdrSCVal('hello', $typeDef);
    }

    public function testNativeToXdrSCValThrowsForInvalidArrayType(): void
    {
        $spec = new ContractSpec([]);
        $typeDef = new XdrSCSpecTypeDef(XdrSCSpecType::U32());

        $this->expectException(InvalidArgumentException::class);

        $spec->nativeToXdrSCVal([1, 2, 3], $typeDef);
    }

    public function testNativeToXdrSCValThrowsForTupleSizeMismatch(): void
    {
        $spec = new ContractSpec([]);
        $valueTypes = [
            new XdrSCSpecTypeDef(XdrSCSpecType::U32()),
            new XdrSCSpecTypeDef(XdrSCSpecType::STRING()),
        ];
        $tupleType = new XdrSCSpecTypeTuple($valueTypes);
        $typeDef = new XdrSCSpecTypeDef(XdrSCSpecType::TUPLE());
        $typeDef->tuple = $tupleType;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Tuple expects 2 values, but 1 were provided');

        $spec->nativeToXdrSCVal([42], $typeDef);
    }

    public function testNativeToXdrSCValThrowsForMissingUdt(): void
    {
        $spec = new ContractSpec([]);
        $udtType = new XdrSCSpecTypeUDT('NonExistent');
        $typeDef = new XdrSCSpecTypeDef(XdrSCSpecType::UDT());
        $typeDef->udt = $udtType;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('entry not found for NonExistent');

        $spec->nativeToXdrSCVal(42, $typeDef);
    }

    public function testNativeToXdrSCValThrowsForInvalidEnumValue(): void
    {
        $enum = $this->createEnum('Status', [
            new XdrSCSpecUDTEnumCaseV0('', 'Active', 0),
        ]);
        $entries = [$this->createEnumEntry($enum)];
        $spec = new ContractSpec($entries);

        $udtType = new XdrSCSpecTypeUDT('Status');
        $typeDef = new XdrSCSpecTypeDef(XdrSCSpecType::UDT());
        $typeDef->udt = $udtType;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('no such enum entry: 99 in Status');

        $spec->nativeToXdrSCVal(99, $typeDef);
    }

    public function testNativeToXdrSCValThrowsForInvalidUnionCase(): void
    {
        $cases = [
            $this->createUnionVoidCase('None'),
        ];
        $union = $this->createUnion('Option', $cases);
        $entries = [$this->createUnionEntry($union)];
        $spec = new ContractSpec($entries);

        $udtType = new XdrSCSpecTypeUDT('Option');
        $typeDef = new XdrSCSpecTypeDef(XdrSCSpecType::UDT());
        $typeDef->udt = $udtType;

        $nativeUnion = new NativeUnionVal('Invalid');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('no such enum entry: Invalid in Option');

        $spec->nativeToXdrSCVal($nativeUnion, $typeDef);
    }

    public function testNativeToXdrSCValThrowsForNonNativeUnionValType(): void
    {
        $cases = [
            $this->createUnionVoidCase('None'),
        ];
        $union = $this->createUnion('Option', $cases);
        $entries = [$this->createUnionEntry($union)];
        $spec = new ContractSpec($entries);

        $udtType = new XdrSCSpecTypeUDT('Option');
        $typeDef = new XdrSCSpecTypeDef(XdrSCSpecType::UDT());
        $typeDef->udt = $udtType;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('val must be of type NativeUnionVal');

        $spec->nativeToXdrSCVal('invalid', $typeDef);
    }

    public function testNativeToXdrSCValAcceptsXdrSCValDirectly(): void
    {
        $spec = new ContractSpec([]);
        $typeDef = new XdrSCSpecTypeDef(XdrSCSpecType::U32());

        $xdrVal = XdrSCVal::forU32(42);
        $result = $spec->nativeToXdrSCVal($xdrVal, $typeDef);

        $this->assertSame($xdrVal, $result);
    }

    /**
     * Entry kinds in spec order that all carry the name "transfer", the value to convert,
     * and the expected XDR: the map {value: 1}, the void case A, and the enum case 1.
     *
     * @return array<string, array{array<string>, mixed, string}>
     */
    public static function udtSharingItsNameCases(): array
    {
        $struct = ['value' => 1];
        $structXdr = 'AAAAEQAAAAEAAAABAAAADwAAAAV2YWx1ZQAAAAAAAAMAAAAB';
        $union = new NativeUnionVal('A');
        $unionXdr = 'AAAAEAAAAAEAAAABAAAADwAAAAFBAAAA';
        $enumXdr = 'AAAAAwAAAAE=';
        return [
            'function before struct' => [['function', 'struct'], $struct, $structXdr],
            'function after struct' => [['struct', 'function'], $struct, $structXdr],
            'function before union' => [['function', 'union'], $union, $unionXdr],
            'function after union' => [['union', 'function'], $union, $unionXdr],
            'function before enum' => [['function', 'enum'], 1, $enumXdr],
            'function after enum' => [['enum', 'function'], 1, $enumXdr],
            'error enum before enum' => [['errorEnum', 'enum'], 1, $enumXdr],
            'event before struct' => [['event', 'struct'], $struct, $structXdr],
        ];
    }

    /** @return array<string, array{array<string>, mixed, string}> */
    public static function functionSharingItsNameCases(): array
    {
        return array_filter(self::udtSharingItsNameCases(), fn (array $case) => in_array('function', $case[0], true));
    }

    /**
     * @dataProvider udtSharingItsNameCases
     * @param array<string> $kinds
     */
    public function testNativeToXdrSCValConvertsAUdtThatSharesItsName(array $kinds, mixed $value, string $expectedXdr): void
    {
        $spec = new ContractSpec(array_map(fn (string $kind) => $this->transferEntry($kind), $kinds));

        $this->assertSame($expectedXdr, $spec->nativeToXdrSCVal($value, $this->transferType())->toBase64Xdr());
    }

    /**
     * @dataProvider functionSharingItsNameCases
     * @param array<string> $kinds
     */
    public function testFuncArgsToXdrSCValuesConvertsAnArgumentWhoseTypeSharesTheFunctionName(
        array $kinds,
        mixed $value,
        string $expectedXdr,
    ): void {
        $spec = new ContractSpec(array_map(fn (string $kind) => $this->transferEntry($kind), $kinds));

        $result = $spec->funcArgsToXdrSCValues('transfer', ['arg' => $value]);

        $this->assertSame([$expectedXdr], array_map(fn (XdrSCVal $val) => $val->toBase64Xdr(), $result));
    }

    public function testUdtConversionReportsATypeNameOnlyAFunctionCarries(): void
    {
        $spec = new ContractSpec([$this->transferEntry('function')]);

        $this->assertConversionError('failed to parse udt transfer',
            fn () => $spec->nativeToXdrSCVal(['value' => 1], $this->transferType()));
        $this->assertConversionError('failed to parse udt transfer',
            fn () => $spec->funcArgsToXdrSCValues('transfer', ['arg' => ['value' => 1]]));
    }

    public function testUdtConversionReportsATypeNameNoEntryCarries(): void
    {
        $pay = $this->createFunction('pay', [new XdrSCSpecFunctionInputV0('', 'arg', $this->transferType())],
            new XdrSCSpecTypeDef(XdrSCSpecType::VOID()));
        $other = $this->createStruct('Other', [
            new XdrSCSpecUDTStructFieldV0('', 'value', new XdrSCSpecTypeDef(XdrSCSpecType::U32())),
        ]);
        $spec = new ContractSpec([$this->createFunctionEntry($pay), $this->createStructEntry($other)]);

        $this->assertConversionError('entry not found for transfer',
            fn () => $spec->nativeToXdrSCVal(['value' => 1], $this->transferType()));
        $this->assertConversionError('entry not found for transfer',
            fn () => $spec->funcArgsToXdrSCValues('pay', ['arg' => ['value' => 1]]));
    }

    private function transferType(): XdrSCSpecTypeDef
    {
        return XdrSCSpecTypeDef::forUDT(new XdrSCSpecTypeUDT('transfer'));
    }

    /**
     * A spec entry of the given kind named "transfer"; the function takes an argument "arg"
     * of the user-defined type "transfer".
     */
    private function transferEntry(string $kind): XdrSCSpecEntry
    {
        return match ($kind) {
            'function' => $this->createFunctionEntry($this->createFunction('transfer',
                [new XdrSCSpecFunctionInputV0('', 'arg', $this->transferType())], $this->transferType())),
            'struct' => $this->createStructEntry($this->createStruct('transfer', [
                new XdrSCSpecUDTStructFieldV0('', 'value', new XdrSCSpecTypeDef(XdrSCSpecType::U32())),
            ])),
            'union' => $this->createUnionEntry($this->createUnion('transfer', [$this->createUnionVoidCase('A')])),
            'enum' => $this->createEnumEntry($this->createEnum('transfer', [new XdrSCSpecUDTEnumCaseV0('', 'A', 1)])),
            'errorEnum' => $this->createErrorEnumEntry($this->createErrorEnum('transfer', [
                new XdrSCSpecUDTErrorEnumCaseV0('', 'A', 2),
            ])),
            'event' => $this->createEventEntry($this->createEvent('transfer', [])),
        };
    }

    private function assertConversionError(string $message, callable $conversion): void
    {
        try {
            $conversion();
        } catch (InvalidArgumentException $e) {
            $this->assertSame($message, $e->getMessage());
            return;
        }
        $this->fail("Expected InvalidArgumentException '$message'");
    }

    private function createFunction(string $name, array $inputs, XdrSCSpecTypeDef $output): XdrSCSpecFunctionV0
    {
        return new XdrSCSpecFunctionV0('', $name, $inputs, [$output]);
    }

    private function createStruct(string $name, array $fields): XdrSCSpecUDTStructV0
    {
        return new XdrSCSpecUDTStructV0('', '', $name, $fields);
    }

    private function createUnion(string $name, array $cases): XdrSCSpecUDTUnionV0
    {
        return new XdrSCSpecUDTUnionV0('', '', $name, $cases);
    }

    private function createEnum(string $name, array $cases): XdrSCSpecUDTEnumV0
    {
        return new XdrSCSpecUDTEnumV0('', '', $name, $cases);
    }

    private function createErrorEnum(string $name, array $cases): XdrSCSpecUDTErrorEnumV0
    {
        return new XdrSCSpecUDTErrorEnumV0('', '', $name, $cases);
    }

    private function createEvent(string $name, array $params): XdrSCSpecEventV0
    {
        return new XdrSCSpecEventV0('', '', $name, [], $params, new XdrSCSpecEventDataFormat(0));
    }

    private function createFunctionEntry(XdrSCSpecFunctionV0 $func): XdrSCSpecEntry
    {
        $entry = new XdrSCSpecEntry(new XdrSCSpecEntryKind(XdrSCSpecEntryKind::SC_SPEC_ENTRY_FUNCTION_V0));
        $entry->functionV0 = $func;
        return $entry;
    }

    private function createStructEntry(XdrSCSpecUDTStructV0 $struct): XdrSCSpecEntry
    {
        $entry = new XdrSCSpecEntry(new XdrSCSpecEntryKind(XdrSCSpecEntryKind::SC_SPEC_ENTRY_UDT_STRUCT_V0));
        $entry->udtStructV0 = $struct;
        return $entry;
    }

    private function createUnionEntry(XdrSCSpecUDTUnionV0 $union): XdrSCSpecEntry
    {
        $entry = new XdrSCSpecEntry(new XdrSCSpecEntryKind(XdrSCSpecEntryKind::SC_SPEC_ENTRY_UDT_UNION_V0));
        $entry->udtUnionV0 = $union;
        return $entry;
    }

    private function createEnumEntry(XdrSCSpecUDTEnumV0 $enum): XdrSCSpecEntry
    {
        $entry = new XdrSCSpecEntry(new XdrSCSpecEntryKind(XdrSCSpecEntryKind::SC_SPEC_ENTRY_UDT_ENUM_V0));
        $entry->udtEnumV0 = $enum;
        return $entry;
    }

    private function createErrorEnumEntry(XdrSCSpecUDTErrorEnumV0 $errorEnum): XdrSCSpecEntry
    {
        $entry = new XdrSCSpecEntry(new XdrSCSpecEntryKind(XdrSCSpecEntryKind::SC_SPEC_ENTRY_UDT_ERROR_ENUM_V0));
        $entry->udtErrorEnumV0 = $errorEnum;
        return $entry;
    }

    private function createEventEntry(XdrSCSpecEventV0 $event): XdrSCSpecEntry
    {
        $entry = new XdrSCSpecEntry(new XdrSCSpecEntryKind(XdrSCSpecEntryKind::SC_SPEC_ENTRY_EVENT_V0));
        $entry->eventV0 = $event;
        return $entry;
    }

    private function createUnionVoidCase(string $name): XdrSCSpecUDTUnionCaseV0
    {
        return XdrSCSpecUDTUnionCaseV0::forVoidCase(new XdrSCSpecUDTUnionCaseVoidV0('', $name));
    }

    private function createUnionTupleCase(string $name, array $types): XdrSCSpecUDTUnionCaseV0
    {
        return XdrSCSpecUDTUnionCaseV0::forTupleCase(new XdrSCSpecUDTUnionCaseTupleV0('', $name, $types));
    }
}
