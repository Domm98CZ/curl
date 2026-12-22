<?php declare(strict_types=1);

// Retry a failed request with exponential backoff. RetryClient decorates any PSR-18 client; the
// sleeper is replaced here only to print the delays, leave it out to get plain waiting.
// Run: php examples/retry.php

require __DIR__ . '/../vendor/autoload.php';

use Domm98CZ\Curl\Client;
use Domm98CZ\Curl\Contract\SleeperInterface;
use Domm98CZ\Curl\Exceptions\NetworkException;
use Domm98CZ\Curl\Middleware\RetryClient;
use Domm98CZ\Curl\RequestBuilder;
use Domm98CZ\Curl\Retry\ExponentialBackoff;
use Domm98CZ\Curl\Retry\MaxAttemptsRetryPolicy;

$sleeper = new class implements SleeperInterface {
    public function sleep(int $microseconds): void
    {
        printf("failed, next attempt in %d ms\n", intdiv($microseconds, 1000));
        usleep($microseconds);
    }
};

$client = new RetryClient(
    new Client(),
    new MaxAttemptsRetryPolicy(maxAttempts: 3),
    new ExponentialBackoff(baseDelayMicroseconds: 100_000, jitter: false),
    $sleeper,
);

// nothing listens on port 1, so every attempt fails to connect
try {
    RequestBuilder::get('http://127.0.0.1:1/')->send($client);
} catch (NetworkException $exception) {
    printf("gave up: curl errno %d\n", $exception->getCurlErrno());
}

// replaying a POST could repeat its effect, so it is not retried unless the policy allows it
try {
    RequestBuilder::post('http://127.0.0.1:1/')->withJson(['amount' => 100])->send($client);
} catch (NetworkException $exception) {
    printf("POST not retried: curl errno %d\n", $exception->getCurlErrno());
}
