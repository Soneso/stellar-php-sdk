<?php declare(strict_types=1);

// Copyright 2026 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDKTests\Integration;

use Soneso\StellarSDK\Soroban\Responses\SendTransactionResponse;
use Soneso\StellarSDK\Soroban\SorobanServer;
use Soneso\StellarSDK\Transaction;

/**
 * RPC server that counts the transactions sent through it.
 */
final class SendCountingServer extends SorobanServer
{
    public int $sentTransactions = 0;

    public function sendTransaction(Transaction $transaction): SendTransactionResponse
    {
        $this->sentTransactions++;
        return parent::sendTransaction($transaction);
    }
}
