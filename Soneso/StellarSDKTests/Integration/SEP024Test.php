<?php declare(strict_types=1);

// Copyright 2026 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDKTests\Integration;

use PHPUnit\Framework\TestCase;
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\SEP\Interactive\InteractiveService;
use Soneso\StellarSDK\SEP\Interactive\SEP24DepositRequest;
use Soneso\StellarSDK\SEP\Interactive\SEP24Transaction;
use Soneso\StellarSDK\SEP\Interactive\SEP24TransactionRequest;
use Soneso\StellarSDK\SEP\Interactive\SEP24TransactionsRequest;
use Soneso\StellarSDK\SEP\Interactive\SEP24WithdrawRequest;
use Soneso\StellarSDK\SEP\WebAuth\WebAuth;

/**
 * Starts an interactive deposit and withdrawal with testanchor.stellar.org.
 */
class SEP024Test extends TestCase
{
    private const ANCHOR = 'testanchor.stellar.org';

    public function testDepositAndWithdraw(): void
    {
        $user = KeyPair::random();
        $jwt = WebAuth::fromDomain(self::ANCHOR, Network::testnet())->jwtToken($user->getAccountId(), [$user]);
        $service = InteractiveService::fromDomain(self::ANCHOR);

        $info = $service->info();
        $assetCode = array_key_first($info->depositAssets);
        $this->assertTrue($info->depositAssets[$assetCode]->enabled);
        $this->assertArrayHasKey($assetCode, $info->withdrawAssets);
        $this->assertTrue($info->withdrawAssets[$assetCode]->enabled);

        $depositRequest = new SEP24DepositRequest();
        $depositRequest->jwt = $jwt;
        $depositRequest->assetCode = $assetCode;
        $depositRequest->amount = $info->depositAssets[$assetCode]->minAmount;
        $withdrawRequest = new SEP24WithdrawRequest();
        $withdrawRequest->jwt = $jwt;
        $withdrawRequest->assetCode = $assetCode;
        $withdrawRequest->amount = $info->withdrawAssets[$assetCode]->minAmount;
        $started = [
            'deposit' => $service->deposit($depositRequest),
            'withdrawal' => $service->withdraw($withdrawRequest),
        ];

        foreach ($started as $kind => $response) {
            $this->assertSame('interactive_customer_info_needed', $response->type);
            // The URL can hold a token, which a failure message would print.
            $this->assertSame('https', parse_url($response->url, PHP_URL_SCHEME));
            $this->assertNotEmpty(parse_url($response->url, PHP_URL_HOST));

            $transactionRequest = new SEP24TransactionRequest();
            $transactionRequest->jwt = $jwt;
            $transactionRequest->id = $response->id;
            $transaction = $service->transaction($transactionRequest)->transaction;
            $this->assertSame(
                [$response->id, $kind, 'incomplete'],
                [$transaction->id, $transaction->kind, $transaction->status],
            );
        }

        $transactionsRequest = new SEP24TransactionsRequest();
        $transactionsRequest->jwt = $jwt;
        $transactionsRequest->assetCode = $assetCode;
        $this->assertEqualsCanonicalizing(
            [$started['deposit']->id, $started['withdrawal']->id],
            array_map(
                static fn(SEP24Transaction $transaction) => $transaction->id,
                $service->transactions($transactionsRequest)->transactions,
            ),
        );
    }
}
