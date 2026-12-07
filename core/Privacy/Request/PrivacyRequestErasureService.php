<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Request;

use Core\Database\AdvisoryLock;
use Core\Privacy\Erasure\ErasureOutcome;
use Core\Privacy\Erasure\ErasureRefusedException;
use Core\Privacy\ErasureContext;
use Core\Privacy\ErasureOrigin;
use Core\Privacy\PrivacyOrchestrator;
use Core\Privacy\PrivacySubject;
use Core\Privacy\PrivacySubjectRepository;
use Core\Privacy\PrivacySubjectResolver;
use Core\Scheduler\TaskContext;

/**
 * The erasure an erasure request asks for (chantier RGPD, IT-11): the
 * preview, then the execution, by the engine of IT-04
 * ({@see PrivacyOrchestrator::erasurePreview()} and
 * {@see PrivacyOrchestrator::erase()}), with `origin: request` and the
 * request's id on every journal line the engine writes.
 *
 * - **Exactly the preview confirmed.** The confirmation posts the request's
 *   revision and the preview's token ({@see PrivacyRequestErasurePreview});
 *   the preview is computed again and must give the same token, the engine
 *   then compares it once more inside its SERIALIZABLE transaction, and the
 *   request's row is read there under lock: same revision, still open,
 *   still an erasure — and the person it names is resolved again there,
 *   the same accounts, addresses and records as the preview's, or nothing
 *   is erased (an account opened meanwhile for the address). A second confirmation of the same page — in a row or
 *   at the same moment — is refused: the first moved the revision on, and
 *   an advisory lock lets one execution at a time through, the other
 *   standing down at once.
 * - **A reinforced confirmation**: the superadmin types « EFFACER » and
 *   the number of rows to delete ({@see expectedConfirmation()}), and ticks
 *   the sentence that gives every count of the preview.
 * - **The request records it in the same transaction**: a follow-up note
 *   with the counts, and the revision moved on — the status is left to the
 *   superadmin, who still has to answer the person.
 * - **Exactly the person the request names** — a member's request erases the
 *   member, not an account a parent signs in with
 *   ({@see PrivacyRequestSubjects}). An active member can be erased; the
 *   page says the next Desk import recreates them (roadmap, « Décidé »).
 */
class PrivacyRequestErasureService
{
    public const CONFIRMATION_WORD = 'EFFACER';

    public function __construct(
        private readonly \PDO $pdo,
        private readonly PrivacyOrchestrator $privacy,
        private readonly PrivacyRequestRepository $requests,
        private readonly PrivacyRequestSubjects $subjects
    ) {
    }

    public static function fromContext(TaskContext $context): self
    {
        $pdo = $context->connection->getPdo();

        return new self(
            $pdo,
            $context->privacy(),
            new PrivacyRequestRepository($pdo, $context->encryption),
            new PrivacyRequestSubjects(new PrivacySubjectResolver(new PrivacySubjectRepository($pdo, $context->encryption)))
        );
    }

    /** What the superadmin types: « EFFACER » and the number of rows the preview deletes. */
    public static function expectedConfirmation(PrivacyRequestErasurePreview $preview): string
    {
        return self::CONFIRMATION_WORD . ' ' . $preview->deleted;
    }

    /**
     * What erasing the person request $request names would do now; null
     * when the record it names is gone.
     *
     * @throws PrivacyRequestErasureException the request is closed or not an erasure
     */
    public function preview(PrivacyRequest $request, \DateTimeImmutable $now): ?PrivacyRequestErasurePreview
    {
        self::assertErasable($request);
        $subject = $this->subjects->subjectOf($request);

        return $subject === null ? null : $this->previewOf($request, $subject, $now);
    }

    private function previewOf(PrivacyRequest $request, PrivacySubject $subject, \DateTimeImmutable $now): PrivacyRequestErasurePreview
    {
        $report = $this->privacy->erasurePreview($subject, self::context($request, $now));

        return new PrivacyRequestErasurePreview($request, $report, $this->hasCurrentYear($subject->memberIds(), $now));
    }

    /**
     * Erases the person request $requestId names, as the preview of token
     * $token showed it, and records it on the request.
     *
     * @param mixed $confirmation what was typed
     * @param mixed $acknowledged the checkbox
     * @throws PrivacyRequestErasureException nothing was erased
     */
    public function execute(
        int $requestId,
        int $revision,
        string $token,
        mixed $confirmation,
        mixed $acknowledged,
        ?int $actorUserId,
        \DateTimeImmutable $now
    ): ErasureOutcome {
        $lock = 'privacy_request_erasure:' . $requestId;
        if (!AdvisoryLock::acquire($this->pdo, $lock)) {
            throw new PrivacyRequestErasureException(
                'Un effacement de cette demande est déjà en cours : rien n\'a été fait. Rechargez la page dans un instant.'
            );
        }
        try {
            $request = $this->requests->find($requestId)
                ?? throw new PrivacyRequestErasureException('Cette demande n\'existe plus : rien n\'a été effacé.');
            if ($request->revision !== $revision) {
                throw PrivacyRequestErasureException::stale();
            }
            self::assertErasable($request);
            // Resolved once: the preview compared with the token and the
            // erasure are of this subject, and the transaction resolves it
            // again to compare.
            $subject = $this->subjects->subjectOf($request)
                ?? throw new PrivacyRequestErasureException(
                    'La fiche ou le compte que cette demande désigne n\'existe plus : rien n\'a été effacé.'
                );
            $preview = $this->previewOf($request, $subject, $now);
            if (!hash_equals($preview->token, $token)) {
                throw PrivacyRequestErasureException::stale();
            }
            if (!$preview->report->isComplete()) {
                throw new PrivacyRequestErasureException(
                    'Une partie du site n\'a pas pu répondre : rien n\'a été effacé. Réessayez plus tard.'
                );
            }
            $typed = is_string($confirmation) ? preg_replace('/\s+/u', ' ', trim($confirmation)) : '';
            if ($typed !== self::expectedConfirmation($preview) || $acknowledged !== '1') {
                throw new PrivacyRequestErasureException(sprintf(
                    'Pour confirmer, cochez la case et tapez exactement « %s » : rien n\'a été effacé.',
                    self::expectedConfirmation($preview)
                ));
            }

            $changed = false;
            try {
                return $this->privacy->erase(
                    $subject,
                    self::context($request, $now),
                    $preview->report,
                    $actorUserId,
                    function () use ($requestId, $revision, $subject, &$changed): bool {
                        $locked = $this->requests->findForUpdate($requestId);
                        $changed = $locked === null || $locked->revision !== $revision || !$locked->isOpen()
                            || !PrivacyRequestSubjects::allowsErasure($locked);
                        if (!$changed) {
                            // Who the request names, read again under the
                            // transaction's locks: an account opened
                            // meanwhile for the address, a record merged
                            // into the member, is a person the preview did
                            // not show.
                            $current = $this->subjects->subjectOf($locked);
                            $changed = $current === null || self::identityOf($current) !== self::identityOf($subject);
                        }

                        return !$changed;
                    },
                    function (array $modules) use ($requestId, $now): void {
                        $deleted = $anonymised = $kept = 0;
                        foreach ($modules as $module) {
                            $deleted += $module['deleted'];
                            $anonymised += $module['anonymised'];
                            $kept += $module['kept'];
                        }
                        $this->requests->addNote($requestId, sprintf(
                            'Effacement exécuté : %d donnée(s) supprimée(s), %d anonymisée(s) et %d gardée(s), dans '
                                . '%d partie(s) du site. Pensez à répondre à la personne, puis à clôturer la demande.',
                            $deleted,
                            $anonymised,
                            $kept,
                            count($modules)
                        ), $now);
                        $this->requests->touch($requestId, $now);
                    }
                );
            } catch (ErasureRefusedException $e) {
                if ($changed || $e->reason === ErasureRefusedException::PREVIEW_CHANGED) {
                    throw PrivacyRequestErasureException::stale();
                }
                throw new PrivacyRequestErasureException($e->frenchMessage(), false, $e);
            }
        } finally {
            AdvisoryLock::release($this->pdo, $lock);
        }
    }

    /** @throws PrivacyRequestErasureException */
    private static function assertErasable(PrivacyRequest $request): void
    {
        if (!$request->isOpen()) {
            throw new PrivacyRequestErasureException('Cette demande est clôturée : rien ne peut plus être effacé pour elle.');
        }
        if (!PrivacyRequestSubjects::allowsErasure($request)) {
            throw new PrivacyRequestErasureException('Un effacement ne s\'exécute que pour une demande d\'effacement.');
        }
    }

    /**
     * Who a subject is, order aside: what must not change between the
     * preview and the erasure.
     *
     * @return array{list<int>, list<int>, list<string>, list<string>, bool}
     */
    private static function identityOf(PrivacySubject $subject): array
    {
        $members = $subject->memberIds();
        $accounts = $subject->userAccountIds();
        $addresses = $subject->emailAddresses();
        $keys = $subject->nameDobKeys();
        sort($members);
        sort($accounts);
        sort($addresses);
        sort($keys);

        return [$members, $accounts, $addresses, $keys, $subject->isComplete()];
    }

    private static function context(PrivacyRequest $request, \DateTimeImmutable $now): ErasureContext
    {
        return new ErasureContext(ErasureOrigin::Request, $now, [], $request->id);
    }

    /** @param list<int> $memberIds */
    private function hasCurrentYear(array $memberIds, \DateTimeImmutable $now): bool
    {
        if ($memberIds === []) {
            return false;
        }
        $placeholders = implode(',', array_fill(0, count($memberIds), '?'));
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM member_years my JOIN scout_years sy ON sy.id = my.scout_year_id
             WHERE my.member_id IN (' . $placeholders . ') AND sy.end_date >= ?'
        );
        $statement->execute([...$memberIds, $now->format('Y-m-d')]);

        return (int) $statement->fetchColumn() > 0;
    }
}
