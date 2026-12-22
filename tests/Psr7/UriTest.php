<?php declare(strict_types=1);

namespace Domm98CZ\Curl\Tests\Psr7;

use Domm98CZ\Curl\Psr7\Uri;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UriTest extends TestCase
{
    public function testWithUserInfo(): void
    {
        $uri = (new Uri('https://example.com'))->withUserInfo('user', 'pass');
        self::assertSame('user:pass', $uri->getUserInfo());
        self::assertSame('user:pass@example.com', $uri->getAuthority());

        $noPassword = (new Uri('https://example.com'))->withUserInfo('user');
        self::assertSame('user', $noPassword->getUserInfo());
    }

    public function testWithUserInfoCannotChangeTheHostThroughAPathDelimiter(): void
    {
        $uri = (new Uri('https://example.com/path'))->withUserInfo('evil.example.com/');

        self::assertSame('example.com', $uri->getHost());
        self::assertSame('https://evil.example.com%2F@example.com/path', (string) $uri);
        self::assertStringNotContainsString('evil.example.com/@', (string) $uri);
    }

    public function testWithUserInfoRejectsCrlfInjection(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Uri('https://example.com'))->withUserInfo("a\r\nHost: x");
    }

    public function testWithUserInfoEncodesUserAndPasswordSeparately(): void
    {
        $uri = (new Uri('https://example.com'))->withUserInfo('u', 'p:w');

        self::assertSame('u:p:w', $uri->getUserInfo());
        self::assertSame('https://u:p:w@example.com', (string) $uri);
        self::assertSame('u:p:w', (new Uri((string) $uri))->getUserInfo());
    }

    public function testConstructorFiltersRawUserInfo(): void
    {
        $uri = new Uri('https://a b:p w@example.com/path');

        self::assertSame('a%20b:p%20w', $uri->getUserInfo());
        self::assertSame('example.com', $uri->getHost());
        self::assertSame('https://a%20b:p%20w@example.com/path', (string) $uri);
    }

    public function testAnInternationalizedHostIsRejectedWithAHintToConvertItToAscii(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'Invalid URI host: "münchen.example". Internationalized domain names must be converted to ASCII first, '
            . 'e.g. with idn_to_ascii().'
        );

        new Uri('https://münchen.example/path');
    }

    public function testAPunycodeHostIsAccepted(): void
    {
        self::assertSame('xn--mnchen-3ya.example', (new Uri('https://xn--mnchen-3ya.example/path'))->getHost());
    }

    public function testWithPortRejectsOutOfRangeValues(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Uri('https://example.com'))->withPort(70000);
    }

    public function testGetPathNormalizesMultipleLeadingSlashesToSingleSlashToPreventXSS(): void
    {
        $uri = new Uri('http://example.org//valid///path');

        self::assertSame('/valid///path', $uri->getPath());
        self::assertSame('http://example.org//valid///path', (string) $uri);
        self::assertNotSame('http://example.org' . $uri->getPath(), (string) $uri);
        self::assertSame('/valid///path', (new Uri())->withPath('//valid///path')->getPath());
        self::assertSame('/valid///path', (string) (new Uri())->withPath('//valid///path'));
    }

    public function testToStringRoundtrips(): void
    {
        $raw = 'https://user@example.com:8080/a/b?x=1&y=2#frag';
        self::assertSame($raw, (string) new Uri($raw));
    }

    public function testRelativeUriWithoutScheme(): void
    {
        $uri = new Uri('/just/a/path?x=1');
        self::assertSame('', $uri->getScheme());
        self::assertSame('', $uri->getAuthority());
        self::assertSame('/just/a/path?x=1', (string) $uri);
    }

    public function testWithSchemePreservesPortThatIsNonDefaultUnderTheNewScheme(): void
    {
        $uri = (new Uri('https://example.com:443/path'))->withScheme('http');
        self::assertSame(443, $uri->getPort());
    }

    public function testToStringOmitsAuthoritySlashesForSchemedHostlessUri(): void
    {
        $uri = (new Uri())->withScheme('mailto')->withPath('foo@example.com');
        self::assertSame('mailto:foo@example.com', (string) $uri);
    }

    #[DataProvider('malformedUriWithUserInfoProvider')]
    public function testAMalformedUriIsReportedWithoutItsUserInfo(string $uri): void
    {
        try {
            new Uri($uri);
            self::fail('Expected the URI to be refused.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringNotContainsString('hunter2', $exception->getMessage());
            self::assertStringNotContainsString('tail', $exception->getMessage());
            self::assertStringContainsString('***@example.com', $exception->getMessage());
        }
    }

    /** @return iterable<string, array{string}> */
    public static function malformedUriWithUserInfoProvider(): iterable
    {
        yield 'port out of range' => ['https://user:hunter2@example.com:99999999'];
        yield 'unencoded slash in the password' => ['https://user:hunter2/tail@example.com'];
        yield 'unencoded at sign in the password' => ['https://user:hunter2@tail@example.com:99999999'];
    }

    // the slash ends the authority, so the parser takes everything before it for a host
    public function testAPasswordMistakenForTheHostIsNotEchoed(): void
    {
        try {
            new Uri('https://user:hunter2:/tail@example.com');
            self::fail('Expected the URI to be refused.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringNotContainsString('hunter2', $exception->getMessage());
        }
    }

    public function testAMalformedUriWithoutUserInfoIsReportedAsGiven(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unable to parse URI: https://example.com:99999999/path');

        new Uri('https://example.com:99999999/path');
    }
}
