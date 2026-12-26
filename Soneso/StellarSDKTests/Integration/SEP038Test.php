<?php declare(strict_types=1);

// Copyright 2026 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDKTests\Integration;

use DateTime;
use PHPUnit\Framework\TestCase;
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\SEP\Quote\QuoteService;
use Soneso\StellarSDK\SEP\Quote\SEP38Asset;
use Soneso\StellarSDK\SEP\Quote\SEP38PostQuoteRequest;
use Soneso\StellarSDK\SEP\WebAuth\WebAuth;

/**
 * Requests prices and a firm quote from testanchor.stellar.org.
 */
class SEP038Test extends TestCase
{
    private const ANCHOR = 'testanchor.stellar.org';
    private const CONTEXT = 'sep6';
    /** The anchor accepts amounts from 1 to 10, which its info() does not name. */
    private const SELL_AMOUNT = '5';

    public function testFirmQuote(): void
    {
        $service = QuoteService::fromDomain(self::ANCHOR);
        $assets = array_map(static fn(SEP38Asset $asset) => $asset->asset, $service->info()->assets);
        $sellAsset = $assets[0];
        $buyAsset = $service->prices($sellAsset, self::SELL_AMOUNT)->buyAssets[0];
        $this->assertContains($buyAsset->asset, $assets);

        $price = $service->price(self::CONTEXT, $sellAsset, $buyAsset->asset, sellAmount: self::SELL_AMOUNT);

        $user = KeyPair::random();
        $jwt = WebAuth::fromDomain(self::ANCHOR, Network::testnet())->jwtToken($user->getAccountId(), [$user]);
        $quote = $service->postQuote(
            new SEP38PostQuoteRequest(self::CONTEXT, $sellAsset, $buyAsset->asset, sellAmount: self::SELL_AMOUNT),
            $jwt,
        );
        $this->assertSame([$sellAsset, $buyAsset->asset], [$quote->sellAsset, $quote->buyAsset]);
        $this->assertGreaterThan(new DateTime(), $quote->expiresAt);
        $this->assertEquals($quote, $service->getQuote($quote->id, $jwt));

        foreach ([$price, $quote] as $offer) {
            $this->assertSame((float) self::SELL_AMOUNT, (float) $offer->sellAmount);
            $totalPrice = (float) $offer->totalPrice;
            // The buy amount is rounded to the decimals of its asset; the total price converts it to the sell asset.
            $rounding = $totalPrice * 10 ** -$buyAsset->decimals;
            $this->assertEqualsWithDelta((float) $offer->sellAmount, $totalPrice * (float) $offer->buyAmount, $rounding);
        }
    }
}
