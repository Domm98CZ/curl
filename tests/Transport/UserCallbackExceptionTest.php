<?php declare(strict_types=1);

namespace Domm98CZ\Curl\Tests\Transport;

use Domm98CZ\Curl\AsyncClient;
use Domm98CZ\Curl\Client;
use Domm98CZ\Curl\Exceptions\RequestException;
use Domm98CZ\Curl\Options\RawCurlOption;
use Domm98CZ\Curl\Psr7\Request;
use Domm98CZ\Curl\RequestOptions;
use Domm98CZ\Curl\Tests\Fakes\BoundedMultiTransport;
use Domm98CZ\Curl\Tests\Fixtures\TestServer;
use Domm98CZ\Curl\Transport\CurlMultiTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UserCallbackExceptionTest extends TestCase
{
    private static TestServer $server;

    public static function setUpBeforeClass(): void
    {
        self::$server = new TestServer(8119);
        self::$server->start();
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->stop();
    }

    /** @param array<int, mixed> $switches */
    #[DataProvider('callbackProvider')]
    public function testACallbackExceptionKeepsItsIdentityOnBothTransports(int $callback, array $switches, \Throwable $failure): void
    {
        foreach (['sync', 'async'] as $path) {
            self::assertSame($failure, $this->failureOf($path, $callback, $switches, $failure), $path);
        }
    }

    /** @return iterable<string, array{int, array<int, mixed>, \Throwable}> */
    public static function callbackProvider(): iterable
    {
        $callbacks = [
            'progress' => ['CURLOPT_PROGRESSFUNCTION', [CURLOPT_NOPROGRESS => false]],
            'transfer info' => ['CURLOPT_XFERINFOFUNCTION', [CURLOPT_NOPROGRESS => false]],
            'pre-request' => ['CURLOPT_PREREQFUNCTION', []],
        ];
        foreach ($callbacks as $name => [$constant, $switches]) {
            if (!defined($constant)) {
                continue;
            }
            yield $name . ': RuntimeException' => [constant($constant), $switches, new \RuntimeException('callback failed')];
            yield $name . ': LogicException' => [constant($constant), $switches, new \LogicException('callback failed')];
            yield $name . ': Error' => [constant($constant), $switches, new \Error('callback failed')];
        }
        yield 'read: LogicException' => [CURLOPT_READFUNCTION, [CURLOPT_UPLOAD => true], new \LogicException('callback failed')];
    }

    public function testARuntimeExceptionFromTheReadCallbackIsWrappedOnBothTransports(): void
    {
        $failure = new \RuntimeException('read failed');

        foreach (['sync', 'async'] as $path) {
            $caught = $this->failureOf($path, CURLOPT_READFUNCTION, [CURLOPT_UPLOAD => true], $failure);

            self::assertInstanceOf(RequestException::class, $caught, $path);
            self::assertSame($failure, $caught->getPrevious(), $path);
        }
    }

    /** @param array<int, mixed> $switches */
    private function failureOf(string $path, int $callback, array $switches, \Throwable $failure): ?\Throwable
    {
        $options = [new RawCurlOption($callback, static function () use ($failure): never {
            throw $failure;
        })];
        foreach ($switches as $key => $value) {
            $options[] = new RawCurlOption($key, $value);
        }
        $request = new Request('GET', self::$server->baseUrl . '/ok');

        try {
            $path === 'sync'
                ? (new Client())->send($request, new RequestOptions($options))
                : (new AsyncClient(new BoundedMultiTransport(new CurlMultiTransport(), deadlineSeconds: 5.0)))
                    ->sendAsync($request, new RequestOptions($options))
                    ->wait();
        } catch (\Throwable $caught) {
            return $caught;
        }

        return null;
    }
}
