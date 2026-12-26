<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall\SecondOpinion;

use Core\Http\BoundedHttpClient;
use Core\Security\Firewall\AddressRange;

/**
 * Fetches the CrowdSec « Raw IP List » and puts it in place (#2108, D4 a).
 * Whatever goes wrong, the list already here stays.
 *
 * The endpoint answers one address or CIDR block per line, over HTTP Basic,
 * once every 24 hours for a free account and 429 before that.
 * https://docs.crowdsec.net/u/integrations/rawiplist
 */
final class BlocklistDownload
{
    /**
     * About 280 000 IPv4 addresses. Below the 5 MB at which CrowdSec cuts an
     * uncompressed answer without saying so: a list that long is cut here,
     * where the last line is known to be incomplete.
     */
    public const MAX_BYTES = 4 * 1024 * 1024;

    /** A block wider than this is a mistake, and would hold back whole countries. */
    private const WIDEST_IPV4_PREFIX = 8;
    private const WIDEST_IPV6_PREFIX = 16;

    public function __construct(
        private BoundedHttpClient $http,
        private Blocklist $blocklist,
        private OpinionSettings $settings
    ) {
    }

    public function run(CrowdSecAccess $access, float $timeoutSeconds, \DateTimeImmutable $now): DownloadOutcome
    {
        $outcome = $this->fetch($access, $timeoutSeconds, $now);
        $this->settings->noteDownload($outcome, $now);

        return $outcome;
    }

    private function fetch(CrowdSecAccess $access, float $timeoutSeconds, \DateTimeImmutable $now): DownloadOutcome
    {
        $response = $this->http->request(
            'GET',
            $access->url,
            [
                'Authorization: Basic ' . base64_encode($access->username . ':' . $access->password),
                'Accept: text/plain',
                'User-Agent: ScoutMagic',
            ],
            timeoutSeconds: $timeoutSeconds,
            maxBytes: self::MAX_BYTES
        );
        $status = $response->status();
        if ($response->body === null || $status !== 200) {
            return match ($status) {
                401, 403, 404 => DownloadOutcome::Refused,
                429 => DownloadOutcome::AlreadyToday,
                default => DownloadOutcome::Unavailable,
            };
        }
        if (trim($response->body) === '') {
            return DownloadOutcome::EmptyList;
        }
        $entries = self::parse($response->body);
        if ($entries === null) {
            return DownloadOutcome::Unavailable;
        }
        if ($entries === []) {
            return DownloadOutcome::EmptyList;
        }
        $this->blocklist->replace($entries, $now);

        return DownloadOutcome::Updated;
    }

    /** @return list<string>|null Blocklist records; null when it is not a list of addresses: an error page */
    private static function parse(string $body): ?array
    {
        if (strlen($body) >= self::MAX_BYTES) {
            $body = substr($body, 0, (int) strrpos($body, "\n"));
        }
        $entries = [];
        $unread = 0;
        for ($line = strtok($body, "\r\n"); $line !== false; $line = strtok("\r\n")) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $range = AddressRange::parse($line);
            if ($range === null) {
                $unread++;
            } elseif (!self::isTooWide($range)) {
                $entries[] = Blocklist::record($range);
            }
        }

        return $unread > count($entries) ? null : $entries;
    }

    private static function isTooWide(AddressRange $range): bool
    {
        // Nobody's address starts with ::/16, and such a block could swallow
        // every IPv4 address in the form Blocklist holds them.
        return $range->isIpv6()
            ? $range->prefix < self::WIDEST_IPV6_PREFIX || str_starts_with($range->bounds()[0], "\0\0")
            : $range->prefix < self::WIDEST_IPV4_PREFIX;
    }
}
