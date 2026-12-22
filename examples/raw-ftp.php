<?php declare(strict_types=1);

// Protocols other than HTTP. sendRaw() returns a RawResponse instead of a PSR-7 response and reports a
// failed transfer through isTransportError() instead of throwing. Never build its URI from user input.
// Run: php examples/raw-ftp.php

require __DIR__ . '/../vendor/autoload.php';

use Domm98CZ\Curl\RequestBuilder;

foreach (['ftp://ftp.gnu.org/README', 'ftp://127.0.0.1:1/README'] as $uri) {
    $raw = RequestBuilder::get($uri)->withTimeout(30)->sendRaw();

    if ($raw->isTransportError()) {
        printf("%s: curl errno %d\n", $uri, $raw->errno);
        continue;
    }
    $contents = (string) $raw->body;
    printf("%s: %d bytes, starts with \"%s\"\n", $uri, strlen($contents), strtok($contents, "\n"));
}
