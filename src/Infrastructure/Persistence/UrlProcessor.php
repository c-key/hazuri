<?php
declare(strict_types=1);

namespace App\Infrastructure\Persistence;

/**
 * Zerlegt eine URL in ihre normalisierten Bestandteile für die
 * Persistenz durch {@see SqliteUrlStore}.
 *
 * Bewusst als eigene Klasse ausgelagert (Single Responsibility): der
 * Store kümmert sich nur um Persistenz, während dieser Processor die
 * Parsing-Heuristik kapselt.
 *
 * Host-Split (ohne PSL, bewusst simple Heuristik):
 *  - `domainendung` = letztes Label des Hosts (TLD, z.B. `uk`, `com`)
 *  - `domain`       = vorletztes Label (der eigentliche Domainname,
 *                     z.B. `example`, `co`)
 *  - `subdomain`    = alles davor (z.B. `www`, `www.example`) — ggf. leer
 * Für Hosts mit nur einem Label ist `domainendung` der gesamte Host
 * und `domain`/`subdomain` sind leer. IP-Adressen landen komplett in
 * `domain`; `domainendung`/`subdomain` bleiben leer.
 *
 * `path` beinhaltet den Path samt Query/Fragment, damit Varianten wie
 * `?a=1` nicht als dieselbe URL gelten (Deduplizierung erfolgt über
 * `url_hash` des Originalwerts).
 */
final class UrlProcessor
{
    /**
     * @return array{scheme:string, subdomain:string, domain:string, domainendung:string, path:string}
     */
    public function parse(string $url): array
    {
        $p       = parse_url($url) ?: [];
        $scheme  = isset($p['scheme']) ? strtolower((string) $p['scheme']) : '';
        $host    = isset($p['host'])   ? strtolower((string) $p['host'])   : '';
        $path    = $p['path']  ?? '';
        if (isset($p['query']) && $p['query'] !== '') {
            $path .= '?' . $p['query'];
        }
        if (isset($p['fragment']) && $p['fragment'] !== '') {
            $path .= '#' . $p['fragment'];
        }

        $subdomain    = '';
        $domain       = '';
        $domainendung = '';
        // IP-Adressen (v4/v6) nicht splitten.
        $isIp = $host !== '' && (filter_var($host, FILTER_VALIDATE_IP) !== false
            || (str_starts_with($host, '[') && str_ends_with($host, ']')));
        if ($isIp) {
            $domain = $host;
        } elseif ($host !== '') {
            $labels = explode('.', $host);
            $count  = count($labels);
            if ($count === 1) {
                // Einzelnes Label (z.B. `localhost`) -> als TLD behandeln.
                $domainendung = $labels[0];
            } elseif ($count === 2) {
                $domain       = $labels[0];
                $domainendung = $labels[1];
            } else {
                $domainendung = $labels[$count - 1];
                $domain       = $labels[$count - 2];
                $subdomain    = implode('.', array_slice($labels, 0, -2));
            }
        }

        return [
            'scheme'       => $scheme,
            'subdomain'    => $subdomain,
            'domain'       => $domain,
            'domainendung' => $domainendung,
            'path'         => $path,
        ];
    }
}
