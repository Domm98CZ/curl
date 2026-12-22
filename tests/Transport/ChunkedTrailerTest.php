<?php declare(strict_types=1);

namespace Domm98CZ\Curl\Tests\Transport;

use Domm98CZ\Curl\AsyncClient;
use Domm98CZ\Curl\Client;
use Domm98CZ\Curl\Middleware\RetryClient;
use Domm98CZ\Curl\Options\Proxy;
use Domm98CZ\Curl\Options\RawCurlOption;
use Domm98CZ\Curl\Psr7\Request;
use Domm98CZ\Curl\RequestBuilder;
use Domm98CZ\Curl\RequestOptions;
use Domm98CZ\Curl\Retry\ExponentialBackoff;
use Domm98CZ\Curl\Retry\MaxAttemptsRetryPolicy;
use Domm98CZ\Curl\Streaming\HttpStreamHandler;
use Domm98CZ\Curl\Tests\Fakes\BoundedMultiTransport;
use Domm98CZ\Curl\Tests\Fakes\FakeSleeper;
use Domm98CZ\Curl\Tests\Fixtures\ContinueTestServer;
use Domm98CZ\Curl\Transport\CurlMultiTransport;
use Domm98CZ\Curl\Transport\CurlTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\ResponseInterface;

final class ChunkedTrailerTest extends TestCase
{
    private static ContinueTestServer $server;

    public static function setUpBeforeClass(): void
    {
        self::$server = new ContinueTestServer(8118);
        self::$server->start();
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->stop();
    }

    /** @return iterable<string, array{string, int}> */
    public static function trailerProvider(): iterable
    {
        yield 'ordinary trailer' => ['/trailer', 200];
        yield 'trailer shaped like a status line' => ['/forged-trailer', 500];
        yield 'ordinary trailer and a tab-only line' => ['/trailer-then-tab', 200];
        yield 'status line trailer and a tab-only line' => ['/forged-trailer-then-tab', 500];
    }

    // if the trailer ever stopped reaching the header callback, the other tests here would prove nothing
    public function testTheTrailerReachesTheHeaderBufferButNotTheReportedHeaderSize(): void
    {
        $raw = (new CurlTransport())->execute(new Request('GET', self::$server->baseUrl . '/trailer'), new RequestOptions());

        self::assertStringEndsWith("\r\n\r\nX-Sum: 1\r\n", $raw->headerRaw);
        self::assertSame(strlen($raw->headerRaw) - strlen("X-Sum: 1\r\n"), $raw->info['header_size']);
    }

    #[DataProvider('trailerProvider')]
    public function testTheSyncClientDiscardsTheTrailer(string $path, int $expectedStatus): void
    {
        $this->unlessLibcurlRefusesTheTrailer($path, static function () use ($path, $expectedStatus): void {
            $response = (new Client())->sendRequest(new Request('GET', self::$server->baseUrl . $path));

            self::assertFinalResponse($response, $expectedStatus);
            self::assertSame('final', (string) $response->getBody());
        });
    }

    #[DataProvider('trailerProvider')]
    public function testTheAsyncClientDiscardsTheTrailer(string $path, int $expectedStatus): void
    {
        $client = new AsyncClient(new BoundedMultiTransport(new CurlMultiTransport(), deadlineSeconds: 5.0));

        $this->unlessLibcurlRefusesTheTrailer($path, static function () use ($client, $path, $expectedStatus): void {
            $response = $client->sendAsync(new Request('GET', self::$server->baseUrl . $path))->wait();

            self::assertFinalResponse($response, $expectedStatus);
            self::assertSame('final', (string) $response->getBody());
        });
    }

    #[DataProvider('trailerProvider')]
    public function testAStreamHandlerSeesOneResponseAndTheReturnedOneAgrees(string $path, int $expectedStatus): void
    {
        $this->assertHandlerSeesOneResponse(
            $path,
            $expectedStatus,
            static fn (Request $request, RequestOptions $options): ResponseInterface => (new Client())->send($request, $options),
        );
    }

    #[DataProvider('trailerProvider')]
    public function testAnAsyncStreamHandlerSeesOneResponseToo(string $path, int $expectedStatus): void
    {
        $client = new AsyncClient(new BoundedMultiTransport(new CurlMultiTransport(), deadlineSeconds: 5.0));

        $this->assertHandlerSeesOneResponse(
            $path,
            $expectedStatus,
            static fn (Request $request, RequestOptions $options): ResponseInterface => $client->sendAsync($request, $options)->wait(),
        );
    }

    // libcurl counts the suppressed CONNECT block in the header size but never delivers it
    public function testASuppressedConnectBlockDoesNotLetATrailerReplaceTheStatus(): void
    {
        $request = new Request('GET', self::$server->baseUrl . '/forged-trailer');
        $options = new RequestOptions([
            new Proxy(self::$server->baseUrl),
            new RawCurlOption(CURLOPT_HTTPPROXYTUNNEL, true),
            new RawCurlOption(CURLOPT_SUPPRESS_CONNECT_HEADERS, true),
        ]);

        $raw = (new CurlTransport())->execute($request, $options);
        self::assertGreaterThan(strlen($raw->headerRaw), $raw->info['header_size']);

        self::assertFinalResponse((new Client())->send($request, $options), 500);
    }

    /** @param \Closure(Request, RequestOptions): ResponseInterface $send */
    private function assertHandlerSeesOneResponse(string $path, int $expectedStatus, \Closure $send): void
    {
        $body = '';
        $statuses = [];
        $handler = new HttpStreamHandler(
            onChunk: static function (string $chunk) use (&$body): void {
                $body .= $chunk;
            },
            onResponse: static function (ResponseInterface $response) use (&$statuses): void {
                $statuses[] = $response->getStatusCode();
            },
        );

        $this->unlessLibcurlRefusesTheTrailer($path, static function () use ($send, $handler, $path, $expectedStatus, &$statuses, &$body): void {
            $response = $send(new Request('GET', self::$server->baseUrl . $path), new RequestOptions([], null, $handler));

            self::assertFinalResponse($response, $expectedStatus);
            self::assertSame([$expectedStatus], $statuses);
            self::assertSame('final', $body);
        });
    }

    #[DataProvider('trailerProvider')]
    public function testADownloadedFileIsKept(string $path, int $expectedStatus): void
    {
        $target = sys_get_temp_dir() . '/curl-trailer-' . bin2hex(random_bytes(6));

        try {
            $this->unlessLibcurlRefusesTheTrailer($path, static function () use ($path, $expectedStatus, $target): void {
                $response = RequestBuilder::get(self::$server->baseUrl . $path)->downloadTo($target);

                self::assertFinalResponse($response, $expectedStatus);
                self::assertStringEqualsFile($target, 'final');
            });
        } finally {
            if (is_file($target)) {
                unlink($target);
            }
        }
    }

    public function testASuccessfulGetWithATrailerIsNotRetried(): void
    {
        $sleeper = new FakeSleeper();
        $client = new RetryClient(
            new Client(),
            new MaxAttemptsRetryPolicy(3),
            new ExponentialBackoff(1, 1, jitter: false),
            $sleeper,
        );

        $response = $client->sendRequest(new Request('GET', self::$server->baseUrl . '/trailer'));

        self::assertFinalResponse($response, 200);
        self::assertSame([], $sleeper->sleptFor);
    }

    // some libcurl builds refuse a whitespace-only trailer line themselves, which is as safe as discarding it
    private function unlessLibcurlRefusesTheTrailer(string $path, \Closure $assertions): void
    {
        try {
            $assertions();
        } catch (NetworkExceptionInterface $exception) {
            if (!str_ends_with($path, '-then-tab')) {
                throw $exception;
            }
            self::assertStringContainsString('chunked', $exception->getMessage());
        }
    }

    private static function assertFinalResponse(ResponseInterface $response, int $expectedStatus): void
    {
        self::assertSame($expectedStatus, $response->getStatusCode());
        self::assertSame('text/plain', $response->getHeaderLine('Content-Type'));
        self::assertFalse($response->hasHeader('X-Sum'));
    }
}
