<?php

namespace App\Recommendation;

/**
 * Folds « artists similar to a seed » into one candidate list, the way the
 * Last.fm source does (#332): each neighbour gets match × seed weight, with
 * match in [0, 1]; an artist surfaced by several strong seeds floats up and
 * is attributed to its strongest seed.
 */
final class SimilarArtistAccumulator
{
    /** @var array<string, array{name: string, mbid: ?string, score: float, seed: string, seedWeight: float}> */
    private array $acc = [];

    public function add(ArtistSeed $seed, string $name, ?string $mbid, float $match): void
    {
        $name = trim($name);
        if ($name === '') {
            return;
        }
        $key = mb_strtolower($name);
        $contribution = $match * $seed->weight;
        if (!isset($this->acc[$key])) {
            $this->acc[$key] = ['name' => $name, 'mbid' => $mbid, 'score' => 0.0, 'seed' => $seed->name, 'seedWeight' => $seed->weight];
        }
        $this->acc[$key]['score'] += $contribution;
        if ($this->acc[$key]['mbid'] === null && $mbid !== null && $mbid !== '') {
            $this->acc[$key]['mbid'] = $mbid;
        }
        if ($seed->weight > $this->acc[$key]['seedWeight']) {
            $this->acc[$key]['seed'] = $seed->name;
            $this->acc[$key]['seedWeight'] = $seed->weight;
        }
    }

    /**
     * @return list<array{name: string, mbid: ?string, score: float, seed: string}>
     */
    public function rows(): array
    {
        return array_values(array_map(
            static fn (array $r): array => ['name' => $r['name'], 'mbid' => $r['mbid'], 'score' => $r['score'], 'seed' => $r['seed']],
            $this->acc,
        ));
    }
}
