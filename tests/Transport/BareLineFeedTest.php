<?php declare(strict_types=1);

namespace Domm98CZ\Curl\Tests\Transport;

use Domm98CZ\Curl\AsyncClient;
use Domm98CZ\Curl\Client;
use Domm98CZ\Curl\Psr7\Request;
use Domm98CZ\Curl\RequestBuilder;
use Domm98CZ\Curl\RequestOptions;
use Domm98CZ\Curl\Streaming\HttpStreamHandler;
use Domm98CZ\Curl\Tests\Fakes\BoundedMultiTransport;
use Domm98CZ\Curl\Tests\Fixtures\ContinueTestServer;
use Domm98CZ\Curl\Transport\CurlMultiTransport;
use Domm98CZ\Curl\Transport\CurlTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

final class BareLineFeedTest extends TestCase
{
    private static ContinueTestServer $server;

    public static function setUpBeforeClass(): void
    {
        self::$server = new ContinueTestServer(8120);
        self::$server->start();
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->stop();
    }

    /** @return iterable<string, array{string, int[]}> path and the status of every header block */
    public static function responseProvider(): iterable
    {
        yield 'LF only' => ['/lf', [200]];
        yield 'mixed, blank line is LF' => ['/mixed-ending-in-lf', [200]];
        yield 'mixed, blank line is CRLF' => ['/mixed-ending-in-crlf', [200]];
        yield 'redirect hop' => ['/lf-redirect', [302, 200]];
        yield 'interim response' => ['/lf-interim', [100, 200]];
        yield 'trailer shaped like a status line' => ['/lf-forged-trailer', [200]];
    }

    // if libcurl ever normalised line endings itself, the other tests here would prove nothing
    public function testLibcurlDeliversBareLineFeedsUntouched(): void
    {
        $raw = (new CurlTransport())->execute(new Request('GET', self::$server->baseUrl . '/lf'), new RequestOptions());

        self::assertSame(0, $raw->errno);
        self::assertStringStartsWith("HTTP/1.1 200 OK\nContent-Type: text/plain\n", $raw->headerRaw);
        self::assertStringEndsWith("\n\n", $raw->headerRaw);
    }

    /** @param int[] $statuses */
    #[DataProvider('responseProvider')]
    public function testBothClientsParseTheResponse(string $path, array $statuses): void
    {
        $request = new Request('GET', self::$server->baseUrl . $path);

        foreach ([(new Client())->send($request), $this->asyncClient()->sendAsync($request)->wait()] as $response) {
            self::assertFinalResponse($response);
            self::assertSame('final', (string) $response->getBody());
        }
    }

    /** @param int[] $statuses */
    #[DataProvider('responseProvider')]
    public function testAStreamHandlerSeesEveryBlockOnBothClients(string $path, array $statuses): void
    {
        $request = new Request('GET', self::$server->baseUrl . $path);

        foreach (['sync', 'async'] as $client) {
            $body = '';
            $seen = [];
            $options = new RequestOptions([], null, new HttpStreamHandler(
                onChunk: static function (string $chunk) use (&$body): void {
                    $body .= $chunk;
                },
                onResponse: static function (ResponseInterface $response) use (&$seen): void {
                    $seen[] = $response->getStatusCode();
                },
            ));

            $response = $client === 'sync'
                ? (new Client())->send($request, $options)
                : $this->asyncClient()->sendAsync($request, $options)->wait();

            self::assertFinalResponse($response);
            self::assertSame($statuses, $seen, $client);
            self::assertSame('final', $body, $client);
        }
    }

    /** @param int[] $statuses */
    #[DataProvider('responseProvider')]
    public function testADownloadedFileIsKept(string $path, array $statuses): void
    {
        $target = sys_get_temp_dir() . '/curl-line-feed-' . bin2hex(random_bytes(6));

        try {
            self::assertFinalResponse(RequestBuilder::get(self::$server->baseUrl . $path)->downloadTo($target));
            self::assertStringEqualsFile($target, 'final');
        } finally {
            if (is_file($target)) {
                unlink($target);
            }
        }
    }

    private function asyncClient(): AsyncClient
    {
        return new AsyncClient(new BoundedMultiTransport(new CurlMultiTransport(), deadlineSeconds: 5.0));
    }

    private static function assertFinalResponse(ResponseInterface $response): void
    {
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('OK', $response->getReasonPhrase());
        self::assertSame('text/plain', $response->getHeaderLine('Content-Type'));
        self::assertSame(['a=1'], $response->getHeader('Set-Cookie'));
        self::assertFalse($response->hasHeader('X-Hop'));
        self::assertFalse($response->hasHeader('X-Sum'));
    }
}
