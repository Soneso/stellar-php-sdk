<?php declare(strict_types=1);

// Copyright 2022 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDK\SEP\TransferServerService;

/**
 * Describes anchor support and parameters for a withdrawal asset.
 *
 * Contains information about whether withdrawals are enabled for an asset, authentication
 * requirements, fee structure, amount limits, and supported withdrawal types with their
 * respective field requirements.
 *
 * The types field defines different withdrawal methods (e.g., bank_account, cash, crypto)
 * and what fields are needed for each type. Returned as part of the info endpoint response.
 *
 * @package Soneso\StellarSDK\SEP\TransferServerService
 * @see https://github.com/stellar/stellar-protocol/blob/v4.3.0/ecosystem/sep-0006.md SEP-06 Specification
 * @see https://github.com/stellar/stellar-protocol/blob/v1.17.0/ecosystem/sep-0009.md SEP-9 v1.17.0 Financial Account Fields
 * @see InfoResponse
 * @see AnchorField
 */
class WithdrawAsset
{
    /**
     * @var bool $enabled true if SEP-6 withdrawal for this asset is supported
     */
    public bool $enabled;

    /**
     * @var bool|null $authenticationRequired Optional. true if client must be authenticated before accessing
     * the withdraw endpoint for this asset. false if not specified.
     */
    public ?bool $authenticationRequired = null;

    /**
     * @var float|null $feeFixed Optional fixed (flat) fee for withdraw, in units of the Stellar asset.
     * Null if there is no fee or the fee schedule is complex.
     */
    public ?float $feeFixed = null;

    /**
     * @var float|null $feePercent Optional percentage fee for withdraw, in percentage points of the
     * Stellar asset. Null if there is no fee or the fee schedule is complex.
     */
    public ?float $feePercent = null;

    /**
     * @var float|null $minAmount Optional minimum amount. No limit if not specified.
     */
    public ?float $minAmount = null;

    /**
     * @var float|null $maxAmount Optional maximum amount. No limit if not specified.
     */
    public ?float $maxAmount = null;

    /**
     * @var array<string>|null $fundingMethods The methods the anchor supports for this asset, such as SEPA or SWIFT.
     * A request sends one of them as funding_method. Null if the anchor does not send the list.
     */
    public ?array $fundingMethods = null;

    /**
     * A field with each type of withdrawal supported for that asset as a key.
     * Each type can specify a fields object explaining what fields
     * are needed and what they do. Anchors are encouraged to use SEP-9
     * financial account fields, but can also define custom fields if necessary.
     * If a fields object is not specified, the wallet should assume that no
     * extra fields are needed for that type of withdrawal. In the case that
     * the Anchor requires additional fields for a withdrawal, it should set the
     * transaction status to pending_customer_info_update. The wallet can query
     * the /transaction endpoint to get the fields needed to complete the
     * transaction in required_customer_info_updates and then use SEP-12 to
     * collect the information from the user.
     * SEP-6 deprecates it in favor of funding_methods (see $fundingMethods).
     * @var array<array-key, array<array-key, AnchorField>|null>|null
     */
    public ?array $types = null;

    /**
     * @param bool $enabled true if SEP-6 withdrawal for this asset is supported
     */
    public function __construct(bool $enabled)
    {
        $this->enabled = $enabled;
    }

    /**
     * Constructs a new instance of WithdrawAsset by using the given data.
     * @param array<array-key, mixed> $json the data to construct the object from.
     * @return WithdrawAsset the object containing the parsed data.
     */
    public static function fromJson(array $json) : WithdrawAsset
    {
        $enabled = false;
        if (isset($json['enabled'])) $enabled = $json['enabled'];

        $result = new WithdrawAsset($enabled);

        if (isset($json['authentication_required'])) $result->authenticationRequired = $json['authentication_required'];
        if (isset($json['fee_fixed'])) $result->feeFixed = $json['fee_fixed'];
        if (isset($json['fee_percent'])) $result->feePercent = $json['fee_percent'];
        if (isset($json['min_amount'])) $result->minAmount = $json['min_amount'];
        if (isset($json['max_amount'])) $result->maxAmount = $json['max_amount'];
        if (isset($json['funding_methods'])) $result->fundingMethods = $json['funding_methods'];
        if (isset($json['types'])) {
            $result->types = array();
            $typesFields = $json['types'];
            foreach(array_keys($typesFields) as $typeKey) {

                if (isset($typesFields[$typeKey]['fields'])) {
                    $fields = array();
                    foreach(array_keys($typesFields[$typeKey]['fields']) as $fieldKey) {
                        $value = AnchorField::fromJson($typesFields[$typeKey]['fields'][$fieldKey]);
                        $fields += [$fieldKey => $value];
                    }
                    $result->types += [$typeKey => $fields];
                } else {
                    $result->types += [$typeKey => null];
                }
            }
        }
        return $result;
    }
}