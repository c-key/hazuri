<?php
declare(strict_types=1);
namespace Tests\Shared;

use App\Shared\Result\Result;
use PHPUnit\Framework\TestCase;

final class ResultTest extends TestCase
{
    public function testComposition(): void
    {
        $first = Result::success(new \ArrayObject());
        $result = $first->map(static fn() => new \stdClass())
            ->flatMap(static fn(\stdClass $v) => Result::success($v));
        self::assertSame('stdClass', $result->fold(static fn(object $v) => $v::class, static fn() => self::fail()));
        self::assertSame('ArrayObject', $first->fold(static fn(object $v) => $v::class, static fn() => self::fail()));
    }

    public function testFailureShortCircuits(): void
    {
        $error = new \stdClass();
        $result = Result::success(new \stdClass())->flatMap(static fn() => Result::failure($error))
            ->map(static fn() => self::fail())->flatMap(static fn() => self::fail());
        self::assertFalse($result->isSuccess());
        self::assertSame($error, $result->fold(static fn() => self::fail(), static fn(object $e) => $e));
    }

    public function testExceptionsPropagate(): void
    {
        $this->expectException(\LogicException::class);
        Result::success(new \stdClass())->map(static fn() => throw new \LogicException());
    }
}
