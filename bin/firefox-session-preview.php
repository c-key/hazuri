<?php
declare(strict_types=1);

use App\Application\{FirefoxSessionPreview, SafariSessionPreview};

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
ini_set('display_errors', '0');
ini_set('log_errors', '0');
$args = array_slice($_SERVER['argv'] ?? [], 1);
$safari = ($args[0] ?? null) === '--safari';
if ($safari) {
    array_shift($args);
}
$html = ($args[0] ?? null) === '--bookmark-html';
if ($html) {
    array_shift($args);
}
if (count($args) !== 1 || str_starts_with($args[0], '--')) {
    fwrite(STDERR, "Usage: php bin/firefox-session-preview.php [--safari] [--bookmark-html] LOCAL_SESSION\n");
    exit(2);
}

try {
    $application = dirname(__DIR__) . '/src/Application/';
    require $application . 'SessionPreviewItems.php';
    require $application . 'FirefoxSessionPreview.php';
    if ($safari) {
        if (!class_exists(\DOMDocument::class)) {
            throw new RuntimeException('Safari XML plist preview requires PHP DOM.');
        }
        require $application . 'SafariSessionPreview.php';
    }
    $path = realpath($args[0]);
    if ($path === false || !is_file($path)
        || ($input = @file_get_contents($path, length: FirefoxSessionPreview::MAX_BYTES + 1)) === false) {
        throw new RuntimeException('Could not read the local browser session.');
    }
    $result = $safari ? SafariSessionPreview::parse($input) : FirefoxSessionPreview::parse($input);
    $output = $html
        ? FirefoxSessionPreview::bookmarkHtml($result['items'])
        : json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    if (@fwrite(STDOUT, $output) !== strlen($output)) {
        throw new RuntimeException('Could not write the complete preview.');
    }
} catch (InvalidArgumentException | RuntimeException $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
} catch (Throwable) {
    fwrite(STDERR, "Could not generate the browser session preview.\n");
    exit(1);
}
