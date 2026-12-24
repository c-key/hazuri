<?php
declare(strict_types=1);

namespace App\Domain\Model;

final readonly class BookmarkTitle
{
    public function __construct(public string $value)
    {
        if ($value === '' || strlen($value) > 1024 || preg_match('/\A[^\p{Cc}]+\z/u', $value) !== 1 || trim($value) === '') {
            throw new \InvalidArgumentException('Invalid bookmark title');
        }
    }
}
