<?php
declare(strict_types=1);
namespace App\Infrastructure\Persistence\Sqlite\Command;

use App\Domain\Model\{BookmarkTitle, Url};
use App\Infrastructure\Persistence\HostParts;
use App\Infrastructure\Persistence\UriParts;
use PDO;

final readonly class InsertUri
{
    public function __construct(private PDO $db) {}

    private function id(string $sql, string|int|null ...$values): int
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($values);
        $id = $stmt->fetchColumn();
        if (!$id) {
            throw new \RuntimeException('Missing identifier');
        }
        return (int) $id;
    }

    private function hostId(HostParts $host): int
    {
        $domain = null;
        if ($host->domain !== null) {
            $tld = $this->id('INSERT INTO top_level_domains(name) VALUES (?) ON CONFLICT(name) DO UPDATE SET name=excluded.name RETURNING id', $host->tld);
            $suffix = $this->id('INSERT INTO public_suffixes(suffix,tld_id) VALUES (?,?) ON CONFLICT(suffix) DO UPDATE SET tld_id=excluded.tld_id RETURNING id', $host->suffix, $tld);
            $domain = $this->id('INSERT INTO domains(domain_name,public_suffix_id) VALUES (?,?) ON CONFLICT(domain_name,public_suffix_id) DO UPDATE SET domain_name=excluded.domain_name RETURNING id', $host->domain, $suffix);
        }
        return $this->id('INSERT INTO hosts(canonical_host,host_type,domain_id,subdomains) VALUES (?,?,?,?) ON CONFLICT(canonical_host) DO UPDATE SET domain_id=excluded.domain_id, subdomains=excluded.subdomains RETURNING id', $host->name, $host->kind, $domain, $host->subdomains);
    }

    public function execute(string $user, string $token, Url $url, UriParts $parts): bool
    {
        $id = $this->insert($url, $parts);
        $link = $this->db->prepare('INSERT INTO user_urls(user_hash,token_hash,url_id) VALUES (?,?,?) ON CONFLICT(user_hash,token_hash,url_id) DO NOTHING');
        $link->execute([$user, $token, $id]);
        return $link->rowCount() === 1;
    }

    public function executeForCollection(string $collectionId, Url $url, UriParts $parts, ?BookmarkTitle $title = null): bool
    {
        $id = $this->insert($url, $parts);
        $link = $this->db->prepare('INSERT INTO collection_urls(collection_id,url_id) VALUES (?,?) ON CONFLICT(collection_id,url_id) DO NOTHING');
        $link->execute([$collectionId, $id]);
        if ($title !== null) {
            $this->db->prepare('INSERT INTO collection_titles(collection_id,url_id,title) VALUES (?,?,?) ON CONFLICT(collection_id,url_id) DO NOTHING')
                ->execute([$collectionId, $id, $title->value]);
        }
        return $link->rowCount() === 1;
    }

    public function replaceTags(\App\Domain\Model\CollectionId $collection, Url $url, \App\Domain\Model\BookmarkTags $tags): bool
    {
        $stmt = $this->db->prepare('SELECT b.url_id FROM collection_urls b JOIN urls u ON u.id = b.url_id WHERE b.collection_id = ? AND u.url_hash = ?');
        $stmt->execute([$collection->value, $url->hash()]);
        $id = $stmt->fetchColumn();
        $stmt->closeCursor();
        if ($id === false) {
            return false;
        }
        $this->db->prepare('DELETE FROM collection_tags WHERE collection_id = ? AND url_id = ?')->execute([$collection->value, $id]);
        $insert = $this->db->prepare('INSERT INTO collection_tags(collection_id,url_id,tag) VALUES (?,?,?)');
        foreach ($tags->values as $tag) {
            $insert->execute([$collection->value, $id, $tag]);
        }
        return true;
    }

    private function insert(Url $url, UriParts $parts): int
    {
        $host = $parts->host === null ? null : HostParts::from($parts->host);
        $scheme = $this->id('INSERT INTO schemes(name) VALUES (?) ON CONFLICT(name) DO UPDATE SET name=excluded.name RETURNING id', $parts->scheme);
        $hostId = $host ? $this->hostId($host) : null;
        $id = $this->id('INSERT INTO urls(url_hash,scheme,subdomain,domain,domainendung,path) VALUES (?,?,?,?,?,?) ON CONFLICT(url_hash) DO UPDATE SET url_hash=excluded.url_hash RETURNING id',
            $url->hash(), $parts->scheme, $host?->subdomains ?? '', $host?->domain ?? $host?->name ?? '', $host?->suffix ?? '', $parts->legacyPath());
        $this->db->prepare('INSERT INTO uris(url_id,original_uri,scheme_id,host_id,port,path,query,fragment) VALUES (?,?,?,?,?,?,?,?) ON CONFLICT(url_id) DO NOTHING')
            ->execute([$id, $url->value(), $scheme, $hostId, $parts->port, $parts->path, $parts->query, $parts->fragment]);
        return $id;
    }
}
