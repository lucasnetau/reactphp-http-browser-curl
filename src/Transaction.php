<?php declare(strict_types=1);

namespace EdgeTelemetrics\React\Http;

use CurlHandle;
use React\Promise\Deferred;
use React\Stream\ThroughStream;
use function curl_multi_close;
use function curl_multi_remove_handle;
use function curl_pause;
use function curl_setopt;
use function fclose;
use function is_resource;
use function strlen;

final class Transaction {

    const STATUS_CONNECTING = 'connecting';
    const STATUS_UPLOADING = 'uploading';

    const STATUS_DOWNLOADING = 'downloading';

    const STATUS_DONE = 'done';

    /** Largest total size of response headers (all redirect hops and 1xx responses included) */
    private const MAX_RESPONSE_HEADER_SIZE = 262144; //256 KiB

    public string $status = self::STATUS_CONNECTING;

    /** Raw response headers (all hops), bounded by MAX_RESPONSE_HEADER_SIZE */
    public string $headers = '';

    private bool $closed = false;

    /** Whether the cURL handles and streams have actually been released */
    private bool $tornDown = false;

    public readonly float $start;

    /**
     * Failure recorded by a cURL callback that cannot be reported from inside the callback
     * (libcurl must not have its handles removed while curl_multi_exec() is running).
     * curlTick() rejects the promise with this exception once the transfer has completed.
     */
    public ?\Throwable $error = null;

    /**
     * Reject the request promise with a ResponseException for non-2xx status codes
     * (Browser::withRejectErrorResponse()). Captured from the issuing Browser when the
     * request is started: transactions settle inside whichever family member scheduled
     * the shared curl tick, so per-instance configuration must travel with the request
     * instead of being read from whichever instance happens to settle it.
     */
    public bool $obeySuccessCode = true;

    /** Whether the issuing Browser has SSRF protection enabled (CURLE_ABORTED_BY_CALLBACK message) */
    public bool $ssrfProtection = false;

    /**
     * Whether the response promise has already been settled while the transfer kept
     * running. Streaming responses settle at the first body byte; curlTick() must not
     * settle them (or reconstruct the response) a second time at transfer completion.
     */
    public bool $responseSettled = false;

    /**
     * @param \CurlMultiHandle $multi
     * @param CurlHandle $curl
     * @param Deferred $deferred
     * @param ThroughStream|resource|null $file
     * @param BrowserState $state
     * @param bool $ownsMulti Whether $multi is private to this transaction (closed on teardown)
     */
    public function __construct(public \CurlMultiHandle $multi, public CurlHandle $curl, public Deferred $deferred, public $file, private BrowserState $state, private bool $ownsMulti = true) {
        $this->start = hrtime(true);

        //Collect raw response headers (all hops) in a bounded string: a malicious server
        //cannot exhaust memory with an endless header block. Holding the text directly
        //avoids a php://memory stream per request.
        $headerBytes = 0;
        curl_setopt($curl, CURLOPT_HEADERFUNCTION, function($curl, $data) use (&$headerBytes) {
            $length = strlen($data);
            $headerBytes += $length;

            if ($headerBytes > self::MAX_RESPONSE_HEADER_SIZE) {
                //record the failure and abort the transfer, but do not remove or close the
                //cURL handles here: this runs inside a libcurl callback (see curlTick())
                if (!$this->closed && $this->error === null) {
                    $this->error = new \OverflowException(
                        'Response headers size of ' . $headerBytes . ' bytes exceeds maximum of ' . self::MAX_RESPONSE_HEADER_SIZE . ' bytes',
                        \defined('SOCKET_EMSGSIZE') ? \SOCKET_EMSGSIZE : 90
                    );
                }
                return 0;
            }

            $this->headers .= $data;
            return $length;
        });
    }

    public function close() : void {
        if ($this->closed) {
            return;
        }

        // Mark closed before touching the deferred below: cancelling it invokes the
        // canceller, which may call close() again. That nested call must be a no-op.
        $this->closed = true;

        // Detach the deferred before cancelling it so a nested close() from the canceller has
        // nothing left to do.
        $deferred = $this->deferred;
        unset($this->deferred);

        try {
            $this->releaseCurlHandles();
        } finally {
            // Reject a still-pending request with "Request cancelled"
            $deferred->promise()->cancel();
        }
    }

    public function __destruct() {
        if ($this->closed) {
            return;
        }

        // Destroyed mid-flight: release the cURL resources, but do NOT settle the
        // promise. A transaction whose transfer never completed can only reach
        // destruction once nothing live references it anymore - any pending consumer
        // of the request promise keeps the Browser, its in-progress pool and therefore
        // this instance strongly reachable (promise -> canceller -> Browser ->
        // inProgress -> transaction). Rejecting here could only ever reach await()
        // handlers that are as unreachable as the promise itself, and the synchronous
        // delivery happens inside the collector: resuming such a stale handler throws
        // FiberError("Cannot resume a fiber that is not suspended"), which
        // react/promise then reports as an unhandled rejection.
        $this->closed = true;
        unset($this->deferred);

        $this->releaseCurlHandles();
    }

    /**
     * Queue or perform the cURL teardown, according to whether libcurl callbacks are
     * currently on the stack.
     */
    private function releaseCurlHandles() : void {
        if ($this->state->curlCallbackDepth > 0) {
            // libcurl forbids removing an easy handle from a multi handle from within
            // any of its callbacks (reachable through streaming response handlers that
            // call cancelAll()). Keep the transaction alive and let the browser release
            // the cURL resources once the outermost curl_multi_exec() has returned.
            $this->state->pendingTeardown[] = $this;
        } else {
            $this->closeNow();
        }
    }

    /**
     * Release the cURL handles and streams. Must only be called outside of any libcurl
     * callback (Browser::flushPendingTeardown() does this for deferred closes).
     */
    public function closeNow() : void {
        if ($this->tornDown) {
            return;
        }
        $this->tornDown = true;

        curl_pause($this->curl, CURLPAUSE_CONT);
        curl_multi_remove_handle($this->multi, $this->curl);
        if ($this->ownsMulti) {
            curl_multi_close($this->multi);
        }
        curl_setopt($this->curl, CURLOPT_XFERINFOFUNCTION, null);
        curl_setopt($this->curl, CURLOPT_WRITEFUNCTION, null);
        curl_setopt($this->curl, CURLOPT_READFUNCTION, null);
        curl_setopt($this->curl, CURLOPT_HEADERFUNCTION, null);
        unset($this->multi);
        unset($this->curl);
        if (is_resource($this->file)) {
            fclose($this->file);
        } elseif ($this->file instanceof ThroughStream && $this->file->isReadable()) {
            // A cancelled or aborted transfer must still terminate the consumer's body
            // stream: 'close' without 'end' (cancellation is not a successful end), so a
            // consumer waiting on the stream is never left hanging. Transactions settled
            // by Browser::completeTransaction() have already ended (or errored) the
            // stream, which the isReadable() guard skips here.
            $this->file->close();
        }
    }

    public function isClosed() : bool {
        return $this->closed;
    }

}
