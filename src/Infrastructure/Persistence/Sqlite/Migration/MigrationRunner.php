<?php
declare(strict_types=1);
namespace App\Infrastructure\Persistence\Sqlite\Migration;

use PDO;
use RuntimeException;

/** Additive migration of the legacy urls/user_urls database. Never reconstruct missing original values. */
final class MigrationRunner
{
    public const VERSION = 1;

    public function version(PDO $db): int
    {
        return (int) $db->query('PRAGMA user_version')->fetchColumn();
    }

    public function migrate(PDO $db): void
    {
        $version = $this->version($db);
        if ($version === self::VERSION) {
            return;
        }
        if ($version !== 0) {
            throw new RuntimeException('Unsupported SQLite schema version');
        }
        $db->beginTransaction();
        try {
            $db->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS urls (
                    id INTEGER PRIMARY KEY AUTOINCREMENT, url_hash TEXT NOT NULL UNIQUE,
                    scheme TEXT NOT NULL DEFAULT '', subdomain TEXT NOT NULL DEFAULT '',
                    domain TEXT NOT NULL DEFAULT '', domainendung TEXT NOT NULL DEFAULT '', path TEXT NOT NULL DEFAULT '',
                    created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')));
                CREATE INDEX IF NOT EXISTS idx_urls_domain ON urls(domain,domainendung);
                CREATE TABLE IF NOT EXISTS user_urls (
                    id INTEGER PRIMARY KEY AUTOINCREMENT, user_hash TEXT NOT NULL, token_hash TEXT NOT NULL,
                    url_id INTEGER NOT NULL REFERENCES urls(id) ON DELETE CASCADE,
                    created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')),
                    UNIQUE(user_hash,token_hash,url_id));
                CREATE INDEX IF NOT EXISTS idx_user_urls_user_token ON user_urls(user_hash,token_hash);
                SQL);
            $db->query('SELECT id, url_hash FROM urls LIMIT 0')->closeCursor();
            $db->query('SELECT url_id, user_hash, token_hash FROM user_urls LIMIT 0')->closeCursor();
            $db->exec(<<<'SQL'
                CREATE TABLE schemes (id INTEGER PRIMARY KEY, name TEXT UNIQUE NOT NULL);
                CREATE TABLE top_level_domains (id INTEGER PRIMARY KEY, name TEXT UNIQUE NOT NULL);
                CREATE TABLE public_suffixes (id INTEGER PRIMARY KEY, suffix TEXT UNIQUE NOT NULL,
                    tld_id INTEGER NOT NULL REFERENCES top_level_domains(id));
                CREATE TABLE domains (id INTEGER PRIMARY KEY, domain_name TEXT NOT NULL,
                    public_suffix_id INTEGER NOT NULL REFERENCES public_suffixes(id), UNIQUE(domain_name,public_suffix_id));
                CREATE TABLE hosts (id INTEGER PRIMARY KEY, canonical_host TEXT NOT NULL UNIQUE,
                    host_type TEXT NOT NULL CHECK(host_type IN ('dns','local','ipv4','ipv6')),
                    domain_id INTEGER REFERENCES domains(id), subdomains TEXT);
                CREATE TABLE uris (url_id INTEGER PRIMARY KEY REFERENCES urls(id) ON DELETE CASCADE,
                    original_uri TEXT NOT NULL, scheme_id INTEGER NOT NULL REFERENCES schemes(id),
                    host_id INTEGER REFERENCES hosts(id), port INTEGER, path TEXT, query TEXT, fragment TEXT,
                    imported_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP);
                CREATE INDEX uris_host ON uris(host_id);
                CREATE INDEX uris_scheme ON uris(scheme_id);
                PRAGMA user_version=1;
                SQL);
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }
}
