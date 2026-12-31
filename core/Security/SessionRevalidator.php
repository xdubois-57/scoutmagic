<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

use Core\Journal\JournalService;

/**
 * Re-checks an already-authenticated session against current data, once per
 * request, before anything reads the role.
 *
 * Two things were previously decided once at login and then trusted for the
 * lifetime of a 30-day session cookie (90 days after its last use in the
 * installed application, issue #2261):
 *
 * 1. Whether the session should still exist at all. A password reset is
 *    supposed to recover a compromised account, but PHP's file-based
 *    sessions have no per-user registry to walk and destroy, so an
 *    attacker's existing session simply survived the reset. Sessions now
 *    carry the instant they were issued and accounts carry
 *    sessions_valid_from; a session older than that stamp is dropped here,
 *    on its next request.
 *
 * 2. The effective role, snapshotted by AuthController::resolveRole() at
 *    login. Losing a function (or the whole membership) therefore didn't
 *    reduce anyone's access until they happened to log in again. It is
 *    re-resolved here every request, so a demotion lands on the next click.
 *    A role that changes also drops the session's year preview, chosen
 *    under the old one (issue #1124).
 *
 * Deliberately fail-safe rather than fail-open: an account that has
 * vanished, or is no longer allowed to log in at all, is logged out rather
 * than left with whatever the session last said.
 */
class SessionRevalidator
{
    private ?JournalService $journalService = null;

    private ?\Core\Member\TemporaryMemberExitJournal $temporaryMemberExitJournal = null;

    public function __construct(
        private UserAccountRepository $userAccountRepo,
        private RoleResolver $roleResolver,
        private SessionGeneration $sessionGeneration
    ) {
    }

    public function setJournalService(JournalService $journalService): void
    {
        $this->journalService = $journalService;
        $this->temporaryMemberExitJournal = new \Core\Member\TemporaryMemberExitJournal($journalService);
    }

    /**
     * Returns true when the session survived (or there was none to check),
     * false when it was revoked and the caller is now anonymous.
     *
     * $authorizationYears is a callable rather than a value so an anonymous
     * visitor — the majority of traffic on a public site — costs nothing
     * here: there is no session to check, so the year set is never
     * resolved.
     *
     * **It must be the same set the login gate judged on**, which is why
     * `Core\Http\Controller\AuthController` and this class both go through
     * `Core\ScoutYear\AuthorizationYearService`. Judging the door on two
     * years and every subsequent request on one would sign an animateur of
     * the year being prepared in, then throw them out on their first click
     * — a bug that would look like a broken session rather than like a
     * missing year.
     *
     * $installedApp says the request came from the installed application
     * (the `sm_display=standalone` cookie, Core\File\Held\
     * InstalledAppFileInterceptor::isInstalledApp()). The client sets that
     * cookie itself, so it only ever lengthens a session that passed every
     * check below, to 90 days after its last use (issue #2261, D17); it opens
     * none, and revives none.
     *
     * @param callable(): \Core\ScoutYear\AuthorizationYears $authorizationYears
     */
    public function revalidate(callable $authorizationYears, bool $installedApp = false): bool
    {
        if (!AuthSession::isAuthenticated()) {
            return true;
        }

        $userAccountId = AuthSession::getUserAccountId();
        if ($userAccountId === null) {
            return true;
        }

        // A session older than its cookie's lifetime is over (issue #1537),
        // whether or not its file is still on disk. The browser drops the
        // cookie after 30 days — 90 after the installed application last
        // had it sent again; a copy of the session id kept elsewhere,
        // on a host where PHP never collects old session files, would
        // otherwise stay valid until the account's next revocation. Counted
        // from when the cookie was last sent, the same clock the cookie
        // itself runs on — so nobody still within it is signed out.
        $now = time();
        if ($this->hasExpired($now)) {
            $this->revoke('expired', $userAccountId);
            return false;
        }

        $generation = AuthSession::getGeneration();
        if ($generation === null || !hash_equals($this->sessionGeneration->current(), $generation)) {
            $this->revoke('installation_changed', $userAccountId);
            return false;
        }

        $account = $this->userAccountRepo->findById($userAccountId);

        // The account was deleted out from under a live session.
        if ($account === null) {
            $this->revoke('account_deleted', $userAccountId);
            return false;
        }

        if (strtolower(trim(AuthSession::getEmail() ?? '')) !== strtolower(trim($account->email))) {
            $this->revoke('identity_mismatch', $userAccountId);
            return false;
        }

        if ($this->isRevokedByCredentialChange($account)) {
            $this->revoke('credentials_changed', $userAccountId);
            return false;
        }

        $years = $authorizationYears();

        // Same gate AuthController applies at login: a user_accounts row is
        // never sufficient on its own, the address must still match a real
        // member of the unit in one of the years an access decision may use
        // (super-admins excepted). Letting an existing session outlive that
        // would just be the login gate with an up-to-30-day grace period.
        if (!$this->roleResolver->isEmailAuthorizedToLoginAcrossYears($account->email, $years)) {
            $this->revoke('no_longer_a_member', $userAccountId);
            return false;
        }

        $freshRole = $this->roleResolver->resolveAcrossYears($account->email, $years);
        if ($freshRole !== AuthSession::getRole()) {
            $this->journalService?->log(
                'core',
                'session_role_refreshed',
                'security',
                'Rôle de session actualisé',
                ['from' => AuthSession::getRole(), 'to' => $freshRole],
                $userAccountId
            );
            AuthSession::setRole($freshRole);
            // A preview was chosen under the old role (issue #1124). It
            // decides nothing any more, but a session demoted from admin
            // to chief kept honouring it; the role changed, the choice
            // made with it goes too.
            \Core\ScoutYear\ScoutYearSession::clear();
        }

        // Last, once the session has proved it is still valid: the extension
        // lengthens a live session, never one being judged.
        if ($installedApp) {
            $wasOpen = SessionManager::isActive();
            AuthSession::extendCookie($now);
            // The extension reopened the session closed early: close it again,
            // so this request does not hold its lock to the end. A later write
            // reopens it without sending the cookie again.
            if (!$wasOpen && SessionManager::isActive()) {
                session_write_close();
            }
        }

        return true;
    }

    /**
     * A session is revoked when it was issued before the account's
     * sessions_valid_from stamp. A session with no issue timestamp at all
     * predates that mechanism, so it can't be shown to be newer than the
     * stamp — and is revoked too, rather than given the benefit of the
     * doubt. Accounts that never changed a password carry no stamp and are
     * unaffected either way.
     */
    private function isRevokedByCredentialChange(UserAccount $account): bool
    {
        if ($account->sessionsValidFrom === null) {
            return false;
        }

        $issuedAt = AuthSession::getIssuedAt();
        if ($issuedAt === null) {
            return true;
        }

        return $issuedAt < $account->sessionsValidFrom->getTimestamp();
    }

    /**
     * Whether this session's cookie lifetime is spent: 30 days from the
     * sign-in, or 90 from the installed application's last extension. A
     * session with no time at all to count from predates both stamps, and
     * cannot be shown to be younger than the lifetime: it is over too.
     */
    private function hasExpired(int $now): bool
    {
        $issuedAt = AuthSession::cookieIssuedAt();

        return $issuedAt === null
            || SessionManager::cookieExpiresAt($issuedAt, $now, AuthSession::cookieExtendedAt()) <= $now;
    }

    private function revoke(string $reason, int $userAccountId): void
    {
        $this->journalService?->log(
            'core',
            'session_revoked',
            'security',
            'Session invalidée',
            ['reason' => $reason],
            $userAccountId
        );

        $this->temporaryMemberExitJournal?->record(
            \Core\Member\TemporaryMemberExitJournal::CAUSE_SESSION_REVOKED,
            $userAccountId
        );
        AuthSession::logout();
        PendingMagicLink::forget();
        LoginReturn::forget();
        \Core\ScoutYear\ScoutYearSession::clear();
        \Core\Member\TemporaryMemberSession::clear();
        \Core\Help\Assistant\AssistantSession::clear();
    }
}
