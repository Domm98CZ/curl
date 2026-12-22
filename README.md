# curl

[![Build Status](https://img.shields.io/github/actions/workflow/status/Domm98CZ/curl/ci.yml?branch=main)](https://github.com/Domm98CZ/curl/actions/workflows/ci.yml) [![Latest Version](https://img.shields.io/packagist/v/domm98cz/curl)](https://packagist.org/packages/domm98cz/curl) [![PHP Version](https://img.shields.io/packagist/php-v/domm98cz/curl)](https://packagist.org/packages/domm98cz/curl) [![License](https://img.shields.io/github/license/Domm98CZ/curl)](LICENSE) [![Downloads](https://img.shields.io/packagist/dt/domm98cz/curl)](https://packagist.org/packages/domm98cz/curl)

Lightweight PSR-7 / PSR-17 / PSR-18 compliant HTTP client for PHP 8.1+, built on `ext-curl`. Fluent builder on top, zero PSR-7 implementation dependency underneath.

## Install

```bash
composer require domm98cz/curl
```

## Quick start

```php
use Domm98CZ\Curl\RequestBuilder;

$response = RequestBuilder::get('https://api.example.com/users')
    ->withHeader('Accept', 'application/json')
    ->withTimeout(5)
    ->send();

$response->getStatusCode();
(string) $response->getBody();
```

A request carrying a credential header (`Authorization`, an API key, anything outside the safelist in [Redirects](#redirects)) is not redirected automatically; you get the 3xx back. Runnable scripts for the main features are in [`examples/`](examples/).

## PSR-18

`Client` implements `Psr\Http\Client\ClientInterface` directly:

```php
use Domm98CZ\Curl\Client;
use Domm98CZ\Curl\Psr7\Request;

$client = new Client();
$response = $client->sendRequest(new Request('GET', 'https://api.example.com'));
```

4xx/5xx responses are returned as an ordinary `ResponseInterface`, never an exception. Exceptions are reserved for transport-level failures (DNS, connection refused, timeout, TLS) and for the local failures listed below; all of them implement `Psr\Http\Client\ClientExceptionInterface`.

`Client` accepts only `http` and `https`: any other scheme is refused with a `RequestException` before a connection is opened, and the transfer is pinned to HTTP(S) so a redirect cannot escalate into `file://`, `ftp://` or any other protocol the local libcurl supports. The client reads the request and URI more than once and relies on the immutability PSR-7 requires; implementations whose accessors change between calls are not supported inputs. Responses are transparently decompressed (`gzip`/`deflate`/`br`); while the library decodes, `Content-Encoding` is dropped and `Content-Length` rewritten to describe what `getBody()` returns. Attach `Options\Encoding` to override that: `new Encoding('gzip')` narrows what is negotiated, and `Encoding::disabled()` (`RequestBuilder::withoutEncoding()`) sends no `Accept-Encoding` and decodes nothing, so the body and its `Content-Encoding`/`Content-Length` stay exactly as the server sent them. One exception: the response a stream handler's `onResponse` receives is built without that knowledge and lacks both headers; the response returned at the end has them, and `StreamHandlerInterface::onHeaderLine()` sees every raw line.

`Domm98CZ\Curl\Contract\HttpClientInterface` extends the PSR-18 interface with `send(RequestInterface, ?OptionsInterface)`. Both `Client` and `RetryClient` implement it, and `RequestBuilder::send()` accepts any implementation, so per-request options survive being wrapped in middleware.

### Redirects

Redirects are followed by default (up to 20 hops); an `https` request can only redirect to another `https` URL. Three guards switch automatic following off for a single request, in which case you receive the 3xx response and decide what to send next:

- **Credentials.** Any header outside this safelist counts as a credential: `Accept`, `Accept-Charset`, `Accept-Encoding`, `Accept-Language`, `Cache-Control`, `Connection`, `Content-Length`, `Content-Type`, `Expect`, `If-Match`, `If-Modified-Since`, `If-None-Match`, `If-Range`, `If-Unmodified-Since`, `Pragma`, `Range`, `Referer`, `TE`, `User-Agent`. So do userinfo in the URI, a caller-supplied `Host` that differs from the URI, and credentials written as raw options: `CURLOPT_COOKIE`, `CURLOPT_USERPWD`, `CURLOPT_USERNAME`, `CURLOPT_PASSWORD`, `CURLOPT_XOAUTH2_BEARER`, or a `CURLOPT_HTTPHEADER` list with a header outside the safelist. Opt back in with `new RedirectPolicy(followWithCredentials: true)`.
- **Pinned request target.** An explicit `withRequestTarget()` differing from the URI path, or any raw `CURLOPT_REQUEST_TARGET`, would be replayed unchanged against whatever host the redirect names. Opt back in with `followWithPinnedRequestTarget: true`.
- **Streamed body.** A body larger than 1 MiB or of unknown size cannot be replayed to the next hop. No opt-in; a `HEAD` sends no body and is never affected.

Each opt-in lifts only its own guard. On a followed cross-host redirect libcurl strips the `Authorization` and `Cookie` headers but replays every other header and a cookie set through `CURLOPT_COOKIE`, so `followWithCredentials: true` alone is enough to leak an API-key header cross-origin. **Enabling both opt-ins at once is the most dangerous state this library can reach**: a pinned target carrying a secret replays unchanged against whatever origin the redirect names. Use `new RedirectPolicy(follow: false)` to disable redirects entirely.

**A request body has no guard of its own.** A 307 or 308 resends a body of up to 1 MiB to whatever origin the redirect names. Disable redirects when you send sensitive data to a server you do not fully trust.

**The credential guard does not see `CURLOPT_NETRC`.** With that raw option libcurl looks the redirect target up in the netrc file too and sends it the credentials stored for that host.

`RedirectPolicy` is a value the option mapper interprets together with the guards it detected. `RawCurlOption(CURLOPT_FOLLOWLOCATION, ...)` placed **after** the policy reaches curl untouched and is the low-level escape hatch, including for the streamed-body guard; placed before it, it is overwritten like any earlier write.

### Options

Every option is a `Contract\CurlOptionInterface` whose `toCurlOptions()` returns the `CURLOPT_*` keys it writes. `RequestOptions` applies options in insertion order; when two write the same key the later one wins and nothing is discarded, so order is security-relevant whenever `withCurlOption()` touches certificate pinning or another sensitive key. "The same key" means the same libcurl setting: `CURLOPT_TIMEOUT`/`CURLOPT_TIMEOUT_MS` and `CURLOPT_CONNECTTIMEOUT`/`CURLOPT_CONNECTTIMEOUT_MS` each set one value, so a write to either key of a pair replaces the other and only the last write survives, whichever unit it used. The one exception is the response size counter, which reads both ceiling keys (see [Transfer limits](#transfer-limits)).

### Exceptions

Transport failures carry the raw curl errno:

```php
try {
    $client->sendRequest($request);
} catch (\Domm98CZ\Curl\Exceptions\NetworkException $exception) {
    if ($exception->getCurlErrno() === CURLE_OPERATION_TIMEDOUT) {
        // distinguishable from CURLE_COULDNT_CONNECT without parsing the message
    }
}
```

Two local failures are not `NetworkException`s and implement `Contract\NonRetryableExceptionInterface`, so `RetryClient` never replays them: `Exceptions\ResponseBufferException` (the library's own `php://temp` response buffer refused a write, for example on a full disk, or `FileSink` could not create, write or move its file; the network is not at fault, and a PHP warning turned into a `\Throwable` by your error handler is available through `getPrevious()`) and `Exceptions\ResponseSizeException` (a `MaxResponseSize` ceiling stopped the response). Both share errno 23 with a genuine write error, so catch the type, not the errno.

#### Secrets in stack traces

PSR-18 requires `getRequest()` on request and network exceptions, so `RequestException`, `NetworkException` and `ResponseSizeException` keep the request they failed on, and any stack trace keeps the arguments of each frame: the request handed to `send()`, the options next to it. Anything secret in them can end up in an error page or a log: the `Authorization` header and any other credential header, userinfo in the URI, the value of a `RawCurlOption`, a password inside a `Proxy` URL. PHP keeps those arguments only while `zend.exception_ignore_args` is `Off` (PHP's built-in default and the development `php.ini`; the production `php.ini` turns it `On`), and from PHP 8.5 a fatal error prints such a trace as well. It is mostly a debug-mode concern, but a debug page that reaches the wrong audience is exactly where it hurts.

- Do not log the whole exception. Log `getMessage()` and `getCurlErrno()`: they describe the failure instead of carrying the request. Messages leave out a rejected header value and redact userinfo that ends with an `@`, but they are not guaranteed to be free of secrets: a malformed URI or request target is quoted with its query string, a malformed URL without an `@` (`http://user:secret`) is quoted whole, and a message from libcurl can repeat part of a URL. `RawResponse::$error` from `sendRaw()` is libcurl's message with nothing redacted.
- **Tracy:** the BlueScreen hides `authorization` out of the box. Add the other headers your application sends to `Debugger::getBlueScreen()->keysToHide`, written in lower case (`cookie`, `x-api-key`, `proxy-authorization`), or set `->scrubber` for anything a key name cannot describe. The request keeps header values under their lower-case names, which is the key the BlueScreen and a scrubber see (`examples/tracy-redaction.php`).
- **Other debuggers and loggers:** use whatever redaction your dumper provides; the library does not configure any of them for you.

## Transfer limits

Connection establishment has a 30-second default limit (`ConnectTimeout::seconds(0)` restores libcurl's own). The total transfer time is unlimited unless a `Timeout` is attached, so long-lived SSE and streaming responses are not cut off by default.

```php
use Domm98CZ\Curl\Options\{ConnectTimeout, LowSpeedLimit, Timeout};

RequestBuilder::get('https://api.example.com/users')
    ->withConnectTimeoutMilliseconds(1000) // ConnectTimeout::milliseconds(1000)
    ->withTimeoutMilliseconds(3500)        // Timeout::milliseconds(3500)
    ->send();

RequestBuilder::get('https://api.example.com/export')
    ->withLowSpeedLimit(1, 30)             // LowSpeedLimit::stalledFor(30): abort after 30 s under 1 B/s
    ->send();
```

`Timeout` and `ConnectTimeout` are built with `::seconds()` or `::milliseconds()` and always write the `_MS` curl key. `seconds(0)` is the documented way to say "no limit" (libcurl's own default for the connect phase); `milliseconds()` rejects `0` and negative values with an `InvalidArgumentException`, because a millisecond budget is always a budget. libcurl documents that its synchronous name resolver cannot honour a timeout below one second and that `CURLOPT_NOSIGNAL` makes name resolution run without a timeout rather than a shorter one, so the library never sets that option for you; sub-second budgets belong on a libcurl with the threaded or c-ares resolver (`curl_version()['features'] & CURL_VERSION_ASYNCHDNS`, true on the official PHP images).

`LowSpeedLimit($bytesPerSecond, $seconds)` maps to `CURLOPT_LOW_SPEED_LIMIT`/`CURLOPT_LOW_SPEED_TIME`: libcurl aborts the transfer (errno 28) once the average speed stays below the rate for the whole window. It is a stall detector, not an idle timeout. Waiting for the first byte counts as zero speed and a server-sent event stream with a sparse heartbeat averages far below 1 B/s, so do not attach it to a streaming endpoint that legitimately goes quiet.

### Production defaults

A PSR-18 consumer that only ever calls `sendRequest()` cannot pass `RequestOptions`, so budgets meant for every request live on the client instance:

```php
use Domm98CZ\Curl\Client;
use Domm98CZ\Curl\Options\{ConnectTimeout, Timeout};
use Domm98CZ\Curl\RequestOptions;

$client = new Client(defaultOptions: new RequestOptions([
    ConnectTimeout::milliseconds(1000),
    Timeout::milliseconds(3500),
]));
```

Default options are applied first, so a per-request option passed to `send()` (or built with `RequestBuilder`) overrides them by the usual later-write-wins rule. They may carry `Options\*` only: a stream handler or a `TransferInfoCollector` is per-transfer state and is refused with an `InvalidArgumentException` from the constructor. `AsyncClient` takes the same `defaultOptions` argument; `Pool::send()` has its batch-level `options` instead.

Response size is opt-in:

```php
$response = RequestBuilder::get('https://api.example.com/export')
    ->withMaxResponseSize(10 * 1024 * 1024)
    ->send();
```

`MaxResponseSize` is one byte ceiling on the decoded body of the final response plus the response headers of every hop, including blocks you never see (`100 Continue`, a proxy's `407`, intermediate redirects). Crossing it throws `ResponseSizeException` (errno 23 from the library's counter, or 63 when libcurl refuses an advertised `Content-Length` up front, `HEAD` included). The chunk that crosses the ceiling is never buffered or handed to a stream handler, though libcurl may deliver up to 16 KiB past the threshold before the abort. Without a ceiling the library bounds neither headers nor trailers, and both are kept in memory; whatever limit applies is the one of your libcurl version, so set a ceiling for servers you do not trust.

Attach `MaxResponseSize` last if anything earlier in the chain also writes `CURLOPT_MAXFILESIZE`: a later write overrides it, and the counter honours the lower of `CURLOPT_MAXFILESIZE`/`CURLOPT_MAXFILESIZE_LARGE`. A ceiling that cannot be read as a positive whole number of bytes is a configuration error and raises a `RequestException` (`UPGRADE.md` has the exact rules).

## JSON, forms, multipart

```php
use Domm98CZ\Curl\Fields;
use Domm98CZ\Curl\MultipartPart;
use Domm98CZ\Curl\Psr17\StreamFactory;

RequestBuilder::post('https://api.example.com/users')->withJson(['name' => 'Ada'])->withAccept('application/json')->send();

RequestBuilder::post('https://api.example.com/users')->withXml($document->saveXML())->send(); // string in, application/xml out

RequestBuilder::post('https://api.example.com/login')
    ->withFormFields(Fields::create()->with('user', 'ada')->with('remember', true))
    ->send();

RequestBuilder::post('https://api.example.com/upload')->withMultipart(
    MultipartPart::field('title', 'Holiday'),
    MultipartPart::file('file', (new StreamFactory())->createStreamFromFile('photo.jpg'), 'photo.jpg')
        ->withContentType('image/jpeg'),
)->send();
```

`Fields` is an immutable, ordered list of name/value pairs: `with()` replaces every pair of a name, `withAdded()` appends one, so repeated names (`tag=a&tag=b`) are expressible. `withFormFields()` and `withQueryParams()` also accept a plain array (`Fields::fromArray()`, bracket notation for nested arrays, nulls dropped). A `MultipartPart::file()` defaults to `application/octet-stream`; name, filename and header values are validated when the part is created.

Part names and filenames reject CR, LF, NUL, quotes and backslashes with an `InvalidArgumentException`; header values reject CR, LF and NUL, and header names and the HTTP method must be RFC 9110 tokens. A part cannot set its own `Content-Disposition`, the library writes it. The multipart body is assembled up front into `php://temp`; a part stream that cannot be read throws its `RuntimeException` instead of yielding an empty part. `withQueryParams()` replaces existing pairs with the same key, keeps every other pair byte for byte and percent-encodes new values per RFC 3986. `getUri()` and `getRequest()` show what `send()` would put on the wire without sending it (`examples/forms.php`).

Bodies up to 1 MiB are handed to libcurl whole (and can be replayed after a 307/308); larger or unknown-size bodies are streamed. Buffered bodies are sent without `Expect: 100-continue`, so a server that never answers with an interim response does not cost a wait per request; streamed bodies keep libcurl's default, which lets a server reject a large upload before it starts. Set the `Expect` header yourself to override either. A `POST` without a body goes out with `Content-Length: 0` and, unless you set one, no `Content-Type`.

Headers: on a PSR-7 `Request` or `Response`, `withHeader($name, [])` removes a header and `withAddedHeader($name, [])` is a no-op (`RequestBuilder` takes string values only). An empty string value is sent as a present-but-empty header (`Authorization;` in curl syntax). `Content-Length` and `Transfer-Encoding` set on the message never reach the wire: libcurl frames the body itself, and forwarding a value that disagrees with the body would be a request-smuggling primitive. `Host` must carry exactly one non-empty value. Use `RawCurlOption`/`withCurlOption()` to own framing yourself.

The transport ignores `withProtocolVersion()` on a request: `Options\HttpVersion` decides instead (see [HTTP/2 and HTTP/3](#http2-and-http3)). Trailers of a chunked response are discarded; they do not appear among the response headers and never reach `onResponse`, only a custom `StreamHandlerInterface::onHeaderLine()` sees them.

An explicit `withRequestTarget()` is honoured on the wire (`OPTIONS *`, absolute-form for proxies), requires libcurl 7.55.0+, and disables automatic redirects (see above).

**`Uri::getPath()` and `Request::getRequestTarget()` collapse a leading `//` to `/`; the wire request does not.** `https://good.example//evil.example/x` reports `/evil.example/x` from both accessors (a PSR-7 conformance requirement) but is sent as `GET //evil.example/x`, which an intermediary may read as protocol-relative. An SSRF allowlist must validate the serialized URI or the actual request line, not `getPath()`.

**The path is sent as the request holds it; dot segments are not collapsed.** `https://api.example.com/a/../b/./c` goes out as `GET /a/../b/./c` and `/%2e%2e/x` stays encoded, where libcurl on its own would send `/b/c` and `/x`. The dot segments on the wire are the ones `getRequestTarget()` reports, which a signed request or a path-routing gateway depends on. It is not a path-traversal defence: the server, and any proxy or gateway in front of it, still resolves `..` its own way, so validate a path you build from input. `RawCurlOption(CURLOPT_PATH_AS_IS, false)` restores libcurl's normalisation. A relative `Location` is still resolved by RFC 3986 on a redirect; an absolute `Location` that contains dot segments itself is requested as written.

Hosts must be ASCII. Convert an internationalized domain name first, e.g. with `idn_to_ascii()` from `ext-intl`; `Uri` rejects a non-ASCII host with an `InvalidArgumentException` that says so.

Validation is strict on the way out only: `Response::withStatus()` accepts `100`-`999` and rejects CR/LF/NUL in a reason phrase, while a response parsed off the wire stays tolerant (a malformed header line is skipped, any status code is accepted) so an unusual server cannot turn into an exception escaping `sendRequest()`.

### HTTP/2 and HTTP/3

Requests use HTTP/1.1 unless you ask for another version:

```php
RequestBuilder::get('https://api.example.com/users')->withHttpVersion('2')->send(); // or '3'
```

The version is a preference, not a guarantee, and needs a libcurl built with support for it. On an `http://` URL, `'2'` sends the request over HTTP/1.1 with an `Upgrade: h2c` offer and `'3'` silently sends plain HTTP/1.1. `$response->getProtocolVersion()` reports what the server answered with.

## Streaming responses (SSE, chunked LLM output)

Attach a stream handler to receive the body while it is still arriving:

```php
use Domm98CZ\Curl\RequestBuilder;
use Domm98CZ\Curl\Streaming\HttpStreamHandler;
use Psr\Http\Message\ResponseInterface;

$handler = new HttpStreamHandler(
    onChunk: function (string $chunk): void {
        echo $chunk;
    },
    onResponse: function (ResponseInterface $response): void {
        // status and headers, before the first body byte
        if (!str_starts_with($response->getHeaderLine('Content-Type'), 'text/event-stream')) {
            // ...
        }
    },
);

$response = RequestBuilder::get('https://api.example.com/events')
    ->withStreamHandler($handler)
    ->send();
```

- **A handler means you own the body.** The transport stops buffering and the returned `ResponseInterface` carries status and headers only.
- `CURLOPT_WRITEFUNCTION` and `CURLOPT_HEADERFUNCTION` are transport-owned; supplying either through `withCurlOption()` throws a `RequestException`.
- `onResponse` fires once per header block, so a followed redirect calls it once per hop.
- Implement `Contract\StreamHandlerInterface` directly (`onHeaderLine()`/`onChunk()`) for the raw header lines.

The library does not parse Server-Sent Events, reconnect a dropped stream or track `Last-Event-ID`; that belongs to the consumer.

### Downloading to a file

```php
$response = RequestBuilder::get('https://example.com/archive.zip')->downloadTo('/tmp/archive.zip');
```

`downloadTo()` streams the body into a part file next to the target and moves it into place only once the transfer completed, so the target path never holds a partial file: a transport failure leaves nothing behind and rethrows, an existing file is replaced, and an error status (404, 500) is stored like any other body and reported through the returned headers-only response. Under `RetryClient` each attempt starts the file over. The same `Streaming\FileSink` works with `AsyncClient` as a stream handler; call `commit()` after `wait()` (or `discard()` on failure) yourself. A part file that cannot be created, written or moved into place is a `ResponseBufferException`.

## Timing

```php
use Domm98CZ\Curl\{RequestBuilder, TransferInfoCollector};

$collector = new TransferInfoCollector();
RequestBuilder::get('https://api.example.com')->withTransferInfo($collector)->send();

$collector->get()->startTransferTimeMs; // TTFB
$collector->get()->totalTimeMs;
```

One collector per request: reusing it throws (`examples/transfer-info.php`).

## Retry

```php
use Domm98CZ\Curl\Client;
use Domm98CZ\Curl\Middleware\RetryClient;
use Domm98CZ\Curl\Psr7\Request;
use Domm98CZ\Curl\Retry\{MaxAttemptsRetryPolicy, ExponentialBackoff};

$client = new RetryClient(new Client(), new MaxAttemptsRetryPolicy(3), new ExponentialBackoff());
$response = $client->sendRequest(new Request('GET', 'https://api.example.com'));

$client = RetryClient::withDefaults(new Client()); // 3 attempts on 429/502/503/504 and transport failures
```

`MaxAttemptsRetryPolicy` replays only idempotent methods (GET, HEAD, PUT, DELETE, OPTIONS, TRACE) unless you pass `retryNonIdempotentMethods: true`, and never replays a `RequestExceptionInterface` or a `NonRetryableExceptionInterface`. A `Retry-After` header (delta-seconds or HTTP-date) takes precedence over the backoff delay up to `maxRetryAfterSeconds` (60). `ExponentialBackoff` applies full jitter by default.

A retry is fail-closed. A stream handler or `TransferInfoCollector` attached to the request must implement `Contract\RetryAwareInterface` and approve the reset (`HttpStreamHandler` takes an `onRetry` closure), and the request body must be replayable: a non-seekable body, or any option writing a body key (`CURLOPT_POSTFIELDS`, `CURLOPT_INFILE`, `CURLOPT_READFUNCTION`, `CURLOPT_UPLOAD`, `CURLOPT_CUSTOMREQUEST` and the rest of that family), makes `RetryClient` throw a `ClientException` that preserves the triggering cause instead of sending a second attempt with different bytes. `RetryClient` asks the client it decorates through the opt-in `Contract\ReplayAwareInterface` and falls back to a seekability check when the client cannot answer. `examples/retry.php` prints the attempts.

## Async and pooling

```php
use Domm98CZ\Curl\AsyncClient;
use Domm98CZ\Curl\Options\Timeout;
use Domm98CZ\Curl\Pool;
use Domm98CZ\Curl\RequestOptions;

$response = RequestBuilder::get('https://api.example.com')->sendAsync()->wait();

$requestA = new \Domm98CZ\Curl\Psr7\Request('GET', 'https://api.example.com/a', ['Accept' => 'application/json']);
$results = (new Pool())->send([$requestA, $requestB, $requestC], concurrency: 5, options: new RequestOptions([Timeout::seconds(15)]));

$async = new AsyncClient();
$promises = [
    $async->sendAsync($requestA, $optionsA),
    $async->sendAsync($requestB, $optionsB),
];
$responses = array_map(static fn ($promise) => $promise->wait(), $promises);
```

`sendAsync()` returns an `Http\Promise\Promise`. `then()` returns a new, already-resolved promise carrying its callback's return value (an `$onRejected` callback that returns normally recovers from the rejection), and a callback that reads the body exhausts the same stream `wait()` on the original promise returns.

`Pool` keeps at most `concurrency` transfers in flight and refills a slot the moment its transfer finishes. The optional `options` are shared by the whole batch (`Options\*` only: a stream handler or a `TransferInfoCollector` is per-transfer state and is refused); use `AsyncClient::sendAsync($request, $options)` and `wait()` when each request needs its own (`examples/async.php`, `examples/pool.php`, `examples/pool-shared-options.php`). An iterator that yields the same key twice is refused with an `InvalidArgumentException` before anything is sent. Every input produces a value under its own key: library failures, including non-HTTP schemes, are returned as `ClientExceptionInterface` values instead of aborting the batch, an exception from your own callback keeps its type and identity, and an `\Error` propagates out of `send()`.

## Non-HTTP protocols

`send()` is HTTP(S)-only. `sendRaw()` uses the same transport for anything else `ext-curl` supports (FTP, FTPS, SMTP, SFTP) and returns a protocol-agnostic `RawResponse`:

```php
$raw = RequestBuilder::request('GET', 'ftp://example.com/file.txt')->sendRaw();
```

`sendRaw()` never throws for a transport failure: check `isTransportError()` (and `$responseSizeExceeded` for a size-ceiling abort) yourself. Schemes the library knows are pinned to their protocol; others use libcurl's defaults. Never hand `sendRaw()` a URI built from untrusted input. See `examples/raw-ftp.php`.

## Contributing / running tests

```bash
docker compose build
docker compose run --rm php composer install
docker compose run --rm php vendor/bin/phpunit
docker compose run --rm php vendor/bin/phpstan analyse --memory-limit=512M
```

The library supports PHP 8.1 through 8.6. The development image pins PHP 8.4; the CI workflow defines a test job for each version from 8.1 to 8.6 and a `prefer-lowest` job on PHP 8.1.
