<?php declare(strict_types=1);

namespace EdgeTelemetrics\React\Http\Tests;

use EdgeTelemetrics\React\Http\AsyncStreamReader;
use EdgeTelemetrics\React\Http\Browser;
use Psr\Http\Message\ResponseInterface;
use React\Async;
use React\EventLoop\Loop;
use React\Promise\Deferred;
use React\Socket\ConnectionInterface;
use React\Socket\SocketServer;
use RuntimeException;
use SplObjectStorage;
use Throwable;
use WeakReference;

/**
 * AsyncStreamReader is the supported coroutine primitive for consuming
 * streaming bodies. Deferred::resolve() delivers its handlers synchronously and
 * await() resumes a suspended fiber inside that very resolve() call, so a waker
 * whose bookkeeping trails its resolve() clobbers the re-armed waiter and hangs
 * the consumer (the production failure this class exists to prevent). These
 * tests exercise the read()/stop() contract, with every completion await
 * watchdog-wrapped so a regression fails fast instead of deadlocking.
 */
class AsyncStreamReaderTest extends \React\Tests\Http\TestCase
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
     * Start a raw-socket server scripting exact wire behaviour. The responder is
     * invoked exactly once per connection, on its first request chunk.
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
            $responded = false; //per-connection: several requests hit the same server
            $connection->on('data', static function ($data) use ($connection, $responder, &$responded): void {
                if ($responded) {
                    return; //consume the rest of the request
                }
                $responded = true;
                $responder($connection, (string)$data);
            });
        });

        return str_replace('tcp://', 'http://', $this->server->getAddress()) . '/';
    }

    /**
     * Respond with chunked headers, then drip $chunks 5-byte pieces every
     * $interval seconds and end cleanly. The drip timer is cancelled when the
     * connection closes (client abort).
     */
    private function dripResponder(int $chunks, float $interval): callable
    {
        return static function (ConnectionInterface $connection) use ($chunks, $interval): void {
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

    /** @dataProvider provideMultiMode */
    public function testReentrantReadLoopDeliversEveryChunkInOrderAndTerminates(bool $shared): void
    {
        //the production failure shape: the resumed fiber processes its chunk and
        //synchronously calls read() again inside the resolve() frame of the wake
        //that resumed it. A waker that clobbers the re-armed waiter loses every
        //event after the first; this test would hang and the watchdog fail it.
        $base = $this->createServer($this->dripResponder(5, 0.05));

        $browser = (new Browser())->withSharedMultiHandle($shared);
        $read = [];
        $result = 'incomplete';
        $done = new Deferred();

        $promise = $browser->requestStreaming('GET', $base);
        $promise->then(static function (ResponseInterface $response) use (&$read, &$result, $done): void {
            $reader = new AsyncStreamReader($response->getBody());
            Async\async(static function () use ($reader, &$read, &$result, $done): void {
                while (true) {
                    $chunk = Async\await($reader->read());
                    if ($chunk === null) {
                        $result = 'eof';
                        $done->resolve(true);
                        return;
                    }
                    $read[] = $chunk;
                }
            })();
        });

        Async\await(\React\Promise\Timer\timeout($promise, 2.0));
        Async\await(\React\Promise\Timer\timeout($done->promise(), 2.0));

        $this->assertSame('eof', $result, 'the loop must terminate on null, not hang');
        $this->assertSame(str_repeat('chunk', 5), implode('', $read), 'every chunk must arrive, in order');
        $this->assertTrue($browser->isIdle());
    }

    public function testBasicRoundTripDeliversBodyByteForByte(): void
    {
        $body = 'abcdefghijklmnopqrstuvwxyz';
        $base = $this->createServer(static function (ConnectionInterface $connection) use ($body): void {
            $connection->end("HTTP/1.1 200 OK\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body);
        });

        $browser = new Browser();
        $read = [];
        $result = 'incomplete';
        $done = new Deferred();

        $promise = $browser->requestStreaming('GET', $base);
        $promise->then(static function (ResponseInterface $response) use (&$read, &$result, $done): void {
            $reader = new AsyncStreamReader($response->getBody());
            Async\async(static function () use ($reader, &$read, &$result, $done): void {
                while (null !== ($chunk = Async\await($reader->read()))) {
                    $read[] = $chunk;
                }
                $result = 'eof';
                $done->resolve(true);
            })();
        });

        Async\await(\React\Promise\Timer\timeout($promise, 2.0));
        Async\await(\React\Promise\Timer\timeout($done->promise(), 2.0));

        $this->assertSame('eof', $result);
        $this->assertSame($body, implode('', $read));
        $this->assertTrue($browser->isIdle());
    }

    public function testEventsBeforeFirstReadAreBufferedInArrivalOrder(): void
    {
        //slow drip: all chunks and the terminal events settle while the consumer
        //is busy elsewhere, so every read() is served from the buffer
        $base = $this->createServer($this->dripResponder(3, 0.15));

        $browser = new Browser();
        $reader = null;
        $read = [];
        $result = 'incomplete';

        $promise = $browser->requestStreaming('GET', $base);
        $promise->then(static function (ResponseInterface $response) use (&$reader): void {
            $reader = new AsyncStreamReader($response->getBody());
        });

        Async\await($promise);
        //let the remaining chunks buffer while nothing reads
        Async\await(\React\Promise\Timer\resolve(0.65));

        $this->assertNotNull($reader);
        while (null !== ($chunk = Async\await(\React\Promise\Timer\timeout($reader->read(), 2.0)))) {
            $read[] = $chunk;
        }
        $result = 'eof';

        $this->assertSame('eof', $result);
        $this->assertSame(str_repeat('chunk', 3), implode('', $read), 'buffered events must be delivered in arrival order');
    }

    /** @dataProvider provideMultiMode */
    public function testFailureSurfacesAfterChunksThatArrivedAndRejectsEverySubsequentRead(bool $shared): void
    {
        //mid-body abort (the StreamingCompletionTest truncation fixture): the
        //chunk that genuinely arrived is delivered first, then the recorded
        //failure rejects the pending read - and every read after it, with the
        //same exception instance
        $base = $this->createServer(static function (ConnectionInterface $connection): void {
            $connection->write("HTTP/1.1 200 OK\r\nContent-Length: 10\r\n\r\n01234");
            $timer = Loop::addTimer(0.05, static function () use ($connection): void {
                $connection->close();
            });
            $connection->on('close', static function () use (&$timer): void {
                Loop::cancelTimer($timer);
            });
        });

        $browser = (new Browser())->withSharedMultiHandle($shared);
        $read = [];
        $errors = [];
        $done = new Deferred();

        $promise = $browser->requestStreaming('GET', $base);
        $promise->then(static function (ResponseInterface $response) use (&$read, &$errors, $done): void {
            $reader = new AsyncStreamReader($response->getBody());
            Async\async(static function () use ($reader, &$read, &$errors, $done): void {
                try {
                    while (null !== ($chunk = Async\await($reader->read()))) {
                        $read[] = $chunk;
                    }
                } catch (Throwable $e) {
                    $errors[] = $e;
                }
                try {
                    Async\await($reader->read());
                } catch (Throwable $e) {
                    $errors[] = $e;
                }
                $done->resolve(true);
            })();
        });

        $response = Async\await(\React\Promise\Timer\timeout($promise, 2.0));
        $this->assertSame(200, $response->getStatusCode(), 'promise stays resolved: the reader carries the failure');
        Async\await(\React\Promise\Timer\timeout($done->promise(), 2.0));

        $this->assertSame(['01234'], $read, 'chunks that arrived before the failure are delivered first');
        $this->assertCount(2, $errors);
        $this->assertInstanceOf(RuntimeException::class, $errors[0]);
        assert($errors[0] instanceof RuntimeException);
        $this->assertContains(
            $errors[0]->getCode(),
            [CURLE_PARTIAL_FILE, CURLE_RECV_ERROR],
            'expected a partial-file or receive error, got ' . $errors[0]->getMessage()
        );
        $this->assertSame($errors[0], $errors[1], 'every read after the failure rejects with the same error instance');
        $this->assertTrue($browser->isIdle());
    }

    /** @dataProvider provideMultiMode */
    public function testReadsInterleavedWithSleepTicksDeliverEverythingInOrder(bool $shared): void
    {
        //burst-ish delivery: the consumer spends time between reads (chunks
        //buffer meanwhile) and the concatenation must still match byte-for-byte
        $pieces = [str_repeat('A', 100), str_repeat('B', 100), str_repeat('C', 100), str_repeat('D', 100)];
        $base = $this->createServer(static function (ConnectionInterface $connection) use ($pieces): void {
            $connection->write("HTTP/1.1 200 OK\r\nContent-Length: 400\r\n\r\n");
            $sent = 0;
            $timer = null;
            $timer = Loop::addPeriodicTimer(0.02, static function () use ($connection, &$timer, &$sent, $pieces): void {
                if ($sent < count($pieces)) {
                    $connection->write($pieces[$sent++]);
                    return;
                }
                Loop::cancelTimer($timer);
                $connection->end();
            });
            $connection->on('close', static function () use (&$timer): void {
                if ($timer !== null) {
                    Loop::cancelTimer($timer);
                }
            });
        });

        $browser = (new Browser())->withSharedMultiHandle($shared);
        $read = [];
        $result = 'incomplete';
        $done = new Deferred();

        $promise = $browser->requestStreaming('GET', $base);
        $promise->then(static function (ResponseInterface $response) use (&$read, &$result, $done): void {
            $reader = new AsyncStreamReader($response->getBody());
            Async\async(static function () use ($reader, &$read, &$result, $done): void {
                $chunk = Async\await($reader->read());
                if ($chunk !== null) {
                    $read[] = $chunk;
                }
                //spend time: further chunks (and possibly the terminal event)
                //arrive while nothing reads
                Async\await(\React\Promise\Timer\resolve(0.15));
                while (null !== ($chunk = Async\await($reader->read()))) {
                    $read[] = $chunk;
                }
                $result = 'eof';
                $done->resolve(true);
            })();
        });

        Async\await(\React\Promise\Timer\timeout($promise, 2.0));
        Async\await(\React\Promise\Timer\timeout($done->promise(), 2.0));

        $this->assertSame('eof', $result);
        $this->assertSame(implode('', $pieces), implode('', $read), 'no chunk may be lost or reordered');
        $this->assertTrue($browser->isIdle());
    }

    public function testReadAfterCompletionResolvesNullRepeatedly(): void
    {
        $base = $this->createServer(static function (ConnectionInterface $connection): void {
            $connection->end("HTTP/1.1 200 OK\r\nContent-Length: 5\r\n\r\nhello");
        });

        $browser = new Browser();
        $reader = null;

        $promise = $browser->requestStreaming('GET', $base);
        $promise->then(static function (ResponseInterface $response) use (&$reader): void {
            $reader = new AsyncStreamReader($response->getBody());
        });

        Async\await(\React\Promise\Timer\timeout($promise, 2.0));
        $this->assertNotNull($reader);

        while (null !== ($chunk = Async\await(\React\Promise\Timer\timeout($reader->read(), 2.0)))) {
            $this->assertNotSame('', $chunk);
        }
        //idempotent completion: null forever
        $this->assertNull(Async\await($reader->read()));
        $this->assertNull(Async\await($reader->read()));
    }

    public function testSecondOutstandingReadThrowsLogicException(): void
    {
        $base = $this->createServer($this->dripResponder(3, 0.05));

        $browser = new Browser();
        $reader = null;

        $promise = $browser->requestStreaming('GET', $base);
        $promise->then(static function (ResponseInterface $response) use (&$reader): void {
            $reader = new AsyncStreamReader($response->getBody());
        });

        Async\await(\React\Promise\Timer\timeout($promise, 2.0));
        $this->assertNotNull($reader);

        $first = $reader->read();

        $threw = null;
        try {
            $reader->read();
            $this->fail('Expected a LogicException for a second outstanding read');
        } catch (\LogicException $threw) {
        }
        $this->assertNotNull($threw);

        //settle the outstanding read that armed the waiter slot...
        Async\await(\React\Promise\Timer\timeout($first, 2.0));
        //...then drain the remainder so no request state dangles
        while (null !== ($chunk = Async\await(\React\Promise\Timer\timeout($reader->read(), 2.0)))) {
            $this->assertNotSame('', $chunk);
        }
        $this->assertTrue($browser->isIdle());
    }

    public function testReaderConstructedFromAlreadyCompletedBodyResolvesNull(): void
    {
        $base = $this->createServer(static function (ConnectionInterface $connection): void {
            $connection->end("HTTP/1.1 200 OK\r\nContent-Length: 5\r\n\r\nhello");
        });

        $browser = new Browser();
        $body = null;

        $promise = $browser->requestStreaming('GET', $base);
        $promise->then(static function (ResponseInterface $response) use (&$body): void {
            $body = $response->getBody();
        });

        Async\await(\React\Promise\Timer\timeout($promise, 2.0));
        $this->assertNotNull($body);

        //drain the body to completion first
        $first = new AsyncStreamReader($body);
        while (null !== ($chunk = Async\await(\React\Promise\Timer\timeout($first->read(), 2.0)))) {
            $this->assertSame('hello', $chunk);
        }

        //a reader attached to a body that already completed reports completion:
        //read() must not hang forever
        $late = new AsyncStreamReader($body);
        $this->assertNull(Async\await($late->read()));
    }

    public function testFromResponseReturnsNullForBufferedBodyAndReaderForStreamedBody(): void
    {
        $base = $this->createServer(static function (ConnectionInterface $connection): void {
            $connection->end("HTTP/1.1 200 OK\r\nContent-Length: 5\r\n\r\nhello");
        });

        $browser = new Browser();

        //buffered response: body is a plain PSR-7 stream, not evented
        $buffered = Async\await(\React\Promise\Timer\timeout($browser->get($base), 2.0));
        $this->assertNull(AsyncStreamReader::fromResponse($buffered));
        $this->assertSame('hello', (string)$buffered->getBody());

        //streaming response: body is evented, a reader is returned
        $streamed = Async\await(\React\Promise\Timer\timeout($browser->requestStreaming('GET', $base), 2.0));
        $reader = AsyncStreamReader::fromResponse($streamed);
        $this->assertNotNull($reader);
        $chunks = [];
        while (null !== ($chunk = Async\await(\React\Promise\Timer\timeout($reader->read(), 2.0)))) {
            $chunks[] = $chunk;
        }
        $this->assertSame('hello', implode('', $chunks));
    }

    public function testCancelAllMidStreamTerminatesPendingReadWithNull(): void
    {
        //close-only completion (cancellation): 'close' is the universal
        //terminal signal, so a read pending at cancelAll() must resolve null
        //rather than hang
        $base = $this->createServer($this->dripResponder(4, 0.3));

        $browser = new Browser();
        $read = [];
        $result = 'incomplete';
        $done = new Deferred();

        $promise = $browser->requestStreaming('GET', $base);
        $promise->then(static function (ResponseInterface $response) use (&$read, &$result, $done): void {
            $reader = new AsyncStreamReader($response->getBody());
            Async\async(static function () use ($reader, &$read, &$result, $done): void {
                while (true) {
                    $chunk = Async\await($reader->read());
                    if ($chunk === null) {
                        $result = 'eof';
                        $done->resolve(true);
                        return;
                    }
                    $read[] = $chunk;
                }
            })();
        });

        Async\await(\React\Promise\Timer\timeout($promise, 2.0));
        //the consumer now holds one delivered chunk and one pending read;
        //cancel the family's requests
        Async\await(\React\Promise\Timer\resolve(0.1));
        $browser->cancelAll();

        Async\await(\React\Promise\Timer\timeout($done->promise(), 2.0));

        $this->assertSame('eof', $result, 'the pending read must terminate with null');
        $this->assertSame(['chunk'], $read);
        $this->assertTrue($browser->isIdle());
    }

    public function testReaderIsReleasedAfterBodyCompletion(): void
    {
        $base = $this->createServer(static function (ConnectionInterface $connection): void {
            $connection->end("HTTP/1.1 200 OK\r\nContent-Length: 5\r\n\r\nhello");
        });

        $browser = new Browser();
        $weak = null;
        $done = new Deferred();

        $promise = $browser->requestStreaming('GET', $base);
        $promise->then(static function (ResponseInterface $response) use (&$weak, $done): void {
            $reader = new AsyncStreamReader($response->getBody());
            $weak = WeakReference::create($reader);
            Async\async(static function () use ($reader, $done): void {
                while (null !== (Async\await($reader->read()))) {
                }
                unset($reader); //drop the consumer's reference
                $done->resolve(true);
            })();
        });

        Async\await(\React\Promise\Timer\timeout($promise, 2.0));
        Async\await(\React\Promise\Timer\timeout($done->promise(), 2.0));
        //let the consumer's coroutine fiber run out: a by-value closure capture
        //lives until the frame that bound it ends (PHP semantics), so the reader
        //must be released only after the consumer is actually done with it
        Async\await(\React\Promise\Timer\resolve(0.05));

        //refcount release, no cycle needing the collector: assert before any gc
        $this->assertNull($weak?->get(), 'reader must be freed once the body completes and the consumer is done');
        gc_collect_cycles();
        $this->assertSame(0, gc_collect_cycles());
    }

    public function testStoppedReaderResolvesNullAndIsReleased(): void
    {
        $base = $this->createServer($this->dripResponder(4, 0.05));

        $browser = new Browser();
        $weak = null;
        $stopped = false;
        $done = new Deferred();

        $promise = $browser->requestStreaming('GET', $base);
        $promise->then(static function (ResponseInterface $response) use (&$weak, &$stopped, $done): void {
            $reader = new AsyncStreamReader($response->getBody());
            $weak = WeakReference::create($reader);
            Async\async(static function () use ($reader, &$stopped, $done): void {
                $chunk = Async\await($reader->read());
                assert($chunk !== null);
                $reader->stop();
                //a stopped reader observes no further body events
                $stopped = Async\await($reader->read()) === null;
                unset($reader); //drop the consumer's reference
                $done->resolve(true);
            })();
        });

        Async\await(\React\Promise\Timer\timeout($promise, 2.0));
        Async\await(\React\Promise\Timer\timeout($done->promise(), 2.0));
        //let the consumer's coroutine fiber run out (see the completion test)
        Async\await(\React\Promise\Timer\resolve(0.05));

        $this->assertTrue($stopped, 'read() after stop() must resolve null');
        $this->assertNull($weak?->get(), 'reader must be freed once stopped and the consumer is done');
        gc_collect_cycles();
        $this->assertSame(0, gc_collect_cycles());

        //stop() detaches the reader, not the transfer: the request the consumer
        //abandoned keeps running until the server ends the body
        for ($i = 0; !$browser->isIdle() && $i < 100; $i++) {
            Async\await(\React\Promise\Timer\resolve(0.05));
        }
        $this->assertTrue($browser->isIdle());
    }
}
