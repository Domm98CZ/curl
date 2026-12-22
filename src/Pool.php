<?php declare(strict_types=1);

namespace Domm98CZ\Curl;

use Domm98CZ\Curl\Contract\MultiTransportInterface;
use Domm98CZ\Curl\Contract\OptionsInterface;
use Domm98CZ\Curl\Contract\PoolInterface;
use Domm98CZ\Curl\Contract\ResponseParserInterface;
use Domm98CZ\Curl\Exceptions\ClientException;
use Domm98CZ\Curl\Transport\CurlMultiTransport;
use Domm98CZ\Curl\Transport\HttpResponseParser;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

final class Pool implements PoolInterface
{
    public function __construct(
        private readonly MultiTransportInterface $multiTransport = new CurlMultiTransport(),
        private readonly ResponseParserInterface $responseParser = new HttpResponseParser(),
    ) {
    }

    public function send(iterable $requests, ?int $concurrency = null, ?OptionsInterface $options = null): array
    {
        if ($concurrency !== null && $concurrency < 1) {
            throw new \InvalidArgumentException('concurrency must be a positive integer or null.');
        }
        if ($options !== null) {
            SharedOptions::assertCarriesNoPerTransferState(
                $options,
                'Options shared by a Pool batch',
                'use AsyncClient::sendAsync() with per-request options instead.'
            );
        }
        $shared = $options ?? new RequestOptions();
        $requests = is_array($requests) ? $requests : self::collect($requests);
        $keys = array_keys($requests);
        $next = 0;

        $results = [];
        /** @var array<int, int|string> $inFlight handle id => request key */
        $inFlight = [];
        try {
            while ($next < count($keys) || $inFlight !== []) {
                while ($next < count($keys) && ($concurrency === null || count($inFlight) < $concurrency)) {
                    $key = $keys[$next++];
                    try {
                        HttpSchemeGuard::assert($requests[$key]);
                        $inFlight[$this->multiTransport->add($requests[$key], $shared)] = $key;
                    } catch (\Exception $exception) {
                        $results[$key] = $exception;
                    }
                }
                if ($inFlight === []) {
                    continue;
                }

                $this->multiTransport->tick();
                foreach ($inFlight as $id => $key) {
                    if (!$this->multiTransport->isDone($id)) {
                        continue;
                    }
                    unset($inFlight[$id]);
                    try {
                        $results[$key] = $this->resolve($this->multiTransport->takeResult($id), $requests[$key]);
                    } catch (\Exception $exception) {
                        $results[$key] = $exception;
                    }
                }
            }
        } finally {
            // Only an Error escapes the loops above; releasing lets the transport drop in-flight siblings.
            foreach (array_keys($inFlight) as $id) {
                $this->multiTransport->release($id);
            }
        }

        $ordered = [];
        foreach ($keys as $key) {
            $ordered[$key] = $results[$key];
        }

        return $ordered;
    }

    /**
     * @param iterable<array-key, RequestInterface> $requests
     * @return array<array-key, RequestInterface>
     */
    private static function collect(iterable $requests): array
    {
        $collected = [];
        foreach ($requests as $key => $request) {
            if (array_key_exists($key, $collected)) {
                throw new \InvalidArgumentException(sprintf(
                    'Duplicate request key "%s": results are returned under the input keys, so every key must be unique.',
                    $key
                ));
            }
            $collected[$key] = $request;
        }

        return $collected;
    }

    private function resolve(RawResponse $raw, RequestInterface $request): ResponseInterface
    {
        if ($raw->isTransportError()) {
            throw ClientException::forTransportError($raw, $request);
        }

        return $this->responseParser->parse($raw);
    }
}
