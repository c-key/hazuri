<?php
declare(strict_types=1);

namespace App\Domain\Model;

use InvalidArgumentException;

/**
 * Value Object: API-Token eines Benutzers.
 * Auf dem Dateisystem wird ausschließlich der SHA-256-Hash verwendet,
 * sodass der Klartext-Token nie als Pfadbestandteil erscheint.
 */
final class ApiToken
{
    private string $value;

    public function __debugInfo(): array
    {
        return ['value' => '[redacted]'];
    }

    public function __serialize(): array
    {
        throw new \LogicException('Tokens cannot be serialized');
    }

    public function __construct(#[\SensitiveParameter] string $value)
    {
        $len = strlen($value);
        if ($len < 1 || $len > 512) {
            throw new InvalidArgumentException('Invalid token length');
        }
        // Verbiete Steuerzeichen/Whitespace im Token.
        if (preg_match('/[\x00-\x20\x7F]/', $value) === 1) {
            throw new InvalidArgumentException('Invalid token characters');
        }
        $this->value = $value;
    }

    public function value(): string
    {
        return $this->value;
    }

    /**
     * Stabiler Hash für die Verwendung als Pfadbestandteil.
     */
    public function hash(): string
    {
        return hash('sha256', $this->value);
    }
}
