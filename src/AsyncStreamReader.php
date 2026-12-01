<?php declare(strict_types=1);

namespace EdgeTelemetrics\React\Http;

use LogicException;
use Psr\Http\Message\ResponseInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use React\Stream\ReadableStreamInterface;
use Throwable;
use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * Coroutine-safe reader for streaming response bodies.
 *
 * `Browser::requestStreaming()` hands the consumer an event-emitting body
 * (`ReadableStreamInterface`). Inside a ReactPHP coroutine, consuming that body
 * requires a "wait for the next event" pattern, and the obvious way to write it
 * is wrong: `Deferred::resolve()` delivers its handlers synchronously, and
 * `React\Async\await()` resumes a suspended fiber inside that very `resolve()`
 * call. Any bookkeeping performed *after* resolving therefore runs *after* the
 * resumed fiber has executed arbitrary consumer code - including installing its
 * next waiter. A waker that resolves a waiter and then clears the waiter slot
 * clobbers the NEW waiter and the next event is dropped, hanging the consumer.
 *
 * The rule this class enforces: **complete all bookkeeping on shared state
 * before doing anything that can synchronously re-enter user code - resolve()
 * last.** A pending `read()` is handed its outcome (chunk, EOF or failure)
 * after the waiter slot has already been cleared, so a re-entrant `read()` can
 * never observe or clobber it.
 *
 * ```php
 * $browser->requestStreaming('GET', $url)->then(function (ResponseInterface $response): void {
 *     $reader = AsyncStreamReader::fromResponse($response);
 *     React\Async\async(static function () use ($reader): void {
 *         try {
 *             while (null !== ($chunk = React\Async\await($reader->read()))) {
 *                 // process $chunk ...
 *             }
 *         } catch (Throwable $e) {
 *             // the transfer failed mid-body
 *         }
 *     })();
 * });
 * ```
 *
 * The reader works with any react stream, not only this package's response
 * bodies. Events observed between reads are buffered in arrival order, so a
 * consumer that spends time processing one chunk never loses the next.
 */
final class AsyncStreamReader
{
    /** @var list<string> body chunks that arrived while no read was outstanding */
    private array $queue = [];

    /** @var ?Deferred<string|null> the single outstanding read(), never observed re-entrantly */
    private ?Deferred $waiter = null;

    private bool $done = false;

    private ?Throwable $error = null;

    /**
     * The listeners attached to the stream, kept so stop() can remove exactly
     * these and nothing else. The closures capture $this, so while attached the
     * reader and the stream reference each other (like react/http's own body
     * bridge); every terminal path and stop() breaks the cycle.
     *
     * @var array<string, callable>
     */
    private array $listeners = [];

    /**
     * Attaches listeners immediately; events observed before the first read()
     * are buffered in arrival order. A stream that is already closed or
     * unreadable at construction is treated as completed (read() would
     * otherwise hang forever) - construct the reader inside the response
     * promise handler, before the body can complete or fail, to observe the
     * terminal 'error' event of a failed transfer.
     */
    public function __construct(private readonly ReadableStreamInterface $stream)
    {
        if (!$stream->isReadable()) {
            $this->done = true;
            return; //no event can ever fire: nothing to attach
        }

        $this->listeners = [
            'data' => function ($chunk): void {
                $this->onData((string)$chunk);
            },
            'end' => function (): void {
                $this->finish();
            },
            'close' => function (): void {
                $this->finish();
            },
            'error' => function (Throwable $error): void {
                $this->fail($error);
            },
        ];
        foreach ($this->listeners as $event => $listener) {
            $stream->on($event, $listener);
        }
    }

    /**
     * Resolves with the next buffered body chunk, `null` once the body has
     * completed, and rejects with the stream failure otherwise. MUST be awaited
     * before the next call (single-flight); a second outstanding read() throws
     * a `LogicException` immediately, converting the most dangerous misuse into
     * a debuggable synchronous error.
     *
     * Chunks that arrived before a failure are delivered first; the failure
     * surfaces once everything that arrived has been consumed. After a failure
     * every read() rejects with the same exception. Must be called inside a
     * coroutine (the returned promise is awaited with `React\Async\await()`).
     *
     * @return PromiseInterface<string|null>
     */
    public function read(): PromiseInterface
    {
        if ($this->queue !== []) {
            return resolve(array_shift($this->queue));
        }
        if ($this->error !== null) {
            return reject($this->error);
        }
        if ($this->done) {
            return resolve(null);
        }
        if ($this->waiter !== null) {
            throw new LogicException('read() must be awaited before calling read() again');
        }

        return ($this->waiter = new Deferred())->promise();
    }

    /**
     * Detach the listeners and drop buffered state. The reader never closes the
     * body stream; the consumer owns it. A read suspended at this moment is
     * completed with `null` so it cannot hang; subsequent read() calls resolve
     * `null` (a failure already observed still rejects, it is not erased).
     */
    public function stop(): void
    {
        foreach ($this->listeners as $event => $listener) {
            $this->stream->removeListener($event, $listener);
        }
        $this->listeners = [];

        //all shared state settles BEFORE the hand-off below can re-enter the
        //suspended consumer: a re-entrant read() observes done and resolves
        //null instead of arming a waiter no event will ever settle
        $this->queue = [];
        $this->done = true;

        $waiter = $this->waiter;
        $this->waiter = null;
        if ($waiter !== null) {
            $waiter->resolve(null);
        }
    }

    /**
     * Convenience factory: `null` when the body is buffered (not evented) and
     * can be read synchronously from the PSR-7 stream, a reader otherwise.
     */
    public static function fromResponse(ResponseInterface $response): ?self
    {
        $body = $response->getBody();

        return $body instanceof ReadableStreamInterface ? new self($body) : null;
    }

    /**
     * Hand the pending read its chunk. The waiter slot is captured and cleared
     * BEFORE resolving: resolve() resumes the awaiting fiber synchronously,
     * that fiber re-enters read() inside the resolve() frame and may arm its
     * next waiter there. Nothing after the hand-off may mutate shared state.
     */
    private function onData(string $chunk): void
    {
        $waiter = $this->waiter;
        $this->waiter = null;
        if ($waiter !== null) {
            $waiter->resolve($chunk);
            return;
        }

        $this->queue[] = $chunk;
    }

    /**
     * 'end' AND 'close' both complete: success emits 'end' followed by
     * 'close', a failed transfer emits 'error' followed by 'close', and
     * cancellation emits 'close' alone. 'close' is the universal terminal
     * signal; the $done guard makes the second event a no-op.
     */
    private function finish(): void
    {
        //all bookkeeping before any hand-off: the resumed fiber re-enters
        //read() inside the resolve() frame
        $this->done = true;
        $this->listeners = []; //the stream is closing: our copies go stale

        $waiter = $this->waiter;
        $this->waiter = null;
        if ($waiter !== null) {
            $waiter->resolve(null);
        }
    }

    private function fail(Throwable $error): void
    {
        //an 'error' is always followed by 'close': the first terminal event
        //records the failure, the second is a no-op
        if (!$this->done) {
            $this->error = $error;
            $this->done = true;
        }
        $this->listeners = [];

        $waiter = $this->waiter;
        $this->waiter = null;
        if ($waiter !== null) {
            $waiter->reject($error);
        }
    }
}
