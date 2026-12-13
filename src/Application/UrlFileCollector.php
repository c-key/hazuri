<?php
declare(strict_types=1);

namespace App\Application;

use App\Config\AppConfig;
use IteratorAggregate;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Traversable;

/**
 * Sammelt alle noch zu importierenden URL-Dateien **aller** Benutzer unter
 * `baseDir` zusammen und stellt sie **lazy** als Iterator von {@see UrlFile}
 * bereit.
 *
 * Bewusst als eigene Klasse ausgelagert (Single Responsibility): der
 * {@see ImportUrlsService} kümmert sich nur noch um die Verarbeitung einer
 * einzelnen Datei (Rename-Handshake, Lesen, Persistieren), während dieser
 * Collector das Zusammensammeln (Verzeichnis-Scan, Filterung, Recovery
 * verwaister `.processing`-Dateien) kapselt.
 *
 * Da als Generator implementiert, werden die Verzeichnisse erst beim
 * Iterieren durchlaufen — der Aufrufer kann die Iteration jederzeit (z.B.
 * bei Erreichen von `max_execution_time`) abbrechen, ohne dass unnötig alle
 * Dateien vorab in den Speicher geladen werden.
 *
 * Ausgeschlossen werden Dateien mit Endung `.done` (bereits importiert) und
 * `.processing` (aktuell in Arbeit); Letztere werden — sofern verwaist — vor
 * dem Überspringen wiederhergestellt, damit sie in einem Folgelauf erneut
 * aufgegriffen werden.
 *
 * @implements IteratorAggregate<int, UrlFile>
 */
final class UrlFileCollector implements IteratorAggregate
{
    /** Hex-Länge eines sha256-Hashs. */
    private const HASH_LEN = 64;

    /** Endung für Dateien, die aktuell verarbeitet werden. */
    public const EXT_PROCESSING = '.processing';

    /** Endung für Dateien, deren Import erfolgreich abgeschlossen wurde. */
    public const EXT_DONE = '.done';

    /**
     * Maximales Alter (in Sekunden) einer `.processing`-Datei, bevor sie
     * als verwaist gilt und die Endung entfernt wird, damit die Datei im
     * nächsten Lauf erneut verarbeitet werden kann. Aktuell: 3 Tage.
     */
    private const PROCESSING_STALE_SECONDS = 3 * 24 * 60 * 60;

    private string $baseDir;
    private LoggerInterface $logger;
    private AppConfig $config;

    /**
     * Anzahl der beim (lazy) Iterieren durchlaufenen User-Verzeichnisse.
     * Wird während der Iteration fortlaufend hochgezählt und spiegelt daher
     * den Fortschritt wider, wenn die Iteration vorzeitig abgebrochen wird.
     */
    private int $users = 0;

    public function __construct(string $baseDir, ?LoggerInterface $logger = null, ?AppConfig $config = null)
    {
        $this->baseDir = rtrim($baseDir, DIRECTORY_SEPARATOR . '/');
        $this->logger  = $logger ?? new NullLogger();
        $this->config  = $config ?? new AppConfig($this->baseDir);
    }

    /**
     * Anzahl der bislang durchlaufenen User-Verzeichnisse. Erst nach
     * (teilweisem) Iterieren aussagekräftig.
     */
    public function users(): int
    {
        return $this->users;
    }

    /**
     * @return Traversable<int, UrlFile>
     */
    public function getIterator(): Traversable
    {
        $this->users = 0;

        if (!is_dir($this->baseDir)) {
            return;
        }

        foreach ($this->names($this->baseDir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            // Erwartet: <userhash>_<tokenhash> (64 + 1 + 64 = 129 Zeichen)
            if (strlen($entry) !== self::HASH_LEN * 2 + 1 || $entry[self::HASH_LEN] !== '_') {
                continue;
            }
            $userDir = $this->baseDir . DIRECTORY_SEPARATOR . $entry;
            if (!is_dir($userDir)) {
                continue;
            }

            $userHash  = substr($entry, 0, self::HASH_LEN);
            $tokenHash = substr($entry, self::HASH_LEN + 1);

            $this->users++;

            yield from $this->collectUserFiles($userDir, $userHash, $tokenHash);
        }
    }

    /**
     * Liefert die zu importierenden Dateien eines einzelnen User-Verzeichnisses.
     *
     * @return Traversable<int, UrlFile>
     */
    private function collectUserFiles(string $userDir, string $userHash, string $tokenHash): Traversable
    {
        // URLs liegen im Unterordner `urls/` (siehe FileSystemUrlRepository);
        // der Name des Unterordners wird von {@see AppConfig} geliefert.
        $urlsDir = $userDir . DIRECTORY_SEPARATOR . $this->config->urlsSubdir();
        if (!is_dir($urlsDir)) {
            return;
        }
        if (is_link($urlsDir) || is_link($userDir)) {
            return;
        }
        foreach ($this->names($urlsDir) as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }

            $path = $urlsDir . DIRECTORY_SEPARATOR . $file;
            if (!is_file($path)) {
                continue;
            }

            // Bereits abgeschlossene Dateien niemals erneut verarbeiten.
            if ($this->hasExt($file, self::EXT_DONE)) {
                continue;
            }
            // Dateien, die als `in Arbeit` markiert sind, ebenfalls überspringen
            // (paralleler Import oder Rest aus früherem Lauf). Ausnahme:
            // ist die Datei älter als PROCESSING_STALE_SECONDS, gilt sie
            // als verwaist -> `.processing`-Endung entfernen, damit sie im
            // nächsten Lauf erneut verarbeitet werden kann.
            if ($this->hasExt($file, self::EXT_PROCESSING)) {
                $this->recoverStaleProcessing($path);
                continue;
            }

            yield new UrlFile($userHash, $tokenHash, $path);
        }
    }

    /**
     * Prüft, ob ein Dateiname mit einer bestimmten Endung endet.
     */
    private function names(string $dir): Traversable
    {
        $handle = opendir($dir);
        if (!$handle) {
            throw new \RuntimeException('Cannot read storage directory');
        }
        try {
            while (($name = readdir($handle)) !== false) {
                if ($name !== '.' && $name !== '..' && !is_link($dir . DIRECTORY_SEPARATOR . $name)) {
                    yield $name;
                }
            }
        } finally {
            closedir($handle);
        }
    }

    private function hasExt(string $file, string $ext): bool
    {
        return substr($file, -strlen($ext)) === $ext;
    }

    /**
     * Entfernt die `.processing`-Endung, wenn die Datei seit mehr als
     * {@see self::PROCESSING_STALE_SECONDS} Sekunden nicht mehr modifiziert
     * wurde (verwaistes Ergebnis eines abgebrochenen Laufs).
     */
    private function recoverStaleProcessing(string $processingPath): void
    {
        $mtime = @filemtime($processingPath);
        if ($mtime === false) {
            return;
        }
        if ((time() - $mtime) < self::PROCESSING_STALE_SECONDS) {
            return;
        }

        // Ursprünglichen Pfad ohne `.processing`-Suffix wiederherstellen.
        $originalPath = substr($processingPath, 0, -strlen(self::EXT_PROCESSING));
        if ($originalPath === '' || file_exists($originalPath)) {
            // Kollision: Original existiert bereits -> nicht überschreiben.
            return;
        }
        if (!@rename($processingPath, $originalPath)) {
            $this->logger->warning('Cannot recover stale processing file', [
                'path' => $processingPath,
            ]);
            return;
        }
        $this->logger->info('Recovered stale processing file', [
            'path' => $originalPath,
        ]);
    }
}
