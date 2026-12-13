<?php
declare(strict_types=1);
namespace App\Domain\Port;

/** A concurrent writer already published this entry. */
final class DuplicateUrl extends \RuntimeException {}
