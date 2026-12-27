<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Member;

use Core\Badge\Badge;
use Core\Badge\MemberBadgeRepository;
use Core\Config\ScoutYearService;
use Core\Mail\Feedback\Bounce\BounceState;
use Core\Module\FormationPathProvider;
use Core\Module\FormationPathView;
use Core\Module\MemberCampStayProvider;
use Core\Module\MemberCampStayView;
use Core\Module\MemberDiscussionGroupProvider;
use Core\Module\MemberDiscussionGroupView;
use Core\Module\HookRegistry;
use Core\Module\MemberPaymentProvider;
use Core\Module\MemberPaymentView;
use Core\Module\MemberRegistrationOriginProvider;
use Core\Module\MemberRegistrationOriginView;
use Core\Module\MemberSettledPaymentView;
use Core\Photo\MemberPhotoService;
use Core\Privacy\Policy\PolicyAcknowledgementRepository;

/**
 * Every data need of the admin member page (`/admin/members/{id}`,
 * core/View/templates/admin/members/show.html.twig) — the consolidated
 * view of what the site knows about one person, for the Staff d'Unité.
 *
 * **A sibling of Core\Member\MemberPageService, deliberately not an
 * extension of it.** That service builds "Espace membres", whose whole
 * shape is decided by two questions this page does not ask: is the
 * viewer the member themselves, and is the viewer a chief. Half of its
 * blocks are self-only with no staff bypass — private documents, the
 * formation path, the email management UI — and inheriting it would
 * import those assumptions into a page whose every reader is a chef
 * d'unité and none of whom is the member. The two consume the same
 * module interfaces (ARCHITECTURE.md §7.5), never each other.
 *
 * The nullable-dependency pattern is the one §8.22 established: a block
 * whose provider is absent is simply not built, never an error and never
 * an empty card. Three of them come from modules: what is still owed and
 * what is already closed (Core\Module\MemberPaymentProvider, finance),
 * and which registration request the person came from
 * (Core\Module\MemberRegistrationOriginProvider, registration).
 *
 * **Closed payments are asked for, never mixed in.** They are history,
 * not a task: putting them next to the open demands would drown the one
 * or two lines that actually call for an action. So the template folds
 * them away, and this service caps them — the complete payment history
 * belongs to the finance module, which is built to page through it.
 *
 * **Having no open demand and no registration request is the ordinary
 * case**, not an anomaly. Neither block is drawn at all rather than
 * drawn empty with « aucune donnée ».
 *
 * **The « parcours » blocks** come from three more: the training path
 * (`FormationPathProvider`, leadership), the stays the member's sections
 * went on (`MemberCampStayProvider`, camps) and the discussion groups
 * they belong to (`MemberDiscussionGroupProvider`, groups).
 *
 * The training path is the one block here the member's OWN page shows
 * only to themselves, and showing it to the Staff d'Unité is a deliberate
 * decision rather than an oversight: `FormationPathProvider`'s docblock
 * already says the answer for the unit belongs on that module's own
 * role-gated pages, and `/admin/leadership/training` carries the same
 * `admin` floor as this page. Nothing is revealed here that a reader
 * could not already open one menu away, and the interface's docblock is
 * updated in the same change so the two do not disagree.
 *
 * **A member's private documents ARE listed here, and that reverses what
 * this docblock used to say.** `files.owner_member_id` used to carry an
 * explicit guarantee — no chief or admin bypass, a file scoped to its
 * owner unreachable to staff who are not that member — and this page was
 * the place that guarantee was kept. It was withdrawn deliberately
 * (ARCHITECTURE.md §8.3, SECURITY.md §6, both rewritten in the same
 * change rather than left to contradict the code): a chef d'unité
 * fielding « nous n'avons rien reçu » about a tax certificate has to be
 * able to open the document and send it again, and a mechanism that
 * forbids it turns every such question into a fresh deposit. Two bounds
 * survive — the bypass stops at `admin`, never `chief`, so an animateur
 * de section reads none of this; and every opening is journaled at
 * `security` level with identifiers only.
 *
 * The list is **not** year-scoped, unlike the member's own page: the
 * question being answered is almost always about a past season.
 *
 * **One thing this page must still never show**, and the reason is worth
 * keeping next to the code:
 *
 * - **A writable secondary-email control.** Those addresses are strict
 *   self-service (§8.27): the member alone manages them, with no chief
 *   or admin bypass. Showing them is defensible — a chef d'unité
 *   fielding "she isn't getting our mails" needs to see which addresses
 *   exist. Making them editable is not, so this service exposes them as
 *   a read-only list and offers no mutation path at all.
 */
class AdminMemberPageService
{
    /**
     * A member accumulates one section period per year, sometimes two —
     * ten years in the unit is a short list, and the page shows it whole
     * rather than paginating a dozen rows.
     */
    private const SECTION_HISTORY_LIMIT = 40;

    public function __construct(
        private MemberBadgeRepository $memberBadgeRepository,
        private MemberPhotoService $memberPhotoService,
        private SectionMembershipRepository $sectionMembershipRepository,
        private SectionService $sectionService,
        private ScoutYearService $scoutYearService,
        private MemberEmailRepository $memberEmailRepository,
        private MemberDocumentService $memberDocumentService,
        /**
         * The five optional module blocks of this page (payments, the
         * registration-origin line, the three parcours) resolve through
         * the hook registry at use time (ARCHITECTURE.md §7.4).
         */
        private ?HookRegistry $hooks = null,
        /**
         * Which of the addresses this page shows the site has stopped
         * writing to after repeated bounces (issue #1497). Null means the
         * page says nothing about it — which is also what a site whose
         * mailbox never reports a bounce would truthfully say.
         */
        private ?MemberEmailService $memberEmailService = null,
        /**
         * The « Protection des données » card (chantier RGPD, IT-06): the
         * last time one of the member's addresses took note of the privacy
         * policy, and which version. Null, the card is not shown.
         */
        private ?PolicyAcknowledgementRepository $policyAcknowledgements = null
    ) {
    }

    /**
     * @return array{
     *   photo_file_id: ?int,
     *   badges: Badge[],
     *   functions: array<int, array{label: string, section: ?string, is_main: bool}>,
     *   section_history: array<int, array{scout_year_label: string, section_name: string, is_current: bool}>,
     *   desk_email_suspension: ?MemberEmailBounceNotice,
     *   member_emails: array<int, array{address: string, status: string, suspension: ?MemberEmailBounceNotice}>,
     *   open_payments: list<MemberPaymentView>,
     *   settled_payments: list<MemberSettledPaymentView>,
     *   settled_payments_capped: bool,
     *   registration_origin: ?MemberRegistrationOriginView,
     *   formation_path: ?FormationPathView,
     *   camp_stays: list<MemberCampStayView>,
     *   camp_stays_capped: bool,
     *   discussion_groups: list<MemberDiscussionGroupView>,
     *   policy_acknowledgement: array{
     *     shown: bool,
     *     latest: array{version: string, acknowledged_at: \DateTimeImmutable, address: string}|null
     *   }
     * }
     */
    public function buildPageData(MemberProfile $profile, int $scoutYearId): array
    {
        // Both keyed on the PERSISTENT member id: a debt does not expire
        // when the scout year turns, and a registration request produced
        // a person rather than one year's row.
        $settled = $this->hooks?->getOptional(
            MemberPaymentProvider::class
        )?->getSettledPayments($profile->memberId) ?? [];
        $campStays = $this->hooks?->getOptional(MemberCampStayProvider::class)?->getCampStays($profile->memberId) ?? [];

        return [
            'photo_file_id' => $this->memberPhotoService->resolveFileId($profile->memberId, $scoutYearId),
            'badges' => $this->memberBadgeRepository->getActiveBadgesForMemberYear($profile->memberYearId),
            'functions' => $this->buildFunctions($profile),
            'section_history' => $this->buildSectionHistory($profile->memberId, $scoutYearId),
            'desk_email_suspension' => $this->deskEmailSuspension($profile),
            'desk_email_inactive' => $this->isDeskEmailInactive($profile),
            'member_emails' => $this->buildReadOnlyEmails($profile),
            'member_documents' => $this->buildDocuments($profile->memberId),
            'open_payments' =>
                $this->hooks?->getOptional(MemberPaymentProvider::class)?->getOutstandingPayments($profile->memberId)
                    ?? [],
            'settled_payments' => $settled,
            // Said on screen rather than left to be inferred: a member of
            // ten years has more closed rows than this page shows, and a
            // silently truncated list reads as a complete one.
            'settled_payments_capped' => count($settled) >= MemberPaymentProvider::SETTLED_LIMIT,
            'registration_origin' =>
                $this->hooks?->getOptional(
                    MemberRegistrationOriginProvider::class
                )?->getRegistrationOrigin($profile->memberId),
            // Scoped to the year the page is showing, unlike everything
            // else here: a training path is a statement about where
            // somebody stood in a given season, not a fact that
            // accumulates.
            'formation_path' => $this->hooks?->getOptional(FormationPathProvider::class)?->getFormationPath(
                $profile->memberId,
                $scoutYearId
            ),
            'camp_stays' => $campStays,
            'camp_stays_capped' => count($campStays) >= MemberCampStayProvider::LIMIT,
            'discussion_groups' =>
                $this->hooks?->getOptional(
                    MemberDiscussionGroupProvider::class
                )?->getDiscussionGroups($profile->memberId) ?? [],
            'policy_acknowledgement' => [
                'shown' => $this->policyAcknowledgements !== null,
                'latest' => $this->latestPolicyAcknowledgement($profile),
            ],
        ];
    }

    /**
     * The latest acknowledgement of the privacy policy by one of the
     * member's addresses: the Desk address of the year shown, and the
     * secondary addresses the member confirmed — never an unconfirmed one,
     * which may name somebody else's mailbox. One line, the latest: the
     * roadmap rules out a state « à jour / en retard » (IT-06, « Décidé »).
     *
     * @return array{version: string, acknowledged_at: \DateTimeImmutable, address: string}|null
     */
    private function latestPolicyAcknowledgement(MemberProfile $profile): ?array
    {
        if ($this->policyAcknowledgements === null) {
            return null;
        }

        $addresses = [];
        if ($profile->email !== null && trim($profile->email) !== '') {
            $addresses[] = $profile->email;
        }
        foreach ($this->memberEmailRepository->findByMember($profile->memberId) as $memberEmail) {
            if ($memberEmail->status === MemberEmail::STATUS_VALID) {
                $addresses[] = $memberEmail->email;
            }
        }

        $latest = null;
        $byAddress = $this->policyAcknowledgements->latestForAddresses(array_values(array_unique($addresses)));
        foreach ($byAddress as $address => $row) {
            if ($latest === null || $row['acknowledged_at'] > $latest['acknowledged_at']) {
                $latest = [...$row, 'address' => $address];
            }
        }

        return $latest;
    }

    /**
     * The member's private documents, newest first, each paired with the
     * scout year it belongs to.
     *
     * The year is resolved here rather than in the template because the
     * template has no way to ask, and because a document whose year no
     * longer resolves must still be listed — it is the document that
     * matters, and dropping the row would hide exactly the old certificate
     * somebody is looking for.
     *
     * @return array<int, array{document: MemberDocument, year_label: string}>
     */
    private function buildDocuments(int $memberId): array
    {
        $documents = [];
        foreach ($this->memberDocumentService->listForMemberAllYears($memberId) as $document) {
            $documents[] = [
                'document' => $document,
                'year_label' => (string) ($this->scoutYearService->findById($document->scoutYearId)['label'] ?? ''),
            ];
        }

        return $documents;
    }

    /**
     * The year's functions, main one first — the same order
     * MemberProfile itself carries, kept rather than re-sorted so the
     * page and the Desk data agree on which one is "the" function.
     *
     * @return array<int, array{label: string, section: ?string, is_main: bool}>
     */
    private function buildFunctions(MemberProfile $profile): array
    {
        $functions = [];
        foreach ($profile->functions as $function) {
            $functions[] = [
                'label' => $function->functionLabel,
                'section' => $function->sectionName ?? $function->sectionCode,
                'is_main' => $function->isMainFunction,
            ];
        }

        return $functions;
    }

    /**
     * Where this person has been in the unit, most recent first.
     *
     * Read from `member_section_periods`, which is keyed on
     * `members.id` — the persistent identity — so the history survives
     * every scout year the member has lived through, which is the whole
     * point of showing it. A section or a year that no longer resolves
     * is skipped rather than rendered as a blank row.
     *
     * @return array<int, array{scout_year_label: string, section_name: string, is_current: bool}>
     */
    private function buildSectionHistory(int $memberId, int $currentScoutYearId): array
    {
        $history = [];
        $seen = [];
        foreach ($this->sectionMembershipRepository->findAllForMember($memberId) as $period) {
            $key = $period->scoutYearId . ':' . $period->sectionId;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $section = $this->sectionService->getSection($period->sectionId);
            $scoutYear = $this->scoutYearService->findById($period->scoutYearId);
            if ($section === null || $scoutYear === null) {
                continue;
            }

            $history[] = [
                'scout_year_label' => (string) $scoutYear['label'],
                'section_name' => (string) ($section['name'] ?? $section['desk_code']),
                'is_current' => $period->scoutYearId === $currentScoutYearId,
            ];

            if (count($history) >= self::SECTION_HISTORY_LIMIT) {
                break;
            }
        }

        return $history;
    }

    /**
     * The member's secondary addresses, as data only.
     *
     * Read-only here on purpose (§8.27 — see this class's own docblock):
     * the returned rows carry an address and a state, and nothing this
     * page could act on. There is no add, no delete and no reactivate,
     * because there is no server-side endpoint that would honour them
     * for anyone but the member.
     *
     * Each row also says whether the site has suspended the address after
     * repeated bounces — a fact about the mailbox, read through
     * {@see MemberEmailService::bounceFor()} so an unconfirmed row naming
     * somebody else's address reports nothing, exactly as on the member's
     * own page.
     *
     * @return array<int, array{address: string, status: string, suspension: ?MemberEmailBounceNotice}>
     */
    private function buildReadOnlyEmails(MemberProfile $profile): array
    {
        $rows = [];
        foreach ($this->memberEmailRepository->findByMember($profile->memberId) as $memberEmail) {
            // Manual rows only. The Desk address has its own line in the
            // Desk half of the page — listing it again under « Adresses
            // secondaires » would say the member added an address they
            // never touched.
            // Nor a `manual` row at that same address: it is the Desk line
            // (issue #2143).
            if ($memberEmail->source !== MemberEmail::SOURCE_MANUAL
                || MemberService::isSameDeskAddress($memberEmail->email, $profile->email)
            ) {
                continue;
            }
            $state = $this->memberEmailService?->bounceFor($memberEmail);
            $rows[] = [
                'address' => $memberEmail->email,
                'status' => $memberEmail->status,
                'suspension' => $this->suspensionOf($state),
            ];
        }

        return $rows;
    }

    /**
     * Whether the member deactivated their Desk address. The row saying so
     * may be a `manual` one, which the secondary list leaves out (issue
     * #2143): the Desk line is then the only place to say it.
     */
    private function isDeskEmailInactive(MemberProfile $profile): bool
    {
        if ($profile->email === null || $profile->email === '') {
            return false;
        }

        return $this->memberEmailRepository->findByMemberAndEmail($profile->memberId, $profile->email)
            ?->isInactive() ?? false;
    }

    /**
     * The Desk address's suspension, if any — the line the page prints in
     * its Desk half. The page always shows the member's latest year, so
     * this is the address the site writes to today.
     */
    private function deskEmailSuspension(MemberProfile $profile): ?MemberEmailBounceNotice
    {
        if ($profile->email === null) {
            return null;
        }

        return $this->suspensionOf(
            $this->memberEmailService?->bounceForDeskAddress($profile->memberId, $profile->email)
        );
    }

    /**
     * Only a SUSPENSION is said here (issue #1497). A single failure that
     * blocked nothing is the member's to hear about, on their own page;
     * on this one it would read as a problem the site does not have, and
     * an address reactivated since has no state left and says nothing.
     */
    private function suspensionOf(?BounceState $state): ?MemberEmailBounceNotice
    {
        if ($state === null || !$state->isBlocked()) {
            return null;
        }

        return MemberEmailBounceNotice::fromState($state);
    }
}
