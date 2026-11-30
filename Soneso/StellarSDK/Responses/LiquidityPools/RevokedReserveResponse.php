<?php declare(strict_types=1);

// Copyright 2026 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDK\Responses\LiquidityPools;

/**
 * A revoked liquidity pool reserve with its resulting claimable balance
 *
 * @see \Soneso\StellarSDK\Responses\Effects\LiquidityPoolRevokedEffectResponse
 */
class RevokedReserveResponse extends ReserveResponse
{
    private ?string $claimableBalanceId = null;

    /**
     * Gets the claimable balance ID Horizon sends for each revoked reserve
     *
     * @return string|null The claimable balance ID, or null when absent
     */
    public function getClaimableBalanceId(): ?string
    {
        return $this->claimableBalanceId;
    }

    /**
     * @param array<string, mixed> $json The revoked reserve object
     * @return void
     */
    protected function loadFromJson(array $json): void
    {
        if (isset($json['claimable_balance_id'])) $this->claimableBalanceId = $json['claimable_balance_id'];
        parent::loadFromJson($json);
    }

    /**
     * Creates a revoked reserve from Horizon JSON
     *
     * @param array<string, mixed> $json The reserve object
     * @return RevokedReserveResponse The parsed reserve
     */
    public static function fromJson(array $json): RevokedReserveResponse
    {
        $result = new RevokedReserveResponse();
        $result->loadFromJson($json);
        return $result;
    }
}
