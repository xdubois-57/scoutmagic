<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Registration\Service;

use Core\Config\AppClock;
use Core\Journal\JournalService;
use Core\Mail\MailException;
use Core\Mail\MailService;
use Core\Mail\MailPurpose;
use Core\Mail\Template\EmailTemplateRenderer;
use Core\Member\MemberEmailService;
use Core\Security\AccountSecurityAlertService;
use Core\Security\AccountSecurityChange;
use Core\Security\CapabilityToken;
use Modules\Registration\Repository\ConfirmationSendRepository;
use Modules\Registration\Repository\RegistrationRequestRepository;
use Modules\Registration\Repository\RegistrationSecondaryEmail;
use Modules\Registration\Repository\RegistrationSecondaryEmailRepository;

/**
 * Secondary emails on a registration request — mirrors Core\Member\
 * MemberEmailService's shape and token technique (see schema.sql for why
 * this is module-local rather than a generalization of member_emails).
 * Unlike a member, a request's origin email is never a row in this table
 * at all (it lives on registration_requests itself), so there is no
 * "Desk-sourced, cannot delete" case to special-case here — every row
 * this class touches really is a removable secondary address.
 *
 * Two bounds, because the tracking link that reaches this class is held by
 * whoever filed a public form (issue #1126): at most MAX_SECONDARY_EMAILS
 * addresses per request, and at most ConfirmationSendLimiter::LIMIT
 * confirmation e-mails per request per hour — the second one because a
 * removed address takes its row with it, so remove-then-add never meets
 * the first. The confirmation token is stored as a SHA-256
 * (Core\Security\CapabilityToken::hash()), not a password_hash().
 */
class SecondaryEmailService
{
    private const CONFIRMATION_EXPIRY_HOURS = 48;
    private const RESEND_COOLDOWN_MINUTES = 5;

    /**
     * Rows of registration_secondary_emails a request may hold, whatever
     * their status — the same number as Core\Member\MemberEmailService::
     * MAX_MANUAL_EMAILS.
     */
    public const MAX_SECONDARY_EMAILS = 5;

    /**
     * The request's contact is alerted only while at most
     * MemberEmailService::SECONDARY_EMAIL_ALERTS_PER_WINDOW confirmations were
     * sent for the request in ALERT_WINDOW (issue #1915): removing an address
     * is silent, so an add-remove loop would otherwise mail it without bound.
     */
    public const ALERT_WINDOW = '-24 hours';

    public function __construct(
        private RegistrationSecondaryEmailRepository $repository,
        private MailService $mailService,
        private EmailTemplateRenderer $emailTemplateRenderer,
        private JournalService $journalService,
        private string $baseUrl,
        private string $siteName,
        private ConfirmationSendLimiter $confirmationSendLimiter,
        // Trailing and optional, like every late collaborator here: without
        // them no alert is sent. Production wires both (issue #1915).
        private ?AccountSecurityAlertService $securityAlerts = null,
        private ?RegistrationRequestRepository $requests = null,
        private ?ConfirmationSendRepository $sends = null
    ) {
    }

    /**
     * @return array<RegistrationSecondaryEmail>
     */
    public function listForRequest(int $requestId): array
    {
        return $this->repository->findByRequest($requestId);
    }

    /**
     * Adding an address already on the request returns its row and, when it
     * is still pending and the resend cooldown has elapsed, re-sends its
     * confirmation — unless the hourly limit is spent, in which case the
     * row is returned without a new e-mail, as within the cooldown.
     *
     * @throws RegistrationException on an invalid address, when the request
     *         already holds MAX_SECONDARY_EMAILS addresses, or when its hourly
     *         budget of confirmation e-mails is spent — the last two before
     *         anything is hashed, written or sent
     */
    public function addEmail(int $requestId, string $rawEmail): RegistrationSecondaryEmail
    {
        return $this->addEmailReporting($requestId, $rawEmail)->email;
    }

    /**
     * addEmail(), and what became of the confirmation e-mail: the page that
     * tells a family one was sent needs to know whether it was (#1236).
     *
     * @throws RegistrationException as addEmail() does
     */
    public function addEmailReporting(
        int $requestId,
        string $rawEmail,
        string $childFirstName = '',
        ?int $actorId = null
    ): SecondaryEmailAddition {
        $normalized = strtolower(trim($rawEmail));
        if (filter_var($normalized, FILTER_VALIDATE_EMAIL) === false) {
            throw new RegistrationException('Adresse email invalide.');
        }

        // The decision — cap, hourly budget, the row and its token — is taken
        // under a lock on the request's own row, so two concurrent additions
        // cannot both read « one left » and both pass (issue #1126). The
        // e-mail leaves only after the commit: a rolled-back row never mails.
        [$row, $rawToken, $isNew] = $this->repository->transactional(
            fn (): array => $this->decideAddition($requestId, $normalized)
        );

        $confirmationSent = $rawToken !== null
            ? $this->sendConfirmationEmail($row, $rawToken, $childFirstName)
            : null;
        if ($isNew) {
            $this->journalService->log(
                'registration',
                'registration_secondary_email_added',
                'security',
                'Adresse email secondaire ajoutée',
                ['request_id' => $requestId, 'secondary_email_id' => $row->id],
                $actorId
            );
            $this->alertContact($requestId, $row->email, $actorId, AccountSecurityChange::RequestEmailAdded);
        }

        return new SecondaryEmailAddition($row, $confirmationSent);
    }

    /**
     * What addEmailReporting() decides under its lock: the row, the raw
     * token to mail (null when no e-mail leaves), and whether the row is new.
     *
     * @return array{RegistrationSecondaryEmail, ?string, bool}
     * @throws RegistrationException as addEmail() does
     */
    private function decideAddition(int $requestId, string $normalized): array
    {
        $this->repository->lockRequest($requestId);

        $existing = $this->repository->findByRequestAndEmail($requestId, $normalized);
        if ($existing !== null) {
            if (
                $existing->isPending()
                && $this->isCooldownElapsed($existing)
                && $this->confirmationSendLimiter->tryAcquire($requestId)
            ) {
                return [$existing, $this->issueToken($existing->id), false];
            }

            return [$existing, null, false];
        }

        // Only a genuinely new address reaches here. Every row counts, a
        // pending or an inactive one too: a pending address is one more
        // stranger who received a confirmation e-mail.
        if (count($this->repository->findByRequest($requestId)) >= self::MAX_SECONDARY_EMAILS) {
            throw new RegistrationException(
                'Vous avez atteint le nombre maximum d\'adresses email secondaires pour cette demande.'
            );
        }
        if (!$this->confirmationSendLimiter->tryAcquire($requestId)) {
            throw new RegistrationException(
                'Trop d\'emails de confirmation envoyés pour cette demande — réessayez dans une heure.'
            );
        }

        $rawToken = CapabilityToken::generate();
        $expiresAt = new \DateTimeImmutable('+' . self::CONFIRMATION_EXPIRY_HOURS . ' hours');
        $id = $this->repository->create($requestId, $normalized, CapabilityToken::hash($rawToken), $expiresAt);
        $created = $this->repository->findById($id);
        \assert($created !== null);

        return [$created, $rawToken, true];
    }

    /**
     * @throws RegistrationException when the address doesn't belong to this request
     */
    public function removeEmail(int $requestId, int $emailId): void
    {
        $this->requireOwnRow($requestId, $emailId);
        $this->repository->delete($emailId);

        $this->journalService->log(
            'registration',
            'registration_secondary_email_removed',
            'info',
            'Adresse email secondaire supprimée',
            ['request_id' => $requestId, 'secondary_email_id' => $emailId]
        );
    }

    /**
     * True when the token would currently confirm this address, WITHOUT
     * consuming it — the GET confirmation page's check (mail scanners
     * prefetch every link, so the bare GET must never mutate; same shape
     * as MemberEmailService::canConfirmEmail()).
     */
    public function canConfirmEmail(int $emailId, string $rawToken): bool
    {
        return $this->verifiedPendingRow($emailId, $rawToken) !== null;
    }

    /**
     * The confirm page's POST target — same fail-quietly contract as
     * MemberEmailService::confirmEmail() (no exceptions, no enumeration).
     */
    public function confirmEmail(int $emailId, string $rawToken): bool
    {
        $row = $this->verifiedPendingRow($emailId, $rawToken);
        if ($row === null) {
            return false;
        }

        $this->repository->markValid($emailId);

        $this->journalService->log(
            'registration',
            'registration_secondary_email_confirmed',
            'security',
            'Adresse email secondaire confirmée',
            ['request_id' => $row->registrationRequestId, 'secondary_email_id' => $emailId]
        );
        // Nobody is signed in on this page: the link is the proof.
        $this->alertContact(
            $row->registrationRequestId,
            $row->email,
            null,
            AccountSecurityChange::RequestEmailConfirmed
        );

        return true;
    }

    /**
     * The request's own address is told a second one was added or confirmed
     * (issue #1915). Never fails the change: AccountSecurityAlertService
     * swallows its failures, and a failure to read the request is too.
     */
    private function alertContact(
        int $requestId,
        string $newAddress,
        ?int $actorId,
        AccountSecurityChange $change
    ): void {
        if ($this->securityAlerts === null || $this->requests === null) {
            return;
        }
        try {
            $contact = $this->requests->findById($requestId)?->email;
        } catch (\Throwable) {
            return;
        }
        if ($contact !== null && $this->withinAlertBudget($requestId)) {
            $this->securityAlerts->reportToAddresses(
                [$contact],
                $actorId,
                $change,
                $newAddress,
                '/inscriptions/suivi/demande/' . $requestId
            );
        }
    }

    private function withinAlertBudget(int $requestId): bool
    {
        $budget = MemberEmailService::SECONDARY_EMAIL_ALERTS_PER_WINDOW;
        if ($this->sends === null) {
            return true;
        }
        $since = AppClock::now()->modify(self::ALERT_WINDOW)->format('Y-m-d H:i:s');
        if ($this->sends->countSince($requestId, $since) <= $budget) {
            return true;
        }
        $this->journalService->log(
            'registration',
            'registration_secondary_email_alert_withheld',
            'warning',
            'Alerte sur une adresse secondaire non envoyée : plafond atteint pour cette demande',
            ['request_id' => $requestId, 'limit' => $budget]
        );

        return false;
    }

    /**
     * The shared read-only verification behind canConfirmEmail() and
     * confirmEmail(): the row, iff $rawToken is currently valid for it.
     */
    private function verifiedPendingRow(int $emailId, string $rawToken): ?RegistrationSecondaryEmail
    {
        $row = $this->repository->findById($emailId);
        if ($row === null || !$row->isPending() || $row->confirmationTokenHash === null) {
            return null;
        }
        if ($row->confirmationExpiresAt === null || new \DateTimeImmutable() > $row->confirmationExpiresAt) {
            return null;
        }
        if (!CapabilityToken::verifyAgainstHash($rawToken, $row->confirmationTokenHash)) {
            return null;
        }

        return $row;
    }

    /**
     * A fresh confirmation token for a pending row, written in place of the
     * old one; the caller sends it once its transaction has committed.
     */
    private function issueToken(int $emailId): string
    {
        $rawToken = CapabilityToken::generate();
        $expiresAt = new \DateTimeImmutable('+' . self::CONFIRMATION_EXPIRY_HOURS . ' hours');
        $this->repository->refreshConfirmation($emailId, CapabilityToken::hash($rawToken), $expiresAt);

        return $rawToken;
    }

    private function isCooldownElapsed(RegistrationSecondaryEmail $row): bool
    {
        if ($row->lastConfirmationSentAt === null) {
            return true;
        }
        $cooldownEnd = $row->lastConfirmationSentAt->modify('+' . self::RESEND_COOLDOWN_MINUTES . ' minutes');

        return new \DateTimeImmutable() >= $cooldownEnd;
    }

    /**
     * $childFirstName names whose request the address was added to (issue
     * #1765): a confirmation that says neither for whom nor by whom is the
     * shape of a phishing message. « un enfant » when the caller has none.
     *
     * @return bool whether the e-mail left
     */
    private function sendConfirmationEmail(
        RegistrationSecondaryEmail $row,
        string $rawToken,
        string $childFirstName
    ): bool {
        $childFirstName = trim($childFirstName);
        $emailId = $row->id;
        $confirmUrl = rtrim($this->baseUrl, '/') . "/inscriptions/suivi/emails/confirm/{$emailId}?token={$rawToken}";
        $context = [
            'site_name' => $this->siteName,
            'prenom_enfant' => $childFirstName !== '' ? $childFirstName : 'un enfant',
            'confirm_url' => $confirmUrl,
            'expiry_hours' => self::CONFIRMATION_EXPIRY_HOURS,
        ];

        // Declared `editable: false` (ARCHITECTURE.md §8.7bis) — an
        // address confirmation an administrator could reword is a way to
        // lock somebody out of their own request — so this always renders
        // the shipped template. It goes through the renderer anyway so
        // there is one rendering path, exactly as core's own confirmation
        // e-mail does.
        $email = $this->emailTemplateRenderer->render('registration.secondary_email_confirmation', $context);

        try {
            $this->mailService->send(
                to: $row->email,
                subject: $email->subject,
                bodyHtml: $email->bodyHtml,
                bodyText: $email->bodyText,
                // The authentication lane, like core's own confirmation
                // (#1831, D5).
                purpose: MailPurpose::AccountAccess
            );
        } catch (MailException) {
            // Best-effort, same rationale as the module's other emails —
            // the row is kept either way so the parent can be re-sent one —
            // but not silent (#1236): the address stays pending with no
            // e-mail on its way, and the staff are told. The request and
            // the row, never the address nor the transport's message, which
            // can quote it.
            $this->journalService->log(
                'registration',
                'registration_secondary_email_confirmation_failed',
                'warning',
                'L\'email de confirmation d\'une adresse secondaire n\'a pas pu partir',
                ['request_id' => $row->registrationRequestId, 'secondary_email_id' => $emailId]
            );

            return false;
        }

        return true;
    }

    private function requireOwnRow(int $requestId, int $emailId): RegistrationSecondaryEmail
    {
        $row = $this->repository->findById($emailId);
        if ($row === null || $row->registrationRequestId !== $requestId) {
            throw new RegistrationException('Adresse introuvable.');
        }

        return $row;
    }
}
