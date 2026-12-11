<?php

namespace App\Repository;

use App\Entity\LastFmArtistAlias;
use App\Navidrome\NavidromeRepository;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<LastFmArtistAlias>
 */
class LastFmArtistAliasRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, LastFmArtistAlias::class);
    }

    /**
     * Look up an artist alias by its source name. Lookup is normalized
     * via {@see NavidromeRepository::normalize()} (case / accents /
     * punctuation insensitive).
     */
    public function findBySourceArtist(string $artist): ?LastFmArtistAlias
    {
        $norm = NavidromeRepository::normalize($artist);
        if ($norm === '') {
            return null;
        }

        return $this->findOneBy(['sourceArtistNorm' => $norm]);
    }

    /**
     * Resolve `$artist` to its canonical form via the alias table, or
     * return null when no alias is registered. Used by the matching
     * cascade ({@see \App\LastFm\ScrobbleMatcher}) to rewrite the source
     * artist before any heuristic.
     */
    public function resolve(string $artist): ?string
    {
        $alias = $this->findBySourceArtist($artist);

        return $alias?->getTargetArtist();
    }

    /**
     * Set of all aliased source-artist normalized names, for O(1) "is this
     * artist already aliased?" checks during a bulk generation run.
     *
     * @return array<string, true>
     */
    public function existingSourceNorms(): array
    {
        $out = [];
        foreach (
            $this->getEntityManager()->getConnection()->fetchAllAssociative(
                'SELECT source_artist_norm AS a FROM lastfm_artist_alias',
            ) as $r
        ) {
            $out[(string) $r['a']] = true;
        }

        return $out;
    }

    /**
     * Paginated search by substring on source / target artist.
     *
     * @return list<LastFmArtistAlias>
     */
    public function search(string $query, int $page, int $perPage): array
    {
        $qb = $this->createQueryBuilder('a')
            ->orderBy('a.createdAt', 'DESC')
            ->setFirstResult(max(0, ($page - 1) * $perPage))
            ->setMaxResults($perPage);

        if ($query !== '') {
            $qb->andWhere('LOWER(a.sourceArtist) LIKE :q OR LOWER(a.targetArtist) LIKE :q')
                ->setParameter('q', '%' . mb_strtolower($query) . '%');
        }

        /** @var list<LastFmArtistAlias> $rows */
        $rows = $qb->getQuery()->getResult();

        return $rows;
    }

    public function countSearch(string $query): int
    {
        $qb = $this->createQueryBuilder('a')->select('COUNT(a.id)');
        if ($query !== '') {
            $qb->andWhere('LOWER(a.sourceArtist) LIKE :q OR LOWER(a.targetArtist) LIKE :q')
                ->setParameter('q', '%' . mb_strtolower($query) . '%');
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Aliases created after the given id (#337), keyed by normalized source artist, and the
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
                'SELECT id, source_artist_norm AS a FROM lastfm_artist_alias WHERE id > :after',
                ['after' => $afterId],
            ) as $r
        ) {
            $maxId = max($maxId, (int) $r['id']);
            $keys[(string) $r['a']] = true;
        }

        return ['max_id' => $maxId, 'keys' => $keys];
    }

    /** Highest alias id, 0 when there is none. */
    public function maxId(): int
    {
        return (int) $this->getEntityManager()->getConnection()->fetchOne('SELECT COALESCE(MAX(id), 0) FROM lastfm_artist_alias');
    }
}
