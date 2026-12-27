<?php
declare(strict_types=1);

use App\Application\ProcessArchiveJob;
use App\Bootstrap;
use App\Config\AppConfig;
use App\Domain\Model\CollectionId;
use App\Domain\Port\UrlStore;
use App\Infrastructure\Archive\{WaybackClient, WaybackHttpTransport};
use App\Infrastructure\Persistence\Sqlite\ArchiveThrottle;
use App\Infrastructure\Persistence\{CredentialRegistryFile, SqliteUrlStore};

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
ini_set('display_errors', '0');
ini_set('log_errors', '0');
$argv = $_SERVER['argv'] ?? [];
if (count($argv) !== 3 || $argv[1] !== '--once') {
    fwrite(STDERR, "Usage: php bin/wayback-worker.php --once COLLECTION_ID\n");
    exit(2);
}

try {
    umask(0077);
    $root = dirname(__DIR__);
    require $root . '/vendor/autoload.php';
    $id = new CollectionId($argv[2]);
    $container = (new Bootstrap($root))->buildContainer();
    $config = $container->get(AppConfig::class);
    if (!$config->archiveDispatchEnabled || $config->collectionRegistryPath === null) {
        throw new RuntimeException('Wayback dispatch disabled or registry unavailable');
    }
    $activeCollection = array_any(
        (new CredentialRegistryFile($config->collectionRegistryPath))->read(),
        static fn (array $binding): bool => $binding['active'] && $binding['collectionId'] === $id->value,
    );
    if (!$activeCollection) {
        throw new RuntimeException('No active registry binding for the collection');
    }
    $access = getenv('HAZURI_WAYBACK_ACCESS_KEY');
    $waybackSecretKey = getenv('HAZURI_WAYBACK_SECRET_KEY');
    if ($access === false || $access === '' || $waybackSecretKey === false || $waybackSecretKey === '') {
        throw new RuntimeException('Wayback credentials unavailable');
    }
    $client = new WaybackClient('LOW ' . $access . ':' . $waybackSecretKey, (new WaybackHttpTransport())(...));
    $storage = $config->storageDir();
    $lockPath = $storage . '/.wayback.lock';
    if (!is_dir($storage) || is_link($storage)) {
        throw new RuntimeException('Wayback storage unavailable');
    }
    clearstatcache(true, $lockPath);
    $before = @lstat($lockPath);
    if ($before !== false && !CredentialRegistryFile::isPrivateRegularFile($before)) {
        throw new RuntimeException('Refusing unsafe worker lock');
    }
    // Exclusive creation avoids following a path created between inspection and open.
    $lock = @fopen($lockPath, $before === false ? 'x' : 'r+');
    if ($lock === false) {
        throw new RuntimeException('Wayback worker lock unavailable');
    }
    try {
        $opened = fstat($lock);
        clearstatcache(true, $lockPath);
        if (!CredentialRegistryFile::isSamePrivateFile(@lstat($lockPath), $opened)
            || ($before !== false && !CredentialRegistryFile::isSamePrivateFile($before, $opened))) {
            throw new RuntimeException('Wayback worker lock changed');
        }
        if (!flock($lock, LOCK_EX | LOCK_NB, $busy)) {
            exit($busy ? 75 : 1);
        }
        $throttlePath = $storage . '/wayback-throttle.sqlite';
        foreach (['', '-journal', '-wal', '-shm'] as $suffix) {
            $path = $throttlePath . $suffix;
            if (is_link($path) || (file_exists($path) && !is_file($path))) {
                throw new RuntimeException('Refusing unsafe throttle database path');
            }
        }
        $store = $container->get(UrlStore::class);
        if (!$store instanceof SqliteUrlStore || ($jobs = $store->archiveJobs($id)) === null) {
            throw new RuntimeException('Collection database unavailable');
        }
        $throttle = new ArchiveThrottle(new PDO('sqlite:' . $throttlePath, options: [PDO::ATTR_TIMEOUT => 1]));
        $worker = new ProcessArchiveJob($jobs, $client, $throttle);
        echo $worker->runOne() ? "Processed one Wayback job.\n" : "No Wayback job processed.\n";
    } finally {
        fclose($lock);
    }
} catch (Throwable) {
    fwrite(STDERR, "Wayback worker could not run. Check private configuration, credentials and collection storage.\n");
    exit(1);
}
