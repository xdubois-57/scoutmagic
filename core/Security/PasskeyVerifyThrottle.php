<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

use Core\Journal\JournalService;
use Core\Security\HumanCheck\HumanCheckRateLimitRepository;

/**
 * The hourly ceiling on `POST /login/passkey/verify`, per source (issue
 * #1610).
 *
 * The route had none, while the magic link (issue #1267) and the password
 * (`LoginThrottler`) each have theirs. Since issue #1458 every rejected
 * assertion writes a `passkey_assertion_rejected` line, so a script posting
 * unreadable bodies in a loop wrote a journal line per request, without
 * bound, and the real security lines drowned in them.
 *
 * Asked **first**, before the body is read: the flood that matters is the
 * unreadable and challenge-less one, which would otherwise be refused, and
 * journaled, one request at a time. A request past the ceiling reaches
 * neither `WebAuthnService` nor its rejection line; the refusal is journaled
 * once per source and per hour (`login_request_throttled`, mechanism
 * `passkey`), the same aggregation the sign-in e-mails use.
 *
 * Counted per client network (an IPv4 address, an IPv6 /64 — `RateLimitAddress`),
 * kept as the hash the human-check limits already store
 * (`human_check_rate_limits`, purged by its own task) and never as the
 * address. **The ceiling is wide on purpose**: a legitimate sign-in is one
 * request, and a household, a school or a scout hall behind one connection
 * shares one address (SECURITY.md §16); a refusal here reads as a failed
 * sign-in to somebody who did nothing wrong.
 */
final class PasskeyVerifyThrottle
{
    public const MAX_PER_IP_PER_HOUR = 30;

    /** The key of this limit among the human-check counters. */
    public const FORM_KEY = 'passkey_verify';

    /**
     * The options request's own ceiling (issue #2043): each one leaves a
     * challenge in a session file. Twice the other, since a sign-in that
     * the person cancels asks for options and verifies nothing.
     */
    public const MAX_OPTIONS_PER_IP_PER_HOUR = 60;
    public const OPTIONS_FORM_KEY = 'passkey_options';

    /** The answer to a refused request. It names no limit and no remedy beyond waiting. */
    public const REFUSAL_MESSAGE = 'Trop de tentatives de connexion. Veuillez réessayer plus tard.';

    public function __construct(
        private HumanCheckRateLimitRepository $attempts,
        private EncryptionService $encryption,
        private LoginRequestThrottleJournal $throttleJournal,
        private ?JournalService $journal = null
    ) {
    }

    /**
     * Whether this request may go on, and counts it. An empty address (a
     * CLI context, a server that did not say) is not a source to limit:
     * the limit does not apply, it is not failed.
     */
    public function admit(?string $ipAddress): bool
    {
        return $this->admitUpTo(
            self::MAX_PER_IP_PER_HOUR,
            self::FORM_KEY,
            LoginRequestThrottleJournal::MECHANISM_PASSKEY,
            $ipAddress
        );
    }

    /** The same for `GET /login/passkey/options`, on a counter of its own. */
    public function admitOptions(?string $ipAddress): bool
    {
        return $this->admitUpTo(
            self::MAX_OPTIONS_PER_IP_PER_HOUR,
            self::OPTIONS_FORM_KEY,
            LoginRequestThrottleJournal::MECHANISM_PASSKEY_OPTIONS,
            $ipAddress
        );
    }

    /** @param LoginRequestThrottleJournal::MECHANISM_* $mechanism */
    private function admitUpTo(int $ceiling, string $formKey, string $mechanism, ?string $ipAddress): bool
    {
        if ($ipAddress === null || trim($ipAddress) === '') {
            return true;
        }

        $sourceHash = $this->encryption->blindIndex(RateLimitAddress::key($ipAddress), 'human_check_ip');
        $since = (new \DateTimeImmutable('-' . LoginRequestThrottleJournal::WINDOW_SECONDS . ' seconds'))
            ->format('Y-m-d H:i:s');

        if (!$this->attempts->admit($sourceHash, $formKey, $since, $ceiling)) {
            $this->report($mechanism, $sourceHash);

            return false;
        }

        return true;
    }

    /**
     * One line per ceiling, source and hour. A journal that refuses it costs the
     * refusal nothing: the request is turned away all the same, and the
     * failure is reported to the PHP error log (the class only).
     *
     * @param LoginRequestThrottleJournal::MECHANISM_* $mechanism
     */
    private function report(string $mechanism, string $sourceHash): void
    {
        try {
            $this->throttleJournal->record($this->journal, $mechanism, $sourceHash);
        } catch (\Throwable $e) {
            // A fixed sentence and the class, never the message (SECURITY.md
            // §2): the journal goes through the same database that may just
            // have refused, so the PHP error log is the one place left.
            error_log('ScoutMagic: ' . self::class . ' could not journal a refusal (' . $e::class . ').');
        }
    }
}
