<?php  declare(strict_types=1);

// Copyright 2021 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDKTests\Integration;

use Soneso\StellarSDKTests\StreamTestHelper;
use Soneso\StellarSDK\ManageSellOfferOperationBuilder;
use Soneso\StellarSDK\Responses\Offers\OfferResponse;
use Soneso\StellarSDK\Responses\Trades\TradeResponse;
use Soneso\StellarSDKTests\TestUtils;
use PHPUnit\Framework\TestCase;
use Soneso\StellarSDK\Asset;
use Soneso\StellarSDK\AssetTypeCreditAlphanum12;
use Soneso\StellarSDK\ChangeTrustOperationBuilder;
use Soneso\StellarSDK\CreateAccountOperationBuilder;
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\ManageBuyOfferOperationBuilder;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\PaymentOperationBuilder;
use Soneso\StellarSDK\Responses\Effects\AccountCreditedEffectResponse;
use Soneso\StellarSDK\Responses\Effects\EffectResponse;
use Soneso\StellarSDK\Responses\Ledger\LedgerResponse;
use Soneso\StellarSDK\Responses\Operations\PaymentOperationResponse;
use Soneso\StellarSDK\Responses\Transaction\TransactionResponse;
use Soneso\StellarSDK\SetOptionsOperationBuilder;
use Soneso\StellarSDK\StellarSDK;
use Soneso\StellarSDK\TransactionBuilder;

class QueryTest extends TestCase
{
    use StreamTestAccounts;

    private const PAYMENT_AMOUNT = '100.0000000';
    private const OFFER_AMOUNT = '5.0000000';
    /** Lumens per unit of the offered asset; other than 1, so that the two amounts of a trade differ. */
    private const OFFER_PRICE = '2';
    /** OFFER_AMOUNT times OFFER_PRICE */
    private const OFFER_COST = '10.0000000';

    private string $testOn = 'testnet'; // 'futurenet'
    private Network $network;
    private StellarSDK $sdk;

    public function setUp(): void
    {
        if ($this->testOn === 'testnet') {
            $this->network = Network::testnet();
            $this->sdk = StellarSDK::getTestNetInstance();
        } elseif ($this->testOn === 'futurenet') {
            $this->network = Network::futurenet();
            $this->sdk = StellarSDK::getFutureNetInstance();
        }
    }

    public function testQueryAccounts(): void
    {

        $accountKeyPair = KeyPair::random();
        $accountId = $accountKeyPair->getAccountId();
        TestUtils::fundTestAccountAndAwaitVisibility($accountId, horizon: $this->sdk, useFuturenet: $this->testOn !== 'testnet');
        $account = $this->sdk->requestAccount($accountId);
        $requestBuilder = $this->sdk->accounts()->forSigner($accountId);
        $response = $requestBuilder->execute();
        $this->assertTrue($response->getAccounts()->toArray()[0]->getAccountId() == $accountId);

        $testKeyPairs = array();
        array_push($testKeyPairs, KeyPair::random());
        array_push($testKeyPairs, KeyPair::random());
        array_push($testKeyPairs, KeyPair::random());

        $issuerKp = KeyPair::random();
        $issuerAccountId = $issuerKp->getAccountId();

        $createAccount = (new CreateAccountOperationBuilder($issuerAccountId, "100"))->build();
        $transactionBuilder = (new TransactionBuilder($account))
            ->addOperation($createAccount);

        foreach ($testKeyPairs as $kp) {
            $createAccount = (new CreateAccountOperationBuilder($kp->getAccountId(), "100"))->build();
            $transactionBuilder->addOperation($createAccount);
            $sop = (new SetOptionsOperationBuilder())->setSourceAccount($kp->getAccountId())->setSigner($accountKeyPair->getXdrSignerKey(), 1)->build();
            $transactionBuilder->addOperation($sop);
        }

        $transaction = $transactionBuilder->build();
        $transaction->sign($accountKeyPair, $this->network);
        foreach ($testKeyPairs as $kp) {
            $transaction->sign($kp, $this->network);
        }
        $submitResponse = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($submitResponse->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $submitResponse);

        $requestBuilder = $this->sdk->accounts()->forSigner($accountId);
        $response = $requestBuilder->execute();
        $this->assertTrue($response->getAccounts()->count() == 4);

        $requestBuilder = $this->sdk->accounts()->forSigner($accountId)->limit(2)->order("desc");
        $response = $requestBuilder->execute();
        $this->assertTrue($response->getAccounts()->count() == 2);

        $astroDollar = new AssetTypeCreditAlphanum12("ASTRO", $issuerAccountId);
        $ct = (new ChangeTrustOperationBuilder($astroDollar, "20000"))->setSourceAccount($accountId)->build();
        $transactionBuilder = (new TransactionBuilder($account))->addOperation($ct);

        foreach ($testKeyPairs as $kp) {
            $ct = (new ChangeTrustOperationBuilder($astroDollar, "20000"))->setSourceAccount($kp->getAccountId())->build();
            $transactionBuilder->addOperation($ct);
        }

        $transaction = $transactionBuilder->build();
        $transaction->sign($accountKeyPair, $this->network);
        $submitResponse = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($submitResponse->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $submitResponse);

        $requestBuilder = $this->sdk->accounts()->forAsset($astroDollar);
        $response = $requestBuilder->execute();
        $this->assertTrue($response->getAccounts()->count() == 4);

        $requestBuilder = $this->sdk->accounts()->forAsset($astroDollar)->limit(2)->order("desc");;
        $response = $requestBuilder->execute();
        $this->assertTrue($response->getAccounts()->count() == 2);
    }

    public function testQueryAssets(): void
    {

        $response = $this->sdk->assets()->forAssetCode("ASTRO")->limit(5)->order("desc")->execute();
        $this->assertTrue($response->getAssets()->count() > 0);
        $this->assertTrue($response->getAssets()->count() < 6);
        $issuer = $response->getAssets()->toArray()[0]->getAssetIssuer();
        $response = $this->sdk->assets()->forAssetIssuer($issuer)->limit(5)->order("desc")->execute();
        $this->assertTrue($response->getAssets()->count() > 0);
        $this->assertTrue($response->getAssets()->count() < 6);
    }

    public function testQueryEffects(): void
    {

        // Exercises every effects() filter by walking outwards from one real effect.
        // The anchor effect fixes an operation, a transaction, a ledger and an account
        // that provably produced an effect, so each filter below is queried with an
        // identifier that must match at least the anchor itself. No assertion depends
        // on unqueried data happening to have effects.
        $response = $this->sdk->effects()->limit(1)->order("desc")->execute();
        $this->assertTrue($response->getEffects()->count() == 1);
        $anchor = $response->getEffects()->toArray()[0];

        $operationId = self::operationIdOfEffect($anchor);
        $response = $this->sdk->effects()->forOperation($operationId)->limit(3)->order("asc")->execute();
        $effects = $response->getEffects()->toArray();
        $this->assertTrue(count($effects) > 0);
        $this->assertTrue(count($effects) < 4);
        foreach ($effects as $effect) {
            $this->assertEquals($operationId, self::operationIdOfEffect($effect));
        }

        $operation = $this->sdk->requestOperation($operationId);
        $this->assertEquals($operationId, $operation->getOperationId());
        $transactionHash = $operation->getTransactionHash();
        $response = $this->sdk->effects()->forTransaction($transactionHash)->limit(3)->order("asc")->execute();
        $effects = $response->getEffects()->toArray();
        $this->assertTrue(count($effects) > 0);
        $this->assertTrue(count($effects) < 4);
        // The operation that produced a returned effect must belong to the queried transaction.
        $producer = $this->sdk->requestOperation(self::operationIdOfEffect($effects[0]));
        $this->assertEquals($transactionHash, $producer->getTransactionHash());

        $transaction = $this->sdk->requestTransaction($transactionHash);
        $this->assertEquals($transactionHash, $transaction->getHash());
        $ledgerSeq = $transaction->getLedger();
        $response = $this->sdk->effects()->forLedger(strval($ledgerSeq))->limit(3)->order("asc")->execute();
        $effects = $response->getEffects()->toArray();
        $this->assertTrue(count($effects) > 0);
        $this->assertTrue(count($effects) < 4);
        // The transaction that produced a returned effect must be contained in the queried ledger.
        $producer = $this->sdk->requestOperation(self::operationIdOfEffect($effects[0]));
        $this->assertEquals($ledgerSeq, $this->sdk->requestTransaction($producer->getTransactionHash())->getLedger());

        $accountId = $anchor->getAccount();
        $response = $this->sdk->effects()->forAccount($accountId)->limit(3)->order("desc")->execute();
        $effects = $response->getEffects()->toArray();
        $this->assertTrue(count($effects) > 0);
        $this->assertTrue(count($effects) < 4);
        foreach ($effects as $effect) {
            $this->assertEquals($accountId, $effect->getAccount());
        }
    }

    /**
     * Returns the id of the operation that produced the given effect.
     *
     * Horizon exposes the producing operation only as a link on the effect; its last
     * path segment is the operation id accepted by the operations endpoints.
     *
     * @param EffectResponse $effect The effect to resolve the operation id for.
     * @return string The operation id.
     */
    private static function operationIdOfEffect(EffectResponse $effect): string
    {
        $segments = explode("/", $effect->getLinks()->getOperation()->getHref());
        return $segments[count($segments) - 1];
    }

    public function testQueryForClaimableBalance(): void
    {

        // get balance id from ClaimableBalancesTest
        $bId = "00000000f5ea7fb3de18dae9f12af96cf0750749016fbcba6bf09e902a69e54568771d82";
        $response = $this->sdk->operations()->forClaimableBalance($bId)->limit(1)->order("desc")->execute();
        $this->assertTrue($response->getOperations()->count() == 1);
        $response = $this->sdk->transactions()->forClaimableBalance($bId)->limit(1)->order("desc")->execute();
        $this->assertTrue($response->getTransactions()->count() == 1);

        $bId = "BAAPL2T7WPPBRWXJ6EVPS3HQOUDUSALPXS5GX4E6SAVGTZKFNB3R3ATZWM";
        $response = $this->sdk->operations()->forClaimableBalance($bId)->limit(1)->order("desc")->execute();
        $this->assertTrue($response->getOperations()->count() == 1);
    }

    public function testQueryLedgers(): void
    {

        $response = $this->sdk->ledgers()->limit(1)->order("desc")->execute();
        $this->assertTrue($response->getLedgers()->count() == 1);
        $seq = $response->getLedgers()->toArray()[0]->getSequence()->toString();
        $response = $this->sdk->requestLedger($seq);
        $this->assertEquals($response->getSequence()->toString(), $seq);
    }

    public function testQueryOffersAndOrderBook(): void
    {

        $issuerKp = KeyPair::random();
        $issuerAccountId = $issuerKp->getAccountId();
        $buyerKp = KeyPair::random();
        $buyerAccountId = $buyerKp->getAccountId();

        TestUtils::fundTestAccountAndAwaitVisibility($buyerAccountId, horizon: $this->sdk, useFuturenet: $this->testOn !== 'testnet');

        $buyerAccount = $this->sdk->requestAccount($buyerAccountId);
        $createAccount = (new CreateAccountOperationBuilder($issuerAccountId, "100"))->build();
        $transaction = (new TransactionBuilder($buyerAccount))->addOperation($createAccount)->build();
        $transaction->sign($buyerKp, $this->network);
        $submitResponse = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($submitResponse->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $submitResponse);

        $astroDollar = new AssetTypeCreditAlphanum12("ASTRO", $issuerAccountId);
        $ctob = (new ChangeTrustOperationBuilder($astroDollar, "10000"))->build();
        $transaction = (new TransactionBuilder($buyerAccount))->addOperation($ctob)->build();
        $transaction->sign($buyerKp, $this->network);
        $submitResponse = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($submitResponse->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $submitResponse);

        $amountBuying = "100";
        $price = "0.5";

        $ms = (new ManageBuyOfferOperationBuilder(Asset::native(),$astroDollar, $amountBuying, $price))->build();
        $transaction = (new TransactionBuilder($buyerAccount))->addOperation($ms)->build();
        $transaction->sign($buyerKp, $this->network);
        $submitResponse = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($submitResponse->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $submitResponse);

        $response = $this->sdk->offers()->forAccount($buyerAccountId)->execute();
        $this->assertTrue($response->getOffers()->count() == 1);
        $offer = $response->getOffers()->toArray()[0];
        $this->assertTrue($offer->getBuying()->getCode() == $astroDollar->getCode());
        $this->assertTrue($offer->getSelling()->getType() == Asset::TYPE_NATIVE);
        $offerAmount = floatval($offer->getAmount());
        $offerPrice = floatval($offer->getPrice());

        $r = round($offerPrice * $offerAmount);
        $this->assertTrue($r == intval($amountBuying));
        $this->assertTrue($offer->getSeller() == $buyerAccountId);
        $this->assertSame($submitResponse->getLedger(), $offer->getLastModifiedLedger());
        $this->assertIsString($offer->getLastModifiedTime());
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $offer->getLastModifiedTime());

        $offers = $this->sdk->offers()->forBuyingAsset($astroDollar)->execute()->getOffers();
        $this->assertTrue($offers->count() == 1);
        $offer2 = $response->getOffers()->toArray()[0];
        $this->assertEquals($offer->getOfferId(), $offer2->getOfferId());

        $response = $this->sdk->orderBook()->forBuyingAsset($astroDollar)->forSellingAsset(Asset::native())->limit(1)->execute();
        $offerAmount = floatval($response->getAsks()->toArray()[0]->getAmount());
        $offerPrice = floatval($response->getAsks()->toArray()[0]->getPrice());
        $r = round($offerPrice * $offerAmount);
        $this->assertTrue($r == intval($amountBuying));
        $this->assertTrue($response->getCounter()->getCode() == $astroDollar->getCode());
        $this->assertTrue($response->getBase()->getType() == Asset::TYPE_NATIVE);
    }

    public function testQueryRoot(): void
    {

        $response = $this->sdk->root();
        $this->assertGreaterThan(17, $response->getCurrentProtocolVersion());
        $this->assertGreaterThan(17, $response->getCoreSupportedProtocolVersion());
        $this->assertIsInt($response->getSupportedProtocolVersion());
        $this->assertGreaterThan(0, $response->getSupportedProtocolVersion());
        $this->assertSame($response->getCurrentProtocolVersion(), $response->getProtocolVersion());
        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+/', $response->getHorizonVersion());
        $this->asserttrue(str_starts_with($response->getCoreVersion(), "stellar-core"));
        $this->assertGreaterThan(0, $response->getIngestLatestLedger());
        $this->assertGreaterThan(0, $response->getHistoryLatestLedger());
        $this->assertNotNull($response->getHistoryLatestLedgerClosedAt());
        $this->assertNotNull($response->getHistoryElderLedger());
        $this->assertNotNull($response->getCoreLatestLedger());
        if ($this->testOn == 'testnet') {
            $this->assertEquals("Test SDF Network ; September 2015", $response->getNetworkPassphrase());
        } elseif($this->testOn == 'futurenet') {
            $this->assertEquals("Test SDF Future Network ; October 2022", $response->getNetworkPassphrase());
        }

        $links = $response->getLinks();
        $this->assertNotNull($links);
        $this->assertNotEmpty($links->getAccount()->getHref());
        $this->assertNotEmpty($links->getAccounts()->getHref());
        $this->assertNotEmpty($links->getAccountTransactions()->getHref());
        $this->assertNotEmpty($links->getClaimableBalances()->getHref());
        $this->assertNotEmpty($links->getAssets()->getHref());
        $this->assertNotEmpty($links->getEffects()->getHref());
        $this->assertNotEmpty($links->getFeeStats()->getHref());
        $this->assertNotEmpty($links->getFriendbot()->getHref());
        $this->assertNotEmpty($links->getLedger()->getHref());
        $this->assertNotEmpty($links->getLedgers()->getHref());
        $this->assertNotEmpty($links->getLiquidityPools()->getHref());
        $this->assertNotEmpty($links->getOffer()->getHref());
        $this->assertNotEmpty($links->getOffers()->getHref());
        $this->assertNotEmpty($links->getOperation()->getHref());
        $this->assertNotEmpty($links->getOperations()->getHref());
        $this->assertNotEmpty($links->getOrderBook()->getHref());
        $this->assertNotEmpty($links->getPayments()->getHref());
        $this->assertNotEmpty($links->getSelf()->getHref());
        $this->assertNotEmpty($links->getStrictReceivePaths()->getHref());
        $this->assertNotEmpty($links->getStrictSendPaths()->getHref());
        $this->assertNotEmpty($links->getTradeAggregations()->getHref());
        $this->assertNotEmpty($links->getTrades()->getHref());
        $this->assertNotEmpty($links->getTransaction()->getHref());
        $this->assertNotEmpty($links->getTransactions()->getHref());
        $this->assertFalse($links->getSelf()->isTemplated());
        $this->assertTrue($links->getAccount()->isTemplated());
    }

    public function testQueryFeeStats(): void
    {

        $response = $this->sdk->requestFeeStats();
        $this->assertGreaterThan(0,strlen($response->getLastLedger()));
        $this->assertGreaterThan(0,strlen($response->getLastLedgerBaseFee()));
        $this->assertGreaterThan(0,strlen($response->getLedgerCapacityUsage()));
        $feeCharged = $response->getFeeCharged();
        $this->assertGreaterThan(0,strlen($feeCharged->getMax()));
        $this->assertGreaterThan(0,strlen($feeCharged->getMin()));
        $this->assertGreaterThan(0,strlen($feeCharged->getMode()));
        $this->assertGreaterThan(0,strlen($feeCharged->getP10()));
        $this->assertGreaterThan(0,strlen($feeCharged->getP20()));
        $this->assertGreaterThan(0,strlen($feeCharged->getP30()));
        $this->assertGreaterThan(0,strlen($feeCharged->getP40()));
        $this->assertGreaterThan(0,strlen($feeCharged->getP50()));
        $this->assertGreaterThan(0,strlen($feeCharged->getP60()));
        $this->assertGreaterThan(0,strlen($feeCharged->getP70()));
        $this->assertGreaterThan(0,strlen($feeCharged->getP80()));
        $this->assertGreaterThan(0,strlen($feeCharged->getP90()));
        $this->assertGreaterThan(0,strlen($feeCharged->getP95()));
        $this->assertGreaterThan(0,strlen($feeCharged->getP99()));
        $maxFee = $response->getMaxFee();
        $this->assertGreaterThan(0,strlen($maxFee->getMax()));
        $this->assertGreaterThan(0,strlen($maxFee->getMin()));
        $this->assertGreaterThan(0,strlen($maxFee->getMode()));
        $this->assertGreaterThan(0,strlen($maxFee->getP10()));
        $this->assertGreaterThan(0,strlen($maxFee->getP20()));
        $this->assertGreaterThan(0,strlen($maxFee->getP30()));
        $this->assertGreaterThan(0,strlen($maxFee->getP40()));
        $this->assertGreaterThan(0,strlen($maxFee->getP50()));
        $this->assertGreaterThan(0,strlen($maxFee->getP60()));
        $this->assertGreaterThan(0,strlen($maxFee->getP70()));
        $this->assertGreaterThan(0,strlen($maxFee->getP80()));
        $this->assertGreaterThan(0,strlen($maxFee->getP90()));
        $this->assertGreaterThan(0,strlen($maxFee->getP95()));
        $this->assertGreaterThan(0,strlen($maxFee->getP99()));
    }

    public function testPaging(): void
    {

        $response = $this->sdk->ledgers()->execute();
        $this->assertTrue($response->getLedgers()->count() > 0);
        $next = $response->getNextPage();
        $this->assertNotNull($next);
        $this->assertTrue($next->getLedgers()->count() > 0);
        $prev = $next->getPreviousPage();
        $this->assertNotNull($prev);
        $this->assertTrue($prev->getLedgers()->count() > 0);
        $count = $prev->getLedgers()->count();
        $this->assertEquals($response->getLedgers()->toArray()[0]->getHash(), $prev->getLedgers()->toArray()[$count - 1]->getHash());

        $response = $this->sdk->transactions()->execute();
        $this->assertTrue($response->getTransactions()->count() > 0);
        $next = $response->getNextPage();
        $this->assertNotNull($next);
        $this->assertTrue($next->getTransactions()->count() > 0);
        $prev = $next->getPreviousPage();
        $this->assertNotNull($prev);
        $this->assertTrue($prev->getTransactions()->count() > 0);
        $count = $prev->getTransactions()->count();
        $this->assertEquals($response->getTransactions()->toArray()[0]->getHash(), $prev->getTransactions()->toArray()[$count - 1]->getHash());

        $response = $this->sdk->operations()->execute();
        $this->assertTrue($response->getOperations()->count() > 0);
        $next = $response->getNextPage();
        $this->assertNotNull($next);
        $this->assertTrue($next->getOperations()->count() > 0);
        $prev = $next->getPreviousPage();
        $this->assertNotNull($prev);
        $this->assertTrue($prev->getOperations()->count() > 0);
        $count = $prev->getOperations()->count();
        $this->assertEquals($response->getOperations()->toArray()[0]->getOperationId(), $prev->getOperations()->toArray()[$count - 1]->getOperationId());
    }

    public function testStreamPayments(): void
    {
        $this->checkPaymentHashStream(
            static fn(StellarSDK $sdk) => $sdk->payments(),
            static fn(PaymentOperationResponse $payment) => $payment->getTransactionHash(),
        );
    }

    public function testStreamOperations(): void
    {
        $this->checkPaymentHashStream(
            static fn(StellarSDK $sdk) => $sdk->operations(),
            static fn(PaymentOperationResponse $payment) => $payment->getTransactionHash(),
        );
    }

    public function testStreamTransactions(): void
    {
        $this->checkPaymentHashStream(
            static fn(StellarSDK $sdk) => $sdk->transactions(),
            static fn(TransactionResponse $transaction) => $transaction->getHash(),
        );
    }

    public function testStreamEffects(): void
    {
        $sender = $this->fundedStreamAccount();
        $recipient = $this->fundedStreamAccount()->getAccountId();
        $cursor = $this->latestOperationCursor($recipient);
        StreamTestHelper::run(
            $this->testOn,
            static fn(StellarSDK $sdk, callable $send) => $sdk->effects()->forAccount($recipient)->cursor($cursor)->stream(
                static fn(AccountCreditedEffectResponse $effect) => $send([
                    $effect->getAmount(), Asset::canonicalForm($effect->getAsset()),
                ]),
            ),
            function (callable $read) use ($sender, $recipient): void {
                $hash = $this->submitStreamPayment($sender, $recipient);
                $this->assertSame(
                    [self::PAYMENT_AMOUNT, Asset::canonicalForm(Asset::native())],
                    $read("effect of payment $hash"),
                );
            },
        );
    }

    /**
     * Checks that a stream delivers a new payment, identified by its transaction hash.
     *
     * @param callable $request Creates the request builder to stream from
     * @param callable $hash Reads the transaction hash from a streamed record
     * @return void
     */
    private function checkPaymentHashStream(callable $request, callable $hash): void
    {
        $sender = $this->fundedStreamAccount();
        $recipient = $this->fundedStreamAccount()->getAccountId();
        $cursor = $this->latestOperationCursor($recipient);
        StreamTestHelper::run(
            $this->testOn,
            static fn(StellarSDK $sdk, callable $send) => $request($sdk)->forAccount($recipient)->cursor($cursor)
                ->stream(static fn($record) => $send($hash($record))),
            function (callable $read) use ($sender, $recipient): void {
                $expected = $this->submitStreamPayment($sender, $recipient);
                $this->assertSame($expected, $read("payment $expected"));
            },
        );
    }

    /**
     * The paging tokens of operations, transactions and effects share one order in Horizon,
     * so this cursor skips the existing records in each of these streams.
     *
     * @param string $accountId Account with at least one operation
     * @return string Paging token of the latest operation
     */
    private function latestOperationCursor(string $accountId): string
    {
        $page = $this->sdk->operations()->forAccount($accountId)->order('desc')->limit(1)->execute();
        return $page->getOperations()->toArray()[0]->getPagingToken();
    }

    private function submitStreamPayment(KeyPair $sender, string $recipient): string
    {
        $payment = new PaymentOperationBuilder($recipient, Asset::native(), self::PAYMENT_AMOUNT);
        return $this->submitStreamOperations($sender, $payment->build());
    }

    public function testStreamLedgers(): void
    {
        $latest = $this->sdk->ledgers()->order('desc')->limit(1)->execute()->getLedgers()->toArray()[0];
        StreamTestHelper::run(
            $this->testOn,
            static fn(StellarSDK $sdk, callable $send) => $sdk->ledgers()->cursor('now')->stream(
                static fn(LedgerResponse $ledger) => $send($ledger->getSequence()->toString()),
            ),
            function (callable $read) use ($latest): void {
                $sequence = $latest->getSequence()->toString();
                $this->assertGreaterThan($sequence, $read("ledger after $sequence"));
            },
        );
    }

    private function sellOffer(KeyPair $seller, Asset $asset): void
    {
        $offer = new ManageSellOfferOperationBuilder($asset, Asset::native(), self::OFFER_AMOUNT, self::OFFER_PRICE);
        $this->submitStreamOperations($seller, $offer->build());
    }

    public function testStreamOffers(): void
    {
        $seller = $this->fundedStreamAccount();
        $id = $seller->getAccountId();
        $asset = Asset::createNonNativeAsset('STREAM', $id);
        StreamTestHelper::run(
            $this->testOn,
            static fn(StellarSDK $sdk, callable $send) => $sdk->offers()->forAccount($id)->stream(
                static fn(OfferResponse $offer) => $send([Asset::canonicalForm($offer->getSelling()), $offer->getAmount()]),
            ),
            function (callable $read) use ($seller, $asset): void {
                $this->sellOffer($seller, $asset);
                $this->assertSame([Asset::canonicalForm($asset), self::OFFER_AMOUNT], $read('STREAM sell offer'));
            },
        );
    }

    public function testStreamTrades(): void
    {
        $seller = $this->fundedStreamAccount();
        $buyer = $this->fundedStreamAccount();
        $id = $seller->getAccountId();
        $asset = Asset::createNonNativeAsset('STREAM', $id);
        $this->sellOffer($seller, $asset);
        StreamTestHelper::run(
            $this->testOn,
            static fn(StellarSDK $sdk, callable $send) => $sdk->trades()->forAccount($id)->stream(
                static fn(TradeResponse $trade) => $send([
                    [$trade->getBaseAccount(), $trade->getBaseAmount()],
                    [$trade->getCounterAccount(), $trade->getCounterAmount()],
                ]),
            ),
            function (callable $read) use ($buyer, $asset, $id): void {
                $this->submitStreamOperations(
                    $buyer,
                    (new ChangeTrustOperationBuilder($asset, self::OFFER_AMOUNT))->build(),
                    (new ManageBuyOfferOperationBuilder(Asset::native(), $asset, self::OFFER_AMOUNT, self::OFFER_PRICE))->build(),
                );
                $this->assertEqualsCanonicalizing(
                    [[$id, self::OFFER_AMOUNT], [$buyer->getAccountId(), self::OFFER_COST]],
                    $read('STREAM trade'),
                );
            },
        );
    }
}
