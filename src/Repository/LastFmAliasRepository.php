<?php

namespace App\Repository;

use App\Entity\LastFmAlias;
use App\Navidrome\NavidromeRepository;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<LastFmAlias>
 */
class LastFmAliasRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, LastFmAlias::class);
    }

    /**
     * Look up an alias for a Last.fm scrobble. Both inputs are normalized
     * with {@see NavidromeRepository::normalize()} so the lookup is
     * accent/case/punctuation-insensitive.
     */
    public function findByScrobble(string $artist, string $title): ?LastFmAlias
    {
        $artistNorm = NavidromeRepository::normalize($artist);
        $titleNorm = NavidromeRepository::normalize($title);
        if ($artistNorm === '' || $titleNorm === '') {
            return null;
        }

        return $this->findOneBy([
            'sourceArtistNorm' => $artistNorm,
            'sourceTitleNorm' => $titleNorm,
        ]);
    }

    /**
     * Set of all existing aliases keyed by `"artistNorm\x1ftitleNorm"`, for
     * O(1) "does a track alias already cover this couple?" checks during a
     * bulk generation run — avoids one SELECT per scrobble couple.
     *
     * @return array<string, true>
     */
    public function existingNormalizedKeys(): array
    {
        $out = [];
        foreach (
            $this->getEntityManager()->getConnection()->fetchAllAssociative(
                'SELECT source_artist_norm AS a, source_title_norm AS t FROM lastfm_alias',
            ) as $r
        ) {
            $out[((string) $r['a']) . "\x1f" . ((string) $r['t'])] = true;
        }

        return $out;
    }

    /**
     * Paginated search by raw substring on either source field. Used by
     * the alias admin page.
     *
     * @return list<LastFmAlias>
     */
    public function search(string $query, int $page, int $perPage): array
    {
        $qb = $this->createQueryBuilder('a')
            ->orderBy('a.createdAt', 'DESC')
            ->setFirstResult(max(0, ($page - 1) * $perPage))
            ->setMaxResults($perPage);

        if ($query !== '') {
            $qb->andWhere('LOWER(a.sourceArtist) LIKE :q OR LOWER(a.sourceTitle) LIKE :q')
                ->setParameter('q', '%' . mb_strtolower($query) . '%');
        }

        /** @var list<LastFmAlias> $rows */
        $rows = $qb->getQuery()->getResult();

        return $rows;
    }

    public function countSearch(string $query): int
    {
        $qb = $this->createQueryBuilder('a')->select('COUNT(a.id)');
        if ($query !== '') {
            $qb->andWhere('LOWER(a.sourceArtist) LIKE :q OR LOWER(a.sourceTitle) LIKE :q')
                ->setParameter('q', '%' . mb_strtolower($query) . '%');
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Aliases created after the given id (#337), keyed by `"artistNorm\0titleNorm"`, and the
     * highest id seen — the watermark of the next call. Ids only grow, so
     * the watermark does not depend on clocks.
     *
     * @return array{max_id: int, keys: array<string, true>}
     */
    public function addedSince(int $afterId): array
    {
        $maxId = $afterId;
        $keys = [];
        foreach (
            $this->getEntityManager()->getConnection()->fetchAllAssociative(
                'SELECT id, source_artist_norm AS a, source_title_norm AS t FROM lastfm_alias WHERE id > :after',
                ['after' => $afterId],
            ) as $r
        ) {
            $maxId = max($maxId, (int) $r['id']);
            $keys[((string) $r['a']) . "\0" . ((string) $r['t'])] = true;
        }

        return ['max_id' => $maxId, 'keys' => $keys];
    }

    /** Highest alias id, 0 when there is none. */
    public function maxId(): int
    {
        return (int) $this->getEntityManager()->getConnection()->fetchOne('SELECT COALESCE(MAX(id), 0) FROM lastfm_alias');
    }
}
