<?php declare(strict_types=1);

// Copyright 2026 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDK\Soroban\Exceptions;

/**
 * Polling expired before the transaction outcome was known.
 * It can still succeed, so poll getTransaction with the hash before you send
 * a new transaction for the same call.
 */
class SorobanTransactionPendingException extends \Exception
{
    /**
     * @param string $message The exception message
     * @param string $transactionHash The submitted transaction hash
     */
    public function __construct(string $message, private readonly string $transactionHash) {
        parent::__construct($message);
    }

    /** @return string The submitted transaction hash */
    public function getTransactionHash(): string {
        return $this->transactionHash;
    }
}
