<?php declare(strict_types=1);

// Copyright 2026 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDK\SEP\Interactive;

/**
 * Fee charged by the anchor for a SEP-24 deposit or withdrawal.
 *
 * @see SEP24Transaction
 * @see https://github.com/stellar/stellar-protocol/blob/master/ecosystem/sep-0024.md#fee-details-object-schema
 */
class SEP24FeeDetails
{
    /**
     * @param string $total Total fee in units of the fee asset.
     * @param string $asset Fee asset in SEP-38 asset identification format.
     * @param array<SEP24FeeDetailsBreakdown>|null $breakdown Fee components that sum to the total, if supplied.
     */
    public function __construct(
        public string $total,
        public string $asset,
        public ?array $breakdown = null,
    ) {
    }

    /**
     * @param array<array-key, mixed> $json Decoded fee_details object. The Anchor Platform sends the
     *        breakdown as `details`.
     * @return SEP24FeeDetails The anchor's fee with amounts preserved as decimal strings.
     */
    public static function fromJson(array $json) : SEP24FeeDetails
    {
        $entries = $json['breakdown'] ?? $json['details'] ?? null;
        $breakdown = $entries !== null
            ? array_map(SEP24FeeDetailsBreakdown::fromJson(...), $entries)
            : null;

        return new SEP24FeeDetails($json['total'], $json['asset'], $breakdown);
    }
}
