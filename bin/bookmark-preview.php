<?php
declare(strict_types=1);

use App\Application\BookmarkHtmlPreview;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$argv = $_SERVER['argv'] ?? [];
if (count($argv) !== 2) {
    fwrite(STDERR, "Usage: php bin/bookmark-preview.php LOCAL_BOOKMARKS.html\n");
    exit(2);
}

try {
    if (!class_exists(\Dom\HTMLDocument::class) || !function_exists('mb_check_encoding')) {
        throw new RuntimeException('The local preview requires the PHP DOM and mbstring extensions.');
    }
    $path = realpath($argv[1]);
    if ($path === false || !is_file($path)) {
        throw new RuntimeException('Expected a local bookmark file.');
    }
    // Standalone local tool: no application configuration or Composer dependencies needed.
    require dirname(__DIR__) . '/src/Application/BookmarkHtmlPreview.php';
    $html = @file_get_contents($path, length: BookmarkHtmlPreview::MAX_BYTES + 1);
    if ($html === false) {
        throw new RuntimeException('Could not read the bookmark file.');
    }
    $result = BookmarkHtmlPreview::parse($html);
    $json = json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    if (@fwrite(STDOUT, $json) !== strlen($json)) {
        throw new RuntimeException('Could not write the complete preview.');
    }
} catch (InvalidArgumentException | RuntimeException $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
} catch (Throwable) {
    fwrite(STDERR, "Could not generate the bookmark preview.\n");
    exit(1);
}
