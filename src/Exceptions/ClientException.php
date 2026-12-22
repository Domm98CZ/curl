<?php declare(strict_types=1);

namespace Domm98CZ\Curl\Exceptions;

use Domm98CZ\Curl\RawResponse;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Throwable;

class ClientException extends RuntimeException implements ClientExceptionInterface
{
    // CURLE_URL_MALFORMAT_USER is deprecated/unavailable on some libcurl builds, only the stable CURLE_URL_MALFORMAT is used here
    private const REQUEST_LEVEL_ERRNOS = [CURLE_URL_MALFORMAT, CURLE_UNSUPPORTED_PROTOCOL];

    // CURL_ERROR_SIZE is 256 with the terminator; the margin covers how a given version marks the cut
    private const TRUNCATED_MESSAGE_LENGTH = 250;

    public function __construct(
        string $message = '',
        private readonly int $curlErrno = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $curlErrno, $previous);
    }

    public function getCurlErrno(): int
    {
        return $this->curlErrno;
    }

    /** @internal */
    public static function forTransportError(RawResponse $raw, RequestInterface $request): ClientExceptionInterface
    {
        $message = self::withoutUserInfo($raw->error);
        if ($raw->responseSizeExceeded) {
            return new ResponseSizeException($message, $request, null, $raw->errno);
        }
        if (in_array($raw->errno, self::REQUEST_LEVEL_ERRNOS, true)) {
            return new RequestException($message, $request, null, $raw->errno);
        }
        return new NetworkException($message, $request, null, $raw->errno);
    }

    // libcurl quotes a proxy URL it cannot use, password included.
    private static function withoutUserInfo(string $message): string
    {
        // a cut message may have lost the "@" that ends the userinfo, so everything after the URL starts goes
        [$pattern, $replacement] = strlen($message) >= self::TRUNCATED_MESSAGE_LENGTH
            ? ['#([\'"]?[a-z][a-z0-9+.\-]*://|[\'"]).*#is', '$1***']
            : ['#(?:([\'"]?[a-z][a-z0-9+.\-]*://|[\'"]).*|\S+)@#is', '$1***@'];

        return preg_replace($pattern, $replacement, $message)
            ?? 'The transport message was withheld because it could not be checked for credentials.';
    }
}
