<?php
declare(strict_types=1);
namespace App\Infrastructure\Persistence;

final readonly class UriParts
{
    public function __construct(
        public string $scheme,
        public ?string $host,
        public ?int $port,
        public ?string $path,
        public ?string $query,
        public ?string $fragment,
    ) {}

    public function legacyPath(): string
    {
        return ($this->path ?? '') . ($this->query === null ? '' : '?' . $this->query)
            . ($this->fragment === null ? '' : '#' . $this->fragment);
    }
}
