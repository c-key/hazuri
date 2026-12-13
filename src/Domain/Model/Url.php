<?php
declare(strict_types=1);

namespace App\Domain\Model;

use InvalidArgumentException;

final readonly class Url
{
    private string $value;

    public function __construct(string $value)
    {
        $value = trim($value);
        if (($error = self::validate($value)) !== null) {
            throw new InvalidArgumentException($error->value);
        }
        $this->value = $value;
    }

    public static function validate(string $value): ?UrlError
    {
        $value = trim($value);
        if ($value === '' || strlen($value) > 2048) {
            return UrlError::InvalidLength;
        }
        if (strncasecmp($value, 'file:', 5) === 0) {
            return UrlError::UnsupportedScheme;
        }
        return filter_var($value, FILTER_VALIDATE_URL) === false ? UrlError::InvalidSyntax : null;
    }

    public function value(): string
    {
        return $this->value;
    }

    public function hash(): string
    {
        return hash('sha256', $this->value);
    }
}
