<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall\SecondOpinion;

use Core\Http\BoundedHttpClient;

/**
 * reportedIP (Germany). `GET /check` costs one lookup, `GET /verify-key`
 * none; the key goes in `X-Key`.
 * https://reportedip.com/docs/api/check-and-report/
 */
final class ReportedIpService implements ReputationService
{
    public const ID = 'reportedip';
    public const LABEL = 'ReportedIP';
    private const BASE = 'https://reportedip.com/wp-json/reportedip/v2/';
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
        return 'ReportedIP (Allemagne, UE)';
    }

    public function country(): string
    {
        return 'Allemagne';
    }

    public function transfersOutsideEea(): bool
    {
        return false;
    }

    public function dailyQuota(): int
    {
        return 1000;
    }

    public function score(string $address, #[\SensitiveParameter] string $key): ReputationReply
    {
        $response = $this->http->request(
            'GET',
            self::BASE . 'check?' . http_build_query(['ip' => $address]),
            self::headers($key),
            timeoutSeconds: SecondOpinion::TIMEOUT_SECONDS,
            maxBytes: self::MAX_BYTES
        );

        return ReputationReply::fromResponse($response, 'abuseConfidencePercentage');
    }

    public function testKey(#[\SensitiveParameter] string $key): ReputationReply
    {
        $response = $this->http->request(
            'GET',
            self::BASE . 'verify-key',
            self::headers($key),
            timeoutSeconds: SecondOpinion::TEST_TIMEOUT_SECONDS,
            maxBytes: self::MAX_BYTES
        );
        $data = ReputationReply::dataOf($response);
        if ($data instanceof ReputationProblem) {
            return ReputationReply::failed($data);
        }

        return ($data['valid'] ?? false) === true
            ? ReputationReply::scored(0)
            : ReputationReply::failed(ReputationProblem::KeyRefused);
    }

    public function testCostsALookup(): bool
    {
        return false;
    }

    /** @return list<string> */
    private static function headers(#[\SensitiveParameter] string $key): array
    {
        return ['X-Key: ' . $key, 'Accept: application/json', 'User-Agent: ScoutMagic'];
    }
}
