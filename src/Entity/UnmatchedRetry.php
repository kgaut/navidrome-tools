<?php

namespace App\Entity;

use App\Doctrine\UtcDateTimeImmutableType;
use App\Repository\UnmatchedRetryRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Last time the catch-up put an unmatched couple back in the queue because
 * its miss had expired (issue #341). Keyed by the normalized (artist, title)
 * of the scrobble. A couple retried here waits one negative-cache TTL before
 * the rotation picks it again, whatever the outcome: a miss that leaves no
 * negative in the cache (Last.fm step unavailable) no longer brings it back
 * on every run.
 */
#[ORM\Entity(repositoryClass: UnmatchedRetryRepository::class)]
#[ORM\Table(name: 'unmatched_retry')]
#[ORM\UniqueConstraint(name: 'uniq_unmatched_retry_couple', columns: ['artist_norm', 'title_norm'])]
class UnmatchedRetry
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private ?int $id = null;

    #[ORM\Column(length: 512)]
    private string $artistNorm;

    #[ORM\Column(length: 512)]
    private string $titleNorm;

    #[ORM\Column(type: UtcDateTimeImmutableType::NAME)]
    private \DateTimeImmutable $retriedAt;

    public function __construct(string $artistNorm, string $titleNorm, \DateTimeImmutable $retriedAt)
    {
        $this->artistNorm = $artistNorm;
        $this->titleNorm = $titleNorm;
        $this->retriedAt = $retriedAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getArtistNorm(): string
    {
        return $this->artistNorm;
    }

    public function getTitleNorm(): string
    {
        return $this->titleNorm;
    }

    public function getRetriedAt(): \DateTimeImmutable
    {
        return $this->retriedAt;
    }
}
