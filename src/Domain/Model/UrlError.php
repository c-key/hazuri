<?php
declare(strict_types=1);

namespace App\Domain\Model;

enum UrlError: string
{
    case InvalidLength = 'Invalid URL length';
    case InvalidSyntax = 'Invalid URL';
    case UnsupportedScheme = 'Unsupported URI scheme';
}
