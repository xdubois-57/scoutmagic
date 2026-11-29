<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Geo;

use Core\Geo\GeocodingResult;
use Core\Geo\GeocodingService;
use PHPUnit\Framework\TestCase;

/**
 * Issue #1491: the geocoder read the body and never the status, so « no
 * response », « 429 », « 503 » and « Nominatim knows nothing about this
 * address » were all null — and every caller recorded an outage as a fact
 * about the address. Nothing here reaches the network: fetch() is the seam.
 */
final class GeocodingServiceTest extends TestCase
{
    /** @var list<string> every URL the service tried to fetch */
    private array $urls = [];

    public function testAValidEmptyAnswerIsUnknown(): void
    {
        $result = $this->service(['status' => 200, 'body' => '[]'])->geocodeLine('Rue des Grottes 12, Han');

        $this->assertSame(GeocodingResult::UNKNOWN, $result->outcome);
        $this->assertNull($result->point);
    }

    public function testAResultIsFoundWithItsCoordinates(): void
    {
        $result = $this->service([
            'status' => 200,
            'body' => '[{"lat":"50.1234567","lon":"5.1987654","display_name":"Han-sur-Lesse"}]',
        ])->geocode('Rue des Grottes 12', '5580', 'Han-sur-Lesse', 'Belgique');

        $this->assertSame(GeocodingResult::FOUND, $result->outcome);
        $this->assertSame(50.1234567, $result->point?->latitude);
        $this->assertSame(5.1987654, $result->point?->longitude);
    }

    /**
     * @return array<string, array{array{status: int, body: string}|null, string}>
     */
    public static function noValidAnswer(): array
    {
        return [
            'too many requests' => [['status' => 429, 'body' => '<html>Too Many Requests</html>'], '429'],
            'service unavailable' => [['status' => 503, 'body' => ''], '503'],
            'blocked' => [['status' => 403, 'body' => '[]'], '403'],
            'server error with a JSON list' => [['status' => 500, 'body' => '[]'], '500'],
            'no response at all' => [null, GeocodingResult::STATUS_NETWORK],
            'a 200 that is not JSON' => [['status' => 200, 'body' => '<html>portail captif</html>'], '200'],
            'a 200 with no body' => [['status' => 200, 'body' => ''], '200'],
            'a 200 that is a JSON object' => [['status' => 200, 'body' => '{"error":"x"}'], '200'],
            'a 200 that is an empty JSON object' => [['status' => 200, 'body' => '{}'], '200'],
            'a 200 whose first entry is a list' => [['status' => 200, 'body' => '[[1, 2]]'], '200'],
            'a 200 result without coordinates' => [['status' => 200, 'body' => '[{"display_name":"x"}]'], '200'],
        ];
    }

    /**
     * @param array{status: int, body: string}|null $reply
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('noValidAnswer')]
    public function testAnythingButAValidAnswerIsUnavailableAndNamesItsStatus(?array $reply, string $status): void
    {
        $result = $this->service($reply)->geocodeLine('Rue des Grottes 12, Han');

        $this->assertSame(GeocodingResult::UNAVAILABLE, $result->outcome);
        $this->assertTrue($result->isUnavailable());
        $this->assertFalse($result->isUnknown(), 'an outage is never a statement about the address');
        $this->assertSame($status, $result->status);
        $this->assertNull($result->point);
    }

    public function testAnAddressTooThinIsUnknownWithoutAnythingSent(): void
    {
        $service = $this->service(null);

        $this->assertTrue($service->geocode('Le pré de Jules', null, '  ', 'Belgique')->isUnknown());
        $this->assertTrue($service->geocodeLine('Ici')->isUnknown());
        $this->assertSame([], $this->urls, 'nothing may leave for an address that cannot be searched');
    }

    public function testTheQueryIsTheAddressAndOneResult(): void
    {
        $service = $this->service(['status' => 200, 'body' => '[]']);
        $service->geocode('Rue des Grottes 12', '5580', 'Han-sur-Lesse', 'Belgique');

        $this->assertCount(1, $this->urls);
        $query = [];
        parse_str((string) parse_url($this->urls[0], PHP_URL_QUERY), $query);
        $this->assertSame('Rue des Grottes 12, 5580, Han-sur-Lesse, Belgique', $query['q']);
        $this->assertSame('1', $query['limit']);
    }

    public function testTheStatusIsReadFromTheStatusLine(): void
    {
        $this->assertSame(200, GeocodingService::statusOf(['HTTP/1.1 200 OK', 'Content-Type: application/json']));
        $this->assertSame(429, GeocodingService::statusOf(['HTTP/2 429 Too Many Requests']));
        $this->assertSame(503, GeocodingService::statusOf(['HTTP/1.0 503']));
    }

    public function testAfterARedirectTheLastStatusIsTheAnswer(): void
    {
        $this->assertSame(429, GeocodingService::statusOf([
            'HTTP/1.1 301 Moved Permanently',
            'Location: https://nominatim.openstreetmap.org/search',
            'HTTP/1.1 429 Too Many Requests',
        ]));
    }

    public function testNoStatusLineMeansNoResponse(): void
    {
        $this->assertNull(GeocodingService::statusOf([]));
        $this->assertNull(GeocodingService::statusOf(['Content-Type: text/html', 'garbage']));
    }

    /**
     * The real service, minus the wire: fetch() answers $reply and records
     * the URL it was asked for in $this->urls.
     *
     * @param array{status: int, body: string}|null $reply
     */
    private function service(?array $reply): GeocodingService
    {
        $urls = &$this->urls;

        return new class ($reply, $urls) extends GeocodingService {
            /**
             * @param array{status: int, body: string}|null $reply
             * @param list<string> $urls
             */
            public function __construct(private ?array $reply, private array &$urls)
            {
                parent::__construct('https://unit.test');
            }

            protected function fetch(string $url): ?array
            {
                $this->urls[] = $url;

                return $this->reply;
            }
        };
    }
}
