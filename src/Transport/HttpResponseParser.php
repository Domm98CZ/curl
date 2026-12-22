<?php declare(strict_types=1);

namespace Domm98CZ\Curl\Transport;

use Domm98CZ\Curl\Contract\ResponseParserInterface;
use Domm98CZ\Curl\Exceptions\ClientException;
use Domm98CZ\Curl\Psr7\HttpGrammar;
use Domm98CZ\Curl\Psr7\Response;
use Domm98CZ\Curl\Psr7\Stream;
use Domm98CZ\Curl\RawResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

final class HttpResponseParser implements ResponseParserInterface
{
    public function parse(RawResponse $rawResponse): ResponseInterface
    {
        return $this->buildResponse(
            $this->lastHeaderBlock($this->withoutTrailers($rawResponse)),
            $rawResponse->body,
            $rawResponse->bodyBuffered,
            $rawResponse->contentDecodingEnabled
        );
    }

    /** @internal */
    public function parseHeaderBlock(string $headerBlock, ?StreamInterface $body = null): ResponseInterface
    {
        return $this->buildResponse(trim($headerBlock), $body ?? new Stream(self::openTempStream()), false, true);
    }

    private function buildResponse(
        string $headerBlock,
        StreamInterface $body,
        bool $bodyBuffered,
        bool $contentDecodingEnabled
    ): ResponseInterface {
        $lines = $headerBlock === '' ? [] : explode("\n", self::withLineFeeds($headerBlock));

        [$statusCode, $reasonPhrase, $protocolVersion] = $this->parseStatusLine((string) array_shift($lines));

        $response = new Response($statusCode, $this->parseHeaderLines($lines), $body, $protocolVersion, $reasonPhrase);

        // an undecoded body still matches the headers the server sent, so there is nothing to correct
        if (!$contentDecodingEnabled) {
            return $response;
        }

        return $this->normalizeDecodedBodyHeaders($response, $bodyBuffered);
    }

    // withAddedHeader() clones the message, quadratic work over a block whose length the server chooses
    /**
     * @param string[] $lines
     * @return array<string, string[]>
     */
    private function parseHeaderLines(array $lines): array
    {
        $names = [];
        $headers = [];
        foreach ($this->unfold($lines) as $line) {
            $parts = explode(':', $line, 2);
            $name = trim($parts[0]);
            $value = trim($parts[1] ?? '');
            // A remote server's raw header block is untrusted input, not an application request;
            // a non-conformant header name/value must not crash the client (PSR-18 contract).
            try {
                HttpGrammar::assertHeaderName($name);
                HttpGrammar::assertHeaderValue($value);
            } catch (\InvalidArgumentException) {
                continue;
            }
            $name = $names[strtolower($name)] ??= $name;
            $headers[$name][] = $value;
        }

        return $headers;
    }

    // obs-fold: read as a header of its own, a continuation line would let a value forge a header name
    /**
     * @param string[] $lines
     * @return array<int, string>
     */
    private function unfold(array $lines): array
    {
        $unfolded = [];
        $last = -1;
        foreach ($lines as $line) {
            if (!str_starts_with($line, ' ') && !str_starts_with($line, "\t")) {
                $unfolded[++$last] = rtrim($line);
            } elseif ($last >= 0) {
                $unfolded[$last] .= ' ' . trim($line);
            }
        }

        return $unfolded;
    }

    // libcurl decodes the body transparently, so Content-Encoding/Content-Length still describe the
    // wire bytes and would contradict what getBody() now returns.
    private function normalizeDecodedBodyHeaders(ResponseInterface $response, bool $bodyBuffered): ResponseInterface
    {
        $encoding = strtolower(trim($response->getHeaderLine('Content-Encoding')));
        if ($encoding === '' || $encoding === 'identity') {
            return $response;
        }

        $response = $response->withoutHeader('Content-Encoding');

        $size = $bodyBuffered ? $response->getBody()->getSize() : null;
        if ($size === null) {
            return $response->withoutHeader('Content-Length');
        }

        return $response->withHeader('Content-Length', (string) $size);
    }

    // CURLINFO_HEADER_SIZE excludes trailers but counts CONNECT blocks libcurl was told not to deliver, so
    // it is trusted only on a block boundary; otherwise trailers are the tail no blank line terminates.
    private function withoutTrailers(RawResponse $rawResponse): string
    {
        $headerRaw = $rawResponse->headerRaw;
        $headerSize = $rawResponse->info['header_size'] ?? null;
        if (is_int($headerSize) && $headerSize > 0 && $headerSize <= strlen($headerRaw)) {
            $headers = substr($headerRaw, 0, $headerSize);
            if (str_ends_with($headers, "\n\r\n") || str_ends_with($headers, "\n\n")) {
                return $headers;
            }
        }

        $crlf = strrpos($headerRaw, "\n\r\n");
        $lf = strrpos($headerRaw, "\n\n");
        $end = max($crlf === false ? 0 : $crlf + 3, $lf === false ? 0 : $lf + 2);

        return $end > 0 ? substr($headerRaw, 0, $end) : $headerRaw;
    }

    // libcurl accepts a bare LF as a line ending and hands it on as the server sent it
    private static function withLineFeeds(string $headers): string
    {
        return str_replace("\r\n", "\n", $headers);
    }

    private function lastHeaderBlock(string $headerRaw): string
    {
        $blocks = array_values(array_filter(
            explode("\n\n", self::withLineFeeds($headerRaw)),
            static fn (string $block): bool => trim($block) !== ''
        ));

        return $blocks === [] ? '' : trim(end($blocks));
    }

    /** @return array{0: int, 1: string, 2: string} */
    private function parseStatusLine(string $line): array
    {
        if (preg_match('#^HTTP/(\d+(?:\.\d+)?)\s+(\d{3})(?:\s+(.*))?$#', trim($line), $matches) !== 1) {
            throw new ClientException(sprintf(
                'Unparsable HTTP status line: "%s". The response did not come from an HTTP server.',
                self::quotable($line)
            ));
        }
        return [(int) $matches[2], $matches[3] ?? '', $matches[1]];
    }

    // whatever the server sent can hold a cookie or forge a log record, so only a short safe part is quoted
    private static function quotable(string $line): string
    {
        $line = substr($line, 0, strcspn($line, "\r\n"));
        $quoted = preg_replace('/[^\x20-\x7E]/', '?', substr($line, 0, 80)) ?? '';

        return strlen($line) > 80 ? $quoted . '...' : $quoted;
    }

    /** @return resource */
    private static function openTempStream()
    {
        $resource = fopen('php://temp', 'r+');
        if ($resource === false) {
            throw new \RuntimeException('Unable to open "php://temp" stream.');
        }
        return $resource;
    }
}
