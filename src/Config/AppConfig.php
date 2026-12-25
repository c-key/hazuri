<?php
declare(strict_types=1);

namespace App\Config;

use App\Domain\Model\CollectionId;
use InvalidArgumentException;

/**
 * Kapselt sämtliche Konfigurationswerte der Anwendung als immutables Value Object.
 *
 * Wird in `config/container.php` einmalig aus `config/config.php` erzeugt
 * und über den DI-Container den Consumern zur Verfügung gestellt. So bleibt
 * die Composition Root frei von rohem Array-Zugriff (`$config['...']`).
 *
 * Neben den Basisverzeichnissen (`storage_dir`, `log_dir`) ist `AppConfig`
 * auch die zentrale Quelle für die pro-User abgeleiteten Pfade:
 *  - der `urls`-Unterordner, in dem die Link-Dateien eines Users liegen
 *    ({@see \App\Infrastructure\Persistence\FileSystemUrlRepository}), sowie
 *  - der Speicherort der pro-User SQLite-DB
 *    ({@see \App\Infrastructure\Persistence\SqliteUrlStore}).
 *
 * Verzeichnisschema:
 *   <storageDir>/<userhash>_<tokenhash>/<urls-subdir>/<urlhash>
 *   <storageDir>/<userhash>_<tokenhash>/<db-filename>
 */
final class AppConfig
{
    /** Default-Name des Unterordners, in dem die Link-Dateien eines Users liegen. */
    private const DEFAULT_URLS_SUBDIR = 'urls';

    /** Default-Dateiname der pro-User SQLite-DB. */
    private const DEFAULT_DB_FILENAME = 'db.sqlite';

    /** Trennzeichen zwischen User- und Token-Hash im Verzeichnisnamen. */
    private const USER_DIR_SEPARATOR = '_';

    private string $storageDir;
    private string $logDir;
    private string $urlsSubdir;
    private string $dbFilename;

    public function __construct(
        string $storageDir,
        ?string $logDir = null,
        string $urlsSubdir = self::DEFAULT_URLS_SUBDIR,
        string $dbFilename = self::DEFAULT_DB_FILENAME,
        public readonly ?string $collectionRegistryPath = null,
        public readonly bool $archiveDispatchEnabled = false,
    ) {
        if ($collectionRegistryPath !== null && (!str_starts_with($collectionRegistryPath, '/') || str_contains($collectionRegistryPath, "\0"))) {
            throw new InvalidArgumentException('collection_registry_path must be absolute');
        }
        $storageDir = rtrim($storageDir, DIRECTORY_SEPARATOR . '/');
        if ($storageDir === '') {
            throw new InvalidArgumentException('storage_dir must not be empty');
        }
        $this->storageDir = $storageDir;
        $this->logDir     = $logDir !== null && $logDir !== ''
            ? rtrim($logDir, DIRECTORY_SEPARATOR . '/')
            : $storageDir . DIRECTORY_SEPARATOR . 'logs';

        foreach ([$urlsSubdir, $dbFilename] as $name) {
            if ($name === '' || $name[0] === '.' || strpbrk($name, "/\\\0") !== false) {
                throw new InvalidArgumentException('Expected a single non-hidden path component');
            }
        }
        if ($urlsSubdir === $dbFilename) {
            throw new InvalidArgumentException('Conflicting storage paths');
        }
        if ($urlsSubdir === '') {
            throw new InvalidArgumentException('urls_subdir must not be empty');
        }
        $this->urlsSubdir = $urlsSubdir;

        $dbFilename = trim($dbFilename, DIRECTORY_SEPARATOR . '/');
        if ($dbFilename === '') {
            throw new InvalidArgumentException('db_filename must not be empty');
        }
        $this->dbFilename = $dbFilename;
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
        $urlsSubdir = isset($config['urls_subdir']) && is_string($config['urls_subdir'])
            ? $config['urls_subdir']
            : self::DEFAULT_URLS_SUBDIR;
        $dbFilename = isset($config['db_filename']) && is_string($config['db_filename'])
            ? $config['db_filename']
            : self::DEFAULT_DB_FILENAME;

        $registry = $config['collection_registry_path'] ?? null;
        if ($registry !== null && !is_string($registry)) {
            throw new InvalidArgumentException('Invalid collection_registry_path');
        }
        $dispatch = $config['archive_dispatch_enabled'] ?? false;
        if (!is_bool($dispatch)) {
            throw new InvalidArgumentException('Archive dispatch requires explicit boolean opt-in');
        }
        return new self($config['storage_dir'], $logDir, $urlsSubdir, $dbFilename, $registry, $dispatch);
    }

    public function collectionDir(CollectionId $id): string
    {
        return $this->storageDir . '/collection-' . $id->value;
    }

    public function storageDir(): string
    {
        return $this->storageDir;
    }

    public function logDir(): string
    {
        return $this->logDir;
    }

    /**
     * Name des Unterordners (relativ zum User-Verzeichnis), in dem die
     * Link-Dateien eines Users abgelegt werden (z.B. `urls`).
     */
    public function urlsSubdir(): string
    {
        return $this->urlsSubdir;
    }

    /**
     * Dateiname der pro-User SQLite-DB (z.B. `db.sqlite`).
     */
    public function dbFilename(): string
    {
        return $this->dbFilename;
    }

    /**
     * Verzeichnisname eines Users: `<userHash>_<tokenHash>`.
     */
    public function userDirName(string $userHash, string $tokenHash): string
    {
        return $userHash . self::USER_DIR_SEPARATOR . $tokenHash;
    }

    /**
     * Absoluter Pfad zum User-Verzeichnis:
     * `<storageDir>/<userHash>_<tokenHash>`.
     */
    public function userDir(string $userHash, string $tokenHash): string
    {
        return $this->storageDir . DIRECTORY_SEPARATOR . $this->userDirName($userHash, $tokenHash);
    }

    /**
     * Absoluter Pfad zum `urls`-Unterordner eines Users:
     * `<storageDir>/<userHash>_<tokenHash>/<urls-subdir>`.
     */
    public function urlsDir(string $userHash, string $tokenHash): string
    {
        return $this->userDir($userHash, $tokenHash) . DIRECTORY_SEPARATOR . $this->urlsSubdir;
    }

    /**
     * Absoluter Pfad zur pro-User SQLite-DB:
     * `<storageDir>/<userHash>_<tokenHash>/<db-filename>`.
     */
    public function dbPath(string $userHash, string $tokenHash): string
    {
        return $this->userDir($userHash, $tokenHash) . DIRECTORY_SEPARATOR . $this->dbFilename;
    }
}
