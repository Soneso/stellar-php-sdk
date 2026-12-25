<?php declare(strict_types=1);

// Copyright 2021 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDKTests\Integration;

use PHPUnit\Framework\TestCase;
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\SEP\URIScheme\URIScheme;
use Soneso\StellarSDK\SetOptionsOperationBuilder;
use Soneso\StellarSDK\StellarSDK;
use Soneso\StellarSDK\TransactionBuilder;
use Soneso\StellarSDKTests\TestUtils;

class SEP007Test extends TestCase
{
    use HorizonReads;

    public function testSignAndSubmitTransaction() : void {
        $sdk = $this->sdkRepeatingStaleReads(StellarSDK::$TEST_NET_HORIZON_URL);
        $signerKeyPair = KeyPair::random();
        $accountId = $signerKeyPair->getAccountId();
        TestUtils::fundTestAccountAndAwaitVisibility($accountId, horizon: $sdk);
        $sourceAccount = $sdk->requestAccount($accountId);
        $newHomeDomain = "www.soneso.com";

        $setOptionsOperation = (new SetOptionsOperationBuilder())
            ->setSourceAccount($accountId)
            ->setHomeDomain($newHomeDomain)
            ->build();

        $transaction = (new TransactionBuilder($sourceAccount))
            ->addOperation($setOptionsOperation)
            ->build();
        $uriScheme = new URIScheme();
        $url = $uriScheme->generateSignTransactionURI($transaction->toEnvelopeXdrBase64()) . "&origin_domain=place.domain.com";
        $url = $uriScheme->signURI($url,$signerKeyPair);
        $response = $uriScheme->signAndSubmitTransaction($url,$signerKeyPair,Network::testnet());
        self::assertNull($response->getCallBackResponse());
        $submitResponse = $response->getSubmitTransactionResponse();
        self::assertNotNull($submitResponse);
        self::assertTrue($submitResponse->isSuccessful());

        // URIScheme submits through the shared StellarSDK::getTestNetInstance(). Reading the transaction
        // tells $sdk its ledger, so that $sdk repeats an account read answered from an older one.
        $sdk->requestTransaction($submitResponse->getHash());
        self::assertSame($newHomeDomain, $sdk->requestAccount($accountId)->getHomeDomain());
    }
}
