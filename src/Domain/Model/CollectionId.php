<?php
declare(strict_types=1);

namespace App\Domain\Model;

use InvalidArgumentException;

/** Stable storage identity, independent of any credential. */
final readonly class CollectionId
{
    public function __construct(public string $value)
    {
        if (preg_match('/\A[a-f0-9]{32}\z/', $value) !== 1) {
            throw new InvalidArgumentException('Invalid collection ID');
        }
    }

    public static function generate(): self
    {
        return new self(bin2hex(random_bytes(16)));
    }
}
