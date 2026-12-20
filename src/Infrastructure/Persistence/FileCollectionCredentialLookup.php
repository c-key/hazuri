<?php
declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Domain\Model\CollectionId;
use App\Domain\Port\CollectionCredentialLookup;
use SensitiveParameter;

/** Read-only snapshot. The operator must keep the file and its parents private. */
final readonly class FileCollectionCredentialLookup implements CollectionCredentialLookup
{
    private CredentialRegistryFile $file;

    public function __construct(string $path)
    {
        $this->file = new CredentialRegistryFile($path);
    }

    #[\Override]
    public function findActiveCollection(string $usernameHash, #[SensitiveParameter] string $tokenHash): ?CollectionId
    {
        if (!CredentialRegistrySnapshot::isHash($usernameHash) || !CredentialRegistrySnapshot::isHash($tokenHash)) {
            return null;
        }
        $match = null;
        foreach ($this->file->read() as $entry) {
            if ($entry['active'] && $entry['usernameHash'] === $usernameHash && hash_equals($entry['tokenHash'], $tokenHash)) {
                $match = new CollectionId($entry['collectionId']);
            }
        }
        return $match;
    }
}
