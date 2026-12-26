<?php  declare(strict_types=1);

// Copyright 2023 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDKTests;

use Exception;
use GuzzleHttp\Exception\GuzzleException;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Soneso\StellarSDK\AbstractTransaction;
use Soneso\StellarSDK\Responses\Transaction\SubmitTransactionResponse;
use Soneso\StellarSDK\Soroban\Responses\GetTransactionResponse;
use Soneso\StellarSDK\Soroban\SorobanServer;
use Soneso\StellarSDK\StellarSDK;
use Soneso\StellarSDK\Util\FriendBot;
use Soneso\StellarSDK\Util\FuturenetFriendBot;
use Soneso\StellarSDK\Xdr\XdrEncoder;

class TestUtils
{
    private const POLL_INTERVAL_SECONDS = 3;
    private const TRANSACTION_TIMEOUT_SECONDS = 60;
    private const READ_TIMEOUT_SECONDS = 60;

    /**
     * Builds a wasm module with custom sections after the supplied header and code sections.
     *
     * @param array<string, string> $sections Section names and raw contents in module order
     * @param string $prefix Wasm header and any preceding sections
     * @return string Framed wasm bytes
     */
    public static function wasmModule(array $sections, string $prefix = "\0asm\1\0\0\0"): string
    {
        $bytes = $prefix;
        foreach ($sections as $name => $content) {
            $bytes .= self::wasmCustomSection($name, $content);
        }
        return $bytes;
    }

    /**
     * @param string $name Custom section name
     * @param string $content Raw section contents
     * @return string Section ID, size, name and contents
     */
    public static function wasmCustomSection(string $name, string $content): string
    {
        $payload = self::wasmUnsignedLeb128(strlen($name)) . $name . $content;
        return "\0" . self::wasmUnsignedLeb128(strlen($payload)) . $payload;
    }

    /**
     * @param int $value Nonnegative integer to encode
     * @return string Unsigned LEB128 bytes
     */
    public static function wasmUnsignedLeb128(int $value): string
    {
        $bytes = '';
        do {
            $byte = $value & 127;
            $value >>= 7;
            $bytes .= chr($byte | ($value ? 128 : 0));
        } while ($value);
        return $bytes;
    }

    /**
     * Funds $accountId via Friendbot and waits until the account is visible to
     * the given endpoints.
     *
     * A Friendbot success does not imply Soroban RPC or Horizon can serve the
     * account yet: both ingest ledgers independently and answer from
     * load-balanced replicas that can disagree while ingestion converges, so a
     * single successful lookup is weak evidence. This helper requires
     * $requiredConsecutiveSuccesses rounds in which every given endpoint
     * serves the account before it returns. A fixed sleep cannot express
     * this: it is either too short on a lagging day or wasted time on a fast
     * one.
     *
     * Pass the endpoint instance(s) the test uses next; at least one is
     * required. The caller keeps ownership of them.
     *
     * @param string $accountId account to fund and await
     * @param SorobanServer|null $rpc Soroban RPC server that must serve the account
     * @param StellarSDK|null $horizon Horizon instance that must serve the account
     * @param bool $useFuturenet fund via the Futurenet Friendbot instead of testnet
     * @param int $pollIntervalSeconds delay before retrying after a failed round
     * @param int $confirmationIntervalSeconds delay between successful confirmation rounds
     * @param int $requiredConsecutiveSuccesses rounds in which every endpoint must serve the account, consecutively
     * @param int $timeoutSeconds maximum elapsed wall-clock time to wait, including the lookups themselves
     * @throws RuntimeException when visibility is not confirmed within $timeoutSeconds;
     *         a failed funding request (for example Friendbot answering 400 for an
     *         already-funded account, or 429 under rate limiting) is not itself
     *         fatal - the visibility poll decides the outcome
     */
    public static function fundTestAccountAndAwaitVisibility(
        string $accountId,
        ?SorobanServer $rpc = null,
        ?StellarSDK $horizon = null,
        bool $useFuturenet = false,
        int $pollIntervalSeconds = 3,
        int $confirmationIntervalSeconds = 1,
        int $requiredConsecutiveSuccesses = 3,
        int $timeoutSeconds = 90,
    ): void {
        if ($rpc === null && $horizon === null) {
            throw new RuntimeException('At least one of rpc or horizon must be provided to await visibility');
        }

        // Friendbot's HTTP errors (400 for an already-funded account, 429 under
        // rate limiting) are not fatal: the account may well be visible, and the
        // visibility poll below is the authority on the outcome.
        $funded = false;
        $fundingFailure = null;
        try {
            $funded = $useFuturenet
                ? FuturenetFriendBot::fundTestAccount($accountId)
                : FriendBot::fundTestAccount($accountId);
        } catch (GuzzleException $e) {
            $fundingFailure = $e->getMessage();
        }

        $streak = 0;
        $lastRpcFailure = null;
        $lastHorizonFailure = null;
        $start = microtime(true);

        while (true) {
            $roundOk = true;
            if ($rpc !== null) {
                try {
                    if ($rpc->getAccount($accountId) === null) {
                        $roundOk = false;
                        $lastRpcFailure = 'account entry not found';
                    }
                } catch (Exception $e) {
                    $roundOk = false;
                    $lastRpcFailure = $e->getMessage();
                }
            }
            if ($horizon !== null) {
                try {
                    $horizon->requestAccount($accountId);
                } catch (Exception $e) {
                    $roundOk = false;
                    $lastHorizonFailure = $e->getMessage();
                }
            }

            $streak = $roundOk ? $streak + 1 : 0;
            if ($streak >= $requiredConsecutiveSuccesses) {
                return;
            }
            if (microtime(true) - $start >= $timeoutSeconds) {
                $message = sprintf(
                    'Account %s was not served consistently within %d s after Friendbot %s',
                    $accountId,
                    $timeoutSeconds,
                    $funded ? 'funded it' : 'did not confirm funding',
                );
                if ($fundingFailure !== null) {
                    $message .= '; funding request failed: ' . $fundingFailure;
                }
                if ($lastRpcFailure !== null) {
                    $message .= '; last RPC failure: ' . $lastRpcFailure;
                }
                if ($lastHorizonFailure !== null) {
                    $message .= '; last Horizon failure: ' . $lastHorizonFailure;
                }
                throw new RuntimeException($message);
            }
            sleep($roundOk ? $confirmationIntervalSeconds : $pollIntervalSeconds);
        }
    }

    /**
     * Skips the test when the network runs a protocol below the one a feature needs.
     *
     * An RPC error or a response without a protocol version fails the test.
     *
     * @param SorobanServer $server RPC endpoint of the network under test
     * @param int $minimumProtocol Lowest protocol version that has the feature
     * @param string $feature Name of the feature for the skip message
     * @return void
     * @throws GuzzleException On transport failure
     */
    public static function requireProtocol(SorobanServer $server, int $minimumProtocol, string $feature): void
    {
        $response = $server->getNetwork();
        Assert::assertNull($response->error, $response->error->message ?? '');
        $protocol = $response->getProtocolVersion();
        Assert::assertNotNull($protocol, 'getNetwork() did not report a protocol version');
        if ($protocol < $minimumProtocol) {
            Assert::markTestSkipped("The network reports protocol $protocol; $feature needs protocol $minimumProtocol.");
        }
    }

    /**
     * Fails for a failed transaction or when the deadline expires before success.
     *
     * @param SorobanServer $server RPC endpoint that received the transaction
     * @param string $transactionId Submitted transaction hash
     * @return GetTransactionResponse Confirmed transaction with result and metadata
     * @throws GuzzleException On transport failure
     */
    public static function waitForSuccessfulTransaction(SorobanServer $server, string $transactionId): GetTransactionResponse
    {
        $deadline = microtime(true) + self::TRANSACTION_TIMEOUT_SECONDS;
        do {
            $response = $server->getTransactionWithTimeout($transactionId, $deadline - microtime(true));
            Assert::assertNull($response->error, $response->error->message ?? '');
            Assert::assertNotNull($response->status);
            if ($response->status === GetTransactionResponse::STATUS_FAILED) {
                Assert::fail("Transaction $transactionId failed with result XDR $response->resultXdr");
            }
            if ($response->status === GetTransactionResponse::STATUS_SUCCESS) {
                Assert::assertNotNull($response->resultXdr);
                Assert::assertNotNull($response->resultMetaXdr);
                return $response;
            }
            sleep(self::POLL_INTERVAL_SECONDS);
            // With less time left, the request itself would time out and hide the last status.
        } while ($deadline - microtime(true) > self::POLL_INTERVAL_SECONDS);
        Assert::fail("Transaction $transactionId timed out, last status $response->status");
    }

    /**
     * Repeats a read until it returns the expected value, and fails with the last value at the deadline.
     *
     * This is for an answer that follows an event with a delay, such as a history list of Horizon or the
     * customer status of an anchor.
     *
     * @param mixed $expected Value to wait for
     * @param callable(): mixed $read Reads the current value
     * @return void
     */
    public static function awaitSame(mixed $expected, callable $read): void
    {
        $deadline = microtime(true) + self::READ_TIMEOUT_SECONDS;
        while (($actual = $read()) !== $expected && microtime(true) < $deadline) {
            sleep(self::POLL_INTERVAL_SECONDS);
        }
        Assert::assertSame($expected, $actual);
    }

    public static function resultDeAndEncodingTest(TestCase $testCase, AbstractTransaction $transaction, SubmitTransactionResponse $response) {
        // check decoding & encoding
        $envelopeBase64 = $response->getEnvelopeXdrBase64();
        $testCase->assertEquals($envelopeBase64, $transaction->toEnvelopeXdrBase64());
        $result = $response->getResultXdr();
        $testCase->assertEquals($response->getResultXdrBase64(), $result->toBase64Xdr());
        $feeMeta = $response->getFeeMetaXdr();
        $bytes = XdrEncoder::integer32(count($feeMeta));
        foreach ($feeMeta as $change) {
            $bytes .= $change->encode();
        }
        $testCase->assertEquals($response->getFeeMetaXdrBase64(), base64_encode($bytes));
    }
}