<?php
declare(strict_types=1);

namespace App\Application;

use App\Domain\Model\{ApiToken, Url, Username};
use App\Domain\Port\{DuplicateUrl, UrlRepository};
use App\Shared\Result\Result;

final readonly class SaveUrlService
{
    public function __construct(private UrlRepository $repository) {}

    /** @return Result<Url, DuplicateUrl> */
    public function save(Username $user, ApiToken $token, Url $url): Result
    {
        if ($this->repository->exists($user, $token, $url)) {
            return Result::failure(DuplicateUrl::AlreadyExists);
        }
        return $this->repository->save($user, $token, $url);
    }
}
