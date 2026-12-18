<?php
declare(strict_types=1);

namespace Tests\Domain\Model;

use App\Domain\Model\CollectionId;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CollectionIdTest extends TestCase
{
    public function testGeneratedIdCanBeReadBackWithoutNormalization(): void
    {
        $id = CollectionId::generate();
        self::assertMatchesRegularExpression('/\A[a-f0-9]{32}\z/', $id->value);
        self::assertEquals($id, new CollectionId($id->value));
    }

    public static function invalidIds(): iterable
    {
        yield 'empty' => [''];
        yield 'wrong length' => [str_repeat('a', 31)];
        yield 'uppercase' => [str_repeat('A', 32)];
        yield 'trailing newline' => [str_repeat('a', 32) . "\n"];
        yield 'path separator' => [str_repeat('a', 31) . '/'];
    }

    #[DataProvider('invalidIds')]
    public function testRejectsNonCanonicalIds(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        new CollectionId($value);
    }
}
