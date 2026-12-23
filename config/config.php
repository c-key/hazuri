<?php
declare(strict_types=1);

$storageDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage';

return [
    'storage_dir' => $storageDir,
    // Private file outside public/. Initialize it using bin/collection-credentials.php.
    'collection_registry_path' => $storageDir . DIRECTORY_SEPARATOR . 'credentials' . DIRECTORY_SEPARATOR . 'registry.json',
];
