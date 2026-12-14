<?php
declare(strict_types=1);

namespace App\Domain\Model;

use InvalidArgumentException;

/**
 * Value Object: validierter Username.
 * Erlaubt Unicode (inkl. Umlaute); verbietet Pfad-/Steuerzeichen.
 * Auf dem Dateisystem wird ausschließlich der Hash verwendet,
 * wodurch Directory-Injection technisch ausgeschlossen ist.
 */
final class Username
{
    private string $value;

    public function __construct(string $value)
    {
        if (!mb_check_encoding($value, 'UTF-8')) {
            throw new InvalidArgumentException('Invalid username encoding');
        }
        $len = mb_strlen($value, 'UTF-8');
        if ($len < 1 || $len > 64) {
            throw new InvalidArgumentException('Invalid username length');
        }
        // Verbiete Pfad-/Steuerzeichen und Whitespace-Ränder.
        if (preg_match('/[\/\\\\\x00-\x1F\x7F]/u', $value) === 1) {
            throw new InvalidArgumentException('Invalid username characters');
        }
        if ($value !== trim($value)) {
            throw new InvalidArgumentException('Invalid username whitespace');
        }
        if ($value === '.' || $value === '..') {
            throw new InvalidArgumentException('Invalid username');
        }
        $this->value = $value;
    }

    public function value(): string
    {
        return $this->value;
    }

    /**
     * Stabiler Hash für die Verwendung als Verzeichnisname.
     */
    public function hash(): string
    {
        return hash('sha256', $this->value);
    }
}
