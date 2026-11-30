<?php

namespace App\Repository;

use App\Entity\MusicBrainzArtistSearchCacheEntry;
use App\MusicBrainz\MusicBrainzArtistCandidate;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<MusicBrainzArtistSearchCacheEntry>
 */
class MusicBrainzArtistSearchCacheRepository extends ServiceEntityRepository
{
    /** Base lifetime of a cached search (#325). */
    public const TTL_DAYS = 30;

    /**
     * Extra days added per key (0 to SPREAD_DAYS - 1, stable for a key), so
     * the searches cached on the same night do not all expire together.
     */
    public const SPREAD_DAYS = 15;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MusicBrainzArtistSearchCacheEntry::class);
    }

    /**
     * Candidates of a fresh cached search, or null when absent or expired
     * (the caller searches again).
     *
     * @return list<MusicBrainzArtistCandidate>|null
     */
    public function findFresh(string $artistKey): ?array
    {
        $days = self::TTL_DAYS + (crc32($artistKey) % self::SPREAD_DAYS);
        $row = $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT candidates FROM musicbrainz_artist_search_cache WHERE artist_key = :k AND checked_at >= :since',
            [
                'k' => $artistKey,
                'since' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
                    ->modify(sprintf('-%d days', $days))->format('Y-m-d H:i:s'),
            ],
        );
        if ($row === false) {
            return null;
        }

        return self::decode((string) $row['candidates']);
    }

    /**
     * @param list<MusicBrainzArtistCandidate> $candidates
     */
    public function save(string $artistKey, array $candidates): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'INSERT INTO musicbrainz_artist_search_cache (artist_key, candidates, checked_at) VALUES (:k, :c, :at)
             ON CONFLICT(artist_key) DO UPDATE SET candidates = excluded.candidates, checked_at = excluded.checked_at',
            [
                'k' => $artistKey,
                'c' => self::encode($candidates),
                'at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
            ],
        );
    }

    /**
     * @param list<MusicBrainzArtistCandidate> $candidates
     */
    public static function encode(array $candidates): string
    {
        return json_encode(array_map(static fn (MusicBrainzArtistCandidate $c): array => [
            'mbid' => $c->mbid,
            'name' => $c->name,
            'score' => $c->score,
            'aliases' => $c->aliases,
        ], $candidates), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
    }

    /**
     * @return list<MusicBrainzArtistCandidate>|null null when the payload is unreadable
     */
    public static function decode(string $json): ?array
    {
        try {
            $rows = json_decode($json, true, 16, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($rows)) {
            return null;
        }
        $out = [];
        foreach ($rows as $r) {
            if (!is_array($r) || !is_string($r['mbid'] ?? null) || !is_string($r['name'] ?? null)) {
                continue;
            }
            $aliases = is_array($r['aliases'] ?? null) ? array_values(array_filter($r['aliases'], 'is_string')) : [];
            $out[] = new MusicBrainzArtistCandidate($r['mbid'], $r['name'], (int) ($r['score'] ?? 0), $aliases);
        }

        return $out;
    }
}
