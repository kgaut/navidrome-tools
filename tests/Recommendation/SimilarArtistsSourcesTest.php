<?php

namespace App\Tests\Recommendation;

use App\Deezer\DeezerClient;
use App\Deezer\DeezerException;
use App\Recommendation\ArtistSeed;
use App\Recommendation\DeezerRecommendationSource;
use App\Recommendation\ListenBrainzClient;
use App\Recommendation\ListenBrainzException;
use App\Recommendation\ListenBrainzSimilarArtistsSource;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Free similar-artists sources replacing Last.fm without Pro (#332). */
class SimilarArtistsSourcesTest extends TestCase
{
    public function testDeezerScoresByRankAndAccumulatesAcrossSeeds(): void
    {
        $client = $this->createMock(DeezerClient::class);
        $client->method('findArtistId')->willReturnMap([['A', 1], ['B', 2], ['Unknown', null]]);
        $client->method('relatedArtists')->willReturnMap([
            [1, 20, ['X', 'Y']],
            [2, 20, ['Y']],
        ]);

        $rows = $this->byName((new DeezerRecommendationSource($client))->recommend([
            new ArtistSeed('A', 10.0),
            new ArtistSeed('B', 100.0),
            new ArtistSeed('Unknown', 50.0),
        ]));

        // X: 1st of 2 for A → 1 × 10. Y: 2nd of 2 for A (0.5 × 10) + 1st of 1 for B (1 × 100).
        $this->assertEqualsWithDelta(10.0, $rows['X']['score'], 0.001);
        $this->assertEqualsWithDelta(105.0, $rows['Y']['score'], 0.001);
        $this->assertSame('B', $rows['Y']['seed']);
        $this->assertNull($rows['Y']['mbid']);
    }

    public function testDeezerGivesUpAfterThreeFailedSeedsInARow(): void
    {
        $client = $this->createMock(DeezerClient::class);
        $client->expects($this->exactly(3))->method('findArtistId')->willThrowException(new DeezerException('down'));

        $source = new DeezerRecommendationSource($client);
        $this->assertSame([], $source->recommend(array_map(static fn (int $i) => new ArtistSeed('S' . $i, 1.0), range(1, 10))));
    }

    public function testDeezerCanBeDisabled(): void
    {
        $client = $this->createMock(DeezerClient::class);
        $client->expects($this->never())->method('findArtistId');

        $source = new DeezerRecommendationSource($client, enabled: false);
        $this->assertFalse($source->isConfigured());
        $this->assertSame([], $source->recommend([new ArtistSeed('A', 1.0)]));
    }

    public function testListenBrainzLabsScalesScoresAndSkipsSeedsWithoutMbid(): void
    {
        $client = $this->createMock(ListenBrainzClient::class);
        $client->expects($this->once())->method('similarArtists')->with('mb-a', 'algo', 20)->willReturn([
            ['name' => 'X', 'mbid' => 'mb-x', 'score' => 200.0],
            ['name' => 'Y', 'mbid' => 'mb-y', 'score' => 50.0],
        ]);

        $rows = $this->byName((new ListenBrainzSimilarArtistsSource($client, 'algo'))->recommend([
            new ArtistSeed('A', 10.0, 'mb-a'),
            new ArtistSeed('No MBID', 99.0),
        ]));

        $this->assertEqualsWithDelta(10.0, $rows['X']['score'], 0.001);
        $this->assertEqualsWithDelta(2.5, $rows['Y']['score'], 0.001);
        $this->assertSame('mb-x', $rows['X']['mbid']);
        $this->assertSame('listenbrainz-labs', (new ListenBrainzSimilarArtistsSource($client, 'algo'))->getName());
    }

    public function testListenBrainzLabsEmptyAlgorithmDisablesAndFailuresStop(): void
    {
        $client = $this->createMock(ListenBrainzClient::class);
        $this->assertFalse((new ListenBrainzSimilarArtistsSource($client, ''))->isConfigured());

        $client->expects($this->exactly(3))->method('similarArtists')->willThrowException(new ListenBrainzException('down'));
        $seeds = array_map(static fn (int $i) => new ArtistSeed('S' . $i, 1.0, 'mb-' . $i), range(1, 10));
        $this->assertSame([], (new ListenBrainzSimilarArtistsSource($client, 'algo'))->recommend($seeds));
    }

    public function testClientCallsLabsAnonymouslyAndDropsTheReferenceArtist(): void
    {
        $seen = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$seen): MockResponse {
            $seen = ['url' => $url, 'headers' => $options['normalized_headers'] ?? []];

            return new MockResponse((string) json_encode([
                ['artist_mbid' => 'mb-y', 'name' => 'Y', 'score' => 10],
                ['artist_mbid' => 'mb-a', 'name' => 'A', 'score' => 99],
                ['artist_mbid' => 'mb-x', 'name' => 'X', 'score' => 30],
            ]));
        });
        $client = new ListenBrainzClient($http, 'bob', ListenBrainzClient::DEFAULT_BASE_URL, 'secret-token');

        $rows = $client->similarArtists('mb-a', 'algo', 5);

        $this->assertSame(['X', 'Y'], array_column($rows, 'name'));
        $this->assertStringStartsWith('https://labs.api.listenbrainz.org/similar-artists/json?', $seen['url']);
        $this->assertStringContainsString('artist_mbids=mb-a', $seen['url']);
        $this->assertArrayNotHasKey('authorization', $seen['headers']);
    }

    /**
     * @param list<array{name: string, mbid: ?string, score: float, seed: string}> $rows
     *
     * @return array<string, array{name: string, mbid: ?string, score: float, seed: string}>
     */
    private function byName(array $rows): array
    {
        return array_column($rows, null, 'name');
    }
}
