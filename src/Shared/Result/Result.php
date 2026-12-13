<?php
declare(strict_types=1);

namespace App\Shared\Result;

/**
 * @template-covariant T of object
 * @template-covariant E of object
 */
final readonly class Result
{
    /** @param T|null $value
     *  @param E|null $error */
    private function __construct(private ?object $value, private ?object $error) {}

    /** @template V of object
     *  @param V $value
     *  @return self<V, never> */
    public static function success(object $value): self
    {
        return new self($value, null);
    }

    /** @template F of object
     *  @param F $error
     *  @return self<never, F> */
    public static function failure(object $error): self
    {
        return new self(null, $error);
    }

    public function isSuccess(): bool
    {
        return $this->value !== null;
    }

    /** @template R
     *  @param callable(T): R $success
     *  @param callable(E): R $failure
     *  @return R */
    public function fold(callable $success, callable $failure): mixed
    {
        if ($this->value !== null) {
            return $success($this->value);
        }
        return $failure($this->error ?? throw new \LogicException('Empty result'));
    }

    /** @template U of object
     *  @param callable(T): U $transform
     *  @return self<U, E> */
    public function map(callable $transform): self
    {
        return $this->flatMap(static fn(object $value): self => self::success($transform($value)));
    }

    /** @template U of object
     *  @template F of object
     *  @param callable(T): self<U, F> $next
     *  @return self<U, E|F> */
    public function flatMap(callable $next): self
    {
        return $this->fold($next, static fn(object $error): self => self::failure($error));
    }
}
