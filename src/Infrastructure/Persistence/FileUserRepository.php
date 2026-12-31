<?php
declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Domain\Port\UserRepository;

/**
 * Adapter: User-/Token-Verwaltung auf dem Dateisystem.
 *
 * Benutzer und ihre API-Tokens werden manuell angelegt, indem unter
 * `storage_dir` ein Verzeichnis im Format `<userhash>_<tokenhash>`
 * erstellt wird. Beide Hashes sind sha256 (Hex, 64 Zeichen).
 *
 * Beispiel:
 *   storage/3f5b...e9c1_a1b2...77ff/
 *
 * Dieses Repository ist read-only: es prüft lediglich, ob für eine
 * gegebene Kombination aus Username und Token-Klartext ein passendes
 * Verzeichnis existiert. Das Anlegen/Entfernen erfolgt manuell durch
 * den Betreiber (z.B. via mkdir).
 */
final class FileUserRepository implements UserRepository
{
    private const SEPARATOR = '_';
    private const HASH_ALGO = 'sha256';
    /** Hex-Länge eines sha256-Hashs. */
    private const HASH_LEN  = 64;

    private string $baseDir;

    public function __construct(string $baseDir)
    {
        $this->baseDir = rtrim($baseDir, DIRECTORY_SEPARATOR . '/');
    }

    /**
     * Prüft, ob für (Username, Token-Klartext) ein Verzeichnis existiert.
     */
    #[\Override]
    public function verify(string $username, string $token): bool
    {
        if ($username === '' || $token === '') {
            return false;
        }
        $dirName = hash(self::HASH_ALGO, $username)
            . self::SEPARATOR
            . hash(self::HASH_ALGO, $token);

        $dir = $this->baseDir . DIRECTORY_SEPARATOR . $dirName;
        return !is_link($this->baseDir) && !is_link($dir) && is_dir($dir);
    }

    /**
     * Prüft, ob unter `storage_dir` ein Verzeichnis mit `<userhash>_*`
     * existiert (Benutzer ist registriert, unabhängig vom Token).
     */
    #[\Override]
    public function hasUser(string $username): bool
    {
        if ($username === '' || !is_dir($this->baseDir)) {
            return false;
        }
        $userHash = hash(self::HASH_ALGO, $username);
        $prefix   = $userHash . self::SEPARATOR;

        $entries = @scandir($this->baseDir);
        if ($entries === false) {
            return false;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (strncmp($entry, $prefix, strlen($prefix)) === 0
                && strlen($entry) === self::HASH_LEN * 2 + 1
                && is_dir($this->baseDir . DIRECTORY_SEPARATOR . $entry)
            ) {
                return true;
            }
        }
        return false;
    }
}
