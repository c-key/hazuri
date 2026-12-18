<?php
declare(strict_types=1);

namespace App\Domain\Model;

/** Server-resolved identity; contains no credential. */
final readonly class CollectionContext
{
    public function __construct(public CollectionId $collectionId) {}
}
