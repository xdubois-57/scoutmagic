<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Member;

use Core\Journal\JournalService;
use Core\Security\SessionStore;

/**
 * Leaves the journal line a temporary member (ARCHITECTURE.md §8.42) is
 * owed on the way out, whichever way the session leaves it.
 *
 * The mode ends whenever the session does, and by the banner's « Retirer »
 * button or by leaving configuration mode. Only the button used to write
 * `temporary_member_removed`, so the journal bounded the time an admin
 * acted as the member only when they chose the one way that said so (issue
 * #1932). Every place that ends the session or the mode now calls this
 * before it clears the override, with the cause that tells them apart:
 * the sign-out, the revoked session, « Déconnecter partout », the
 * session closed under a password change, the password reset, the setup
 * wizard, another member taking its place, and the end of its hour (issue
 * #2021). A session that simply dies writes nothing; the hour bounds it.
 */
final class TemporaryMemberExitJournal
{
    public const CAUSE_REMOVED = 'removed';
    public const CAUSE_CONFIG_MODE_LEFT = 'config_mode_left';
    public const CAUSE_LOGOUT = 'logout';
    public const CAUSE_SESSION_REVOKED = 'session_revoked';
    public const CAUSE_SIGN_OUT_EVERYWHERE = 'sign_out_everywhere';
    public const CAUSE_PASSWORD_RESET = 'password_reset';
    public const CAUSE_SETUP = 'setup';
    public const CAUSE_REPLACED = 'replaced';
    public const CAUSE_EXPIRED = 'expired';

    public function __construct(private readonly JournalService $journalService)
    {
    }

    /**
     * Writes the line when this session holds a temporary member, and
     * nothing when it does not — a sign-out is not an exit from a mode that
     * was never entered. Does not clear the session: the caller does, after.
     *
     * **It never stands in the way of the exit.** A journal that cannot be
     * written costs this one line, not the sign-out or the end of the mode
     * the caller is about to carry out: keeping an admin signed in as a
     * member because the log was unavailable would be worse than the gap.
     */
    public function record(string $cause, ?int $userAccountId): void
    {
        // The value read here is the one the caller clears next: the request's
        // copy of the session can be older than the stored one (another tab
        // may have replaced the member since), and the stored one is what
        // ensureWritable() brings back.
        SessionStore::ensureWritable();
        $memberYearId = TemporaryMemberSession::stored();
        if ($memberYearId === null) {
            return;
        }
        // Past its hour the mode had already ended, whatever closes it now.
        if (TemporaryMemberSession::isExpired()) {
            $cause = self::CAUSE_EXPIRED;
        }

        try {
            $this->journalService->log(
                'core',
                'temporary_member_removed',
                'security',
                'Retrait du membre temporaire de la liste d\'animés d\'une session',
                ['member_year_id' => $memberYearId, 'cause' => $cause],
                $userAccountId
            );
        } catch (\Throwable) {
            // See above: the exit goes on, the line is lost. Said once, in words
            // that name no member, no account and no exception text.
            error_log('ScoutMagic: the temporary member exit could not be journaled.');
        }
    }

    /**
     * The end of the hour, seen on the first request after it: journaled,
     * then dropped.
     *
     * @return bool true when the session held an override that is now over
     */
    public function endIfExpired(?int $userAccountId): bool
    {
        if (!TemporaryMemberSession::isExpired()) {
            return false;
        }
        // Asked again under the session lock: this request's snapshot may be
        // older than a renewal made since, which must keep its hour.
        SessionStore::ensureWritable();
        if (!TemporaryMemberSession::isExpired()) {
            return false;
        }
        $this->record(self::CAUSE_EXPIRED, $userAccountId);
        TemporaryMemberSession::clear();

        return true;
    }
}
