<?php

namespace App\Recommendation;

use App\Deezer\DeezerClient;
use App\Deezer\DeezerException;

/**
 * Deezer « related artists » recommendation source (#332): free and
 * anonymous, works from the seed's name alone. Deezer gives an order but no
 * score, so the n-th of N neighbours weighs (N − n + 1) / N.
 *
 * A seed Deezer does not know is skipped; after a few failed seeds in a row
 * the source gives up (Deezer unreachable), the other sources still run.
 */
final class DeezerRecommendationSource implements RecommendationSourceInterface
{
    private const MAX_CONSECUTIVE_FAILURES = 3;

    public function __construct(
        private readonly DeezerClient $client,
        private readonly bool $enabled = true,
        private readonly int $perSeedLimit = 20,
    ) {
    }

    public function getName(): string
    {
        return 'deezer';
    }

    public function isConfigured(): bool
    {
        return $this->enabled;
    }

    public function recommend(array $seeds): array
    {
        if (!$this->isConfigured()) {
            return [];
        }

        $acc = new SimilarArtistAccumulator();
        $failures = 0;
        foreach ($seeds as $seed) {
            try {
                $id = $this->client->findArtistId($seed->name);
                $related = $id === null ? [] : $this->client->relatedArtists($id, $this->perSeedLimit);
                $failures = 0;
            } catch (DeezerException) {
                if (++$failures >= self::MAX_CONSECUTIVE_FAILURES) {
                    break;
                }
                continue;
            }

            $count = count($related);
            foreach ($related as $rank => $name) {
                $acc->add($seed, $name, null, ($count - $rank) / $count);
            }
        }

        return $acc->rows();
    }
}
