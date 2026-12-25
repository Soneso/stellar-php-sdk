<?php declare(strict_types=1);

// Copyright 2026 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDKTests\Unit\Core;

use Exception;
use phpseclib3\Math\BigInteger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Soneso\StellarSDK\AbstractOperation;
use Soneso\StellarSDK\Asset;
use Soneso\StellarSDK\AssetTypeCreditAlphanum4;
use Soneso\StellarSDK\AssetTypeCreditAlphanum12;
use Soneso\StellarSDK\AssetTypeNative;
use Soneso\StellarSDK\AssetTypePoolShare;
use Soneso\StellarSDK\ChangeTrustOperation;
use Soneso\StellarSDK\Crypto\StrKey;
use Soneso\StellarSDK\LiquidityPoolDepositOperation;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\Price;
use Soneso\StellarSDK\Xdr\XdrAsset;
use Soneso\StellarSDK\Xdr\XdrAssetType;
use Soneso\StellarSDK\Xdr\XdrBuffer;
use Soneso\StellarSDK\Xdr\XdrChangeTrustAsset;
use Soneso\StellarSDK\Xdr\XdrChangeTrustOperation;
use Soneso\StellarSDK\Xdr\XdrLiquidityPoolParameters;
use Soneso\StellarSDK\Xdr\XdrOperation;
use Soneso\StellarSDK\Xdr\XdrTrustlineAsset;
use function PHPUnit\Framework\assertEquals;
use function PHPUnit\Framework\assertNotNull;
use function PHPUnit\Framework\assertNull;
use function PHPUnit\Framework\assertTrue;
use function PHPUnit\Framework\assertFalse;

class AssetTest extends TestCase
{
    private string $issuerAccountId = "GAKL4XMWLXQKYNYR6ZDVLZT5FXQK3PKC4GZW7OKJX4KQLJKRWBWDXNYK";

    public function setUp(): void
    {
        error_reporting(E_ALL);
    }

    private const POOL_X = 'GBUACAQDAQCQMBYIBEFAWDANBYHRAEISCMKBKFQXDAMRUGY4DUPB6CLH';
    private const POOL_Y = 'GB2ACAQDAQCQMBYIBEFAWDANBYHRAEISCMKBKFQXDAMRUGY4DUPB7BZ4';
    private const ARST_ISSUER = 'GB7TAYRUZGE6TVT7NHP5SMIZRNQA6PLM423EYISAOAP3MKYIQMVYP2JO';
    private const USD_ISSUER = 'GCEZWKCA5VLDNRLN3RPRJMRZOX3Z6G5CHCGSNFHEYVXM3XOJMDS674JZ';
    private const ARST_USD_POOL_ID = 'dd7b1ab831c273310ddbec6f97870aa83c2fbd78ce22aded37ecbf4f3380fac7';
    private const POOL_PARAMETERS = 'AAAAAAAAAAFVU0RDAAAAAGgBAgMEBQYHCAkKCwwNDg8QERITFBUWFxgZGhscHR4fAAAAAVVTREMAAAAAdAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8AAAAe';

    public function testPoolIssuerByteOrderAndId(): void
    {
        $x = Asset::createNonNativeAsset('USDC', self::POOL_X);
        $y = Asset::createNonNativeAsset('USDC', self::POOL_Y);
        $pool = new AssetTypePoolShare($x, $y);
        $this->assertSame(self::POOL_PARAMETERS, $pool->toXdrChangeTrustAsset()->liquidityPool->toBase64Xdr());
        $poolId = $pool->getPoolId();
        $this->assertSame('2c325546b1bf03f8d1b9c0b74974cdef7609c60202d72a30e34f393ccf5eed1c', $poolId);
        $this->assertSame('LAWDEVKGWG7QH6GRXHALOSLUZXXXMCOGAIBNOKRQ4NHTSPGPL3WRYKDA', StrKey::encodeLiquidityPoolIdHex($poolId));
    }

    public static function poolIdVectorsProvider(): array
    {
        $issuer1 = StrKey::encodeAccountId(hex2bin('0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef'));
        $issuer2 = StrKey::encodeAccountId(hex2bin('abcdef0123456789abcdef0123456789abcdef0123456789abcdef0123456789'));
        return [
            'arst_usd' => [Asset::createNonNativeAsset('ARST', self::ARST_ISSUER), Asset::createNonNativeAsset('USD', self::USD_ISSUER), self::ARST_USD_POOL_ID],
            'native_alphanum4_short' => [Asset::native(), Asset::createNonNativeAsset('AbC', $issuer1), 'c17f36fbd210e43dca1cda8edc5b6c0f825fcb72b39f0392fd6309844d77ff7d'],
            'native_alphanum4_full' => [Asset::native(), Asset::createNonNativeAsset('AbCd', $issuer1), '80e0c5dc79ed76bb7e63681f6456136762f0d01ede94bb379dbc793e66db35e6'],
            'native_alphanum12_short' => [Asset::native(), Asset::createNonNativeAsset('AbCdEfGhIjK', $issuer1), 'd2306c6e8532f99418e9d38520865e1c1059cddb6793da3cc634224f2ffb5bd4'],
            'native_alphanum12_full' => [Asset::native(), Asset::createNonNativeAsset('AbCdEfGhIjKl', $issuer1), '807e9e66653b5fda4dd4e672ff64a929fc5fdafe152eeadc07bb460c4849d711'],
            'alphanum4_same_code_different_issuer' => [Asset::createNonNativeAsset('aBc', $issuer1), Asset::createNonNativeAsset('aBc', $issuer2), '5d7188454299529856586e81ea385d2c131c6afdd9d58c82e9aa558c16522fea'],
            'alphanum12_same_code_different_issuer' => [Asset::createNonNativeAsset('aBcDeFgHiJkL', $issuer1), Asset::createNonNativeAsset('aBcDeFgHiJkL', $issuer2), '93fa82ecaabe987461d1e3c8e0fd6510558b86ac82a41f7c70b112281be90c71'],
            'alphanum4_alphanum12' => [Asset::createNonNativeAsset('aBc', $issuer1), Asset::createNonNativeAsset('aBcDeFgHiJk', $issuer2), 'c0d4c87bbaade53764b904fde2901a0353af437e9d3a976f1252670b85a36895'],
            'raw_issuer_key_order' => [Asset::createNonNativeAsset('USD', 'GDRQL6EF772CANMYX55HXMU463OLAX46ZRCPCWS4KVL66ZS4BYA7OYDL'), Asset::createNonNativeAsset('USD', 'GD32JQHFWLIROCNQ564GLCB2M7T4GMQAP5UKHMVT64OQISWL2LHYK2HO'), 'c2a730127d006897b021d6fcb279da68b4f65f9b6a408c74eb2cdd85ea862d5e'],
        ];
    }

    #[DataProvider('poolIdVectorsProvider')]
    public function testGetPoolIdReferenceVectors(Asset $assetA, Asset $assetB, string $expectedId): void
    {
        $pool = new AssetTypePoolShare($assetA, $assetB);
        $this->assertSame($expectedId, $pool->getPoolId());
    }

    public function testPoolIdInDepositOperationRoundTrip(): void
    {
        $pool = new AssetTypePoolShare(
            Asset::createNonNativeAsset('ARST', self::ARST_ISSUER),
            Asset::createNonNativeAsset('USD', self::USD_ISSUER),
        );
        $poolId = $pool->getPoolId();
        $op = new LiquidityPoolDepositOperation($poolId, '100', '200', new Price(1, 2), new Price(2, 1));
        $decoded = AbstractOperation::fromXdr(XdrOperation::fromBase64Xdr($op->toXdr()->toBase64Xdr()));
        $this->assertInstanceOf(LiquidityPoolDepositOperation::class, $decoded);
        $this->assertSame($poolId, $decoded->getLiqudityPoolId());
    }

    public static function identicalCreditAssetsProvider(): array
    {
        return [
            'alphanum4' => [Asset::createNonNativeAsset('USD', self::ARST_ISSUER)],
            'alphanum12' => [Asset::createNonNativeAsset('TESTASSET', self::ARST_ISSUER)],
        ];
    }

    #[DataProvider('identicalCreditAssetsProvider')]
    public function testPoolIdenticalCreditAssetsAcceptedByConstructorAndXdr(Asset $asset): void
    {
        $pool = new AssetTypePoolShare($asset, clone $asset);
        $decoded = Asset::fromXdrChangeTrustAsset($pool->toXdrChangeTrustAsset());
        $this->assertInstanceOf(AssetTypePoolShare::class, $decoded);
        $this->assertSame(Asset::canonicalForm($asset), Asset::canonicalForm($decoded->getAssetA()));
        $this->assertSame(Asset::canonicalForm($asset), Asset::canonicalForm($decoded->getAssetB()));
    }

    #[DataProvider('identicalCreditAssetsProvider')]
    public function testGetPoolIdRejectsIdenticalCreditAssets(Asset $asset): void
    {
        $pool = new AssetTypePoolShare($asset, clone $asset);
        $decoded = Asset::fromXdrChangeTrustAsset($pool->toXdrChangeTrustAsset());
        $this->assertInstanceOf(AssetTypePoolShare::class, $decoded);
        $fromJson = new AssetTypePoolShare($asset, Asset::fromXdr(XdrAsset::fromJson($asset->toXdr()->toJson())));
        foreach ([$pool, $decoded, $fromJson] as $candidate) {
            $caught = null;
            try {
                $candidate->getPoolId();
            } catch (RuntimeException $e) {
                $caught = $e;
            }
            $this->assertNotNull($caught, 'Expected RuntimeException for identical assets');
            $this->assertStringContainsString(
                Asset::canonicalForm($candidate->getAssetA()) . ' and ' . Asset::canonicalForm($candidate->getAssetB()),
                $caught->getMessage(),
            );
            $this->assertStringContainsString(
                'must be distinct and sorted by type, code bytes, then raw issuer public key bytes.',
                $caught->getMessage(),
            );
        }
    }

    public function testGetPoolIdThrowsAfterReserveMutationBreaksOrder(): void
    {
        $assetA = Asset::createNonNativeAsset('ARST', self::ARST_ISSUER);
        $assetB = Asset::createNonNativeAsset('USD', self::USD_ISSUER);
        $pool = new AssetTypePoolShare($assetA, $assetB);
        $this->assertSame(self::ARST_USD_POOL_ID, $pool->getPoolId());

        $assetA->setCode('ZZZ');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'Pool assets ZZZ:' . self::ARST_ISSUER . ' and USD:' . self::USD_ISSUER
            . ' must be distinct and sorted by type, code bytes, then raw issuer public key bytes.'
        );
        $pool->getPoolId();
    }

    public function testGetPoolIdThrowsAfterIssuerMutationReversesOrderWithXdrJsonAsset(): void
    {
        $assetA = Asset::createNonNativeAsset('USD', StrKey::encodeAccountId(str_repeat("\x00", 32)));
        $assetB = Asset::fromXdr(XdrAsset::fromJson(Asset::createNonNativeAsset('USD', self::POOL_X)->toXdr()->toJson()));
        $pool = new AssetTypePoolShare($assetA, $assetB);
        $this->assertSame(
            (new AssetTypePoolShare($assetA, Asset::createNonNativeAsset('USD', self::POOL_X)))->getPoolId(),
            $pool->getPoolId(),
        );

        $assetA->setIssuer(self::POOL_Y);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'Pool assets USD:' . self::POOL_Y . ' and ' . Asset::canonicalForm($assetB)
            . ' must be distinct and sorted by type, code bytes, then raw issuer public key bytes.'
        );
        $pool->getPoolId();
    }

    public function testPoolRejectsTextOrderedIssuers(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('USDC:' . self::POOL_Y . ' and USDC:' . self::POOL_X);
        new AssetTypePoolShare(Asset::createNonNativeAsset('USDC', self::POOL_Y), Asset::createNonNativeAsset('USDC', self::POOL_X));
    }

    public function testPoolChangeTrustRoundTrip(): void
    {
        $parameters = XdrLiquidityPoolParameters::fromBase64Xdr(self::POOL_PARAMETERS);
        $asset = new XdrChangeTrustAsset(XdrAssetType::ASSET_TYPE_POOL_SHARE());
        $asset->liquidityPool = $parameters;
        $wire = (new XdrChangeTrustOperation($asset, new BigInteger(10000000)))->encode();
        $decoded = XdrChangeTrustOperation::decode(new XdrBuffer($wire));
        $op = ChangeTrustOperation::fromXdrOperation($decoded);
        $this->assertSame($wire, $op->toOperationBody()->changeTrustOp->encode());
    }

    public function testNativeAsset()
    {
        $asset = Asset::native();
        assertEquals(Asset::TYPE_NATIVE, $asset->getType());
        assertEquals(AssetTypeNative::class, get_class($asset));
    }

    public function testCreateNonNativeAssetAlphaNum4()
    {
        $asset = Asset::createNonNativeAsset("USD", $this->issuerAccountId);

        assertEquals(AssetTypeCreditAlphanum4::class, get_class($asset));
        assertEquals("USD", $asset->getCode());
        assertEquals($this->issuerAccountId, $asset->getIssuer());
        assertEquals(Asset::TYPE_CREDIT_ALPHANUM_4, $asset->getType());
    }

    public function testCreateNonNativeAssetAlphaNum12()
    {
        $asset = Asset::createNonNativeAsset("LONGCODE", $this->issuerAccountId);

        assertEquals(AssetTypeCreditAlphanum12::class, get_class($asset));
        assertEquals("LONGCODE", $asset->getCode());
        assertEquals($this->issuerAccountId, $asset->getIssuer());
        assertEquals(Asset::TYPE_CREDIT_ALPHANUM_12, $asset->getType());
    }

    public function testCreateNonNativeAssetMaxLength4()
    {
        $asset = Asset::createNonNativeAsset("ABCD", $this->issuerAccountId);
        assertEquals(AssetTypeCreditAlphanum4::class, get_class($asset));
    }

    public function testCreateNonNativeAssetMinLength12()
    {
        $asset = Asset::createNonNativeAsset("ABCDE", $this->issuerAccountId);
        assertEquals(AssetTypeCreditAlphanum12::class, get_class($asset));
    }

    public function testCreateNonNativeAssetMaxLength12()
    {
        $asset = Asset::createNonNativeAsset("ABCDEFGHIJKL", $this->issuerAccountId);
        assertEquals(AssetTypeCreditAlphanum12::class, get_class($asset));
        assertEquals("ABCDEFGHIJKL", $asset->getCode());
    }

    public function testCreateNonNativeAssetInvalidCodeTooShort()
    {
        $this->expectException(RuntimeException::class);
        Asset::createNonNativeAsset("", $this->issuerAccountId);
    }

    public function testCreateNonNativeAssetInvalidCodeTooLong()
    {
        $this->expectException(RuntimeException::class);
        Asset::createNonNativeAsset("ABCDEFGHIJKLM", $this->issuerAccountId);
    }

    public function testCreateAssetWithType()
    {
        $asset = Asset::create(Asset::TYPE_NATIVE);
        assertEquals(AssetTypeNative::class, get_class($asset));

        $asset = Asset::create(Asset::TYPE_CREDIT_ALPHANUM_4, "USD", $this->issuerAccountId);
        assertEquals(AssetTypeCreditAlphanum4::class, get_class($asset));
        assertEquals("USD", $asset->getCode());

        $asset = Asset::create(Asset::TYPE_CREDIT_ALPHANUM_12, "TESTCOIN", $this->issuerAccountId);
        assertEquals(AssetTypeCreditAlphanum12::class, get_class($asset));
        assertEquals("TESTCOIN", $asset->getCode());
    }

    public function testCreateAssetMissingCode()
    {
        $this->expectException(RuntimeException::class);
        Asset::create(Asset::TYPE_CREDIT_ALPHANUM_4, null, $this->issuerAccountId);
    }

    public function testCreateAssetMissingIssuer()
    {
        $this->expectException(RuntimeException::class);
        Asset::create(Asset::TYPE_CREDIT_ALPHANUM_4, "USD", null);
    }

    public function testCreateAssetUnsupportedType()
    {
        $this->expectException(RuntimeException::class);
        Asset::create("unsupported_type");
    }

    public function testCanonicalFormNative()
    {
        $asset = Asset::native();
        $canonical = Asset::canonicalForm($asset);
        assertEquals("native", $canonical);
    }

    public function testCanonicalFormCreditAsset()
    {
        $asset = Asset::createNonNativeAsset("USD", $this->issuerAccountId);
        $canonical = Asset::canonicalForm($asset);
        assertEquals("USD:" . $this->issuerAccountId, $canonical);
    }

    public function testCreateFromCanonicalFormNative()
    {
        $asset = Asset::createFromCanonicalForm("native");
        assertNotNull($asset);
        assertEquals(AssetTypeNative::class, get_class($asset));

        $asset = Asset::createFromCanonicalForm("XLM");
        assertNotNull($asset);
        assertEquals(AssetTypeNative::class, get_class($asset));
    }

    public function testCreateFromCanonicalFormAlphaNum4()
    {
        $canonical = "USD:" . $this->issuerAccountId;
        $asset = Asset::createFromCanonicalForm($canonical);

        assertNotNull($asset);
        assertEquals(AssetTypeCreditAlphanum4::class, get_class($asset));
        assertEquals("USD", $asset->getCode());
        assertEquals($this->issuerAccountId, $asset->getIssuer());
    }

    public function testCreateFromCanonicalFormAlphaNum12()
    {
        $canonical = "TESTCOIN:" . $this->issuerAccountId;
        $asset = Asset::createFromCanonicalForm($canonical);

        assertNotNull($asset);
        assertEquals(AssetTypeCreditAlphanum12::class, get_class($asset));
        assertEquals("TESTCOIN", $asset->getCode());
        assertEquals($this->issuerAccountId, $asset->getIssuer());
    }

    public function testCreateFromCanonicalFormInvalid()
    {
        $asset = Asset::createFromCanonicalForm("invalid");
        assertNull($asset);

        $asset = Asset::createFromCanonicalForm("USD:INVALID:EXTRA");
        assertNull($asset);

        $asset = Asset::createFromCanonicalForm("TOOLONGASSETCODE:" . $this->issuerAccountId);
        assertNull($asset);
    }

    public function testFromJson()
    {
        $json = [
            'asset_type' => Asset::TYPE_NATIVE
        ];
        $asset = Asset::fromJson($json);
        assertEquals(AssetTypeNative::class, get_class($asset));

        $json = [
            'asset_type' => Asset::TYPE_CREDIT_ALPHANUM_4,
            'asset_code' => 'USD',
            'asset_issuer' => $this->issuerAccountId
        ];
        $asset = Asset::fromJson($json);
        assertEquals(AssetTypeCreditAlphanum4::class, get_class($asset));
        assertEquals("USD", $asset->getCode());
        assertEquals($this->issuerAccountId, $asset->getIssuer());
    }

    public function testToXdr()
    {
        $asset = Asset::native();
        $xdr = $asset->toXdr();
        assertNotNull($xdr);

        $asset = Asset::createNonNativeAsset("USD", $this->issuerAccountId);
        $xdr = $asset->toXdr();
        assertNotNull($xdr);
        assertEquals("USD", $xdr->getAlphaNum4()->getAssetCode());
    }

    public function testFromXdrNative()
    {
        $asset = Asset::native();
        $xdr = $asset->toXdr();
        $parsed = Asset::fromXdr($xdr);

        assertEquals(AssetTypeNative::class, get_class($parsed));
    }

    public function testFromXdrAlphaNum4()
    {
        $asset = Asset::createNonNativeAsset("USD", $this->issuerAccountId);
        $xdr = $asset->toXdr();
        $parsed = Asset::fromXdr($xdr);

        assertEquals(AssetTypeCreditAlphanum4::class, get_class($parsed));
        assertEquals("USD", $parsed->getCode());
        assertEquals($this->issuerAccountId, $parsed->getIssuer());
    }

    public function testFromXdrAlphaNum12()
    {
        $asset = Asset::createNonNativeAsset("TESTCOIN", $this->issuerAccountId);
        $xdr = $asset->toXdr();
        $parsed = Asset::fromXdr($xdr);

        assertEquals(AssetTypeCreditAlphanum12::class, get_class($parsed));
        assertEquals("TESTCOIN", $parsed->getCode());
        assertEquals($this->issuerAccountId, $parsed->getIssuer());
    }

    public function testToXdrChangeTrustAsset()
    {
        $asset = Asset::createNonNativeAsset("USD", $this->issuerAccountId);
        $xdr = $asset->toXdrChangeTrustAsset();
        assertNotNull($xdr);
    }

    public function testToXdrTrustlineAsset()
    {
        $asset = Asset::createNonNativeAsset("USD", $this->issuerAccountId);
        $xdr = $asset->toXdrTrustlineAsset();
        assertNotNull($xdr);
    }

    public function testEquals()
    {
        $asset1 = Asset::native();
        $asset2 = Asset::native();
        assertEquals($asset1->getType(), $asset2->getType());

        $asset3 = Asset::createNonNativeAsset("USD", $this->issuerAccountId);
        $asset4 = Asset::createNonNativeAsset("USD", $this->issuerAccountId);
        assertEquals($asset3->getCode(), $asset4->getCode());
        assertEquals($asset3->getIssuer(), $asset4->getIssuer());

        $asset5 = Asset::createNonNativeAsset("EUR", $this->issuerAccountId);
        assertTrue($asset3->getCode() !== $asset5->getCode());
    }

    public function testPoolShareTypeConstantMatchesHorizonValue()
    {
        // Horizon reports liquidity pool share balances with this asset type string.
        assertEquals("liquidity_pool_shares", Asset::TYPE_POOL_SHARE);
    }

    public function testPoolShareAssetTypeMatchesConstant()
    {
        $assetA = new AssetTypeNative();
        $assetB = Asset::createNonNativeAsset("USD", $this->issuerAccountId);
        $poolShare = new AssetTypePoolShare($assetA, $assetB);

        assertEquals(Asset::TYPE_POOL_SHARE, $poolShare->getType());
    }

    public function testCreateRejectsPoolShareTypeWithClearMessage()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('construct AssetTypePoolShare directly');
        Asset::create(Asset::TYPE_POOL_SHARE);
    }

    public function testGetContractIdVectors(): void
    {
        $this->assertSame('CDLZFC3SYJYDZT7K67VZ75HPJVIEUVNIXF47ZG2FB2RMQQVU2HHGCYSC',
            Asset::native()->getContractId(Network::testnet()));
        $this->assertSame('CAS3J7GYLGXMF6TDJBBYYSE3HQ6BBSMLNUQ34T6TZMYMW2EVH34XOWMA',
            Asset::native()->getContractId(Network::public()));
        $this->assertSame('CCW67TSZV3SSS2HXMBQ5JFGCKJNXKZM7UQUWUZPUTHXSTZLEO7SJMI75',
            Asset::createNonNativeAsset('USDC', 'GA5ZSEJYB37JRC5AVCIA5MOP4RHTM335X2KGX3IHOJAPP5RE34K4KZVN')
                ->getContractId(Network::public()));
        $this->assertSame('CBEFNXB7GMEO2PKBCOSKRUQBDWAH4PVA2RIREKPV335KM7MBK2HRLRGB',
            Asset::createNonNativeAsset('TESTASSET', 'GDUKMGUGDZQK6YHYA5Z6AY2G4XDSZPSZ3SW5UN3ARVMO6QSRDWP5YLEX')
                ->getContractId(Network::testnet()));
    }

    public function testGetContractIdDiffersPerNetwork(): void
    {
        $asset = Asset::createNonNativeAsset('USDC', 'GA5ZSEJYB37JRC5AVCIA5MOP4RHTM335X2KGX3IHOJAPP5RE34K4KZVN');
        $testnetId = $asset->getContractId(Network::testnet());
        $publicId = $asset->getContractId(Network::public());
        $this->assertTrue(StrKey::isValidContractId($testnetId));
        $this->assertNotSame($testnetId, $publicId);
    }

    public function testGetContractIdRejectsPoolShare(): void
    {
        $poolShare = new AssetTypePoolShare(Asset::createNonNativeAsset('USDC', self::POOL_X),
            Asset::createNonNativeAsset('USDC', self::POOL_Y));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/^' . preg_quote('A liquidity pool share has no Stellar Asset Contract; '
            . 'getContractId() takes the native asset or an issued asset', '/') . '\z/');
        $poolShare->getContractId(Network::testnet());
    }

    public static function assetCodeJsonProvider(): array
    {
        return [
            'USD' => ['USD'],
            'USDC' => ['USDC'],
            'BANANA' => ['BANANA'],
            '12-char' => ['ABCDEFGHIJKL'],
        ];
    }

    #[DataProvider('assetCodeJsonProvider')]
    public function testAssetFromXdrJsonMatchesBase64AndCreated(string $code): void
    {
        $created = Asset::createNonNativeAsset($code, self::POOL_X);
        $xdr = $created->toXdr();
        $base64 = $xdr->toBase64Xdr();

        $fromJsonXdr = XdrAsset::fromJson($xdr->toJson());
        $fromJson = Asset::fromXdr($fromJsonXdr);
        $fromBase64 = Asset::fromXdr(XdrAsset::fromBase64Xdr($base64));

        $this->assertInstanceOf($created::class, $fromJson);
        $this->assertSame($code, $fromJson->getCode());
        $this->assertSame($fromBase64->getCode(), $fromJson->getCode());
        $this->assertSame($created->getIssuer(), $fromJson->getIssuer());
        $this->assertSame($base64, $fromJsonXdr->toBase64Xdr());
    }

    public function testAssetFromJsonStripsEscapedTrailingNulls(): void
    {
        $json12 = '{"credit_alphanum12":{"asset_code":"ABCD\\\\0","issuer":"' . self::POOL_X . '"}}';
        $decoded12 = XdrAsset::fromJson($json12);
        $this->assertSame(XdrAssetType::ASSET_TYPE_CREDIT_ALPHANUM12, $decoded12->getType()->getValue());
        $this->assertSame('ABCD', $decoded12->getAlphaNum12()->getAssetCode());
        $this->assertSame($json12, $decoded12->toJson());

        $json4 = '{"credit_alphanum4":{"asset_code":"USD\\\\0","issuer":"' . self::POOL_X . '"}}';
        $decoded4 = Asset::fromXdr(XdrAsset::fromJson($json4));
        $this->assertInstanceOf(AssetTypeCreditAlphanum4::class, $decoded4);
        $this->assertSame('USD', $decoded4->getCode());
    }

    public function testChangeTrustAssetFromJsonStripsTrailingNulls(): void
    {
        $xdr = Asset::createNonNativeAsset('USD', self::POOL_X)->toXdrChangeTrustAsset();
        $fromJsonXdr = XdrChangeTrustAsset::fromJson($xdr->toJson());
        $asset = Asset::fromXdrChangeTrustAsset($fromJsonXdr);

        $this->assertInstanceOf(AssetTypeCreditAlphanum4::class, $asset);
        $this->assertSame('USD', $asset->getCode());
        $this->assertSame($xdr->toBase64Xdr(), $fromJsonXdr->toBase64Xdr());
    }

    public function testTrustlineAssetFromJsonStripsTrailingNulls(): void
    {
        $xdr = Asset::createNonNativeAsset('BANANA', self::POOL_X)->toXdrTrustlineAsset();
        $fromJsonXdr = XdrTrustlineAsset::fromJson($xdr->toJson());
        $asset = Asset::fromXdrTrustlineAsset($fromJsonXdr);

        $this->assertInstanceOf(AssetTypeCreditAlphanum12::class, $asset);
        $this->assertSame('BANANA', $asset->getCode());
        $this->assertSame($xdr->toBase64Xdr(), $fromJsonXdr->toBase64Xdr());
    }
}
