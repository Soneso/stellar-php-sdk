<?php declare(strict_types=1);

// Copyright 2021 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDKTests\Integration;

use DateTime;
use Soneso\StellarSDKTests\TestUtils;
use phpseclib3\Math\BigInteger;
use PHPUnit\Framework\TestCase;
use Soneso\StellarSDK\Asset;
use Soneso\StellarSDK\AssetTypeCreditAlphanum4;
use Soneso\StellarSDK\ChangeTrustOperationBuilder;
use Soneso\StellarSDK\CreateAccountOperationBuilder;
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\Exceptions\AccountRequiresMemoException;
use Soneso\StellarSDK\Exceptions\HorizonRequestException;
use Soneso\StellarSDK\LedgerBounds;
use Soneso\StellarSDK\ManageDataOperationBuilder;
use Soneso\StellarSDK\ManageSellOfferOperationBuilder;
use Soneso\StellarSDK\Memo;
use Soneso\StellarSDK\MuxedAccount;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\PathPaymentStrictReceiveOperationBuilder;
use Soneso\StellarSDK\PathPaymentStrictSendOperationBuilder;
use Soneso\StellarSDK\PaymentOperationBuilder;
use Soneso\StellarSDK\Responses\Operations\CreateAccountOperationResponse;
use Soneso\StellarSDK\Responses\Operations\OperationResponse;
use Soneso\StellarSDK\Responses\Operations\OperationsPageResponse;
use Soneso\StellarSDK\Responses\Operations\PaymentOperationResponse;
use Soneso\StellarSDK\Responses\Transaction\TransactionResponse;
use Soneso\StellarSDK\Responses\Transaction\TransactionsPageResponse;
use Soneso\StellarSDK\StellarSDK;
use Soneso\StellarSDK\TimeBounds;
use Soneso\StellarSDK\Transaction;
use Soneso\StellarSDK\TransactionBuilder;
use Soneso\StellarSDK\TransactionPreconditions;

class PaymentsTest extends TestCase
{
    use HorizonReads;
    use HorizonTestAccounts;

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

    /**
     * @param string $accountId Account whose payment history is searched
     * @param string $transactionHash Transaction that holds the payment
     * @return OperationResponse First operation of the transaction in the payment history
     */
    private function paymentInHistory(string $accountId, string $transactionHash): OperationResponse
    {
        $payments = $this->sdk->payments()->forAccount($accountId)->order('desc')->execute();
        foreach ($payments->getOperations() as $operation) {
            if ($operation->getTransactionHash() === $transactionHash) {
                return $operation;
            }
        }
        self::fail("The payment history of $accountId does not hold transaction $transactionHash");
    }

    public function testSendNativePayment(): void
    {

        $keyPairA = KeyPair::random();
        $accountAId = $keyPairA->getAccountId();
        TestUtils::fundTestAccountAndAwaitVisibility($accountAId, horizon: $this->sdk, useFuturenet: $this->testOn !== 'testnet');
        $accountA = $this->sdk->requestAccount($accountAId);

        $keyPairC = KeyPair::random();
        $accountCId = $keyPairC->getAccountId();

        $createAccountOperation = (new CreateAccountOperationBuilder($accountCId, "10"))->build();
        $transaction = (new TransactionBuilder($accountA))->addOperation($createAccountOperation)->build();
        $transaction->sign($keyPairA, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        // send 100 XLM payment form A to C
        $paymentOperation = (new PaymentOperationBuilder($accountCId, Asset::native(), "100"))->build();
        $transaction = (new TransactionBuilder($accountA))->addOperation($paymentOperation)->build();
        $transaction->sign($keyPairA, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $this->assertSame('110.0000000', $this->balance($accountCId, Asset::native())->getBalance());
        $this->assertSame($accountAId, $this->paymentInHistory($accountCId, $response->getHash())->getSourceAccount());
    }

    public function testSendNativePaymentWithPreconditions(): void
    {

        $keyPairA = KeyPair::random();
        $accountAId = $keyPairA->getAccountId();
        TestUtils::fundTestAccountAndAwaitVisibility($accountAId, horizon: $this->sdk, useFuturenet: $this->testOn !== 'testnet');
        $accountA = $this->sdk->requestAccount($accountAId);

        $keyPairC = KeyPair::random();
        $accountCId = $keyPairC->getAccountId();

        $createAccountOperation = (new CreateAccountOperationBuilder($accountCId, "10"))->build();
        $transaction = (new TransactionBuilder($accountA))->addOperation($createAccountOperation)->build();
        $transaction->sign($keyPairA, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $precond = new TransactionPreconditions();
        $minTime = time() - 300;
        $maxTime = time() + 300;
        $precond->setTimeBounds(new TimeBounds(
            (new DateTime)->setTimestamp($minTime),
            (new DateTime)->setTimestamp($maxTime),
        ));
        $minLedger = $response->getLedger();
        $maxLedger = $minLedger + 1000;
        $precond->setLedgerBounds(new LedgerBounds($minLedger, $maxLedger));
        // The network measures sequence age and ledger gap from the previous transaction, so the next ledger
        // has to be closed. This read waits for it: $this->sdk repeats it while the ledger is a 404.
        $this->sdk->requestLedger((string) ($minLedger + 1));
        $precond->setMinSeqAge(1);
        $precond->setMinSeqLedgerGap(1);
        $testSeqNr = $accountA->getSequenceNumber();
        $precond->setMinSeqNumber($testSeqNr);

        // send 100 XLM payment form A to C
        $paymentOperation = (new PaymentOperationBuilder($accountCId, Asset::native(), "100"))->build();
        $transaction = (new TransactionBuilder($accountA))->addOperation($paymentOperation)->setPreconditions($precond)->build();
        $transaction->sign($keyPairA, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $txHash = $response->getHash();
        $trans = $this->sdk->requestTransaction($txHash);
        $this->assertNotNull($trans->getPreconditions());
        $conds = $trans->getPreconditions();
        $this->assertNotNull($conds->getTimeBounds());
        $this->assertSame((string) $minTime, $conds->getTimeBounds()->getMinTime());
        $this->assertSame((string) $maxTime, $conds->getTimeBounds()->getMaxTime());
        $this->assertNotNull($conds->getLedgerBounds());
        $this->assertSame($minLedger, $conds->getLedgerBounds()->getMinLedger());
        $this->assertSame($maxLedger, $conds->getLedgerBounds()->getMaxLedger());
        $this->assertEquals($testSeqNr, new BigInteger($conds->getMinAccountSequence()));
        $this->assertEquals("1", $conds->getMinAccountSequenceAge());
        $this->assertEquals(1, $conds->getMinAccountSequenceLedgerGap());

        $this->assertSame('110.0000000', $this->balance($accountCId, Asset::native())->getBalance());
        $this->assertSame($accountAId, $this->paymentInHistory($accountCId, $txHash)->getSourceAccount());

        $accountA = $this->sdk->requestAccount($accountAId);
        $this->assertNotNull($accountA->getSequenceLedger());
        $this->assertNotNull($accountA->getSequenceTime());
    }

    public function testSendNativePaymentMuxedAccounts(): void
    {

        $keyPairA = KeyPair::random();
        $accountAId = $keyPairA->getAccountId();
        TestUtils::fundTestAccountAndAwaitVisibility($accountAId, horizon: $this->sdk, useFuturenet: $this->testOn !== 'testnet');
        $accountA = $this->sdk->requestAccount($accountAId);

        $keyPairC = KeyPair::random();
        $accountCId = $keyPairC->getAccountId();

        $createAccountOperation = (new CreateAccountOperationBuilder($accountCId, "10"))->build();
        $transaction = (new TransactionBuilder($accountA))->addOperation($createAccountOperation)->build();
        $transaction->sign($keyPairA, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        // send 100 XLM payment form A to C
        $muxedSource = new MuxedAccount($accountAId, 1909291282);
        $muxedDestination = new MuxedAccount($accountCId, 999919919);

        $paymentOperation = (PaymentOperationBuilder::forMuxedDestinationAccount($muxedDestination, Asset::native(), "100"))
            ->setMuxedSourceAccount($muxedSource)->build();
        $accountA->setMuxedAccountMed25519Id(888181818);
        $transaction = (new TransactionBuilder($accountA))->addOperation($paymentOperation)->build();
        $transaction->sign($keyPairA, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $transactionHash = $response->getHash();
        $this->assertTrue($response->isSuccessful());
        $expectedMuxed = $accountA->getMuxedAccount()->getAccountId();
        $this->assertSame($expectedMuxed, $response->getSourceAccountMuxed());
        $this->assertSame('888181818', $response->getSourceAccountMuxedId());
        $this->assertStringEndsWith('/accounts/' . $accountAId, $response->getLinks()->getAccount()->getHref());
        $this->assertStringEndsWith('/ledgers/' . $response->getLedger(), $response->getLinks()->getLedger()->getHref());

        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $this->assertSame('110.0000000', $this->balance($accountCId, Asset::native())->getBalance());
        $this->assertSame($accountAId, $this->paymentInHistory($accountCId, $transactionHash)->getSourceAccount());

        $response = $this->sdk->transactions()->forAccount($accountCId)->execute();
        $found = false;
        foreach ($response->getTransactions() as $transaction) {
            if($transaction->getHash() == $transactionHash) {
                $this->assertSame($expectedMuxed, $transaction->getSourceAccountMuxed());
                $this->assertSame('888181818', $transaction->getSourceAccountMuxedId());
                $this->assertStringEndsWith('/accounts/' . $accountAId, $transaction->getLinks()->getAccount()->getHref());
                $this->assertStringEndsWith('/ledgers/' . $transaction->getLedger(), $transaction->getLinks()->getLedger()->getHref());
                $found = true;
                break;
            }
        }
        $this->assertTrue($found);
        $operations = $this->sdk->operations()->forTransaction($transactionHash)->includeTransactions(true)->execute();
        $this->assertSame(1, $operations->getOperations()->count());
        $joined = $operations->getOperations()->toArray()[0]->getTransaction();
        $this->assertNotNull($joined);
        $this->assertSame($expectedMuxed, $joined->getSourceAccountMuxed());
        $this->assertSame('888181818', $joined->getSourceAccountMuxedId());
    }

    public function testSendNativePaymentWithMaxOperationFee(): void
    {

        $keyPairA = KeyPair::random();
        $accountAId = $keyPairA->getAccountId();
        TestUtils::fundTestAccountAndAwaitVisibility($accountAId, horizon: $this->sdk, useFuturenet: $this->testOn !== 'testnet');
        $accountA = $this->sdk->requestAccount($accountAId);

        $keyPairC = KeyPair::random();
        $accountCId = $keyPairC->getAccountId();

        $createAccountOperation = (new CreateAccountOperationBuilder($accountCId, "10"))->build();
        $transaction = (new TransactionBuilder($accountA))->addOperation($createAccountOperation)->build();
        $transaction->sign($keyPairA, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());

        // send 100 XLM payment form A to C
        $paymentOperation = (new PaymentOperationBuilder($accountCId, Asset::native(), "100"))->build();
        $transaction = (new TransactionBuilder($accountA))
            ->addOperation($paymentOperation)
            ->setMaxOperationFee(300)
            ->build();
        $transaction->sign($keyPairA, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);
        $this->assertSame('300', $response->getMaxFee());
        $this->assertSame($response->getResultXdr()->getFeeCharged()->toString(), $response->getFeeCharged());
        $this->assertLessThanOrEqual(300, (int) $response->getFeeCharged());

        $this->assertSame('110.0000000', $this->balance($accountCId, Asset::native())->getBalance());
        $this->assertSame($accountAId, $this->paymentInHistory($accountCId, $response->getHash())->getSourceAccount());
    }

    public function testSendNonNativePayment() {

        $keyPairA = KeyPair::random();
        $accountAId = $keyPairA->getAccountId();
        TestUtils::fundTestAccountAndAwaitVisibility($accountAId, horizon: $this->sdk, useFuturenet: $this->testOn !== 'testnet');
        $accountA = $this->sdk->requestAccount($accountAId);

        $keyPairB = KeyPair::random();
        $keyPairC = KeyPair::random();
        $accountBId = $keyPairB->getAccountId();
        $accountCId = $keyPairC->getAccountId();

        $createAccountBOperation = (new CreateAccountOperationBuilder($accountBId, "10"))->build();
        $createAccountCOperation = (new CreateAccountOperationBuilder($accountCId, "10"))->build();
        $transaction = (new TransactionBuilder($accountA))
            ->addOperation($createAccountBOperation)
            ->addOperation($createAccountCOperation)
            ->build();
        $transaction->sign($keyPairA, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $iomAsset = new AssetTypeCreditAlphanum4("IOM", $accountAId);
        $changeTrustBOperation = (new ChangeTrustOperationBuilder($iomAsset, "200999"))
            ->setSourceAccount($accountBId)->build();
        $changeTrustCOperation = (new ChangeTrustOperationBuilder($iomAsset, "200999"))
            ->setSourceAccount($accountCId)->build();
        $transaction = (new TransactionBuilder($accountA))
            ->addOperation($changeTrustBOperation)
            ->addOperation($changeTrustCOperation)
            ->build();
        $transaction->sign($keyPairA, $this->network);
        $transaction->sign($keyPairB, $this->network);
        $transaction->sign($keyPairC, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        // send 100 IOM non native payment from A to C
        $paymentOperation = (new PaymentOperationBuilder($accountCId, $iomAsset, "100"))->build();
        $transaction = (new TransactionBuilder($accountA))
            ->addOperation($paymentOperation)
            ->build();
        $transaction->sign($keyPairA, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $this->assertSame('100.0000000', $this->balance($accountCId, $iomAsset)->getBalance());
        $accountC = $this->sdk->requestAccount($accountCId);

        // send 50.9 IOM non native payment from C to B
        $paymentOperation = (new PaymentOperationBuilder($accountBId, $iomAsset, "50.9"))->build();
        $transaction = (new TransactionBuilder($accountC))
            ->addOperation($paymentOperation)
            ->build();
        $transaction->sign($keyPairC, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $this->assertSame('50.9000000', $this->balance($accountBId, $iomAsset)->getBalance());
        $this->assertSame('49.1000000', $this->balance($accountCId, $iomAsset)->getBalance());
    }

    public function testSendNonNativePaymentMuxedAccounts() {

        $keyPairA = KeyPair::random();
        $accountAId = $keyPairA->getAccountId();
        TestUtils::fundTestAccountAndAwaitVisibility($accountAId, horizon: $this->sdk, useFuturenet: $this->testOn !== 'testnet');
        $accountA = $this->sdk->requestAccount($accountAId);

        $keyPairB = KeyPair::random();
        $keyPairC = KeyPair::random();
        $accountBId = $keyPairB->getAccountId();
        $accountCId = $keyPairC->getAccountId();

        $muxedBAccount = new MuxedAccount($accountBId, 1012929292);
        $muxedAAccount = new MuxedAccount($accountAId, 9999999999);
        $muxedCAccount = new MuxedAccount($accountCId, 5353535353);

        $createAccountBOperation = (new CreateAccountOperationBuilder($accountBId, "10"))
            ->setMuxedSourceAccount($muxedAAccount)->build();
        $createAccountCOperation = (new CreateAccountOperationBuilder($accountCId, "10"))
            ->setMuxedSourceAccount($muxedAAccount)->build();
        $accountA->setMuxedAccountMed25519Id(9999999999);
        $transaction = (new TransactionBuilder($accountA))
            ->addOperation($createAccountBOperation)
            ->addOperation($createAccountCOperation)
            ->build();
        $transaction->sign($keyPairA, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $iomAsset = new AssetTypeCreditAlphanum4("IOM", $accountAId);
        $changeTrustBOperation = (new ChangeTrustOperationBuilder($iomAsset, "200999"))
            ->setMuxedSourceAccount($muxedBAccount)->build();
        $changeTrustCOperation = (new ChangeTrustOperationBuilder($iomAsset, "200999"))
            ->setMuxedSourceAccount($muxedCAccount)->build();
        $transaction = (new TransactionBuilder($accountA))
            ->addOperation($changeTrustBOperation)
            ->addOperation($changeTrustCOperation)
            ->build();
        $transaction->sign($keyPairA, $this->network);
        $transaction->sign($keyPairB, $this->network);
        $transaction->sign($keyPairC, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        // send 100 IOM non native payment from A to C
        $paymentOperation = (PaymentOperationBuilder::forMuxedDestinationAccount($muxedCAccount, $iomAsset, "100"))->build();
        $transaction = (new TransactionBuilder($accountA))
            ->addOperation($paymentOperation)
            ->build();
        $transaction->sign($keyPairA, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $this->assertSame('100.0000000', $this->balance($accountCId, $iomAsset)->getBalance());
        $accountC = $this->sdk->requestAccount($accountCId);

        // send 50.9 IOM non native payment from C to B
        $paymentOperation = (PaymentOperationBuilder::forMuxedDestinationAccount($muxedBAccount, $iomAsset, "50.9"))->build();
        $accountC->setMuxedAccountMed25519Id(5353535353);
        $transaction = (new TransactionBuilder($accountC))
            ->addOperation($paymentOperation)
            ->build();
        $transaction->sign($keyPairC, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $this->assertSame('50.9000000', $this->balance($accountBId, $iomAsset)->getBalance());
        $this->assertSame('49.1000000', $this->balance($accountCId, $iomAsset)->getBalance());
    }

    public function testPaymentStrictSendReceive()
    {

        $keyPairA = KeyPair::random();
        $accountAId = $keyPairA->getAccountId();
        TestUtils::fundTestAccountAndAwaitVisibility($accountAId, horizon: $this->sdk, useFuturenet: $this->testOn !== 'testnet');
        $accountA = $this->sdk->requestAccount($accountAId);

        $keyPairB = KeyPair::random();
        $keyPairC = KeyPair::random();
        $keyPairD = KeyPair::random();
        $keyPairE = KeyPair::random();
        $accountBId = $keyPairB->getAccountId();
        $accountCId = $keyPairC->getAccountId();
        $accountDId = $keyPairD->getAccountId();
        $accountEId = $keyPairE->getAccountId();

        $transaction = (new TransactionBuilder($accountA))
            ->addOperation((new CreateAccountOperationBuilder($accountBId, "10"))->build())
            ->addOperation((new CreateAccountOperationBuilder($accountCId, "10"))->build())
            ->addOperation((new CreateAccountOperationBuilder($accountDId, "10"))->build())
            ->addOperation((new CreateAccountOperationBuilder($accountEId, "10"))->build())
            ->build();
        $transaction->sign($keyPairA, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());

        $accountB = $this->sdk->requestAccount($accountBId);
        $accountC = $this->sdk->requestAccount($accountCId);
        $accountD = $this->sdk->requestAccount($accountDId);
        $accountE = $this->sdk->requestAccount($accountEId);

        $iomAsset = new AssetTypeCreditAlphanum4("IOM", $accountAId);
        $ecoAsset = new AssetTypeCreditAlphanum4("ECO", $accountAId);
        $moonAsset = new AssetTypeCreditAlphanum4("MOON", $accountAId);

        $ctIOMOp = new ChangeTrustOperationBuilder($iomAsset, "200999");
        $ctECOOp = new ChangeTrustOperationBuilder($ecoAsset, "200999");
        $ctMOONOp = new ChangeTrustOperationBuilder($moonAsset, "200999");

        $transaction = (new TransactionBuilder($accountC))->addOperation($ctIOMOp->build())->build();
        $transaction->sign($keyPairC, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $transaction = (new TransactionBuilder($accountB))
            ->addOperation($ctIOMOp->build())
            ->addOperation($ctECOOp->build())->build();
        $transaction->sign($keyPairB, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());

        $transaction = (new TransactionBuilder($accountD))
            ->addOperation($ctECOOp->build())
            ->addOperation($ctMOONOp->build())->build();
        $transaction->sign($keyPairD, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $transaction = (new TransactionBuilder($accountE))->addOperation($ctMOONOp->build())->build();
        $transaction->sign($keyPairE, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $transaction = (new TransactionBuilder($accountA))
            ->addOperation((new PaymentOperationBuilder($accountCId, $iomAsset, "100"))->build())
            ->addOperation((new PaymentOperationBuilder($accountBId, $iomAsset, "100"))->build())
            ->addOperation((new PaymentOperationBuilder($accountBId, $ecoAsset, "100"))->build())
            ->addOperation((new PaymentOperationBuilder($accountDId, $moonAsset, "100"))->build())
            ->build();
        $transaction->sign($keyPairA, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $sellOfferOp = (new ManageSellOfferOperationBuilder($ecoAsset, $iomAsset, "100", "0.5"))->build();
        $transaction = (new TransactionBuilder($accountB))->addOperation($sellOfferOp)->build();
        $transaction->sign($keyPairB, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $sellOfferOp = (new ManageSellOfferOperationBuilder($moonAsset, $ecoAsset, "100", "0.5"))->build();
        $transaction = (new TransactionBuilder($accountD))->addOperation($sellOfferOp)->build();
        $transaction->sign($keyPairD, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $destinationAssets = [$moonAsset];
        $strictSendPaths = $this->sdk->findStrictSendPaths()
            ->forSourceAsset($iomAsset)
            ->forSourceAmount("10")
            ->forDestinationAccount($accountEId)
            ->execute();
        $alternatePaths = $this->sdk->findStrictSendPaths()
            ->forSourceAsset($iomAsset)
            ->forSourceAmount("10")
            ->forDestinationAssets($destinationAssets)
            ->execute();
        $this->assertEquals($strictSendPaths->getPaths()->toArray(), $alternatePaths->getPaths()->toArray());
        $this->assertTrue($strictSendPaths->getPaths()->count() > 0);
        $pathArr = array();
        foreach($strictSendPaths->getPaths() as $path) {
            $this->assertSame('40.0000000', $path->getDestinationAmount());
            $this->assertTrue($path->getDestinationAssetType() == "credit_alphanum4");
            $this->assertTrue($path->getDestinationAssetCode() == "MOON");
            $this->assertTrue($path->getDestinationAssetIssuer() == $accountAId);
            $this->assertSame('10.0000000', $path->getSourceAmount());
            $this->assertTrue($path->getSourceAssetType() == "credit_alphanum4");
            $this->assertTrue($path->getSourceAssetCode() == "IOM");
            $this->assertTrue($path->getSourceAssetIssuer() == $accountAId);
            $this->assertTrue($path->getPath()->count() > 0);
            $found = false;
            foreach($path->getPath() as $pathAsset) {
                if (!$found && $pathAsset instanceof AssetTypeCreditAlphanum4 && $pathAsset->getCode() == $ecoAsset->getCode()) {
                    $found = true;
                }
                $this->assertTrue($found);
                array_push($pathArr, $pathAsset);
            }
            break;
        }

        $strictSendOp = (new PathPaymentStrictSendOperationBuilder($iomAsset, "10", $accountEId, $moonAsset, "38"))
            ->setPath($pathArr)
            ->build();
        $transaction = (new TransactionBuilder($accountC))->addOperation($strictSendOp)->build();
        $transaction->sign($keyPairC, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $this->assertSame('40.0000000', $this->balance($accountEId, $moonAsset)->getBalance());

        $sourceAssets = [$iomAsset];
        $strictReceivePaths = $this->sdk->findStrictReceivePaths()
            ->forDestinationAsset($moonAsset)
            ->forDestinationAmount("8")
            ->forSourceAssets($sourceAssets)
            ->execute();
        $alternatePaths = $this->sdk->findStrictReceivePaths()
            ->forDestinationAsset($moonAsset)
            ->forDestinationAmount("8")
            ->forSourceAccount($accountCId)
            ->execute();
        $this->assertEquals($strictReceivePaths->getPaths()->toArray(), $alternatePaths->getPaths()->toArray());
        $this->assertTrue($strictReceivePaths->getPaths()->count() > 0);

        $pathArr = array();
        foreach($strictReceivePaths->getPaths() as $path) {
            $this->assertSame('8.0000000', $path->getDestinationAmount());
            $this->assertTrue($path->getDestinationAssetType() == "credit_alphanum4");
            $this->assertTrue($path->getDestinationAssetCode() == "MOON");
            $this->assertTrue($path->getDestinationAssetIssuer() == $accountAId);
            $this->assertSame('2.0000000', $path->getSourceAmount());
            $this->assertTrue($path->getSourceAssetType() == "credit_alphanum4");
            $this->assertTrue($path->getSourceAssetCode() == "IOM");
            $this->assertTrue($path->getSourceAssetIssuer() == $accountAId);
            $this->assertTrue($path->getPath()->count() > 0);
            $found = false;
            foreach($path->getPath() as $pathAsset) {
                if (!$found && $pathAsset instanceof AssetTypeCreditAlphanum4 && $pathAsset->getCode() == $ecoAsset->getCode()) {
                    $found = true;
                }
                $this->assertTrue($found);
                array_push($pathArr, $pathAsset);
            }
            break;
        }

        $strictReceiveOp = (new PathPaymentStrictReceiveOperationBuilder($iomAsset, "2", $accountEId, $moonAsset, "8"))
            ->setPath($pathArr)
            ->build();
        $transaction = (new TransactionBuilder($accountC))->addOperation($strictReceiveOp)->build();
        $transaction->sign($keyPairC, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $this->assertSame('48.0000000', $this->balance($accountEId, $moonAsset)->getBalance());
    }

    public function testPaymentStrictSendReceiveMuxedAccounts()
    {

        $keyPairA = KeyPair::random();
        $accountAId = $keyPairA->getAccountId();
        TestUtils::fundTestAccountAndAwaitVisibility($accountAId, horizon: $this->sdk, useFuturenet: $this->testOn !== 'testnet');
        $accountA = $this->sdk->requestAccount($accountAId);

        $keyPairB = KeyPair::random();
        $keyPairC = KeyPair::random();
        $keyPairD = KeyPair::random();
        $accountBId = $keyPairB->getAccountId();
        $accountCId = $keyPairC->getAccountId();
        $accountDId = $keyPairD->getAccountId();

        $muxedAAccount = new MuxedAccount($accountAId, 111111111111);
        $muxedBAccount = new MuxedAccount($accountBId, 222222222222);
        $muxedCAccount = new MuxedAccount($accountCId, 333333333333);
        $muxedDAccount = new MuxedAccount($accountDId, 444444444444);

        $transaction = (new TransactionBuilder($accountA))
            ->addOperation((new CreateAccountOperationBuilder($accountBId, "10"))->setMuxedSourceAccount($muxedAAccount)->build())
            ->addOperation((new CreateAccountOperationBuilder($accountCId, "10"))->setMuxedSourceAccount($muxedAAccount)->build())
            ->addOperation((new CreateAccountOperationBuilder($accountDId, "10"))->setMuxedSourceAccount($muxedAAccount)->build())
            ->build();
        $transaction->sign($keyPairA, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $accountB = $this->sdk->requestAccount($accountBId);
        $accountC = $this->sdk->requestAccount($accountCId);
        $accountD = $this->sdk->requestAccount($accountDId);

        $iomAsset = new AssetTypeCreditAlphanum4("IOM", $accountAId);
        $ecoAsset = new AssetTypeCreditAlphanum4("ECO", $accountAId);

        $ctIOMOp = new ChangeTrustOperationBuilder($iomAsset, "200999");
        $ctECOOp = new ChangeTrustOperationBuilder($ecoAsset, "200999");

        $transaction = (new TransactionBuilder($accountC))->addOperation($ctIOMOp->build())->build();
        $transaction->sign($keyPairC, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $transaction = (new TransactionBuilder($accountB))
            ->addOperation($ctIOMOp->build())
            ->addOperation($ctECOOp->build())->build();
        $transaction->sign($keyPairB, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $transaction = (new TransactionBuilder($accountD))
            ->addOperation($ctECOOp->build())->build();
        $transaction->sign($keyPairD, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());

        $transaction = (new TransactionBuilder($accountA))
            ->addOperation((PaymentOperationBuilder::forMuxedDestinationAccount($muxedCAccount, $iomAsset, "100"))->build())
            ->addOperation((PaymentOperationBuilder::forMuxedDestinationAccount($muxedBAccount, $iomAsset, "100"))->build())
            ->addOperation((PaymentOperationBuilder::forMuxedDestinationAccount($muxedBAccount, $ecoAsset, "100"))->build())
            ->addOperation((PaymentOperationBuilder::forMuxedDestinationAccount($muxedDAccount, $ecoAsset, "100"))->build())
            ->build();
        $transaction->sign($keyPairA, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $this->assertSame('100.0000000', $this->balance($accountDId, $ecoAsset)->getBalance());

        $sellOfferOp = (new ManageSellOfferOperationBuilder($ecoAsset, $iomAsset, "30", "0.5"))
            ->setMuxedSourceAccount($muxedBAccount)->build();
        $transaction = (new TransactionBuilder($accountB))->addOperation($sellOfferOp)->build();
        $transaction->sign($keyPairB, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $strictSendOp = (PathPaymentStrictSendOperationBuilder::forMuxedDestinationAccount($iomAsset, "10", $muxedDAccount, $ecoAsset, "18"))
            ->setMuxedSourceAccount($muxedCAccount)
            ->build();
        $transaction = (new TransactionBuilder($accountC))->addOperation($strictSendOp)->build();
        $transaction->sign($keyPairC, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $this->assertSame('120.0000000', $this->balance($accountDId, $ecoAsset)->getBalance());

        $strictReceiveOp = (PathPaymentStrictReceiveOperationBuilder::forMuxedDestinationAccount($iomAsset, "2", $muxedDAccount, $ecoAsset, "3"))
            ->setMuxedSourceAccount($muxedCAccount)
            ->build();
        $transaction = (new TransactionBuilder($accountC))->addOperation($strictReceiveOp)->build();
        $transaction->sign($keyPairC, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $this->assertSame('123.0000000', $this->balance($accountDId, $ecoAsset)->getBalance());
    }

    public function testQueryPayments()
    {

        $keyPairA = KeyPair::random();
        $accountAId = $keyPairA->getAccountId();
        TestUtils::fundTestAccountAndAwaitVisibility($accountAId, horizon: $this->sdk, useFuturenet: $this->testOn !== 'testnet');
        $accountA = $this->sdk->requestAccount($accountAId);

        $keyPairB = KeyPair::random();
        $keyPairC = KeyPair::random();
        $keyPairD = KeyPair::random();
        $accountBId = $keyPairB->getAccountId();
        $accountCId = $keyPairC->getAccountId();
        $accountDId = $keyPairD->getAccountId();

        $transaction = (new TransactionBuilder($accountA))
            ->addOperation((new CreateAccountOperationBuilder($accountBId, "10"))->build())
            ->addOperation((new CreateAccountOperationBuilder($accountCId, "10"))->build())
            ->addOperation((new CreateAccountOperationBuilder($accountDId, "10"))->build())
            ->build();
        $transaction->sign($keyPairA, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        $createAccTransactionHash = $response->getHash();

        $transaction = (new TransactionBuilder($accountA))
            ->addOperation((new PaymentOperationBuilder($accountBId, Asset::native(),"10"))->build())
            ->addOperation((new PaymentOperationBuilder($accountCId, Asset::native(),"10"))->build())
            ->addOperation((new PaymentOperationBuilder($accountDId, Asset::native(),"10"))->build())
            ->build();
        $transaction->sign($keyPairA, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        $paymentTransactionHash = $response->getHash();

        $this->assertInstanceOf(
            CreateAccountOperationResponse::class,
            $this->paymentInHistory($accountAId, $createAccTransactionHash),
        );
        $this->assertInstanceOf(
            PaymentOperationResponse::class,
            $this->paymentInHistory($accountAId, $paymentTransactionHash),
        );
        $payments = $this->sdk->payments()->forTransaction($createAccTransactionHash)->order("desc")->execute();
        $this->assertTrue($payments->getOperations()->count() > 0);
        $payments = $this->sdk->payments()->forTransaction($paymentTransactionHash)->order("desc")->execute();
        $this->assertTrue($payments->getOperations()->count() > 0);
        $transactionResponse = $this->sdk->requestTransaction($paymentTransactionHash);
        $this->assertNotNull($transactionResponse->getLedger());
        $payments = $this->sdk->payments()->forLedger(strval($transactionResponse->getLedger()))->order("desc")->execute();
        $this->assertTrue($payments->getOperations()->count() > 0);
    }

    public function testFailedPaymentInHistory(): void
    {
        $sender = $this->fundedAccount();
        $senderId = $sender->getAccountId();
        $recipientId = $this->fundedAccount()->getAccountId();

        // Both payments use this object, because a read after the failed one can return the old sequence number.
        $account = $this->sdk->requestAccount($senderId);
        $signedPayment = function (string $amount) use ($account, $sender, $recipientId): Transaction {
            $payment = (new PaymentOperationBuilder($recipientId, Asset::native(), $amount))->build();
            $transaction = (new TransactionBuilder($account))->addOperation($payment)->build();
            $transaction->sign($sender, $this->network);
            return $transaction;
        };
        // Friendbot funds an account with 10,000 XLM.
        $failedPayment = $signedPayment('20000');
        try {
            $this->sdk->submitTransaction($failedPayment);
            $this->fail('HorizonRequestException was not thrown');
        } catch (HorizonRequestException $e) {
            $extras = $e->getHorizonErrorResponse()?->getExtras();
            $this->assertSame('tx_failed', $extras?->getResultCodesTransaction());
            $this->assertSame(['op_underfunded'], $extras->getResultCodesOperation());
        }
        $failed = bin2hex($failedPayment->hash($this->network));
        $response = $this->sdk->submitTransaction($signedPayment('1'));
        $this->assertTrue($response->isSuccessful());
        $successful = $response->getHash();

        $transactions = static fn(TransactionsPageResponse $page): array => array_map(
            static fn(TransactionResponse $transaction) => [$transaction->getHash(), $transaction->isSuccessful()],
            $page->getTransactions()->toArray(),
        );
        $operations = static fn(OperationsPageResponse $page): array => array_map(
            static fn(OperationResponse $operation) => [$operation->getTransactionHash(), $operation->isTransactionSuccessful()],
            $page->getOperations()->toArray(),
        );
        $lists = [
            [$this->sdk->transactions(), $transactions],
            [$this->sdk->operations(), $operations],
            [$this->sdk->payments(), $operations],
        ];
        foreach ($lists as [$request, $entries]) {
            $request->forAccount($senderId);
            // The first entry is the funding of the account.
            $history = static fn() => array_slice($entries($request->execute()), 1);
            TestUtils::awaitSame([[$successful, true]], $history);
            $request->includeFailed(true);
            TestUtils::awaitSame([[$failed, false], [$successful, true]], $history);
        }
    }

    public function testCheckMemoRequirements(): void
    {

        $keyPairA = KeyPair::random();
        $accountAId = $keyPairA->getAccountId();
        $keyPairB = KeyPair::random();
        $accountBId = $keyPairB->getAccountId();

        TestUtils::fundTestAccountAndAwaitVisibility($accountAId, horizon: $this->sdk, useFuturenet: $this->testOn !== 'testnet');
        TestUtils::fundTestAccountAndAwaitVisibility($accountBId, horizon: $this->sdk, useFuturenet: $this->testOn !== 'testnet');

        $accountA = $this->sdk->requestAccount($accountAId);
        $accountB = $this->sdk->requestAccount($accountBId);

        $key = "config.memo_required";
        $value = "1";
        $manageDataOperation = (new ManageDataOperationBuilder($key, $value))->build();
        $transaction = (new TransactionBuilder($accountB))
            ->addOperation($manageDataOperation)
            ->build();

        $transaction->sign($keyPairB, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());

        $paymentOperation = (new PaymentOperationBuilder($accountBId, Asset::native(), "100"))->build();
        $transaction = (new TransactionBuilder($accountA))->addOperation($paymentOperation)->build();

        $destination = $this->sdk->checkMemoRequired($transaction);

        $this->assertTrue($destination == $accountBId);

        try {
            $this->sdk->submitTransaction($transaction);
            $this->fail('AccountRequiresMemoException was not thrown');
        } catch (AccountRequiresMemoException $e) {
            $this->assertSame($accountBId, $e->getAccountId());
            $this->assertSame(0, $e->getOperationIndex());
        }

        // build() advanced the sequence number held by the local account object, so reload it.
        $accountA = $this->sdk->requestAccount($accountAId);
        $paymentOperation = (new PaymentOperationBuilder($accountBId, Asset::native(), "100"))->build();
        $transaction = (new TransactionBuilder($accountA))
            ->addOperation($paymentOperation)
            ->addMemo(Memo::text("sep-29"))
            ->build();
        $transaction->sign($keyPairA, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());

        // The network itself does not enforce SEP-0029, so the memo-less payment goes
        // through once the check is skipped.
        $accountA = $this->sdk->requestAccount($accountAId);
        $paymentOperation = (new PaymentOperationBuilder($accountBId, Asset::native(), "100"))->build();
        $transaction = (new TransactionBuilder($accountA))->addOperation($paymentOperation)->build();
        $transaction->sign($keyPairA, $this->network);
        $response = $this->sdk->submitTransaction($transaction, skipMemoRequiredCheck: true);
        $this->assertTrue($response->isSuccessful());
    }
}
