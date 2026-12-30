<?php
declare(strict_types=1);

namespace Tests\Domain\Model;

use App\Domain\Model\BookmarkTitle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BookmarkTitleTest extends TestCase
{
    public function testPreservesValidTitleAtByteLimit(): void
    {
        $title = str_repeat('ä', 512);
        self::assertSame($title, (new BookmarkTitle($title))->value);
    }

    #[DataProvider('invalidTitles')]
    public function testRejectsInvalidTitle(string $title): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new BookmarkTitle($title);
    }

    public static function invalidTitles(): iterable
    {
        yield 'empty' => [''];
        yield 'blank' => ['   '];
        yield 'too many bytes' => [str_repeat('ä', 512) . 'a'];
        yield 'control character' => ["Notiz\nEntwurf"];
        yield 'invalid UTF-8' => ["Notiz\xFF"];
    }
}
