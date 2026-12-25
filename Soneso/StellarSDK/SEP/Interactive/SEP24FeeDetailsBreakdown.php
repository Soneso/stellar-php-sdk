<?php declare(strict_types=1);

// Copyright 2026 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDK\SEP\Interactive;

/**
 * One component of a SEP-24 transaction fee.
 *
 * @see SEP24FeeDetails
 * @see https://github.com/stellar/stellar-protocol/blob/master/ecosystem/sep-0024.md#fee-details-breakdown-object-schema
 */
class SEP24FeeDetailsBreakdown
{
    /**
     * @param string $name Name of the fee, such as an ACH fee.
     * @param string $amount Decimal amount in the asset specified by fee_details.
     * @param string|null $description Explanation supplied by the anchor.
     */
    public function __construct(
        public string $name,
        public string $amount,
        public ?string $description = null,
    ) {
    }

    /**
     * @param array<array-key, mixed> $json One entry from fee_details.breakdown.
     * @return SEP24FeeDetailsBreakdown The itemized charge.
     */
    public static function fromJson(array $json) : SEP24FeeDetailsBreakdown
    {
        return new SEP24FeeDetailsBreakdown($json['name'], $json['amount'], $json['description'] ?? null);
    }
}
