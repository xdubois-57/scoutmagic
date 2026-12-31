<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Member\Controller;

use Core\Config\SettingService;
use Core\Http\Controller\AbstractController;
use Core\Http\Request;
use Core\Http\FlashMessage;
use Core\Http\Response;
use Core\Import\MemberYearRepository;
use Core\Journal\JournalService;
use Core\Member\DepartureService;
use Core\Member\Export\MemberExportRowBuilder;
use Core\Member\Export\MemberExportService;
use Core\Member\AdminMemberPageService;
use Core\Member\MemberNoteException;
use Core\Mail\SuppressedRecipientException;
use Core\Member\MemberDocumentMailer;
use Core\Member\MemberDocumentService;
use Core\Member\MemberNoteService;
use Core\Member\MemberNotFoundException;
use Core\Member\MemberService;
use Core\Member\MemberYearService;
use Core\Member\Service\MemberSearchService;
use Core\Member\TemporaryMemberSession;
use Core\ScoutYear\ScoutYearResolver;
use Core\ScoutYear\ScoutYearSession;
use Core\Member\SectionStaffAuthorizationService;
use Core\Security\AuthSession;
use Core\Security\Role;
use Twig\Environment;

/**
 * GET /admin/members — search and view members of the effective scout year.
 */
class MemberSearchController extends AbstractController
{
    public function __construct(
        protected Environment $twig,
        private MemberSearchService $searchService,
        private MemberService $memberService,
        private ScoutYearResolver $resolver,
        private MemberYearService $memberYearService,
        private DepartureService $departureService,
        private MemberExportRowBuilder $exportRowBuilder,
        private MemberExportService $exportService,
        private JournalService $journalService,
        private AdminMemberPageService $adminMemberPageService,
        private MemberYearRepository $memberYearRepository,
        private MemberNoteService $memberNoteService,
        private MemberDocumentService $memberDocumentService,
        private MemberDocumentMailer $memberDocumentMailer,
        private SettingService $settingService,
        // Optional and trailing so an installation wired before this
        // existed keeps working: without it the offset card simply is not
        // offered, which is the safe answer — the write would refuse it
        // anyway, and a control that cannot succeed is worse than none.
        private ?SectionStaffAuthorizationService $sectionStaffAuthorizationService = null,
        // The « Connexion » card (issue #2261, decision D16); without it the
        // card is not shown.
        private ?\Core\Security\MemberSignInService $memberSignIn = null
    ) {
    }

    /**
     * @param array<string, string> $params
     */
    public function index(Request $request, array $params): Response
    {
        $role = Role::fromString(AuthSession::getRole());
        $effective = $this->resolver->getEffectiveYear(ScoutYearSession::getPreviewId(), $role);

        // A search submitted with no text asks for the whole list (issue
        // #2245); a bare visit to the page, with no `q` at all, does not.
        $searched = $request->getQuery('q') !== null;
        $query = trim((string) $request->getQuery('q', ''));
        $scope = MemberSearchService::normalizeScope($request->getQuery('scope'));
        // Widening to the past years is an explicit act, never a default
        // and never a keystroke: every extra year is a whole year of
        // AES decryption in PHP (Service\MemberSearchService's own
        // docblock). The page offers a button; this reads what it sent.
        // Never for the whole list: that would be every member there ever was.
        $allYears = $query !== '' && $request->getQuery('annees') === '1';

        $results = [];
        if ($query !== '') {
            $results = $allYears
                ? $this->searchService->searchAllYears($query, $scope, $effective->id)
                : $this->searchService->searchGrouped($effective->id, $query, $scope, $effective->id);
        } elseif ($searched) {
            $results = $this->searchService->listYearGrouped($effective->id, $scope, $effective->id);
        }

        return $this->render('admin/members/search.html.twig', [
            'searched' => $searched,
            'query' => $query,
            'results' => $results,
            'scope' => $scope,
            'scopes' => MemberSearchService::SCOPES,
            'all_years' => $allYears,
            'former_count' => count(array_filter($results, fn($r) => $r->isFormerMember)),
            'year_label' => $effective->label,
        ]);
    }

    /**
     * GET /admin/members/{id} — one member's own page, `role_min: admin`.
     *
     * The detail used to render below the search results, reached as
     * `/admin/members?q=…&member={id}`. It is dense — every Desk field,
     * the year's functions, the effective age, the scout-year offset, the
     * departure marker — and a route with an identifier is what this
     * codebase does everywhere else a person carries that much
     * (`/config/inscriptions/demandes/{id}`, `/members/{id}`). It also
     * makes the address shareable, which `?member=42` bolted onto a
     * search never was: that link dragged the `q=` along and replayed an
     * unrelated search for whoever opened it.
     *
     * **The page always shows the member's LAST KNOWN year**, whichever
     * one the search matched, and names it on screen. Someone looking up
     * a former member wants their most recent contact details, not the
     * ones from 2019 — and without the year being stated a chef d'unité
     * reads them as current and phones a number that stopped working
     * years ago.
     *
     * That is why the old "belongs to the effective scout year, or 404"
     * check is gone: it would 404 every former member, which is exactly
     * who the widened search exists to find. What replaces it is weaker
     * on purpose and still a real check — the `member_years` row must
     * exist, and the member must have a most recent year to show. The
     * boundary here is the route's own `role_min: admin`, unchanged.
     *
     * @param array<string, string> $params
     */
    public function show(Request $request, array $params): Response
    {
        $role = Role::fromString(AuthSession::getRole());
        $effective = $this->resolver->getEffectiveYear(ScoutYearSession::getPreviewId(), $role);
        $memberYearId = (int) ($params['id'] ?? 0);
        if ($memberYearId <= 0) {
            return $this->notFound();
        }

        $requested = $this->memberYearRepository->findById($memberYearId);
        if ($requested === null) {
            return $this->notFound();
        }

        // Normalise onto the member's most recent annual row: a link may
        // legitimately carry a past year's id, and the page shows the
        // latest either way.
        $latest = $this->memberYearRepository->findMostRecentForMember((int) $requested['member_id']);
        $memberYearId = (int) ($latest['id'] ?? $memberYearId);

        try {
            $profile = $this->memberService->getMemberProfile($memberYearId);
        } catch (MemberNotFoundException) {
            // @catch-unreachable The id was read just above, by findById() or by findMostRecentForMember()
            // (both join members), in this request; getMemberProfile() throws only when findById() then
            // finds nothing, which takes a delete of that row between the two reads.
            return $this->notFound();
        }

        $effectiveAge = $this->memberYearService->getEffectiveAge(
            MemberYearService::extractBirthYear($profile->birthDate),
            $profile->scoutYearOffset,
            MemberYearService::referenceYearFromScoutYearLabel($profile->scoutYearLabel)
        );
        $departureStatus = $this->departureService->getStatus($profile->memberYearId);

        return $this->render(
            'admin/members/show.html.twig',
            array_merge(
                $this->adminMemberPageService->buildPageData($profile, $effective->id),
                [
                    'member' => $profile,
                    'breadcrumb_current' => trim($profile->lastName . ' ' . $profile->firstName),
                    'effective_age' => $effectiveAge,
                    'departure_leaving' => $departureStatus->leaving ?? false,
                    'departure_comment' => $departureStatus->comment ?? '',
                    'is_temporary_member' => TemporaryMemberSession::get() === $profile->memberYearId,
                    // Keyed on the PERSISTENT member id, not the annual row:
                    // a note about a person outlives the scout year that saw
                    // it written.
                    'notes' => $this->memberNoteService->listForMember($profile->memberId),
                    'note_max_length' => MemberNoteService::MAX_LENGTH,
                    // The year the page is actually showing, which is the
                    // member's own latest — not necessarily the effective one.
                    'year_label' => $profile->scoutYearLabel,
                    'is_past_year' => $profile->scoutYearLabel !== $effective->label,
                    // « Année dans la branche » is an ANIMÉ's fact, and the
                    // write behind those buttons refuses anybody else
                    // (Core\Http\Controller\MemberController::
                    // updateScoutYearOffset()). Asked here with the same
                    // predicate rather than a second rule, so the card is
                    // never rendered where saving is guaranteed to fail — a
                    // staff member-year, an inactive row, or an animé of a
                    // section this account does not staff.
                    'can_edit_scout_year_offset' => $this->canEditScoutYearOffset($profile->memberYearId),
                    // How each account this member's addresses open is
                    // entered, and the staff's two actions (issue #2261).
                    'sign_in_accounts' => $this->memberSignIn?->accountsOf(
                        $profile->memberId,
                        (int) AuthSession::getUserAccountId(),
                        $role === Role::SUPERADMIN
                    ),
                ]
            )
        );
    }

    /**
     * @see \Core\Member\SectionStaffAuthorizationService::staffsAnimeMemberYear()
     *     for why this is an animé-only question, and why the card has to
     *     ask it rather than render unconditionally.
     */
    private function canEditScoutYearOffset(int $memberYearId): bool
    {
        $recordYearId = $this->memberService->getScoutYearIdForMemberYear($memberYearId);
        if ($recordYearId === null || $this->sectionStaffAuthorizationService === null) {
            return false;
        }

        // The same two years as the write (#1933): the record's own for
        // its section, the authorization year for whose section it is.
        return $this->sectionStaffAuthorizationService->staffsAnimeMemberYear(
            AuthSession::getEmail() ?? '',
            AuthSession::getRole(),
            $this->resolver->staffYearForRecordOf($recordYearId),
            $memberYearId,
            $recordYearId
        );
    }

    /**
     * POST /admin/members/{id}/notes — add one dated staff note.
     *
     * `role_min: admin`, the page's own floor: only the Staff d'Unité and
     * the superadmin reach these, and the router's guard is the whole
     * guarantee — there is no per-section compartmenting to apply on top
     * (see Core\Member\MemberNoteService's docblock for what that costs).
     *
     * @param array<string, string> $params
     */
    public function addNote(Request $request, array $params): Response
    {
        [$profile, $error] = $this->loadMember($params);
        if ($error !== null) {
            return $error;
        }
        if (($guard = $this->guardCsrf($request, $this->memberPath($profile->memberYearId))) !== null) {
            return $guard;
        }

        try {
            $this->memberNoteService->add(
                $profile->memberId,
                (string) $request->getBody('body', ''),
                AuthSession::getUserAccountId()
            );
            FlashMessage::set('success', 'Note ajoutée.');
        } catch (MemberNoteException $e) {
            FlashMessage::set('error', $e->getMessage());
        }

        return $this->redirect($this->memberPath($profile->memberYearId));
    }

    /**
     * POST /admin/members/{id}/notes/{note_id} — correct an entry.
     *
     * Any reader may edit any entry, deliberately: everyone who can read
     * these is a chef d'unité. The author and the date are not touched —
     * they are what gives the history its meaning.
     *
     * @param array<string, string> $params
     */
    public function updateNote(Request $request, array $params): Response
    {
        [$profile, $error] = $this->loadMember($params);
        if ($error !== null) {
            return $error;
        }
        if (($guard = $this->guardCsrf($request, $this->memberPath($profile->memberYearId))) !== null) {
            return $guard;
        }

        try {
            $this->memberNoteService->update(
                $profile->memberId,
                (int) ($params['note_id'] ?? 0),
                (string) $request->getBody('body', ''),
                AuthSession::getUserAccountId()
            );
            FlashMessage::set('success', 'Note modifiée.');
        } catch (MemberNoteException $e) {
            FlashMessage::set('error', $e->getMessage());
        }

        return $this->redirect($this->memberPath($profile->memberYearId));
    }

    /**
     * POST /admin/members/{id}/notes/{note_id}/delete
     *
     * A note written by mistake on the wrong person has to be able to
     * disappear, or somebody works around it by appending "ignorer la
     * note ci-dessus".
     *
     * @param array<string, string> $params
     */
    public function deleteNote(Request $request, array $params): Response
    {
        [$profile, $error] = $this->loadMember($params);
        if ($error !== null) {
            return $error;
        }
        if (($guard = $this->guardCsrf($request, $this->memberPath($profile->memberYearId))) !== null) {
            return $guard;
        }

        try {
            $this->memberNoteService->delete(
                $profile->memberId,
                (int) ($params['note_id'] ?? 0),
                AuthSession::getUserAccountId()
            );
            FlashMessage::set('success', 'Note supprimée.');
        } catch (MemberNoteException $e) {
            FlashMessage::set('error', $e->getMessage());
        }

        return $this->redirect($this->memberPath($profile->memberYearId));
    }

    /**
     * POST /admin/members/{id}/documents/{document_id}/renvoyer — send one
     * private document to the family again.
     *
     * The one gesture the Staff d'Unité bypass on `files.owner_member_id`
     * exists for (ARCHITECTURE.md §8.3): a family says « nous n'avons rien
     * reçu », and without this the only answer is to deposit the whole
     * federation PDF again.
     *
     * Three things are decided here rather than by the form:
     *
     * - **The document must belong to THIS member.** A document id in a
     *   request body is a request, never an authority (SECURITY.md §3):
     *   without this check the route would mail any private document in the
     *   site to any address the staff can reach through a member sheet.
     * - **The addresses are the member's own as they are now** (issue
     *   #1543): the Desk address of the latest record and every confirmed
     *   secondary address, one message each. The form carries none, so
     *   there is nothing to tamper with and no way to turn this into a
     *   send-anywhere endpoint.
     * - **It is journaled at `security` level**, like the opening itself,
     *   with identifiers only — a copy of a nominative document leaving the
     *   site is worth the same trace as one being read.
     *
     * @param array<string, string> $params
     */
    public function resendDocument(Request $request, array $params): Response
    {
        [$profile, $error] = $this->loadMember($params);
        if ($error !== null) {
            return $error;
        }
        $path = $this->memberPath($profile->memberYearId);
        if (($guard = $this->guardCsrf($request, $path)) !== null) {
            return $guard;
        }

        $documentId = (int) ($params['document_id'] ?? 0);
        $document = $documentId > 0 ? $this->memberDocumentService->findDocument($documentId) : null;
        if ($document === null || $document->memberId !== $profile->memberId) {
            return $this->notFound();
        }

        // The member's addresses as they are NOW (issue #1543, the rule of
        // #1101 and SECURITY.md §3), as the batch sends them: the Desk
        // address of the latest record, read even when it carries none,
        // and every confirmed secondary address.
        $addresses = $this->memberService->currentAddressesOf($profile->memberId);
        if ($addresses === []) {
            FlashMessage::set(
                'error',
                'Le site ne connaît aucune adresse e-mail pour ce membre. Corrigez-la dans Desk, '
                . 'puis relancez l\'envoi.'
            );

            return $this->redirect($path);
        }

        // One message per address, never one to all of them: the Desk
        // address and a secondary one are often two separated parents.
        $sent = 0;
        $refused = 0;
        $suppression = null;
        foreach ($addresses as $address) {
            try {
                $this->memberDocumentMailer->send(
                    $document->title,
                    $document->fileId,
                    $address,
                    (string) $this->settingService->get('site_name', null, 'Votre unité'),
                    // The member of THIS sheet, whom the document was just
                    // checked to belong to (issue #1096).
                    $profile->firstName . ' ' . $profile->lastName
                );
                $sent++;
            } catch (SuppressedRecipientException $e) {
                // Kept apart from the general case: nothing failed, and
                // « réessayez » cannot work while the suspension holds.
                $suppression ??= $e;
            } catch (\Throwable) {
                // Counted; the exception's text may name the address.
                $refused++;
            }
        }

        if ($sent === 0) {
            // Every address suspended: the exception writes its own sentence,
            // which is why it is user-facing — « réessayez » cannot work.
            FlashMessage::set(
                'error',
                $suppression !== null && $refused === 0
                    ? $suppression->getMessage()
                    : 'L\'envoi a échoué. Vérifiez les adresses du membre, puis réessayez.'
            );

            return $this->redirect($path);
        }

        $this->journalService->log(
            'core',
            'member_document_resent',
            'security',
            'Document privé d\'un membre renvoyé par e-mail',
            [
                'member_document_id' => $document->id,
                'member_id' => $document->memberId,
                'file_id' => $document->fileId,
                // Counts, never addresses (SECURITY.md §11).
                'sent_count' => $sent,
                'unreached_count' => count($addresses) - $sent,
            ],
            AuthSession::getUserAccountId()
        );

        if ($sent < count($addresses)) {
            FlashMessage::set(
                'warning',
                sprintf(
                    'Document renvoyé à %d adresse(s) du membre sur %d : les autres n\'ont pas pu être atteintes.',
                    $sent,
                    count($addresses)
                )
            );
        } else {
            FlashMessage::set('success', 'Document renvoyé par e-mail.');
        }

        return $this->redirect($path);
    }

    private function memberPath(int $memberYearId): string
    {
        return '/admin/members/' . $memberYearId;
    }

    /**
     * The member a POST route acts on, resolved exactly as show() does
     * — including the normalisation onto their most recent annual row, so
     * a note added from a former member's page attaches to the person and
     * not to the year the URL happened to name.
     *
     * @param array<string, string> $params
     * @return array{0: \Core\Member\MemberProfile|null, 1: Response|null}
     */
    private function loadMember(array $params): array
    {
        $memberYearId = (int) ($params['id'] ?? 0);
        if ($memberYearId <= 0) {
            return [null, $this->notFound()];
        }

        $requested = $this->memberYearRepository->findById($memberYearId);
        if ($requested === null) {
            return [null, $this->notFound()];
        }

        $latest = $this->memberYearRepository->findMostRecentForMember((int) $requested['member_id']);

        try {
            return [$this->memberService->getMemberProfile((int) ($latest['id'] ?? $memberYearId)), null];
        } catch (MemberNotFoundException) {
            // @catch-unreachable The id was read two lines up, by findById() or by findMostRecentForMember()
            // (both join members), in this request; getMemberProfile() throws only when findById() then
            // finds nothing, which takes a delete of that row between the two reads.
            return [null, $this->notFound()];
        }
    }

    /**
     * GET /admin/members/export — the current search's results (?q=..., the
     * whole list when it is empty) or
     * an explicit selection of them (?selected[]=...) as a canonical
     * member .xlsx (Core\Member\Export — same generic, mail-merge-reusable
     * format as every member export on the site, ARCHITECTURE.md §8.61).
     * Selected ids are re-validated server-side against the effective
     * scout year — a stale or forged id is silently dropped, never
     * exported.
     *
     * @param array<string, string> $params
     */
    public function export(Request $request, array $params): Response
    {
        $role = Role::fromString(AuthSession::getRole());
        $effective = $this->resolver->getEffectiveYear(ScoutYearSession::getPreviewId(), $role);

        $selectedRaw = $request->getQuery('selected');
        $selectedIds = is_array($selectedRaw)
            ? array_values(array_filter(array_map('intval', $selectedRaw), fn(int $id) => $id > 0))
            : [];

        if ($selectedIds !== []) {
            $memberYearIds = array_values(array_filter(
                array_unique($selectedIds),
                fn(int $id) => $this->searchService->findById($effective->id, $id) !== null
            ));
            $scope = 'selection';
        } else {
            $query = trim((string) $request->getQuery('q', ''));
            $scopeFilter = MemberSearchService::normalizeScope($request->getQuery('scope'));
            // As on the page: an empty `q` is the whole list, no `q` at all
            // is nothing to export.
            $matches = match (true) {
                $request->getQuery('q') === null => [],
                $query === '' => $this->searchService->listYear($effective->id, $scopeFilter),
                default => $this->searchService->search($effective->id, $query, $scopeFilter),
            };
            // The same membership scope the screen is showing — exporting
            // the actives while looking at « Tous » would be a surprise.
            // Never the widened past-year search, though: the canonical
            // member export is one scout year's worth of columns, and a
            // former member has no row in this one.
            $memberYearIds = array_map(
                fn(\Core\Member\Service\MemberSearchResult $r) => $r->memberYearId,
                $matches
            );
            $scope = 'search';
        }

        if ($memberYearIds === []) {
            return new Response('Aucun membre à exporter.', 400);
        }

        $rows = $this->exportRowBuilder->buildForMemberYears($memberYearIds, $effective->id);
        $xlsx = $this->exportService->buildSpreadsheet($rows, $role, 'Membres ' . $effective->label);

        // Counts only — the search query itself can contain a person's
        // name, so it never reaches the journal.
        $this->journalService->log(
            'core',
            'member_search_exported',
            'info',
            'Export des membres depuis la recherche',
            ['scout_year_id' => $effective->id, 'scope' => $scope, 'row_count' => count($rows)],
            AuthSession::getUserAccountId()
        );

        $filename = 'membres-' . preg_replace('/[^0-9A-Za-z_-]/', '_', $effective->label) . '.xlsx';

        return \Core\Http\SpreadsheetResponse::download($xlsx, $filename);
    }
}
