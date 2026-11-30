<?php  declare(strict_types=1);

// Copyright 2021 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDK\Responses\Transaction;

use Soneso\StellarSDK\Responses\Link\LinkResponse;

/**
 * Represents HAL-style hypermedia links for transaction resources
 *
 * This response provides navigational links to related resources for a transaction following
 * the HAL (Hypertext Application Language) specification. Links enable clients to discover
 * and traverse related resources without constructing URLs manually.
 *
 * Available links include:
 * - self: The transaction itself
 * - account: The source account that created the transaction
 * - ledger: The ledger that includes this transaction
 * - operations: Operations contained in this transaction
 * - effects: Effects produced by this transaction
 * - precedes: The next transaction in chronological order
 * - succeeds: The previous transaction in chronological order
 * - transaction: The transaction itself, identical to self for every transaction
 *
 * Only operations and effects are templated URLs, with pagination parameters.
 *
 * @package Soneso\StellarSDK\Responses\Transaction
 * @see TransactionResponse For the parent transaction response
 * @see LinkResponse For individual link details
 * @see https://developers.stellar.org Stellar developer docs HAL Response Format
 * @since 1.0.0
 */
class TransactionLinksResponse
{

    private ?LinkResponse $account = null;
    private ?LinkResponse $ledger = null;
    private ?LinkResponse $operations = null;
    private ?LinkResponse $self = null;
    private ?LinkResponse $effects = null;
    private ?LinkResponse $precedes = null;
    private ?LinkResponse $succeeds = null;
    private ?LinkResponse $transaction = null;

    /**
     * Gets the account link Horizon sends with transaction resources
     *
     * @return LinkResponse|null The value reported by Horizon, or null when absent
     */
    public function getAccount(): ?LinkResponse
    {
        return $this->account;
    }

    /**
     * Gets the ledger link Horizon sends with transaction resources
     *
     * @return LinkResponse|null The value reported by Horizon, or null when absent
     */
    public function getLedger(): ?LinkResponse
    {
        return $this->ledger;
    }

    /**
     * Gets the operations link Horizon sends with transaction resources
     *
     * @return LinkResponse|null The value reported by Horizon, or null when absent
     */
    public function getOperations(): ?LinkResponse
    {
        return $this->operations;
    }

    /**
     * Gets the self link Horizon sends with transaction resources
     *
     * @return LinkResponse|null The value reported by Horizon, or null when absent
     */
    public function getSelf(): ?LinkResponse
    {
        return $this->self;
    }

    /**
     * Gets the effects link Horizon sends with transaction resources
     *
     * @return LinkResponse|null The value reported by Horizon, or null when absent
     */
    public function getEffects(): ?LinkResponse
    {
        return $this->effects;
    }

    /**
     * Gets the precedes link Horizon sends with transaction resources
     *
     * @return LinkResponse|null The value reported by Horizon, or null when absent
     */
    public function getPrecedes(): ?LinkResponse
    {
        return $this->precedes;
    }

    /**
     * Gets the succeeds link Horizon sends with transaction resources
     *
     * @return LinkResponse|null The value reported by Horizon, or null when absent
     */
    public function getSucceeds(): ?LinkResponse
    {
        return $this->succeeds;
    }

    /**
     * Gets the transaction link Horizon sends with transaction resources
     *
     * @return LinkResponse|null The value reported by Horizon, or null when absent
     */
    public function getTransaction(): ?LinkResponse
    {
        return $this->transaction;
    }

    /**
     * Loads hypermedia links from JSON response
     *
     * @param array $json The JSON array containing HAL links data
     * @return void
     */
    protected function loadFromJson(array $json) : void {

        if (isset($json['account'])) $this->account = LinkResponse::fromJson($json['account']);
        if (isset($json['ledger'])) $this->ledger = LinkResponse::fromJson($json['ledger']);
        if (isset($json['operations'])) $this->operations = LinkResponse::fromJson($json['operations']);
        if (isset($json['self'])) $this->self = LinkResponse::fromJson($json['self']);
        if (isset($json['effects'])) $this->effects = LinkResponse::fromJson($json['effects']);
        if (isset($json['precedes'])) $this->precedes = LinkResponse::fromJson($json['precedes']);
        if (isset($json['succeeds'])) $this->succeeds = LinkResponse::fromJson($json['succeeds']);
        if (isset($json['transaction'])) $this->transaction = LinkResponse::fromJson($json['transaction']);
    }

    /**
     * Creates a TransactionLinksResponse instance from JSON data
     *
     * @param array $json The JSON array containing HAL links data from Horizon
     * @return TransactionLinksResponse The parsed transaction links response
     */
    public static function fromJson(array $json) : TransactionLinksResponse {
        $result = new TransactionLinksResponse();
        $result->loadFromJson($json);
        return $result;
    }
}