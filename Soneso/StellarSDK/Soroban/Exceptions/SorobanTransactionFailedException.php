<?php declare(strict_types=1);

// Copyright 2026 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDK\Soroban\Exceptions;

use Soneso\StellarSDK\Soroban\Responses\GetTransactionResponse;

/**
 * A transaction failed on chain. Inspect the response and its result XDR.
 * The failure can belong to an automatic restore before the requested call.
 * AssembledTransaction::send(), signAndSend() and restoreFootprint() return
 * the FAILED response for the transaction they submit.
 */
class SorobanTransactionFailedException extends \Exception
{
    /**
     * @param string $message The exception message
     * @param GetTransactionResponse $response The failed transaction response
     */
    public function __construct(string $message, private readonly GetTransactionResponse $response) {
        parent::__construct($message);
    }

    /** @return GetTransactionResponse The failed transaction response */
    public function getResponse(): GetTransactionResponse {
        return $this->response;
    }
}
