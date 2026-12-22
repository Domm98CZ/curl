<?php declare(strict_types=1);

// php -S never emits an interim response, so the 1xx block a client has to skip before the final
// one only exists on a socket the fixture drives itself. The same goes for chunked trailers.

$port = (int) ($argv[1] ?? 8117);
$idleTimeout = (float) ($argv[2] ?? 30.0);
$idleTimeout = $idleTimeout > 0 ? $idleTimeout : 30.0;
$server = @stream_socket_server(sprintf('tcp://127.0.0.1:%d', $port), $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, sprintf("continue server failed to bind: %s\n", $errstr));
    exit(1);
}

const INTERIM_BLOCK = "HTTP/1.1 100 Continue\r\n\r\n";
const FINAL_BODY = 'final';
const TRAILER_RESPONSES = [
    '/trailer' => ['200 OK', 'X-Sum: 1'],
    '/forged-trailer' => ['500 Internal Server Error', 'HTTP/1.1 200 Forged: x'],
    '/trailer-then-tab' => ['200 OK', "X-Sum: 1\r\n\t"],
    '/forged-trailer-then-tab' => ['500 Internal Server Error', "HTTP/1.1 200 Forged: x\r\n\t"],
];

// written verbatim: these responses exist for their line endings
const RAW_RESPONSES = [
    '/lf' => "HTTP/1.1 200 OK\nContent-Type: text/plain\nSet-Cookie: a=1\nContent-Length: 5\n\nfinal",
    '/mixed-ending-in-lf' => "HTTP/1.1 200 OK\r\nContent-Type: text/plain\nSet-Cookie: a=1\r\nContent-Length: 5\r\n\nfinal",
    '/mixed-ending-in-crlf' => "HTTP/1.1 200 OK\nContent-Type: text/plain\r\nSet-Cookie: a=1\nContent-Length: 5\n\r\nfinal",
    '/lf-redirect' => "HTTP/1.1 302 Found\nX-Hop: 1\nLocation: /mixed-ending-in-lf\nContent-Length: 0\n\n",
    '/lf-interim' => "HTTP/1.1 100 Continue\n\nHTTP/1.1 200 OK\r\nContent-Type: text/plain\r\nSet-Cookie: a=1\r\nContent-Length: 5\r\n\r\nfinal",
    '/lf-forged-trailer' => "HTTP/1.1 200 OK\nContent-Type: text/plain\nSet-Cookie: a=1\nTransfer-Encoding: chunked\n\n"
        . "5\nfinal\n0\nHTTP/1.1 500 Forged: x\nX-Sum: 1\n\n",
];

/** @param resource $connection */
function readRequestHead($connection): string
{
    $head = '';
    while (!str_contains($head, "\r\n\r\n")) {
        $line = fgets($connection, 8192);
        if ($line === false || $line === '') {
            break;
        }
        $head .= $line;
    }

    return $head;
}

/** @param resource $connection */
function drainRequestBody($connection, string $head): void
{
    if (preg_match('/^Content-Length:\s*(\d+)/mi', $head, $matches) === 1) {
        $remaining = (int) $matches[1];
        while ($remaining > 0) {
            $chunk = fread($connection, min(65_536, $remaining));
            if ($chunk === false || $chunk === '') {
                return;
            }
            $remaining -= strlen($chunk);
        }
        return;
    }

    if (stripos($head, 'Transfer-Encoding: chunked') === false) {
        return;
    }

    while (($sizeLine = fgets($connection, 128)) !== false) {
        $size = (int) hexdec(trim($sizeLine));
        if ($size === 0) {
            fgets($connection, 8);
            return;
        }
        while ($size > 0) {
            $chunk = fread($connection, min(65_536, $size));
            if ($chunk === false || $chunk === '') {
                return;
            }
            $size -= strlen($chunk);
        }
        fgets($connection, 8);
    }
}

$idleDeadline = microtime(true) + $idleTimeout;

while (microtime(true) < $idleDeadline) {
    $connection = @stream_socket_accept($server, 0.1);
    if ($connection === false) {
        continue;
    }
    stream_set_timeout($connection, 2);

    $head = readRequestHead($connection);
    if (str_starts_with($head, 'CONNECT ')) {
        // the server is its own tunnel endpoint; the padding makes the CONNECT block outweigh any trailer
        @fwrite($connection, "HTTP/1.1 200 Connection established\r\nX-Proxy: " . str_repeat('p', 256) . "\r\n\r\n");
        $head = readRequestHead($connection);
    }

    $requestLine = (string) strtok($head, "\r\n");
    strtok($requestLine, ' ');
    $target = (string) strtok(' ');
    parse_str((string) parse_url($target, PHP_URL_QUERY), $query);
    $requestedInterims = isset($query['interim']) && is_string($query['interim']) ? (int) $query['interim'] : 1;
    $interimCount = parse_url($target, PHP_URL_PATH) === '/with-interim'
        ? max(1, min(8, $requestedInterims))
        : 0;

    for ($sent = 0; $sent < $interimCount; $sent++) {
        @fwrite($connection, INTERIM_BLOCK);
    }

    drainRequestBody($connection, $head);

    $rawResponse = RAW_RESPONSES[parse_url($target, PHP_URL_PATH)] ?? null;
    if ($rawResponse !== null) {
        @fwrite($connection, $rawResponse);
        fclose($connection);
        $idleDeadline = microtime(true) + $idleTimeout;
        continue;
    }

    $trailerResponse = TRAILER_RESPONSES[parse_url($target, PHP_URL_PATH)] ?? null;
    if ($trailerResponse !== null) {
        [$status, $trailer] = $trailerResponse;
        @fwrite($connection, "HTTP/1.1 {$status}\r\n"
            . "Content-Type: text/plain\r\n"
            . "Transfer-Encoding: chunked\r\n"
            . "Connection: close\r\n"
            . "\r\n"
            . sprintf("%x\r\n%s\r\n0\r\n%s\r\n\r\n", strlen(FINAL_BODY), FINAL_BODY, $trailer));
        fclose($connection);
        $idleDeadline = microtime(true) + $idleTimeout;
        continue;
    }

    @fwrite($connection, "HTTP/1.1 200 OK\r\n"
        . "Content-Type: text/plain\r\n"
        . sprintf("Content-Length: %d\r\n", strlen(FINAL_BODY))
        . "Connection: close\r\n"
        . "\r\n"
        . FINAL_BODY);

    fclose($connection);
    $idleDeadline = microtime(true) + $idleTimeout;
}
