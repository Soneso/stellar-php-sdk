<?php declare(strict_types=1);

// Copyright 2023 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDK\Soroban\Responses;

/**
 * Collection of SimulateTransactionResult objects
 *
 * @package Soneso\StellarSDK\Soroban\Responses
 */
class SimulateTransactionResults extends \IteratorIterator implements \Countable
{

    public function __construct(SimulateTransactionResult ...$responses)
    {
        parent::__construct(new \ArrayIterator($responses));
    }

    public function current(): SimulateTransactionResult
    {
        return parent::current();
    }

    public function add(SimulateTransactionResult $response)
    {
        $this->getInnerIterator()->append($response);
    }

    public function count(): int
    {
        return $this->getInnerIterator()->count();
    }

    /**
     * @return array<SimulateTransactionResult>
     */
    public function toArray() : array {
        /**
         * @var array<SimulateTransactionResult> $result
         */
        $result = array();
        foreach($this as $value) {
            array_push($result, $value);
        }
        return $result;
    }
}