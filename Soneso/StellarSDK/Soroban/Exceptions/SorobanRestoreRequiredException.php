<?php declare(strict_types=1);

// Copyright 2026 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDK\Soroban\Exceptions;

/**
 * The simulation requires archived ledger entries. Retry with restore: true
 * on a client that can sign the restore transaction.
 */
class SorobanRestoreRequiredException extends \Exception
{
}
