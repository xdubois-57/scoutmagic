<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\HumanCheck;

use Core\Config\SettingService;
use Core\Journal\JournalService;
use Core\Security\EncryptionService;
use Core\Security\RateLimitAddress;

/**
 * Generic anti-bot protection for a public form submitted by a
 * non-identified session — ARCHITECTURE.md §8, ITERATION 1's "core
 * component, three integration points" spec. Three cumulative barriers,
 * none visible to a human: a honeypot field, a minimum-delay-since-render
 * check, and a per-IP sliding-window rate limit. A form only needs
 * partials/human_check_fields.html.twig plus one verify() call — nothing
 * here is specific to any single form or module.
 *
 * Stateless by design: the trap field's name and the render timestamp
 * travel inside the form itself, HMAC-signed (EncryptionService::
 * blindIndex(), the same technique as every other blind-indexed value in
 * this codebase) with a key derived from the existing master key via
 * secrets.enc — never stored server-side. A session-based challenge would
 * break the moment a user has two tabs open, or a PWA is restored from a
 * frozen state; a signature is what stops a forged timestamp instead.
 *
 * Never touches $_SESSION or $_POST (ARCHITECTURE.md §13) — the caller
 * (a Controller) reads the request, decides whether the session is
 * identified, and passes both in. "This person is identified" is always
 * an input, never something this service resolves itself.
 */
class HumanCheckService
{
    /**
     * The longest window a form may count over, in minutes — an override given
     * to verify() is held to it, and the daily purge keeps a row this long
     * whatever the window setting says, so a form counting over an hour is
     * never counting over rows the purge already took (issue #1267).
     */
    public const LONGEST_WINDOW_MINUTES = 60;

    /**
     * The reason of a refusal by the per-account ceiling (issue #1536), the
     * one rejection a caller tells apart: the signed-in person is told why,
     * since nothing about a bot is learnt from it.
     */
    public const ACCOUNT_RATE_LIMITED = 'account_rate_limited';

    private const TOKEN_VERSION = 'v1';
    private const TOKEN_FIELD = 'human_check_token';

    /** @var (\Closure(): void)|null */
    private ?\Closure $honeypotListener = null;

    public function __construct(
        private EncryptionService $encryption,
        private HumanCheckRateLimitRepository $rateLimitRepository,
        private SettingService $settings,
        private JournalService $journal
    ) {
    }

    /**
     * Who to tell that a honeypot was filled: the application firewall
     * (Core\Security\Firewall\Firewall::noteFilledHoneypot(), #2108). The
     * refusal is the same with or without it.
     *
     * @param \Closure(): void $listener
     */
    public function onHoneypotFilled(\Closure $listener): void
    {
        $this->honeypotListener = $listener;
    }

    /**
     * Called when a protected form is rendered (GET, or a re-render after
     * a rejected submission) — never cached, a fresh trap field name and
     * timestamp every time.
     */
    public function generateChallenge(string $formKey): HumanCheckChallenge
    {
        $trapField = 'hc_' . bin2hex(random_bytes(6));
        $timestamp = time();
        $signature = $this->sign($formKey, $trapField, $timestamp);
        $tokenValue = base64_encode((string) json_encode(['f' => $trapField, 't' => $timestamp, 's' => $signature]));

        return new HumanCheckChallenge($trapField, $tokenValue);
    }

    /**
     * @param array<string, mixed> $formData Every submitted field
     *   (Request::getBodyAll()) — the trap field's real name isn't known
     *   ahead of time, so the full body is needed, not one key.
     * @param bool $enforceRateLimit Set false to skip the third barrier
     *   only.
     * @param int|null $rateLimitWindowMinutes This form's own window, in place
     *   of the `human_check_rate_limit_window_minutes` setting — null keeps the
     *   setting. See AuthController: the magic-link form counts a whole hour,
     *   not ten minutes (issue #1267).
     * @param int|null $rateLimitMaxAttempts This form's own ceiling inside that
     *   window, in place of `human_check_rate_limit_max_attempts`.
     * @param int|null $sessionAccountId The signed-in account, for a form that
     *   holds an identified session to a ceiling of its own (issue #1536).
     * @param int|null $accountMaxPerHour That ceiling, per account and per
     *   hour. With both set, an identified session still skips the three
     *   barriers — it has shown it is a person — but not the count; with
     *   either null it is accepted unconditionally, as before.
     */
    public function verify(
        string $formKey,
        bool $sessionIdentified,
        array $formData,
        ?string $ipAddress,
        bool $enforceRateLimit = true,
        ?int $rateLimitWindowMinutes = null,
        ?int $rateLimitMaxAttempts = null,
        ?int $sessionAccountId = null,
        ?int $accountMaxPerHour = null
    ): HumanCheckResult {
        // Explicit short-circuit, not an optimization — module spec:
        // "aucune des trois barrières ne s'applique" for an identified
        // session. Only a per-account ceiling, where the form asks for
        // one, still counts it (issue #1536).
        if ($sessionIdentified) {
            return $sessionAccountId !== null && $accountMaxPerHour !== null
                ? $this->admitAccount($formKey, $sessionAccountId, $accountMaxPerHour)
                : HumanCheckResult::accepted();
        }

        $decoded = $this->decodeToken((string) ($formData[self::TOKEN_FIELD] ?? ''));
        if ($decoded === null) {
            return $this->reject($formKey, 'invalid_token');
        }
        [$trapField, $timestamp, $signature] = $decoded;

        if (!hash_equals($this->sign($formKey, $trapField, $timestamp), $signature)) {
            return $this->reject($formKey, 'invalid_signature');
        }

        // Barrier 1: honeypot. A human never sees or fills this field
        // (hidden via CSS class, tabindex="-1", aria-hidden — never
        // type="hidden", which real bots simply skip over).
        if (trim((string) ($formData[$trapField] ?? '')) !== '') {
            if ($this->honeypotListener !== null) {
                ($this->honeypotListener)();
            }

            return $this->reject($formKey, 'honeypot_filled');
        }

        // Barrier 2: minimum delay since render, capped by a maximum age
        // so a form left open for hours can't be replayed indefinitely.
        $elapsedSeconds = time() - $timestamp;
        $minDelaySeconds = (int) $this->settings->get('human_check_min_delay_seconds', null, 3);
        if ($elapsedSeconds < $minDelaySeconds) {
            return $this->reject($formKey, 'submitted_too_fast');
        }

        $maxAgeSeconds = (int) $this->settings->get('human_check_form_validity_seconds', null, 14400);
        if ($elapsedSeconds > $maxAgeSeconds) {
            return $this->reject($formKey, 'form_expired');
        }

        // Barrier 3: per-IP sliding window. Skipped entirely when the
        // caller opted out or has no IP to
        // check (CLI context) — degrades to "barrier not applied" rather
        // than rejecting, since it's genuinely inapplicable, not failed.
        if ($enforceRateLimit && $ipAddress !== null && $ipAddress !== '') {
            // Hashed, never stored in clear — SECURITY.md: an IP address
            // is personal data. Same HMAC technique as every blind index
            // in this codebase, exact-match only, never reversible. Keyed
            // on the client's network, not the one address: an IPv6
            // subscriber has a whole /64 to rotate through (issue #1128).
            $ipHash = $this->encryption->blindIndex(RateLimitAddress::key($ipAddress), 'human_check_ip');
            // Only a form's own window is held to the longest one the purge keeps;
            // the window setting is the administrator's, and the purge honours it.
            $windowMinutes = $rateLimitWindowMinutes !== null
                ? min(self::LONGEST_WINDOW_MINUTES, $rateLimitWindowMinutes)
                : (int) $this->settings->get('human_check_rate_limit_window_minutes', null, 10);
            $maxAttempts = $rateLimitMaxAttempts
                ?? (int) $this->settings->get('human_check_rate_limit_max_attempts', null, 5);
            $since = (new \DateTimeImmutable('-' . $windowMinutes . ' minutes'))->format('Y-m-d H:i:s');

            if (!$this->rateLimitRepository->admit($ipHash, $formKey, $since, $maxAttempts)) {
                return $this->reject($formKey, 'rate_limited');
            }
        }

        return HumanCheckResult::accepted();
    }

    /**
     * A signed-in account sent a form that sends mail to an address it typed
     * and notifies the managers (issue #1536): without a ceiling it could
     * do so without end. Counted over the longest window the purge keeps
     * (an hour), in the same table, under a blind index of the account in
     * a purpose of its own — never an IP and never the id in clear.
     */
    private function admitAccount(string $formKey, int $accountId, int $maxPerHour): HumanCheckResult
    {
        $accountHash = $this->encryption->blindIndex((string) $accountId, 'human_check_account');
        $since = (new \DateTimeImmutable('-' . self::LONGEST_WINDOW_MINUTES . ' minutes'))->format('Y-m-d H:i:s');
        if (!$this->rateLimitRepository->admit($accountHash, $formKey, $since, $maxPerHour)) {
            return $this->reject($formKey, self::ACCOUNT_RATE_LIMITED);
        }

        return HumanCheckResult::accepted();
    }

    private function reject(string $formKey, string $reason): HumanCheckResult
    {
        // Never the IP, never the trap field's content, never anything
        // that could identify the submitter — just which form was
        // involved. event_log.ip_address still gets populated by
        // JournalService::log() itself (same as every other journal
        // entry in this codebase); this is only about not ALSO
        // duplicating it into context, unlike a few other log() call
        // sites do.
        $this->journal->log(
            'core',
            'human_check_failed',
            'security',
            'Échec de la vérification anti-robot',
            ['form' => $formKey]
        );

        return HumanCheckResult::rejected($reason);
    }

    private function sign(string $formKey, string $trapField, int $timestamp): string
    {
        return $this->encryption->blindIndex(
            self::TOKEN_VERSION . ':' . $formKey . ':' . $trapField . ':' . $timestamp,
            'human_check_sign'
        );
    }

    /**
     * @return array{0: string, 1: int, 2: string}|null
     */
    private function decodeToken(string $token): ?array
    {
        if ($token === '') {
            return null;
        }

        $raw = base64_decode($token, true);
        if ($raw === false) {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (
            !is_array($decoded)
            || !isset($decoded['f'], $decoded['t'], $decoded['s'])
            || !is_string($decoded['f'])
            || !is_numeric($decoded['t'])
            || !is_string($decoded['s'])
        ) {
            return null;
        }

        return [$decoded['f'], (int) $decoded['t'], $decoded['s']];
    }
}
