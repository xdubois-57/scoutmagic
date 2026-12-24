<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Attestations\Service;

use Core\Config\AppClock;
use Core\Database\AdvisoryLock;
use Core\Database\Connection;
use Core\Journal\JournalService;
use Core\Member\MemberDocumentRepository;
use Core\Scheduler\SchedulerService;
use Modules\Attestations\Repository\Batch;
use Modules\Attestations\Repository\BatchLineRepository;
use Modules\Attestations\Repository\BatchRepository;
use Modules\Attestations\Value\BatchStatus;

/**
 * Publishing a batch, and asking for it to be distributed. Two gestures,
 * and they are deliberately not one.
 *
 * **Publishing puts the documents on the members' pages** — one
 * `member_documents` row per kept line, on `members.id` (the persistent
 * identity: a certificate covers a year that is over and often names
 * somebody who has left) and on the already-cut, already-owner-scoped file.
 * The display is acquired: the private-documents block of the member's page
 * exists already.
 *
 * **Distributing is a separate button, never automatic.** A certificate has
 * a short window of use — a family that does not know theirs is there will
 * ask for it in June, by e-mail, to the treasurer — so the screen says
 * « familles non prévenues » until somebody presses. And the send itself
 * goes through the scheduler rather than the request that asked for it: a
 * batch of two hundred is two hundred SMTP round trips, which is the same
 * reason the mass-mail module never sends inside a request.
 */
class BatchPublicationService
{
    public const TASK_KEY = 'send_batch';

    /** The advisory lock a resume holds while it decides, one per batch. */
    private const RESUME_LOCK_PREFIX = 'attestations_resume_distribution:';

    public function __construct(
        private Connection $connection,
        private BatchRepository $batches,
        private BatchLineRepository $lines,
        private BatchVerificationService $verification,
        private MemberDocumentRepository $documents,
        private SchedulerService $scheduler,
        private JournalService $journal
    ) {
    }

    /**
     * Commit the reader's selection and publish what survives it.
     *
     * One gesture on screen, because it is one decision: the lines nobody
     * kept are deleted and the rest become documents. Splitting it in two
     * would give a batch a state between them that means nothing to
     * anybody — split, checked, and still on nobody's page.
     *
     * @param list<int> $selectedLineIds
     *
     * @return array{published: int, discarded: int, filesKept: int}
     *
     * @throws AttestationsException when the batch is already published
     */
    public function publish(int $batchId, array $selectedLineIds, ?int $actorAccountId): array
    {
        $selection = $this->verification->commitSelectionDetailed($batchId, $selectedLineIds);
        $discarded = $selection['discarded'];

        $batch = $this->batches->findById($batchId);
        if ($batch === null || $batch->status !== BatchStatus::Draft) {
            throw new AttestationsException(
                'Ce lot ne peut plus être publié. Rechargez la page pour voir son état actuel.'
            );
        }

        $pdo = $this->connection->getPdo();
        $pdo->beginTransaction();

        try {
            $published = 0;
            $heldBack = [];
            foreach ($this->lines->findByBatch($batchId) as $line) {
                if ($line->memberId === null) {
                    continue;
                }

                // A line held back for a check was stored with no owner; a
                // person has now kept it (issue #2036).
                if ($line->check !== null) {
                    $this->verification->releaseToOwner($line->fileId, $line->memberId);
                    $heldBack[] = $line->position;
                }

                $documentId = $this->documents->create(
                    $line->memberId,
                    $batch->scoutYearId,
                    $batch->label,
                    $line->fileId,
                    $actorAccountId
                );
                $this->lines->attachDocument($line->id, $documentId);
                $published++;
            }

            $this->batches->markPublished($batchId);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $e;
        }

        // Counts and line numbers only (SECURITY.md §11). Which members
        // received one is on their own pages, which is where it belongs. The
        // held-back lines a person chose to publish are named, so that a
        // certificate reported as wrong can be traced to that choice
        // (issue #2036).
        $this->journal->log(
            'attestations',
            'attestation_batch_published',
            'info',
            sprintf('Lot %d : %d attestations publiées, %d écartées.', $batchId, $published, $discarded)
                . ($heldBack === [] ? '' : sprintf(
                    ' Publiées après contrôle « à vérifier » : ligne(s) %s.',
                    implode(', ', $heldBack)
                )),
            [
                'batch_id' => $batchId,
                'published_count' => $published,
                'discarded_count' => $discarded,
                'held_back_published_lines' => $heldBack,
            ],
            $actorAccountId
        );

        return ['published' => $published, 'discarded' => $discarded, 'filesKept' => $selection['filesKept']];
    }

    /**
     * Ask for the batch to be sent out.
     *
     * The stamp goes on now rather than when the last message leaves: the
     * screen has to stop saying « familles non prévenues » the moment the
     * gesture is made, or somebody presses again and the families get two
     * copies.
     *
     * @throws AttestationsException when the batch is not published, or the
     *                               send has already been asked for
     */
    public function startDistribution(int $batchId, ?int $actorAccountId): void
    {
        $batch = $this->batches->findById($batchId);
        if ($batch === null || !$batch->isPublished()) {
            throw new AttestationsException(
                'Ce lot n\'est pas encore publié : il n\'y a rien à envoyer.'
            );
        }

        if ($batch->distributionStartedAt !== null) {
            throw new AttestationsException(
                'L\'envoi a déjà été lancé pour ce lot. Rechargez la page pour voir où il en est.'
            );
        }

        // The stamp is the claim: of two « Prévenir les familles » racing
        // past the check above, only the one that moved it queues the
        // chain — the other would start a second chain of the same batch.
        if (!$this->batches->markDistributionStarted($batchId)) {
            throw new AttestationsException(
                'L\'envoi a déjà été lancé pour ce lot. Rechargez la page pour voir où il en est.'
            );
        }

        // Now, so the first slice goes out on the next scheduler tick
        // rather than at some future hour nobody chose.
        $this->scheduler->schedule(
            'attestations',
            self::TASK_KEY,
            AppClock::now(),
            ['batch_id' => $batchId],
            (string) $batchId,
            $actorAccountId
        );

        $this->journal->log(
            'attestations',
            'attestation_distribution_started',
            'info',
            sprintf('Lot %d : envoi aux familles demandé.', $batchId),
            ['batch_id' => $batchId],
            $actorAccountId
        );
    }

    /**
     * How many lines are left to send when the batch's send stopped before
     * the end — null when there is nothing to resume.
     *
     * Stopped means: asked for, the final notification not gone out, and
     * no run of the batch's chain queued or running (`findLive()`, which
     * sees `processing` too — a slice under way is a send in progress, not
     * a stopped one). That is the state a chain reaches past its cap of
     * failures (issue #1447), and the one a batch sent before that fix was
     * left in by its first failed slice. Zero is a real answer: every line
     * went out and the notification is what failed.
     */
    public function resumableRemaining(Batch $batch): ?int
    {
        if (!$batch->isPublished() || !$batch->isDistributing()) {
            return null;
        }

        if ($this->scheduler->findLive('attestations', self::TASK_KEY, (string) $batch->id) !== null) {
            return null;
        }

        return $this->lines->countPendingDelivery($batch->id);
    }

    /**
     * Start a stopped send again (« Reprendre l'envoi », issue #1447).
     *
     * Only the lines still pending go out — the slice reads nothing else,
     * and a line is claimed before it is sent
     * (`BatchLineRepository::claimForDelivery()`), so a family already
     * served never receives a second copy. The chain starts from a count
     * of zero failures: a resume is a person deciding the cause is fixed.
     *
     * **Safe against a double click or two tabs.** The decision runs under
     * an advisory lock of the batch's own, and inside it the liveness of
     * the chain is read from the DATABASE (`findLive()`, `pending` or
     * `processing`): the second request finds the first one's row and is
     * refused, so there is never a second chain.
     *
     * Not through `seed()`, whose guard looked right and was not: the
     * composition root builds its `SchedulerService` with
     * `cachePendingRearms`, so `seed()` answers from a snapshot of live
     * rows taken once per request, at bootstrap — before the other
     * request's insert. Two overlapping resumes each held a snapshot
     * without the other's row, and the one that took the lock second
     * queued a second chain anyway (#1605 review). No atomic
     * « create unless live » exists per reference
     * (`SchedulerRepository::createUnlessLive()` is task-wide, and would
     * refuse a resume while ANOTHER batch is sending), so the lock is what
     * makes read-then-insert atomic, and the read must bypass the cache.
     *
     * @return int how many lines were left to send
     *
     * @throws AttestationsException when there is nothing to resume
     */
    public function resumeDistribution(int $batchId, ?int $actorAccountId): int
    {
        $pdo = $this->connection->getPdo();
        $lock = self::RESUME_LOCK_PREFIX . $batchId;
        if (!AdvisoryLock::acquire($pdo, $lock)) {
            throw new AttestationsException(
                'L\'envoi de ce lot est déjà en train de reprendre. Rechargez la page pour voir où il en est.'
            );
        }

        try {
            $batch = $this->batches->findById($batchId);
            if ($batch === null || !$batch->isPublished() || !$batch->isDistributing()) {
                throw new AttestationsException(
                    'Cet envoi n\'est pas interrompu : il n\'y a rien à reprendre. '
                        . 'Rechargez la page pour voir où il en est.'
                );
            }

            if ($this->scheduler->findLive('attestations', self::TASK_KEY, (string) $batchId) !== null) {
                throw new AttestationsException(
                    'L\'envoi de ce lot est déjà en cours. Rechargez la page pour voir où il en est.'
                );
            }

            $this->scheduler->schedule(
                'attestations',
                self::TASK_KEY,
                AppClock::now(),
                ['batch_id' => $batchId],
                (string) $batchId,
                $actorAccountId
            );

            $pending = $this->lines->countPendingDelivery($batchId);
        } finally {
            AdvisoryLock::release($pdo, $lock);
        }

        $this->journal->log(
            'attestations',
            'certificates_distribution_resumed',
            'info',
            sprintf('Lot %d : envoi repris, %d attestation(s) restaient à envoyer.', $batchId, $pending),
            ['batch_id' => $batchId, 'pending' => $pending],
            $actorAccountId
        );

        return $pending;
    }
}
