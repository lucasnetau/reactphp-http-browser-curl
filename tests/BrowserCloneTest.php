<?php declare(strict_types=1);

namespace EdgeTelemetrics\React\Http\Tests;

use EdgeTelemetrics\React\Http\Browser;
use Psr\Http\Message\ResponseInterface;
use React\Async;
use React\EventLoop\Loop;
use React\Http\HttpServer;
use React\Http\Message\Response;
use React\Http\Message\ResponseException;
use React\Promise\Promise;
use React\Promise\PromiseInterface;
use React\Socket\ConnectionInterface;
use React\Socket\SocketServer;
use RuntimeException;
use SplObjectStorage;
use Throwable;

/**
 * A Browser is an immutable config handle over shared request state: with*() clones keep the
 * same transaction queue, a new Browser() gets its own, and letting go of a clone must not
 * cancel requests started on the others.
 */
class BrowserCloneTest extends \React\Tests\Http\TestCase
{
    private static ?HttpServer $http = null;

    private static ?SocketServer $socket = null;

    private static ?string $base = null;

    private static SplObjectStorage $connections;

    private Browser $browser;

    public static function setUpBeforeClass(): void
    {
        self::$connections = new SplObjectStorage();

        self::$http = new HttpServer(static function ($request) {
            if ($request->getUri()->getPath() === '/slow') {
                $timer = null;
                return new Promise(static function ($resolve) use (&$timer) {
                    $timer = Loop::addTimer(0.3, static function () use ($resolve) {
                        $resolve(new Response(200, [], 'slow'));
                    });
                }, static function () use (&$timer) {
                    Loop::cancelTimer($timer);
                });
            }

            if ($request->getUri()->getPath() === '/slow-404') {
                //delay long enough for several family requests to overlap in flight
                $timer = null;
                return new Promise(static function ($resolve) use (&$timer) {
                    $timer = Loop::addTimer(0.3, static function () use ($resolve) {
                        $resolve(new Response(404, [], 'not found'));
                    });
                }, static function () use (&$timer) {
                    Loop::cancelTimer($timer);
                });
            }

            return new Response(200, [], 'fast');
        });

        self::$socket = new SocketServer('127.0.0.1:0');
        self::$socket->on('connection', static function (ConnectionInterface $connection) {
            self::$connections->offsetSet($connection);
            $connection->on('close', static function () use ($connection) {
                self::$connections->offsetUnset($connection);
            });
        });
        self::$http->listen(self::$socket);
        self::$base = str_replace('tcp://', 'http://', self::$socket->getAddress());
    }

    public static function tearDownAfterClass(): void
    {
        self::$http = null;

        //snapshot first: detaching while iterating SplObjectStorage skips entries
        $connections = [];
        foreach (self::$connections as $connection) {
            $connections[] = $connection;
        }
        self::$connections = new SplObjectStorage();

        foreach ($connections as $connection) {
            $connection->close();
        }

        self::$socket?->close();
        self::$socket = null;
        gc_collect_cycles();
    }

    protected function setUp(): void
    {
        $this->browser = new Browser([CURLOPT_TIMEOUT => 10]);
    }

    public function testRebindingMidFlightLetsRequestComplete(): void
    {
        $promise = $this->browser->get(self::$base . '/slow');
        $this->browser = $this->browser->withTimeout(5);

        $response = Async\await($promise);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($this->browser->isIdle());
    }

    public function testCloneSeesRequestsStartedOnOriginal(): void
    {
        $promise = $this->browser->get(self::$base . '/slow');
        $clone = $this->browser->withTimeout(5);

        $this->assertFalse($clone->isIdle(), 'clone must see requests started on the instance it was derived from');
        Async\await($promise);
        $this->assertTrue($clone->isIdle());
        $this->assertTrue($this->browser->isIdle());
    }

    public function testCancelAllOnCloneCancelsRequestStartedOnOriginal(): void
    {
        $promise = $this->browser->get(self::$base . '/slow');
        $clone = $this->browser->withTimeout(5);
        $clone->cancelAll();

        $this->setExpectedException(RuntimeException::class, 'Request cancelled');
        Async\await($promise);
    }

    public function testDroppingCloneDoesNotCancelRequests(): void
    {
        $promise = $this->browser->get(self::$base . '/slow');
        $clone = $this->browser->withTimeout(5);
        unset($clone);
        gc_collect_cycles();

        $response = Async\await($promise);
        $this->assertSame(200, $response->getStatusCode());
    }

    public function testNewBrowserHasSeparateRequestState(): void
    {
        $other = new Browser([CURLOPT_TIMEOUT => 10]);
        $promise = $this->browser->get(self::$base . '/slow');

        $this->assertFalse($this->browser->isIdle());
        $this->assertTrue($other->isIdle(), 'a new Browser must not share transaction state');

        $other->cancelAll(); // must not touch the first browser's request

        $response = Async\await($promise);
        $this->assertSame(200, $response->getStatusCode());
    }

    public static function provideIssueOrder(): array
    {
        return [
            'default browser issues first (its curl tick settles both)' => ['default', 'clone'],
            'accepting clone issues first (its curl tick settles both)' => ['clone', 'default'],
        ];
    }

    /**
     * Clones share one BrowserState, so transactions settle inside whichever
     * family member scheduled the shared curl tick. Each request must still be
     * settled with the reject-error-response configuration of the instance that
     * ISSUED it, not of the instance that happens to run the tick.
     *
     * @dataProvider provideIssueOrder
     */
    public function testOverlappingRequestsSettleWithTheirOwnRejectErrorResponseConfiguration(string $first, string $second): void
    {
        $browsers = [
            'default' => $this->browser, //rejects error responses (default)
            'clone' => $this->browser->withRejectErrorResponse(false), //resolves them
        ];

        //whichever request is issued first owns the shared curl tick for as long
        //as any family request is in flight
        $promises = [
            $first => $browsers[$first]->get(self::$base . '/slow-404'),
            $second => $browsers[$second]->get(self::$base . '/slow-404'),
        ];

        $settle = static function (PromiseInterface $promise): PromiseInterface {
            return $promise->then(
                static function (ResponseInterface $response) {
                    return $response;
                },
                static function (Throwable $error) {
                    return $error;
                }
            );
        };

        /** @var PromiseInterface<array{default: ResponseInterface|Throwable, clone: ResponseInterface|Throwable}> $all */
        $all = \React\Promise\all([
            'default' => $settle($promises['default']),
            'clone' => $settle($promises['clone']),
        ]);
        $results = Async\await($all);

        $this->assertInstanceOf(ResponseException::class, $results['default'], 'default browser must reject the 404');
        assert($results['default'] instanceof ResponseException);
        $this->assertSame(404, $results['default']->getResponse()->getStatusCode());

        $this->assertInstanceOf(ResponseInterface::class, $results['clone'], 'withRejectErrorResponse(false) clone must resolve the 404');
        assert($results['clone'] instanceof ResponseInterface);
        $this->assertSame(404, $results['clone']->getStatusCode());
        $this->assertSame('not found', (string)$results['clone']->getBody());

        $this->assertTrue($browsers['default']->isIdle());
        $this->assertTrue($browsers['clone']->isIdle());
    }

    /**
     * PSR-18 sendRequest() internally issues on a withRejectErrorResponse(false)
     * clone: while family traffic keeps the default browser's curl tick running,
     * a 4xx response must still be RETURNED (PSR-18 forbids throwing for 4xx/5xx)
     * instead of surfacing as a NetworkException-wrapped ResponseException.
     */
    public function testSendRequestReturnsErrorResponseWhileFamilyRequestIsInFlight(): void
    {
        $default = $this->browser;

        //a stalled request on the default browser keeps its curl tick running
        $inFlight = $default->get(self::$base . '/slow-404');
        $drained = $inFlight->then(null, static function (): void {
            //observe the (expected) rejection without failing the test
        });

        $request = new \React\Http\Message\Request('GET', self::$base . '/slow-404');
        $response = $default->sendRequest($request);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('not found', (string)$response->getBody());

        Async\await($drained);
        $this->assertTrue($default->isIdle());
    }
}
