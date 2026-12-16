<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Geo;

use Core\Http\BoundedHttpClient;

/**
 * Turns an address into a point, using Nominatim (OpenStreetMap) — free,
 * no key, no account.
 *
 * Born in the camps module for its places, moved to the core when the
 * carpool module needed the same thing (docs/chantiers/covoiturage.md,
 * IT-02): an optional module cannot be a hard dependency of another, and
 * with two consumers the house rule is extraction. Every consumer shares
 * this one client and therefore the one User-Agent Nominatim sees.
 *
 * Over Core\Http\BoundedHttpClient, whose {@see TIMEOUT} bounds the whole
 * call and not each read (#1576): a form waiting on an address lookup is
 * never held longer by a slow answer.
 *
 * Nominatim's usage policy requires an identifying User-Agent and at most
 * ONE request per second. Core\Scheduler has no rate limiting, so the
 * rate limit is expressed as a shape instead: a consumer's task geocodes
 * exactly one row per run and re-schedules itself when more are pending
 * (the camps module's place geocoding task is the reference shape), the
 * same way Core\Maintenance\Task\AutoBackupHandler paces itself — and
 * every call goes through Core\Geo\GeocodingThrottle, the one site-wide
 * limiter, so a task and a form lookup never land in the same second. On a
 * site without a real cron this is slow; that is acceptable, because
 * coordinates are a convenience and typing them by hand always works.
 *
 * **Three outcomes, never two** (GeocodingResult, issue #1491): found,
 * unknown — a valid 200 with an empty list — and unavailable — no
 * response, any other status, or a body that is not the promised list.
 * Only « unknown » may be recorded as a property of the address; a caller
 * that receives « unavailable » stamps nothing and retries later, its
 * background task after RETRY_AFTER_UNAVAILABLE_SECONDS.
 *
 * NEVER called directly from a web request. An outbound HTTP call on a
 * page load makes the page as slow as the slowest third party, and this
 * one is a free service with no availability promise. The one exception —
 * an address looked up while a form is being filled in (issue #642) —
 * goes through Core\Geo\AddressLocator, which caches, throttles the whole
 * site to one request per second and bounds each account.
 */
class GeocodingService
{
    private const ENDPOINT = 'https://nominatim.openstreetmap.org/search';
    public const TIMEOUT = 10;

    /** What PHP's HTTP stream, which this used before, followed by default. */
    private const MAX_REDIRECTS = 20;

    /**
     * Nominatim asks callers to identify themselves so an abusive client
     * can be contacted rather than silently blocked. The site's own base
     * URL is the honest identifier — a generic string would name this
     * software, not the installation actually making the requests.
     */
    private const USER_AGENT_PREFIX = 'ScoutMagic/1.0';

    public function __construct(
        private string $contactUrl = '',
        private readonly BoundedHttpClient $http = new BoundedHttpClient()
    ) {
    }

    /**
     * Retried later, by every caller that runs in the background, after an
     * UNAVAILABLE answer: a task that hits one stops its pass there and
     * re-arms itself this far ahead, rather than trying the next row
     * against a service that just refused or did not answer. Nominatim's
     * usage policy asks a client that is refused (429) to back off; a
     * five-second re-arm would be one request every five seconds into the
     * refusal, and one journal line each. Half an hour lets a short outage
     * pass and keeps a long one — or a ban — to 48 tries a day.
     */
    public const RETRY_AFTER_UNAVAILABLE_SECONDS = 1800;

    /**
     * Found, unknown or unavailable — see GeocodingResult. An address too
     * thin to search is UNKNOWN without anything being sent: asking again
     * changes nothing until the address itself does.
     */
    public function geocode(?string $address, ?string $postalCode, ?string $city, ?string $country): GeocodingResult
    {
        $query = $this->buildQuery($address, $postalCode, $city, $country);
        if ($query === null) {
            return GeocodingResult::unknown();
        }

        return $this->lookup($query);
    }

    /**
     * Reads the HTTP status before the body (issue #1491). Only a 200
     * carrying a JSON list is an answer: an empty list is UNKNOWN, a first
     * entry with numeric coordinates is FOUND. Anything else — no response,
     * any other status, a 200 whose body is not that list (an HTML error
     * page from a proxy, a truncated read) — is UNAVAILABLE, because none
     * of it is the service saying it does not know the address.
     */
    private function lookup(string $query): GeocodingResult
    {
        $url = self::ENDPOINT . '?' . http_build_query([
            'q' => $query,
            'format' => 'jsonv2',
            'limit' => 1,
        ]);

        $reply = $this->fetch($url);
        if ($reply === null) {
            return GeocodingResult::unavailable(GeocodingResult::STATUS_NETWORK);
        }
        if ($reply['status'] !== 200) {
            return GeocodingResult::unavailable((string) $reply['status']);
        }

        // Decoded without turning objects into arrays: `{}` would otherwise
        // become `[]`, the empty list that means UNKNOWN, and a body that is
        // not the promised list would cost the address its retries.
        $decoded = json_decode($reply['body']);
        if (!is_array($decoded)) {
            return GeocodingResult::unavailable('200');
        }
        if ($decoded === []) {
            return GeocodingResult::unknown();
        }

        $first = $decoded[0];
        $lat = $first instanceof \stdClass ? ($first->lat ?? null) : null;
        $lon = $first instanceof \stdClass ? ($first->lon ?? null) : null;
        if (!is_numeric($lat) || !is_numeric($lon)) {
            // A result without coordinates is not the format the service
            // promises — about the service, like a body that is not JSON,
            // so nothing is concluded about the address.
            return GeocodingResult::unavailable('200');
        }

        return GeocodingResult::found(new GeoPoint((float) $lat, (float) $lon));
    }

    /**
     * The same lookup for an address typed as one line — how the carpool
     * module stores an outing's place (« Gîte de Han-sur-Lesse, rue des
     * Grottes 12 »), where there is no separate city to require.
     *
     * The bar is lower than geocode()'s, and it can be: the point it
     * produces is shown to the chief on a map with its origin marked (« trouvé
     * depuis l'adresse »), where a wrong one is one drag away from right.
     * A line too short to mean a place is still never sent, and is UNKNOWN.
     */
    public function geocodeLine(?string $line): GeocodingResult
    {
        $line = self::clean($line);
        if ($line === null || mb_strlen($line) < 4) {
            return GeocodingResult::unknown();
        }

        return $this->lookup($line);
    }

    /**
     * A place with only a name has nothing to geocode: sending "Le pré de
     * Jules" to a gazetteer returns whatever it feels like, and a
     * confidently wrong pin is worse than no pin. At least a city or a
     * postal code is required.
     */
    private function buildQuery(?string $address, ?string $postalCode, ?string $city, ?string $country): ?string
    {
        $city = self::clean($city);
        $postalCode = self::clean($postalCode);
        if ($city === null && $postalCode === null) {
            return null;
        }

        $parts = array_values(array_filter([
            self::clean($address),
            $postalCode,
            $city,
            self::clean($country),
        ], static fn(?string $p): bool => $p !== null));

        return implode(', ', $parts);
    }

    private static function clean(?string $value): ?string
    {
        $value = $value !== null ? trim($value) : null;

        return $value !== null && $value !== '' ? $value : null;
    }

    /**
     * The one place a request leaves — protected so a test can answer in
     * its stead (no test reaches the network).
     *
     * @return array{status: int, body: string}|null null when no HTTP
     *         response arrived at all; otherwise the status of the LAST
     *         response (a redirect's target, when one was followed) and
     *         its body, possibly empty
     */
    protected function fetch(string $url): ?array
    {
        $userAgent = self::USER_AGENT_PREFIX
            . ($this->contactUrl !== '' ? ' (+' . $this->contactUrl . ')' : '');

        // A 4xx/5xx body is read like any other, so the status below is
        // known and not guessed.
        $response = $this->http->request(
            'GET',
            $url,
            ["User-Agent: {$userAgent}", 'Accept: application/json'],
            timeoutSeconds: self::TIMEOUT,
            maxRedirects: self::MAX_REDIRECTS
        );
        $status = self::statusOf($response->headers);
        if ($status === null) {
            return null;
        }

        return ['status' => $status, 'body' => $response->body ?? ''];
    }

    /**
     * The status of the last response among the header lines received —
     * one status line per response, a followed redirect
     * included, so the last one is the answer. Null when there is none.
     *
     * @param list<string>|array<int, string> $headers
     */
    public static function statusOf(array $headers): ?int
    {
        $status = null;
        foreach ($headers as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $matches) === 1) {
                $status = (int) $matches[1];
            }
        }

        return $status;
    }
}
