<?php declare(strict_types=1);

// Copyright 2026 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDK\Soroban\Exceptions;

use Soneso\StellarSDK\Soroban\Responses\SorobanRpcErrorResponse;

/**
 * The RPC server answered a request with a JSON-RPC error, so the request has no result.
 */
class SorobanRpcException extends \Exception
{
    /**
     * @param SorobanRpcErrorResponse $error The JSON-RPC error; its code becomes the exception code, 0 if it has none
     */
    public function __construct(private readonly SorobanRpcErrorResponse $error) {
        parent::__construct('JSON-RPC error ' . ($error->code ?? 'null') . ': ' . ($error->message ?? 'null'),
            $error->code ?? 0);
    }

    /** @return SorobanRpcErrorResponse The JSON-RPC error of the RPC server */
    public function getError(): SorobanRpcErrorResponse {
        return $this->error;
    }
}
