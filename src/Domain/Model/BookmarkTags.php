<?php
declare(strict_types=1);

namespace App\Domain\Model;

final readonly class BookmarkTags
{
    /** @var list<string> */
    public array $values;

    public function __construct(array $values)
    {
        if (!array_is_list($values) || count($values) > 20) {
            throw new \InvalidArgumentException('Expected a list of at most 20 tags');
        }
        $tags = [];
        foreach ($values as $value) {
            if (!is_string($value) || strlen($value) > 64 || preg_match('/\A[^,\p{C}]+\z/u', $value) !== 1 || trim($value) === '') {
                throw new \InvalidArgumentException('Invalid tag');
            }
            $value = trim($value);
            $tags[mb_strtolower($value, 'UTF-8')] ??= $value;
        }
        $this->values = array_values($tags);
    }
}
