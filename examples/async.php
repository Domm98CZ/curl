<?php declare(strict_types=1);

// Two requests in flight at once, each with its own options. sendAsync() starts the transfer, wait()
// drives both and returns the response or throws. Use Pool when all requests share their options.
// Run: php examples/async.php

require __DIR__ . '/../vendor/autoload.php';

use Domm98CZ\Curl\AsyncClient;
use Domm98CZ\Curl\Options\Timeout;
use Domm98CZ\Curl\Psr7\Request;
use Domm98CZ\Curl\RequestOptions;
use Psr\Http\Client\ClientExceptionInterface;

$ares = 'https://ares.gov.cz/ekonomicke-subjekty-v-be/rest/ekonomicke-subjekty/';
$client = new AsyncClient();

$promises = [
    'fast' => $client->sendAsync(new Request('GET', $ares . '45274649'), new RequestOptions([Timeout::seconds(5)])),
    'patient' => $client->sendAsync(new Request('GET', $ares . '00177041'), new RequestOptions([Timeout::seconds(30)])),
    'broken' => $client->sendAsync(new Request('GET', 'http://127.0.0.1:1/')),
];

foreach ($promises as $name => $promise) {
    try {
        $response = $promise->wait();
        $json = json_decode((string) $response->getBody(), true);
        printf("%s: HTTP %d %s\n", $name, $response->getStatusCode(), $json['obchodniJmeno'] ?? '');
    } catch (ClientExceptionInterface $exception) {
        printf("%s: %s\n", $name, $exception::class);
    }
}
