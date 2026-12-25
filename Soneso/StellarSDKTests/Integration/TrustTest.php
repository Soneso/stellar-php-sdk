<?php declare(strict_types=1);

// Copyright 2021 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDKTests\Integration;

use PHPUnit\Framework\TestCase;
use Soneso\StellarSDKTests\TestUtils;
use Soneso\StellarSDK\AllowTrustOperationBuilder;
use Soneso\StellarSDK\Asset;
use Soneso\StellarSDK\AssetTypeCreditAlphanum12;
use Soneso\StellarSDK\ChangeTrustOperationBuilder;
use Soneso\StellarSDK\CreateAccountOperationBuilder;
use Soneso\StellarSDK\CreatePassiveSellOfferOperationBuilder;
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\Exceptions\HorizonRequestException;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\PaymentOperationBuilder;
use Soneso\StellarSDK\Price;
use Soneso\StellarSDK\SetOptionsOperationBuilder;
use Soneso\StellarSDK\SetTrustLineFlagsOperationBuilder;
use Soneso\StellarSDK\StellarSDK;
use Soneso\StellarSDK\Transaction;
use Soneso\StellarSDK\TransactionBuilder;
use Soneso\StellarSDK\Xdr\XdrTrustLineFlags;

class TrustTest  extends TestCase
{
    use HorizonReads;

    private string $testOn = 'testnet'; // 'testnet'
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
    public function testChangeTrust(): void
    {
        $issuerKeyPair = KeyPair::random();
        $trustorKeyPair = KeyPair::random();

        $issuerAccountId = $issuerKeyPair->getAccountId();
        $trustorAccountId = $trustorKeyPair->getAccountId();

        TestUtils::fundTestAccountAndAwaitVisibility(
            $issuerAccountId,
            horizon: $this->sdk,
            useFuturenet: $this->testOn !== 'testnet',
        );

        $issuerAccount = $this->sdk->requestAccount($issuerAccountId);

        $createAccountOperation = (new CreateAccountOperationBuilder($trustorAccountId, "10"))->build();
        $transaction = (new TransactionBuilder($issuerAccount))
            ->addOperation($createAccountOperation)
            ->build();

        $transaction->sign($issuerKeyPair, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $astroDollar = new AssetTypeCreditAlphanum12("ASTRO", $issuerAccountId);

        $trustorAccount = $this->sdk->requestAccount($trustorAccountId);

        $changeTrustOperation = (new ChangeTrustOperationBuilder($astroDollar, "10000"))->build();
        $transaction = (new TransactionBuilder($trustorAccount))
            ->addOperation($changeTrustOperation)
            ->build();
        $transaction->sign($trustorKeyPair, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $trustorAccount = $this->sdk->requestAccount($trustorAccountId);
        $this->assertSame('10000.0000000', $this->balance($trustorAccountId, $astroDollar)->getLimit());

        // update trustline, change limit
        $limit = "40000";
        $changeTrustOperation = (new ChangeTrustOperationBuilder($astroDollar, $limit))->build();
        $transaction = (new TransactionBuilder($trustorAccount))
            ->addOperation($changeTrustOperation)
            ->build();
        $transaction->sign($trustorKeyPair, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $trustorAccount = $this->sdk->requestAccount($trustorAccountId);
        $this->assertSame('40000.0000000', $this->balance($trustorAccountId, $astroDollar)->getLimit());

        // delete trustline.
        $limit = "0";
        $changeTrustOperation = (new ChangeTrustOperationBuilder($astroDollar, $limit))->build();
        $transaction = (new TransactionBuilder($trustorAccount))
            ->addOperation($changeTrustOperation)
            ->build();
        $transaction->sign($trustorKeyPair, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $this->assertNull($this->findBalance($trustorAccountId, $astroDollar));
    }

    public function testAllowTrust(): void
    {

        $issuerKeyPair = KeyPair::random();
        $trustorKeyPair = KeyPair::random();

        $issuerAccountId = $issuerKeyPair->getAccountId();
        $trustorAccountId = $trustorKeyPair->getAccountId();

        TestUtils::fundTestAccountAndAwaitVisibility(
            $issuerAccountId,
            horizon: $this->sdk,
            useFuturenet: $this->testOn !== 'testnet',
        );

        $issuerAccount = $this->sdk->requestAccount($issuerAccountId);

        $createAccountOperation = (new CreateAccountOperationBuilder($trustorAccountId, "100"))->build();
        $transaction = (new TransactionBuilder($issuerAccount))
            ->addOperation($createAccountOperation)
            ->build();

        $transaction->sign($issuerKeyPair, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $sop = (new SetOptionsOperationBuilder())->setSetFlags(3)->build();
        $transaction = (new TransactionBuilder($issuerAccount))
            ->addOperation($sop)
            ->build();

        $transaction->sign($issuerKeyPair, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $issuerAccount = $this->sdk->requestAccount($issuerAccountId);
        $this->assertTrue($issuerAccount->getFlags()->isAuthRequired());
        $this->assertTrue($issuerAccount->getFlags()->isAuthRevocable());
        $this->assertFalse($issuerAccount->getFlags()->isAuthImmutable());

        $astroDollar = new AssetTypeCreditAlphanum12("ASTRO", $issuerAccountId);

        $trustorAccount = $this->sdk->requestAccount($trustorAccountId);

        $changeTrustOperation = (new ChangeTrustOperationBuilder($astroDollar, "10000"))->build();
        $transaction = (new TransactionBuilder($trustorAccount))
            ->addOperation($changeTrustOperation)
            ->build();
        $transaction->sign($trustorKeyPair, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $trustorAccount = $this->sdk->requestAccount($trustorAccountId);
        $this->assertSame('10000.0000000', $this->balance($trustorAccountId, $astroDollar)->getLimit());

        $paymentOperation = (new PaymentOperationBuilder($trustorAccountId, $astroDollar, "100"))->build();
        $transaction = (new TransactionBuilder($issuerAccount))
            ->addOperation($paymentOperation)
            ->build();
        $transaction->sign($issuerKeyPair, $this->network);
        $this->assertPaymentNotAuthorized($transaction);

        $allowTrustOperation = (new AllowTrustOperationBuilder($trustorAccountId, $astroDollar->getCode(), true, false))->build();
        $transaction = (new TransactionBuilder($issuerAccount))
            ->addOperation($allowTrustOperation)
            ->build();
        $transaction->sign($issuerKeyPair, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $paymentOperation = (new PaymentOperationBuilder($trustorAccountId, $astroDollar, "100"))->build();
        $transaction = (new TransactionBuilder($issuerAccount))
            ->addOperation($paymentOperation)
            ->build();
        $transaction->sign($issuerKeyPair, $this->network);
        $ex = false;
        try {
            $response = $this->sdk->submitTransaction($transaction);
            $this->assertTrue($response->isSuccessful());
            TestUtils::resultDeAndEncodingTest($this, $transaction, $response);
        } catch (HorizonRequestException $e) {
            $ex = true;
        }
        $this->assertFalse($ex); // authorized.

        $amountSelling = "100";
        $price = "0.5";
        $cpso = (new CreatePassiveSellOfferOperationBuilder($astroDollar, Asset::native(), $amountSelling, Price::fromString($price)))->build();
        $transaction = (new TransactionBuilder($trustorAccount))
            ->addOperation($cpso)
            ->build();
        $transaction->sign($trustorKeyPair, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $requestBuilder = $this->sdk->offers()->forAccount($trustorAccountId);
        $response = $requestBuilder->execute();
        $offers = $response->getOffers()->toArray();
        $offer = $offers[0];
        $this->assertTrue($offer->getBuying()->getType() == Asset::TYPE_NATIVE);
        $this->assertTrue($offer->getSelling()->getType() == Asset::TYPE_CREDIT_ALPHANUM_12);

        $setTrustLineFlagsOperation = (new SetTrustLineFlagsOperationBuilder(
            $trustorAccountId,
            $astroDollar,
            clearFlags: XdrTrustLineFlags::AUTHORIZED_FLAG,
            setFlags: 0,
        ))->build();
        $transaction = (new TransactionBuilder($issuerAccount))
            ->addOperation($setTrustLineFlagsOperation)
            ->build();
        $transaction->sign($issuerKeyPair, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $requestBuilder = $this->sdk->offers()->forAccount($trustorAccountId);
        $response = $requestBuilder->execute();
        $this->assertTrue($response->getOffers()->count() == 0);

        $trustorAccount = $this->sdk->requestAccount($trustorAccountId);
        $this->assertSame('100.0000000', $this->balance($trustorAccountId, $astroDollar)->getBalance());

        $setTrustLineFlagsOperation = (new SetTrustLineFlagsOperationBuilder(
            $trustorAccountId,
            $astroDollar,
            clearFlags: 0,
            setFlags: XdrTrustLineFlags::AUTHORIZED_FLAG,
        ))->build();
        $transaction = (new TransactionBuilder($issuerAccount))
            ->addOperation($setTrustLineFlagsOperation)
            ->build();
        $transaction->sign($issuerKeyPair, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $cpso = (new CreatePassiveSellOfferOperationBuilder($astroDollar, Asset::native(), $amountSelling, Price::fromString($price)))->build();
        $transaction = (new TransactionBuilder($trustorAccount))
            ->addOperation($cpso)
            ->build();
        $transaction->sign($trustorKeyPair, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $requestBuilder = $this->sdk->offers()->forAccount($trustorAccountId);
        $response = $requestBuilder->execute();
        $this->assertTrue($response->getOffers()->count() == 1);

        $setTrustLineFlagsOperation = (new SetTrustLineFlagsOperationBuilder(
            $trustorAccountId,
            $astroDollar,
            clearFlags: XdrTrustLineFlags::AUTHORIZED_FLAG,
            setFlags: XdrTrustLineFlags::AUTHORIZED_TO_MAINTAIN_LIABILITIES_FLAG,
        ))->build();
        $transaction = (new TransactionBuilder($issuerAccount))
            ->addOperation($setTrustLineFlagsOperation)
            ->build();
        $transaction->sign($issuerKeyPair, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $requestBuilder = $this->sdk->offers()->forAccount($trustorAccountId);
        $response = $requestBuilder->execute();
        $this->assertTrue($response->getOffers()->count() == 1);

        $paymentOperation = (new PaymentOperationBuilder($trustorAccountId, $astroDollar, "100"))->build();
        $transaction = (new TransactionBuilder($issuerAccount))
            ->addOperation($paymentOperation)
            ->build();
        $transaction->sign($issuerKeyPair, $this->network);
        $this->assertPaymentNotAuthorized($transaction);
    }

    private function assertPaymentNotAuthorized(Transaction $payment): void
    {
        $rejection = null;
        try {
            $this->sdk->submitTransaction($payment);
        } catch (HorizonRequestException $e) {
            $rejection = $e;
        }
        $this->assertNotNull($rejection, 'The payment to the unauthorized trustline was accepted');
        $this->assertSame(400, $rejection->getStatusCode());
        $extras = $rejection->getHorizonErrorResponse()?->getExtras();
        $this->assertSame('tx_failed', $extras?->getResultCodesTransaction());
        $this->assertSame(['op_not_authorized'], $extras->getResultCodesOperation());
    }
}
