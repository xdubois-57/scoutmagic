<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Member;

use Core\Journal\JournalService;

/**
 * Leaves the journal line a temporary member (ARCHITECTURE.md §8.42) is
 * owed on the way out, whichever way the session leaves it.
 *
 * The mode ends four ways: the banner's « Retirer » button, leaving
 * configuration mode, signing out, and the revalidation that revokes a
 * session. Only the first used to write `temporary_member_removed`, so the
 * journal bounded the time an admin acted as the member only when they
 * chose the one way that said so (issue #1932). Each of the four now calls
 * this before it clears the session, with the cause that tells them apart.
 */
final class TemporaryMemberExitJournal
{
    public const CAUSE_REMOVED = 'removed';
    public const CAUSE_CONFIG_MODE_LEFT = 'config_mode_left';
    public const CAUSE_LOGOUT = 'logout';
    public const CAUSE_SESSION_REVOKED = 'session_revoked';

    public function __construct(private readonly JournalService $journalService)
    {
    }

    /**
     * Writes the line when this session holds a temporary member, and
     * nothing when it does not — a sign-out is not an exit from a mode that
     * was never entered. Does not clear the session: the caller does, after.
     */
    public function record(string $cause, ?int $userAccountId): void
    {
        $memberYearId = TemporaryMemberSession::get();
        if ($memberYearId === null) {
            return;
        }

        $this->journalService->log(
            'core',
            'temporary_member_removed',
            'security',
            'Retrait du membre temporaire de la liste d\'animés d\'une session',
            ['member_year_id' => $memberYearId, 'cause' => $cause],
            $userAccountId
        );
    }
}
