<?php
declare(strict_types=1);

namespace App\Domain\Port;

use App\Domain\Model\{BookmarkTitle, CollectionId, Url};

interface CollectionUrlStore
{
    /** Idempotent insert; true if the URL was newly linked. */
    public function storeForCollection(CollectionId $id, Url $url, ?BookmarkTitle $title = null): bool;
}
