<?php
declare(strict_types=1);

namespace App\Application;

/**
 * Mutable Value Object: sammelt die Statistik eines Import-Laufs von
 * {@see ImportUrlsService}.
 *
 * Bewusst als eigene Klasse ausgelagert (statt eines rohen Arrays), damit
 * die Semantik der Zähler explizit ist, Aufrufer typsicher darauf zugreifen
 * können und Erweiterungen (weitere Zähler/Metriken) keinen Schleiereffekt
 * auf Aufrufer-Code haben.
 */
final class ImportStats
{
    private int $imported = 0;
    private int $skipped  = 0;
    private int $failed   = 0;
    private int $users    = 0;
    private bool $maxExecutionTime = false;

    public function incImported(): void
    {
        $this->imported++;
    }

    public function incSkipped(): void
    {
        $this->skipped++;
    }

    public function incFailed(): void
    {
        $this->failed++;
    }

    public function incUsers(): void
    {
        $this->users++;
    }

    /**
     * Markiert den Lauf als vor Erreichen von `max_execution_time`
     * (mit Sicherheitsmarge) abgebrochen. Kein Fehlerzustand, sondern
     * ein reguläres Signal, dass ein Folgelauf noch offene Dateien
     * verarbeiten sollte.
     */
    public function markMaxExecutionTime(): void
    {
        $this->maxExecutionTime = true;
    }

    public function imported(): int
    {
        return $this->imported;
    }

    public function skipped(): int
    {
        return $this->skipped;
    }

    public function failed(): int
    {
        return $this->failed;
    }

    public function users(): int
    {
        return $this->users;
    }

    public function maxExecutionTime(): bool
    {
        return $this->maxExecutionTime;
    }

    /**
     * @return array{imported:int, skipped:int, failed:int, users:int, max_execution_time:bool}
     */
    public function toArray(): array
    {
        return [
            'imported'           => $this->imported,
            'skipped'            => $this->skipped,
            'failed'             => $this->failed,
            'users'              => $this->users,
            'max_execution_time' => $this->maxExecutionTime,
        ];
    }
}
