<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Attestations\Controller;

use Core\Config\ScoutYearService;
use Core\Exception\UserFacingMessage;
use Core\File\FilePublicIds;
use Core\Http\Controller\AbstractController;
use Core\Http\FlashMessage;
use Core\Http\Request;
use Core\Http\Response;
use Core\Security\AuthSession;
use Core\Service\IntegerInput;
use Modules\Attestations\Repository\BatchLine;
use Modules\Attestations\Repository\BatchLineRepository;
use Modules\Attestations\Repository\BatchRepository;
use Modules\Attestations\Repository\MemberNameRepository;
use Modules\Attestations\Service\BatchPublicationService;
use Modules\Attestations\Service\BatchResetService;
use Modules\Attestations\Service\BatchVerificationService;
use Modules\Attestations\Service\DuplicateDetector;
use Modules\Attestations\Service\LineFunctionResolver;
use Modules\Attestations\Value\DeliveryState;
use Modules\Attestations\Value\BatchStatus;
use Modules\Attestations\Value\LineFunction;
use Modules\Attestations\Value\MatchState;
use Twig\Environment;

/**
 * One batch: the verification screen and the two decisions taken on it.
 *
 * **This screen is the reader's only chance to check anything.** Once
 * published, a certificate is readable by its family and by nobody else —
 * `files.owner_member_id` (ARCHITECTURE.md §8.3) — so nothing downstream
 * can notice that a line went to the wrong person. Everything about this
 * page is built around that: the name as PRINTED beside the member it was
 * matched to, an unresolved line that cannot be ticked, and a filter that
 * hides rows without ever changing what they hold.
 */
class BatchController extends AbstractController
{
    private const UNREADABLE_SELECTION = 'La sélection n\'a pas pu être lue. Rechargez la page et réessayez.';

    public function __construct(
        protected Environment $twig,
        private BatchRepository $batches,
        private BatchLineRepository $lines,
        private MemberNameRepository $members,
        private BatchVerificationService $verification,
        private BatchPublicationService $publication,
        private BatchResetService $reset,
        private DuplicateDetector $duplicates,
        private ScoutYearService $scoutYears,
        private LineFunctionResolver $functions
    ) {
    }

    /**
     * GET /admin/attestations/{id}
     *
     * @param array<string, string> $params
     */
    public function show(Request $request, array $params): Response
    {
        $batchId = IntegerInput::id($params['id'] ?? null);
        if ($batchId === null) {
            return $this->notFound();
        }

        $batch = $this->batches->findById($batchId);
        if ($batch === null) {
            return $this->notFound();
        }

        $lines = $this->lines->findByBatch($batchId);

        // Every member any line names — matched or merely a candidate — so
        // the screen can name them all in one decryption pass rather than
        // one per row.
        $memberIds = [];
        foreach ($lines as $line) {
            if ($line->memberId !== null) {
                $memberIds[] = $line->memberId;
            }
            foreach ($line->candidateMemberIds as $candidateId) {
                $memberIds[] = $candidateId;
            }
        }
        $summaries = $this->members->findSummaries(array_values(array_unique($memberIds)));

        // Each row links to the certificate cut for it (issue #1095): one
        // query for the whole batch's addresses rather than one per row.
        FilePublicIds::prime(array_map(static fn(BatchLine $line): int => $line->fileId, $lines));

        $year = $this->scoutYears->findById($batch->scoutYearId);
        $functions = $this->lineFunctions($batch->scoutYearId, $lines);

        return $this->render('@attestations/batch.html.twig', [
            'batch' => $batch,
            'lines' => $lines,
            'summaries' => $summaries,
            'warnings' => $this->duplicates->warningsFor($batch, $lines),
            'functions' => $this->functionFilterItems($functions),
            'line_functions' => $functions,
            'has_unconfirmed_roles' => array_filter(
                $functions,
                static fn(LineFunction $function): bool => $function->awaitsRoleConfirmation()
            ) !== [],
            'scout_year_label' => $year['label'] ?? '',
            'selected_count' => $this->countSelected($lines),
            'pending_count' => $this->countPending($lines),
            'is_editable' => $batch->status === BatchStatus::Draft,
            'delivery_counts' => $this->deliveryCounts($batchId),
            // Null unless the send stopped before the end, with nothing
            // queued to finish it (issue #1447).
            'resume_remaining' => $this->publication->resumableRemaining($batch),
            'delivery_labels' => array_combine(
                array_map(static fn(DeliveryState $state): string => $state->value, DeliveryState::cases()),
                array_map(static fn(DeliveryState $state): string => $state->label(), DeliveryState::cases())
            ),
            'match_state_matched' => MatchState::Matched,
            'match_state_ambiguous' => MatchState::Ambiguous,
            'match_state_conflict' => MatchState::Conflict,
            'size_deviations' => $this->sizeDeviations($batch->pagesPerDocument, $lines),
        ]);
    }

    /**
     * POST /admin/attestations/{id}/rattacher — resolve one line.
     *
     * The button belongs to the validation form, so the ticks come along
     * with it and are kept first: the screen is redrawn afterwards, and a
     * tick lost there is a certificate deleted at publication.
     *
     * @param array<string, string> $params
     */
    public function assign(Request $request, array $params): Response
    {
        $batchId = IntegerInput::id($params['id'] ?? null);
        if ($batchId === null) {
            return $this->notFound();
        }

        $path = AttestationsController::PATH . '/' . $batchId;
        if (($guard = $this->guardCsrf($request, $path)) !== null) {
            return $guard;
        }

        $lineId = IntegerInput::id($request->getBody('line_id', ''));
        $choices = $request->getBody('member_id', []);
        $memberId = $lineId !== null && is_array($choices) ? IntegerInput::id($choices[$lineId] ?? null) : null;

        $selected = IntegerInput::idList($request->getBody('line_ids', []));
        if ($selected === null) {
            FlashMessage::set('error', self::UNREADABLE_SELECTION);

            return $this->redirect($path);
        }

        try {
            $this->verification->saveSelection($batchId, $selected);
            if ($lineId === null || $memberId === null) {
                FlashMessage::set('error', 'Choisissez un membre dans la liste proposée.');

                return $this->redirect($path);
            }

            $this->verification->assignMember($batchId, $lineId, $memberId);
            FlashMessage::set('success', 'Attestation rattachée.');
        } catch (\Throwable $e) {
            FlashMessage::set(
                'error',
                UserFacingMessage::from(
                    $e,
                    'Le rattachement a échoué. Rechargez la page et réessayez.'
                )
            );
        }

        return $this->redirect($path);
    }

    /**
     * POST /admin/attestations/{id}/publier — commit the selection and put
     * the kept certificates on their members' pages.
     *
     * One gesture, because it is one decision. From here the batch itself
     * is read-only: a published certificate belongs to its member, and the
     * only thing left to do with a wrong one is take the batch back in
     * full. (A chef d'unité can still open a single document from that
     * member's own sheet, journaled at `security` level — ARCHITECTURE.md
     * §8.3 — which is a way to answer one family, not a way to re-check a
     * batch of two hundred.)
     *
     * @param array<string, string> $params
     */
    public function publish(Request $request, array $params): Response
    {
        $batchId = IntegerInput::id($params['id'] ?? null);
        if ($batchId === null) {
            return $this->notFound();
        }

        $path = AttestationsController::PATH . '/' . $batchId;
        if (($guard = $this->guardCsrf($request, $path)) !== null) {
            return $guard;
        }

        // All or nothing: a list of ids where one does not parse is a
        // selection nobody made, and applying the rest would delete
        // certificates the reader meant to keep (Core\Service\IntegerInput
        // ::idList()'s own reasoning, SECURITY.md §35).
        $selected = IntegerInput::idList($request->getBody('line_ids', []));
        if ($selected === null) {
            FlashMessage::set('error', self::UNREADABLE_SELECTION);

            return $this->redirect($path);
        }

        try {
            $result = $this->publication->publish($batchId, $selected, AuthSession::getUserAccountId());
            FlashMessage::set(
                'success',
                sprintf(
                    '%d attestation(s) publiée(s)%s.%s',
                    $result['published'],
                    $result['discarded'] === 0
                        ? ''
                        : sprintf(
                            $result['filesKept'] === 0
                                ? ', %d écartée(s) et supprimée(s)'
                                : ', %d écartée(s) et retirée(s) du lot',
                            $result['discarded']
                        ),
                    $result['filesKept'] === 0
                        ? ''
                        : sprintf(
                            ' %d fichier(s) écarté(s) n\'ont pas pu être supprimés du disque : '
                            . 'ils ne sont plus accessibles, signalez-le à un administrateur.',
                            $result['filesKept']
                        )
                )
            );
        } catch (\Throwable $e) {
            FlashMessage::set(
                'error',
                UserFacingMessage::from(
                    $e,
                    'La publication a échoué. Rechargez la page et réessayez.'
                )
            );
        }

        return $this->redirect($path);
    }

    /**
     * POST /admin/attestations/{id}/prevenir — send the batch out.
     *
     * Always a gesture, never automatic: a certificate has a short window
     * of use, and a family that does not know theirs is there will ask for
     * it in June, by e-mail, to the treasurer.
     *
     * @param array<string, string> $params
     */
    public function notify(Request $request, array $params): Response
    {
        $batchId = IntegerInput::id($params['id'] ?? null);
        if ($batchId === null) {
            return $this->notFound();
        }

        $path = AttestationsController::PATH . '/' . $batchId;
        if (($guard = $this->guardCsrf($request, $path)) !== null) {
            return $guard;
        }

        try {
            $this->publication->startDistribution($batchId, AuthSession::getUserAccountId());
            FlashMessage::set(
                'success',
                'Envoi lancé. Les messages partent par petits groupes ; revenez sur cette page pour suivre.'
            );
        } catch (\Throwable $e) {
            FlashMessage::set(
                'error',
                UserFacingMessage::from(
                    $e,
                    'L\'envoi n\'a pas pu être lancé. Rechargez la page et réessayez.'
                )
            );
        }

        return $this->redirect($path);
    }

    /**
     * POST /admin/attestations/{id}/relancer-envoi — start a stopped send
     * again (issue #1447).
     *
     * Offered only when the chain stopped before the end — its failures
     * capped, or a batch sent before the chain re-armed itself after a
     * failure — and it sends only what is still pending: the families
     * already served are not written to again. Not to be confused with
     * « Reprendre le lot » below, which takes the documents back.
     *
     * @param array<string, string> $params
     */
    public function resumeDistribution(Request $request, array $params): Response
    {
        $batchId = IntegerInput::id($params['id'] ?? null);
        if ($batchId === null) {
            return $this->notFound();
        }

        $path = AttestationsController::PATH . '/' . $batchId;
        if (($guard = $this->guardCsrf($request, $path)) !== null) {
            return $guard;
        }

        try {
            $pending = $this->publication->resumeDistribution($batchId, AuthSession::getUserAccountId());
            FlashMessage::set(
                'success',
                $pending === 0
                    ? 'Envoi repris : toutes les attestations sont parties, la notification aux familles va suivre.'
                    : sprintf(
                        'Envoi repris : %d attestation(s) restante(s) partent par petits groupes ; '
                            . 'revenez sur cette page pour suivre.',
                        $pending
                    )
            );
        } catch (\Throwable $e) {
            FlashMessage::set(
                'error',
                UserFacingMessage::from(
                    $e,
                    'L\'envoi n\'a pas pu être repris. Rechargez la page et réessayez.'
                )
            );
        }

        return $this->redirect($path);
    }

    /**
     * POST /admin/attestations/{id}/reprendre — take the whole batch back.
     *
     * The remedy for the one mistake that is only visible afterwards: a
     * split one page out of step gives every family the next family's
     * certificate, and nothing downstream ever compares the two again. It
     * has to be one frank gesture — deleting forty documents by hand from
     * forty member sheets is how half a wrong batch survives.
     *
     * Back to the deposit page rather than to a batch that no longer
     * exists: the next thing to do is deposit a corrected file, and the
     * screen should already be there.
     *
     * @param array<string, string> $params
     */
    public function resetBatch(Request $request, array $params): Response
    {
        $batchId = IntegerInput::id($params['id'] ?? null);
        if ($batchId === null) {
            return $this->notFound();
        }

        if (($guard = $this->guardCsrf($request, AttestationsController::PATH . '/' . $batchId)) !== null) {
            return $guard;
        }

        try {
            $result = $this->reset->reset($batchId, AuthSession::getUserAccountId());
            FlashMessage::set(
                'success',
                sprintf(
                    'Lot repris : %d document(s) retiré(s) des pages des membres. '
                    . 'Les e-mails déjà partis, eux, ne reviennent pas.',
                    $result['documents']
                )
            );
        } catch (\Throwable $e) {
            FlashMessage::set(
                'error',
                UserFacingMessage::from(
                    $e,
                    'La reprise a échoué. Rechargez la page et réessayez.'
                )
            );

            return $this->redirect(AttestationsController::PATH . '/' . $batchId);
        }

        return $this->redirect(AttestationsController::PATH);
    }

    /**
     * How many certificates are in each delivery state, in the enum's own
     * order so the screen reads the same every time.
     *
     * @return array<string, int>
     */
    private function deliveryCounts(int $batchId): array
    {
        $stored = $this->lines->countByDeliveryState($batchId);

        $counts = [];
        foreach (DeliveryState::cases() as $state) {
            $counts[$state->value] = $stored[$state->value] ?? 0;
        }

        return $counts;
    }

    /**
     * The function each certificate is about, in the batch's own year and in
     * the section it names (issue #2156). Worked out once for the page: the
     * filter, its counts and the rows all read this.
     *
     * @param list<BatchLine> $lines
     * @return array<int, LineFunction> keyed by line id; a line without a
     *                                  member is absent
     */
    private function lineFunctions(int $scoutYearId, array $lines): array
    {
        $matched = [];
        foreach ($lines as $line) {
            if ($line->memberId !== null) {
                $matched[$line->id] = ['memberId' => $line->memberId, 'section' => $line->section()];
            }
        }

        return $this->functions->resolve($scoutYearId, $matched);
    }

    /**
     * The function filter's items, in `partials/select_bar.html.twig`'s
     * shape.
     *
     * The set comes from the database, varies from one unit to the next and
     * carries long labels — « Animateur d'unité », « Équipier d'unité » —
     * which is exactly the rule's "open-ended set, coming from the
     * database → select bar" side (design.md §1.4). A nav rail is for a
     * fixed set declared in code.
     *
     * Only functions somebody on screen actually holds are offered: a
     * filter naming a function no row carries hides everything and explains
     * nothing.
     *
     * @param array<int, LineFunction> $functions keyed by line id
     * @return list<array{id: string, label: string, badge: string, selected: bool}>
     */
    private function functionFilterItems(array $functions): array
    {
        $counts = [];
        foreach ($functions as $line) {
            $label = $line->function?->label;
            if ($label !== null) {
                $counts[$label] = ($counts[$label] ?? 0) + 1;
            }
        }

        ksort($counts);

        $items = [];
        foreach ($counts as $label => $count) {
            $items[] = [
                'id' => (string) $label,
                'label' => (string) $label,
                'badge' => (string) $count,
                'selected' => false,
            ];
        }

        return $items;
    }

    /** @param list<\Modules\Attestations\Repository\BatchLine> $lines */
    private function countSelected(array $lines): int
    {
        return count(array_filter($lines, static fn($line): bool => $line->isSelected));
    }

    /**
     * The lines still waiting on a person: no member yet, or held back for a
     * check and not ticked — publishing would delete either.
     *
     * @param list<\Modules\Attestations\Repository\BatchLine> $lines
     */
    private function countPending(array $lines): int
    {
        return count(array_filter(
            $lines,
            static fn($line): bool => $line->needsAttention() || ($line->check !== null && !$line->isSelected)
        ));
    }

    /**
     * The certificates whose length is not the batch's usual one (issue
     * #1931) — the ones the screen names and asks to be opened.
     *
     * @param list<\Modules\Attestations\Repository\BatchLine> $lines
     * @return list<\Modules\Attestations\Repository\BatchLine>
     */
    private function sizeDeviations(int $usualPages, array $lines): array
    {
        return array_values(array_filter(
            $lines,
            static fn($line): bool => $line->pageCount() !== $usualPages
        ));
    }
}
