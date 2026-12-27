<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall\SecondOpinion;

use Core\Http\BoundedHttpClient;

/**
 * AbuseIPDB (United States). `GET /check`, the key in `Key`. No endpoint
 * verifies a key alone, so the test looks a loopback address up and costs
 * one of the day's lookups.
 * https://docs.abuseipdb.com/api/v2
 */
final class AbuseIpDbService implements ReputationService
{
    public const ID = 'abuseipdb';
    public const LABEL = 'AbuseIPDB';
    private const CHECK = 'https://api.abuseipdb.com/api/v2/check?';
    private const MAX_BYTES = 65536;

    public function __construct(private BoundedHttpClient $http)
    {
    }

    public function id(): string
    {
        return self::ID;
    }

    public function label(): string
    {
        return self::LABEL;
    }

    public function processorName(): string
    {
        return 'AbuseIPDB (États-Unis, hors UE)';
    }

    public function country(): string
    {
        return 'États-Unis';
    }

    public function transfersOutsideEea(): bool
    {
        return true;
    }

    public function dailyQuota(): int
    {
        return 1000;
    }

    public function score(string $address, #[\SensitiveParameter] string $key): ReputationReply
    {
        return $this->check($address, $key, SecondOpinion::TIMEOUT_SECONDS);
    }

    public function testKey(#[\SensitiveParameter] string $key): ReputationReply
    {
        return $this->check('127.0.0.1', $key, SecondOpinion::TEST_TIMEOUT_SECONDS);
    }

    public function testCostsALookup(): bool
    {
        return true;
    }

    private function check(string $address, #[\SensitiveParameter] string $key, float $timeout): ReputationReply
    {
        $response = $this->http->request(
            'GET',
            self::CHECK . http_build_query(['ipAddress' => $address]),
            ['Key: ' . $key, 'Accept: application/json', 'User-Agent: ScoutMagic'],
            timeoutSeconds: $timeout,
            maxBytes: self::MAX_BYTES
        );

        return ReputationReply::fromResponse($response, 'abuseConfidenceScore');
    }
}
