<?php
declare(strict_types=1);

use App\Application\FirefoxSessionPreview;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
ini_set('display_errors', '0');
ini_set('log_errors', '0');
$argv = $_SERVER['argv'] ?? [];
$argc = count($argv);
if ($argc !== 2 && !($argc === 3 && $argv[1] === '--bookmark-html')) {
    fwrite(STDERR, "Usage: php bin/firefox-session-preview.php [--bookmark-html] LOCAL_SESSION\n");
    exit(2);
}

try {
    require dirname(__DIR__) . '/src/Application/FirefoxSessionPreview.php';
    $path = realpath($argv[$argc - 1]);
    if ($path === false || !is_file($path)
        || ($input = @file_get_contents($path, length: FirefoxSessionPreview::MAX_BYTES + 1)) === false) {
        throw new RuntimeException('Could not read the local Firefox session.');
    }
    $result = FirefoxSessionPreview::parse($input);
    $output = $argc === 3
        ? FirefoxSessionPreview::bookmarkHtml($result['items'])
        : json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    if (@fwrite(STDOUT, $output) !== strlen($output)) {
        throw new RuntimeException('Could not write the complete preview.');
    }
} catch (InvalidArgumentException | RuntimeException $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
} catch (Throwable) {
    fwrite(STDERR, "Could not generate the Firefox session preview.\n");
    exit(1);
}
