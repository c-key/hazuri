<?php
declare(strict_types=1);
namespace App\Infrastructure\Persistence;

final readonly class HostParts
{
    private function __construct(
        public string $name, public string $kind, public ?string $tld = null,
        public ?string $suffix = null, public ?string $domain = null, public ?string $subdomains = null,
    ) {}

    public static function from(string $name): self
    {
        $ip = trim($name, '[]');
        if (filter_var($ip, FILTER_VALIDATE_IP)) {
            return new self($ip, str_contains($ip, ':') ? 'ipv6' : 'ipv4');
        }
        $labels = explode('.', rtrim($name, '.'));
        if (count($labels) < 2) {
            return new self($name, 'local');
        }
        $tld = array_pop($labels);
        $last = end($labels) . '.' . $tld;
        // Conservative starter rules, not a complete Public Suffix List.
        if (in_array($last, ['co.uk','org.uk','ac.uk','com.au','co.jp','com.br','github.io'], true)) {
            $suffix = array_pop($labels) . '.' . $tld;
        } elseif (in_array($tld, ['com','net','org','de','example','test'], true)) {
            $suffix = $tld;
        } else {
            return new self($name, 'dns', $tld);
        }
        $domain = array_pop($labels);
        return new self($name, 'dns', $tld, $suffix, $domain, $labels ? implode('.', $labels) : null);
    }
}
