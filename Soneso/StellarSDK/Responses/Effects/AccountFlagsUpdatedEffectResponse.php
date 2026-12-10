<?php  declare(strict_types=1);

// Copyright 2021 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDK\Responses\Effects;

/**
 * Represents an account flags updated effect from the Stellar network
 *
 * This effect occurs when an account's authorization flags are modified.
 *
 * @package Soneso\StellarSDK\Responses\Effects
 * @see EffectResponse Base effect class
 * @see https://developers.stellar.org Stellar developer docs Horizon Effects API
 * @since 1.0.0
 */
class AccountFlagsUpdatedEffectResponse extends EffectResponse
{
    private ?bool $authRequired = null;
    private ?bool $authRevocable = null;
    private ?bool $authImmutable = null;

    /**
     * Checks if authorization is required for this account
     *
     * @return bool|null True if authorization is required, or null when Horizon did not send the flag
     */
    public function isAuthRequired(): ?bool
    {
        return $this->authRequired;
    }

    /**
     * Checks if authorization can be revoked for this account
     *
     * Horizon v30 does not deliver this flag because ingestion writes a different spelling than its response type reads.
     *
     * @return bool|null True if authorization is revocable, or null when Horizon did not send the flag
     */
    public function isAuthRevocable(): ?bool
    {
        return $this->authRevocable;
    }

    /**
     * Checks if this account's authorization flags are immutable
     *
     * @deprecated Horizon's response does not expose the immutable flag.
     *
     * @return bool|null True if flags cannot be changed, or null when Horizon did not send the flag
     */
    public function isAuthImmutable(): ?bool
    {
        return $this->authImmutable;
    }

    protected function loadFromJson(array $json) : void {
        $this->authRequired = array_key_exists('auth_required_flag', $json)
            ? $json['auth_required_flag'] : ($json['auth_required'] ?? null);
        $this->authRevocable = array_key_exists('auth_revokable_flag', $json)
            ? $json['auth_revokable_flag'] : ($json['auth_revocable'] ?? null);
        if (isset($json['auth_immutable'])) $this->authImmutable = $json['auth_immutable'];
        parent::loadFromJson($json);
    }

    public static function fromJson(array $jsonData) : AccountFlagsUpdatedEffectResponse {
        $result = new AccountFlagsUpdatedEffectResponse();
        $result->loadFromJson($jsonData);
        return $result;
    }
}