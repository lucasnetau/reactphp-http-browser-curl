<?php declare(strict_types=1);

namespace EdgeTelemetrics\React\Http\Tests;

use EdgeTelemetrics\React\Http\Browser;
use Psr\Http\Message\ResponseInterface;
use React\EventLoop\Loop;
use React\Promise\Deferred;
use React\Socket\ConnectionInterface;
use React\Socket\SocketServer;
use RuntimeException;
use SplObjectStorage;
use Throwable;

/**
 * Streaming bodies must signal exactly one terminal state, and the right one:
 *
 *  - success: 'end' followed by 'close' (each exactly once)
 *  - transfer failure (server abort, timeout): 'error' followed by 'close',
 *    and NEVER a successful 'end' — the request promise is already settled once
 *    headers arrived, so the body stream is the consumer's only failure signal
 *    and a truncated body must never be mistaken for a complete one
 *  - cancellation/teardown (cancelAll()): 'close' only — cancellation is not
 *    a successful end and not an error
 *
 * All paths are exercised with the shared CurlMultiHandle and with one multi
 * handle per request, because the completion plumbing differs per mode.
 */
class StreamingCompletionTest extends \React\Tests\Http\TestCase
{
    private ?SocketServer $server = null;

    private SplObjectStorage $connections;

    public static function provideMultiMode(): array
    {
        return [
            'shared multi handle' => [true],
            'per-request multi handle' => [false],
        ];
    }

    protected function tearDown(): void
    {
        if (isset($this->connections)) {
            //snapshot first: closing a connection triggers its 'close' handler
            //which may detach from the same SplObjectStorage being iterated
            $connections = [];
            foreach ($this->connections as $connection) {
                $connections[] = $connection;
            }
            foreach ($connections as $connection) {
                $connection->close();
            }
        }

        $this->server?->close();
        $this->server = null;
    }

    /**
     * Start a raw-socket server scripting exact wire behaviour (partial bodies,
     * abrupt aborts, drip-fed chunks), beyond what an HttpServer can express.
     *
     * @param callable(ConnectionInterface, string): void $responder
     * @return string Base URL (http://127.0.0.1:PORT/) of the new server
     */
    private function createServer(callable $responder): string
    {
        $this->connections = new SplObjectStorage();
        $this->server = new SocketServer('127.0.0.1:0');
        $this->server->on('connection', function (ConnectionInterface $connection) use ($responder): void {
            $this->connections->offsetSet($connection);
            $connection->on('data', static function ($data) use ($connection, $responder): void {
                $responder($connection, (string)$data);
            });
        });

        return str_replace('tcp://', 'http://', $this->server->getAddress()) . '/';
    }

    /**
     * Respond to the first request chunk with headers + body, then keep dripping
     * $chunks chunked 5-byte pieces every $interval seconds and end cleanly.
     * The drip timer is cancelled when the connection closes (client abort).
     */
    private function dripResponder(int $chunks, float $interval): callable
    {
        $responded = false;
        return static function (ConnectionInterface $connection) use (&$responded, $chunks, $interval): void {
            if ($responded) {
                return; //consume the rest of the request
            }
            $responded = true;

            $connection->write("HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n");

            $sent = 0;
            $timer = null;
            $timer = Loop::addPeriodicTimer($interval, static function () use ($connection, &$timer, &$sent, $chunks): void {
                if ($sent++ < $chunks) {
                    $connection->write("5\r\nchunk\r\n");
                    return;
                }
                Loop::cancelTimer($timer);
                $connection->end("0\r\n\r\n");
            });
            $connection->on('close', static function () use (&$timer): void {
                if ($timer !== null) {
                    Loop::cancelTimer($timer); //client aborted the transfer: stop dripping
                }
            });
        };
    }

    /**
     * Record the body's terminal events and resolve $done on 'close'. Attaching
     * inside the request promise handler (not after await()) guarantees the
     * listeners exist before curlTick() ends or errors the stream, including
     * for responses whose body is already complete when the promise settles.
     *
     * @param array<string> $events
     */
    private static function observeBody($body, array &$events, Deferred $done, ?Throwable &$error = null): void
    {
        $body->on('end', static function () use (&$events): void {
            $events[] = 'end';
        });
        $body->on('error', static function (Throwable $reason) use (&$events, &$error): void {
            $events[] = 'error';
            $error = $reason;
        });
        $body->on('close', static function () use (&$events, $done): void {
            $events[] = 'close';
            $done->resolve(true);
        });
    }

    /**
     * @param array<string> $events
     * @return array<string> terminal events only ('data' stripped)
     */
    private static function terminalEvents(array $events): array
    {
        return \array_values(\array_filter(
            $events,
            static function (string $event): bool {
                return $event !== 'data';
            }
        ));
    }

    /** @dataProvider provideMultiMode */
    public function testStreamingSuccessEmitsEndThenCloseExactlyOnce(bool $shared): void
    {
        $responded = false;
        $base = $this->createServer(static function (ConnectionInterface $connection) use (&$responded): void {
            if ($responded) {
                return;
            }
            $responded = true;
            $connection->end("HTTP/1.1 200 OK\r\nContent-Length: 10\r\n\r\n0123456789");
        });

        $browser = (new Browser())->withSharedMultiHandle($shared);
        $events = [];
        $done = new Deferred();
        $body = null;

        $promise = $browser->requestStreaming('GET', $base);
        $promise->then(static function (ResponseInterface $response) use (&$events, &$body, $done): void {
            $body = $response->getBody();
            self::observeBody($body, $events, $done);
        });

        \React\Async\await($promise);
        \React\Async\await(\React\Promise\Timer\timeout($done->promise(), 1.0));

        $this->assertSame(['end', 'close'], self::terminalEvents($events));
        $this->assertFalse($body->isReadable(), 'stream must be non-readable after close');
        $this->assertFalse($body->isWritable(), 'stream must be non-writable after close');
        $this->assertTrue($browser->isIdle());
    }

    /** @dataProvider provideMultiMode */
    public function testStreamingResponseWithEmptyBodyEmitsEndThenCloseAfterPromiseSettles(bool $shared): void
    {
        //an empty body never reaches the write callback, so the promise settles
        //at transfer completion: 'end'/'close' must still reach a consumer that
        //attaches its listeners in the promise handler
        $responded = false;
        $base = $this->createServer(static function (ConnectionInterface $connection) use (&$responded): void {
            if ($responded) {
                return;
            }
            $responded = true;
            $connection->end("HTTP/1.1 200 OK\r\nContent-Length: 0\r\n\r\n");
        });

        $browser = (new Browser())->withSharedMultiHandle($shared);
        $events = [];
        $done = new Deferred();

        $promise = $browser->requestStreaming('GET', $base);
        $promise->then(static function (ResponseInterface $response) use (&$events, $done): void {
            self::observeBody($response->getBody(), $events, $done);
        });

        $response = \React\Async\await($promise);
        $this->assertSame(200, $response->getStatusCode());
        \React\Async\await(\React\Promise\Timer\timeout($done->promise(), 1.0));

        $this->assertSame(['end', 'close'], self::terminalEvents($events));
        $this->assertTrue($browser->isIdle());
    }

    /** @dataProvider provideMultiMode */
    public function testServerAbortingMidBodyEmitsErrorThenCloseAndNeverEnd(bool $shared): void
    {
        //promise Content-Length: 10, deliver only 5 bytes, then kill the socket
        //mid-body: the truncated transfer must surface as 'error' + 'close',
        //never as a successful 'end'
        $responded = false;
        $base = $this->createServer(static function (ConnectionInterface $connection) use (&$responded): void {
            if ($responded) {
                return;
            }
            $responded = true;
            $connection->write("HTTP/1.1 200 OK\r\nContent-Length: 10\r\n\r\n01234");
            $timer = Loop::addTimer(0.05, static function () use ($connection): void {
                $connection->close();
            });
            $connection->on('close', static function () use (&$timer): void {
                Loop::cancelTimer($timer);
            });
        });

        $browser = (new Browser())->withSharedMultiHandle($shared);
        $events = [];
        $done = new Deferred();
        $error = null;

        $promise = $browser->requestStreaming('GET', $base);
        $promise->then(static function (ResponseInterface $response) use (&$events, $done, &$error): void {
            self::observeBody($response->getBody(), $events, $done, $error);
        });

        $response = \React\Async\await($promise);
        $this->assertSame(200, $response->getStatusCode(), 'promise stays resolved: the stream carries the failure');
        \React\Async\await(\React\Promise\Timer\timeout($done->promise(), 1.0));

        $this->assertSame(['error', 'close'], self::terminalEvents($events));
        $this->assertNotNull($error, 'body must emit an error event');
        $this->assertInstanceOf(RuntimeException::class, $error);
        assert($error instanceof RuntimeException);
        $this->assertContains(
            $error->getCode(),
            [CURLE_PARTIAL_FILE, CURLE_RECV_ERROR],
            'expected a partial-file or receive error, got ' . $error->getMessage()
        );
        $this->assertTrue($browser->isIdle());
    }

    /** @dataProvider provideMultiMode */
    public function testTimeoutMidBodyEmitsErrorThenCloseAndNeverEnd(bool $shared): void
    {
        //drip the body slower than the timeout: the transfer aborts mid-body
        //and must surface as 'error' + 'close', never as a successful 'end'
        $base = $this->createServer($this->dripResponder(20, 0.1));

        $browser = (new Browser())->withSharedMultiHandle($shared)->withTimeout(0.5);
        $events = [];
        $done = new Deferred();
        $error = null;

        $promise = $browser->requestStreaming('GET', $base);
        $promise->then(static function (ResponseInterface $response) use (&$events, $done, &$error): void {
            self::observeBody($response->getBody(), $events, $done, $error);
        });

        $response = \React\Async\await($promise);
        $this->assertSame(200, $response->getStatusCode());
        \React\Async\await(\React\Promise\Timer\timeout($done->promise(), 1.0));

        $this->assertSame(['error', 'close'], self::terminalEvents($events));
        $this->assertNotNull($error);
        $this->assertInstanceOf(RuntimeException::class, $error);
        assert($error instanceof RuntimeException);
        $this->assertSame(CURLE_OPERATION_TIMEDOUT, $error->getCode(), 'timeout exception must carry its CURLcode');
        $this->assertContainsString('timed out', $error->getMessage());
        $this->assertTrue($browser->isIdle());
    }

    /** @dataProvider provideMultiMode */
    public function testCancelAllMidBodyClosesBodyStreamWithoutEndOrError(bool $shared): void
    {
        //hang-prone consumer style: completion is only observed via 'close'.
        //Before the fix, cancelAll() left the body stream without any terminal
        //event and this consumer never completed.
        $base = $this->createServer($this->dripResponder(40, 0.05));

        $browser = (new Browser())->withSharedMultiHandle($shared);
        $events = [];
        $done = new Deferred();
        $error = null;

        $promise = $browser->requestStreaming('GET', $base);
        $promise->then(static function (ResponseInterface $response) use ($browser, &$events, $done, &$error): void {
            $body = $response->getBody();
            self::observeBody($body, $events, $done, $error);

            $chunks = 0;
            $body->on('data', static function () use ($browser, &$chunks): void {
                if (++$chunks >= 2) {
                    $browser->cancelAll();
                }
            });
        });

        \React\Async\await($promise);
        \React\Async\await(\React\Promise\Timer\timeout($done->promise(), 1.0));

        $this->assertSame(['close'], self::terminalEvents($events), 'cancellation must emit close only');
        $this->assertNull($error, 'client-initiated cancellation is not an error');
        $this->assertTrue($browser->isIdle());
    }

    /** @dataProvider provideMultiMode */
    public function testConsumerClosingBodyAbortsTransferWithoutEndOrError(bool $shared): void
    {
        $base = $this->createServer($this->dripResponder(40, 0.05));

        $browser = (new Browser())->withSharedMultiHandle($shared);
        $events = [];
        $done = new Deferred();
        $error = null;
        $aborted = new Deferred();

        $responded = false;
        $this->server->on('connection', static function (ConnectionInterface $connection) use (&$responded, $aborted): void {
            if ($responded) {
                return;
            }
            $responded = true;
            $connection->on('close', static function () use ($aborted): void {
                $aborted->resolve(true);
            });
        });

        $promise = $browser->requestStreaming('GET', $base);
        $promise->then(static function (ResponseInterface $response) use (&$events, $done, &$error): void {
            $body = $response->getBody();
            self::observeBody($body, $events, $done, $error);

            $chunks = 0;
            $body->on('data', static function () use ($body, &$chunks): void {
                if (++$chunks >= 2) {
                    $body->close(); //consumer stops reading: the transfer must abort
                }
            });
        });

        \React\Async\await($promise);
        \React\Async\await(\React\Promise\Timer\timeout($done->promise(), 1.0));
        \React\Async\await(\React\Promise\Timer\timeout($aborted->promise(), 1.0));

        $this->assertSame(['close'], self::terminalEvents($events), 'consumer close must not be followed by end or error');
        $this->assertNull($error);
        $this->assertTrue($browser->isIdle(), 'transfer must be torn down after the consumer closes');
    }

    /** @dataProvider provideMultiMode */
    public function testCancellingPendingStreamingRequestRejectsWithRequestCancelled(bool $shared): void
    {
        //the server never responds: the request stays pending until cancelled
        $base = $this->createServer(static function (): void {
        });

        $browser = (new Browser())->withSharedMultiHandle($shared);
        $promise = $browser->requestStreaming('GET', $base);
        $promise->cancel();

        try {
            \React\Async\await($promise);
            $this->fail('Expected the cancelled request to reject');
        } catch (RuntimeException $e) {
            $this->assertSame('Request cancelled', $e->getMessage());
        }

        $this->assertTrue($browser->isIdle());
    }

    /** @dataProvider provideMultiMode */
    public function testCancellingStreamingPromiseAfterHeadersResolvedIsNoOpAndBodyCompletes(bool $shared): void
    {
        //the promise settles at the first body byte; cancelling afterwards is a
        //no-op (same as react/http) and the body must still complete normally.
        //Consumers abort a streaming download by closing the body stream instead.
        $base = $this->createServer($this->dripResponder(4, 0.05));

        $browser = (new Browser())->withSharedMultiHandle($shared);
        $events = [];
        $done = new Deferred();
        $error = null;
        $bytes = 0;

        $promise = $browser->requestStreaming('GET', $base);
        $promise->then(static function (ResponseInterface $response) use ($promise, &$events, &$bytes, $done, &$error): void {
            $body = $response->getBody();
            self::observeBody($body, $events, $done, $error);
            $body->on('data', static function ($data) use ($promise, &$bytes): void {
                $bytes += strlen($data);
                $promise->cancel(); //already resolved: must not abort anything
            });
        });

        \React\Async\await($promise);
        \React\Async\await(\React\Promise\Timer\timeout($done->promise(), 1.0));

        $this->assertSame(20, $bytes, 'all 4 chunks must be delivered');
        $this->assertSame(['end', 'close'], self::terminalEvents($events));
        $this->assertNull($error);
        $this->assertTrue($browser->isIdle());
    }
}
