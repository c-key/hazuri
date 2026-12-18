<?php
declare(strict_types=1);

namespace App\Application;

use App\Domain\Model\ApiToken;
use App\Domain\Model\CollectionContext;
use App\Domain\Model\Username;
use App\Domain\Port\CollectionCredentialLookup;

final readonly class ResolveCollectionContext
{
    public function __construct(private CollectionCredentialLookup $credentials) {}

    /** Null denotes rejected credentials; lookup failures never grant access. */
    public function resolve(Username $username, #[\SensitiveParameter] ApiToken $token): ?CollectionContext
    {
        $id = $this->credentials->findActiveCollection($username->hash(), $token->hash());

        return $id === null ? null : new CollectionContext($id);
    }
}
