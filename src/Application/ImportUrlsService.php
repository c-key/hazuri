<?php
declare(strict_types=1);

namespace App\Application;

use App\Domain\Model\Url;
use App\Domain\Port\UrlStore;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Application Service / Use Case: durchläuft alle lokal gespeicherten
 * URL-Dateien **aller** Benutzer unter `storage_dir` (Verzeichnisse im
 * Format `<userhash>_<tokenhash>`), überträgt sie in den {@see UrlStore}
 * (pro User eine eigene SQLite-DB) und markiert die Datei nach
 * erfolgreichem Insert mit der Endung `.done`.
 *
 * Ablauf pro Datei (zweiphasiges Rename):
 *  1. Datei wird in `<name>.processing` umbenannt — signalisiert, dass sie
 *     gerade bearbeitet wird und beim parallelen/erneuten Lauf nicht
 *     nochmals aufgegriffen werden soll.
 *  2. Nach erfolgreichem Insert (bzw. bereits vorhandenem Datensatz) wird
 *     sie in `<name>.done` umbenannt und beim nächsten Import ignoriert.
 *
 * Dateien mit `.done`-Endung werden übersprungen, Dateien mit
 * `.processing`-Endung ebenfalls (könnten aktuell noch in Arbeit sein).
 *
 * `max_execution_time` (php.ini) wird beachtet: bricht der Job kurz vor
 * dem Limit sauber ab (Sicherheitsmarge), damit angefangene Dateien
 * konsistent bleiben. Ein erneuter Aufruf setzt den Import fort.
 *
 * Rückgabewert liefert Import-Statistik.
 *
 * TODO: url file processor um die Dateien zusammen zu sammeln
 *
 */
final class ImportUrlsService
{
    /** Hex-Länge eines sha256-Hashs. */
    private const HASH_LEN = 64;

    /** Sicherheitsmarge in Sekunden vor `max_execution_time`. */
    private const TIME_SAFETY_MARGIN = 2.0;

    /** Endung für Dateien, die aktuell verarbeitet werden. */
    private const EXT_PROCESSING = '.processing';

    /** Endung für Dateien, deren Import erfolgreich abgeschlossen wurde. */
    private const EXT_DONE = '.done';

    /**
     * Maximales Alter (in Sekunden) einer `.processing`-Datei, bevor sie
     * als verwaist gilt und die Endung entfernt wird, damit die Datei im
     * nächsten Lauf erneut verarbeitet werden kann. Aktuell: 3 Tage.
     */
    private const PROCESSING_STALE_SECONDS = 3 * 24 * 60 * 60;

    private string $baseDir;
    private UrlStore $store;
    private LoggerInterface $logger;

    public function __construct(string $baseDir, UrlStore $store, ?LoggerInterface $logger = null)
    {
        $this->baseDir = rtrim($baseDir, DIRECTORY_SEPARATOR . '/');
        $this->store   = $store;
        $this->logger  = $logger ?? new NullLogger();
    }

    /**
     * @return array{imported:int, skipped:int, failed:int, users:int, max_execution_time:bool}
     */
    public function import(): array
    {
        $stats = new ImportStats();

        if (!is_dir($this->baseDir)) {
            return $stats->toArray();
        }

        $entries = @scandir($this->baseDir);
        if ($entries === false) {
            return $stats->toArray();
        }

        $deadline = $this->computeDeadline();
        $startedAt = microtime(true);

        foreach ($entries as $entry) {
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

            $stats->incUsers();

            if ($this->deadlineReached($deadline)) {
                $stats->markMaxExecutionTime();
                break;
            }

            $this->importUserDir($userDir, $userHash, $tokenHash, $stats, $deadline);

            if ($stats->maxExecutionTime()) {
                break;
            }
        }

        $this->logger->info('Import finished', [
            'stats'    => $stats->toArray(),
            'duration' => round(microtime(true) - $startedAt, 3),
        ]);

        return $stats->toArray();
    }

    private function importUserDir(
        string $userDir,
        string $userHash,
        string $tokenHash,
        ImportStats $stats,
        ?float $deadline
    ): void {
        // URLs liegen im Unterordner `urls/` (siehe FileSystemUrlRepository).
        $urlsDir = $userDir . DIRECTORY_SEPARATOR . 'urls';
        if (!is_dir($urlsDir)) {
            return;
        }
        $files = @scandir($urlsDir);
        if ($files === false) {
            return;
        }

        foreach ($files as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }

            if ($this->deadlineReached($deadline)) {
                $stats->markMaxExecutionTime();
                return;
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

            // Phase 1: Datei als `in Bearbeitung` markieren.
            $processingPath = $path . self::EXT_PROCESSING;
            if (!@rename($path, $processingPath)) {
                $stats->incFailed();
                $this->logger->warning('Cannot mark url file as processing', ['path' => $path]);
                continue;
            }

            $raw = @file_get_contents($processingPath);
            if ($raw === false) {
                $stats->incFailed();
                $this->logger->warning('Cannot read url file', ['path' => $processingPath]);
                continue;
            }

            try {
                $url = new Url($raw);
            } catch (InvalidArgumentException $e) {
                $stats->incFailed();
                $this->logger->warning('Invalid url in file', [
                    'path'  => $processingPath,
                    'error' => $e->getMessage(),
                ]);
                continue;
            }

            try {
                $inserted = $this->store->storeByHash($userHash, $tokenHash, $url);
            } catch (\Throwable $e) {
                $stats->incFailed();
                $this->logger->error('Cannot store url', [
                    'path'  => $processingPath,
                    'error' => $e->getMessage(),
                ]);
                continue;
            }

            if ($inserted) {
                $stats->incImported();
            } else {
                $stats->incSkipped();
            }

            // Phase 2: Nach erfolgreicher Übertragung (neu ODER bereits vorhanden)
            // Datei als abgeschlossen markieren, damit sie nicht erneut verarbeitet wird.
            $donePath = $path . self::EXT_DONE;
            if (!@rename($processingPath, $donePath)) {
                $this->logger->warning('Cannot mark url file as done after import', [
                    'path' => $processingPath,
                ]);
            }
        }
    }

    /**
     * Ermittelt den absoluten Zeitpunkt (microtime), an dem der Import
     * spätestens beendet sein muss. Berücksichtigt `max_execution_time`
     * abzüglich einer Sicherheitsmarge. Gibt `null` zurück, wenn kein
     * Limit konfiguriert ist (`0` = unbegrenzt, z.B. CLI).
     */
    private function computeDeadline(): ?float
    {
        $max = (int)ini_get('max_execution_time');
        if ($max <= 0) {
            return null;
        }
        // Versuch, PHPs Timer zurückzusetzen — greift nur, wenn nicht im safe/strict mode.
        @set_time_limit($max);

        $budget = (float)$max - self::TIME_SAFETY_MARGIN;
        if ($budget <= 0.0) {
            $budget = (float)$max / 2.0;
        }
        return microtime(true) + $budget;
    }

    private function deadlineReached(?float $deadline): bool
    {
        return $deadline !== null && microtime(true) >= $deadline;
    }

    /**
     * Prüft, ob ein Dateiname mit einer bestimmten Endung endet.
     */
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
