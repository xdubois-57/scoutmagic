<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

use Core\Journal\JournalService;

class PasswordAuthMethod
{
    private ?JournalService $journalService = null;

    /**
     * Burned through password_verify() whenever there is no real hash to
     * check against, so « no such account » and « account with no password »
     * cost one verification, exactly as a wrong password does. The uniform
     * error message on its own doesn't buy no-enumeration if the response
     * time still separates the cases.
     *
     * It is put together, never computed: a password_hash() here was a second
     * bcrypt on every such request — a property does not outlive the request
     * in PHP — and the response time told the two cases apart (issue #2099).
     * bcrypt only reads the cost and the salt out of the string, so random
     * characters of the right shape cost what a stored hash costs. Nothing
     * matches it, and the result is discarded anyway. Random, so no
     * hash-shaped constant sits in source control. The shape is bcrypt's,
     * PASSWORD_DEFAULT today; PasswordAuthMethodTest fails if that changes.
     */
    private static function dummyHash(): string
    {
        // 22 characters of salt and 31 of digest, in bcrypt's alphabet.
        $body = substr(strtr(base64_encode(random_bytes(40)), '+', '.'), 0, 53);

        return sprintf('$2y$%02d$%s', PASSWORD_BCRYPT_DEFAULT_COST, $body);
    }

    public function __construct(
        private UserAccountRepository $userAccountRepo,
        private EncryptionService $encryption,
        private LoginThrottler $throttler
    ) {
    }

    public function setJournalService(JournalService $journalService): void
    {
        $this->journalService = $journalService;
    }

    /**
     * Attempt login with email + password.
     *
     * @param array{email: string, password: string} $input
     * @return array{account: UserAccount|null, locked_seconds: int, credentials_read_at?: int}
     *         credentials_read_at, on success, is when the password was read:
     *         the session is dated from it (AuthSession::login())
     */
    public function attempt(array $input): array
    {
        $email = strtolower(trim($input['email']));
        $password = $input['password'];
        $blindIndex = $this->encryption->blindIndex($email, 'email');
        // Counted alongside the email so a spray of one password across many
        // accounts from a single source is slowed too — per-email counting
        // alone never accumulates enough failures on any one address to see it.
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');

        // Refused, or counted before anything is compared (issue #2043).
        $lockout = $this->throttler->admitAttempt($blindIndex, $ip);
        if ($lockout > 0) {
            $this->journalService?->log(
                'core',
                'login_lockout',
                'security',
                'Compte temporairement verrouillé (trop de tentatives)',
                // The address is already event_log.ip_address; only the
                // lockout length is not.
                ['locked_seconds' => $lockout]
            );
            return ['account' => null, 'locked_seconds' => $lockout];
        }

        // Find user by email. The time is taken BEFORE the read: a password
        // replaced after it must end the session this attempt opens.
        $readAt = time();
        $account = $this->userAccountRepo->findByEmail($email);

        // No account found, or an account with no password set — same
        // behavior AND the same cost as a wrong password (no enumeration,
        // by response content and by timing alike).
        if ($account === null || $account->passwordHash === null) {
            password_verify($password, self::dummyHash());
            return ['account' => null, 'locked_seconds' => 0];
        }

        // Verify password
        if (!password_verify($password, $account->passwordHash)) {
            return ['account' => null, 'locked_seconds' => 0];
        }

        // Success — clear failures, this attempt's own count included
        $this->throttler->clearFailures($blindIndex);

        // No `login_success` here (issue #1458): a right password is not yet
        // a login — the controller may still refuse an account no active
        // member is attached to. The line is written where access is
        // actually granted (AuthController::admit()).
        return ['account' => $account, 'locked_seconds' => 0, 'credentials_read_at' => $readAt];
    }

    /**
     * Check the current password a signed-in holder types on « Mon compte »
     * (issue #1536). Whoever holds the session could otherwise try it
     * without limit, and a right guess changes the password. So it counts
     * in the login's own throttler, on the account's address and the source:
     * a failure here and a failure on the login form are the same failure,
     * a lockout from either refuses both, and a right password clears the
     * address's count as a login does. The cost accepted by the maintainer:
     * someone holding the session can lock the holder's password login for
     * at most 30 minutes; the e-mail link still works.
     *
     * @return array{verified: bool, locked_seconds: int}
     */
    public function verifyCurrentPassword(UserAccount $account, string $password): array
    {
        $blindIndex = $this->encryption->blindIndex(strtolower(trim($account->email)), 'email');
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');

        $lockout = $this->throttler->admitAttempt($blindIndex, $ip);
        if ($lockout > 0) {
            $this->journalService?->log(
                'core',
                'login_lockout',
                'security',
                'Compte temporairement verrouillé (trop de tentatives)',
                ['locked_seconds' => $lockout, 'form' => 'current_password']
            );

            return ['verified' => false, 'locked_seconds' => $lockout];
        }

        // No hash to check costs the same as a wrong password, as on login.
        $hash = $account->passwordHash;
        $verified = password_verify($password, $hash ?? self::dummyHash()) && $hash !== null;
        if (!$verified) {
            return ['verified' => false, 'locked_seconds' => 0];
        }

        $this->throttler->clearFailures($blindIndex);

        return ['verified' => true, 'locked_seconds' => 0];
    }
}
