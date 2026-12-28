<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Registration\Controller;

use Core\Config\SettingService;
use Core\Creation\CreationClaim;
use Core\Creation\CreationGuard;
use Core\Creation\CreationOwner;
use Core\Creation\CreationToken;
use Core\Http\Controller\AbstractController;
use Core\Http\Request;
use Core\Journal\JournalService;
use Core\Http\Response;
use Core\Member\MemberService;
use Core\Member\MemberYearService;
use Core\Member\SectionService;
use Core\ScoutYear\ScoutYearResolver;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\HumanCheck\HumanCheckService;
use Modules\Registration\Repository\AgeBracketRepository;
use Modules\Registration\Repository\RegistrationRequest;
use Modules\Registration\Service\ExistingMemberProbeLimiter;
use Modules\Registration\Service\RegistrationException;
use Modules\Registration\Service\RegistrationRequestValidator;
use Modules\Registration\Service\RegistrationService;
use Modules\Registration\Service\RegistrationSubmissionReceipt;
use Modules\Registration\Repository\ReenrollmentRepository;
use Modules\Registration\Service\RecommendationService;
use Modules\Registration\Service\ReenrollmentService;
use Modules\Registration\Service\RegistrationYearCodeSession;
use Modules\Registration\Service\SlotMath;
use Modules\Registration\Service\SlotService;
use Twig\Environment;

class PublicRegistrationController extends AbstractController
{
    /**
     * Core\Security\HumanCheck form key.
     */
    private const HUMAN_CHECK_FORM_KEY = 'registration_form';

    /**
     * Requests one signed-in account may send in an hour (issue #1914): each
     * one filed is stored, sends an acknowledgement to the address typed and
     * alerts the unit. The check runs before the fields are validated, so an
     * attempt a validation error or an existing-member refusal turns back
     * counts too: wide enough for a large family enrolling its children one
     * after the other, with a few corrections each, nowhere near enough to
     * use the form as a mail cannon.
     */
    public const MAX_REQUESTS_PER_ACCOUNT_PER_HOUR = 30;

    public function __construct(
        protected Environment $twig,
        private RegistrationService $registrationService,
        private SlotService $slotService,
        private SectionService $sectionService,
        private AgeBracketRepository $ageBracketRepository,
        private ScoutYearResolver $scoutYearResolver,
        private MemberService $memberService,
        private SettingService $settingService,
        private ?HumanCheckService $humanCheck = null,
        // IT-14's « avec qui » on the public form. Nullable so an
        // installation composed before this existed — and every test that
        // builds this controller for another reason — goes on working with
        // the question simply not stored.
        private ?ReenrollmentService $reenrollmentService = null,
        private ?ReenrollmentRepository $reenrollmentRepository = null,
        // Where a wish that could not be filed is said (#1236). Nullable, as
        // the two above: a controller built without it behaves as it always
        // did, and the loss is then silent.
        private ?JournalService $journalService = null,
        // The cap on « enfant déjà membre » refusals per account and per
        // address (#1575 review). Nullable like the three above; the
        // composition root always passes it, and without it the refusal
        // is RegistrationService's own, uncapped.
        private ?ExistingMemberProbeLimiter $probeLimiter = null,
        private CreationGuard $creations = new CreationGuard()
    ) {
    }

    /**
     * GET /inscriptions
     *
     * @param array<string, string> $params
     */
    public function index(Request $request, array $params): Response
    {
        return $this->render('@registration/public.html.twig', $this->buildPageContext(null, [], null));
    }

    /**
     * POST /inscriptions/code — the closed-form gate: validates an in-year
     * code and, only on success, unlocks the full form for the CURRENT
     * public year for this browser session (Service\
     * RegistrationYearCodeSession) — never globally, and never for the
     * next scout year (that still requires the form to genuinely be
     * open). A wrong code re-renders the same closed state with an error,
     * never the form itself.
     *
     * @param array<string, string> $params
     */
    public function verifyCode(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, '/inscriptions')) !== null) {
            return $guard;
        }

        $code = (string) $request->getBody('year_code', '');
        if (!$this->registrationService->isYearCodeValid($code)) {
            return $this->render(
                '@registration/public.html.twig',
                $this->buildPageContext(null, [], 'Le code saisi n\'est pas valide.')
            )->setStatusCode(422);
        }

        $publicYear = $this->scoutYearResolver->getCurrentPublicYear();
        RegistrationYearCodeSession::unlock((int) $publicYear['id']);

        return $this->render('@registration/public.html.twig', $this->buildPageContext(null, [], null));
    }

    /**
     * POST /inscriptions
     *
     * @param array<string, string> $params
     */
    public function submit(Request $request, array $params): Response
    {
        if (($guard = $this->guardCsrf($request, '/inscriptions')) !== null) {
            return $guard;
        }

        $created = function (int $requestId) use ($request): Response {
            RegistrationSubmissionReceipt::remember(
                (string) $this->extractFields($request)['child_first_name'],
                $requestId
            );

            return $this->redirect('/inscriptions/envoyee');
        };

        // A double tap is one request, one receipt and one alert (#2144).
        // Around every check, not after them: by the time the second send is
        // judged, the first has used up what they look at (the human check,
        // the attempts counted per address). The session's token, signed in
        // or not: the form is open to everybody.
        return $this->creations->once(
            'registration.request',
            CreationOwner::session(),
            $request->getBody(CreationToken::FIELD),
            fn (CreationClaim $claim): Response => $this->fileRequest($request, $claim, $created),
            $created,
            fn (): Response => $this->creationStillRunning('/inscriptions')
        );
    }

    /**
     * @param callable(int): Response $created
     */
    private function fileRequest(Request $request, CreationClaim $claim, callable $created): Response
    {
        $availability = $this->resolveAvailability((string) $request->getBody('year_code', ''));
        if (!$availability['form_available']) {
            return $this->render(
                '@registration/public.html.twig',
                $this->buildPageContext(
                    'Les inscriptions ne sont pas ouvertes pour le moment.',
                    $request->getBodyAll(),
                    null
                )
            )->setStatusCode(422);
        }

        $humanCheckResult = $this->humanCheck?->verify(
            self::HUMAN_CHECK_FORM_KEY,
            AuthSession::isAuthenticated(),
            $request->getBodyAll(),
            (string) $request->getServer('REMOTE_ADDR', ''),
            sessionAccountId: AuthSession::getUserAccountId(),
            accountMaxPerHour: self::MAX_REQUESTS_PER_ACCOUNT_PER_HOUR
        );
        if ($humanCheckResult !== null && !$humanCheckResult->accepted) {
            return $this->render(
                '@registration/public.html.twig',
                $this->buildPageContext(
                    $humanCheckResult->reason === HumanCheckService::ACCOUNT_RATE_LIMITED
                        ? 'Trop de demandes envoyées depuis votre compte cette dernière heure. '
                            . 'Merci de réessayer plus tard.'
                        : 'Une erreur est survenue. Veuillez réessayer.',
                    $request->getBodyAll(),
                    null
                )
            )->setStatusCode(422);
        }

        $fields = $this->extractFields($request);
        $errors = [...$this->validate($fields, $request), ...$this->friendNameViolations($request)];
        if ($errors !== []) {
            return $this->render(
                '@registration/public.html.twig',
                $this->buildPageContext(implode(' ', $errors), $request->getBodyAll(), null)
            )->setStatusCode(422);
        }

        $target = $availability['target'];
        $referenceYear = MemberYearService::referenceYearFromScoutYearLabel((string) $target['label']);
        $brackets = $this->ageBracketRepository->findAllOrdered();
        $slot = SlotMath::slotForBirthDate($brackets, $fields['birth_date'], $referenceYear);

        $desiredSectionId = $this->resolveDesiredSectionId($request, $slot);
        $siblingMemberIds = AuthSession::isAuthenticated() ? $this->extractSiblingIds($request) : [];

        $slotLabel = RecommendationService::requestSlotLabel($brackets, $slot);

        // Issue #1518, #1575 review: « is this child already a member? »,
        // asked under a cap per account and per address. Below the cap a
        // member is refused with the guard's own sentence and the refusal
        // counted; at the cap EVERY submission from that source is refused
        // with one neutral sentence, member or not — otherwise filed-versus-
        // refused would still tell. RegistrationService::submit() asks the
        // guard again: it is the rule for every caller, this is the cap.
        $refusal = $this->probeLimiter?->check(
            AuthSession::isAuthenticated() ? AuthSession::getUserAccountId() : null,
            (string) $request->getServer('REMOTE_ADDR', ''),
            (int) $target['id'],
            $fields['child_last_name'],
            $fields['child_first_name'],
            $fields['birth_date']
        );
        if ($refusal !== null) {
            return $this->render(
                '@registration/public.html.twig',
                $this->buildPageContext($refusal, $request->getBodyAll(), null)
            )->setStatusCode(422);
        }

        try {
            $requestId = $this->registrationService->submit(
                (int) $target['id'],
                (string) $target['label'],
                $fields,
                $desiredSectionId,
                $siblingMemberIds,
                $slotLabel,
                AuthSession::isAuthenticated(),
                $claim->created(...)
            );
        } catch (RegistrationException $e) {
            // A refusal of the service's own — the child is already a
            // member (issue #1518), or the guard behind validate() above.
            // Thrown before anything was written or sent, so the family
            // keeps what they typed and reads the sentence the service
            // wrote (RegistrationException is user-facing).
            return $this->render(
                '@registration/public.html.twig',
                $this->buildPageContext($e->getMessage(), $request->getBodyAll(), null)
            )->setStatusCode(422);
        }

        // POST-redirect-GET. Rendering the confirmation as this POST's own
        // response leaves the browser sitting on a POST: an F5, a
        // « Recharger » after a dropped connection, or back-then-forward
        // re-submits the whole form — the family sees their browser's
        // "Confirmer le renvoi du formulaire ?", and the unit gets a
        // second inscription for the same child that looks exactly like a
        // real one.
        // IT-14 — the « avec qui » names, stored the same way and under
        // the same cap as the reenrollment form's, and resolved by the
        // same matcher so « Léo » means the same thing on both forms.
        // Written after the request exists, and never allowed to sink a
        // submission: a family whose inscription went through must not be
        // told it failed because a wish could not be filed.
        // Resolved against the CURRENT public year: a family names a child
        // who is a member NOW, not one who will exist in a year nobody has
        // imported yet.
        $this->storeFriendWishes(
            $request,
            $requestId,
            (int) $this->scoutYearResolver->getCurrentPublicYear()['id'],
            // IT-17 — the branch the birth date puts this child in, which
            // is the population a typed name is looked for among.
            $slot !== null ? (int) $slot['age_branch_id'] : null,
            (int) $target['id']
        );

        return $created($requestId);
    }

    /**
     * GET /inscriptions/envoyee — the confirmation, after the redirect.
     *
     * Reads the receipt rather than consuming it: reloading a confirmation
     * page must confirm again, which is the whole reason this route
     * exists. Without one — a bookmark, a shared link, a tab reopened
     * tomorrow — there is nothing to confirm, and the honest answer is the
     * registration page rather than a « Merci ! » for a request that may
     * belong to somebody else's browser.
     *
     * @param array<string, string> $params
     */
    public function submitted(Request $request, array $params): Response
    {
        $receipt = RegistrationSubmissionReceipt::read();
        if ($receipt === null) {
            return $this->redirect('/inscriptions');
        }

        return $this->render('@registration/submitted.html.twig', [
            'child_first_name' => $receipt['child_first_name'],
            'request_id' => $receipt['request_id'],
        ]);
    }

    /**
     * Whether the form is actually reachable right now, and which scout
     * year a submission would target — the one question both submit() and
     * buildPageContext() need answered the same way, so it isn't computed
     * twice with a risk of drifting apart.
     *
     * Genuinely open (`registration_form_open`) always wins and targets
     * the *next* year, with the optional inline in-year code (still
     * collapsed behind its own toggle in that case) able to redirect a
     * single submission to the current year instead — the pre-existing
     * behavior. A *closed* form is reachable only via Service\
     * RegistrationYearCodeSession's per-session unlock, which — because
     * it only exists at all once a code for the CURRENT public year was
     * verified — always targets that current year, never the next one.
     *
     * @return array{
     *     form_open: bool,
     *     session_unlocked: bool,
     *     form_available: bool,
     *     target: array{id: int, label: string, start_date: string, end_date: string, used_code: bool}
     * }
     */
    private function resolveAvailability(?string $submittedCode): array
    {
        $publicYear = $this->scoutYearResolver->getCurrentPublicYear();
        $formOpen = $this->registrationService->isFormOpen();
        $sessionUnlocked = RegistrationYearCodeSession::isUnlockedFor((int) $publicYear['id']);

        $target = ($sessionUnlocked && !$formOpen)
            ? $publicYear + ['used_code' => true]
            : $this->registrationService->resolveTargetYear($submittedCode);

        return [
            'form_open' => $formOpen,
            'session_unlocked' => $sessionUnlocked,
            'form_available' => $formOpen || $sessionUnlocked,
            'target' => $target,
        ];
    }

    /**
     * @param array<string, mixed> $stickyValues values to redisplay in
     *   the form after a rejected submission (module spec: never lose the
     *   parent's entered data on an anti-robot rejection or validation error)
     * @param string|null $codeError set only when the closed-form code
     *   entry itself was just rejected (Controller::verifyCode())
     * @return array<string, mixed>
     */
    private function buildPageContext(?string $submitError, array $stickyValues, ?string $codeError): array
    {
        $publicYear = $this->scoutYearResolver->getCurrentPublicYear();
        $availability = $this->resolveAvailability(null);
        $target = $availability['target'];
        $targetLabel = (string) $target['label'];

        // The one reading of the switch (SlotService::waitlistEnabled()),
        // shared with the chief's page and the recommendation: two
        // different defaults for one switch would let them disagree about
        // whether waitlists are being managed at all.
        $waitlistEnabled = $this->slotService->waitlistEnabled();

        $sections = $this->sectionService->getAllWithBranches();

        // IT-14 — the « avec qui » question is asked only where there is a
        // real choice: a branch with one visible, active section places
        // every child of that age in the same place, and asking who they
        // would like to be with would be asking a question with one
        // answer. Keyed by branch LABEL because that is what the browser
        // has once the birth date is typed (Service\SlotService::
        // birthYearSlotsForPublic() names the branch, it does not id it).
        $sectionsPerBranchLabel = [];
        foreach ($sections as $section) {
            $label = (string) $section['branch_name'];
            $sectionsPerBranchLabel[$label] = ($sectionsPerBranchLabel[$label] ?? 0) + 1;
        }
        $friendWishBranchLabels = array_keys(array_filter(
            $sectionsPerBranchLabel,
            static fn (int $count): bool => $count > 1
        ));

        // Computed once and handed to both the birth-year grid and the
        // birth-date preview: the projection behind the levels is the
        // expensive part of this page, which anybody can open.
        $publicLevels = $waitlistEnabled
            ? $this->slotService->publicLevelsByBirthYear((int) $target['id'], $targetLabel, (int) $publicYear['id'])
            : [];

        $identified = AuthSession::isAuthenticated();
        $siblingCandidates = [];
        if ($identified) {
            $email = AuthSession::getEmail();
            if ($email !== null) {
                foreach ($this->memberService->getLinkedMembers($email, (int) $publicYear['id']) as $member) {
                    $siblingCandidates[] = [
                        'member_id' => $member->memberId,
                        'name' => trim($member->firstName . ' ' . $member->lastName),
                    ];
                }
            }
        }

        return [
            'parcours_image_file_id' => (int) $this->settingService->get(
                'registration_parcours_image_file_id',
                'registration',
                '0'
            ),
            'target_year_label' => $targetLabel,
            'birth_years_by_branch' => $this->slotService->birthYearsByBranch($targetLabel),
            'waitlist_enabled' => $waitlistEnabled,
            'public_levels' => $publicLevels,
            'birth_year_slots' => $this->slotService->birthYearSlotsForPublic($targetLabel, $publicLevels),
            'friend_wish_branch_labels' => $friendWishBranchLabels,
            'friend_wish_limit' => $this->friendWishLimit(),
            'form_open' => $availability['form_open'],
            'session_unlocked' => $availability['session_unlocked'],
            'form_available' => $availability['form_available'],
            'sections' => $sections,
            'is_identified' => $identified,
            'sibling_candidates' => $siblingCandidates,
            'csrf_token' => CsrfGuard::generateToken(),
            'human_check' => $this->humanCheck !== null && !$identified
                ? $this->humanCheck->generateChallenge(self::HUMAN_CHECK_FORM_KEY)
                : null,
            'submit_error' => $submitError,
            'code_error' => $codeError,
            'sticky' => $stickyValues,
        ];
    }

    /**
     * @return array{
     *   parent_name: string, child_last_name: string, child_first_name: string,
     *   gender: string, birth_date: string, street: string, number: string,
     *   postal_code: string, city: string, email: string, phone1: string,
     *   phone2: ?string, remarks: ?string,
     *   previous_unit_answer: ?string, previous_unit_name: ?string
     * }
     */
    private function extractFields(Request $request): array
    {
        $phone2 = trim((string) $request->getBody('phone2', ''));
        $remarks = trim((string) $request->getBody('remarks', ''));
        // Issue #331. The answer is validated below against the two values
        // the column accepts; anything else is « not answered », which is
        // what validate() then refuses rather than silently storing.
        $previousUnitAnswer = trim((string) $request->getBody('previous_unit_answer', ''));
        $previousUnitName = trim((string) $request->getBody('previous_unit_name', ''));

        return [
            'parent_name' => trim((string) $request->getBody('parent_name', '')),
            'child_last_name' => trim((string) $request->getBody('child_last_name', '')),
            'child_first_name' => trim((string) $request->getBody('child_first_name', '')),
            'gender' => trim((string) $request->getBody('gender', '')),
            'birth_date' => trim((string) $request->getBody('birth_date', '')),
            'street' => trim((string) $request->getBody('street', '')),
            'number' => trim((string) $request->getBody('number', '')),
            'postal_code' => trim((string) $request->getBody('postal_code', '')),
            'city' => trim((string) $request->getBody('city', '')),
            'email' => trim((string) $request->getBody('email', '')),
            'phone1' => trim((string) $request->getBody('phone1', '')),
            'phone2' => $phone2 !== '' ? $phone2 : null,
            'remarks' => $remarks !== '' ? $remarks : null,
            'previous_unit_answer' => $previousUnitAnswer !== '' ? $previousUnitAnswer : null,
            // Dropped when the answer is « non »: a name typed, then
            // corrected back to « non », must not survive as a claim the
            // family did not make. The Repository refuses it a second time
            // for a caller that never came through this form.
            'previous_unit_name' => $previousUnitAnswer === RegistrationRequest::PREVIOUS_UNIT_YES
                && $previousUnitName !== ''
                    ? $previousUnitName
                    : null,
        ];
    }

    /**
     * The rules are the module's (Service\RegistrationRequestValidator),
     * shared with the import of an old site's requests; the sentences are
     * this form's own, and so are its two extra questions — the privacy
     * policy acknowledged here, and an answer about a previous unit, which
     * this form always asks.
     *
     * @param array<string, ?string> $fields
     * @return array<string>
     */
    private function validate(array $fields, Request $request): array
    {
        return RegistrationRequestValidator::formMessages((new RegistrationRequestValidator())->violations(
            $fields,
            $request->getBody('policy_acknowledged') !== null,
            true
        ));
    }

    /**
     * A friend's name longer than the server keeps (issue #1544), said with
     * the form's other refusals: this form is anonymous, and its browser
     * `maxlength` is no boundary.
     *
     * @return list<string>
     */
    private function friendNameViolations(Request $request): array
    {
        $submitted = $request->getBody('friend_names', []);
        if (!is_array($submitted)) {
            return [];
        }
        $names = [];
        foreach ($submitted as $name) {
            if (is_scalar($name)) {
                $names[] = (string) $name;
            }
        }

        return ReenrollmentService::lengthViolations(null, $names);
    }

    /**
     * Never trusts the submitted section id blindly — it must belong to
     * the branch the birth date actually falls into, or "no preference"
     * (null) is used instead.
     *
     * @param array{age_branch_id: int, year_in_branch: int}|null $slot
     */
    private function resolveDesiredSectionId(Request $request, ?array $slot): ?int
    {
        $submitted = (int) $request->getBody('desired_section_id', '0');
        if ($submitted <= 0 || $slot === null) {
            return null;
        }

        foreach ($this->sectionService->getAllWithBranches() as $section) {
            if ($section['id'] === $submitted && $section['age_branch_id'] === $slot['age_branch_id']) {
                return $submitted;
            }
        }

        return null;
    }

    /**
     * The « avec qui » cap, read exactly as Service\ReenrollmentService
     * reads it — same setting, same fallback. Two readings of one number
     * that could disagree would let the public form offer four fields and
     * the server keep three.
     */
    private function friendWishLimit(): int
    {
        $raw = $this->settingService->get(ReenrollmentService::SETTING_FRIEND_WISH_LIMIT, 'registration');

        return max(0, is_numeric($raw) ? (int) $raw : 3);
    }

    /**
     * The « avec qui » entries of a public submission.
     *
     * Best-effort by construction: the inscription itself is already
     * recorded by the time this runs, and a family whose request went
     * through must not be told it failed because a wish could not be
     * filed. The failure is not shown to the family and the request stands,
     * but it is journaled as a warning (#1236).
     */
    private function storeFriendWishes(
        Request $request,
        int $requestId,
        int $currentScoutYearId,
        ?int $arrivalBranchId,
        int $targetScoutYearId
    ): void {
        $submitted = $request->getBody('friend_names', []);
        if (!is_array($submitted) || $submitted === []) {
            return;
        }

        $names = [];
        foreach ($submitted as $name) {
            if (is_scalar($name) && trim((string) $name) !== '') {
                $names[] = (string) $name;
            }
        }
        if ($names === []) {
            return;
        }

        // The cap is the server's, applied here exactly as
        // Service\ReenrollmentService applies it to the other form: a
        // browser that posted more fields than the setting allows has the
        // extra ones dropped, never refused.
        $names = array_slice($names, 0, $this->friendWishLimit());

        if ($this->reenrollmentService === null || $this->reenrollmentRepository === null) {
            return;
        }

        try {
            $this->reenrollmentRepository->saveRequestWishes(
                $requestId,
                $this->reenrollmentService->resolveNames(
                    $names,
                    $currentScoutYearId,
                    $arrivalBranchId,
                    $targetScoutYearId
                )
            );
        } catch (\Throwable) {
            // The request stands (see the docblock), but the loss is said:
            // the staff can ask the family what they wanted (#1236). The
            // request only — the names are a child's friends, and the
            // database's own message can quote them.
            $this->journalService?->log(
                'registration',
                'registration_friend_wishes_failed',
                'warning',
                'Les souhaits « avec qui » d\'une demande n\'ont pas pu être enregistrés',
                ['request_id' => $requestId]
            );
        }
    }

    /**
     * The declared siblings, restricted to members the submitting session is
     * ACTUALLY linked to — the very same list buildPageContext() offered as
     * checkboxes (Core\Member\MemberService::getLinkedMembers() against the
     * session's own email), never the raw submitted ids.
     *
     * Without this the ids went straight into registration_request_siblings:
     * an id that doesn't exist violated fk_rrs_member and surfaced as a 500
     * *after* the request row had already been inserted, and a real id
     * belonging to someone else let an identified visitor attach any member
     * of the unit as a "sibling" — a fabricated parental declaration that
     * then showed up, name and section included, on the Passage page and on
     * the staff fiche.
     *
     * An unauthorized id is dropped silently rather than failing the whole
     * submission: it can only come from a forged or stale POST, and losing a
     * parent's entire form over it would be worse than ignoring the link.
     *
     * @return array<int>
     */
    private function extractSiblingIds(Request $request): array
    {
        $raw = $request->getBody('sibling_member_ids', []);
        if (!is_array($raw)) {
            return [];
        }

        $submitted = array_values(array_filter(array_map('intval', $raw), static fn(int $id) => $id > 0));
        if ($submitted === []) {
            return [];
        }

        $email = AuthSession::getEmail();
        if ($email === null) {
            return [];
        }

        $publicYear = $this->scoutYearResolver->getCurrentPublicYear();
        $allowed = [];
        foreach ($this->memberService->getLinkedMembers($email, (int) $publicYear['id']) as $member) {
            $allowed[] = $member->memberId;
        }

        return array_values(array_intersect($submitted, $allowed));
    }
}
