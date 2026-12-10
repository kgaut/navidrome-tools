<?php

namespace App\Recommendation;

/**
 * ListenBrainz Labs « similar artists » recommendation source (#332): free
 * and anonymous, based on the listening sessions of every ListenBrainz user.
 * Needs the seed's MusicBrainz artist id (from the Navidrome library); a seed
 * without one is skipped. Scores are absolute, so each seed's neighbours are
 * scaled to [0, 1] by the strongest of them.
 *
 * An empty algorithm disables the source. After a few failed seeds in a row
 * it gives up (Labs unreachable), the other sources still run.
 */
final class ListenBrainzSimilarArtistsSource implements RecommendationSourceInterface
{
    private const MAX_CONSECUTIVE_FAILURES = 3;

    public function __construct(
        private readonly ListenBrainzClient $client,
        private readonly string $algorithm = ListenBrainzClient::DEFAULT_SIMILAR_ARTISTS_ALGORITHM,
        private readonly int $perSeedLimit = 20,
    ) {
    }

    public function getName(): string
    {
        return 'listenbrainz-labs';
    }

    public function isConfigured(): bool
    {
        return trim($this->algorithm) !== '';
    }

    public function recommend(array $seeds): array
    {
        if (!$this->isConfigured()) {
            return [];
        }

        $acc = new SimilarArtistAccumulator();
        $failures = 0;
        foreach ($seeds as $seed) {
            if ($seed->mbid === null || $seed->mbid === '') {
                continue;
            }
            try {
                $similar = $this->client->similarArtists($seed->mbid, trim($this->algorithm), $this->perSeedLimit);
                $failures = 0;
            } catch (ListenBrainzException) {
                if (++$failures >= self::MAX_CONSECUTIVE_FAILURES) {
                    break;
                }
                continue;
            }

            $max = $similar === [] ? 0.0 : max(array_column($similar, 'score'));
            if ($max <= 0) {
                continue;
            }
            foreach ($similar as $row) {
                $acc->add($seed, $row['name'], $row['mbid'], $row['score'] / $max);
            }
        }

        return $acc->rows();
    }
}
