<?php declare(strict_types=1);

// Copyright 2026 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDK\Soroban\Exceptions;

/**
 * Unsigned account authorizations block signing. Use needsNonInvokerSigningBy()
 * to identify signers and collect their signatures with signAuthEntries().
 */
class SorobanSignaturesRequiredException extends \Exception
{
}
