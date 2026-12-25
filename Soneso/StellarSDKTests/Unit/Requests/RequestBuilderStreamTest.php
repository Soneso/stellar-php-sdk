<?php declare(strict_types=1);

// Copyright 2024 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDKTests\Unit\Requests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response as HttpResponse;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Soneso\StellarSDK\Requests\RequestBuilder;
use Soneso\StellarSDK\Responses\Response;

/**
 * Tests the SSE line buffering / event extraction used by RequestBuilder::getAndStream.
 */
class RequestBuilderStreamTest extends TestCase
{
    private const OPEN = "retry: 1000\nevent: open\ndata: \"hello\"\n\n";
    private const CLOSE = "retry: 10\nevent: close\ndata: \"byebye\"\n\n";
    private const RECORD_A = "id: 101\ndata: {\"id\":\"A\"}\n\n";
    private const RECORD_B = "id: 102\ndata: {\"id\":\"B\"}\n\n";

    /**
     * @param string $buffer
     * @return array{events: list<array{id: ?string, data: mixed}>, stop: bool}
     */
    private function consume(string &$buffer): array
    {
        $method = new ReflectionMethod(RequestBuilder::class, 'consumeStreamEvents');
        $pendingEventId = null;
        $args = [&$buffer, &$pendingEventId];
        return $method->invokeArgs(null, $args);
    }

    public function testParsesMultipleDataLinesInOneChunk(): void
    {
        $buffer = 'data: {"id":"1"}' . "\n" . 'data: {"id":"2"}' . "\n";
        $result = $this->consume($buffer);

        $this->assertFalse($result['stop']);
        $this->assertCount(2, $result['events']);
        $this->assertEquals('1', $result['events'][0]['data']['id']);
        $this->assertEquals('2', $result['events'][1]['data']['id']);
        $this->assertSame('', $buffer);
    }

    public function testRetainsPartialTrailingLine(): void
    {
        $buffer = 'data: {"id":"1"}' . "\n" . 'data: {"id":"2"';
        $result = $this->consume($buffer);

        $this->assertCount(1, $result['events']);
        $this->assertEquals('1', $result['events'][0]['data']['id']);
        // The incomplete line (no trailing newline) is kept for the next read.
        $this->assertSame('data: {"id":"2"', $buffer);
    }

    public function testLineSplitAcrossChunks(): void
    {
        $buffer = 'data: {"id":"1"';
        $result = $this->consume($buffer);
        $this->assertCount(0, $result['events']);
        $this->assertSame('data: {"id":"1"', $buffer);

        // The next chunk completes the first line and adds a second.
        $buffer .= '}' . "\n" . 'data: {"id":"2"}' . "\n";
        $result = $this->consume($buffer);
        $this->assertCount(2, $result['events']);
        $this->assertEquals('1', $result['events'][0]['data']['id']);
        $this->assertEquals('2', $result['events'][1]['data']['id']);
        $this->assertSame('', $buffer);
    }

    public function testIgnoresEmptyHelloAndNonDataLines(): void
    {
        $buffer = "\n"
            . 'data: "hello"' . "\n"
            . ': keep-alive comment' . "\n"
            . 'event: message' . "\n"
            . 'data: {"id":"1"}' . "\n";
        $result = $this->consume($buffer);

        $this->assertFalse($result['stop']);
        $this->assertCount(1, $result['events']);
        $this->assertEquals('1', $result['events'][0]['data']['id']);
        $this->assertSame('', $buffer);
    }

    public function testByebyeStopsAndSignalsReconnect(): void
    {
        $buffer = 'data: {"id":"1"}' . "\n"
            . 'data: "byebye"' . "\n"
            . 'data: {"id":"2"}' . "\n";
        $result = $this->consume($buffer);

        $this->assertTrue($result['stop']);
        // Events before the byebye line are returned; parsing stops at byebye.
        $this->assertCount(1, $result['events']);
        $this->assertEquals('1', $result['events'][0]['data']['id']);
        // Lines after byebye remain unconsumed in the buffer.
        $this->assertSame('data: {"id":"2"}' . "\n", $buffer);
    }

    public function testIgnoresUndecodableData(): void
    {
        $buffer = 'data: not-json' . "\n" . 'data: {"id":"1"}' . "\n";
        $result = $this->consume($buffer);

        $this->assertCount(1, $result['events']);
        $this->assertEquals('1', $result['events'][0]['data']['id']);
        $this->assertSame('', $buffer);
    }

    public function testEmptyBufferYieldsNoEvents(): void
    {
        $buffer = '';
        $result = $this->consume($buffer);

        $this->assertFalse($result['stop']);
        $this->assertCount(0, $result['events']);
        $this->assertSame('', $buffer);
    }

    public function testByebyeWithNoTrailingLinesLeavesEmptyBuffer(): void
    {
        $buffer = 'data: {"id":"1"}' . "\n" . 'data: "byebye"' . "\n";
        $result = $this->consume($buffer);

        $this->assertTrue($result['stop']);
        $this->assertCount(1, $result['events']);
        $this->assertSame('', $buffer);
    }

    public function testCarriageReturnLineEndingsStillDecode(): void
    {
        // Lines are split on "\n" only; a trailing "\r" is tolerated by json_decode.
        $buffer = 'data: {"id":"1"}' . "\r\n" . 'data: {"id":"2"}' . "\r\n";
        $result = $this->consume($buffer);

        $this->assertFalse($result['stop']);
        $this->assertCount(2, $result['events']);
        $this->assertEquals('1', $result['events'][0]['data']['id']);
        $this->assertEquals('2', $result['events'][1]['data']['id']);
        $this->assertSame('', $buffer);
    }

    /**
     * Returns a concrete RequestBuilder backed by a mocked HTTP client that
     * replies with the given streamed response bodies.
     *
     * @param array<int, array<string, mixed>> $history Requests recorded by Guzzle.
     * @param string ...$bodies One response per connection.
     * @return RequestBuilder
     */
    private function builderWithStreamedResponses(array &$history, string ...$bodies): RequestBuilder
    {
        $responses = array_map(static fn (string $b) => new HttpResponse(200, [], $b), $bodies);
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack]);
        return new class($client) extends RequestBuilder {
            public function execute(): Response
            {
                throw new \RuntimeException('not used in this test');
            }
        };
    }

    /**
     * @param string $newline Line ending for both Horizon responses.
     * @return void
     */
    #[TestWith(["\n"])]
    #[TestWith(["\r\n"])]
    public function testReconnectResumesAfterLastEffect(string $newline): void
    {
        $first = self::OPEN
            . "id: 123456789-1\ndata: {\"id\":\"0000123456789-1\"}\n\n"
            . "id: 123456789-2\ndata: {\"id\":\"0000123456789-2\"}\n\n"
            . self::CLOSE;
        $second = self::OPEN . "id: 123456789-3\ndata: {\"id\":\"0000123456789-3\"}\n\n" . self::CLOSE;

        $this->assertStream('/effects?cursor=now', str_replace("\n", $newline, [$first, $second]),
            [[], ['123456789-2']], ['0000123456789-1', '0000123456789-2', '0000123456789-3']);
    }

    /**
     * @return void
     */
    public function testReconnectRetainsLastEventIdAcrossAnEmptyStream(): void
    {
        $this->assertStream('/ledgers?cursor=100&order=asc', [
            self::OPEN . self::RECORD_A,
            self::OPEN . self::CLOSE,
            self::OPEN . self::RECORD_B . self::CLOSE,
        ], [[], ['101'], ['101']], ['A', 'B']);
    }

    /**
     * @param string $undelivered Bytes received for B before the connection ends.
     * @return void
     */
    #[TestWith(["id: 102\n"])]
    #[TestWith(["id: 102\ndata: {\"id\":"])]
    #[TestWith(["id: 102\ndata: not-json\n\n"])]
    public function testReconnectDoesNotSkipUndeliveredEvent(string $undelivered): void
    {
        $this->assertStream('/ledgers?cursor=100', [
            self::OPEN . self::RECORD_A . $undelivered,
            self::OPEN . self::RECORD_B . self::CLOSE,
        ], [[], ['101']], ['A', 'B']);
    }

    /**
     * @param string $uri
     * @param list<string> $bodies
     * @param list<list<string>> $lastEventHeaders Last-Event-ID values per request, empty for an absent header.
     * @param list<string> $recordIds
     */
    private function assertStream(string $uri, array $bodies, array $lastEventHeaders, array $recordIds): void
    {
        $history = [];
        $builder = $this->builderWithStreamedResponses($history, ...$bodies);
        $received = [];
        try {
            $builder->getAndStream($uri, function (array $event) use (&$received): void {
                $received[] = $event['id'];
            });
            $this->fail('Expected the exhausted mock queue to end the stream loop');
        } catch (\OutOfBoundsException $e) {
            $this->assertSame('Mock queue is empty', $e->getMessage());
        }

        $this->assertSame($recordIds, $received);
        $this->assertCount(count($lastEventHeaders), $history);
        foreach ($history as $index => $transaction) {
            $request = $transaction['request'];
            $this->assertSame($uri, (string) $request->getUri());
            $this->assertSame($lastEventHeaders[$index], $request->getHeader('Last-Event-ID'));
        }
    }

    public function testGetAndStreamDispatchesEventsInOrderAndSkipsHandshake(): void
    {
        $this->assertStream('/ledgers', [
            self::OPEN . "data: {\"id\":\"1\"}\n\ndata: {\"id\":\"2\"}\n\n",
            self::OPEN . "data: {\"id\":\"3\"}\n\n" . self::CLOSE,
        ], [[], []], ['1', '2', '3']);
    }

    public function testGetAndStreamStopsDispatchingAtByebye(): void
    {
        $sse = 'data: {"id":"1"}' . "\n"
            . 'data: "byebye"' . "\n"
            . 'data: {"id":"2"}' . "\n";
        $this->assertStream('/ledgers', [$sse], [[]], ['1']);
    }
}
