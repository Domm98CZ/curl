<?php declare(strict_types=1);

namespace Domm98CZ\Curl\Options;

use Domm98CZ\Curl\Contract\CurlOptionInterface;
use Domm98CZ\Curl\Psr7\HttpGrammar;

final class Encoding implements CurlOptionInterface
{
    private ?string $encoding;

    /** @param string $encoding comma-separated content codings; '' negotiates and auto-decodes every one curl supports (gzip, deflate, br, ...) */
    public function __construct(string $encoding = '')
    {
        if ($encoding !== '') {
            HttpGrammar::assertContentCodings($encoding);
        }
        $this->encoding = $encoding;
    }

    public static function disabled(): self
    {
        $disabled = new self();
        $disabled->encoding = null;

        return $disabled;
    }

    public function toCurlOptions(): array
    {
        return [CURLOPT_ENCODING => $this->encoding];
    }
}
