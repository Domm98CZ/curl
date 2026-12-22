# Upgrading from 0.4.x to 1.0

Version 1.0 is a complete, breaking rewrite of `domm98cz/curl`. The old
`Domm98CZ\CurlClient\CurlClient` class has been deleted entirely: there is
no compatibility shim and no gradual migration path. Upgrading means
rewriting call sites against the new PSR-7 / PSR-17 / PSR-18 compliant API.

## Before you start

- **PHP 8.1 is still the floor.** The upper bound is new: `>=8.1 <8.7` instead of an open-ended
  `>=8.1`. PHP 8.1 no longer receives security fixes from the PHP project and PHP 8.2 stops
  receiving them on 2026-12-31, so run 8.3 or later where that is an option.
- **`psr/http-message` `^2.0` is required.** `guzzlehttp/psr7` below `2.5`, and anything else
  still pinned to `psr/http-message ^1.0`, conflicts with it. Upgrade those packages first, or
  Composer will refuse to resolve.
- **The namespace changed** from `Domm98CZ\CurlClient` to `Domm98CZ\Curl`.
- The package advertises `psr/http-client-implementation`,
  `psr/http-factory-implementation` and `psr/http-message-implementation`, so
  discovery-based packages can pick it up.

A typical call site before and after:

```php
// 0.4.x
$client = new \Domm98CZ\CurlClient\CurlClient();
$client->createRequest('https://api.example.com/users', ['page' => 2]);
$client->setMethod($client::CURL_METHOD_GET);
$client->setHeaders(['Accept: application/json']);
$client->setTimeout(5);
$client->execute();
$body = $client->getResponse();

// 1.0
$response = \Domm98CZ\Curl\RequestBuilder::get('https://api.example.com/users')
    ->withQueryParams(['page' => 2])
    ->withHeader('Accept', 'application/json')
    ->withConnectTimeout(5)
    ->withTimeout(5)
    ->send();
$body = (string) $response->getBody();
```

## API map

| 0.4.x | 1.0 | Note |
|---|---|---|
| `createRequest($uri, $queryArgs, $doUseUrlEncode)` | `RequestBuilder::get()`/`post()`/`request()` + `withQueryParams()` | Keys and values are always percent-encoded; 0.4.x never encoded keys and encoded values only on request |
| `createRequest(..., $useCache)`, `setUseCache()`, `isUseCache()` | `RequestBuilder::withoutCache()` or `Options\FreshConnect` | 0.4.x sent `Cache-Control: no-cache` unless caching was switched on; 1.0 sends it only when you ask |
| `setMethod()`, `CURL_METHOD_*` constants | `RequestBuilder::request($method, $uri)` or the `get()`, `post()`, ... shortcuts | Plain strings; any RFC 9110 token is accepted, anything else is rejected |
| `setPostFields()` | `withFormFields()`, `withJson()`, `withXml()`, `withMultipart()`, `withBody()` | A raw string goes through `withBody()` with a PSR-7 stream; set its `Content-Type` yourself (see below) |
| `setHeaders()`, `addHeaders()` | `withHeader()`, `withAddedHeader()` | Name and value are separate arguments instead of one `Name: value` line |
| `setSslVerifyHost()`, `setSslVerifyPeer()` | `withSslVerify()` or `Options\SslVerification` | |
| `setCert($path)` | `withCurlOption(CURLOPT_CAINFO, $path)` | It always set the CA bundle, not a client certificate; `SslVerification` does not cover it |
| `setTimeout()` | `withTimeout()` + `withConnectTimeout()` | 0.4.x applied one value to both; set both to keep that |
| `setCustomOptions()` | `withCurlOption()` | One call per option, applied in order |
| `setFailOnError()`, `isFailOnError()` | *(removed)* | An HTTP error status is always a response, see below |
| `execute()` | `send()` | Returns the response instead of storing it on the client |
| `getResponse()` | `(string) $response->getBody()` | |
| `getHttpCode()` | `$response->getStatusCode()` | |
| `getResponseHeader()`, `parseHttpResponseHeaders()` | `$response->getHeaders()`, `getHeader()`, `getHeaderLine()` | Every header is a list of values, names are case-insensitive, and only the final response is included, not every redirect hop |
| `setResponseHeader()` | *(removed)* | Responses are immutable; use the PSR-7 `with*()` methods |
| `getCurlInfo()` | `TransferInfoCollector` | Attached with `withTransferInfo()`; `sendRaw()` exposes the full `curl_getinfo()` array as `RawResponse::$info` |
| `getCurlError()` | a thrown exception, `getMessage()` and `getCurlErrno()` | See "Error handling" |
| `getUri()`, `getMethod()`, `getHeaders()`, `getPostFields()` | `RequestBuilder::getUri()` and the PSR-7 accessors on `RequestBuilder::getRequest()` | |
| `getTimeout()`, `getCert()`, `getCustomOptions()`, `isSslVerifyHost()`, `isSslVerifyPeer()` | *(removed)* | Options are write-only on the builder |
| `CURL_PROTOCOL_*` constants | *(removed)* | Never used by 0.4.x; non-HTTP protocols go through `sendRaw()` |
| `debug()` | *(removed)* | Dump the PSR-7 objects with the debugger your application already uses |
| `Exceptions\CurlException` | `Exceptions\ClientException` | The base class of the library's own transfer exceptions |
| `Exceptions\SingleRuntimeException` | *(removed)* | A builder is immutable and can be sent repeatedly; there is no "already running" state |
| `Exceptions\ShouldNotHappenException` | `Exceptions\RequestException` | A curl handle that cannot be created |

## Error handling

0.4.x did not throw when a transfer failed: `execute()` stored the message for `getCurlError()` and
left an empty response. With the default `setFailOnError(true)` a status of 400 or above was such a
failure too, so its body and headers were lost.

1.0 follows PSR-18:

- **HTTP error statuses are ordinary responses**, body and headers included. Check
  `getStatusCode()`; nothing is thrown for a 4xx or 5xx.
- **A transfer that fails throws.** DNS, connection, timeout and TLS failures are a
  `NetworkException`.
- **A request that cannot be sent as given is a `RequestException`**: an unsupported scheme, an
  option curl rejects, or a method, header or request target from a foreign PSR-7 implementation
  that would be invalid on the wire. The library's own `Request` and `RequestBuilder` reject such
  values earlier, with an `InvalidArgumentException` where you set them.
- **A response that is not HTTP is a `RequestException` too**, although the request was sent: libcurl
  reports it as an unsupported protocol (errno 1). A status line only the library fails to parse is a
  plain `ClientException`.
- **`ResponseBufferException` is a local failure, not a network one**: the library's `php://temp`
  buffer refused a write, or `Streaming\FileSink` (behind `downloadTo()`) could not create its part
  file, write to it or move it into place.
- **`ResponseSizeException`** means `MaxResponseSize` stopped the response.

All of them implement `Psr\Http\Client\ClientExceptionInterface`. `ResponseBufferException` and
`ResponseSizeException` also implement `Contract\NonRetryableExceptionInterface`, which keeps
`MaxAttemptsRetryPolicy` from replaying the request. They can share curl errno 23 with other
failures, so catch the type rather than comparing the errno.

An exception thrown by your own callback keeps its type and identity, in `Client` and `AsyncClient`
alike. The one exception is a `\RuntimeException` raised while the request body is read, by the body
stream or by your own `CURLOPT_READFUNCTION`: it is wrapped in a `RequestException` and available
through `getPrevious()`.

`RequestBuilder::sendRaw()` returns a `RawResponse` for a failed transfer instead of throwing. Check
`isTransportError()`, and `$responseSizeExceeded` for a transfer stopped by `MaxResponseSize`.

## Behaviour that differs from 0.4.x

- **Connecting has a 30-second limit by default.** `ConnectTimeout::seconds(0)` restores libcurl's
  own default. The total transfer time stays unlimited unless you attach `Timeout`.
- **Redirects are still followed, with limits.** At most 20 hops, and an `https` request is only
  redirected to `https`. A request that carries credentials, pins its request target or streams its
  body is not redirected at all: you receive the 3xx response. 0.4.x followed in every case. Pass
  `new RedirectPolicy(followWithCredentials: true)` or `followWithPinnedRequestTarget: true` to opt
  back in; a streamed body has no opt-in. The README's "Redirects" section lists what counts as a
  credential.
- **Only `http` and `https` are accepted by `send()`.** Use `RequestBuilder::sendRaw()` for FTP and
  other protocols.
- **Responses are decompressed.** The library negotiates compression, `getBody()` returns decoded
  bytes, `Content-Encoding` is removed and `Content-Length` describes the decoded body. If you
  decompress yourself, stop, or switch it off with `RequestBuilder::withoutEncoding()`.
- **No implicit `Content-Type` for a request body.** 0.4.x left it to libcurl, which labels a body
  `application/x-www-form-urlencoded`. In 1.0 `withFormFields()`, `withJson()`, `withXml()` and
  `withMultipart()` set the matching type; with `withBody()` you set it yourself.
- **`Content-Length` and `Transfer-Encoding` headers you set are not sent.** libcurl frames the body
  it is given, and a value that disagrees with it is a request-smuggling risk.
  `withCurlOption(CURLOPT_HTTPHEADER, ...)` remains the way to own framing deliberately.
- **Dot segments in the path are sent as written.** `/a/../b` reaches the server unchanged, where
  0.4.x let libcurl collapse it to `/b`. On a redirect, an absolute `Location` containing dot segments
  is also requested as written, while a relative one is resolved first. This is not a path-traversal
  defence: validate a path you build from input. `withCurlOption(CURLOPT_PATH_AS_IS, false)` restores
  libcurl's behaviour.
- **Outbound data is validated.** Header names and values, the method, the URI host and multipart
  names and filenames reject line breaks and other invalid characters instead of forwarding them.
- **An empty header value is sent.** `withHeader('X-Test', '')` puts a present-but-empty header on
  the wire. `Host` must carry exactly one non-empty value.
- **Buffered bodies are sent without `Expect: 100-continue`.** Bodies up to 1 MiB skip the wait for
  an interim response; larger ones and bodies of unknown size are streamed and keep libcurl's
  default. An `Expect` header you set is forwarded.
- **`CURLOPT_WRITEFUNCTION` and `CURLOPT_HEADERFUNCTION` are reserved.** Setting either throws a
  `RequestException`; attach a stream handler with `withStreamHandler()` instead.
- **Options apply strictly in the order you add them**, and the last write to a key wins.
  0.4.x wrote its own timeouts, post fields and `CURLOPT_FRESH_CONNECT` after `setCustomOptions()`,
  so those could not be overridden.

## Response size ceiling: accepted values

`MaxResponseSize` is new and opt-in. The library reads the ceiling back from `CURLOPT_MAXFILESIZE` and
`CURLOPT_MAXFILESIZE_LARGE`, which matters if you write those keys through `withCurlOption()`:

- The lower positive value applies when both are set.
- An absent key, `null`, `false` and a numeric zero (`0`, `'0'`, `0.0`) mean no ceiling.
- A value that is not numeric (`''`, `'10M'`, `true`) or that truncates to zero without being zero
  (`0.5`) throws a `RequestException` before the request is sent.

## New in 1.0

Streaming responses, downloads to a file, multipart uploads, retry, compression, HTTP/2 and HTTP/3
selection, async and pooled requests, client-level default options, stall detection and the response size
ceiling have no 0.4.x counterpart. The README covers each of them and [`examples/`](examples/) has
runnable scripts.
