<?php
declare(strict_types=1);

namespace Tests\Domain\Model;

use App\Domain\Model\{Url, UrlError};
use PHPUnit\Framework\TestCase;

final class UrlTest extends TestCase
{
    public function testLengthLimitAppliesAfterTrimming(): void
    {
        $prefix = 'https://example.org/';
        $max = $prefix . str_repeat('a', 2048 - strlen($prefix));
        $url = new Url(" \t" . $max . "\n");
        self::assertSame($max, $url->value());
        self::assertSame(hash('sha256', $max), $url->hash());
        self::assertSame(UrlError::InvalidLength, Url::validate($max . 'b'));
    }

    public function testOpaqueUrisKeepOriginalAndRejectMissingTargets(): void
    {
        foreach (['urn:isbn:123', 'tel:+49123', 'mailto:alice@example.org?subject=Hi%20there'] as $value) {
            self::assertSame($value, (new Url($value))->value());
        }
        foreach (['tel:', 'mailto:', 'urn:', 'tel:bad value', 'tel://[bad'] as $invalid) {
            self::assertSame(UrlError::InvalidSyntax, Url::validate($invalid));
        }
    }

    public function testMixedCaseFileSchemeCannotBypassValidation(): void
    {
        $raw = '  FiLe:///tmp/example ';
        self::assertSame(UrlError::UnsupportedScheme, Url::validate($raw));
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(UrlError::UnsupportedScheme->value);
        new Url($raw);
    }
}
