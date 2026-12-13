<?php
declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Config\AppConfig;
use App\Domain\Model\ApiToken;
use App\Domain\Model\Url;
use App\Domain\Model\Username;
use App\Domain\Port\UrlRepository;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * Adapter (Hexagonal): Datei-basierte Persistenz.
 *
 * Verzeichnis = storage/<sha256(username)>_<sha256(token)>/urls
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
    private string $baseDir;
    private LoggerInterface $logger;
    private AppConfig $config;

    public function __construct(string $baseDir, ?LoggerInterface $logger = null, ?AppConfig $config = null)
    {
        $this->logger = $logger ?? new NullLogger();
        $this->config = $config ?? new AppConfig($baseDir);
        if (!is_dir($baseDir)) {
            if (!mkdir($baseDir, 0775, true) && !is_dir($baseDir)) {
                $this->logger->error('Cannot create storage dir', ['baseDir' => $baseDir]);
                throw new RuntimeException('Cannot create storage dir');
            }
            $this->logger->info('Created storage dir', ['baseDir' => $baseDir]);
        }
        $real = realpath($baseDir);
        if ($real === false) {
            $this->logger->error('Invalid storage dir (realpath failed)', ['baseDir' => $baseDir]);
            throw new RuntimeException('Invalid storage dir');
        }
        $this->baseDir = $real;
    }

    public function exists(Username $user, ApiToken $token, Url $url): bool
    {
        $path = $this->filePath($user, $token, $url);
        return is_file($path) || is_file($path . '.processing') || is_file($path . '.done');
    }

    public function save(Username $user, ApiToken $token, Url $url): void
    {
        $path = $this->filePath($user, $token, $url);
        $dir  = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            $this->logger->error('Cannot create user dir', [
                'user' => $user->hash(),
                'dir'  => $dir,
            ]);
            throw new RuntimeException('Cannot create user dir');
        }
        if (file_put_contents($path, $url->value(), LOCK_EX) === false) {
            $this->logger->error('Cannot write url file', [
                'user'    => $user->hash(),
                'urlHash' => $url->hash(),
                'path'    => $path,
            ]);
            throw new RuntimeException('Cannot write file');
        }
        $this->logger->info('URL stored', [
            'user'    => $user->hash(),
            'urlHash' => $url->hash(),
        ]);
    }

    private function filePath(Username $user, ApiToken $token, Url $url): string
    {
        // Username/Token/URL werden ausschließlich als Hex-Hash verwendet ->
        // keine Sonderzeichen, keine Pfad-Injection auf Dateisystemebene.
        // Der `urls`-Unterordner-Name wird von {@see AppConfig} geliefert.
        $userDirName = $this->config->userDirName($user->hash(), $token->hash());
        $candidate   = $this->baseDir . DIRECTORY_SEPARATOR
                     . $userDirName . DIRECTORY_SEPARATOR
                     . $this->config->urlsSubdir() . DIRECTORY_SEPARATOR
                     . $url->hash();

        // Defense-in-depth: Verzeichnis muss innerhalb baseDir liegen.
        $userDir = $this->baseDir . DIRECTORY_SEPARATOR . $userDirName;
        if (is_dir($userDir)) {
            $realUserDir = realpath($userDir);
            if ($realUserDir === false || strncmp($realUserDir, $this->baseDir, strlen($this->baseDir)) !== 0) {
                $this->logger->warning('Path traversal attempt detected', [
                    'userDir'     => $userDir,
                    'realUserDir' => $realUserDir,
                    'baseDir'     => $this->baseDir,
                ]);
                throw new RuntimeException('Path traversal detected');
            }
        }
        return $candidate;
    }
}
