<?php declare(strict_types=1);

// Copyright 2021 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDKTests\Integration;

use PHPUnit\Framework\TestCase;
use Soneso\StellarSDKTests\TestUtils;
use Soneso\StellarSDK\Asset;
use Soneso\StellarSDK\Claimant;
use Soneso\StellarSDK\ClaimClaimableBalanceOperationBuilder;
use Soneso\StellarSDK\CreateClaimableBalanceOperationBuilder;
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\Crypto\StrKey;
use Soneso\StellarSDK\Exceptions\HorizonRequestException;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\Responses\ClaimableBalances\ClaimantPredicateResponse;
use Soneso\StellarSDK\Responses\ClaimableBalances\ClaimantPredicatesResponse;
use Soneso\StellarSDK\Responses\ClaimableBalances\ClaimantResponse;
use Soneso\StellarSDK\Responses\Effects\ClaimableBalanceCreatedEffectResponse;
use Soneso\StellarSDK\Responses\Operations\OperationResponse;
use Soneso\StellarSDK\Responses\Transaction\TransactionResponse;
use Soneso\StellarSDK\StellarSDK;
use Soneso\StellarSDK\TransactionBuilder;

class ClaimableBalancesTest extends TestCase
{
    use HorizonReads;

    private const HISTORY_TIMEOUT_SECONDS = 60;
    private const POLL_INTERVAL_SECONDS = 3;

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
    public function testClaimableBalance(): void
    {

        $sourceAccountKeyPair = KeyPair::random();
        $sourceAccountId = $sourceAccountKeyPair->getAccountId();
        TestUtils::fundTestAccountAndAwaitVisibility($sourceAccountId, horizon: $this->sdk, useFuturenet: $this->testOn !== 'testnet');

        $firstClaimantKp = KeyPair::random();
        $fistClaimantId = $firstClaimantKp->getAccountId();
        $secondClaimantKp = KeyPair::random();

        $firstClaimant = new Claimant($fistClaimantId, Claimant::predicateUnconditional());
        $relativeSeconds = 100;
        $laterTime = time() + 3600;
        $earlierTime = time() + 60;
        $predicateA = Claimant::predicateBeforeRelativeTime($relativeSeconds);
        $predicateB = Claimant::predicateBeforeAbsoluteTime($laterTime);
        $predicateC = Claimant::predicateNot($predicateA);
        $predicateD = Claimant::predicateAnd($predicateC, $predicateB);
        $predicateE = Claimant::predicateBeforeAbsoluteTime($earlierTime);
        $predicateF = Claimant::predicateOr($predicateD, $predicateE);
        $secondClaimant = new Claimant($secondClaimantKp->getAccountId(), $predicateF);
        $claimants = array();
        array_push($claimants, $firstClaimant);
        array_push($claimants, $secondClaimant);
        $opb = new CreateClaimableBalanceOperationBuilder($claimants, Asset::native(), "12.33");

        $sourceAccount = $this->sdk->requestAccount($sourceAccountId);
        $transaction = (new TransactionBuilder($sourceAccount))
            ->addOperation($opb->build())->build();

        $transaction->sign($sourceAccountKeyPair, $this->network);

        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);
        $creationHash = $response->getHash();
        $creationTime = strtotime($response->getCreatedAt());
        $createdBalanceId = $response->getCreatedClaimableBalanceId();
        $this->assertNotNull($createdBalanceId);

        $requestBuilder = $this->sdk->effects()->forAccount($sourceAccountId)->limit(5)->order("desc");
        $response = $requestBuilder->execute();
        $this->assertTrue($response->getEffects()->count() > 0);

        $bId = "";
        foreach ($response->getEffects() as $effect) {
            if ($effect instanceof ClaimableBalanceCreatedEffectResponse) {
                $bId = $effect->getBalanceId();
                break;
            }
        }
        $this->assertNotEquals("", $bId);
        // The id from the transaction result and the id from the effect name one balance.
        $this->assertEquals($createdBalanceId, StrKey::encodeClaimableBalanceIdHex($bId));
        $requestBuilder = $this->sdk->claimableBalances()->forClaimant($fistClaimantId);
        $response = $requestBuilder->execute();
        $this->assertTrue($response->getClaimableBalances()->count() > 0);

        $cb = $response->getClaimableBalances()->toArray()[0];
        $this->assertSame($createdBalanceId, StrKey::encodeClaimableBalanceIdHex($cb->getBalanceId()));
        // The network stores a relative time as the close time of the creating ledger plus the seconds.
        $expectedClaimants = [
            [$fistClaimantId, ['unconditional' => true]],
            [$secondClaimantKp->getAccountId(), ['or' => [
                ['and' => [
                    ['not' => self::beforeTime($creationTime + $relativeSeconds)],
                    self::beforeTime($laterTime),
                ]],
                self::beforeTime($earlierTime),
            ]]],
        ];
        $this->assertSame($expectedClaimants, array_map(
            static fn(ClaimantResponse $claimant) => [
                $claimant->getDestination(),
                self::predicateFields($claimant->getPredicate()),
            ],
            $cb->getClaimants()->toArray(),
        ));

        foreach ([$bId, $createdBalanceId] as $balanceId) {
            $this->awaitOnlyTransaction($creationHash, fn() => array_map(
                static fn(OperationResponse $operation) => $operation->getTransactionHash(),
                $this->sdk->operations()->forClaimableBalance($balanceId)->execute()->getOperations()->toArray(),
            ));
            $this->awaitOnlyTransaction($creationHash, fn() => array_map(
                static fn(TransactionResponse $transaction) => $transaction->getHash(),
                $this->sdk->transactions()->forClaimableBalance($balanceId)->execute()->getTransactions()->toArray(),
            ));
        }

        TestUtils::fundTestAccountAndAwaitVisibility($fistClaimantId, horizon: $this->sdk, useFuturenet: $this->testOn !== 'testnet');
        // test also strkey claimable balance id
        $strKeyBalanceId = StrKey::encodeClaimableBalanceIdHex($cb->getBalanceId());
        $opc = new ClaimClaimableBalanceOperationBuilder($strKeyBalanceId);
        $claimant = $this->sdk->requestAccount($fistClaimantId);
        $claimantBefore = $this->nativeStroops($fistClaimantId);
        $transaction = (new TransactionBuilder($claimant))
            ->addOperation($opc->build())->build();

        $transaction->sign($firstClaimantKp, $this->network);

        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        TestUtils::resultDeAndEncodingTest($this, $transaction, $response);
        $this->assertClaimed($createdBalanceId);
        $gained = self::stroops('12.33') - (int) $response->getFeeCharged();
        $this->assertSame($claimantBefore + $gained, $this->nativeStroops($fistClaimantId));
    }

    public function testClaimableBalanceFlagsAndLinks(): void
    {
        $sourceKeyPair = KeyPair::random();
        $sourceId = $sourceKeyPair->getAccountId();
        TestUtils::fundTestAccountAndAwaitVisibility($sourceId, horizon: $this->sdk, useFuturenet: $this->testOn !== 'testnet');
        $source = $this->sdk->requestAccount($sourceId);
        $claimant = new Claimant($sourceId, Claimant::predicateUnconditional());
        $transaction = (new TransactionBuilder($source))
            ->addOperation((new CreateClaimableBalanceOperationBuilder([$claimant], Asset::native(), '1'))->build())
            ->build();
        $transaction->sign($sourceKeyPair, $this->network);
        $submitted = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($submitted->isSuccessful());
        $balanceId = $submitted->getCreatedClaimableBalanceId();
        $this->assertNotNull($balanceId);
        $balance = $this->sdk->claimableBalances()->claimableBalance($balanceId);
        $this->assertFalse($balance->getFlags()->isClawbackEnabled());
        $this->assertSame($sourceId, $balance->getSponsor());
        $links = $balance->getLinks();
        $path = '/claimable_balances/' . $balance->getBalanceId();
        $this->assertStringEndsWith($path, $links->getSelf()->getHref());
        $this->assertStringContainsString($path . '/transactions', $links->getTransactions()->getHref());
        $this->assertStringContainsString($path . '/operations', $links->getOperations()->getHref());

        $claimantBefore = $this->nativeStroops($sourceId);
        $claim = (new TransactionBuilder($this->sdk->requestAccount($sourceId)))
            ->addOperation((new ClaimClaimableBalanceOperationBuilder($balanceId))->build())->build();
        $claim->sign($sourceKeyPair, $this->network);
        $claimed = $this->sdk->submitTransaction($claim);
        $this->assertTrue($claimed->isSuccessful());
        $this->assertClaimed($balanceId);
        $gained = self::stroops('1') - (int) $claimed->getFeeCharged();
        $this->assertSame($claimantBefore + $gained, $this->nativeStroops($sourceId));
    }

    /**
     * @param int $time Seconds since the Unix epoch
     * @return array<string, string> Fields of a predicate that holds before this time
     */
    private static function beforeTime(int $time): array
    {
        return ['abs_before' => gmdate('Y-m-d\TH:i:s\Z', $time), 'abs_before_epoch' => (string) $time];
    }

    /**
     * @param ClaimantPredicateResponse $predicate Predicate as Horizon returned it
     * @return array<string, mixed> Its fields that are set, nested predicates included
     */
    private static function predicateFields(ClaimantPredicateResponse $predicate): array
    {
        $list = static fn(?ClaimantPredicatesResponse $predicates): ?array =>
            $predicates === null ? null : array_map(self::predicateFields(...), $predicates->toArray());
        $not = $predicate->getNot();
        return array_filter([
            'unconditional' => $predicate->getUnconditional(),
            'and' => $list($predicate->getAnd()),
            'or' => $list($predicate->getOr()),
            'not' => $not === null ? null : self::predicateFields($not),
            'abs_before' => $predicate->getBeforeAbsoluteTime(),
            'abs_before_epoch' => $predicate->getBeforeAbsoluteTimeEpoch(),
            'rel_before' => $predicate->getBeforeRelativeTime(),
        ], static fn(mixed $field) => $field !== null);
    }

    /**
     * Repeats a read of a history list until it holds exactly the given transaction.
     *
     * These lists do not name the ledger of their answer, so an answer without the transaction can be stale.
     *
     * @param string $hash Expected transaction hash
     * @param callable(): array<string> $readHashes Reads the transaction hashes of the list
     * @return void
     */
    private function awaitOnlyTransaction(string $hash, callable $readHashes): void
    {
        $deadline = microtime(true) + self::HISTORY_TIMEOUT_SECONDS;
        while (($hashes = $readHashes()) !== [$hash] && microtime(true) < $deadline) {
            sleep(self::POLL_INTERVAL_SECONDS);
        }
        $this->assertSame([$hash], $hashes);
    }

    private function assertClaimed(string $balanceId): void
    {
        $status = null;
        try {
            $this->sdk->claimableBalances()->claimableBalance($balanceId);
        } catch (HorizonRequestException $e) {
            $status = $e->getStatusCode();
        }
        $this->assertSame(404, $status, "Claimable balance $balanceId still exists");
    }
}
