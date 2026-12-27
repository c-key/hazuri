<?php
declare(strict_types=1);

use App\Domain\Model\CollectionId;
use App\Domain\Model\Username;
use App\Infrastructure\Persistence\FileCollectionCredentialAdmin;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

ini_set('display_errors', '0');
$argv = $_SERVER['argv'] ?? [];
$command = $argv[1] ?? '';
$arguments = match ($command) {
    'init' => [3],
    'issue' => [4, 5],
    'list' => [5],
    'revoke' => [6],
    default => [],
};
if (!in_array(count($argv), $arguments, true)) {
    fwrite(STDERR, <<<'USAGE'
Usage (PATH must be absolute; do not pass an API token):
  php bin/collection-credentials.php init PATH
  php bin/collection-credentials.php issue PATH USERNAME [COLLECTION_ID]
  php bin/collection-credentials.php list PATH USERNAME COLLECTION_ID
  php bin/collection-credentials.php revoke PATH USERNAME COLLECTION_ID TOKEN_ID

USAGE);
    exit(2);
}

try {
    require dirname(__DIR__) . '/vendor/autoload.php';
    $admin = new FileCollectionCredentialAdmin($argv[2]);
    $user = isset($argv[3]) ? new Username($argv[3]) : null;
    $collection = isset($argv[4]) ? new CollectionId($argv[4]) : null;
    $result = match ($command) {
        'init' => (static function () use ($admin): array {
            $admin->initialize();
            return ['initialized' => true];
        })(),
        'issue' => (static function () use ($admin, $user, $collection): array {
            $issued = $admin->issue($user, $collection);
            return [
                'collectionId' => $issued['collectionId']->value,
                'tokenId' => $issued['tokenId'],
                'token' => $issued['token']->value(),
            ];
        })(),
        'list' => $admin->listTokens($user, $collection),
        'revoke' => (static function () use ($admin, $user, $collection, $argv): array {
            $admin->revoke($user, $collection, $argv[5]);
            return ['revoked' => true];
        })(),
    };
    $line = json_encode($result, JSON_THROW_ON_ERROR) . PHP_EOL;
    if (@fwrite(STDOUT, $line) !== strlen($line) || !@fflush(STDOUT)) {
        fwrite(STDERR, "Registry operation completed but output could not be delivered. Check with list before retrying.\n");
        exit(1);
    }
} catch (Throwable) {
    fwrite(STDERR, "Credential registry operation failed. Check command, ownership, path and permissions.\n");
    exit(1);
}
