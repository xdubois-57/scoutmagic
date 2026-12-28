<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Registration\Service;

use Core\Config\ScoutYearService;
use Core\Config\SettingService;
use Core\Journal\JournalService;
use Core\Mail\MailException;
use Core\Mail\MailService;
use Core\Mail\Template\EmailTemplateRenderer;
use Core\Mail\Template\MissingRequiredVariableException;
use Core\ScoutYear\ScoutYearResolver;
use Modules\Registration\Repository\RegistrationRequest;
use Modules\Registration\Repository\RegistrationRequestRepository;
use Modules\Registration\Repository\RegistrationYearCodeRepository;

/**
 * Orchestrates a form submission end to end: resolves the target scout
 * year (next year, or the current one when a valid in-year code was
 * supplied), persists the request (encryption confined to Repository\
 * RegistrationRequestRepository), and sends both notification emails.
 *
 * Refuses one blind-index match, and only one: a child who is already an
 * active member of the unit (Service\ExistingMemberGuard, issue #1518) —
 * before anything is written or sent. Two requests for the same child are
 * still never refused (the staff-facing « doublon possible » signal is
 * there for them). Never logs anything but the request's own id
 * (SECURITY.md §11 / the module's own "no personal data in the journal"
 * rule).
 */
class RegistrationService
{
    /** The two submission e-mails, as module.json declares them to the core registry (issue #905). */
    public const RECEIPT_TEMPLATE = 'registration.request_receipt';

    /** What an anonymous submission's receipt says instead of the child's first name (sendReceiptEmail()). */
    public const ANONYMOUS_CHILD_FIRST_NAME = 'votre enfant';
    public const UNIT_ALERT_TEMPLATE = 'registration.request_unit_alert';

    public function __construct(
        private RegistrationRequestRepository $requestRepository,
        private ExistingMemberGuard $existingMemberGuard,
        private RegistrationYearCodeRepository $yearCodeRepository,
        private ScoutYearResolver $scoutYearResolver,
        private ScoutYearService $scoutYearService,
        private SettingService $settingService,
        private MailService $mailService,
        private EmailTemplateRenderer $renderer,
        private JournalService $journalService,
        private string $baseUrl,
        private string $siteName,
        // The unit in copy of the receipt (chantier #843, D9). Null is no
        // copy — a caller that builds this service without it.
        private ?FamilyEmailCopyService $familyEmailCopy = null
    ) {
    }

    /**
     * @return array{id: int, label: string, start_date: string, end_date: string, used_code: bool}
     */
    public function resolveTargetYear(?string $submittedCode): array
    {
        $publicYear = $this->scoutYearResolver->getCurrentPublicYear();

        if ($this->isYearCodeValid($submittedCode)) {
            return $publicYear + ['used_code' => true];
        }

        $nextLabel = ScoutYearService::nextLabel($publicYear['label']);
        $nextYearId = $this->scoutYearService->ensureYear($nextLabel);
        $nextYear = $this->scoutYearService->findById($nextYearId);

        return ($nextYear ?? $publicYear) + ['used_code' => false];
    }

    public function isFormOpen(): bool
    {
        $manuallyOpen = (bool) $this->settingService->get('registration_form_open', 'registration', '0');

        return $manuallyOpen;
    }

    /**
     * Whether a submitted code is a currently-active in-year code for the
     * current public year — an in-year code is its own, independent
     * open/close mechanism, "ce n'est pas une barrière de sécurité", §8.35
     * — a family a chief has given a code to must still be able to
     * register while the general form is shut for the next scout year.
     * `Controller\PublicRegistrationController::verifyCode()` is the only
     * gate that decides whether a *closed* form becomes reachable at all
     * (via `Service\RegistrationYearCodeSession`, scoped to that visitor's
     * session, never globally) — this method just answers "is this code
     * real", nothing about who may use it or for how long.
     */
    public function isYearCodeValid(?string $submittedCode): bool
    {
        if ($submittedCode === null || $submittedCode === '') {
            return false;
        }

        $publicYear = $this->scoutYearResolver->getCurrentPublicYear();

        return $this->yearCodeRepository->isValidActiveCode((int) $publicYear['id'], $submittedCode);
    }

    /**
     * @param array{
     *   parent_name: string, child_last_name: string, child_first_name: string,
     *   gender: string, birth_date: string, street: string, number: string,
     *   postal_code: string, city: string, email: string, phone1: string,
     *   phone2: ?string, remarks: ?string,
     *   previous_unit_answer?: ?string, previous_unit_name?: ?string
     * } $fields
     * @param array<int> $siblingMemberIds
     * @param bool $fromSignedInAccount whether the form was sent from a
     *        signed-in session — the receipt then names the child
     *        (sendReceiptEmail()); false, the anonymous wording, unless the
     *        caller knows otherwise
     * @throws RegistrationException when the answer about a previous unit
     *         says « oui » without naming one, or when the child is already
     *         an active member (ExistingMemberGuard::MESSAGE) — in both
     *         cases before anything is written, journaled or sent
     */
    public function submit(
        int $targetScoutYearId,
        string $targetScoutYearLabel,
        array $fields,
        ?int $desiredSectionId,
        array $siblingMemberIds,
        string $slotLabel,
        bool $fromSignedInAccount = false,
        ?\Closure $onCreated = null
    ): int {
        $this->assertPreviousUnitIsNamedWhenClaimed($fields);
        $this->existingMemberGuard->assertNotAlreadyMember(
            $targetScoutYearId,
            $fields['child_last_name'],
            $fields['child_first_name'],
            $fields['birth_date']
        );

        // The link's lifetime is read once, here, and frozen on the row by
        // the repository: a later change of the setting never reaches a
        // request already filed (issue #932). Ordinary and in-year
        // submissions alike — nothing here looks at which one this is.
        $created = $this->requestRepository->create(
            $targetScoutYearId,
            $fields,
            $desiredSectionId,
            $siblingMemberIds,
            TrackingLinkValidity::monthsFrom($this->settingService->get(
                TrackingLinkValidity::SETTING,
                'registration',
                (string) TrackingLinkValidity::DEFAULT_MONTHS
            ))
        );
        $requestId = $created['id'];
        $trackingToken = $created['tracking_token'];
        // Told before the e-mails: once they may have left, a retry has to
        // find the request rather than write to the family again (#2144).
        if ($onCreated !== null) {
            $onCreated($requestId);
        }

        $this->journalService->log(
            'registration',
            'registration_request_received',
            'info',
            'Nouvelle demande d\'inscription reçue',
            ['request_id' => $requestId]
        );

        // The tracking url is the family's ONE link (issue #932): the token
        // was generated with the request and is read back, never renewed, by
        // every later e-mail (Service\RequestEmailService).
        //
        // Two DIFFERENT urls on purpose. The tracking url carries the raw
        // token that grants unauthenticated access to the request's own
        // follow-up page (Service\TrackingService::findByToken()) — it
        // belongs to the family and to nobody else. The unit alert used to
        // receive that same url under the name {{lien_fiche}}, which both
        // leaked the secret into a shared staff mailbox and sent the chief
        // to the parent view instead of the fiche the placeholder promises.
        // The one exception is deliberate (chantier #843, D9): the unit's
        // VISIBLE copy of the family's own receipt (FamilyEmailCopyService),
        // the same message, link included — a token that opens only the
        // minimal view (first name, date received, status), which the
        // staff already holds. The unit alert still never carries it.
        $trackingUrl = rtrim($this->baseUrl, '/') . "/inscriptions/suivi/{$requestId}/{$trackingToken}";
        $ficheUrl = rtrim($this->baseUrl, '/') . "/config/inscriptions/demandes/{$requestId}";

        $this->sendReceiptEmail(
            $requestId,
            $fields['email'],
            $fromSignedInAccount ? $fields['child_first_name'] : self::ANONYMOUS_CHILD_FIRST_NAME,
            $targetScoutYearLabel,
            $trackingUrl
        );
        $this->sendUnitAlertEmail($fields['child_first_name'], $targetScoutYearLabel, $slotLabel, $ficheUrl);

        return $requestId;
    }

    /**
     * « Oui » without a unit is a request nobody can act on: the unit is
     * exactly what changes the chief's encoding procedure in Desk (issue
     * #331), so a bare yes says nothing the fiche can use.
     *
     * Controller\PublicRegistrationController::validate() already refuses
     * that pair on the public form, with a sentence of its own next to
     * the form's other field errors and the family's entered data kept.
     * This is the module's own invariant rather than that form's: no
     * second caller exists today, and the day one does — an import, a
     * back-office entry — it must not be able to file a claim the site
     * cannot substantiate. Nothing on the public path ever reaches this
     * throw, which is exactly what makes it a guard.
     *
     * A request that does not carry the question AT ALL is untouched: a
     * missing key means nobody was asked (schema.sql), which is a third
     * state and a legitimate one.
     *
     * @param array<string, mixed> $fields
     * @throws RegistrationException
     */
    private function assertPreviousUnitIsNamedWhenClaimed(array $fields): void
    {
        $answer = $fields['previous_unit_answer'] ?? null;
        $name = $fields['previous_unit_name'] ?? null;

        if ($answer === RegistrationRequest::PREVIOUS_UNIT_YES && ($name === null || trim((string) $name) === '')) {
            throw new RegistrationException(
                'Merci d\'indiquer de quelle unité il s\'agit.'
            );
        }
    }

    /**
     * The family's receipt. **Nothing the visitor typed, unless they were
     * signed in** (issue #1114, SECURITY.md §16): it leaves at once, before
     * anybody reads the request, to the address the form was given, signed
     * as the unit — so on an anonymous submission the child's first name
     * would be the visitor's own text, delivered by the unit to a stranger.
     * The caller then passes ANONYMOUS_CHILD_FIRST_NAME, which keeps the
     * shipped and a reworded « … pour {{ prenom_enfant }} … » a sentence.
     * The unit's alert keeps the real name: it goes to the unit's own
     * address.
     */
    private function sendReceiptEmail(
        int $requestId,
        string $to,
        string $childFirstName,
        string $targetYearLabel,
        string $trackingUrl
    ): void {
        // The subject, the body and its variables are the core registry's
        // (module.json `emails`, issue #905), customisable from « Gabarits ».
        try {
            $email = $this->renderer->render(self::RECEIPT_TEMPLATE, [
                'site_name' => $this->siteName,
                'prenom_enfant' => $childFirstName,
                'annee_scoute' => $targetYearLabel,
                'lien_suivi' => $trackingUrl,
            ]);
        } catch (MissingRequiredVariableException) {
            // Never an acknowledgement without the family's link (issue
            // #932): `lien_suivi` is required, and the renderer refused a
            // stored text without it (and journaled why). The request is
            // already recorded, so this is a trace for the staff, not a
            // failure of the submission: the family has filed, whatever the
            // unit's e-mail configuration says.
            $this->journalService->log(
                'registration',
                'registration_receipt_email_blocked',
                'warning',
                "Accusé de réception non envoyé : le gabarit ne contient pas le lien de suivi",
                ['request_id' => $requestId]
            );

            return;
        }

        try {
            $this->mailService->send(
                to: $to,
                subject: $email->subject,
                bodyHtml: $email->bodyHtml,
                bodyText: $email->bodyText,
                cc: $this->familyEmailCopy?->copyAddress()
            );
        } catch (MailException $e) {
            $this->journalService->log(
                'registration',
                'registration_receipt_email_failed',
                'error',
                'Échec de l\'envoi de l\'accusé de réception',
                ['request_id' => $requestId, 'error' => $e->getMessage()]
            );
        }
    }

    /**
     * $ficheUrl is the STAFF fiche (/config/inscriptions/demandes/{id}),
     * never the family's tracking url — see submit()'s own note. Only the
     * child's first name and the slot ever appear here, never contact
     * details (module spec). `lien_suivi` is not even declared for this
     * e-mail (module.json), so no text a unit writes can make it appear.
     */
    private function sendUnitAlertEmail(
        string $childFirstName,
        string $targetYearLabel,
        string $slotLabel,
        string $ficheUrl
    ): void {
        $alertEmail = (string) $this->settingService->get('registration_unit_alert_email', 'registration', '');
        if ($alertEmail === '') {
            return;
        }

        $email = $this->renderer->render(self::UNIT_ALERT_TEMPLATE, [
            'site_name' => $this->siteName,
            'prenom_enfant' => $childFirstName,
            'annee_scoute' => $targetYearLabel,
            'creneau' => $slotLabel,
            'date_reception' => (new \DateTimeImmutable())->format('d/m/Y'),
            'lien_fiche' => $ficheUrl,
        ]);

        try {
            // The default subject keeps the child's first name — public-form
            // input — out of the Subject header (audit hardening); the body
            // names the child for staff triage.
            $this->mailService->send(
                to: $alertEmail,
                subject: $email->subject,
                bodyHtml: $email->bodyHtml,
                bodyText: $email->bodyText
            );
        } catch (MailException $e) {
            $this->journalService->log(
                'registration',
                'registration_unit_alert_email_failed',
                'error',
                'Échec de l\'envoi de l\'alerte à l\'unité',
                ['error' => $e->getMessage()]
            );
        }
    }
}
