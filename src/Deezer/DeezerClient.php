<?php

namespace App\Deezer;

use App\Navidrome\NavidromeRepository;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Anonymous client for the public Deezer API (#332), used as a source of
 * similar artists for the recommendations:
 *
 *   - GET /search/artist?q=… → the Deezer id of an artist, by name;
 *   - GET /artist/{id}/related → its related artists, strongest first
 *     (Deezer gives an order, no score).
 *
 * No key. Deezer allows about 50 requests per 5 seconds and answers an
 * exceeded quota with HTTP 200 and `{"error": {"code": 4}}`: that, a
 * transport error and a HTTP 5xx are retried after a pause.
 */
class DeezerClient
{
    public const DEFAULT_BASE_URL = 'https://api.deezer.com';

    public const MAX_RETRIES = 2;

    /** Pause before a retry, in seconds (Deezer's quota window is 5 s). */
    private const RETRY_SECONDS = 5;

    /** Deezer error code for an exceeded quota. */
    private const QUOTA_ERROR_CODE = 4;

    /** @var \Closure(int): void */
    private \Closure $sleeper;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly string $baseUrl = self::DEFAULT_BASE_URL,
        ?\Closure $sleeper = null,
    ) {
        $this->sleeper = $sleeper ?? static function (int $seconds): void {
            sleep($seconds);
        };
    }

    /**
     * Deezer id of the artist whose name matches exactly (normalized), among
     * the first search results. Null when none does: a near miss would
     * recommend the neighbours of somebody else.
     */
    public function findArtistId(string $name): ?int
    {
        $body = $this->get('/search/artist', ['q' => $name, 'limit' => 5]);
        $wanted = NavidromeRepository::normalize($name);
        foreach ((array) ($body['data'] ?? []) as $row) {
            if (is_array($row) && isset($row['id']) && NavidromeRepository::normalize((string) ($row['name'] ?? '')) === $wanted) {
                return (int) $row['id'];
            }
        }

        return null;
    }

    /**
     * Names of the artists Deezer relates to this one, strongest first.
     *
     * @return list<string>
     */
    public function relatedArtists(int $artistId, int $limit): array
    {
        $body = $this->get(sprintf('/artist/%d/related', $artistId), ['limit' => max(1, $limit)]);
        $out = [];
        foreach ((array) ($body['data'] ?? []) as $row) {
            $name = is_array($row) ? trim((string) ($row['name'] ?? '')) : '';
            if ($name !== '') {
                $out[] = $name;
            }
        }

        return array_slice($out, 0, max(0, $limit));
    }

    /**
     * @param array<string, scalar> $query
     *
     * @return array<mixed>
     */
    private function get(string $path, array $query): array
    {
        $attempt = 0;
        while (true) {
            $error = null;
            try {
                $response = $this->httpClient->request('GET', rtrim($this->baseUrl, '/') . $path, [
                    'query' => $query,
                    'timeout' => 20,
                    'headers' => ['Accept' => 'application/json'],
                ]);
                $status = $response->getStatusCode();
                if ($status >= 500) {
                    $error = sprintf('HTTP %d', $status);
                } elseif ($status >= 400) {
                    throw new DeezerException(sprintf('Deezer HTTP %d on %s', $status, $path));
                } else {
                    /** @var array<mixed> $body */
                    $body = $response->toArray(false);
                    $code = is_array($body['error'] ?? null) ? (int) ($body['error']['code'] ?? 0) : null;
                    if ($code === null) {
                        return $body;
                    }
                    if ($code !== self::QUOTA_ERROR_CODE) {
                        throw new DeezerException(sprintf('Deezer error %d on %s: %s', $code, $path, (string) ($body['error']['message'] ?? '')));
                    }
                    $error = 'quota exceeded';
                }
            } catch (ExceptionInterface $e) {
                $error = $e->getMessage();
            }

            if ($attempt >= self::MAX_RETRIES) {
                throw new DeezerException(sprintf('Deezer request failed on %s: %s', $path, $error));
            }
            $attempt++;
            ($this->sleeper)(self::RETRY_SECONDS);
        }
    }
}
