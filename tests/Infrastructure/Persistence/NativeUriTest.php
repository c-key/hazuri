<?php
declare(strict_types=1);

namespace Tests\Infrastructure\Persistence;

use App\Infrastructure\Persistence\UrlProcessor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Uri\Rfc3986\Uri;

/** Compatibility gate only: this parser does not yet decide API acceptance. */
final class NativeUriTest extends TestCase
{
    public static function samples(): iterable
    {
        yield 'web' => ['https://docs.example.org:8443/path?q=1#section'];
        yield 'empty delimiters' => ['https://example.org/path?#'];
        yield 'mail' => ['mailto:alice@example.org?subject=Hello'];
        yield 'phone' => ['tel:+491234;ext=12'];
        yield 'IPv6' => ['https://[2001:db8::1]:8080/page'];
        yield 'opaque' => ['urn:isbn:9783161484100'];
    }

    #[DataProvider('samples')]
    public function testIndexComponents(string $original): void
    {
        $reference = (new UrlProcessor())->parse($original);
        $native = new Uri($original);
        self::assertSame($reference->scheme, $native->getScheme());
        self::assertSame($reference->host, $native->getHost());
        self::assertSame($reference->port, $native->getPort());
        self::assertSame($reference->path, $native->getPath());
        self::assertSame($reference->query, $native->getQuery());
        self::assertSame($reference->fragment, $native->getFragment());
    }

    public function testRelativeReferenceNeedsExplicitSchemeCheck(): void
    {
        self::assertNull((new Uri('../notes'))->getScheme());
    }
}
