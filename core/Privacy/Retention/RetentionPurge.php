<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Retention;

use Core\Privacy\CoreProvider\CorePersonalDataProvider;
use Core\Privacy\Erasure\ErasedFileDeleter;
use Core\Privacy\Erasure\ErasureLog;
use Core\Privacy\Erasure\ErasureRefusedException;
use Core\Privacy\ErasureAction;
use Core\Privacy\ErasureContext;
use Core\Privacy\ErasureOrigin;
use Core\Privacy\PrivacySubject;
use Core\Privacy\PrivacySubjectRepository;
use Core\Privacy\PrivacySubjectResolver;
use Core\Privacy\Request\PrivacyRequest;
use Core\Privacy\Request\PrivacyRequestRepository;
use Core\Privacy\Statistics\ErasedMemberStatisticsRepository;
use Core\Scheduler\TaskContext;
use Core\Service\DateInput;

/**
 * One pass of the retention purge (decisions D1, D2, D7): what the
 * scheduled task `privacy_retention_purge` runs, and what the superadmin's
 * preview page counts before the first one.
 *
 * In this order:
 *
 * 1. **The erasure list is replayed** (D7): a record a restore brought back
 *    is erased again, whatever the confirmation — it was erased once. At
 *    most {@see BATCH} members, then as many accounts, from where the
 *    previous pass stopped (the same cursor as below): a restore from an
 *    old backup can bring back hundreds, and the rest wait for the next
 *    pass, counted in what is left.
 * 2. **The files an earlier erasure could not delete** are tried again.
 * 3. **Nobody is erased by the duration until a superadmin confirmed it**
 *    on the preview page ({@see FormerMemberRetention::isConfirmedFor()}).
 * 4. Then at most {@see BATCH} former members, then at most as many unused
 *    accounts — those a module keeps by an activity of theirs left alone
 *    (a registration request in progress or encoded since the cutoff,
 *    issue #2103, {@see \Core\Privacy\RetentionActivity}) — each one its own erasure, its own transaction, in which
 *    its eligibility is checked again under the erasure's locks (a sign-in,
 *    a superadmin role, a scout year imported since the selection keeps
 *    it). One that is refused is journaled by the engine and skipped; the
 *    pass goes on. Each kind starts after the subject the previous pass
 *    stopped at ({@see FormerMemberRetention::CURSOR_SETTING_KEY}) and
 *    wraps round: subjects refused on every pass are retried once per
 *    round, and never keep the ones after them waiting.
 * 5. The statistics the erasures kept are folded (D3) at the end, and the
 *    printable section lists' cache is emptied again after any recent
 *    erasure (see {@see sweepRosterSheets()}).
 * 6. **The data-subject requests closed for more than
 *    {@see PrivacyRequest::RETENTION_YEARS} years** are erased with their
 *    notes (IT-10) — whatever the confirmation, which is about former
 *    members: this duration is fixed, declared, and has no setting. An
 *    open request is never erased, however old.
 *
 * It says how many are left, so the task comes back within the hour
 * rather than the next day while there are.
 */
class RetentionPurge
{
    /** Subjects of each kind one pass erases, at most. */
    public const BATCH = 25;

    /** How far back an erasure makes a pass empty the section lists' cache again. */
    private const ROSTER_SWEEP_WINDOW = '-2 days';

    private readonly \PDO $pdo;

    private readonly FormerMemberRetention $retention;

    private readonly PrivacySubjectResolver $resolver;

    public function __construct(private readonly TaskContext $context)
    {
        $this->pdo = $context->connection->getPdo();
        $this->retention = new FormerMemberRetention($this->pdo, $context->settings);
        $this->resolver = new PrivacySubjectResolver(new PrivacySubjectRepository($this->pdo, $context->encryption));
    }

    public function retention(): FormerMemberRetention
    {
        return $this->retention;
    }

    /**
     * @return array{erased: int, skipped: int, remaining: int, replayed: int, confirmed: bool}
     */
    public function runPass(\DateTimeImmutable $now, int $batch = self::BATCH): array
    {
        try {
            return $this->pass($now, $batch);
        } finally {
            // An erasure leaves one raw row per person in the statistics
            // until they are settled into counts of five or more: a pass
            // that fails after erasing somebody must not leave them so.
            (new ErasedMemberStatisticsRepository($this->pdo, $this->context->encryption))->settle();
        }
    }

    /**
     * @return array{erased: int, skipped: int, remaining: int, replayed: int, confirmed: bool}
     */
    private function pass(\DateTimeImmutable $now, int $batch): array
    {
        $erased = 0;
        $skipped = 0;

        [$memberCursor, $accountCursor, $replayMemberCursor, $replayAccountCursor] = $this->retention->cursor();

        $log = new ErasureLog($this->pdo);
        $replay = $log->stillPresent();
        $replayed = 0;
        foreach (self::slice($replay[ErasureLog::KIND_MEMBER], $batch, $replayMemberCursor) as $memberId) {
            // A replay erases the record that was erased, never more: a
            // restored record merged since with a member who was not
            // erased resolves to both, and is refused — the merge made it
            // somebody the list does not name. Checked inside the
            // erasure's transaction, like the duration's eligibility.
            $onlyErasedRecords = fn(): bool => $this->isWhollyOnTheErasureList($memberId);
            $this->eraseOne($this->resolver->forMember($memberId), $now, $onlyErasedRecords) ? $replayed++ : $skipped++;
            $replayMemberCursor = $memberId;
        }
        foreach (self::slice($replay[ErasureLog::KIND_USER_ACCOUNT], $batch, $replayAccountCursor) as $accountId) {
            $this->eraseOne($this->resolver->forUserAccount($accountId), $now) ? $replayed++ : $skipped++;
            $replayAccountCursor = $accountId;
        }

        $this->retryFiles($now);

        $years = $this->retention->years($this->context->journal);
        $confirmed = $this->retention->isConfirmedFor($years);
        $remaining = 0;
        if ($confirmed) {
            $cutoff = $this->retention->cutoff($now, $years);
            $members = FormerMemberRetention::fromCursor(
                fn(int $limit, int $after, int $upTo): array
                    => $this->retention->formerMembers($cutoff, $limit, $after, $upTo),
                $batch,
                $memberCursor
            );
            $since = DateInput::requireFromStorage($cutoff . ' 00:00:00', 'retention cutoff');
            foreach ($members as $memberId) {
                $memberCursor = $memberId;
                $subject = $this->resolver->forMember($memberId);
                if ($subject !== null && $this->isActive($subject, $since)) {
                    continue;
                }
                $stillEligible = fn(): bool => $this->retention->isFormerMember($memberId, $cutoff)
                    && ($subject === null || !$this->isActive($subject, $since));
                $this->eraseOne($subject, $now, $stillEligible) ? $erased++ : $skipped++;
            }
            $accounts = FormerMemberRetention::fromCursor(
                fn(int $limit, int $after, int $upTo): array
                    => $this->retention->unusedAccounts($cutoff, $limit, $after, $upTo),
                $batch,
                $accountCursor
            );
            foreach ($accounts as $accountId) {
                $accountCursor = $accountId;
                $subject = $this->resolver->forUserAccount($accountId);
                if ($subject !== null && $this->isActive($subject, $since)) {
                    continue;
                }
                $stillEligible = fn(): bool => $this->retention->isUnusedAccount($accountId, $cutoff)
                    && ($subject === null || !$this->isActive($subject, $since));
                $this->eraseOne($subject, $now, $stillEligible) ? $erased++ : $skipped++;
            }
            // More than a batch, or a refusal that the next pass may not
            // meet: come back soon. A subject refused every time stays
            // counted, and the journal says why each time. One a module
            // keeps is not counted: it is not waiting for this task, and
            // would bring it back every hour for as long as it is kept.
            $remaining = $this->countErasable($cutoff, $since, $batch + 1, $memberCursor, $accountCursor);
        }
        $this->retention->saveCursor($memberCursor, $accountCursor, $replayMemberCursor, $replayAccountCursor);
        // The replay's backlog too — a restore from an old backup can bring
        // back more than a batch — whatever the confirmation.
        $stillThere = $log->stillPresent();
        $remaining += count($stillThere[ErasureLog::KIND_MEMBER]) + count($stillThere[ErasureLog::KIND_USER_ACCOUNT]);

        $this->sweepRosterSheets($now);
        $this->purgeClosedRequests($now);

        if ($erased + $replayed > 0) {
            $this->context->journal->log(
                'core',
                'privacy_retention_pass',
                'info',
                sprintf('Effacement des anciens membres : %d personne(s) effacée(s).', $erased + $replayed),
                ['erased' => $erased, 'replayed' => $replayed, 'skipped' => $skipped, 'remaining' => $remaining]
            );
        }

        return [
            'erased' => $erased,
            'skipped' => $skipped,
            'remaining' => $remaining,
            'replayed' => $replayed,
            'confirmed' => $confirmed,
        ];
    }

    /**
     * What the first pass would erase with the duration in force, writing
     * nothing: who, in numbers, and the rows of a sample of them. For the
     * preview page; journaled there as `privacy_erasure_previewed`.
     *
     * @return array{
     *     years: int,
     *     cutoff: string,
     *     members: int,
     *     accounts: int,
     *     sampled: int,
     *     rows_to_delete: int,
     *     rows_to_anonymise: int,
     *     rows_kept: int,
     *     to_check_by_hand: int,
     *     kept_by_activity: int,
     *     incomplete: bool
     * }
     */
    public function preview(\DateTimeImmutable $now): array
    {
        $years = $this->retention->years();
        $cutoff = $this->retention->cutoff($now, $years);
        $counts = $this->retention->counts($cutoff);
        $context = new ErasureContext(ErasureOrigin::Retention, $now);
        $totals = [
            'sampled' => 0,
            'rows_to_delete' => 0,
            'rows_to_anonymise' => 0,
            'rows_kept' => 0,
            'to_check_by_hand' => 0,
        ];
        $incomplete = false;
        $subjects = [];
        foreach ($this->retention->formerMembers($cutoff, self::BATCH) as $memberId) {
            $subjects[] = $this->resolver->forMember($memberId);
        }
        foreach ($this->retention->unusedAccounts($cutoff, self::BATCH) as $accountId) {
            $subjects[] = $this->resolver->forUserAccount($accountId);
        }
        $since = DateInput::requireFromStorage($cutoff . ' 00:00:00', 'retention cutoff');
        $kept = 0;
        foreach ($subjects as $subject) {
            if ($subject === null) {
                continue;
            }
            if ($this->isActive($subject, $since)) {
                // Kept by a module's activity (issue #2103): not erased,
                // so not in the sample of what would be.
                $kept++;
                continue;
            }
            $report = $this->context->privacy()->erasurePreview($subject, $context);
            $incomplete = $incomplete || !$report->isComplete();
            $totals['sampled']++;
            $totals['rows_to_delete'] += $report->countOf(ErasureAction::Delete);
            $totals['rows_to_anonymise'] += $report->countOf(ErasureAction::Anonymise);
            $totals['rows_kept'] += $report->countOf(ErasureAction::Keep);
            foreach ($report->modules as $module) {
                foreach ($module->preview->lines as $line) {
                    if ($line->isToCheckByHand() && $line->count !== 0) {
                        $totals['to_check_by_hand'] += $line->count ?? 1;
                    }
                }
            }
        }

        return [
            'years' => $years,
            'cutoff' => $cutoff,
            'members' => $counts['members'],
            'accounts' => $counts['accounts'],
            ...$totals,
            'kept_by_activity' => $kept,
            'incomplete' => $incomplete,
        ];
    }

    /**
     * Up to $limit of $ids (sorted), starting after $afterId and wrapping
     * round — the replay's own {@see FormerMemberRetention::fromCursor()}.
     *
     * @param list<int> $ids
     * @return list<int>
     */
    private static function slice(array $ids, int $limit, int $afterId): array
    {
        return FormerMemberRetention::fromCursor(
            static fn(int $limit, int $after, int $upTo): array => array_slice(
                array_values(array_filter($ids, static fn(int $id): bool => $id > $after && $id <= $upTo)),
                0,
                max(1, $limit)
            ),
            $limit,
            $afterId
        );
    }

    /**
     * Whether a module keeps $subject by an activity the core's tables do
     * not show — a registration request in progress or encoded since the
     * cutoff (issue #2103, {@see \Core\Privacy\RetentionActivity}).
     */
    private function isActive(PrivacySubject $subject, \DateTimeImmutable $since): bool
    {
        return $this->context->privacy()->isActiveSince($subject, $since);
    }

    /**
     * Former members and unused accounts still to erase, at most $limit of
     * each, leaving out those a module keeps: a count to tell the task to
     * come back soon, not a total. It looks where the next pass will, from
     * the cursors on and wrapping round: from the lowest id, a first window
     * of people a module keeps would hide every erasable person past it,
     * and the backlog would wait a day per pass instead of an hour.
     */
    private function countErasable(
        string $cutoff,
        \DateTimeImmutable $since,
        int $limit,
        int $memberCursor,
        int $accountCursor
    ): int {
        $members = FormerMemberRetention::fromCursor(
            fn(int $max, int $after, int $upTo): array
                => $this->retention->formerMembers($cutoff, $max, $after, $upTo),
            $limit,
            $memberCursor
        );
        $accounts = FormerMemberRetention::fromCursor(
            fn(int $max, int $after, int $upTo): array
                => $this->retention->unusedAccounts($cutoff, $max, $after, $upTo),
            $limit,
            $accountCursor
        );
        $count = 0;
        foreach ($members as $memberId) {
            $subject = $this->resolver->forMember($memberId);
            $count += $subject !== null && $this->isActive($subject, $since) ? 0 : 1;
        }
        foreach ($accounts as $accountId) {
            $subject = $this->resolver->forUserAccount($accountId);
            $count += $subject !== null && $this->isActive($subject, $since) ? 0 : 1;
        }

        return $count;
    }

    /** Whether $memberId and every record merged with it are, each, erased records a restore brought back. */
    private function isWhollyOnTheErasureList(int $memberId): bool
    {
        $subject = $this->resolver->forMember($memberId);
        if ($subject === null) {
            return false;
        }
        $erased = (new ErasureLog($this->pdo))->stillPresent()[ErasureLog::KIND_MEMBER];

        return array_diff($subject->memberIds(), $erased) === [];
    }

    /**
     * @param (\Closure(): bool)|null $stillEligible null for a replayed account: it was erased once,
     *                                               whatever the duration
     */
    private function eraseOne(?PrivacySubject $subject, \DateTimeImmutable $now, ?\Closure $stillEligible = null): bool
    {
        if ($subject === null) {
            return false;
        }
        try {
            $this->context->privacy()->erase(
                $subject,
                new ErasureContext(ErasureOrigin::Retention, $now),
                null,
                null,
                $stillEligible
            );

            return true;
        } catch (ErasureRefusedException) {
            // Journaled by the engine (`privacy_erasure_failed`), with the
            // module and the class; nothing of this subject was erased.
            return false;
        }
    }

    /**
     * The printable section lists (Core\Member\SectionRosterPdfService)
     * are a cache of PDFs full of names. The erasure of a member empties
     * it (CorePersonalDataProvider), but a sheet whose rendering read the
     * roster just before that erasure can be written just after: its name
     * is a hash of the old roster, so no request will ever serve it again,
     * yet it is personal data on the disk. So every pass within
     * {@see ROSTER_SWEEP_WINDOW} of an erasure empties the cache again —
     * passes run at least daily, so such a sheet lives a day at most.
     */
    private function sweepRosterSheets(\DateTimeImmutable $now): void
    {
        if (!(new ErasureLog($this->pdo))->anySince($now->modify(self::ROSTER_SWEEP_WINDOW))) {
            return;
        }
        $sheets = CorePersonalDataProvider::cachedRosterSheetsIn($this->context->storagePath);
        if ($sheets === []) {
            return;
        }
        $files = new ErasedFileDeleter($this->pdo, $this->context->storagePath);
        $files->deleteQueued($files->queue($sheets, $now), $now);
    }

    /**
     * Erases the data-subject requests closed more than
     * {@see PrivacyRequest::RETENTION_YEARS} years ago, and journals how
     * many — a count, never who.
     */
    private function purgeClosedRequests(\DateTimeImmutable $now): void
    {
        $purged = (new PrivacyRequestRepository($this->pdo, $this->context->encryption))
            ->deleteClosedBefore($now->modify('-' . PrivacyRequest::RETENTION_YEARS . ' years'));
        if ($purged > 0) {
            $this->context->journal->log(
                'core',
                'privacy_requests_purged',
                'info',
                sprintf(
                    'Demandes RGPD clôturées depuis plus de %d ans effacées : %d.',
                    PrivacyRequest::RETENTION_YEARS,
                    $purged
                ),
                ['purged' => $purged]
            );
        }
    }

    private function retryFiles(\DateTimeImmutable $now): void
    {
        $files = new ErasedFileDeleter($this->pdo, $this->context->storagePath);
        if ($files->pendingCount() === 0) {
            return;
        }
        $result = $files->retryPending($now);
        if ($result['failed'] > 0) {
            $this->context->journal->log(
                'core',
                'privacy_erasure_files_pending',
                'warning',
                sprintf(
                    '%d fichier(s) de personnes effacées n\'ont toujours pas pu être supprimés : ils seront réessayés.',
                    $result['failed']
                ),
                ['files_pending' => $result['failed'], 'files_deleted' => $result['deleted']]
            );
        }
    }
}
