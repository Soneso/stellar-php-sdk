<?php declare(strict_types=1);

namespace Soneso\StellarSDKTests;

use PHPUnit\Framework\Assert;
use Soneso\StellarSDK\StellarSDK;
use Throwable;

final class StreamTestHelper
{
    private const STREAM_TIMEOUT_SECONDS = 60;

    /**
     * Runs a stream in a child process and hands its deliveries to the test, so that a stream
     * that never ends cannot block PHPUnit.
     *
     * The stream ends after STREAM_TIMEOUT_SECONDS. This limits the stream, not the requests of $verify.
     *
     * @param string $testOn Horizon network selected by the test
     * @param callable(StellarSDK, callable): void $subscribe Sends JSON-compatible fields from each delivery
     * @param callable(callable): void $verify Creates the event and reads deliveries by description
     * @return void
     * @throws Throwable When the stream, event creation or verification fails
     */
    public static function run(string $testOn, callable $subscribe, callable $verify): void
    {
        if (!extension_loaded('pcntl') || !extension_loaded('posix')) {
            Assert::markTestSkipped('Streaming tests require pcntl and posix.');
        }

        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        Assert::assertNotFalse($pair, 'Cannot open stream test socket pair');
        [$reader, $writer] = $pair;
        $pid = pcntl_fork();
        if ($pid === -1) {
            Assert::fail('Cannot fork stream listener: ' . pcntl_strerror(pcntl_get_last_error()));
        }
        if ($pid === 0) {
            try {
                fclose($reader);
                // PHP installs its own SIGALRM handler; the default action ends the process, also inside curl_exec.
                pcntl_signal(SIGALRM, SIG_DFL);
                pcntl_alarm(self::STREAM_TIMEOUT_SECONDS);
                // SDK singletons inherit the parent's open HTTP connections.
                $url = $testOn === 'testnet' ? StellarSDK::$TEST_NET_HORIZON_URL : StellarSDK::$FUTURE_NET_HORIZON_URL;
                $subscribe(new StellarSDK($url), static function (mixed $value) use ($writer): void {
                    fwrite($writer, json_encode(['value' => $value], JSON_THROW_ON_ERROR) . "\n");
                });
            } catch (Throwable $e) {
                fwrite($writer, json_encode(['error' => $e->getMessage()], JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
            } finally {
                // PHP exit would run PHPUnit's inherited shutdown handlers.
                posix_kill(posix_getpid(), SIGKILL);
            }
        }

        try {
            fclose($writer);
            // A read must outlast the child, whose death ends it; default_socket_timeout can be shorter.
            stream_set_timeout($reader, self::STREAM_TIMEOUT_SECONDS + 1);
            $verify(static function (string $description) use ($reader): mixed {
                $line = fgets($reader);
                if ($line === false) {
                    Assert::fail("Stream ended before it delivered $description");
                }
                $message = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                if (isset($message['error'])) {
                    Assert::fail("Stream failed before it delivered $description: " . $message['error']);
                }
                return $message['value'];
            });
        } finally {
            posix_kill($pid, SIGKILL);
            pcntl_waitpid($pid, $status);
            fclose($reader);
        }
    }
}
