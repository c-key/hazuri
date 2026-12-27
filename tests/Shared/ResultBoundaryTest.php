<?php
declare(strict_types=1);

namespace Tests\Shared;

use App\Shared\Result\Result;
use PHPUnit\Framework\TestCase;

final class ResultBoundaryTest extends TestCase
{
    public function testDebugAndJsonDoNotExposeEitherPayload(): void
    {
        $data = (object) ['token' => 'private-marker'];
        foreach ([Result::success($data), Result::failure($data)] as $result) {
            ob_start();
            try {
                var_dump($result);
                $dump = (string) ob_get_contents();
            } finally {
                ob_end_clean();
            }
            self::assertStringContainsString('success', $dump);
            self::assertStringNotContainsString('private-marker', $dump);
            self::assertSame('{}', json_encode($result, JSON_THROW_ON_ERROR));
        }
    }

    public function testSerializationIsNotATransport(): void
    {
        $this->expectException(\LogicException::class);
        serialize(Result::failure(new \stdClass()));
    }

    public function testCannotReconstituteEmptyResult(): void
    {
        $class = Result::class;
        $this->expectException(\LogicException::class);
        unserialize(sprintf('O:%d:"%s":0:{}', strlen($class), $class), ['allowed_classes' => [$class]]);
    }

    public function testErrorMappingRunsOnlyOnFailure(): void
    {
        $ok = Result::success(new \stdClass());
        self::assertSame($ok, $ok->mapError(static fn() => self::fail()));
        $original = new \RuntimeException();
        $mapped = new \stdClass();
        $seen = [];
        $result = Result::failure($original)->mapError(static function (\RuntimeException $error) use (&$seen, $mapped): \stdClass {
            $seen[] = $error;
            return $mapped;
        });
        self::assertSame([$original], $seen);
        self::assertTrue($result->isFailure());
        self::assertSame($mapped, $result->fold(static fn() => self::fail(), static fn(object $error) => $error));
    }

    public function testFlatMapRejectsNonResult(): void
    {
        $this->expectException(\TypeError::class);
        Result::success(new \stdClass())->flatMap(static fn() => new \stdClass());
    }

    public function testCallbackErrorsAreNotBusinessFailures(): void
    {
        $this->expectException(\TypeError::class);
        Result::failure(new \stdClass())->mapError(static fn() => throw new \TypeError());
    }
}
