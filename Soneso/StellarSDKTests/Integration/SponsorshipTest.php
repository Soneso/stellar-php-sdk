<?php  declare(strict_types=1);

// Copyright 2021 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.


namespace Soneso\StellarSDKTests\Integration;

use PHPUnit\Framework\TestCase;
use Soneso\StellarSDKTests\TestUtils;
use Soneso\StellarSDK\Asset;
use Soneso\StellarSDK\BeginSponsoringFutureReservesOperationBuilder;
use Soneso\StellarSDK\ChangeTrustOperationBuilder;
use Soneso\StellarSDK\Claimant;
use Soneso\StellarSDK\CreateAccountOperationBuilder;
use Soneso\StellarSDK\CreateClaimableBalanceOperationBuilder;
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\EndSponsoringFutureReservesOperationBuilder;
use Soneso\StellarSDK\ManageDataOperationBuilder;
use Soneso\StellarSDK\ManageSellOfferOperationBuilder;
use Soneso\StellarSDK\Memo;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\PaymentOperationBuilder;
use Soneso\StellarSDK\Responses\Account\AccountSignerResponse;
use Soneso\StellarSDK\Responses\Operations\ManageDataOperationResponse;
use Soneso\StellarSDK\RevokeSponsorshipOperationBuilder;
use Soneso\StellarSDK\SetOptionsOperationBuilder;
use Soneso\StellarSDK\StellarSDK;
use Soneso\StellarSDK\TransactionBuilder;
use Soneso\StellarSDK\Xdr\XdrSignerKey;
use Soneso\StellarSDK\Xdr\XdrSignerKeyType;

class SponsorshipTest extends TestCase
{
    use HorizonReads;

    private string $testOn = 'testnet'; // 'futurenet'
    private Network $network;
    private StellarSDK $sdk;

    public function setUp(): void
    {
        if ($this->testOn === 'testnet') {
            $this->network = Network::testnet();
            $this->sdk = $this->sdkRepeatingStaleReads(StellarSDK::$TEST_NET_HORIZON_URL);
        } elseif ($this->testOn === 'futurenet') {
            $this->network = Network::futurenet();
            $this->sdk = $this->sdkRepeatingStaleReads(StellarSDK::$FUTURE_NET_HORIZON_URL);
        }
    }

    public function testSponsorship(): void
    {

        $masterAccountKeyPair = KeyPair::random();
        $masterAccountId = $masterAccountKeyPair->getAccountId();
        TestUtils::fundTestAccountAndAwaitVisibility($masterAccountId, horizon: $this->sdk, useFuturenet: $this->testOn !== 'testnet');

        $accountAKeyPair = KeyPair::random();
        $accountAId = $accountAKeyPair->getAccountId();

        $beginSponsoringBuilder = (new BeginSponsoringFutureReservesOperationBuilder($accountAId))->setSourceAccount($masterAccountId);
        $createAccountBuilder = new CreateAccountOperationBuilder($accountAId, "100");
        $dataName = "soneso";
        $dataValue = "is super";
        $manageDataBuilder = (new ManageDataOperationBuilder($dataName, $dataValue))->setSourceAccount($accountAId);
        $richAsset = Asset::createFromCanonicalForm("RICH:".$masterAccountId);
        $changeTrustBuilder = (new ChangeTrustOperationBuilder($richAsset, "100000"))->setSourceAccount($accountAId);
        $paymentBuilder = (new PaymentOperationBuilder($accountAId, $richAsset, "1000"));
        $manageSellOfferBuilder = (new ManageSellOfferOperationBuilder($richAsset, Asset::native(), "10", "2"))->setSourceAccount($accountAId);
        $claimant = new Claimant($masterAccountId, Claimant::predicateUnconditional());
        $claimants = array();
        array_push($claimants, $claimant);
        $createClaimBuilder = (new CreateClaimableBalanceOperationBuilder($claimants, $richAsset, "10"));
        $setOptionsBuilder = (new SetOptionsOperationBuilder())->setSourceAccount($accountAId);
        $signer = new XdrSignerKey();
        $signer->setType(new XdrSignerKeyType(XdrSignerKeyType::ED25519));
        $signer->setEd25519($masterAccountKeyPair->getPublicKey());
        $setOptionsBuilder->setSigner($signer, 1);
        $endSponsorshipBuilder = (new EndSponsoringFutureReservesOperationBuilder())->setSourceAccount($accountAId);
        $revokeAccountSpBuilder = (new RevokeSponsorshipOperationBuilder())->revokeAccountSponsorship($accountAId);
        $revokeDataSpBuilder = (new RevokeSponsorshipOperationBuilder())->revokeDataSponsorship($accountAId, $dataName);
        $revokeTrustlineSpBuilder = (new RevokeSponsorshipOperationBuilder())->revokeTrustlineSponsorship($accountAId, $richAsset);
        $revokeSignerSpBuilder = (new RevokeSponsorshipOperationBuilder())->revokeEd25519Signer($accountAId, $masterAccountId);

        $masterAccount = $this->sdk->requestAccount($masterAccountId);
        $transaction = (new TransactionBuilder($masterAccount))
            ->addOperation($beginSponsoringBuilder->build())
            ->addOperation($createAccountBuilder->build())
            ->addOperation($manageDataBuilder->build())
            ->addOperation($changeTrustBuilder->build())
            ->addOperation($paymentBuilder->build())
            ->addOperation($manageSellOfferBuilder->build())
            ->addOperation($createClaimBuilder->build())
            ->addOperation($setOptionsBuilder->build())
            ->addOperation($endSponsorshipBuilder->build())
            ->addOperation($revokeAccountSpBuilder->build())
            ->addOperation($revokeDataSpBuilder->build())
            ->addOperation($revokeTrustlineSpBuilder->build())
            ->addOperation($revokeSignerSpBuilder->build())
            ->addMemo(Memo::text("sponsor"))->build();

        $transaction->sign($masterAccountKeyPair, $this->network);
        $transaction->sign($accountAKeyPair, $this->network);

        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);

        $accountA = $this->sdk->requestAccount($accountAId);
        $this->assertNull($accountA->getSponsor());
        $this->assertNull($this->sdk->accounts()->accountData($accountAId, $dataName)->getSponsor());
        $this->assertNull($this->balance($accountAId, $richAsset)->getSponsor());
        $signers = $accountA->getSigners()->toArray();
        $signerIds = array_map(static fn(AccountSignerResponse $signer) => $signer->getKey(), $signers);
        $this->assertEqualsCanonicalizing([$accountAId, $masterAccountId], $signerIds);
        foreach ($signers as $signer) {
            $this->assertNull($signer->getSponsor());
        }

        $offers = $this->sdk->offers()->forAccount($accountAId)->execute()->getOffers()->toArray();
        $this->assertCount(1, $offers);
        $this->assertSame($masterAccountId, $offers[0]->getSponsor());
        $claimableBalances = $this->sdk->claimableBalances()->forClaimant($masterAccountId)->execute()
            ->getClaimableBalances()->toArray();
        $this->assertCount(1, $claimableBalances);
        $this->assertSame($masterAccountId, $claimableBalances[0]->getSponsor());

        // The offer and the claimable balance with its one claimant take one reserve each.
        $masterAccount = $this->sdk->requestAccount($masterAccountId);
        $this->assertSame([2, 0], [$masterAccount->getNumSponsoring(), $masterAccount->getNumSponsored()]);
        $this->assertSame([0, 1], [$accountA->getNumSponsoring(), $accountA->getNumSponsored()]);
    }

    public function testSponsoredDataEntryReportsSponsor(): void
    {
        $sponsorKeyPair = KeyPair::random();
        $sponsorId = $sponsorKeyPair->getAccountId();
        TestUtils::fundTestAccountAndAwaitVisibility($sponsorId, horizon: $this->sdk, useFuturenet: $this->testOn !== 'testnet');

        $accountKeyPair = KeyPair::random();
        $accountId = $accountKeyPair->getAccountId();
        TestUtils::fundTestAccountAndAwaitVisibility($accountId, horizon: $this->sdk, useFuturenet: $this->testOn !== 'testnet');

        $dataKey = "sponsoredKey";
        $dataValue = "sponsoredValue";
        $beginSponsoringBuilder = new BeginSponsoringFutureReservesOperationBuilder($accountId);
        $manageDataBuilder = (new ManageDataOperationBuilder($dataKey, $dataValue))->setSourceAccount($accountId);
        $endSponsorshipBuilder = (new EndSponsoringFutureReservesOperationBuilder())->setSourceAccount($accountId);

        $sponsorAccount = $this->sdk->requestAccount($sponsorId);
        $transaction = (new TransactionBuilder($sponsorAccount))
            ->addOperation($beginSponsoringBuilder->build())
            ->addOperation($manageDataBuilder->build())
            ->addOperation($endSponsorshipBuilder->build())
            ->build();
        $transaction->sign($sponsorKeyPair, $this->network);
        $transaction->sign($accountKeyPair, $this->network);

        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());

        $dataResponse = $this->sdk->accounts()->accountData($accountId, $dataKey);
        $this->assertSame($sponsorId, $dataResponse->getSponsor());
        $this->assertSame($dataValue, $dataResponse->getDecodedValue());
        $operations = $this->sdk->operations()->forTransaction($response->getHash())->execute()->getOperations()->toArray();
        $this->assertCount(3, $operations);
        $this->assertNull($operations[0]->getSponsor());
        $this->assertInstanceOf(ManageDataOperationResponse::class, $operations[1]);
        $this->assertSame($sponsorId, $operations[1]->getSponsor());
        $this->assertNull($operations[2]->getSponsor());
    }
}