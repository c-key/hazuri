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
        // A null error leaves no type to infer for the inactive branch.
        /** @var self<V, never> $result */
        $result = new self($value, null);
        return $result;
    }

    /** @template F of object
     *  @param F $error
     *  @return self<never, F> */
    public static function failure(object $error): self
    {
        // A null value leaves no type to infer for the inactive branch.
        /** @var self<never, F> $result */
        $result = new self(null, $error);
        return $result;
    }

    public function isSuccess(): bool
    {
        return $this->value !== null;
    }

    public function isFailure(): bool
    {
        return $this->error !== null;
    }

    /** @return array{success: bool} */
    public function __debugInfo(): array
    {
        return ['success' => $this->isSuccess()];
    }

    public function __serialize(): array
    {
        throw new \LogicException('Serialize an explicit response, not a Result');
    }

    public function __unserialize(array $data): void
    {
        throw new \LogicException('Results must be created by their factories');
    }

    /** @template F of object
     *  @param callable(E): F $transform
     *  @return self<T, F> */
    public function mapError(callable $transform): self
    {
        if ($this->error !== null) {
            return self::failure($transform($this->error));
        }
        // No error is stored, so changing the error type preserves this instance.
        /** @var self<T, never> $success */
        $success = $this; // @phpstan-ignore varTag.nativeType (The native $this type retains E even after the null check.)
        return $success;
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
