<?php declare(strict_types=1);

// Copyright 2021 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDK;

use Soneso\StellarSDK\Crypto\StrKey;
use Soneso\StellarSDK\Soroban\SecretSeedRedaction;
use Soneso\StellarSDK\Xdr\XdrAsset;
use Soneso\StellarSDK\Xdr\XdrAssetType;
use Soneso\StellarSDK\Xdr\XdrChangeTrustAsset;
use Soneso\StellarSDK\Xdr\XdrLiquidityPoolConstantProductParameters;
use Soneso\StellarSDK\Xdr\XdrLiquidityPoolParameters;
use Soneso\StellarSDK\Xdr\XdrLiquidityPoolType;

/**
 * Represents a liquidity pool share asset in the Stellar network.
 *
 * Liquidity pool shares are synthetic assets that represent participation in
 * a liquidity pool. They are automatically created when depositing assets into
 * a constant product liquidity pool and burned when withdrawing.
 *
 * The pool is defined by two reserve assets (assetA and assetB) which must be
 * provided in a specific canonical order: Native < AlphaNum4 < AlphaNum12,
 * then by code bytes lexicographically, then by raw issuer public key bytes.
 *
 * @package Soneso\StellarSDK
 * @see LiquidityPoolDepositOperation
 * @see LiquidityPoolWithdrawOperation
 * @link https://developers.stellar.org Stellar developer docs
 */
class AssetTypePoolShare extends Asset
{
    /**
     * The first reserve asset in the liquidity pool (in canonical order).
     *
     * @var Asset
     */
    private Asset $assetA;

    /**
     * The second reserve asset in the liquidity pool (in canonical order).
     *
     * @var Asset
     */
    private Asset $assetB;

    /**
     * Constructs a new liquidity pool share asset.
     *
     * Creates a pool share asset from two reserve assets. The assets must be
     * provided in canonical order and pass validation checks:
     * - Neither asset can be a pool share asset
     * - Both assets cannot be native XLM
     * - Assets must be ordered: Native < AlphaNum4 < AlphaNum12, then by code bytes, then by raw issuer public key bytes
     *
     * @param Asset $assetA The first reserve asset (in canonical order)
     * @param Asset $assetB The second reserve asset (in canonical order)
     *
     * @throws \RuntimeException If either asset is a pool share type
     * @throws \RuntimeException If both assets are native XLM
     * @throws \RuntimeException If assets are not in correct canonical order
     */
    public function __construct(Asset $assetA, Asset $assetB) {

        if (Asset::TYPE_POOL_SHARE == $assetA->getType() || Asset::TYPE_POOL_SHARE == $assetB->getType()) {
            throw new \RuntimeException("Asset can not be of type Asset::TYPE_POOL_SHARE");
        }
        if ($assetA->getType() == $assetB->getType() && Asset::TYPE_NATIVE == $assetA->getType()) {
            throw new \RuntimeException("Assets can not be both of type Asset::TYPE_NATIVE");
        }
        $types = [Asset::TYPE_NATIVE => 0, Asset::TYPE_CREDIT_ALPHANUM_4 => 1, Asset::TYPE_CREDIT_ALPHANUM_12 => 2];
        $order = $types[$assetA->getType()] <=> $types[$assetB->getType()];
        if ($order === 0 && $assetA instanceof AssetTypeCreditAlphanum && $assetB instanceof AssetTypeCreditAlphanum) {
            $order = strcmp($assetA->getCode(), $assetB->getCode()) ?: strcmp(
                StrKey::decodeAccountId($assetA->getIssuer()),
                StrKey::decodeAccountId($assetB->getIssuer()),
            );
        }
        if ($order > 0) {
            throw new \RuntimeException("Assets " . SecretSeedRedaction::redactSecretSeeds(Asset::canonicalForm($assetA))
                . " and " . SecretSeedRedaction::redactSecretSeeds(Asset::canonicalForm($assetB)) . " are in wrong order. " .
                "Sort by type, code bytes, then raw issuer public key bytes.");
        }

        $this->assetA = $assetA;
        $this->assetB = $assetB;
    }

    /**
     * Gets the first reserve asset in the liquidity pool.
     *
     * @return Asset The first asset (in canonical order)
     */
    public function getAssetA(): Asset
    {
        return $this->assetA;
    }

    /**
     * Gets the second reserve asset in the liquidity pool.
     *
     * @return Asset The second asset (in canonical order)
     */
    public function getAssetB(): Asset
    {
        return $this->assetB;
    }

    /**
     * Computes the lowercase hex SHA-256 liquidity pool ID from the XDR LiquidityPoolParameters.
     *
     * Checks asset order on every call because the reserve assets are mutable.
     *
     * @return string 64-character lowercase hex liquidity pool ID
     * @throws \RuntimeException If the reserve assets are identical or misordered
     */
    public function getPoolId(): string
    {
        // Encoded XDR bytes give the canonical order the network defines.
        if (strcmp($this->assetA->toXdr()->encode(), $this->assetB->toXdr()->encode()) >= 0) {
            throw new \RuntimeException("Pool assets " . SecretSeedRedaction::redactSecretSeeds(Asset::canonicalForm($this->assetA))
                . " and " . SecretSeedRedaction::redactSecretSeeds(Asset::canonicalForm($this->assetB))
                . " must be distinct and sorted by type, code bytes, then raw issuer public key bytes.");
        }
        return hash('sha256', $this->toXdrChangeTrustAsset()->getLiquidityPool()->encode());
    }

    /**
     * Gets the asset type identifier.
     *
     * @return string Always returns Asset::TYPE_POOL_SHARE for liquidity pool shares
     *
     * @inheritDoc
     */
    public function getType(): string
    {
        return Asset::TYPE_POOL_SHARE;
    }

    /**
     * Converts the liquidity pool share asset to XDR format.
     *
     * Creates an XDR representation of the pool share asset by encoding both
     * reserve assets and the constant product parameters. The resulting XDR
     * can be used in operations that work with liquidity pools.
     *
     * @return XdrAsset The XDR representation of this pool share asset
     * @throws \RuntimeException Always; pool shares cannot be represented as XdrAsset. Use toXdrChangeTrustAsset() instead.
     */
    public function toXdr(): XdrAsset
    {
        throw new \RuntimeException('Pool share assets cannot be represented as XdrAsset. Use toXdrChangeTrustAsset() instead.');
    }

    public function toXdrChangeTrustAsset(): XdrChangeTrustAsset
    {
        $lp = new XdrLiquidityPoolConstantProductParameters($this->assetA->toXdr(), $this->assetB->toXdr(), 30);
        $poolParameters = new XdrLiquidityPoolParameters(new XdrLiquidityPoolType(XdrLiquidityPoolType::LIQUIDITY_POOL_CONSTANT_PRODUCT));
        $poolParameters->constantProduct = $lp;
        $xdrAsset = new XdrChangeTrustAsset(new XdrAssetType(XdrAssetType::ASSET_TYPE_POOL_SHARE));
        $xdrAsset->setLiquidityPool($poolParameters);
        return $xdrAsset;
    }
}
