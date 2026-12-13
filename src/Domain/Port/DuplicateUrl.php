<?php
declare(strict_types=1);
namespace App\Domain\Port;

/** Expected conflict, including a concurrent publish. */
enum DuplicateUrl
{
    case AlreadyExists;
}
