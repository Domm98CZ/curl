# Changelog

All notable changes to this project are documented in this file. The format is based on
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.0.0] - Unreleased

A complete, breaking rewrite. [`UPGRADE.md`](UPGRADE.md) maps the 0.4.x API to its replacements.

### Added

- `Client`, a PSR-18 client, with the library's own PSR-7 messages and PSR-17 factories.
- `RequestBuilder`, a fluent API for JSON, XML, form and multipart bodies, timeouts, TLS and proxy settings.
- `AsyncClient` and `Pool` for concurrent requests.
- `RetryClient` with a pluggable retry policy and backoff.
- Streaming responses through `HttpStreamHandler` and downloads to a file through `downloadTo()`.
- `MaxResponseSize`, `LowSpeedLimit` and separate connect and total timeouts.
- `TransferInfoCollector` for per-request timing.
- `sendRaw()` for non-HTTP protocols supported by `ext-curl`.
- Default options shared by every request of a client.

### Changed

- The namespace is `Domm98CZ\Curl` instead of `Domm98CZ\CurlClient`.
- HTTP error statuses are returned as responses; failed transfers throw a PSR-18 exception.
- Requests carrying credentials, a pinned request target or a streamed body are not redirected automatically.
- Connecting is limited to 30 seconds by default.
- Responses are decompressed transparently.
- The supported PHP range is `>=8.1 <8.7`.

### Removed

- `Domm98CZ\CurlClient\CurlClient` and its exception classes.
