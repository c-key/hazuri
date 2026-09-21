<?php
declare(strict_types=1);

namespace App\Domain\Model;

use InvalidArgumentException;

/**
 * Value Object: validierte URL (beliebiges Scheme).
 */
final class Url
{
    private string $value;

    public function __construct(string $value)
    {
        $value = trim($value);
        if ($value === '' || strlen($value) > 2048) {
            throw new InvalidArgumentException('Invalid URL length');
        }
        if (!filter_var($value, FILTER_VALIDATE_URL)) {
            throw new InvalidArgumentException('Invalid URL');
        }
        $this->value = $value;
    }

    public function value(): string
    {
        return $this->value;
    }

    /**
     * Deterministischer Hash als Dateiname (sicher, kein Path-Anteil).
     */
    public function hash(): string
    {
        return hash('sha256', $this->value);
    }
}
