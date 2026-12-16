<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Url;

use Core\Journal\JournalService;
use Core\Security\EncryptionService;
use Core\Security\HumanCheck\HumanCheckRateLimitRepository;
use Core\Security\LoginRequestThrottleJournal;
use Core\Security\RateLimitAddress;

/**
 * The hourly ceiling on unknown codes tried at `GET /s/{code}`, per source
 * (issue #1586, SECURITY.md § 30).
 *
 * Short codes stay in clear because they are short on purpose, and because
 * trying one means asking this site — which SECURITY.md says limits and
 * journals those requests. It did neither. A code is six base-62
 * characters (about 36 bits), and one of the targets, a public
 * retrospective board, is otherwise reached only through a 256-bit token.
 *
 * **Only failures count.** A scout hall behind one connection may follow
 * many good links in an hour (SECURITY.md § 16); what an enumeration
 * produces is a stream of 404s. Past {@see self::MAX_FAILURES_PER_HOUR} of
 * them, the source is refused every code, valid ones included, for the
 * rest of the hour — answering « known » or « unknown » is exactly what
 * the ceiling exists to stop.
 *
 * Counted per client network (`RateLimitAddress`), kept as the hash the
 * human-check limits already store (`human_check_rate_limits`, purged by
 * its own task) and never as the address. The refusal is journaled once per
 * source and per hour (`login_request_throttled`, mechanism `short_url`),
 * never once per request.
 */
final class ShortUrlFailureThrottle
{
    public const MAX_FAILURES_PER_HOUR = 30;

    /** The key of this limit among the human-check counters. */
    public const FORM_KEY = 'short_url_miss';

    /** The answer to a refused request. It names no limit and no remedy beyond waiting. */
    public const REFUSAL_MESSAGE = 'Trop de demandes. Veuillez réessayer dans une heure.';

    public function __construct(
        private HumanCheckRateLimitRepository $attempts,
        private EncryptionService $encryption,
        private LoginRequestThrottleJournal $throttleJournal,
        private ?JournalService $journal = null
    ) {
    }

    /**
     * Whether this source has used up its failures for the hour; a refusal
     * is journaled (at most once an hour). An empty address (a CLI context,
     * a server that did not say) is not a source to limit.
     */
    public function isRefused(?string $ipAddress): bool
    {
        $sourceHash = $this->sourceHash($ipAddress);
        if ($sourceHash === null) {
            return false;
        }

        $since = (new \DateTimeImmutable('-' . LoginRequestThrottleJournal::WINDOW_SECONDS . ' seconds'))
            ->format('Y-m-d H:i:s');
        if ($this->attempts->countSince($sourceHash, self::FORM_KEY, $since) < self::MAX_FAILURES_PER_HOUR) {
            return false;
        }

        $this->report($sourceHash);

        return true;
    }

    /** Count one unknown code against this source. */
    public function recordFailure(?string $ipAddress): void
    {
        $sourceHash = $this->sourceHash($ipAddress);
        if ($sourceHash !== null) {
            $this->attempts->record($sourceHash, self::FORM_KEY);
        }
    }

    private function sourceHash(?string $ipAddress): ?string
    {
        if ($ipAddress === null || trim($ipAddress) === '') {
            return null;
        }

        return $this->encryption->blindIndex(RateLimitAddress::key($ipAddress), 'human_check_ip');
    }

    /**
     * One line per source and hour. A journal that refuses it costs the
     * refusal nothing: the request is turned away all the same.
     */
    private function report(string $sourceHash): void
    {
        try {
            $this->throttleJournal->record(
                $this->journal,
                LoginRequestThrottleJournal::MECHANISM_SHORT_URL,
                $sourceHash
            );
        } catch (\Throwable $e) {
            // A fixed sentence and the class, never the message (SECURITY.md
            // §2): the journal goes through the same database that may just
            // have refused, so the PHP error log is the one place left.
            error_log('ScoutMagic: ' . self::class . ' could not journal a refusal (' . $e::class . ').');
        }
    }
}
