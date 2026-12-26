<?php
declare(strict_types=1);
namespace Tests\Shared;

use App\Shared\Result\Result;
use PHPUnit\Framework\TestCase;

final class ResultTest extends TestCase
{
    public function testFoldInvokesOnlyTheSelectedCallbackOnce(): void
    {
        $value = new \stdClass();
        $calls = [];
        $selected = static function (object $payload) use (&$calls): void {
            $calls[] = $payload;
        };
        $unexpected = static fn() => self::fail('Unexpected callback');

        Result::success($value)->fold($selected, $unexpected);
        self::assertSame([$value], $calls);
        $error = new \RuntimeException();
        Result::failure($error)->fold($unexpected, $selected);
        self::assertSame([$value, $error], $calls);
    }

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

    public function testFlatMapPreservesTheResultReturnedByTheCallback(): void
    {
        $initial = Result::success(new \stdClass());
        $success = Result::success(new \stdClass());
        $failure = Result::failure(new \RuntimeException());

        self::assertSame($success, $initial->flatMap(static fn() => $success));
        self::assertSame($failure, $initial->flatMap(static fn() => $failure));
    }

    public function testPredicatePairsAreComplementary(): void
    {
        $success = Result::success(new \RuntimeException());
        $failure = Result::failure(new \stdClass());

        self::assertTrue($success->isSuccess());
        self::assertFalse($success->isFailure());
        self::assertFalse($failure->isSuccess());
        self::assertTrue($failure->isFailure());
    }

    public function testExceptionsPropagate(): void
    {
        $this->expectException(\LogicException::class);
        Result::success(new \stdClass())->map(static fn() => throw new \LogicException());
    }
}
