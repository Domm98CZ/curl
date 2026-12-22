<?php declare(strict_types=1);

namespace Domm98CZ\Curl\Tests\Exceptions;

use Domm98CZ\Curl\Contract\NonRetryableExceptionInterface;
use Domm98CZ\Curl\Exceptions\ClientException;
use Domm98CZ\Curl\Exceptions\NetworkException;
use Domm98CZ\Curl\Exceptions\RequestException;
use Domm98CZ\Curl\Exceptions\ResponseSizeException;
use Domm98CZ\Curl\Psr7\Request;
use Domm98CZ\Curl\Psr7\Stream;
use Domm98CZ\Curl\RawResponse;
use Domm98CZ\Curl\RequestBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Client\RequestExceptionInterface;

final class ExceptionsTest extends TestCase
{
    public function testNetworkExceptionImplementsPsr18Contracts(): void
    {
        $request = new Request('GET', 'https://example.com');
        $exception = new NetworkException('Connection refused', $request);

        self::assertInstanceOf(ClientExceptionInterface::class, $exception);
        self::assertInstanceOf(NetworkExceptionInterface::class, $exception);
        self::assertInstanceOf(ClientException::class, $exception);
        self::assertSame($request, $exception->getRequest());
        self::assertSame('Connection refused', $exception->getMessage());
    }

    public function testRequestExceptionImplementsPsr18Contracts(): void
    {
        $request = new Request('GET', 'https://example.com');
        $exception = new RequestException('Malformed request', $request);

        self::assertInstanceOf(ClientExceptionInterface::class, $exception);
        self::assertInstanceOf(RequestExceptionInterface::class, $exception);
        self::assertSame($request, $exception->getRequest());
    }

    public function testResponseSizeExceptionKeepsTheRequestWithoutClaimingANetworkFailure(): void
    {
        $request = new Request('GET', 'https://example.com');
        $message = 'response-size policy';
        $raw = new RawResponse(
            CURLE_WRITE_ERROR,
            $message,
            '',
            new Stream(fopen('php://temp', 'r+')),
            [],
            responseSizeExceeded: true,
        );

        $exception = ClientException::forTransportError($raw, $request);

        self::assertInstanceOf(ResponseSizeException::class, $exception);
        self::assertInstanceOf(ClientExceptionInterface::class, $exception);
        self::assertInstanceOf(NonRetryableExceptionInterface::class, $exception);
        self::assertNotInstanceOf(NetworkExceptionInterface::class, $exception);
        self::assertNotInstanceOf(RequestExceptionInterface::class, $exception);
        self::assertSame($request, $exception->getRequest());
        self::assertSame(CURLE_WRITE_ERROR, $exception->getCurlErrno());
        self::assertSame($message, $exception->getMessage());
    }

    #[DataProvider('transportMessageProvider')]
    public function testUserInfoInATransportMessageIsRedacted(int $errno, string $message, string $expected): void
    {
        $raw = new RawResponse($errno, $message, '', new Stream(fopen('php://temp', 'r+')), []);

        $exception = ClientException::forTransportError($raw, new Request('GET', 'https://example.com'));

        self::assertSame($expected, $exception->getMessage());
        self::assertSame($errno, $exception->getCode());
    }

    /** @return iterable<string, array{int, string, string}> */
    public static function transportMessageProvider(): iterable
    {
        $syntax = CURLE_COULDNT_RESOLVE_PROXY;
        yield 'quoted URL' => [
            $syntax,
            "Unsupported proxy syntax in 'http://user:hunter2@host:bad': Port number",
            "Unsupported proxy syntax in 'http://***@host:bad': Port number",
        ];
        yield 'quoted without a scheme' => [$syntax, "syntax in 'user:hunter2@host:bad'", "syntax in '***@host:bad'"];
        yield 'space, quote and at sign in the password' => [
            $syntax,
            "syntax in 'http://user:hun ter'2@x@ho st:80'",
            "syntax in 'http://***@ho st:80'",
        ];
        yield 'unquoted URL' => [CURLE_URL_MALFORMAT, 'bad URL http://user:hunter2@x y@host', 'bad URL http://***@host'];
        yield 'unquoted without a scheme' => [CURLE_URL_MALFORMAT, 'bad URL user:hunter2@host', 'bad URL ***@host'];
        yield 'nothing to redact' => [
            CURLE_COULDNT_CONNECT,
            "Failed to connect to host port 1: Couldn't connect to server",
            "Failed to connect to host port 1: Couldn't connect to server",
        ];
    }

    // libcurl cuts its message at a fixed buffer size, which can swallow the "@" that ends the userinfo.
    #[DataProvider('malformedProxyProvider')]
    public function testAMalformedProxyUrlNeverPutsItsPasswordInTheMessage(string $proxy): void
    {
        try {
            RequestBuilder::get('http://127.0.0.1:1/')->withProxy($proxy)->send();
            self::fail('Expected the proxy URL to be refused.');
        } catch (NetworkException $exception) {
            self::assertStringContainsString('proxy', $exception->getMessage());
            self::assertStringNotContainsString('hunter2', $exception->getMessage());
        }
    }

    /** @return iterable<string, array{string}> */
    public static function malformedProxyProvider(): iterable
    {
        yield 'invalid port' => ['http://user:hunter2@host:bad'];
        yield 'no scheme' => ['user:hunter2@host:bad'];
        yield 'unsupported scheme' => ['ftp9://user:hunter2@host:80'];
        yield 'message cut before the at sign' => ['http://user:hunter2' . str_repeat('x', 300) . '@host:bad'];
        yield 'message cut after an at sign in the password' => ['http://user:x@hunter2' . str_repeat('x', 300) . '@host:bad'];
    }
}
