<?php declare(strict_types=1);

namespace EdgeTelemetrics\React\Http\Tests;

use EdgeTelemetrics\React\Http\Browser;
use EdgeTelemetrics\React\Http\BrowserState;
use EdgeTelemetrics\React\Http\Transaction;
use PHPUnit\Framework\TestCase;
use React\Promise\Deferred;

class TransactionTest extends TestCase
{
    public function testCloseIsIdempotentAndToleratesReentrantCloseFromCanceller(): void
    {
        $multi = curl_multi_init();
        $curl = curl_init('http://127.0.0.1:1/');
        curl_multi_add_handle($multi, $curl);

        $cancellations = 0;
        $transaction = null;
        $deferred = new Deferred(static function () use (&$transaction, &$cancellations): void {
            $cancellations++;
            // Browser's deferred canceller closes the transaction when the promise is
            // cancelled; this must not repeat the cURL cleanup or cancel recursively.
            $transaction->close();
        });

        $transaction = new Transaction(
            $multi,
            $curl,
            $deferred,
            fopen('php://memory', 'w+'),
            new BrowserState()
        );

        $transaction->close();

        $this->assertTrue($transaction->isClosed());
        $this->assertSame(1, $cancellations);

        // A second close (e.g. from __destruct()) must be a no-op
        $transaction->close();
        $this->assertTrue($transaction->isClosed());
        $this->assertSame(1, $cancellations);
    }

    public function testCloseDefersCurlTeardownWhileInsideCurlCallback(): void
    {
        $state = new BrowserState();
        $multi = curl_multi_init();
        $curl = curl_init('http://127.0.0.1:1/');
        curl_multi_add_handle($multi, $curl);

        $deferred = new Deferred();
        $transaction = new Transaction(
            $multi,
            $curl,
            $deferred,
            fopen('php://memory', 'w+'),
            $state
        );

        // Simulate being called from inside curl_multi_exec() (e.g. cancelAll() from a
        // streaming response handler): the cURL handles must stay attached until the
        // outermost exec has returned.
        $state->curlCallbackDepth = 1;

        $transaction->close();

        $this->assertTrue($transaction->isClosed());
        $this->assertCount(1, $state->pendingTeardown);
        $this->assertSame($transaction, $state->pendingTeardown[0]);
        $this->assertTrue(isset($transaction->multi), 'cURL handles must not be released from inside a libcurl callback');
        $this->assertTrue(isset($transaction->curl), 'cURL handles must not be released from inside a libcurl callback');

        // Browser::flushPendingTeardown() equivalent
        $state->curlCallbackDepth = 0;
        $pending = $state->pendingTeardown;
        $state->pendingTeardown = [];
        foreach ($pending as $pendingTransaction) {
            $pendingTransaction->closeNow();
        }

        $this->assertFalse(isset($transaction->multi));
        $this->assertFalse(isset($transaction->curl));

        // closeNow() must be idempotent
        $transaction->closeNow();
        $this->assertFalse(isset($transaction->multi));
    }

    public function testDestructorOfOrphanedTransactionDoesNotSettlePromise(): void
    {
        $state = new BrowserState();
        $multi = curl_multi_init();
        $curl = curl_init('http://127.0.0.1:1/');
        curl_multi_add_handle($multi, $curl);

        $cancellations = 0;
        $rejections = [];
        $deferred = null;
        $deferred = new Deferred(static function () use ($state, $curl, &$cancellations, &$deferred): void {
            // Mirrors Browser's canceller (src/Browser.php): detach the transaction
            // and settle the request promise with "Request cancelled".
            $cancellations++;
            if ($state->inProgress->offsetExists($curl)) {
                unset($state->inProgress[$curl]);
            }
            $deferred->reject(new \RuntimeException('Request cancelled'));
        });
        $deferred->promise()->then(null, static function (\Throwable $reason) use (&$rejections): void {
            $rejections[] = $reason;
        });

        $transaction = new Transaction(
            $multi,
            $curl,
            $deferred,
            fopen('php://memory', 'w+'),
            $state
        );
        // Mirror Browser::execRequest(): the in-flight transaction is registered in
        // the shared pool. Together with the deferred's canceller closure (which
        // captures the state) this forms the reference cycle the collector uses to
        // free an abandoned request family: Transaction -> Deferred -> Promise ->
        // canceller -> BrowserState -> inProgress -> Transaction.
        $state->inProgress[$curl] = $transaction;

        // Orphan the transaction mid-flight (transfer never completed, promise never
        // settled) and destroy it. Releasing the cURL handles is fine; settling the
        // promise from inside the destructor is not: any live consumer of the
        // promise would keep this transaction strongly reachable, so the rejection
        // could only ever reach abandoned await() handlers. Drop every root so the
        // reference cycle above is the only thing keeping the family alive.
        $weak = \WeakReference::create($transaction);
        unset($transaction, $deferred, $state, $curl, $multi);
        \gc_collect_cycles();

        $this->assertNull($weak->get(), 'the abandoned transaction must be collected');
        $this->assertSame(0, $cancellations, 'Transaction::__destruct() must not cancel the request promise');
        $this->assertSame([], $rejections, 'Transaction::__destruct() must not reject the request promise');
    }

    /**
     * Reproduces the production failure: "Unhandled promise rejection with
     * FiberError: Cannot resume a fiber that is not suspended" raised when a
     * garbage-collected in-flight request rejected its promise into an await()
     * that had already been abandoned by its fiber.
     */
    public function testGarbageCollectedAbandonedRequestDoesNotThrowIntoStaleAwait(): void
    {
        $captured = [];
        \React\Promise\set_rejection_handler(static function (\Throwable $reason) use (&$captured): void {
            $captured[] = $reason;
        });

        try {
            // Drain garbage from earlier tests so only this scenario can reach the handler.
            \gc_collect_cycles();

            $loop = new \React\EventLoop\StreamSelectLoop();
            $browser = new Browser([], $loop);

            // Nothing listens on port 1 and the loop is never run, so the request
            // stays in flight (its promise pending) indefinitely.
            $promise = $browser->get('http://127.0.0.1:1/');
            $timed = \React\Promise\Timer\timeout($promise, 10.0, $loop);

            // Consume the request like an application would: the fiber suspends in
            // await() and is then resumed by an application-level abort (cancelled
            // turn/tool/task) without the request promise ever settling. This leaves
            // a stale await() handler attached to the still-pending promise.
            $fiber = new \Fiber(static function () use ($timed): void {
                try {
                    \React\Async\await($timed);
                } catch (\Throwable) {
                    // aborted through an application-level mechanism
                }
            });
            $fiber->start();
            $fiber->throw(new \RuntimeException('generation aborted'));

            // A runtime that aborts fibers externally must drop its bookkeeping of
            // what the dead fiber was awaiting (React\Async\async() does the same
            // in its fiber's finally). Otherwise the static map pins the pending
            // promise - and with it the whole request family - until shutdown.
            \React\Async\FiberMap::unsetPromise($fiber);

            // Drop every reference: the Browser, its in-progress pool, the pending
            // promise chain and the terminated fiber become cyclic garbage. The
            // collector must free the transfer without settling the promise.
            unset($fiber, $timed, $promise, $browser, $loop);
            \gc_collect_cycles();
            \gc_collect_cycles();

            $unhandled = array_values(array_filter($captured, static function (\Throwable $reason): bool {
                return $reason instanceof \FiberError
                    || \str_contains($reason->getMessage(), 'Request cancelled');
            }));

            $this->assertSame(
                [],
                $unhandled,
                'GC of an abandoned in-flight request must not reject its promise into a stale await()'
            );
        } finally {
            \React\Promise\set_rejection_handler(null);
        }
    }
}
