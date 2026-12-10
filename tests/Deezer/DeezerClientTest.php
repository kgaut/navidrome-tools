<?php

namespace App\Tests\Deezer;

use App\Deezer\DeezerClient;
use App\Deezer\DeezerException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Deezer related artists as a recommendation source (#332). */
class DeezerClientTest extends TestCase
{
    public function testFindsTheArtistWhoseNameMatchesExactly(): void
    {
        $client = new DeezerClient(new MockHttpClient([
            $this->json(['data' => [['id' => 1, 'name' => 'The Band Tribute'], ['id' => 2, 'name' => 'The Band']]]),
            $this->json(['data' => [['id' => 1, 'name' => 'Somebody Else']]]),
        ]), sleeper: static function (): void {
        });

        $this->assertSame(2, $client->findArtistId('the band'));
        $this->assertNull($client->findArtistId('The Band'));
    }

    public function testRelatedArtistsKeepDeezerOrder(): void
    {
        $requests = [];
        $http = new MockHttpClient(function (string $method, string $url) use (&$requests): MockResponse {
            $requests[] = parse_url($url, \PHP_URL_PATH);

            return $this->json(['data' => [['name' => 'First'], ['name' => ''], ['name' => 'Second'], ['name' => 'Third']]]);
        });
        $client = new DeezerClient($http);

        $this->assertSame(['First', 'Second'], $client->relatedArtists(42, 2));
        $this->assertSame(['/artist/42/related'], $requests);
    }

    public function testRetriesAQuotaErrorAndA5xx(): void
    {
        $sleeps = [];
        $client = new DeezerClient(new MockHttpClient([
            $this->json(['error' => ['type' => 'Exception', 'message' => 'Quota limit exceeded', 'code' => 4]]),
            new MockResponse('', ['http_code' => 502]),
            $this->json(['data' => [['name' => 'Ok']]]),
        ]), sleeper: static function (int $s) use (&$sleeps): void {
            $sleeps[] = $s;
        });

        $this->assertSame(['Ok'], $client->relatedArtists(1, 5));
        $this->assertSame([5, 5], $sleeps);
    }

    public function testGivesUpAfterTheRetries(): void
    {
        $http = new MockHttpClient(fn (): MockResponse => new MockResponse('', ['http_code' => 503]));
        $client = new DeezerClient($http, sleeper: static function (): void {
        });

        try {
            $client->relatedArtists(1, 5);
            $this->fail('Expected DeezerException');
        } catch (DeezerException) {
            $this->assertSame(DeezerClient::MAX_RETRIES + 1, $http->getRequestsCount());
        }
    }

    public function testOtherApiErrorIsNotRetried(): void
    {
        $http = new MockHttpClient([
            $this->json(['error' => ['type' => 'DataException', 'message' => 'no data', 'code' => 800]]),
        ]);
        $client = new DeezerClient($http);

        $this->expectException(DeezerException::class);
        $client->relatedArtists(1, 5);
    }

    /** @param array<string, mixed> $body */
    private function json(array $body): MockResponse
    {
        return new MockResponse((string) json_encode($body), ['http_code' => 200]);
    }
}
