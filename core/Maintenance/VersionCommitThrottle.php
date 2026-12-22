<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Maintenance;

use Core\Security\EncryptionService;
use Core\Security\HumanCheck\HumanCheckRateLimitRepository;
use Core\Security\RateLimitAddress;

/**
 * The hourly ceiling on `GET /api/version?commit=`, per source (issue #1919).
 *
 * A development build hides its commit, but answers whether a given one is
 * the right one — `scripts/release.sh` needs that. The candidates are no
 * secret, though: the commits of `main` are public, and a few dozen recent
 * ones tried in a row say exactly which fixes a site still lacks.
 *
 * **Every comparison counts, a good one included**: an answer is what is
 * being rationed, not a mistake. The release script asks once per run.
 *
 * Counted per client network (`RateLimitAddress`), kept as the hash the
 * human-check limits already store (`human_check_rate_limits`, purged by
 * its own task) and never as the address. A refusal is not journaled: the
 * caller is told nothing, and neither the site nor an account is at stake.
 */
final class VersionCommitThrottle
{
    /** Repeated in scripts/release.sh, which has to stay under it. */
    public const MAX_PER_HOUR = 5;

    /** The key of this limit among the human-check counters. */
    public const FORM_KEY = 'version_commit';

    public function __construct(
        private HumanCheckRateLimitRepository $attempts,
        private EncryptionService $encryption
    ) {
    }

    /**
     * Whether this comparison may be answered, and counts it. An empty
     * address (a CLI context, a server that did not say) is not a source to
     * limit. A counter that cannot be read answers nothing: what is withheld
     * is a convenience, never the version itself.
     */
    public function admit(?string $ipAddress): bool
    {
        if ($ipAddress === null || trim($ipAddress) === '') {
            return true;
        }

        try {
            $sourceHash = $this->encryption->blindIndex(RateLimitAddress::key($ipAddress), 'human_check_ip');
            $since = (new \DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:s');

            // Before writing, so a flood past the ceiling adds no row; after
            // writing, so requests sent together cannot all pass the first.
            if ($this->attempts->countSince($sourceHash, self::FORM_KEY, $since) >= self::MAX_PER_HOUR) {
                return false;
            }
            $this->attempts->record($sourceHash, self::FORM_KEY);

            return $this->attempts->countSince($sourceHash, self::FORM_KEY, $since) <= self::MAX_PER_HOUR;
        } catch (\Throwable $e) {
            // The class, never the message (SECURITY.md, technical errors).
            error_log('ScoutMagic: ' . self::class . ' could not count a comparison (' . $e::class . ').');

            return false;
        }
    }
}
