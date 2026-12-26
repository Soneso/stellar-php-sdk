<?php declare(strict_types=1);

// Copyright 2026 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDKTests\Integration;

use PHPUnit\Framework\TestCase;
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\SEP\KYCService\GetCustomerInfoField;
use Soneso\StellarSDK\SEP\KYCService\GetCustomerInfoRequest;
use Soneso\StellarSDK\SEP\KYCService\KYCService;
use Soneso\StellarSDK\SEP\KYCService\PutCustomerInfoRequest;
use Soneso\StellarSDK\SEP\TransferServerService\AnchorTransactionRequest;
use Soneso\StellarSDK\SEP\TransferServerService\DepositRequest;
use Soneso\StellarSDK\SEP\TransferServerService\TransferServerService;
use Soneso\StellarSDK\SEP\WebAuth\WebAuth;
use Soneso\StellarSDK\StellarSDK;
use Soneso\StellarSDKTests\TestUtils;

/**
 * Starts a deposit with testanchor.stellar.org and sends the customer data that the anchor asks for.
 */
class SEP006Test extends TestCase
{
    private const ANCHOR = 'testanchor.stellar.org';
    private const CUSTOMER_TYPE = 'sep6';
    /** Fields whose value needs a format. */
    private const FORMATTED_CUSTOMER_DATA = [
        'email_address' => 'jane@example.com',
        'birth_date' => '1990-01-01',
        'id_country_code' => 'USA',
        'id_issue_date' => '2020-01-01',
        'id_expiration_date' => '2040-01-01',
    ];

    public function testDepositWithCustomerData(): void
    {
        $user = KeyPair::random();
        $accountId = $user->getAccountId();
        // The anchor pays the deposit in the background, and one that it cannot pay holds up its queue. So the
        // account exists, and the asset is the native one, which needs no trustline.
        TestUtils::fundTestAccountAndAwaitVisibility($accountId, horizon: StellarSDK::getTestNetInstance());
        $jwt = WebAuth::fromDomain(self::ANCHOR, Network::testnet())->jwtToken($accountId, [$user]);
        $service = TransferServerService::fromDomain(self::ANCHOR);

        $depositAssets = $service->info()->depositAssets;
        $assetCode = 'native';
        $this->assertArrayHasKey($assetCode, $depositAssets);
        $asset = $depositAssets[$assetCode];
        $this->assertTrue($asset->enabled);
        $this->assertNotEmpty($asset->fundingMethods);
        $transactionId = $service->deposit(new DepositRequest(
            assetCode: $assetCode,
            account: $accountId,
            amount: (string) $asset->minAmount,
            jwt: $jwt,
            fundingMethod: $asset->fundingMethods[0],
        ))->id;
        $this->assertNotNull($transactionId);

        $transactionRequest = new AnchorTransactionRequest();
        $transactionRequest->id = $transactionId;
        $transactionRequest->jwt = $jwt;
        $transaction = $service->transaction($transactionRequest)->transaction;
        $this->assertSame([$transactionId, 'deposit'], [$transaction->id, $transaction->kind]);
        // The anchor moves from the first state to the second in the background.
        $this->assertContains($transaction->status, ['incomplete', 'pending_customer_info_update']);

        $kycService = KYCService::fromDomain(self::ANCHOR);
        $customerRequest = new GetCustomerInfoRequest();
        $customerRequest->transactionId = $transactionId;
        $customerRequest->type = self::CUSTOMER_TYPE;
        $customerRequest->jwt = $jwt;
        $customer = $kycService->getCustomerInfo($customerRequest);
        $this->assertSame('NEEDS_INFO', $customer->getStatus());
        // With the second state, the anchor requires fields that were optional before, so optional ones get a value too.
        $textFields = array_filter(
            $customer->getFields(),
            static fn(GetCustomerInfoField $field) => $field->getType() !== 'binary',
        );
        $this->assertNotEmpty($textFields);

        $customerData = new PutCustomerInfoRequest();
        $customerData->transactionId = $transactionId;
        $customerData->type = self::CUSTOMER_TYPE;
        $customerData->jwt = $jwt;
        foreach ($textFields as $name => $field) {
            $customerData->customFields[$name] =
                $field->getChoices()[0] ?? self::FORMATTED_CUSTOMER_DATA[$name] ?? 'Example';
        }
        $kycService->putCustomerInfo($customerData);
        TestUtils::awaitSame('ACCEPTED', static fn() => $kycService->getCustomerInfo($customerRequest)->getStatus());
    }
}
