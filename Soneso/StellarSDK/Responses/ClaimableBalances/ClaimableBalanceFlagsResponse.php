<?php declare(strict_types=1);

// Copyright 2026 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDK\Responses\ClaimableBalances;

/**
 * Flags Horizon sends with a claimable balance
 *
 * @see ClaimableBalanceResponse
 */
class ClaimableBalanceFlagsResponse
{
    private ?bool $clawbackEnabled = null;

    /**
     * Gets the clawback flag Horizon includes for every claimable balance
     *
     * @return bool|null Whether clawback is enabled, or null when absent
     */
    public function isClawbackEnabled(): ?bool
    {
        return $this->clawbackEnabled;
    }

    /**
     * Loads the response fields from Horizon JSON
     *
     * @param array<string, mixed> $json The response object
     * @return void
     */
    protected function loadFromJson(array $json): void
    {
        if (isset($json['clawback_enabled'])) $this->clawbackEnabled = $json['clawback_enabled'];
    }

    /**
     * Creates the flags from Horizon JSON
     *
     * @param array<string, mixed> $json The flags object
     * @return ClaimableBalanceFlagsResponse The parsed flags
     */
    public static function fromJson(array $json): ClaimableBalanceFlagsResponse
    {
        $result = new ClaimableBalanceFlagsResponse();
        $result->loadFromJson($json);
        return $result;
    }
}
