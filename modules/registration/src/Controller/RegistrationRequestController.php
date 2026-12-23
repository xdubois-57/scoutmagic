<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Registration\Controller;

use Core\Config\ScoutYearService;
use Core\Http\Controller\AbstractController;
use Core\Http\FlashMessage;
use Core\Http\Request;
use Core\Http\Response;
use Core\Import\FeeCategoryRepository;
use Core\Import\MemberYearRepository;
use Core\Member\FeeEstimationService;
use Core\Member\MemberService;
use Core\Member\MemberYearService;
use Core\Member\SectionService;
use Core\ScoutYear\ScoutYearResolver;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\DecryptionException;
use Core\Security\UserAccountRepository;
use Core\Service\IntegerInput;
use Modules\Registration\Repository\AgeBracketRepository;
use Modules\Registration\Repository\ImportedMember;
use Modules\Registration\Repository\RegistrationRequest;
use Modules\Registration\Repository\RegistrationRequestRepository;
use Modules\Registration\Service\ManualLinkPreview;
use Modules\Registration\Service\ManualLinkPreviewService;
use Modules\Registration\Service\MigrationService;
use Modules\Registration\Service\RecommendationService;
use Modules\Registration\Service\RegistrationException;
use Modules\Registration\Service\RequestDecisionService;
use Modules\Registration\Service\RequestEmailService;
use Modules\Registration\Service\RequestStatusService;
use Modules\Registration\Service\ResemblingMemberFinder;
use Modules\Registration\Service\SlotMath;
use Modules\Registration\Service\SlotService;
use Twig\Environment;

/**
 * "Fiche d'une demande" (module spec Deliverable 2): the fields Desk itself
 * asks for, in the exact order Desk encodes them, everything parent-
 * submitted strictly read-only except "section prévue" (staff-decided,
 * scoped to the slot's own branch, never shown to a parent), "tarif"
 * (a suggestion, always overridable) and the internal notes (encrypted,
 * never journaled). Status transitions and manual Desk-tiers-number
 * linking live here too — see module.json's own
 * /config/inscriptions/demandes/{id}/* route family. « Accepter » and
 * « Refuser » take the decision through Service\RequestDecisionService,
 * the one door the list's dialog and the bulk refusal use as well (issue
 * #843, IT-08); the « E-mail de décision » block's three buttons post to
 * Controller\RequestDecisionEmailController.
 *
 * Every act here names the account taking it (issue #1456), read from the
 * session and handed to the service — the journal line and the request's
 * « Dernière décision » both carry it.
 */
class RegistrationRequestController extends AbstractController
{
    private const MESSAGE_STATUS_UPDATED = 'Statut mis à jour.';

    public function __construct(
        protected Environment $twig,
        private RegistrationRequestRepository $requestRepository,
        private AgeBracketRepository $ageBracketRepository,
        private SectionService $sectionService,
        private FeeCategoryRepository $feeCategoryRepository,
        private FeeEstimationService $feeEstimationService,
        private RequestStatusService $statusService,
        private RequestEmailService $emailService,
        private MigrationService $migrationService,
        private ManualLinkPreviewService $linkPreviewService,
        private MemberYearRepository $memberYearRepository,
        private ScoutYearResolver $scoutYearResolver,
        private ScoutYearService $scoutYearService,
        private MemberService $memberService,
        private RequestDecisionService $decisionService,
        private UserAccountRepository $userAccountRepository,
        private ResemblingMemberFinder $resemblingMembers
    ) {
    }

    /**
     * GET /config/inscriptions/demandes/{id}
     *
     * @param array<string, string> $params
     */
    public function show(Request $request, array $params): Response
    {
        $registrationRequest = $this->findOrNull($params);
        if ($registrationRequest === null) {
            return new Response('Not Found', 404);
        }

        return $this->render('@registration/request_detail.html.twig', $this->buildContext($registrationRequest));
    }

    /**
     * POST /config/inscriptions/demandes/{id}/accept
     *
     * @param array<string, string> $params
     */
    public function accept(Request $request, array $params): Response
    {
        return $this->applyTransition(
            $request,
            $params,
            fn($r) => $this->decide($r, RequestDecisionService::DECISION_ACCEPT, null)
        );
    }

    /**
     * POST /config/inscriptions/demandes/{id}/refuse — with its reason,
     * « Pas de place » or « Autre » (issue #843 D6): a refusal without one
     * is refused by RequestStatusService::refuse() and changes nothing.
     *
     * @param array<string, string> $params
     */
    public function refuse(Request $request, array $params): Response
    {
        $reason = (string) $request->getBody('refusal_reason', '');

        return $this->applyTransition(
            $request,
            $params,
            fn($r) => $this->decide($r, RequestDecisionService::DECISION_REFUSE, $reason)
        );
    }

    /**
     * POST /config/inscriptions/demandes/{id}/withdraw
     *
     * @param array<string, string> $params
     */
    public function withdraw(Request $request, array $params): Response
    {
        return $this->applyTransition($request, $params, function ($r): string {
            $this->decisionService->assertDecidableYear($r);
            $this->statusService->withdraw($r, AuthSession::getUserAccountId());

            return self::MESSAGE_STATUS_UPDATED;
        });
    }

    /**
     * POST /config/inscriptions/demandes/{id}/revert
     *
     * @param array<string, string> $params
     */
    public function revert(Request $request, array $params): Response
    {
        return $this->applyTransition($request, $params, function ($r): string {
            $this->decisionService->assertDecidableYear($r);
            $this->statusService->revertToPending($r, AuthSession::getUserAccountId());

            return self::MESSAGE_STATUS_UPDATED;
        });
    }

    /**
     * POST /config/inscriptions/demandes/{id}/intended-section — restricted
     * to a section belonging to the slot (birth date-derived branch) the
     * request itself falls into, exactly like the public form's own
     * "desired section" validation (never trusts the submitted id blindly).
     *
     * @param array<string, string> $params
     */
    public function saveIntendedSection(Request $request, array $params): Response
    {
        $registrationRequest = $this->findOrNull($params);
        if ($registrationRequest === null) {
            return new Response('Not Found', 404);
        }
        if (($guard = $this->guardCsrf(
            $request,
            '/config/inscriptions/demandes/' . $registrationRequest->id
        )) !== null) {
            return $guard;
        }

        $submitted = (int) $request->getBody('intended_section_id', '0');
        $sectionId = $submitted > 0 && $this->sectionBelongsToRequestSlot($registrationRequest, $submitted)
            ? $submitted
            : null;

        $this->requestRepository->updateIntendedSection($registrationRequest->id, $sectionId);
        FlashMessage::set('success', 'Section prévue mise à jour.');

        return $this->redirectToFiche($registrationRequest->id);
    }

    /**
     * POST /config/inscriptions/demandes/{id}/fee-category
     *
     * @param array<string, string> $params
     */
    public function saveFeeCategory(Request $request, array $params): Response
    {
        $registrationRequest = $this->findOrNull($params);
        if ($registrationRequest === null) {
            return new Response('Not Found', 404);
        }
        if (($guard = $this->guardCsrf(
            $request,
            '/config/inscriptions/demandes/' . $registrationRequest->id
        )) !== null) {
            return $guard;
        }

        $submitted = (int) $request->getBody('fee_category_id', '0');
        $feeCategoryId = null;
        if ($submitted > 0) {
            foreach ($this->feeCategoryRepository->findAll() as $category) {
                if ($category['id'] === $submitted) {
                    $feeCategoryId = $submitted;
                    break;
                }
            }
        }

        $this->requestRepository->updateFeeCategory($registrationRequest->id, $feeCategoryId);
        FlashMessage::set('success', 'Tarif mis à jour.');

        return $this->redirectToFiche($registrationRequest->id);
    }

    /**
     * POST /config/inscriptions/demandes/{id}/notes — « Note interne », a
     * form and a route of its own (issue #843, IT-08): saving it never
     * sends an e-mail and never touches the status or the decision. Encrypted
     * at rest; only the fact that a save happened is journaled, never the
     * text (module spec's own stricter rule for this one field).
     *
     * @param array<string, string> $params
     */
    public function saveNotes(Request $request, array $params): Response
    {
        $registrationRequest = $this->findOrNull($params);
        if ($registrationRequest === null) {
            return new Response('Not Found', 404);
        }
        if (($guard = $this->guardCsrf(
            $request,
            '/config/inscriptions/demandes/' . $registrationRequest->id
        )) !== null) {
            return $guard;
        }

        $this->decisionService->saveNote(
            $registrationRequest,
            (string) $request->getBody('internal_notes', ''),
            AuthSession::getUserAccountId()
        );
        FlashMessage::set('success', 'Note enregistrée.');

        return $this->redirectToFiche($registrationRequest->id);
    }

    /**
     * POST /config/inscriptions/demandes/{id}/link — « Lier à un membre
     * Desk », first step: shows the member the Desk « numéro de tiers »
     * designates beside the request's child, and the addresses that would
     * become logins on their record (issue #2029). **Writes nothing.**
     * Refuses an unknown number and a member linked to another request.
     *
     * @param array<string, string> $params
     */
    public function link(Request $request, array $params): Response
    {
        return $this->withLinkPreview(
            $request,
            $params,
            fn(RegistrationRequest $r, ManualLinkPreview $preview): Response => $this->renderLinkPreview($r, $preview)
        );
    }

    /**
     * POST /config/inscriptions/demandes/{id}/link/confirm — the second
     * step, which links, through the exact same Service\MigrationService::
     * migrate() an automatic reconciliation match goes through (module
     * spec: "un seul chemin de code, pas deux").
     *
     * Nothing the first page said is taken on trust: the preview is read
     * again. A member who is no longer as shown (another one, or renamed by
     * an import in between: ManualLinkPreview::fingerprint()), or a difference
     * nobody confirmed, shows the page again instead of linking. The
     * addresses are taken over only on the explicit « take_over » choice,
     * and only those the page listed — one the family confirmed in between
     * was seen by nobody.
     *
     * @param array<string, string> $params
     */
    public function confirmLink(Request $request, array $params): Response
    {
        return $this->withLinkPreview(
            $request,
            $params,
            function (RegistrationRequest $r, ManualLinkPreview $preview) use ($request): Response {
                $shown = $request->getBody('shown', '');
                if (!is_string($shown) || !hash_equals($preview->fingerprint(), $shown)) {
                    return $this->renderLinkPreview(
                        $r,
                        $preview,
                        'Rien n\'a été lié : le membre trouvé a changé depuis l\'affichage. Vérifiez-le à nouveau.'
                    );
                }
                if ($preview->needsConfirmation() && $request->getBody('same_child', '') !== '1') {
                    return $this->renderLinkPreview(
                        $r,
                        $preview,
                        'Rien n\'a été lié : cochez la case pour confirmer qu\'il s\'agit bien du même enfant.'
                    );
                }

                $takenOver = $request->getBody('addresses', '') === 'take_over'
                    ? array_values(array_intersect(
                        array_keys($preview->addresses),
                        IntegerInput::idList($request->getBody('address_ids', [])) ?? []
                    ))
                    : [];
                $linked = $this->migrationService->migrate(
                    $r->id,
                    $preview->memberId,
                    AuthSession::getUserAccountId(),
                    $takenOver
                );
                $linked
                    ? FlashMessage::set('success', 'Demande liée au membre Desk et encodée.')
                    : FlashMessage::set(
                        'warning',
                        'Cette demande était déjà liée à ce membre : votre choix sur les adresses n\'a pas été appliqué. '
                            . 'Vérifiez les adresses sur la fiche du membre.'
                    );

                return $this->redirectToFiche($r->id);
            }
        );
    }

    /**
     * What both steps of the manual link check before anything else.
     *
     * @param array<string, string> $params
     * @param callable(RegistrationRequest, ManualLinkPreview): Response $step
     */
    private function withLinkPreview(Request $request, array $params, callable $step): Response
    {
        $registrationRequest = $this->findOrNull($params);
        if ($registrationRequest === null) {
            return new Response('Not Found', 404);
        }
        if (($guard = $this->guardCsrf(
            $request,
            '/config/inscriptions/demandes/' . $registrationRequest->id
        )) !== null) {
            return $guard;
        }

        try {
            // Encoding a request is a decision too: not on a past year (issue #1936).
            $this->decisionService->assertDecidableYear($registrationRequest);
            $deskId = $request->getBody('desk_id', '');

            try {
                $preview = $this->linkPreviewService->preview(
                    $registrationRequest,
                    is_string($deskId) ? $deskId : ''
                );
            } catch (DecryptionException) {
                // Nobody can confirm a child whose name cannot be shown.
                throw new RegistrationException(
                    'Rien n\'a été lié : la fiche de ce membre est illisible et ne peut pas être comparée à la demande.'
                );
            }

            return $step($registrationRequest, $preview);
        } catch (RegistrationException $e) {
            FlashMessage::set('error', $e->getMessage());

            return $this->redirectToFiche($registrationRequest->id);
        }
    }

    private function renderLinkPreview(
        RegistrationRequest $registrationRequest,
        ManualLinkPreview $preview,
        ?string $error = null
    ): Response {
        return $this->render('@registration/request_link_preview.html.twig', [
            'r' => $registrationRequest,
            'preview' => $preview,
            'error' => $error,
            'csrf_token' => CsrfGuard::generateToken(),
        ]);
    }

    /**
     * One of the fiche's status buttons: $transition changes the request
     * and answers the confirmation to show.
     *
     * @param array<string, string> $params
     * @param callable(RegistrationRequest): string $transition
     */
    private function applyTransition(Request $request, array $params, callable $transition): Response
    {
        $registrationRequest = $this->findOrNull($params);
        if ($registrationRequest === null) {
            return new Response('Not Found', 404);
        }
        if (($guard = $this->guardCsrf(
            $request,
            '/config/inscriptions/demandes/' . $registrationRequest->id
        )) !== null) {
            return $guard;
        }

        try {
            FlashMessage::set('success', $transition($registrationRequest));
        } catch (RegistrationException $e) {
            FlashMessage::set('error', $e->getMessage());
        }

        return $this->redirectToFiche($registrationRequest->id);
    }

    /**
     * A decision taken from the fiche, through the one door every decision
     * takes (RequestDecisionService::apply()), and the confirmation that
     * says whether an e-mail is leaving.
     *
     * @throws RegistrationException when the decision cannot be taken
     */
    private function decide(
        RegistrationRequest $registrationRequest,
        string $decision,
        ?string $reason
    ): string {
        $plannedFor = $this->decisionService->apply(
            $registrationRequest,
            $decision,
            $reason,
            AuthSession::getUserAccountId()
        );

        return $this->decisionService->confirmation(
            $decision,
            $reason,
            1,
            RequestDecisionService::FROM_REQUEST_PAGE,
            $plannedFor
        );
    }

    /**
     * @param array<string, string> $params
     */
    private function findOrNull(array $params): ?RegistrationRequest
    {
        $id = (int) ($params['id'] ?? 0);
        return $id > 0 ? $this->requestRepository->findById($id) : null;
    }

    private function redirectToFiche(int $id): Response
    {
        return $this->redirect('/config/inscriptions/demandes/' . $id);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildContext(RegistrationRequest $registrationRequest): array
    {
        $scoutYear = $this->scoutYearService->findById($registrationRequest->scoutYearId);
        $scoutYearLabel = $scoutYear['label'] ?? '';

        $brackets = $this->ageBracketRepository->findAllOrdered();
        $slot = $this->requestSlot($registrationRequest, $brackets, $scoutYearLabel);

        $sections = $this->sectionService->getAllWithBranches(true);
        $sectionLabels = [];
        foreach ($sections as $section) {
            $sectionLabels[$section['id']] = $section['name'] ?? $section['desk_code'];
        }
        $sectionsInBranch = $slot !== null
            ? array_values(array_filter(
                $sections,
                static fn(array $s) => $s['age_branch_id'] === $slot['age_branch_id']
            ))
            : [];

        $feeEstimate = $this->feeEstimationService->estimate(
            $registrationRequest->street,
            $registrationRequest->number,
            null,
            $registrationRequest->postalCode,
            $registrationRequest->scoutYearId,
            $registrationRequest->id
        );

        // Only a request still waiting for a decision is concerned (issue #1936).
        $pending = RegistrationRequest::STATUS_PENDING;
        $earlierRefusal = $registrationRequest->status === $pending
            ? $this->requestRepository->findEarlierRefusal($registrationRequest)
            : null;

        $decidable = $this->decisionService->isDecidableYear($registrationRequest->scoutYearId);

        $linkedMemberYearId = null;
        if ($registrationRequest->linkedMemberId !== null) {
            $publicYear = $this->scoutYearResolver->getCurrentPublicYear();
            $memberYear = $this->memberYearRepository->findByMemberAndYear(
                $registrationRequest->linkedMemberId,
                (int) $publicYear['id']
            );
            $linkedMemberYearId = $memberYear['id'] ?? null;
        }

        return [
            'r' => $registrationRequest,
            // « Demande #… » under « Formulaire d'inscription › Demandes »
            // (module.json's two ancestors, issue #843 D1): the request's
            // number, never the child's name, which the page itself shows.
            'breadcrumb_current' => 'Demande #' . $registrationRequest->id,
            'scout_year_label' => $scoutYearLabel,
            'slot_label' => RecommendationService::requestSlotLabel($brackets, $slot),
            'desired_section_label' => $registrationRequest->desiredSectionId !== null
                ? ($sectionLabels[$registrationRequest->desiredSectionId] ?? '—')
                : null,
            'sections_in_branch' => $sectionsInBranch,
            'fee_categories' => $this->feeCategoryRepository->findAll(),
            'fee_estimate' => $feeEstimate,
            'siblings' => $this->siblingDetails($registrationRequest, $scoutYearLabel),
            'visible_status' => $this->statusService->visibleStatus($registrationRequest),
            // A past year is consultation only (issue #1936): no button.
            'earlier_refusal' => $earlierRefusal,
            'decidable' => $decidable,
            // Members this child looks like (issue #2029), as long as the
            // request can still be accepted or linked.
            'resembling_members' => $decidable && $registrationRequest->status !== RegistrationRequest::STATUS_ENCODED
                ? $this->resemblingMembers($registrationRequest)
                : [],
            // « E-mail de décision » (issue #843, IT-08): null while the
            // request holds no decision, and the block is then absent.
            'email_panel' => $this->emailService->panel($registrationRequest),
            // Whether new decisions plan their e-mail (IT-09): what the
            // block says under « Non planifié », « Prévu le … » and
            // « Annulé … » depends on it.
            'auto_send_enabled' => $this->decisionService->automaticSending()->isEnabled(),
            'linked_member_year_id' => $linkedMemberYearId,
            'last_decision' => $this->lastDecision($registrationRequest),
            'csrf_token' => CsrfGuard::generateToken(),
        ];
    }

    /**
     * Null when a member's row cannot be read: the page stays usable, and
     * says that nothing was compared rather than showing no warning.
     *
     * @return list<ImportedMember>|null
     */
    private function resemblingMembers(RegistrationRequest $registrationRequest): ?array
    {
        try {
            return $this->resemblingMembers->find($registrationRequest);
        } catch (DecryptionException) {
            return null;
        }
    }

    /**
     * « Dernière décision » under the status (issue #1456): when, and by
     * whom — the account's first and last name, as the member notes and
     * the audit timeline name an author (UserAccountRepository::
     * findNamesByIds()). Null when no decision is recorded, and the line
     * is then absent. `author` is null for a decision the site took
     * itself (« automatique »), and `account_id` lets the page still say
     * something for an account that has no name on record.
     *
     * Nothing here widens who sees what: this page is already reserved to
     * the route's role, and a staff member's name is what the journal
     * shows that same role.
     *
     * @return array{at: \DateTimeImmutable, author: ?string, account_id: ?int}|null
     */
    private function lastDecision(RegistrationRequest $registrationRequest): ?array
    {
        if ($registrationRequest->decidedAt === null) {
            return null;
        }

        $accountId = $registrationRequest->decidedByUserAccountId;
        $author = null;
        if ($accountId !== null) {
            $name = $this->userAccountRepository->findNamesByIds([$accountId])[$accountId] ?? null;
            $full = $name !== null
                ? trim(trim((string) $name['first_name']) . ' ' . trim((string) $name['last_name']))
                : '';
            $author = $full !== '' ? $full : null;
        }

        return ['at' => $registrationRequest->decidedAt, 'author' => $author, 'account_id' => $accountId];
    }

    /**
     * A declared sibling's name and where they're projected to sit for
     * THIS request's target scout year — same "never recompute an age by
     * hand, always go through MemberYearService::getEffectiveAge()" rule
     * as everywhere else (Service\SlotService::projectedHeadcountBySlot(),
     * member_stats), fed with the sibling's real birth date and
     * scout_year_offset from their current member_year row rather than a
     * hardcoded assumption. A sibling with no member_year for the current
     * public year (left the unit, data not yet imported...) still shows
     * by name if findable at all, with a placeholder section — never
     * silently dropped from the list, unlike the old bare count which
     * gave staff no way to tell who these siblings even were.
     *
     * @return array<int, array{name: string, section_label: string}>
     */
    private function siblingDetails(
        RegistrationRequest $registrationRequest,
        string $targetScoutYearLabel
    ): array
    {
        $publicYear = $this->scoutYearResolver->getCurrentPublicYear();
        $referenceYear = MemberYearService::referenceYearFromScoutYearLabel($targetScoutYearLabel);
        $memberYearService = new MemberYearService();

        $details = [];
        foreach ($this->requestRepository->findSiblingMemberIds($registrationRequest->id) as $memberId) {
            $profile = $this->memberService->findProfileByMemberAndYear($memberId, (int) $publicYear['id']);
            if ($profile === null) {
                $details[] = ['name' => "Membre #{$memberId}", 'section_label' => 'Section inconnue'];
                continue;
            }

            $birthYear = MemberYearService::extractBirthYear($profile->birthDate);
            $effective = $memberYearService->getEffectiveAge($birthYear, $profile->scoutYearOffset, $referenceYear);
            // Named as the request's own « Créneau » is (IT-11).
            $sectionLabel = $effective->branchName !== null && $effective->yearInBranch !== null
                ? RecommendationService::yearOfJourneyLabel($effective->branchName, $effective->yearInBranch)
                : RecommendationService::OUTSIDE_BRACKETS_LABEL;

            $details[] = [
                'name' => trim($profile->firstName . ' ' . $profile->lastName),
                'section_label' => $sectionLabel,
            ];
        }

        return $details;
    }

    /**
     * @param array<\Modules\Registration\Repository\AgeBracket> $brackets
     * @return array{age_branch_id: int, year_in_branch: int}|null
     */
    private function requestSlot(
        RegistrationRequest $registrationRequest,
        array $brackets,
        string $scoutYearLabel
    ): ?array
    {
        $referenceYear = MemberYearService::referenceYearFromScoutYearLabel($scoutYearLabel);

        return SlotMath::slotForBirthDate($brackets, $registrationRequest->birthDate, $referenceYear);
    }

    private function sectionBelongsToRequestSlot(
        RegistrationRequest $registrationRequest,
        int $sectionId
    ): bool
    {
        $scoutYear = $this->scoutYearService->findById($registrationRequest->scoutYearId);
        $brackets = $this->ageBracketRepository->findAllOrdered();
        $slot = $this->requestSlot($registrationRequest, $brackets, $scoutYear['label'] ?? '');
        if ($slot === null) {
            return false;
        }

        foreach ($this->sectionService->getAllWithBranches(true) as $section) {
            if ($section['id'] === $sectionId && $section['age_branch_id'] === $slot['age_branch_id']) {
                return true;
            }
        }

        return false;
    }
}
