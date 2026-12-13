<?php
declare(strict_types=1);

namespace App\Config;

use InvalidArgumentException;

/**
 * Kapselt sämtliche Konfigurationswerte der Anwendung als immutables Value Object.
 *
 * Wird in `config/container.php` einmalig aus `config/config.php` erzeugt
 * und über den DI-Container den Consumern zur Verfügung gestellt. So bleibt
 * die Composition Root frei von rohem Array-Zugriff (`$config['...']`).
 *
 * todo: liefert auch die pfade für den urls unterordner
 * und dem db speicherort
 */
final class AppConfig
{
    private string $storageDir;
    private string $logDir;

    public function __construct(string $storageDir, ?string $logDir = null)
    {
        $storageDir = rtrim($storageDir, DIRECTORY_SEPARATOR . '/');
        if ($storageDir === '') {
            throw new InvalidArgumentException('storage_dir must not be empty');
        }
        $this->storageDir = $storageDir;
        $this->logDir     = $logDir !== null && $logDir !== ''
            ? rtrim($logDir, DIRECTORY_SEPARATOR . '/')
            : $storageDir . DIRECTORY_SEPARATOR . 'logs';
    }

    /**
     * Erzeugt eine Instanz aus dem in `config/config.php` gelieferten Array.
     *
     * @param array<string, mixed> $config
     */
    public static function fromArray(array $config): self
    {
        if (!isset($config['storage_dir']) || !is_string($config['storage_dir'])) {
            throw new InvalidArgumentException('Missing or invalid "storage_dir" in config');
        }
        $logDir = isset($config['log_dir']) && is_string($config['log_dir'])
            ? $config['log_dir']
            : null;

        return new self($config['storage_dir'], $logDir);
    }

    public function storageDir(): string
    {
        return $this->storageDir;
    }

    public function logDir(): string
    {
        return $this->logDir;
    }
}
