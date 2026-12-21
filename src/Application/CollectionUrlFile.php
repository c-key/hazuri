<?php
declare(strict_types=1);

namespace App\Application;

use App\Domain\Model\CollectionId;

final readonly class CollectionUrlFile
{
    public function __construct(public CollectionId $collectionId, private string $path) {}

    public function path(): string
    {
        return $this->path;
    }
}
