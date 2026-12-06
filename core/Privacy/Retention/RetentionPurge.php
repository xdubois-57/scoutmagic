<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Retention;

use Core\Privacy\Erasure\ErasedFileDeleter;
use Core\Privacy\Erasure\ErasureLog;
use Core\Privacy\Erasure\ErasureRefusedException;
use Core\Privacy\ErasureAction;
use Core\Privacy\ErasureContext;
use Core\Privacy\ErasureOrigin;
use Core\Privacy\PrivacySubject;
use Core\Privacy\PrivacySubjectRepository;
use Core\Privacy\PrivacySubjectResolver;
use Core\Privacy\Statistics\ErasedMemberStatisticsRepository;
use Core\Scheduler\TaskContext;

/**
 * One pass of the retention purge (decisions D1, D2, D7): what the
 * scheduled task `privacy_retention_purge` runs, and what the superadmin's
 * preview page counts before the first one.
 *
 * In this order:
 *
 * 1. **The erasure list is replayed** (D7): a record a restore brought back
 *    is erased again, whatever the confirmation — it was erased once.
 * 2. **The files an earlier erasure could not delete** are tried again.
 * 3. **Nobody is erased by the duration until a superadmin confirmed it**
 *    on the preview page ({@see FormerMemberRetention::isConfirmedFor()}).
 * 4. Then at most {@see BATCH} former members, then at most as many unused
 *    accounts — each one its own erasure, its own transaction. One that is
 *    refused is journaled by the engine and skipped; the pass goes on.
 * 5. The statistics the erasures kept are folded (D3) at the end.
 *
 * It says how many are left, so the task comes back within the hour
 * rather than the next day while there are.
 */
class RetentionPurge
{
    /** Subjects of each kind one pass erases, at most. */
    public const BATCH = 25;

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
        $erased = 0;
        $skipped = 0;

        $replay = (new ErasureLog($this->pdo))->stillPresent();
        $replayed = 0;
        foreach ($replay[ErasureLog::KIND_MEMBER] as $memberId) {
            $this->eraseOne($this->resolver->forMember($memberId), $now) ? $replayed++ : $skipped++;
        }
        foreach ($replay[ErasureLog::KIND_USER_ACCOUNT] as $accountId) {
            $this->eraseOne($this->resolver->forUserAccount($accountId), $now) ? $replayed++ : $skipped++;
        }

        $this->retryFiles($now);

        $years = $this->retention->years($this->context->journal);
        $confirmed = $this->retention->isConfirmedFor($years);
        $remaining = 0;
        if ($confirmed) {
            $cutoff = $this->retention->cutoff($now, $years);
            $members = $this->retention->formerMembers($cutoff, $batch + 1);
            foreach (array_slice($members, 0, $batch) as $memberId) {
                $this->eraseOne($this->resolver->forMember($memberId), $now) ? $erased++ : $skipped++;
            }
            $accounts = $this->retention->unusedAccounts($cutoff, $batch + 1);
            foreach (array_slice($accounts, 0, $batch) as $accountId) {
                $this->eraseOne($this->resolver->forUserAccount($accountId), $now) ? $erased++ : $skipped++;
            }
            // More than a batch, or a refusal that the next pass may not
            // meet: come back soon. A subject refused every time stays
            // counted, and the journal says why each time.
            $left = $this->retention->counts($cutoff);
            $remaining = $left['members'] + count($this->retention->unusedAccounts($cutoff, $batch + 1));
        }

        (new ErasedMemberStatisticsRepository($this->pdo, $this->context->encryption))->settle();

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
     *     incomplete: bool
     * }
     */
    public function preview(\DateTimeImmutable $now): array
    {
        $years = $this->retention->years();
        $cutoff = $this->retention->cutoff($now, $years);
        $counts = $this->retention->counts($cutoff);
        $context = new ErasureContext(ErasureOrigin::Retention, $now);
        $totals = ['sampled' => 0, 'rows_to_delete' => 0, 'rows_to_anonymise' => 0, 'rows_kept' => 0, 'to_check_by_hand' => 0];
        $incomplete = false;
        $subjects = [];
        foreach ($this->retention->formerMembers($cutoff, self::BATCH) as $memberId) {
            $subjects[] = $this->resolver->forMember($memberId);
        }
        foreach ($this->retention->unusedAccounts($cutoff, self::BATCH) as $accountId) {
            $subjects[] = $this->resolver->forUserAccount($accountId);
        }
        foreach ($subjects as $subject) {
            if ($subject === null) {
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
            'incomplete' => $incomplete,
        ];
    }

    private function eraseOne(?PrivacySubject $subject, \DateTimeImmutable $now): bool
    {
        if ($subject === null) {
            return false;
        }
        try {
            $this->context->privacy()->erase($subject, new ErasureContext(ErasureOrigin::Retention, $now));

            return true;
        } catch (ErasureRefusedException) {
            // Journaled by the engine (`privacy_erasure_failed`), with the
            // module and the class; nothing of this subject was erased.
            return false;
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
