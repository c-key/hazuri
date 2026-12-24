<?php
declare(strict_types=1);

namespace App\Domain\Port;

use App\Domain\Model\{BookmarkTitle, CollectionContext, Url};
use App\Shared\Result\Result;

interface CollectionInbox
{
    /** @return Result<Url, DuplicateUrl> */
    public function saveForCollection(CollectionContext $context, Url $url, ?BookmarkTitle $title = null): Result;
}
