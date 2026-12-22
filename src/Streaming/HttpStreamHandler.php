<?php declare(strict_types=1);

namespace Domm98CZ\Curl\Streaming;

use Closure;
use Domm98CZ\Curl\Contract\RetryAwareInterface;
use Domm98CZ\Curl\Contract\StreamHandlerInterface;
use Domm98CZ\Curl\Transport\HttpResponseParser;
use Psr\Http\Message\ResponseInterface;

final class HttpStreamHandler implements StreamHandlerInterface, RetryAwareInterface
{
    private string $block = '';

    private readonly HttpResponseParser $parser;

    /**
     * @param Closure(string): void $onChunk
     * @param (Closure(ResponseInterface): void)|null $onResponse
     * @param (Closure(): bool)|null $onRetry
     */
    public function __construct(
        private readonly Closure $onChunk,
        private readonly ?Closure $onResponse = null,
        private readonly ?Closure $onRetry = null,
    ) {
        $this->parser = new HttpResponseParser();
    }

    public function onHeaderLine(string $line): void
    {
        // only an empty line ends a block; a whitespace-only one can be a trailer posing as that end
        if ($line !== "\r\n" && $line !== "\n") {
            $this->block .= $line;
            return;
        }

        if ($this->block !== '' && $this->onResponse !== null) {
            ($this->onResponse)($this->parser->parseHeaderBlock($this->block));
        }
        $this->block = '';
    }

    public function onChunk(string $chunk): void
    {
        ($this->onChunk)($chunk);
    }

    public function resetForRetry(): bool
    {
        $this->block = '';
        return $this->onRetry !== null && ($this->onRetry)();
    }
}
