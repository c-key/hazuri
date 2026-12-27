<?php
declare(strict_types=1);

use App\Application\BookmarkHtmlPreview;
use App\Bootstrap;
use App\Config\AppConfig;
use App\Domain\Model\{BookmarkTitle, CollectionContext, CollectionId, Url};
use App\Domain\Port\{UrlRepository, UrlStore};
use App\Infrastructure\Persistence\{FileSystemUrlRepository, SqliteUrlStore};

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
ini_set('display_errors', '0');
ini_set('log_errors', '0');
$argv = $_SERVER['argv'] ?? [];
if (count($argv) !== 4 || $argv[1] !== '--apply') {
    fwrite(STDERR, "Usage: php bin/bookmark-import.php --apply COLLECTION_ID REVIEWED_BOOKMARKS.html\nUse bin/bookmark-preview.php to inspect the file first.\n");
    exit(2);
}

try {
    umask(0077);
    $root = dirname(__DIR__);
    require $root . '/vendor/autoload.php';
    $context = new CollectionContext(new CollectionId($argv[2]));
    $path = realpath($argv[3]);
    if (!class_exists(\Dom\HTMLDocument::class) || $path === false || !is_file($path)
        || ($html = @file_get_contents($path, length: BookmarkHtmlPreview::MAX_BYTES + 1)) === false) {
        throw new RuntimeException('Invalid input or missing DOM extension');
    }
    $preview = BookmarkHtmlPreview::parse($html);
    $container = (new Bootstrap($root))->buildContainer();
    $config = $container->get(AppConfig::class);
    $storage = $config->storageDir();
    $collection = $config->collectionDir($context->collectionId);
    $lockPath = $storage . '/.import.lock';
    if ($config->collectionRegistryPath === null || is_link($storage) || is_link($collection)
        || !is_dir($collection) || is_link($lockPath) || !($lock = @fopen($lockPath, 'c'))) {
        throw new RuntimeException('Collection or import lock unavailable');
    }
    try {
        if (!flock($lock, LOCK_EX | LOCK_NB, $busy)) {
            fwrite(STDERR, $busy ? "Import already running.\n" : "Cannot lock storage.\n");
            exit($busy ? 75 : 1);
        }
        $inbox = $container->get(UrlRepository::class);
        $store = $container->get(UrlStore::class);
        if (!$inbox instanceof FileSystemUrlRepository || !$store instanceof SqliteUrlStore) {
            throw new RuntimeException('Unsupported collection adapters');
        }
        $stats = [
            'queued' => 0, 'titlesAdded' => 0, 'alreadyKnownUnchanged' => 0,
            'duplicatesInFile' => $preview['duplicates'], 'ignoredInFile' => $preview['ignored'], 'failed' => 0,
        ];
        foreach ($preview['items'] as $entry) {
            try {
                $url = new Url($entry['url']);
                $title = $entry['title'] === null ? null : new BookmarkTitle($entry['title']);
                $outcome = $inbox->saveForCollection($context, $url, $title)->fold(
                    static fn (Url $saved): string => 'queued',
                    static fn (\App\Domain\Port\DuplicateUrl $duplicate): string => $title !== null
                        && $store->fillMissingCollectionTitle($context->collectionId, $url, $title)
                        ? 'titlesAdded' : 'alreadyKnownUnchanged',
                );
                ++$stats[$outcome];
            } catch (Throwable) {
                ++$stats['failed'];
            }
        }
        echo json_encode($stats, JSON_THROW_ON_ERROR), PHP_EOL;
    } finally {
        fclose($lock);
    }
    exit($stats['failed'] === 0 ? 0 : 1);
} catch (Throwable) {
    fwrite(STDERR, "Bookmark import could not run. Check the reviewed HTML, PHP DOM and local collection storage.\n");
    exit(1);
}
