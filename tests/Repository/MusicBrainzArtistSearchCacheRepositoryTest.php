<?php

namespace App\Tests\Repository;

use App\MusicBrainz\MusicBrainzArtistCandidate;
use App\Repository\MusicBrainzArtistSearchCacheRepository;
use PHPUnit\Framework\TestCase;

class MusicBrainzArtistSearchCacheRepositoryTest extends TestCase
{
    public function testCandidatesSurviveTheRoundTrip(): void
    {
        $candidates = [
            new MusicBrainzArtistCandidate('mbid-1', 'Sigur Rós', 100, ['Sigur Ros']),
            new MusicBrainzArtistCandidate('mbid-2', 'Other', 81, []),
        ];

        $decoded = MusicBrainzArtistSearchCacheRepository::decode(MusicBrainzArtistSearchCacheRepository::encode($candidates));

        $this->assertEquals($candidates, $decoded);
    }

    public function testEmptySearchIsCachedAsAnEmptyList(): void
    {
        $this->assertSame([], MusicBrainzArtistSearchCacheRepository::decode(MusicBrainzArtistSearchCacheRepository::encode([])));
    }

    public function testUnreadablePayloadIsAMiss(): void
    {
        $this->assertNull(MusicBrainzArtistSearchCacheRepository::decode('{oops'));
    }
}
