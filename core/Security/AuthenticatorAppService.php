<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

use Core\Journal\JournalService;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Writer\PngWriter;

/**
 * The authenticator app of an account (issue #2261, decisions D3, D4,
 * D10): adding it, checking its codes at login, replacing and removing it.
 *
 * **Every code is counted before it is compared** (SECURITY.md § 8),
 * through the login's own LoginThrottler, on two axes: the ACCOUNT — under
 * a key of its own, never the address's, so a right password, which clears
 * the address's failures, never clears the code's — and the SOURCE, shared
 * with the password attempts. A right code takes its own failures back,
 * the source's never, exactly as a right password does.
 *
 * **A code is accepted once.** The period it belongs to must be later than
 * the last one accepted for the account, which one conditional UPDATE
 * moves forward (AuthenticatorAppRepository::acceptPeriod()). The same
 * code, typed again or sent twice at once, is refused; so is the code of
 * an earlier period once a later one has been used.
 *
 * **The secret is shown only while it is being added**, from the session
 * (PendingAuthenticatorEnrolment) — its QR code, its `otpauth://` link and
 * the key to type by hand. Once saved it is never shown again, never
 * journaled and never written into an e-mail: the security e-mail says an
 * app was added, nothing more.
 */
class AuthenticatorAppService
{
    /** The blind-index purpose of the account axis of the code throttle. */
    public const THROTTLE_PURPOSE = 'login_totp_account';

    /** Pixels; scanned from a laptop screen at arm's length. */
    private const QR_SIZE = 320;

    public function __construct(
        private AuthenticatorAppRepository $apps,
        private LoginThrottler $throttler,
        private EncryptionService $encryption,
        private string $siteName,
        // Trailing and optional: without them nothing is reported nor
        // journaled. Production always wires both.
        private ?AccountSecurityAlertService $alerts = null,
        private ?JournalService $journal = null
    ) {
    }

    public function isConfigured(int $userAccountId): bool
    {
        return $this->apps->exists($userAccountId);
    }

    public function find(int $userAccountId): ?AuthenticatorApp
    {
        return $this->apps->find($userAccountId);
    }

    /**
     * What the « Ajoutez votre compte » step shows for $secret: the key to
     * type, the `otpauth://` link a phone opens its app with, and the same
     * link as a QR code (a PNG data URI, drawn here: the secret never
     * leaves the server for a QR service).
     *
     * @return array{key: string, uri: string, qr_data_uri: string}
     */
    public function provisioning(string $secret, string $email): array
    {
        $key = Base32::encode($secret);
        $issuer = $this->issuer();
        $uri = 'otpauth://totp/' . rawurlencode($issuer) . ':' . rawurlencode($email)
            . '?secret=' . $key . '&issuer=' . rawurlencode($issuer);

        $qr = (new Builder(writer: new PngWriter(), data: $uri, size: self::QR_SIZE, margin: 10))->build();

        return ['key' => Base32::grouped($key), 'uri' => $uri, 'qr_data_uri' => $qr->getDataUri()];
    }

    /**
     * Save $secret as the account's app once $code proves the app holds it,
     * replacing the app it had in the same statement. A wrong code writes
     * nothing: the old app, if any, keeps working.
     */
    public function enrol(int $userAccountId, string $secret, string $code, string $ip, ?int $now = null): TotpCodeCheck
    {
        return $this->enrolAlongside($userAccountId, $secret, $code, $ip, static fn(): bool => true, $now)
            ?? throw new \LogicException('Nothing written alongside could refuse.');
    }

    /**
     * enrol(), with $alongside written in the same transaction as the app —
     * the assistant's password (issue #2261): both are saved, or neither.
     * Nothing is reported before both are.
     *
     * @param \Closure(): bool $alongside false undoes the app too
     * @return TotpCodeCheck|null null when the code was right but $alongside refused
     */
    public function enrolAlongside(
        int $userAccountId,
        string $secret,
        string $code,
        string $ip,
        \Closure $alongside,
        ?int $now = null
    ): ?TotpCodeCheck {
        $now ??= time();
        $locked = $this->admit($userAccountId, $ip);
        if ($locked !== null) {
            return $locked;
        }

        $period = Totp::matchingPeriod($secret, $code, $now);
        if ($period === null) {
            return TotpCodeCheck::refused();
        }

        $replaced = $this->apps->saveAlongside($userAccountId, $secret, $period, $alongside);
        if ($replaced === null) {
            return null;
        }
        $this->throttler->clearFailures($this->accountKey($userAccountId));
        $this->alerts?->report(
            $userAccountId,
            $replaced ? AccountSecurityChange::AuthenticatorAppReplaced : AccountSecurityChange::AuthenticatorAppAdded
        );

        return TotpCodeCheck::accepted($replaced);
    }

    /**
     * Check a code typed after a right password. Refused, without a word
     * of difference, for an account that has no app.
     */
    public function verifyLoginCode(int $userAccountId, string $code, string $ip, ?int $now = null): TotpCodeCheck
    {
        $now ??= time();
        $locked = $this->admit($userAccountId, $ip);
        if ($locked !== null) {
            return $locked;
        }

        $stored = $this->apps->secretOf($userAccountId);
        if ($stored === null) {
            return TotpCodeCheck::refused();
        }

        $period = Totp::matchingPeriod($stored['secret'], $code, $now);
        if ($period === null || !$this->apps->acceptPeriod($userAccountId, $period)) {
            return TotpCodeCheck::refused();
        }

        $this->throttler->clearFailures($this->accountKey($userAccountId));

        return TotpCodeCheck::accepted();
    }

    /**
     * The holder removes their own app (« Retirer »). The caller has asked
     * the AuthenticatorAppRemovalGuard first.
     *
     * @return bool whether there was one
     */
    public function remove(int $userAccountId): bool
    {
        if (!$this->apps->delete($userAccountId)) {
            return false;
        }
        $this->alerts?->report($userAccountId, AccountSecurityChange::AuthenticatorAppRemoved);

        return true;
    }

    /**
     * The staff removes a member's app, the phone being lost (decision
     * D16; the page that offers it is part D of the chantier). The holder
     * is told who acted — $actorName, in the e-mail only — and the journal
     * keeps both identifiers, the actor as the author of the line.
     *
     * @return bool whether there was one
     */
    public function removeByStaff(int $userAccountId, int $actorAccountId, ?string $actorName): bool
    {
        if (!$this->apps->delete($userAccountId)) {
            return false;
        }
        $this->announceRemovalByStaff($userAccountId, $actorAccountId, $actorName);

        return true;
    }

    /**
     * The journal line and the security e-mail of a removal by the staff,
     * apart from the deletion itself: Core\Security\MemberSignInService
     * deletes inside the transaction that also closes the sessions, and
     * announces only once it committed.
     */
    public function announceRemovalByStaff(int $userAccountId, int $actorAccountId, ?string $actorName): void
    {
        try {
            $this->journal?->log(
                'core',
                'authenticator_app_removed_by_staff',
                'security',
                'Application d\'authentification d\'un compte retirée par le staff',
                ['user_account_id' => $userAccountId, 'actor_account_id' => $actorAccountId],
                $actorAccountId
            );
        } catch (\Throwable) {
            // The app is gone; a journal hiccup must not turn that into an error page.
        }
        $this->alerts?->report(
            $userAccountId,
            AccountSecurityChange::AuthenticatorAppRemovedByStaff,
            null,
            $actorName
        );
    }

    /**
     * Count the attempt, or refuse it: null when admitted, the lockout
     * otherwise — journaled at `security`, with its length and nothing else.
     */
    private function admit(int $userAccountId, string $ip): ?TotpCodeCheck
    {
        $lockout = $this->throttler->admitAttempt($this->accountKey($userAccountId), $ip);
        if ($lockout === 0) {
            return null;
        }

        try {
            $this->journal?->log(
                'core',
                'totp_lockout',
                'security',
                'Codes d\'application d\'authentification temporairement refusés (trop de tentatives)',
                ['locked_seconds' => $lockout],
                $userAccountId
            );
        } catch (\Throwable) {
            // The refusal stands without its line.
        }

        return TotpCodeCheck::locked($lockout);
    }

    private function accountKey(int $userAccountId): string
    {
        return $this->encryption->blindIndex((string) $userAccountId, self::THROTTLE_PURPOSE);
    }

    private function issuer(): string
    {
        $name = trim(str_replace(':', ' ', $this->siteName));

        return $name !== '' ? $name : 'ScoutMagic';
    }
}
