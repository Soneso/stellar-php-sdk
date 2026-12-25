<?php declare(strict_types=1);

// Copyright 2024 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDKTests\Integration;

use PHPUnit\Framework\TestCase;
use Soneso\StellarSDK\AccountFlag;
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\SEP\RegulatedAssets\RegulatedAssetsService;
use Soneso\StellarSDK\SEP\Toml\StellarToml;
use Soneso\StellarSDK\SetOptionsOperationBuilder;
use Soneso\StellarSDK\StellarSDK;
use Soneso\StellarSDK\TransactionBuilder;
use Soneso\StellarSDKTests\TestUtils;

class SEP008Test  extends TestCase
{
    use HorizonReads;

    public function testAuthorizationRequired(): void
    {
        $sdk = $this->sdkRepeatingStaleReads(StellarSDK::$TEST_NET_HORIZON_URL);
        $goatIssuerKp = KeyPair::random();
        $goatIssuerId = $goatIssuerKp->getAccountId();
        $jackIssuerId = KeyPair::random()->getAccountId();
        TestUtils::fundTestAccountAndAwaitVisibility($goatIssuerId, horizon: $sdk);
        TestUtils::fundTestAccountAndAwaitVisibility($jackIssuerId, horizon: $sdk);

        $flags = AccountFlag::AUTH_REQUIRED_FLAG | AccountFlag::AUTH_REVOCABLE_FLAG;
        $setFlagsOperation = (new SetOptionsOperationBuilder())->setSetFlags($flags)->build();
        $transaction = (new TransactionBuilder($sdk->requestAccount($goatIssuerId)))
            ->addOperation($setFlagsOperation)
            ->build();
        $transaction->sign($goatIssuerKp, Network::testnet());
        self::assertTrue($sdk->submitTransaction($transaction)->isSuccessful());

        $service = new RegulatedAssetsService(tomlData: new StellarToml(toml: <<<TOML
            VERSION="2.0.0"
            NETWORK_PASSPHRASE="Test SDF Network ; September 2015"

            [[CURRENCIES]]
            code="GOAT"
            issuer="$goatIssuerId"
            regulated=true
            approval_server="https://goat.io/tx_approve"

            [[CURRENCIES]]
            code="JACK"
            issuer="$jackIssuerId"
            regulated=true
            approval_server="https://jack.io/tx_approve"
            TOML));
        $service->sdk = $sdk;
        [$goatAsset, $jackAsset] = $service->regulatedAssets;
        self::assertTrue($service->authorizationRequired($goatAsset));
        self::assertFalse($service->authorizationRequired($jackAsset));
    }
}
