<?php
declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Domain\Model\ApiToken;
use App\Domain\Model\Url;
use App\Domain\Model\Username;
use App\Domain\Port\UrlRepository;
use RuntimeException;

/**
 * Adapter (Hexagonal): Datei-basierte Persistenz.
 *
 * Verzeichnis = storage/<sha256(username)>_<sha256(token)>
 * Dateiname   = sha256(url)
 *
 * Trennzeichen `_` zwischen User- und Token-Hash, da es auf allen gängigen
 * Dateisystemen (NTFS, ext*, APFS, FAT) unproblematisch ist.
 *
 * Da Username, Token und URL ausschließlich als Hex-Hash auf das Dateisystem
 * abgebildet werden, ist Directory-Injection technisch ausgeschlossen.
 * Zusätzlich erfolgt ein realpath-Containment-Check als Defense-in-Depth.
 */
final class FileSystemUrlRepository implements UrlRepository
{
    private const SEPARATOR = '_';

    private string $baseDir;

    public function __construct(string $baseDir)
    {
        if (!is_dir($baseDir)) {
            if (!mkdir($baseDir, 0775, true) && !is_dir($baseDir)) {
                throw new RuntimeException('Cannot create storage dir');
            }
        }
        $real = realpath($baseDir);
        if ($real === false) {
            throw new RuntimeException('Invalid storage dir');
        }
        $this->baseDir = $real;
    }

    public function exists(Username $user, ApiToken $token, Url $url): bool
    {
        return is_file($this->filePath($user, $token, $url));
    }

    public function save(Username $user, ApiToken $token, Url $url): void
    {
        $path = $this->filePath($user, $token, $url);
        $dir  = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create user dir');
        }
        if (file_put_contents($path, $url->value(), LOCK_EX) === false) {
            throw new RuntimeException('Cannot write file');
        }
    }

    private function filePath(Username $user, ApiToken $token, Url $url): string
    {
        // Username/Token/URL werden ausschließlich als Hex-Hash verwendet ->
        // keine Sonderzeichen, keine Pfad-Injection auf Dateisystemebene.
        $userDirName = $user->hash() . self::SEPARATOR . $token->hash();
        $candidate   = $this->baseDir . DIRECTORY_SEPARATOR
                     . $userDirName . DIRECTORY_SEPARATOR
                     . $url->hash();

        // Defense-in-depth: Verzeichnis muss innerhalb baseDir liegen.
        $userDir = $this->baseDir . DIRECTORY_SEPARATOR . $userDirName;
        if (is_dir($userDir)) {
            $realUserDir = realpath($userDir);
            if ($realUserDir === false || strncmp($realUserDir, $this->baseDir, strlen($this->baseDir)) !== 0) {
                throw new RuntimeException('Path traversal detected');
            }
        }
        return $candidate;
    }
}
