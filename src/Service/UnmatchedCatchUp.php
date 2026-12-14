<?php

namespace App\Service;

use App\Entity\ScrobbleSync;
use App\Navidrome\NavidromeRepository;
use App\Navidrome\NavidromeStringNormalizer;
use App\Repository\LastFmAliasRepository;
use App\Repository\LastFmArtistAliasRepository;
use App\Repository\LastFmMatchCacheRepository;
use App\Repository\ScrobbleSyncRepository;
use App\Repository\SettingRepository;
use App\Repository\UnmatchedRetryRepository;

/**
 * Puts unmatched scrobbles back to `pending` at the start of every
 * Navidrome sync, so the same run retries them (issue #278).
 *
 * Before this, an unmatched scrobble was never retried on its own: only a
 * manual rematch put it back. The negative-cache TTL promised a retry
 * « once the answer may have changed », but nothing re-read the rows.
 * Three triggers, all targeted:
 *
 *  1. Library grew — `MAX(media_file.created_at)` moved past the watermark
 *     stored at the previous run: every unmatched couple whose artist (full
 *     credit, feat-less, lead artist, or artist-alias target) belongs to an
 *     added artist, negative cache purged. The first run only records the
 *     watermark.
 *  2. Alias added (#337) — artist or track aliases created since the last
 *     run (id watermark): every unmatched couple the new alias covers,
 *     negative cache purged. Replaces the monthly full requeue, which put
 *     every unmatched scrobble back in the queue to apply a handful of new
 *     aliases. The first run only records the watermarks.
 *  3. Expired miss — unmatched couples with no negative cache entry younger
 *     than the TTL, most played first, at most `$expiredPerRun` couples per
 *     sync. A couple that misses again gets a fresh negative and waits one
 *     more TTL: the backlog is worked through in rotation, without a burst
 *     of Last.fm calls. The negative is looked up under the scrobble artist
 *     and under its artist-alias target, the key the matcher writes (#341).
 *     Each retry is also recorded (`unmatched_retry`) and holds the couple
 *     back for one TTL whatever the outcome: a miss that leaves no negative
 *     (Last.fm step unavailable) no longer brings the same couples back on
 *     every run (#341).
 */
class UnmatchedCatchUp
{
    public const SETTING_WATERMARK = 'navidrome.library_watermark';
    public const SETTING_ARTIST_ALIAS_WATERMARK = 'catchup.artist_alias_watermark';
    public const SETTING_TRACK_ALIAS_WATERMARK = 'catchup.track_alias_watermark';

    public function __construct(
        private readonly NavidromeRepository $navidrome,
        private readonly ScrobbleSyncRepository $syncRepo,
        private readonly LastFmMatchCacheRepository $cache,
        private readonly SettingRepository $settings,
        private readonly ?LastFmArtistAliasRepository $artistAliases = null,
        private readonly int $cacheTtlDays = 30,
        private readonly int $expiredPerRun = 200,
        private readonly ?LastFmAliasRepository $trackAliases = null,
        private readonly ?UnmatchedRetryRepository $retries = null,
    ) {
    }

    /**
     * @return array{library_couples: int, alias_couples: int, expired_couples: int, requeued: int}
     */
    public function run(): array
    {
        $couples = $this->syncRepo->unmatchedCouples(ScrobbleSync::TARGET_NAVIDROME);
        $requeued = 0;

        $library = $this->afterLibraryChange($couples);
        $alias = array_diff_key($this->afterAliasAdded($couples), $library);
        foreach ($library + $alias as $couple) {
            $this->cache->purgeByCouple($couple['artist'], $couple['title']);
            $requeued += $this->requeue($couple);
        }

        $expired = $this->expired($couples, $library + $alias);
        foreach ($expired as $couple) {
            $requeued += $this->requeue($couple);
        }

        return [
            'library_couples' => count($library),
            'alias_couples' => count($alias),
            'expired_couples' => count($expired),
            'requeued' => $requeued,
        ];
    }

    /**
     * Couples concerned by the library additions since the stored
     * watermark, which is moved forward.
     *
     * @param list<array{artist: string, title: string, mbid_albums: ?string, plays: int}> $couples
     *
     * @return array<string, array{artist: string, title: string}> keyed by couple
     */
    private function afterLibraryChange(array $couples): array
    {
        $since = $this->settings->get(self::SETTING_WATERMARK);
        $additions = $this->navidrome->libraryAdditionsSince($since !== '' ? $since : null);
        $watermark = $additions['watermark'];
        if ($watermark === null || $watermark === $since) {
            return [];
        }
        $this->settings->set(self::SETTING_WATERMARK, $watermark);

        $addedKeys = [];
        foreach ($additions['artists'] as $artist) {
            foreach (NavidromeStringNormalizer::artistKeys($artist) as $key) {
                $addedKeys[$key] = true;
            }
        }
        if ($addedKeys === []) {
            return [];
        }

        $out = [];
        foreach ($couples as $couple) {
            if ($this->concerns((string) $couple['artist'], $addedKeys)) {
                $out[self::key($couple)] = ['artist' => (string) $couple['artist'], 'title' => (string) $couple['title']];
            }
        }

        return $out;
    }

    /**
     * Couples covered by an artist or track alias created since the stored
     * id watermarks, which are moved forward. A missing watermark (first run)
     * is only recorded.
     *
     * @param list<array{artist: string, title: string, mbid_albums: ?string, plays: int}> $couples
     *
     * @return array<string, array{artist: string, title: string}> keyed by couple
     */
    private function afterAliasAdded(array $couples): array
    {
        $artistKeys = $this->artistAliases !== null
            ? $this->aliasKeysSince(self::SETTING_ARTIST_ALIAS_WATERMARK, $this->artistAliases)
            : [];
        $trackKeys = $this->trackAliases !== null
            ? $this->aliasKeysSince(self::SETTING_TRACK_ALIAS_WATERMARK, $this->trackAliases)
            : [];
        if ($artistKeys === [] && $trackKeys === []) {
            return [];
        }

        $out = [];
        foreach ($couples as $couple) {
            $artistN = NavidromeRepository::normalize((string) $couple['artist']);
            $titleN = NavidromeRepository::normalize((string) $couple['title']);
            if (isset($artistKeys[$artistN]) || isset($trackKeys[$artistN . "\0" . $titleN])) {
                $out[self::key($couple)] = ['artist' => (string) $couple['artist'], 'title' => (string) $couple['title']];
            }
        }

        return $out;
    }

    /**
     * @return array<string, true>
     */
    private function aliasKeysSince(string $setting, LastFmArtistAliasRepository|LastFmAliasRepository $repo): array
    {
        $stored = $this->settings->get($setting);
        if ($stored === '') {
            $this->settings->set($setting, (string) $repo->maxId());

            return [];
        }
        $added = $repo->addedSince((int) $stored);
        if ($added['max_id'] !== (int) $stored) {
            $this->settings->set($setting, (string) $added['max_id']);
        }

        return $added['keys'];
    }

    /**
     * @param list<array{artist: string, title: string, mbid_albums: ?string, plays: int}> $couples (most played first)
     * @param array<string, mixed> $exclude
     *
     * @return list<array{artist: string, title: string}>
     */
    private function expired(array $couples, array $exclude): array
    {
        if ($this->expiredPerRun <= 0 || $this->cacheTtlDays <= 0) {
            return [];
        }

        $fresh = $this->cache->freshNegativeKeys($this->cacheTtlDays);
        $this->retries?->purgeOlderThan($this->cacheTtlDays);
        $retried = $this->retries?->recentKeys($this->cacheTtlDays) ?? [];
        $out = [];
        $marks = [];
        foreach ($couples as $couple) {
            if (count($out) >= $this->expiredPerRun) {
                break;
            }
            $artist = (string) $couple['artist'];
            $artistN = NavidromeRepository::normalize($artist);
            $titleN = NavidromeRepository::normalize((string) $couple['title']);
            $coupleKey = $artistN . "\0" . $titleN;
            if (isset($exclude[self::key($couple)]) || isset($fresh[$coupleKey]) || isset($retried[$coupleKey])) {
                continue;
            }
            // The matcher rewrites an aliased artist before caching its miss.
            $resolved = $this->artistAliases?->resolve($artist);
            if ($resolved !== null && $resolved !== '' && isset($fresh[NavidromeRepository::normalize($resolved) . "\0" . $titleN])) {
                continue;
            }
            $out[] = ['artist' => $artist, 'title' => (string) $couple['title']];
            $marks[] = [$artistN, $titleN];
        }
        $this->retries?->markRetried($marks);

        return $out;
    }

    /**
     * @param array{artist: string, title: string} $couple
     */
    private function requeue(array $couple): int
    {
        return $this->syncRepo->resetCoupleToPending(ScrobbleSync::TARGET_NAVIDROME, $couple['artist'], $couple['title']);
    }

    /**
     * @param array{artist: string, title: string} $couple
     */
    private static function key(array $couple): string
    {
        return $couple['artist'] . "\0" . $couple['title'];
    }

    /**
     * @param array<string, true> $addedKeys
     */
    private function concerns(string $artist, array $addedKeys): bool
    {
        $candidates = [$artist];
        $resolved = $this->artistAliases?->resolve($artist);
        if ($resolved !== null && $resolved !== '') {
            $candidates[] = $resolved;
        }
        foreach ($candidates as $candidate) {
            foreach (NavidromeStringNormalizer::artistKeys($candidate) as $key) {
                if (isset($addedKeys[$key])) {
                    return true;
                }
            }
        }

        return false;
    }
}
