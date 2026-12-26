<?php declare(strict_types=1);

// Copyright 2021 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDKTests\Integration;

use PHPUnit\Framework\TestCase;
use Soneso\StellarSDKTests\TestUtils;
use Soneso\StellarSDK\Asset;
use Soneso\StellarSDK\CreateAccountOperationBuilder;
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\FeeBumpTransactionBuilder;
use Soneso\StellarSDK\MuxedAccount;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\Responses\Transaction\TransactionResponse;
use Soneso\StellarSDK\StellarSDK;
use Soneso\StellarSDK\TransactionBuilder;

class FeeBumpTransactionTest extends TestCase
{
    use HorizonReads;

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

    public function testFeeBumpTransaction(): void
    {
        $sourceKeyPair = KeyPair::random();
        $sourceId = $sourceKeyPair->getAccountId();
        TestUtils::fundTestAccountAndAwaitVisibility($sourceId, horizon: $this->sdk, useFuturenet: $this->testOn !== 'testnet');

        $destinationKeyPair = KeyPair::random();
        $destinationId = $destinationKeyPair->getAccountId();

        $payerKeyPair = KeyPair::random();
        $payerId = $payerKeyPair->getAccountId();
        TestUtils::fundTestAccountAndAwaitVisibility($payerId, horizon: $this->sdk, useFuturenet: $this->testOn !== 'testnet');

        $sourceAccount = $this->sdk->requestAccount($sourceId);
        $sourceBefore = $this->nativeStroops($sourceId);
        $payerBefore = $this->nativeStroops($payerId);
        $createAccountOp = (new CreateAccountOperationBuilder($destinationId, "10"))->build();
        $innerTx = (new TransactionBuilder($sourceAccount))
            ->addOperation($createAccountOp)
            ->build();
        $innerTx->sign($sourceKeyPair, $this->network);

        $feeBump = (new FeeBumpTransactionBuilder($innerTx))->setBaseFee(200)->setFeeAccount($payerId)->build();
        $feeBump->sign($payerKeyPair, $this->network);
        $response = $this->sdk->submitTransaction($feeBump);
        $this->assertTrue($response->isSuccessful());

        TestUtils::resultDeAndEncodingTest($this, $feeBump, $response);

        $transaction = $this->sdk->requestTransaction($response->getHash());
        $this->assertFeeBump($transaction, $sourceId, $payerId);
        // The payer covers the fee, so the source loses only what it sends.
        $this->assertSame($payerBefore - (int) $transaction->getFeeCharged(), $this->nativeStroops($payerId));
        $this->assertSame($sourceBefore - self::stroops('10'), $this->nativeStroops($sourceId));
        $this->assertSame('10.0000000', $this->balance($destinationId, Asset::native())->getBalance());
    }

    public function testFeeBumpTransactionMuxedAccounts(): void
    {

        $sourceKeyPair = KeyPair::random();
        $sourceId = $sourceKeyPair->getAccountId();
        TestUtils::fundTestAccountAndAwaitVisibility($sourceId, horizon: $this->sdk, useFuturenet: $this->testOn !== 'testnet');

        $destinationKeyPair = KeyPair::random();
        $destinationId = $destinationKeyPair->getAccountId();

        $payerKeyPair = KeyPair::random();
        $payerId = $payerKeyPair->getAccountId();
        TestUtils::fundTestAccountAndAwaitVisibility($payerId, horizon: $this->sdk, useFuturenet: $this->testOn !== 'testnet');

        $muxedSourceAccount = new MuxedAccount($sourceId, 97839283928292);
        $muxedPayerAccount = new MuxedAccount($payerId, 24242423737333);

        $sourceAccount = $this->sdk->requestAccount($sourceId);
        $sourceBefore = $this->nativeStroops($sourceId);
        $payerBefore = $this->nativeStroops($payerId);
        $createAccountOp = (new CreateAccountOperationBuilder($destinationId, "10"))->setMuxedSourceAccount($muxedSourceAccount)->build();
        $innerTx = (new TransactionBuilder($sourceAccount))
            ->addOperation($createAccountOp)
            ->build();
        $innerTx->sign($sourceKeyPair, $this->network);

        $feeBump = (new FeeBumpTransactionBuilder($innerTx))->setBaseFee(200)->setMuxedFeeAccount($muxedPayerAccount)->build();
        $feeBump->sign($payerKeyPair, $this->network);
        $response = $this->sdk->submitTransaction($feeBump);
        $this->assertTrue($response->isSuccessful());

        TestUtils::resultDeAndEncodingTest($this, $feeBump, $response);

        $transaction = $this->sdk->requestTransaction($response->getHash());
        $this->assertSame($muxedPayerAccount->getAccountId(), $transaction->getFeeAccountMuxed());
        $this->assertSame('24242423737333', $transaction->getFeeAccountMuxedId());
        $this->assertFeeBump($transaction, $sourceId, $payerId);
        // The payer covers the fee, so the source loses only what it sends.
        $this->assertSame($payerBefore - (int) $transaction->getFeeCharged(), $this->nativeStroops($payerId));
        $this->assertSame($sourceBefore - self::stroops('10'), $this->nativeStroops($sourceId));
        $this->assertSame('10.0000000', $this->balance($destinationId, Asset::native())->getBalance());
    }

    private function assertFeeBump(TransactionResponse $transaction, string $sourceId, string $payerId): void
    {
        $this->assertSame($payerId, $transaction->getFeeAccount());
        // The base fee of 200 counts for the one inner operation and once more for the fee bump.
        $this->assertSame('400', $transaction->getMaxFee());
        $this->assertSame($transaction->getResultXdr()->getFeeCharged()->toString(), $transaction->getFeeCharged());
        $this->assertLessThanOrEqual(400, (int) $transaction->getFeeCharged());

        $this->assertNotNull($transaction->getFeeBumpTransactionResponse());
        $innerTransaction = $transaction->getInnerTransactionResponse();
        $this->assertNotNull($innerTransaction);
        $this->assertSame($sourceId, $this->sdk->requestTransaction($innerTransaction->getHash())->getSourceAccount());
    }
}
