<?php

namespace App\Repository;

use App\Entity\UnmatchedRetry;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Retries made by the catch-up rotation of expired misses (issue #341).
 *
 * @extends ServiceEntityRepository<UnmatchedRetry>
 */
class UnmatchedRetryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, UnmatchedRetry::class);
    }

    /**
     * Couples retried less than `$days` days ago, keyed `artistNorm\0titleNorm`.
     *
     * @return array<string, true>
     */
    public function recentKeys(int $days): array
    {
        $keys = [];
        foreach (
            $this->getEntityManager()->getConnection()->fetchAllAssociative(
                'SELECT artist_norm AS a, title_norm AS t FROM unmatched_retry WHERE retried_at >= :since',
                ['since' => self::daysAgo($days)],
            ) as $row
        ) {
            $keys[$row['a'] . "\0" . $row['t']] = true;
        }

        return $keys;
    }

    /**
     * Record that these couples were just retried.
     *
     * @param list<array{0: string, 1: string}> $couples normalized (artist, title)
     */
    public function markRetried(array $couples): void
    {
        $conn = $this->getEntityManager()->getConnection();
        $now = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        foreach ($couples as [$artist, $title]) {
            $conn->executeStatement(
                'INSERT INTO unmatched_retry (artist_norm, title_norm, retried_at) VALUES (:a, :t, :at)
                 ON CONFLICT(artist_norm, title_norm) DO UPDATE SET retried_at = excluded.retried_at',
                ['a' => $artist, 't' => $title, 'at' => $now],
            );
        }
    }

    /**
     * Drop the retries older than `$days` days: they no longer hold anything back.
     */
    public function purgeOlderThan(int $days): int
    {
        return (int) $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM unmatched_retry WHERE retried_at < :since',
            ['since' => self::daysAgo($days)],
        );
    }

    private static function daysAgo(int $days): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->modify(sprintf('-%d days', $days))->format('Y-m-d H:i:s');
    }
}
