<?php declare(strict_types=1);

// Copyright 2026 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDKTests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Soneso\StellarSDK\Asset;
use Soneso\StellarSDK\Responses\Account\{AccountBalanceResponse, AccountBalancesResponse, AccountResponse, AccountSignerResponse, AccountSignersResponse, AccountsResponse};
use Soneso\StellarSDK\Responses\Asset\{AssetResponse, AssetsResponse};
use Soneso\StellarSDK\Responses\ClaimableBalances\{ClaimableBalanceResponse, ClaimableBalancesResponse, ClaimantPredicateResponse, ClaimantPredicatesResponse, ClaimantResponse, ClaimantsResponse};
use Soneso\StellarSDK\Responses\Effects\{EffectResponse, EffectsResponse};
use Soneso\StellarSDK\Responses\Ledger\{LedgerResponse, LedgersResponse};
use Soneso\StellarSDK\Responses\LiquidityPools\{LiquidityPoolResponse, LiquidityPoolsResponse, ReserveResponse, ReservesResponse};
use Soneso\StellarSDK\Responses\Offers\{OfferResponse, OffersResponse};
use Soneso\StellarSDK\Responses\Operations\{AssetBalanceChangeResponse, AssetBalanceChangesResponse, OperationResponse, OperationsResponse, ParameterResponse, ParametersResponse};
use Soneso\StellarSDK\Responses\OrderBook\{OrderBookRowResponse, OrderBookRowsResponse};
use Soneso\StellarSDK\Responses\PaymentPath\{PathAssetsResponse, PathResponse, PathsResponse};
use Soneso\StellarSDK\Responses\TradeAggregations\{TradeAggregationResponse, TradeAggregationsResponse};
use Soneso\StellarSDK\Responses\Trades\{TradeResponse, TradesResponse};
use Soneso\StellarSDK\Responses\Transaction\{TransactionResponse, TransactionSignaturesResponse, TransactionsResponse};
use Soneso\StellarSDK\SEP\Toml\{Currencies, Currency, PointOfContact, Principals, Validator, Validators};
use Soneso\StellarSDK\Soroban\Requests\{EventFilter, EventFilters, TopicFilter, TopicFilters};
use Soneso\StellarSDK\Soroban\Responses\{SimulateTransactionResult, SimulateTransactionResults};

class CountableCollectionsTest extends TestCase
{
    /**
     * @return array<string, array{\IteratorIterator, \IteratorIterator}>
     */
    public static function collectionsProvider(): array
    {
        return [
            'EventFilters' => [new EventFilters(), new EventFilters(new EventFilter(), new EventFilter())],
            'TopicFilters' => [new TopicFilters(), new TopicFilters(new TopicFilter(['*']), new TopicFilter(['*']))],
            'SimulateTransactionResults' => [new SimulateTransactionResults(), new SimulateTransactionResults(new SimulateTransactionResult(), new SimulateTransactionResult())],
            'Currencies' => [new Currencies(), new Currencies(new Currency(), new Currency())],
            'Principals' => [new Principals(), new Principals(new PointOfContact(), new PointOfContact())],
            'Validators' => [new Validators(), new Validators(new Validator(), new Validator())],
            'AccountsResponse' => [new AccountsResponse(), new AccountsResponse(new AccountResponse(), new AccountResponse())],
            'AccountBalancesResponse' => [new AccountBalancesResponse(), new AccountBalancesResponse(new AccountBalanceResponse(), new AccountBalanceResponse())],
            'AccountSignersResponse' => [new AccountSignersResponse(), new AccountSignersResponse(new AccountSignerResponse(), new AccountSignerResponse())],
            'ClaimableBalancesResponse' => [new ClaimableBalancesResponse(), new ClaimableBalancesResponse(new ClaimableBalanceResponse(), new ClaimableBalanceResponse())],
            'ClaimantsResponse' => [new ClaimantsResponse(), new ClaimantsResponse(new ClaimantResponse(), new ClaimantResponse())],
            'ClaimantPredicatesResponse' => [new ClaimantPredicatesResponse(), new ClaimantPredicatesResponse(new ClaimantPredicateResponse(), new ClaimantPredicateResponse())],
            'LiquidityPoolsResponse' => [new LiquidityPoolsResponse(), new LiquidityPoolsResponse(new LiquidityPoolResponse(), new LiquidityPoolResponse())],
            'ReservesResponse' => [new ReservesResponse(), new ReservesResponse(new ReserveResponse(), new ReserveResponse())],
            'OperationsResponse' => [new OperationsResponse(), new OperationsResponse(new OperationResponse(), new OperationResponse())],
            'AssetBalanceChangesResponse' => [new AssetBalanceChangesResponse(), new AssetBalanceChangesResponse(new AssetBalanceChangeResponse(), new AssetBalanceChangeResponse())],
            'ParametersResponse' => [new ParametersResponse(), new ParametersResponse(new ParameterResponse(), new ParameterResponse())],
            'PathsResponse' => [new PathsResponse(), new PathsResponse(new PathResponse(), new PathResponse())],
            'PathAssetsResponse' => [new PathAssetsResponse(), new PathAssetsResponse(Asset::native(), Asset::native())],
            'TransactionsResponse' => [new TransactionsResponse(), new TransactionsResponse(new TransactionResponse(), new TransactionResponse())],
            'TransactionSignaturesResponse' => [new TransactionSignaturesResponse(), new TransactionSignaturesResponse('sig1', 'sig2')],
            'AssetsResponse' => [new AssetsResponse(), new AssetsResponse(new AssetResponse(), new AssetResponse())],
            'EffectsResponse' => [new EffectsResponse(), new EffectsResponse(new EffectResponse(), new EffectResponse())],
            'LedgersResponse' => [new LedgersResponse(), new LedgersResponse(new LedgerResponse(), new LedgerResponse())],
            'OffersResponse' => [new OffersResponse(), new OffersResponse(new OfferResponse(), new OfferResponse())],
            'OrderBookRowsResponse' => [new OrderBookRowsResponse(), new OrderBookRowsResponse(new OrderBookRowResponse(), new OrderBookRowResponse())],
            'TradeAggregationsResponse' => [new TradeAggregationsResponse(), new TradeAggregationsResponse(new TradeAggregationResponse(), new TradeAggregationResponse())],
            'TradesResponse' => [new TradesResponse(), new TradesResponse(new TradeResponse(), new TradeResponse())],
        ];
    }

    #[DataProvider('collectionsProvider')]
    public function testCount(\IteratorIterator $empty, \IteratorIterator $twoItems): void
    {
        $this->assertSame(0, count($empty));
        $this->assertSame(0, $empty->count());
        $this->assertSame(2, count($twoItems));
        $this->assertSame(2, $twoItems->count());
    }
}
