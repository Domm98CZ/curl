<?php declare(strict_types=1);

namespace Domm98CZ\Curl\Tests\Transport;

use Domm98CZ\Curl\Exceptions\ClientException;
use Domm98CZ\Curl\Psr7\Stream;
use Domm98CZ\Curl\RawResponse;
use Domm98CZ\Curl\Transport\HttpResponseParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;

final class HttpResponseParserTest extends TestCase
{
    private HttpResponseParser $parser;

    protected function setUp(): void
    {
        $this->parser = new HttpResponseParser();
    }

    private function bodyStream(string $contents = ''): Stream
    {
        $resource = fopen('php://temp', 'r+');
        fwrite($resource, $contents);
        rewind($resource);
        return new Stream($resource);
    }

    public function testParsesStatusLineAndHeaders(): void
    {
        $raw = new RawResponse(
            0,
            '',
            "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n\r\n",
            $this->bodyStream('{"a":1}'),
            []
        );

        $response = $this->parser->parse($raw);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('OK', $response->getReasonPhrase());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame('{"a":1}', (string) $response->getBody());
    }

    public function testParsesCustomReasonPhrase(): void
    {
        $raw = new RawResponse(0, '', "HTTP/1.1 404 Nothing Here\r\n\r\n", $this->bodyStream(), []);
        self::assertSame('Nothing Here', $this->parser->parse($raw)->getReasonPhrase());
    }

    public function testMultiValueHeadersAreAccumulated(): void
    {
        $raw = new RawResponse(
            0,
            '',
            "HTTP/1.1 200 OK\r\nSet-Cookie: a=1\r\nSet-Cookie: b=2\r\n\r\n",
            $this->bodyStream(),
            []
        );

        self::assertSame(['a=1', 'b=2'], $this->parser->parse($raw)->getHeader('Set-Cookie'));
    }

    public function testUsesLastHeaderBlockAfterRedirects(): void
    {
        $raw = new RawResponse(
            0,
            '',
            "HTTP/1.1 301 Moved Permanently\r\nLocation: /new\r\n\r\nHTTP/1.1 200 OK\r\nContent-Type: text/plain\r\n\r\n",
            $this->bodyStream('final body'),
            []
        );

        $response = $this->parser->parse($raw);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/plain', $response->getHeaderLine('Content-Type'));
        self::assertFalse($response->hasHeader('Location'));
    }

    public function testHttp4xxAnd5xxProduceAnOrdinaryResponseNotAnException(): void
    {
        $raw = new RawResponse(0, '', "HTTP/1.1 500 Internal Server Error\r\n\r\n", $this->bodyStream(), []);
        $response = $this->parser->parse($raw);
        self::assertSame(500, $response->getStatusCode());
    }

    public function testEmptyHeaderBlockIsNotPassedOffAsAnHttp200(): void
    {
        $raw = new RawResponse(0, '', '', $this->bodyStream('e708eb168cb7'), []);

        $this->expectException(ClientException::class);
        $this->parser->parse($raw);
    }

    public function testGarbageStatusLineIsNotPassedOffAsAnHttp200(): void
    {
        $raw = new RawResponse(0, '', "NOT-HTTP nonsense\r\nX: 1\r\n\r\n", $this->bodyStream('junk'), []);

        $this->expectException(ClientException::class);
        $this->parser->parse($raw);
    }

    public function testTruncatedStatusLineIsNotPassedOffAsAnHttp200(): void
    {
        $raw = new RawResponse(0, '', "HTTP/1.1 20\r\n\r\n", $this->bodyStream(), []);

        $this->expectException(ClientException::class);
        $this->parser->parse($raw);
    }

    public function testAnUnparsableStatusLineFailsWithinThePsr18Contract(): void
    {
        $raw = new RawResponse(0, '', 'garbage', $this->bodyStream(), []);

        $this->expectException(ClientExceptionInterface::class);
        $this->parser->parse($raw);
    }

    public function testDropsContentEncodingBecauseTheBodyIsAlreadyDecoded(): void
    {
        $raw = new RawResponse(
            0,
            '',
            "HTTP/1.1 200 OK\r\nContent-Encoding: gzip\r\nContent-Length: 20\r\nContent-Type: text/plain\r\n\r\n",
            $this->bodyStream('decoded body text'),
            []
        );

        $response = $this->parser->parse($raw);

        self::assertFalse($response->hasHeader('Content-Encoding'));
        self::assertSame('17', $response->getHeaderLine('Content-Length'));
        self::assertSame('text/plain', $response->getHeaderLine('Content-Type'));
    }

    public function testKeepsIdentityContentEncodingAndItsContentLengthUntouched(): void
    {
        $raw = new RawResponse(
            0,
            '',
            "HTTP/1.1 200 OK\r\nContent-Encoding: identity\r\nContent-Length: 4\r\n\r\n",
            $this->bodyStream('body'),
            []
        );

        $response = $this->parser->parse($raw);

        self::assertSame('identity', $response->getHeaderLine('Content-Encoding'));
        self::assertSame('4', $response->getHeaderLine('Content-Length'));
    }

    public function testDoesNotRewriteContentLengthWhenTheBodyWasNotBuffered(): void
    {
        $raw = new RawResponse(
            0,
            '',
            "HTTP/1.1 200 OK\r\nContent-Encoding: gzip\r\nContent-Length: 20\r\n\r\n",
            $this->bodyStream(),
            [],
            bodyBuffered: false
        );

        $response = $this->parser->parse($raw);

        self::assertFalse($response->hasHeader('Content-Encoding'));
        self::assertFalse($response->hasHeader('Content-Length'));
    }

    public function testKeepsContentEncodingAndLengthWhenTheBodyWasNotDecoded(): void
    {
        $raw = new RawResponse(
            0,
            '',
            "HTTP/1.1 200 OK\r\nContent-Encoding: gzip\r\nContent-Length: 20\r\n\r\n",
            $this->bodyStream('still encoded bytes'),
            [],
            contentDecodingEnabled: false
        );

        $response = $this->parser->parse($raw);

        self::assertSame('gzip', $response->getHeaderLine('Content-Encoding'));
        self::assertSame('20', $response->getHeaderLine('Content-Length'));
    }

    public function testKeepsContentEncodingAndLengthOfAnUndecodedStreamedResponse(): void
    {
        $raw = new RawResponse(
            0,
            '',
            "HTTP/1.1 200 OK\r\nContent-Encoding: gzip\r\nContent-Length: 20\r\n\r\n",
            $this->bodyStream(),
            [],
            bodyBuffered: false,
            contentDecodingEnabled: false
        );

        $response = $this->parser->parse($raw);

        self::assertSame('gzip', $response->getHeaderLine('Content-Encoding'));
        self::assertSame('20', $response->getHeaderLine('Content-Length'));
    }

    public function testParseHeaderBlockBuildsAResponseWithoutABody(): void
    {
        $response = $this->parser->parseHeaderBlock("HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\n");

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/event-stream', $response->getHeaderLine('Content-Type'));
        self::assertSame('', (string) $response->getBody());
    }

    public function testANonStandardStatusCodeFromTheWireIsAcceptedNotRejected(): void
    {
        $raw = new RawResponse(0, '', "HTTP/1.1 999 Request Denied\r\n\r\n", $this->bodyStream('denied'), []);

        $response = $this->parser->parse($raw);

        self::assertSame(999, $response->getStatusCode());
        self::assertSame('Request Denied', $response->getReasonPhrase());
    }

    public function testMalformedInboundHeaderNameIsSkippedNotThrown(): void
    {
        $raw = new RawResponse(
            0,
            '',
            "HTTP/1.1 200 OK\r\nX Powered By: php\r\nContent-Type: text/plain\r\n\r\n",
            $this->bodyStream(),
            []
        );

        $response = $this->parser->parse($raw);

        self::assertSame(200, $response->getStatusCode());
        self::assertFalse($response->hasHeader('X Powered By'));
        self::assertSame('text/plain', $response->getHeaderLine('Content-Type'));
    }

    #[DataProvider('trailerProvider')]
    public function testBytesPastTheReportedHeaderSizeAreDiscardedAsTrailers(string $trailer): void
    {
        $headers = "HTTP/1.1 100 Continue\r\n\r\nHTTP/1.1 500 Internal Server Error\r\nContent-Type: text/plain\r\n\r\n";
        $raw = new RawResponse(0, '', $headers . $trailer, $this->bodyStream('body'), ['header_size' => strlen($headers)]);

        $response = $this->parser->parse($raw);

        self::assertSame(500, $response->getStatusCode());
        self::assertSame(['Content-Type' => ['text/plain']], $response->getHeaders());
    }

    /** @return iterable<string, array{string}> */
    public static function trailerProvider(): iterable
    {
        yield 'none' => [''];
        yield 'ordinary' => ["X-Sum: 1\r\n"];
        yield 'shaped like a status line' => ["HTTP/1.1 200 Forged: x\r\n"];
    }

    #[DataProvider('unusableHeaderSizeProvider')]
    public function testAnUnusableHeaderSizeLeavesTheWholeBufferInPlace(mixed $headerSize): void
    {
        $raw = new RawResponse(
            0,
            '',
            "HTTP/1.1 200 OK\r\nX-Test: 1\r\n\r\n",
            $this->bodyStream(),
            ['header_size' => $headerSize],
        );

        self::assertSame('1', $this->parser->parse($raw)->getHeaderLine('X-Test'));
    }

    /** @return iterable<string, array{mixed}> */
    public static function unusableHeaderSizeProvider(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-1];
        yield 'beyond the buffer' => [10_000];
        yield 'not an integer' => ['17'];
    }

    public function testRepeatedHeadersMergeCaseInsensitivelyUnderTheFirstSpelling(): void
    {
        $raw = new RawResponse(
            0,
            '',
            "HTTP/1.1 200 OK\r\nX-Multi: a\r\nOther: o\r\nx-multi: b\r\n123: n\r\nNo-Colon\r\nX-MULTI:\r\nX-Multi: ba\0d\r\n\r\n",
            $this->bodyStream(),
            []
        );

        self::assertSame(
            ['X-Multi' => ['a', 'b', ''], 'Other' => ['o'], 123 => ['n'], 'No-Colon' => ['']],
            $this->parser->parse($raw)->getHeaders()
        );
    }

    // a clone per header takes a minute or more here; the bound is loose so only quadratic work crosses it
    public function testAHugeHeaderBlockIsParsedWithoutQuadraticWork(): void
    {
        $block = "HTTP/1.1 200 OK\r\n";
        for ($index = 0; $index < 40_000; $index++) {
            $block .= sprintf("X-Fill-%d: v\r\n", $index);
        }
        $raw = new RawResponse(0, '', $block . "\r\n", $this->bodyStream(), []);
        $startedAt = microtime(true);

        $response = $this->parser->parse($raw);

        self::assertLessThan(10.0, microtime(true) - $startedAt);
        self::assertCount(40_000, $response->getHeaders());
    }

    /** @param array<string, mixed> $info */
    #[DataProvider('misleadingHeaderSizeProvider')]
    public function testAnUnterminatedTailIsDroppedWhenTheHeaderSizeCannotBeTrusted(array $info, string $tail): void
    {
        $headers = "HTTP/1.1 302 Found\r\nLocation: /x\r\n\r\nHTTP/1.1 500 Internal Server Error\r\nX-Test: 1\r\n\r\n";
        $raw = new RawResponse(0, '', $headers . $tail, $this->bodyStream(), $info);

        $response = $this->parser->parse($raw);

        self::assertSame(500, $response->getStatusCode());
        self::assertSame(['X-Test' => ['1']], $response->getHeaders());
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function misleadingHeaderSizeProvider(): iterable
    {
        $forged = "HTTP/1.1 200 Forged: x\r\n";
        yield 'larger than the buffer' => [['header_size' => 485], $forged];
        yield 'inside the trailer' => [['header_size' => 95], $forged];
        yield 'inside the final block' => [['header_size' => 50], $forged];
        yield 'missing' => [[], $forged];
        yield 'missing, whitespace-only line in the tail' => [[], "X-Sum: 1\r\n\t\r\n"];
    }

    #[DataProvider('foldedHeaderProvider')]
    public function testAFoldedLineContinuesThePrecedingHeader(string $lines, array $expected): void
    {
        $raw = new RawResponse(0, '', "HTTP/1.1 200 OK\r\n" . $lines . "\r\n", $this->bodyStream(), []);

        self::assertSame($expected, $this->parser->parse($raw)->getHeaders());
    }

    /** @return iterable<string, array{string, array<string, string[]>}> */
    public static function foldedHeaderProvider(): iterable
    {
        yield 'space' => ["X-A: one\r\n X-Role: admin\r\nX-B: 2\r\n", ['X-A' => ['one X-Role: admin'], 'X-B' => ['2']]];
        yield 'tab, repeated' => ["X-A: one \r\n\t two\r\n \tthree\r\n", ['X-A' => ['one two three']]];
        yield 'empty first line' => ["X-A:\r\n one\r\n", ['X-A' => ['one']]];
        yield 'whitespace only' => ["X-A: one\r\n\t\r\nX-B: 2\r\n", ['X-A' => ['one'], 'X-B' => ['2']]];
        yield 'nothing to continue' => [" X-Role: admin\r\nX-A: 1\r\n", ['X-A' => ['1']]];
        yield 'after a skipped header' => ["X-A: 1\r\nBad Name: x\r\n X-Role: admin\r\n", ['X-A' => ['1']]];
    }

    public function testAFoldedLineIsRecognisedAfterABareLineFeed(): void
    {
        $raw = new RawResponse(0, '', "HTTP/1.1 200 OK\nX-A: one\n\ttwo\nX-B: 2\n\n", $this->bodyStream(), []);

        self::assertSame(['X-A' => ['one two'], 'X-B' => ['2']], $this->parser->parse($raw)->getHeaders());
    }

    #[DataProvider('unparsableStatusLineProvider')]
    public function testAnUnparsableStatusLineIsQuotedShortAndAlone(string $headerRaw, string $quoted): void
    {
        $raw = new RawResponse(0, '', $headerRaw, $this->bodyStream(), []);

        try {
            $this->parser->parse($raw);
            self::fail('Expected the status line to be refused.');
        } catch (ClientException $exception) {
            self::assertSame(
                sprintf('Unparsable HTTP status line: "%s". The response did not come from an HTTP server.', $quoted),
                $exception->getMessage(),
            );
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function unparsableStatusLineProvider(): iterable
    {
        yield 'CRLF block' => ["NOPE\r\nSet-Cookie: secret\r\n\r\n", 'NOPE'];
        yield 'LF block' => ["NOPE\nSet-Cookie: secret\n\n", 'NOPE'];
        yield 'bare CR' => ["NOPE\rSet-Cookie: secret\r\n\r\n", 'NOPE'];
        yield 'long line' => [str_repeat('x', 200) . "\r\n\r\n", str_repeat('x', 80) . '...'];
        yield 'control and non-ASCII bytes' => ["NO\x1b[31m\0PE\xff\r\n\r\n", 'NO?[31m?PE?'];
    }
}
