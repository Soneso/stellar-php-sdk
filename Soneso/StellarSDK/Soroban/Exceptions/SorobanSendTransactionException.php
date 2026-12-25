<?php declare(strict_types=1);

// Copyright 2026 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDK\Soroban\Exceptions;

use Soneso\StellarSDK\Soroban\Responses\SendTransactionResponse;

/**
 * The RPC did not confirm submission. Check the response status and RPC error
 * before deciding whether to rebuild the transaction or retry later.
 */
class SorobanSendTransactionException extends \Exception
{
    /**
     * @param string $message The exception message
     * @param SendTransactionResponse $response The original submission response
     */
    public function __construct(string $message, private readonly SendTransactionResponse $response) {
        parent::__construct($message);
    }

    /** @return SendTransactionResponse The original submission response */
    public function getResponse(): SendTransactionResponse {
        return $this->response;
    }
}
