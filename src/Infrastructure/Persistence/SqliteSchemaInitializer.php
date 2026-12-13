<?php
declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use PDO;

/**
 * Erstellt bzw. migriert das SQLite-Schema, das von
 * {@see SqliteUrlStore} verwendet wird.
 *
 * Bewusst als eigene Klasse ausgelagert (Single Responsibility): der
 * Store kümmert sich nur um Persistenz-Operationen, während dieser
 * Initializer die DDL-Definitionen (Tabellen, Indizes, Pragmas) kapselt.
 * Alle Statements sind idempotent (`CREATE TABLE IF NOT EXISTS`,
 * `CREATE INDEX IF NOT EXISTS`) und Turso/libSQL-kompatibel.
 *
 * Schema:
 *  - `urls(id, url_hash UNIQUE, scheme, subdomain, domain, domainendung,
 *    path, created_at)` — normalisierte URL-Bestandteile, deduplizert
 *    über `url_hash`.
 *  - `user_urls(id, user_hash, token_hash, url_id, created_at,
 *    UNIQUE(user_hash, token_hash, url_id))` — Zuordnung User/Token → URL.
 */
final class SqliteSchemaInitializer
{
    /**
     * Wendet Pragmas und legt Tabellen/Indizes an, falls noch nicht
     * vorhanden. Kann gefahrlos mehrfach aufgerufen werden.
     */
    public function initialize(PDO $pdo): void
    {
        // Empfohlene Pragmas; für Turso-Kompatibilität nicht schädlich.
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA foreign_keys = ON');

        // Normalisierte URL-Tabelle: identische URLs (gleicher url_hash) werden
        // nur einmal gespeichert, unabhängig davon, welcher User sie importiert.
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS urls (
                id            INTEGER PRIMARY KEY AUTOINCREMENT,
                url_hash      TEXT NOT NULL UNIQUE,
                scheme        TEXT NOT NULL DEFAULT '',
                subdomain     TEXT NOT NULL DEFAULT '',
                domain        TEXT NOT NULL DEFAULT '',
                domainendung  TEXT NOT NULL DEFAULT '',
                path          TEXT NOT NULL DEFAULT '',
                created_at    TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now'))
            )
        SQL);
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_urls_domain ON urls(domain, domainendung)');

        // Zuordnung (user_hash, token_hash) -> url_id, ebenfalls dedupliziert.
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS user_urls (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                user_hash   TEXT NOT NULL,
                token_hash  TEXT NOT NULL,
                url_id      INTEGER NOT NULL,
                created_at  TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
                UNIQUE(user_hash, token_hash, url_id),
                FOREIGN KEY (url_id) REFERENCES urls(id) ON DELETE CASCADE
            )
        SQL);
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_user_urls_user_token ON user_urls(user_hash, token_hash)');
    }
}
