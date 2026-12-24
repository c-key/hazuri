<?php
declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Infrastructure\Persistence\Sqlite\Migration\MigrationRunner;
use PDO;
use RuntimeException;

final class SqliteSchemaInitializer
{
    public function initializeCollection(PDO $pdo): void
    {
        $this->initialize($pdo);
        $pdo->exec('CREATE TABLE IF NOT EXISTS collection_urls (
            collection_id TEXT NOT NULL, url_id INTEGER NOT NULL REFERENCES urls(id) ON DELETE CASCADE,
            PRIMARY KEY (collection_id, url_id))');
        $pdo->exec('CREATE TABLE IF NOT EXISTS collection_titles (
            collection_id TEXT NOT NULL, url_id INTEGER NOT NULL, title TEXT NOT NULL,
            PRIMARY KEY (collection_id, url_id),
            FOREIGN KEY (collection_id, url_id) REFERENCES collection_urls(collection_id, url_id) ON DELETE CASCADE)');
    }

    public function initializeArchiveRequests(PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE IF NOT EXISTS collection_archive_requests (
            collection_id TEXT NOT NULL, url_id INTEGER NOT NULL,
            PRIMARY KEY (collection_id, url_id),
            FOREIGN KEY (collection_id, url_id) REFERENCES collection_urls(collection_id, url_id) ON DELETE CASCADE)');
    }

    public function initializeTags(PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE IF NOT EXISTS collection_tags (
            collection_id TEXT NOT NULL, url_id INTEGER NOT NULL, tag TEXT NOT NULL,
            PRIMARY KEY (collection_id, url_id, tag),
            FOREIGN KEY (collection_id, url_id) REFERENCES collection_urls(collection_id, url_id) ON DELETE CASCADE)');
    }

    public function initialize(PDO $pdo): void
    {
        $runner = new MigrationRunner();
        $version = $runner->version($pdo);
        if (!in_array($version, [0, MigrationRunner::VERSION], true)) {
            throw new RuntimeException('Unsupported database version');
        }
        if (version_compare((string) $pdo->query('SELECT sqlite_version()')->fetchColumn(), '3.35.0', '<')) {
            throw new RuntimeException('SQLite 3.35+ required');
        }
        $tables = (int) $pdo->query("SELECT count(*) FROM sqlite_schema WHERE type='table' AND name NOT GLOB 'sqlite_*'")->fetchColumn();
        if ($version === 0 && $tables !== 0) {
            $legacy = (int) $pdo->query("SELECT count(*) FROM sqlite_schema WHERE type='table' AND name IN ('urls','user_urls')")->fetchColumn();
            if ($legacy !== 2 || $tables !== 2) {
                throw new RuntimeException('Unknown unversioned database');
            }
            $pdo->query('SELECT id,url_hash,scheme,subdomain,domain,domainendung,path,created_at FROM urls LIMIT 0')->closeCursor();
            $pdo->query('SELECT id,user_hash,token_hash,url_id,created_at FROM user_urls LIMIT 0')->closeCursor();
        }
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA journal_mode = WAL');
        $runner->migrate($pdo);
    }
}
