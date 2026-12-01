# reactphp-http-browser-curl
Implementation of an Async HTTP client using CURL.

## Why not use package react/http Browser?
Using cURL allows for HTTP/2+3, connection pooling (with keep-alive), and the extraction of timing data for the requests. This functionality is not available though the ReactPHP Browser implementation

## Requirements

The package is compatible with PHP 8.2+ and requires the cURL extension and [react/event-loop](https://github.com/reactphp/http) library.

## Installation

You can add the library as project dependency using [Composer](https://getcomposer.org/):

```sh
composer require edgetelemetrics/reactphp-http-browser-curl
```

## Examples
See [/examples](/examples) directory. Examples based on examples from reactphp/http under MIT License

## Timing
Request timing values are returned in the PSR7 Response object headers under the key [Server-Timing](https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Server-Timing)

## Configuration
The Browser can be configured with standard CURLOPT_* parameters given via the constructor.

```php
$browser = new Browser([
    CURLOPT_TIMEOUT => 20,
    CURLOPT_DOH_URL => 'https://1.1.1.1/dns-query',
    CURLOPT_DNS_SERVERS => '1.1.1.1',
]);
```

### Request methods

`get()`, `head()`, `post()`, `put()`, `patch()`, `delete()` and `options()` are provided as convenience methods. `request($method, $url, $headers, $body)` and `requestStreaming()` accept any valid HTTP method: `TRACE`, `QUERY`, WebDAV methods such as `PROPFIND`/`MKCOL`, and any other RFC 7230 token, all sent verbatim. `HEAD` and `TRACE` never send a request body (RFC 9110). `CONNECT` is rejected with an `InvalidArgumentException`, as it creates a tunnel rather than a request/response exchange.

The Browser also implements PSR-18 `Psr\Http\Client\ClientInterface`, so it can be used where a synchronous PSR-18 client is expected:

```php
$request = new GuzzleHttp\Psr7\Request('QUERY', $url, [], $body);
$response = $browser->sendRequest($request); // blocks by driving the event loop
```

Transport failures throw `EdgeTelemetrics\React\Http\Io\NetworkException` and invalid requests throw `EdgeTelemetrics\React\Http\Io\RequestException`; 4xx/5xx responses are returned rather than thrown.

### Security
Only `http://` and `https://` request URLs are accepted; any other scheme is rejected with an `InvalidArgumentException`. As a defence in depth, `CURLOPT_PROTOCOLS` and `CURLOPT_REDIR_PROTOCOLS` default to `CURLPROTO_HTTP | CURLPROTO_HTTPS`, so redirects to schemes such as `file://` are blocked as well. Passing your own `CURLOPT_PROTOCOLS` / `CURLOPT_REDIR_PROTOCOLS` to the constructor overrides the cURL-level restriction (the request URL itself must still be HTTP(S)).

`withBase()` is a convenience for resolving relative URLs, not a host allow-list: absolute and protocol-relative URLs replace the base entirely (matching react/http). Allow-list hosts yourself if request URLs can come from untrusted input.

Response headers are capped at 256 KiB per transfer (all redirect hops included); larger header blocks abort with an `OverflowException` instead of exhausting memory. A `Content-Length` header supplied for a streamed upload must be numeric, otherwise the request is rejected. Constructor options that the transport relies on (`CURLOPT_FILE`, `CURLOPT_WRITEHEADER`, `CURLOPT_HEADERFUNCTION`, `CURLOPT_WRITEFUNCTION`, `CURLOPT_READFUNCTION`, `CURLOPT_INFILE`, `CURLOPT_XFERINFOFUNCTION`, `CURLOPT_PROGRESSFUNCTION`, `CURLOPT_HEADER` other than `false`, and `CURLOPT_POSTFIELDS`) are rejected with an `InvalidArgumentException` rather than silently corrupting response handling.

`$browser->withSsrfProtection()` rejects requests that connect to a non-public address (loopback, RFC 1918, link-local, CGNAT, multicast, unique-local IPv6, and IPv4-mapped IPv6 addresses). The check uses `CURLOPT_PREREQFUNCTION` and runs after the connection is established but before any request is sent, on every connection and every redirect hop, so DNS rebinding and obfuscated IP literals (`127.1`, decimal/hex forms) cannot bypass it. It is **disabled by default** and requires **PHP 8.4+**; enabling it on older PHP throws a `RuntimeException` rather than silently doing nothing. Note that the TCP/TLS handshake still happens before the check, and a configured proxy is not inspected (the proxy's address is checked instead).

```php
$browser = (new Browser())->withSsrfProtection();
```

### Timeouts
Requests use PHP's `default_socket_timeout` (60 seconds by default) when no explicit timeout is set. Use `$browser->withTimeout(5)` for a custom value, `$browser->withTimeout(true)` to re-enable the default, or `$browser->withTimeout(false)` to disable timeouts entirely. A `CURLOPT_TIMEOUT` / `CURLOPT_TIMEOUT_MS` passed to the constructor takes precedence over the default.

### Response compression
Response bodies are returned exactly as sent; no `Accept-Encoding` header is sent by default. To let cURL negotiate and transparently decode compressed responses, pass `CURLOPT_ACCEPT_ENCODING` in the constructor:

```php
$browser = new Browser([CURLOPT_ACCEPT_ENCODING => '']);
```

Note that cURL decodes the body but the response headers still describe the compressed wire format (`Content-Encoding`, `Content-Length`), so the `Content-Length` header and the streaming body's `getSize()` may not match the decoded body length.

### Connection Reuse
Each instance of Browser shares a Connection pool, DNS cache, SSL cache, and Cookie Jar. An example of this can be seen in [/examples/connection_pooling.php](/examples/connection_pooling.php) script.

### Shared multi handle
Requests are driven through a single shared `CurlMultiHandle` per Browser family, so with N concurrent requests each event-loop tick performs one `curl_multi_exec()` + `curl_multi_select()` poll instead of N of each. Responses are still settled individually as soon as libcurl reports each transfer complete (`curl_multi_info_read()`), so slow downloads never delay fast ones. Pass `withSharedMultiHandle(false)` to fall back to one multi handle per request:

```php
$browser = (new Browser())->withSharedMultiHandle(false);
```

The download buffer defaults to 256 KiB (`CURLOPT_BUFFERSIZE`, overridable through the constructor); this keeps the number of `curl_multi_exec()` iterations per byte low. libcurl 8.7+ shares the receive buffer between handles in a multi handle; older versions allocate it per active handle, so the buffer can cost up to 256 KiB per concurrent download there.

Local benchmark (`php benchmarks/shared-multi.php`, PHP 8.5 / libcurl 8.23, 5 runs, median CPU time, default buffer):

| workload | per-request | shared | change |
| --- | --- | --- | --- |
| 100 × 64 KiB immediate | 46.5 ms | 8.8 ms | **-81%** |
| 40 × 8 KiB over 1 s | 378.9 ms | 160.7 ms | **-58%** |
| 30 × delayed 300 ms | 100.5 ms | 47.8 ms | **-53%** |
| 1 × 2 s + 35 fast/medium | 133.7 ms | 98.2 ms | -27% (fast responses settle at ~410 ms, long before the 2 s transfer ends) |
| 8 × 8 MiB bulk | 207.6 ms | 215.6 ms | ≈parity in quiet runs; up to ~20% slower on a loaded machine (server-bound workload) |

Tests: `tests/SharedMultiHandleTest.php`.

### Consuming streaming bodies inside coroutines
`requestStreaming()` hands you an event-emitting body (`ReadableStreamInterface`). Consuming it inside a coroutine requires a "wait for the next event" pattern, and the obvious way to write it is wrong:

```php
// BROKEN waker
$waiter->resolve(null); // await() resumes the suspended fiber INSIDE this call:
                         // the consumer processes its event and installs its NEXT waiter
$waiter = null;          // ...and only then does this run, clobbering the NEW waiter.
                         // The next event finds the slot empty and is dropped -> hang.
```

`Deferred::resolve()` delivers its handlers synchronously (documented react/promise contract) and `React\Async\await()` resumes a suspended fiber inside that very `resolve()` call — so any bookkeeping performed after resolving runs after the resumed fiber has executed arbitrary consumer code. The rule: **complete all bookkeeping on shared state before doing anything that can synchronously re-enter user code — resolve() last.** This failure is timing-dependent and ships easily: an event burst makes it deterministic, sparse events mask it in tests.

`AsyncStreamReader` is the supported primitive so the pattern exists once, with the re-entry edge covered by tests:

```php
use EdgeTelemetrics\React\Http\AsyncStreamReader;
use React\Async;

$browser->requestStreaming('GET', $url)->then(function (ResponseInterface $response): void {
    $reader = AsyncStreamReader::fromResponse($response); // null when the body is buffered
    React\Async\async(function () use ($reader): void {
        try {
            // read() resolves with the next chunk, null once the body completes,
            // and rejects if the transfer fails mid-body
            while (null !== ($chunk = React\Async\await($reader->read()))) {
                // process $chunk ...
            }
        } catch (Throwable $e) {
            // the transfer failed mid-body (truncated response, timeout, ...)
        }
    })();
});
```

- `read()` buffers events that arrive between reads and delivers them in arrival order; it must be awaited before the next call — a second outstanding `read()` throws a `LogicException`, converting the dangerous misuse (a clobbered or doubled waiter) into a debuggable synchronous error.
- Chunks that arrived before a failure are delivered first; the failure then rejects every subsequent `read()` with the same error.
- `'close'` is treated as the universal terminal signal, so a body closed without `'end'` (cancellation) still completes the reader with `null`.
- `stop()` detaches the reader and settles a pending `read()` with `null`. The reader never closes the body stream — the consumer owns it.
- Construct the reader promptly (inside the response handler, before the body can complete or fail): a body that already terminated cannot deliver its `'error'` event to a reader attached afterwards.
- The reader works with any react stream, not only this package's response bodies.

See [examples/23-client-streaming-async-reader.php](/examples/23-client-streaming-async-reader.php) for a runnable line-decoding loop and `tests/AsyncStreamReaderTest.php` for the full contract.

## Connection Metadata
### Connection Timing
The request/response timing is provided though the header '`ServerTiming`' in the Response object.

Each timing point is defined as `<timing point>;dur=<duration in second>`

* namelookup_time
* connect_time
* appconnect_time
* pretransfer_time
* redirect_time
* starttransfer_time
* total_time

### Connection Details
Additional request/response metadata is provided though the header '`X-Connection`' in the Response object.

Key/Value pairs are as follows:

* effective_url=`<final url after any redirects>`
* connection;count=`<number of connections opened during the request, 0 if existing connection reused>`
* redirect;count=`<number of redirects followed>`
* upload;size=`<bytes sent in request(headers+body) including redirects>`;speed=`<overall bytes per second upload>`
* download;size=`<bytes received in response(headers+body) including redirects>`;speed=`<overall bytes per second download>`

## License

MIT, see [LICENSE file](LICENSE).

### Contributing

Bug reports (and small patches) can be submitted via the [issue tracker](https://github.com/lucasnetau/reactphp-http-browser-curl/issues). Forking the repository and submitting a Pull Request is preferred for substantial patches.
