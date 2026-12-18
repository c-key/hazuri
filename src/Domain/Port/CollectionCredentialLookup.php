<?php
declare(strict_types=1);

namespace App\Domain\Port;

use App\Domain\Model\CollectionId;

interface CollectionCredentialLookup
{
    /** Resolve an active credential, or return null if no unique active binding exists. */
    public function findActiveCollection(string $usernameHash, #[\SensitiveParameter] string $tokenHash): ?CollectionId;
}
