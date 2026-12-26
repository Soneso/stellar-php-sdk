<?php declare(strict_types=1);

// Copyright 2022 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDK\SEP\TransferServerService;

/**
 * Corrected values for a transaction that waits with the status `pending_transaction_info_update`.
 *
 * TransferServerService::patchTransaction() describes when to send them.
 *
 * @package Soneso\StellarSDK\SEP\TransferServerService
 * @see https://github.com/stellar/stellar-protocol/blob/master/ecosystem/sep-0006.md SEP-06 Specification
 * @see https://github.com/stellar/stellar-protocol/blob/master/ecosystem/sep-0006.md#pending-transaction-info-update
 * @see TransferServerService::patchTransaction()
 * @see AnchorTransaction
 */
class PatchTransactionRequest
{

    /**
     * @param string $id Id of the transaction
     * @param array<string, mixed> $fields Only the values, by the names in `required_info_updates`, for example
     * `['dest' => '12345678901234']`. The SDK sends them in the object `transaction`.
     * @param string|null $jwt jwt token previously received from the anchor via the SEP-10 authentication flow
     */
    public function __construct(
        public string $id,
        public array $fields,
        public ?string $jwt,
    ) {
    }

}