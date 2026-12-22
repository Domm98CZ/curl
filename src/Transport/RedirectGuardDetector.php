<?php declare(strict_types=1);

namespace Domm98CZ\Curl\Transport;

use Domm98CZ\Curl\RedirectGuards;
use Psr\Http\Message\UriInterface;

/** @internal */
final class RedirectGuardDetector
{
    // This default-deny allowlist treats unknown headers as credentials to keep automatic redirects disabled.
    private const REDIRECT_SAFE_HEADERS = [
        'accept', 'accept-charset', 'accept-encoding', 'accept-language', 'cache-control',
        'connection', 'content-length', 'content-type', 'expect', 'if-match',
        'if-modified-since', 'if-none-match', 'if-range', 'if-unmodified-since', 'pragma',
        'range', 'referer', 'te', 'user-agent',
    ];

    private const CREDENTIAL_OPTIONS = [
        CURLOPT_COOKIE, CURLOPT_USERPWD, CURLOPT_USERNAME, CURLOPT_PASSWORD, CURLOPT_XOAUTH2_BEARER,
    ];

    /**
     * @param string[] $headers
     * @param array<int, mixed> $callerOptions the final value of every key the request options write
     */
    public static function detect(
        UriInterface $uri,
        array $headers,
        bool $bodyIsStreamed,
        bool $targetIsPinned,
        array $callerOptions,
    ): RedirectGuards {
        $credentials = $uri->getUserInfo() !== ''
            || self::hasCredentialHeader($headers)
            || self::writesCredentialOption($callerOptions);

        return new RedirectGuards(
            $credentials,
            $bodyIsStreamed,
            $targetIsPinned || self::writesRequestTarget($callerOptions),
        );
    }

    // even null pins: curl_setopt() turns it into an empty target instead of clearing the option
    /** @param array<int, mixed> $callerOptions */
    private static function writesRequestTarget(array $callerOptions): bool
    {
        return defined('CURLOPT_REQUEST_TARGET')
            && array_key_exists(constant('CURLOPT_REQUEST_TARGET'), $callerOptions);
    }

    /** @param array<int, mixed> $callerOptions */
    private static function writesCredentialOption(array $callerOptions): bool
    {
        foreach (self::CREDENTIAL_OPTIONS as $key) {
            // null carries no secret
            if (($callerOptions[$key] ?? null) !== null) {
                return true;
            }
        }

        // a value that is no array never reaches the wire, curl_setopt() refuses it
        $headers = $callerOptions[CURLOPT_HTTPHEADER] ?? null;

        return is_array($headers) && self::hasCredentialHeader($headers);
    }

    /** @param mixed[] $headers */
    private static function hasCredentialHeader(array $headers): bool
    {
        foreach ($headers as $header) {
            // a line break would let a safelisted name carry a second header past this check
            if (!is_string($header) || strpbrk($header, "\r\n") !== false) {
                return true;
            }
            $separator = strpos($header, ':');
            // CurlOptionsMapper::mapHeaders() emits curl-formatted, not PSR-7, header lines, where ; denotes an empty value.
            if ($separator === false && str_ends_with($header, ';')) {
                $separator = strlen($header) - 1;
            }
            if ($separator === false || !in_array(strtolower(substr($header, 0, $separator)), self::REDIRECT_SAFE_HEADERS, true)) {
                return true;
            }
        }
        return false;
    }
}
