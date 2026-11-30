<?php

namespace App\Entity;

use App\Doctrine\UtcDateTimeImmutableType;
use App\Repository\MusicBrainzArtistSearchCacheRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Cached MusicBrainz artist search used by `app:aliases:musicbrainz`
 * (issue #325): the candidates MB returned for one unmatched artist, as JSON.
 * The verdict is not cached — it is recomputed against the current library
 * on every run, so an artist added since is still found.
 */
#[ORM\Entity(repositoryClass: MusicBrainzArtistSearchCacheRepository::class)]
#[ORM\Table(name: 'musicbrainz_artist_search_cache')]
#[ORM\UniqueConstraint(name: 'uniq_mb_artist_search_key', columns: ['artist_key'])]
class MusicBrainzArtistSearchCacheEntry
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private ?int $id = null;

    #[ORM\Column(length: 512)]
    private string $artistKey;

    #[ORM\Column(type: Types::TEXT)]
    private string $candidates;

    #[ORM\Column(type: UtcDateTimeImmutableType::NAME)]
    private \DateTimeImmutable $checkedAt;

    public function __construct(string $artistKey, string $candidates, \DateTimeImmutable $checkedAt)
    {
        $this->artistKey = $artistKey;
        $this->candidates = $candidates;
        $this->checkedAt = $checkedAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getArtistKey(): string
    {
        return $this->artistKey;
    }

    public function getCandidates(): string
    {
        return $this->candidates;
    }

    public function getCheckedAt(): \DateTimeImmutable
    {
        return $this->checkedAt;
    }
}
