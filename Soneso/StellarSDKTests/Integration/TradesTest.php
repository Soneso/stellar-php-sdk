<?php declare(strict_types=1);

// Copyright 2021 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDKTests\Integration;

use PHPUnit\Framework\TestCase;
use Soneso\StellarSDKTests\TestUtils;
use Soneso\StellarSDK\Asset;
use Soneso\StellarSDK\AssetTypeCreditAlphanum;
use Soneso\StellarSDK\ChangeTrustOperationBuilder;
use Soneso\StellarSDK\CreateAccountOperationBuilder;
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\ManageBuyOfferOperationBuilder;
use Soneso\StellarSDK\ManageSellOfferOperationBuilder;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\PaymentOperationBuilder;
use Soneso\StellarSDK\Responses\Offers\OfferResponse;
use Soneso\StellarSDK\Responses\OrderBook\OrderBookRowResponse;
use Soneso\StellarSDK\Responses\TradeAggregations\TradeAggregationResponse;
use Soneso\StellarSDK\Responses\Trades\TradeResponse;
use Soneso\StellarSDK\Responses\Transaction\SubmitTransactionResponse;
use Soneso\StellarSDK\StellarSDK;
use Soneso\StellarSDK\TransactionBuilder;

class TradesTest extends TestCase
{
    use HorizonReads;
    use HorizonTestAccounts;

    private const AGGREGATION_RESOLUTION_MS = 60000;

    private string $testOn = 'testnet'; // 'futurenet'
    private Network $network;
    private StellarSDK $sdk;

    public function setUp(): void
    {
        if ($this->testOn === 'testnet') {
            $this->network = Network::testnet();
            $this->sdk = $this->sdkRepeatingStaleReads(StellarSDK::$TEST_NET_HORIZON_URL);
        } elseif ($this->testOn === 'futurenet') {
            $this->network = Network::futurenet();
            $this->sdk = $this->sdkRepeatingStaleReads(StellarSDK::$FUTURE_NET_HORIZON_URL);
        }
    }

    public function testManageBuyOffer() {

        $issuerKeypair = KeyPair::random();
        $buyerKeypair = KeyPair::random();

        $issuerId = $issuerKeypair->getAccountId();
        $buyerId = $buyerKeypair->getAccountId();

        TestUtils::fundTestAccountAndAwaitVisibility(
            $buyerId,
            horizon: $this->sdk,
            useFuturenet: $this->testOn !== 'testnet',
        );

        $buyerAccount = $this->sdk->requestAccount($buyerId);
        $createAccountOp = (new CreateAccountOperationBuilder($issuerId, "10"))->build();
        $transaction = (new TransactionBuilder($buyerAccount))->addOperation($createAccountOp)->build();
        $transaction->sign($buyerKeypair, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $assetCode = "ASTRO";
        $astroDollar = Asset::createNonNativeAsset($assetCode, $issuerId);
        $changeTrustOperation = (new ChangeTrustOperationBuilder($astroDollar, "10000"))->build();
        $transaction = (new TransactionBuilder($buyerAccount))->addOperation($changeTrustOperation)->build();
        $transaction->sign($buyerKeypair, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $amountBuying = "100";
        $price = "0.5";

        $manageBuyOffer = (new ManageBuyOfferOperationBuilder(Asset::native(), $astroDollar, $amountBuying, $price))->build();
        $transaction = (new TransactionBuilder($buyerAccount))->addOperation($manageBuyOffer)->build();
        $transaction->sign($buyerKeypair, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        // The ledger keeps a buy offer as a sell offer: 100 ASTRO at 0.5 XLM are 50 XLM at 2 ASTRO.
        $offer = $this->onlyOffer($buyerId, Asset::native(), $astroDollar, $response);
        $this->assertHolds($offer, '50.0000000', 2, 1);
        $offerId = $offer->getOfferId();
        $offers = $this->sdk->offers()->forBuyingAsset($astroDollar)->execute()->getOffers()->toArray();
        $this->assertCount(1, $offers);
        $this->assertSame($offerId, $offers[0]->getOfferId());
        $this->assertOrderBookHolds(Asset::native(), $astroDollar, '50.0000000', 2, 1);

        // update offer
        $amountBuying = "150";
        $price = "0.3";
        $manageBuyOffer = (new ManageBuyOfferOperationBuilder(Asset::native(), $astroDollar, $amountBuying, $price))
            ->setOfferId(intval($offerId))->build();
        $transaction = (new TransactionBuilder($buyerAccount))->addOperation($manageBuyOffer)->build();
        $transaction->sign($buyerKeypair, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        // 150 ASTRO at 0.3 XLM are 45 XLM at 10/3 ASTRO.
        $this->assertHolds($this->onlyOffer($buyerId, Asset::native(), $astroDollar, $response), '45.0000000', 10, 3);
        $this->assertOrderBookHolds(Asset::native(), $astroDollar, '45.0000000', 10, 3);

        // delete offer
        $amountBuying = "0";
        $manageBuyOffer = (new ManageBuyOfferOperationBuilder(Asset::native(), $astroDollar, $amountBuying, $price))
            ->setOfferId(intval($offerId))->build();
        $transaction = (new TransactionBuilder($buyerAccount))->addOperation($manageBuyOffer)->build();
        $transaction->sign($buyerKeypair, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $offers = $this->sdk->offers()->forAccount($buyerId)->execute()->getOffers();
        $this->assertTrue($offers->count() == 0);
        $orderBook = $this->sdk->orderBook()->forBuyingAsset($astroDollar)->forSellingAsset(Asset::native())->limit(1)->execute();
        $this->assertTrue($orderBook->getBids()->count() == 0);
        $this->assertTrue($orderBook->getAsks()->count() == 0);
    }

    public function testManageSellOffer() {

        $issuerKeypair = KeyPair::random();
        $sellerKeypair = KeyPair::random();

        $issuerId = $issuerKeypair->getAccountId();
        $sellerId = $sellerKeypair->getAccountId();

        TestUtils::fundTestAccountAndAwaitVisibility(
            $sellerId,
            horizon: $this->sdk,
            useFuturenet: $this->testOn !== 'testnet',
        );

        $sellerAccount = $this->sdk->requestAccount($sellerId);
        $createAccountOp = (new CreateAccountOperationBuilder($issuerId, "10"))->build();
        $transaction = (new TransactionBuilder($sellerAccount))->addOperation($createAccountOp)->build();
        $transaction->sign($sellerKeypair, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $assetCode = "MOON";
        $moonDollar = Asset::createNonNativeAsset($assetCode, $issuerId);
        $changeTrustOperation = (new ChangeTrustOperationBuilder($moonDollar, "10000"))->build();
        $transaction = (new TransactionBuilder($sellerAccount))->addOperation($changeTrustOperation)->build();
        $transaction->sign($sellerKeypair, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $issuerAccount = $this->sdk->requestAccount($issuerId);
        $paymentOperation = (new PaymentOperationBuilder($sellerId, $moonDollar,"10000"))->build();
        $transaction = (new TransactionBuilder($issuerAccount))->addOperation($paymentOperation)->build();
        $transaction->sign($issuerKeypair, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $amountSelling = "100";
        $price = "0.5";

        $manageSellOffer = (new ManageSellOfferOperationBuilder($moonDollar, Asset::native(), $amountSelling, $price))->build();
        $transaction = (new TransactionBuilder($sellerAccount))->addOperation($manageSellOffer)->build();
        $transaction->sign($sellerKeypair, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $offer = $this->onlyOffer($sellerId, $moonDollar, Asset::native(), $response);
        $this->assertHolds($offer, '100.0000000', 1, 2);
        $offerId = $offer->getOfferId();
        $offers = $this->sdk->offers()->forSellingAsset($moonDollar)->execute()->getOffers()->toArray();
        $this->assertCount(1, $offers);
        $this->assertSame($offerId, $offers[0]->getOfferId());
        $this->assertOrderBookHolds($moonDollar, Asset::native(), '100.0000000', 1, 2);

        // update offer
        $amountSelling = "150";
        $price = "0.3";
        $manageSellOffer = (new ManageSellOfferOperationBuilder($moonDollar, Asset::native(), $amountSelling, $price))
            ->setOfferId(intval($offerId))->build();
        $transaction = (new TransactionBuilder($sellerAccount))->addOperation($manageSellOffer)->build();
        $transaction->sign($sellerKeypair, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $this->assertHolds($this->onlyOffer($sellerId, $moonDollar, Asset::native(), $response), '150.0000000', 3, 10);
        $this->assertOrderBookHolds($moonDollar, Asset::native(), '150.0000000', 3, 10);

        // delete offer
        $amountSelling = "0";
        $manageBuyOffer = (new ManageSellOfferOperationBuilder($moonDollar, Asset::native(), $amountSelling, $price))
            ->setOfferId(intval($offerId))->build();
        $transaction = (new TransactionBuilder($sellerAccount))->addOperation($manageBuyOffer)->build();
        $transaction->sign($sellerKeypair, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $offers = $this->sdk->offers()->forAccount($sellerId)->execute()->getOffers();
        $this->assertTrue($offers->count() == 0);
    }

    public function testMatchedOffers(): void
    {
        $seller = $this->fundedAccount();
        $sellerId = $seller->getAccountId();
        $buyer = $this->fundedAccount();
        $xlm = Asset::native();
        $sold = Asset::createNonNativeAsset('MATCH', $sellerId);

        $sellOffer = new ManageSellOfferOperationBuilder($sold, $xlm, '70', '2.5');
        $this->submitOperations($seller, $sellOffer->build());
        $offerId = $this->sdk->offers()->forAccount($sellerId)->execute()->getOffers()->toArray()[0]->getOfferId();
        $matchHash = $this->submitOperations(
            $buyer,
            (new ChangeTrustOperationBuilder($sold, '40'))->build(),
            (new ManageBuyOfferOperationBuilder($xlm, $sold, '40', '2.5'))->build(),
        );
        $this->assertOrderBookHolds($sold, $xlm, '30.0000000', 5, 2);

        $trade = [
            'sides' => [[$sellerId, '40.0000000'], [$buyer->getAccountId(), '100.0000000']],
            'price' => ['5', '2'],
            'sold by seller' => true,
        ];
        $requests = [
            $this->sdk->trades()->forOffer($offerId),
            $this->sdk->trades()->forBaseAsset($sold)->forCounterAsset($xlm),
        ];
        foreach ($requests as $request) {
            TestUtils::awaitSame([$trade], static fn() => array_map(
                static fn(TradeResponse $trade) => self::tradeOf($sold, $trade),
                $request->execute()->getTrades()->toArray(),
            ));
        }

        $closeTime = strtotime($this->sdk->requestTransaction($matchHash)->getCreatedAt()) * 1000;
        $start = $closeTime - $closeTime % self::AGGREGATION_RESOLUTION_MS;
        $request = $this->sdk->tradeAggregations()->forBaseAsset($sold)->forCounterAsset($xlm)
            ->forStartTime((string) $start)
            ->forEndTime((string) ($start + self::AGGREGATION_RESOLUTION_MS))
            ->forResolution((string) self::AGGREGATION_RESOLUTION_MS);
        $price = '2.5000000';
        $aggregation = ['1', '40.0000000', '100.0000000', $price, $price, $price, $price];
        TestUtils::awaitSame([$aggregation], static fn() => array_map(
            static fn(TradeAggregationResponse $record) => [
                $record->getTradeCount(),
                $record->getBaseVolume(),
                $record->getCounterVolume(),
                $record->getOpenPrice(),
                $record->getHighPrice(),
                $record->getLowPrice(),
                $record->getClosePrice(),
            ],
            $request->execute()->getTradeAggregations()->toArray(),
        ));
    }

    /**
     * Reads a trade in the direction of the sold asset, because Horizon can return either asset as the base.
     *
     * @param AssetTypeCreditAlphanum $sold Asset that the matched offer sells
     * @param TradeResponse $trade Trade of this asset against XLM
     * @return array<string, mixed> Account and amount of both sides with the sold asset first, the price of the
     * sold asset, and whether the side of the sold asset is the seller
     */
    private static function tradeOf(AssetTypeCreditAlphanum $sold, TradeResponse $trade): array
    {
        $sides = [
            [$trade->getBaseAccount(), $trade->getBaseAmount()],
            [$trade->getCounterAccount(), $trade->getCounterAmount()],
        ];
        $price = [$trade->getPrice()->getN(), $trade->getPrice()->getD()];
        $soldIsBase = $trade->getBaseAssetIssuer() === $sold->getIssuer();
        return [
            'sides' => $soldIsBase ? $sides : array_reverse($sides),
            'price' => $soldIsBase ? $price : array_reverse($price),
            'sold by seller' => $trade->isBaseIsSeller() === $soldIsBase,
        ];
    }

    /**
     * @param string $sellerId Account with exactly one offer
     * @param Asset $selling Asset the offer sells
     * @param Asset $buying Asset the offer buys
     * @param SubmitTransactionResponse $lastChange Transaction that created or last changed the offer
     * @return OfferResponse The offer
     */
    private function onlyOffer(
        string $sellerId,
        Asset $selling,
        Asset $buying,
        SubmitTransactionResponse $lastChange,
    ): OfferResponse {
        $offers = $this->sdk->offers()->forAccount($sellerId)->execute()->getOffers()->toArray();
        $this->assertCount(1, $offers);
        $this->assertSame($sellerId, $offers[0]->getSeller());
        $this->assertSame(Asset::canonicalForm($selling), Asset::canonicalForm($offers[0]->getSelling()));
        $this->assertSame(Asset::canonicalForm($buying), Asset::canonicalForm($offers[0]->getBuying()));
        $this->assertSame($lastChange->getLedger(), $offers[0]->getLastModifiedLedger());
        // Both times are the close time of that ledger.
        $this->assertSame($lastChange->getCreatedAt(), $offers[0]->getLastModifiedTime());
        return $offers[0];
    }

    private function assertHolds(OfferResponse|OrderBookRowResponse $offer, string $amount, int $n, int $d): void
    {
        $this->assertSame($amount, $offer->getAmount());
        $this->assertSame([$n, $d], [$offer->getPriceR()->getN(), $offer->getPriceR()->getD()]);
        $this->assertSame(sprintf('%.7F', $n / $d), $offer->getPrice());
    }

    /**
     * Checks the only offer of an asset pair in both directions of the order book.
     *
     * @param Asset $selling Asset the offer sells
     * @param Asset $buying Asset the offer buys
     * @param string $amount Amount of the sold asset
     * @param int $n Numerator of the price in units of the bought asset
     * @param int $d Denominator of this price
     * @return void
     */
    private function assertOrderBookHolds(Asset $selling, Asset $buying, string $amount, int $n, int $d): void
    {
        $orderBook = $this->sdk->orderBook()->forSellingAsset($selling)->forBuyingAsset($buying)->execute();
        $this->assertSame(Asset::canonicalForm($selling), Asset::canonicalForm($orderBook->getBase()));
        $this->assertSame(Asset::canonicalForm($buying), Asset::canonicalForm($orderBook->getCounter()));
        $this->assertCount(0, $orderBook->getBids()->toArray());
        $asks = $orderBook->getAsks()->toArray();
        $this->assertCount(1, $asks);
        $this->assertHolds($asks[0], $amount, $n, $d);

        // The reverse direction shows the offer as a bid: Horizon inverts the price and keeps the amount.
        $orderBook = $this->sdk->orderBook()->forSellingAsset($buying)->forBuyingAsset($selling)->execute();
        $this->assertSame(Asset::canonicalForm($buying), Asset::canonicalForm($orderBook->getBase()));
        $this->assertSame(Asset::canonicalForm($selling), Asset::canonicalForm($orderBook->getCounter()));
        $this->assertCount(0, $orderBook->getAsks()->toArray());
        $bids = $orderBook->getBids()->toArray();
        $this->assertCount(1, $bids);
        $this->assertHolds($bids[0], $amount, $d, $n);
    }
}
