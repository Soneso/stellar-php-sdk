<?php declare(strict_types=1);

// Copyright 2026 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDK\Responses\Root;

use Soneso\StellarSDK\Responses\Link\LinkResponse;

/**
 * Links declared by Horizon's root resource
 *
 * @see RootResponse
 */
class RootLinksResponse
{
    private ?LinkResponse $account = null;
    private ?LinkResponse $accounts = null;
    private ?LinkResponse $accountTransactions = null;
    private ?LinkResponse $claimableBalances = null;
    private ?LinkResponse $assets = null;
    private ?LinkResponse $effects = null;
    private ?LinkResponse $feeStats = null;
    private ?LinkResponse $friendbot = null;
    private ?LinkResponse $ledger = null;
    private ?LinkResponse $ledgers = null;
    private ?LinkResponse $liquidityPools = null;
    private ?LinkResponse $offer = null;
    private ?LinkResponse $offers = null;
    private ?LinkResponse $operation = null;
    private ?LinkResponse $operations = null;
    private ?LinkResponse $orderBook = null;
    private ?LinkResponse $payments = null;
    private ?LinkResponse $self = null;
    private ?LinkResponse $strictReceivePaths = null;
    private ?LinkResponse $strictSendPaths = null;
    private ?LinkResponse $tradeAggregations = null;
    private ?LinkResponse $trades = null;
    private ?LinkResponse $transaction = null;
    private ?LinkResponse $transactions = null;

    /**
     * Gets the account link Horizon sends with the root resource
     *
     * @return LinkResponse|null The value reported by Horizon, or null when absent
     */
    public function getAccount(): ?LinkResponse
    {
        return $this->account;
    }

    /**
     * Gets the accounts link Horizon sends with the root resource
     *
     * @return LinkResponse|null The value reported by Horizon, or null when absent
     */
    public function getAccounts(): ?LinkResponse
    {
        return $this->accounts;
    }

    /**
     * Gets the account_transactions link Horizon sends with the root resource
     *
     * @return LinkResponse|null The value reported by Horizon, or null when absent
     */
    public function getAccountTransactions(): ?LinkResponse
    {
        return $this->accountTransactions;
    }

    /**
     * Gets the claimable_balances link Horizon sends with the root resource
     *
     * @return LinkResponse|null The value reported by Horizon, or null when absent
     */
    public function getClaimableBalances(): ?LinkResponse
    {
        return $this->claimableBalances;
    }

    /**
     * Gets the assets link Horizon sends with the root resource
     *
     * @return LinkResponse|null The value reported by Horizon, or null when absent
     */
    public function getAssets(): ?LinkResponse
    {
        return $this->assets;
    }

    /**
     * Gets the effects link Horizon sends with the root resource
     *
     * @return LinkResponse|null The value reported by Horizon, or null when absent
     */
    public function getEffects(): ?LinkResponse
    {
        return $this->effects;
    }

    /**
     * Gets the fee_stats link Horizon sends with the root resource
     *
     * @return LinkResponse|null The value reported by Horizon, or null when absent
     */
    public function getFeeStats(): ?LinkResponse
    {
        return $this->feeStats;
    }

    /**
     * Gets the friendbot link Horizon sends when Friendbot is configured
     *
     * @return LinkResponse|null The value reported by Horizon, or null when absent
     */
    public function getFriendbot(): ?LinkResponse
    {
        return $this->friendbot;
    }

    /**
     * Gets the ledger link Horizon sends with the root resource
     *
     * @return LinkResponse|null The value reported by Horizon, or null when absent
     */
    public function getLedger(): ?LinkResponse
    {
        return $this->ledger;
    }

    /**
     * Gets the ledgers link Horizon sends with the root resource
     *
     * @return LinkResponse|null The value reported by Horizon, or null when absent
     */
    public function getLedgers(): ?LinkResponse
    {
        return $this->ledgers;
    }

    /**
     * Gets the liquidity_pools link Horizon sends with the root resource
     *
     * @return LinkResponse|null The value reported by Horizon, or null when absent
     */
    public function getLiquidityPools(): ?LinkResponse
    {
        return $this->liquidityPools;
    }

    /**
     * Gets the offer link Horizon sends with the root resource
     *
     * @return LinkResponse|null The value reported by Horizon, or null when absent
     */
    public function getOffer(): ?LinkResponse
    {
        return $this->offer;
    }

    /**
     * Gets the offers link Horizon sends with the root resource
     *
     * @return LinkResponse|null The value reported by Horizon, or null when absent
     */
    public function getOffers(): ?LinkResponse
    {
        return $this->offers;
    }

    /**
     * Gets the operation link Horizon sends with the root resource
     *
     * @return LinkResponse|null The value reported by Horizon, or null when absent
     */
    public function getOperation(): ?LinkResponse
    {
        return $this->operation;
    }

    /**
     * Gets the operations link Horizon sends with the root resource
     *
     * @return LinkResponse|null The value reported by Horizon, or null when absent
     */
    public function getOperations(): ?LinkResponse
    {
        return $this->operations;
    }

    /**
     * Gets the order_book link Horizon sends with the root resource
     *
     * @return LinkResponse|null The value reported by Horizon, or null when absent
     */
    public function getOrderBook(): ?LinkResponse
    {
        return $this->orderBook;
    }

    /**
     * Gets the payments link Horizon sends with the root resource
     *
     * @return LinkResponse|null The value reported by Horizon, or null when absent
     */
    public function getPayments(): ?LinkResponse
    {
        return $this->payments;
    }

    /**
     * Gets the self link Horizon sends with the root resource
     *
     * @return LinkResponse|null The value reported by Horizon, or null when absent
     */
    public function getSelf(): ?LinkResponse
    {
        return $this->self;
    }

    /**
     * Gets the strict_receive_paths link Horizon sends with the root resource
     *
     * @return LinkResponse|null The value reported by Horizon, or null when absent
     */
    public function getStrictReceivePaths(): ?LinkResponse
    {
        return $this->strictReceivePaths;
    }

    /**
     * Gets the strict_send_paths link Horizon sends with the root resource
     *
     * @return LinkResponse|null The value reported by Horizon, or null when absent
     */
    public function getStrictSendPaths(): ?LinkResponse
    {
        return $this->strictSendPaths;
    }

    /**
     * Gets the trade_aggregations link Horizon sends with the root resource
     *
     * @return LinkResponse|null The value reported by Horizon, or null when absent
     */
    public function getTradeAggregations(): ?LinkResponse
    {
        return $this->tradeAggregations;
    }

    /**
     * Gets the trades link Horizon sends with the root resource
     *
     * @return LinkResponse|null The value reported by Horizon, or null when absent
     */
    public function getTrades(): ?LinkResponse
    {
        return $this->trades;
    }

    /**
     * Gets the transaction link Horizon sends with the root resource
     *
     * @return LinkResponse|null The value reported by Horizon, or null when absent
     */
    public function getTransaction(): ?LinkResponse
    {
        return $this->transaction;
    }

    /**
     * Gets the transactions link Horizon sends with the root resource
     *
     * @return LinkResponse|null The value reported by Horizon, or null when absent
     */
    public function getTransactions(): ?LinkResponse
    {
        return $this->transactions;
    }

    /**
     * Loads the response fields from Horizon JSON
     *
     * @param array<string, mixed> $json The response object
     * @return void
     */
    protected function loadFromJson(array $json): void
    {
        if (isset($json['account'])) $this->account = LinkResponse::fromJson($json['account']);
        if (isset($json['accounts'])) $this->accounts = LinkResponse::fromJson($json['accounts']);
        if (isset($json['account_transactions'])) $this->accountTransactions = LinkResponse::fromJson($json['account_transactions']);
        if (isset($json['claimable_balances'])) $this->claimableBalances = LinkResponse::fromJson($json['claimable_balances']);
        if (isset($json['assets'])) $this->assets = LinkResponse::fromJson($json['assets']);
        if (isset($json['effects'])) $this->effects = LinkResponse::fromJson($json['effects']);
        if (isset($json['fee_stats'])) $this->feeStats = LinkResponse::fromJson($json['fee_stats']);
        if (isset($json['friendbot'])) $this->friendbot = LinkResponse::fromJson($json['friendbot']);
        if (isset($json['ledger'])) $this->ledger = LinkResponse::fromJson($json['ledger']);
        if (isset($json['ledgers'])) $this->ledgers = LinkResponse::fromJson($json['ledgers']);
        if (isset($json['liquidity_pools'])) $this->liquidityPools = LinkResponse::fromJson($json['liquidity_pools']);
        if (isset($json['offer'])) $this->offer = LinkResponse::fromJson($json['offer']);
        if (isset($json['offers'])) $this->offers = LinkResponse::fromJson($json['offers']);
        if (isset($json['operation'])) $this->operation = LinkResponse::fromJson($json['operation']);
        if (isset($json['operations'])) $this->operations = LinkResponse::fromJson($json['operations']);
        if (isset($json['order_book'])) $this->orderBook = LinkResponse::fromJson($json['order_book']);
        if (isset($json['payments'])) $this->payments = LinkResponse::fromJson($json['payments']);
        if (isset($json['self'])) $this->self = LinkResponse::fromJson($json['self']);
        if (isset($json['strict_receive_paths'])) $this->strictReceivePaths = LinkResponse::fromJson($json['strict_receive_paths']);
        if (isset($json['strict_send_paths'])) $this->strictSendPaths = LinkResponse::fromJson($json['strict_send_paths']);
        if (isset($json['trade_aggregations'])) $this->tradeAggregations = LinkResponse::fromJson($json['trade_aggregations']);
        if (isset($json['trades'])) $this->trades = LinkResponse::fromJson($json['trades']);
        if (isset($json['transaction'])) $this->transaction = LinkResponse::fromJson($json['transaction']);
        if (isset($json['transactions'])) $this->transactions = LinkResponse::fromJson($json['transactions']);
    }

    /**
     * Creates root links from Horizon JSON
     *
     * @param array<string, mixed> $json The links object
     * @return RootLinksResponse The parsed links
     */
    public static function fromJson(array $json): RootLinksResponse
    {
        $result = new RootLinksResponse();
        $result->loadFromJson($json);
        return $result;
    }
}
