<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall\SecondOpinion;

use Core\Http\BoundedHttpResponse;

/** One answer of a ReputationService: a score, or the reason there is none. */
final readonly class ReputationReply
{
    private const LONGEST_PAUSE_SECONDS = 86400;

    private function __construct(
        public ?int $score,
        public ?ReputationProblem $problem = null,
        public ?int $retryAfterSeconds = null
    ) {
    }

    public static function scored(int $score): self
    {
        return new self($score);
    }

    public static function failed(ReputationProblem $problem, ?int $retryAfterSeconds = null): self
    {
        return new self(null, $problem, $retryAfterSeconds);
    }

    /**
     * Reads the status first, then `data.<field>`. Anything that is not a
     * number from 0 to 100 is no score: never guessed, never clamped. A
     * fraction is rounded down: 99.9 is not the 100 that costs a week.
     */
    public static function fromResponse(BoundedHttpResponse $response, string $field): self
    {
        $data = self::dataOf($response);
        if ($data instanceof ReputationProblem) {
            return self::failed($data, self::retryAfter($response));
        }
        $score = $data[$field] ?? null;

        return (is_int($score) || is_float($score)) && $score >= 0 && $score <= 100
            ? self::scored((int) $score)
            : self::failed(ReputationProblem::Unavailable);
    }

    /** @return array<mixed>|ReputationProblem the answer's `data` */
    public static function dataOf(BoundedHttpResponse $response): array|ReputationProblem
    {
        $status = $response->status();
        if (!$response->completed() || $status !== 200) {
            return match ($status) {
                401, 403 => ReputationProblem::KeyRefused,
                429 => ReputationProblem::RateLimited,
                default => ReputationProblem::Unavailable,
            };
        }
        $decoded = json_decode((string) $response->body, true);
        $data = is_array($decoded) ? ($decoded['data'] ?? null) : null;

        return is_array($data) ? $data : ReputationProblem::Unavailable;
    }

    private static function retryAfter(BoundedHttpResponse $response): ?int
    {
        foreach ($response->headers as $line) {
            if (preg_match('/^Retry-After:\s*(\d{1,9})\s*$/i', $line, $match) === 1) {
                return min(self::LONGEST_PAUSE_SECONDS, max(1, (int) $match[1]));
            }
        }

        return null;
    }
}
