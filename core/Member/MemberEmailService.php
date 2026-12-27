<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Member;

use Core\Config\ScoutYearService;
use Core\Journal\JournalService;
use Core\Mail\Feedback\Bounce\BounceService;
use Core\Mail\Feedback\Bounce\BounceState;
use Core\Mail\MailException;
use Core\Mail\MailService;
use Core\Mail\MailPurpose;
use Core\Mail\Template\EmailTemplateRenderer;
use Core\ScoutYear\ScoutYearResolver;
use Core\Security\AccountActionLog;
use Core\Security\AccountSecurityAlertService;
use Core\Security\AccountSecurityChange;
use Core\Service\TextNormalizerService;

/**
 * Multi-email support per member and group-mail consent notifications — see
 * schema/core.sql's member_emails comment for the 'manual'/'desk' source
 * split. Every mutating method takes an explicit $actorId rather than
 * reading Core\Security\AuthSession itself (AGENTS.md: services never
 * touch $_SESSION) — the controller resolves it.
 */
class MemberEmailService
{
    private const CONFIRMATION_EXPIRY_HOURS = 48;
    private const RESEND_COOLDOWN_MINUTES = 5;

    // A member may hold at most this many self-added (non-Desk) addresses.
    // Without a cap, each brand-new address bypasses the per-address cooldown
    // and fires one confirmation email, so a loop over unique addresses is a
    // mail-bomb primitive (audit M15).
    public const MAX_MANUAL_EMAILS = 5;

    /**
     * Confirmation e-mails one account may cause for one member in any
     * CONFIRMATION_WINDOW_HOURS, resends included (issue #2042). The cap
     * above counts the addresses present, so removing one and adding it
     * again met neither it nor the resend cooldown, both gone with the row.
     * Counted in account_action_log, which a removal does not touch.
     */
    public const CONFIRMATIONS_PER_WINDOW = 10;
    public const CONFIRMATION_WINDOW_HOURS = 24;

    /**
     * Who hears about a secondary address added or confirmed (issue
     * #1531). Set after construction because the composition root builds
     * the alert service much later than this one; null — a test, a CLI
     * path — means the change is journaled but nobody is e-mailed.
     */
    private ?AccountSecurityAlertService $securityAlerts = null;

    /**
     * At most this many secondary-address alerts — added, confirmed and
     * reactivated together — per member in any SECONDARY_EMAIL_WINDOW_HOURS
     * (issue #1531). Removing an address is silent and ungated, so an add,
     * remove, add loop would otherwise mail every current address of the
     * member without bound; one legitimate addition is two alerts. Past
     * the budget the change still happens and is journaled at `security`;
     * the e-mail is withheld and `secondary_email_alert_suppressed` is
     * journaled. Per MEMBER, because a confirmation is made from a link,
     * with no session to count against. The same shape as
     * AccountSecurityAlertService::PUSH_DEVICE_ALERTS_PER_WINDOW.
     */
    public const SECONDARY_EMAIL_ALERTS_PER_WINDOW = 4;
    public const SECONDARY_EMAIL_WINDOW_HOURS = 24;

    /** The budget's counter; null means no bound (fail open, never silent). */
    private ?MemberEmailAlertLogRepository $alertLog = null;

    /**
     * Said when a Desk address that is no longer the member's is named by
     * « rétablir les e-mails groupés » or « réessayer cette adresse »
     * (issue #1539): nothing is changed, and the reader is sent to the
     * record that shows the address the member has now. One sentence for
     * both ways of naming it — id 0 posted from a past year's record
     * (Core\Http\Controller\MemberEmailAddressController::deskEmailFor())
     * and the id of a Desk-sourced row left over from a former address
     * (requireCurrentProvenOwnRow()).
     */
    public const FORMER_DESK_ADDRESS_MESSAGE = 'Cette adresse importée depuis Desk n’est plus l’adresse actuelle '
        . 'de ce membre : rien n’a été modifié. Ouvrez sa fiche actuelle pour gérer ses adresses.';

    public function __construct(
        private MemberEmailRepository $repository,
        private MailService $mailService,
        private EmailTemplateRenderer $emailTemplateRenderer,
        private JournalService $journalService,
        private SectionService $sectionService,
        private MemberService $memberService,
        private ScoutYearService $scoutYearService,
        private string $baseUrl,
        private string $siteName,
        private EmailDomainValidator $emailDomainValidator = new EmailDomainValidator(),
        /**
         * What the site knows about addresses that bounce (roadmap
         * IT-05).
         *
         * Nullable because the bounce table is core but the thing that
         * fills it is a consumer of `inbound_mail` (D2): an installation
         * without that module never records a bounce, and must go on
         * resolving addresses exactly as it always did. Null therefore
         * means « rien n'a jamais rebondi », which is the correct answer
         * there, never a silent failure.
         */
        private ?BounceService $bounces = null,
        private ?EmailAddressReactivationService $reactivation = null,
        private ?ScoutYearResolver $scoutYearResolver = null,
        /** Counts the confirmation e-mails; null leaves them unbounded. */
        private ?AccountActionLog $actions = null
    ) {
    }

    public function setSecurityAlerts(
        AccountSecurityAlertService $securityAlerts,
        ?MemberEmailAlertLogRepository $alertLog = null
    ): void {
        $this->securityAlerts = $securityAlerts;
        $this->alertLog = $alertLog;
    }

    /**
     * What is known about this address's failures, or null when it has
     * never bounced — which is the overwhelming majority of them.
     *
     * **Answered only for an address the member has PROVEN is theirs**
     * (`controlIsProven()`). A `mail_bounce_states` row is keyed by the
     * address's blind index and belongs to the mailbox, not to the row
     * that reaches it, so an unconfirmed row naming somebody else's
     * address would otherwise report that address's bounce category and
     * dates on the wrong person's page.
     */
    public function bounceFor(MemberEmail $row): ?BounceState
    {
        if (!$this->controlIsProven($row)) {
            return null;
        }

        return $this->bounces?->stateFor($row->email);
    }

    /**
     * {@see bounceFor()} for the member's Desk address, which most members
     * have no `member_emails` row for at all — the same virtual row
     * `listForMember()` synthesises, so the proof-of-control rule is asked
     * rather than restated (a Desk address is the federation's record,
     * hence proven).
     *
     * The caller supplies the address from the member's own sheet, as
     * `listForMember()` takes it; this service never looks it up.
     */
    public function bounceForDeskAddress(int $memberId, string $deskEmail): ?BounceState
    {
        if ($deskEmail === '') {
            return null;
        }

        return $this->bounceFor($this->virtualDeskRow($memberId, $deskEmail));
    }

    /**
     * The member lifts a block the SITE placed (D19).
     *
     * **Not a fourth status, and not a contradiction of `isOwnMember()`.**
     * A block on bounce is the site's decision, so the person it
     * inconveniences may undo it; the three values of `status` record the
     * member's own decisions and are untouched here. The ownership guard
     * is the existing one, unchanged: this reaches nothing a member could
     * not already reach.
     *
     * Unblocking through one child's profile clears the mailbox
     * everywhere, because there is one mailbox and one state — see the
     * `mail_bounce_states` table comment.
     *
     * @return bool whether a block was actually lifted. False is the
     *              ordinary outcome of a double-submit, a stale tab, or a
     *              super-admin having got there first — and the caller has
     *              to know, because « Adresse réactivée » over a no-op is a
     *              success message about nothing. The admin path
     *              ({@see \Core\Http\Controller\OutboundMailController
     *              ::unblockBounce()}) already answered this question; this
     *              one threw the answer away.
     */
    public function unblockBounce(int $memberId, int $emailId, ?string $deskEmail = null): bool
    {
        // **Id 0 is the Desk address, and it has no row yet.**
        // `virtualDeskRow()` synthesises one with `id: 0` whenever the
        // member has no status override for their Desk
        // address — which is most members — so that is the id the page
        // posts back, and `findById(0)` finds nothing. Refusing here
        // would deny self-service on the very address most likely to be
        // the one that bounced.
        //
        // The Desk address is supplied by the caller, exactly as
        // `listForMember()` and `resolveValidAddressesForMassMail()`
        // already take it: this service never looks it up, and taking it
        // on trust from the page would let a member name somebody else's.
        $email = $emailId === 0
            ? $this->requireOwnDeskEmail($memberId, $deskEmail)
            : $this->requireCurrentProvenOwnRow($memberId, $emailId)->email;

        if ($this->bounces === null) {
            return false;
        }

        $state = $this->bounces->stateFor($email);
        if ($state === null) {
            return false;
        }

        return $this->bounces->unblock($state->id, true);
    }

    /**
     * Member page listing: the Desk address first (synthesized as a
     * virtual, always-'valid' row — id 0 — when it has no status-override
     * row of its own yet), then every
     * 'manual' secondary address, most recent first. A `manual` row at the
     * Desk address is not listed a second time: it is that first line
     * (asDeskAddress(), issue #2143), and one at the member's current Desk
     * address is not listed on a past year's record either. A stale 'desk'-
     * sourced row left over from an address Desk no longer imports for
     * this member is never shown here, since it matches neither
     * $deskEmail's blind index nor source 'manual' — and it grants
     * nothing while it waits for the next import to delete it
     * (StaleDeskEmailCleanup, issue #1100).
     *
     * @return MemberEmail[]
     */
    public function listForMember(int $memberId, ?string $deskEmail): array
    {
        $rows = [];

        if ($deskEmail !== null && $deskEmail !== '') {
            $override = $this->repository->findByMemberAndEmail($memberId, $deskEmail);
            // A row still waiting for a confirmation says nothing about an
            // address Desk vouches for: the line is the one of no row at all.
            $rows[] = $override === null || $override->isPending()
                ? $this->virtualDeskRow($memberId, $deskEmail)
                : $this->asDeskAddress($override);
        }

        $shownAsDesk = $deskEmail !== null && $deskEmail !== ''
            ? $deskEmail
            : $this->memberService->currentDeskEmailOf($memberId);
        foreach ($this->repository->findByMember($memberId) as $row) {
            if ($row->source === MemberEmail::SOURCE_MANUAL
                && !MemberService::isSameDeskAddress($row->email, $shownAsDesk)
            ) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * @throws MemberEmailException on an invalid address (format or —
     *         module addendum, "limit typos" — an unresolvable domain), or
     *         on the member's own Desk address
     * @throws MailException on a confirmation-send failure (the row is
     *         still created/kept either way — "Renvoyer" lets the member
     *         retry)
     */
    public function addEmail(int $memberId, string $rawEmail, ?int $actorId): MemberEmailAddition
    {
        $normalized = strtolower(trim($rawEmail));
        if (filter_var($normalized, FILTER_VALIDATE_EMAIL) === false) {
            throw new MemberEmailException('Adresse email invalide.');
        }

        // The Desk address is the member's by right, whether or not a row
        // exists for it — most members have none (issue #2143).
        $deskEmail = $this->memberService->currentDeskEmailOf($memberId);
        $existing = $this->repository->findByMemberAndEmail($memberId, $normalized);
        if (MemberService::isSameDeskAddress($normalized, $deskEmail)
            || $existing?->source === MemberEmail::SOURCE_DESK
        ) {
            throw new MemberEmailException("C'est déjà votre adresse importée depuis Desk.");
        }
        if ($existing !== null) {
            return $this->addExisting($existing, $actorId);
        }

        // Only genuinely new addresses reach here (the $existing branch above
        // already handled a repeat of the same one), so cap the number a
        // member may accumulate before another confirmation email is sent
        // (audit M15).
        // A row at the Desk address is shown as that address, with no button
        // to remove it, so it takes no place under the cap.
        $manualCount = count(array_filter(
            $this->repository->findByMember($memberId),
            static fn(MemberEmail $email) => $email->source === MemberEmail::SOURCE_MANUAL
                && !MemberService::isSameDeskAddress($email->email, $deskEmail)
        ));
        if ($manualCount >= self::MAX_MANUAL_EMAILS) {
            throw new MemberEmailException('Vous avez atteint le nombre maximum d\'adresses email secondaires.');
        }

        // DNS check last, only for a genuinely new address that is within the
        // cap — so a capped member (or a repeat of an existing address) never
        // pays the lookup cost (audit M15).
        if (!$this->emailDomainValidator->hasValidDomain($normalized)) {
            throw new MemberEmailException("Le domaine de cette adresse email n'a pas pu être vérifié — vérifiez "
                . "qu'il n'y a pas de faute de frappe.");
        }

        // Last, so that a refused or mistyped address spends nothing; before
        // the row, so that a spent budget writes and sends nothing.
        $this->claimConfirmation($memberId, $actorId);

        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = password_hash($rawToken, PASSWORD_DEFAULT);
        $expiresAt = new \DateTimeImmutable('+' . self::CONFIRMATION_EXPIRY_HOURS . ' hours');

        $id = $this->repository->create(
            $memberId,
            $normalized,
            MemberEmail::SOURCE_MANUAL,
            MemberEmail::STATUS_PENDING,
            $tokenHash,
            $expiresAt
        );
        $created = $this->repository->findById($id);
        \assert($created !== null);

        // member_email_id (a numeric FK, not personal data) is what lets
        // this entry be traced back to exactly which address changed
        // without ever putting the address itself — personal data — in
        // the journal (SECURITY.md §11: "reference member_id only").
        //
        // Journalled BEFORE the confirmation is sent, because the address
        // is added once its row is written, whatever the mail does next: a
        // failed send is rethrown below and the row is kept, so an audit
        // filtering on member_email_added used to miss precisely the
        // addresses added the day the mail server was down (issue #587).
        //
        // Level `security` (issue #1531): once confirmed, the address is a
        // login identity of its own carrying the member's role, so adding
        // one is adding a way in — the class of change #1115 journals there.
        $this->journalService->log(
            'core',
            'member_email_added',
            'security',
            'Adresse email secondaire ajoutée',
            ['member_id' => $memberId, 'member_email_id' => $created->id],
            $actorId
        );

        // Told to the people who can already sign in as the member, and to
        // whoever acted, BEFORE the confirmation goes out: the only mail an
        // added address used to cause went to the new address itself, so a
        // stolen session could add its own and nobody else ever heard of it.
        $this->alertCurrentAddresses([$memberId], $normalized, $actorId, AccountSecurityChange::SecondaryEmailAdded);

        $this->sendConfirmationEmail($created->id, $memberId, $normalized, $rawToken, $actorId);

        return new MemberEmailAddition($created, MemberEmailAdditionOutcome::Added);
    }

    /**
     * addEmail() on an address the record already carries: a pending one is
     * sent its confirmation again once the cooldown allows it, and nothing
     * else leaves.
     */
    private function addExisting(MemberEmail $existing, ?int $actorId): MemberEmailAddition
    {
        if (!$existing->isPending()) {
            return new MemberEmailAddition(
                $existing,
                $existing->isInactive()
                    ? MemberEmailAdditionOutcome::Deactivated
                    : MemberEmailAdditionOutcome::AlreadyConfirmed
            );
        }
        if (!$this->isCooldownElapsed($existing)) {
            return new MemberEmailAddition($existing, MemberEmailAdditionOutcome::AwaitingConfirmation);
        }

        $this->claimConfirmation($existing->memberId, $actorId);
        $this->regenerateAndSendConfirmation($existing, $actorId);

        return new MemberEmailAddition($existing, MemberEmailAdditionOutcome::ConfirmationResent);
    }

    /**
     * @throws MemberEmailException when the address doesn't belong to this
     *         member, isn't pending, or the resend cooldown hasn't elapsed
     * @throws MailException on a send failure
     */
    public function resendConfirmation(int $memberId, int $emailId, ?int $actorId): MemberEmail
    {
        $row = $this->requireOwnRow($memberId, $emailId);
        if (!$row->isPending()) {
            throw new MemberEmailException('Cette adresse ne peut plus être renvoyée.');
        }
        if (!$this->isCooldownElapsed($row)) {
            throw new MemberEmailException('Veuillez patienter avant de renvoyer un nouvel email de confirmation.');
        }

        $this->claimConfirmation($memberId, $actorId);
        $this->regenerateAndSendConfirmation($row, $actorId);

        $this->journalService->log(
            'core',
            'member_email_confirmation_resent',
            'info',
            "Renvoi de la confirmation d'une adresse email "
                . "secondaire",
            ['member_id' => $memberId, 'member_email_id' => $emailId],
            $actorId
        );

        $updated = $this->repository->findById($emailId);
        \assert($updated !== null);
        return $updated;
    }

    /**
     * @throws MemberEmailException when the address doesn't belong to this
     *         member or is the Desk-imported one, a `manual` row standing at
     *         that address included
     */
    public function deleteEmail(int $memberId, int $emailId, ?int $actorId): void
    {
        $row = $this->requireOwnRow($memberId, $emailId);
        // Deleting a deactivated row there would bring the Desk address back
        // without what reactivateEmail() asks, warns and journals (issue #2143).
        if ($row->isDeskSourced()
            || MemberService::isSameDeskAddress($row->email, $this->memberService->currentDeskEmailOf($memberId))
        ) {
            throw new MemberEmailException("L'adresse importée depuis Desk ne peut pas être supprimée.");
        }

        $this->repository->delete($emailId);

        $this->journalService->log(
            'core',
            'member_email_deleted',
            'info',
            'Adresse email secondaire supprimée',
            ['member_id' => $memberId, 'member_email_id' => $emailId],
            $actorId
        );
    }

    /**
     * @throws MemberEmailException when the address doesn't belong to this
     *         member or isn't currently inactive
     */
    public function reactivateEmail(int $memberId, int $emailId, ?int $actorId): MemberEmail
    {
        $row = $this->requireOwnRow($memberId, $emailId);
        if (!$row->isInactive()) {
            throw new MemberEmailException("Cette adresse n'est pas inactive.");
        }

        // Reactivation restores the address on EVERY member it is inactive
        // on (existing behaviour), so every one of those members' current
        // addresses is told (issue #1531) — read before, since afterwards
        // the rows no longer say which were inactive.
        $affectedMemberIds = [];
        foreach ($this->repository->findAllByEmail($row->email) as $sameAddress) {
            if ($sameAddress->isInactive() && !in_array($sameAddress->memberId, $affectedMemberIds, true)) {
                $affectedMemberIds[] = $sameAddress->memberId;
            }
        }

        ($this->reactivation ?? new EmailAddressReactivationService($this->repository, $this->journalService))
            ->reactivateLogin($row->email, $actorId);

        $this->alertCurrentAddresses(
            $affectedMemberIds,
            $row->email,
            $actorId,
            AccountSecurityChange::SecondaryEmailReactivated
        );

        $updated = $this->repository->findById($emailId);
        \assert($updated !== null);
        return $updated;
    }

    /** Consent is shown only for an address whose ownership is already proven. */
    public function isUnsubscribedFromGroupMail(MemberEmail $row): bool
    {
        return $this->controlIsProven($row)
            && ($this->reactivation?->isSuppressed($row->email) ?? false);
    }

    /** Restore this mailbox's group-mail consent without lifting other blocks. */
    public function restoreGroupMail(
        int $memberId,
        int $emailId,
        ?string $deskEmail,
        ?int $actorId
    ): bool {
        $email = $emailId === 0
            ? $this->requireOwnDeskEmail($memberId, $deskEmail)
            : $this->requireCurrentProvenOwnRow($memberId, $emailId)->email;

        return ($this->reactivation?->restoreGroupMail($email, $actorId) ?? 0) > 0;
    }

    /**
     * True when the token would currently confirm this address, WITHOUT
     * consuming it — the GET confirmation page's check. Mail scanners and
     * link prefetchers follow every GET in an email, so the page a bare
     * GET renders must never mutate; only the POST behind its button does
     * (same shape as Modules\MassMail\Controller\UnsubscribeController).
     */
    public function canConfirmEmail(int $emailId, string $rawToken): bool
    {
        return $this->verifiedPendingRow($emailId, $rawToken) !== null;
    }

    /**
     * The confirm page's POST target — public, unauthenticated, must fail
     * gracefully (no exceptions, no account enumeration), same contract as
     * Core\Security\AuthService::verifyMagicLink() returning null on any
     * failure. False for: unknown id, not pending, expired, wrong token —
     * clearing the hash in MemberEmailRepository::markValid() is what
     * makes a second submit with the same token fail here too (single-use).
     */
    public function confirmEmail(int $emailId, string $rawToken): bool
    {
        $row = $this->verifiedPendingRow($emailId, $rawToken);
        if ($row === null) {
            return false;
        }

        $this->repository->markValid($emailId);

        // `security`, and told again, for the reason addEmail() gives: from
        // this moment the address signs in with the member's role.
        $this->journalService->log(
            'core',
            'member_email_confirmed',
            'security',
            'Adresse email secondaire confirmée',
            ['member_id' => $row->memberId, 'member_email_id' => $emailId],
            null
        );

        // Nobody is signed in on this page: the link is the proof. The
        // account that added the address heard about it then.
        $this->alertCurrentAddresses(
            [$row->memberId],
            $row->email,
            null,
            AccountSecurityChange::SecondaryEmailConfirmed
        );

        return true;
    }

    /**
     * An address reached a member's record by another door than addEmail()
     * (a registration request encoded, issue #1915): the member's current
     * addresses are told, as they are for one added from the record.
     */
    public function reportAddressAdded(int $memberId, string $newAddress): void
    {
        $this->alertCurrentAddresses([$memberId], $newAddress, null, AccountSecurityChange::SecondaryEmailAdded);
    }

    /**
     * The current addresses (MemberService::currentAddressesOf()) of the
     * members in $memberIds other than $newAddress, deduplicated, and the
     * account that acted, are told that $newAddress was added, confirmed
     * or reactivated. Never fails the change it reports:
     * AccountSecurityAlertService swallows its own failures, and a failure
     * to read the addresses is swallowed here.
     *
     * Only the members still within SECONDARY_EMAIL_ALERTS_PER_WINDOW are
     * alerted about; the others are journaled as withheld. A counter that
     * cannot be read counts nothing: the alert is sent.
     *
     * @param list<int> $memberIds
     */
    private function alertCurrentAddresses(
        array $memberIds,
        string $newAddress,
        ?int $actorId,
        AccountSecurityChange $change
    ): void {
        if ($this->securityAlerts === null) {
            return;
        }

        $memberIds = $this->withinAlertBudget($memberIds, $change, $actorId);
        if ($memberIds === []) {
            return;
        }

        $newAddress = strtolower(trim($newAddress));
        $recipients = [];
        try {
            foreach ($memberIds as $memberId) {
                foreach ($this->memberService->currentAddressesOf($memberId) as $address) {
                    if ($address !== $newAddress && !in_array($address, $recipients, true)) {
                        $recipients[] = $address;
                    }
                }
            }
        } catch (\Throwable) {
            // Whoever was read before the failure is still told.
        }

        $this->securityAlerts->reportToAddresses($recipients, $actorId, $change, $newAddress);
    }

    /**
     * The members of $memberIds whose alert budget is not spent, each
     * recorded as alerted once more; a withheld alert is journaled, with
     * counts only.
     *
     * @param list<int> $memberIds
     * @return list<int>
     */
    private function withinAlertBudget(array $memberIds, AccountSecurityChange $change, ?int $actorId): array
    {
        if ($this->alertLog === null) {
            return $memberIds;
        }

        $since = (new \DateTimeImmutable('-' . self::SECONDARY_EMAIL_WINDOW_HOURS . ' hours'))->format('Y-m-d H:i:s');
        $within = [];
        $withheld = 0;
        foreach ($memberIds as $memberId) {
            try {
                if ($this->alertLog->countSince($memberId, $since) >= self::SECONDARY_EMAIL_ALERTS_PER_WINDOW) {
                    $withheld++;
                    continue;
                }
                $this->alertLog->record($memberId, $since);
            } catch (\Throwable) {
                // An unreadable counter must never silence a warning.
            }
            $within[] = $memberId;
        }

        if ($withheld > 0) {
            try {
                $this->journalService->log(
                    'core',
                    'secondary_email_alert_suppressed',
                    'warning',
                    'Alerte « adresse e-mail secondaire » non envoyée : plafond atteint pour ce membre',
                    [
                        'change' => $change->value,
                        'members' => $withheld,
                        'limit' => self::SECONDARY_EMAIL_ALERTS_PER_WINDOW,
                        'window_hours' => self::SECONDARY_EMAIL_WINDOW_HOURS,
                    ],
                    $actorId
                );
            } catch (\Throwable) {
                // The change stands; nothing left to report it to.
            }
        }

        return $within;
    }

    /**
     * The shared read-only verification behind canConfirmEmail() and
     * confirmEmail(): the row, iff $rawToken is currently valid for it.
     */
    private function verifiedPendingRow(int $emailId, string $rawToken): ?MemberEmail
    {
        $row = $this->repository->findById($emailId);
        if ($row === null || !$row->isPending() || $row->confirmationTokenHash === null) {
            return null;
        }
        if ($row->confirmationExpiresAt === null || new \DateTimeImmutable() > $row->confirmationExpiresAt) {
            return null;
        }
        if (!password_verify($rawToken, $row->confirmationTokenHash)) {
            return null;
        }

        return $row;
    }

    /**
     * Modules\MassMail\Service\MassMailService's recipient expansion — the
     * Desk address (via its lazily-created status-override row, see
     * MemberEmailRepository::findOrCreateDeskOverride()) plus every valid
     * secondary address. $deskEmail is null when the member has no usable
     * Desk address at all this year.
     *
     * @return MemberEmail[]
     */
    public function resolveValidAddressesForMassMail(int $memberId, ?string $deskEmail): array
    {
        // **The point of the whole chantier, in one filter.** An address
        // the far end has refused twice is an address every further
        // message damages the unit's reputation with — and the member has
        // been told, and can lift it themselves. Filtered here rather than
        // in the caller so that no future sender can forget to.
        return array_values(array_filter(
            $this->sendableRowsForMassMail($memberId, $deskEmail),
            fn(MemberEmail $row): bool => !($this->bounces?->isBlocked($row->email) ?? false)
        ));
    }

    /**
     * Whether this member HAS addresses and every one of them is currently
     * blocked for bounces.
     *
     * **Asked only when the list above comes back empty**, and it exists
     * because « vide » has two causes that need opposite things from a
     * chef d'unité. The mass-mail freeze reported both as « Adresse
     * invalide », which sends somebody hunting for a typo in an address
     * that is perfectly well formed and worked until last month — when
     * what they need is the Rebonds page.
     *
     * The distinction became load-bearing the moment
     * {@see \Core\Mail\Feedback\Bounce\BounceStateRepository} learned to
     * recognise Desk addresses: before that a Desk-only member could never
     * be blocked, so this case could not arise. It can now, and it is the
     * commonest shape of member on the site.
     *
     * False when the member has no address at all — that is the OTHER
     * cause, and it keeps its own wording.
     */
    public function everyAddressIsBlockedForMassMail(int $memberId, ?string $deskEmail): bool
    {
        $rows = $this->sendableRowsForMassMail($memberId, $deskEmail);
        if ($rows === []) {
            return false;
        }

        foreach ($rows as $row) {
            if (!($this->bounces?->isBlocked($row->email) ?? false)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Every address a mailing could use for this member, BEFORE the bounce
     * filter — the Desk address (lazily given its override row) and the
     * valid secondary ones.
     *
     * @return MemberEmail[]
     */
    private function sendableRowsForMassMail(int $memberId, ?string $deskEmail): array
    {
        $addresses = [];

        $deskRowId = null;
        if ($deskEmail !== null && $deskEmail !== '') {
            $deskRow = $this->asDeskAddress($this->repository->findOrCreateDeskOverride($memberId, $deskEmail));
            $deskRowId = $deskRow->id;
            if ($deskRow->isValid()) {
                $addresses[] = $deskRow;
            }
        }

        foreach ($this->repository->findValidByMember($memberId) as $row) {
            if ($row->id !== $deskRowId) {
                $addresses[] = $row;
            }
        }

        return $addresses;
    }

    /**
     * Record and notify an address-wide group-mail unsubscribe. The module
     * owns consent and calls this only for a newly inserted suppression,
     * inside its transaction. Member address validity and login are unchanged.
     * Looking up the address rather than a delivery's member_email_id also
     * finds members reached first through a contact group or a free address.
     *
     * @param (callable(callable): void)|null $deferNotification Queue until the owning transaction commits.
     */
    public function unsubscribe(string $email, ?callable $deferNotification = null): void
    {
        $email = mb_strtolower(trim($email));
        $rows = $this->repository->findAllByEmail($email);
        $currentYear = $this->scoutYearResolver?->getCurrentPublicYear() ?? $this->scoutYearService->getCurrentYear();
        $affectedMemberNames = [];
        foreach ($rows as $index => $row) {
            $profile = $this->memberService->findProfileByMemberAndYear($row->memberId, (int) $currentYear['id']);
            $atDeskAddress = mb_strtolower(trim($profile->email ?? '')) === $email;
            // Desk overrides survive imports, so only the current profile proves this address's link.
            // An unconfirmed row is proven the same way, and only that way (issue #2143): the
            // mailing now reaches the member through it.
            if (($row->isDeskSourced() || !$this->controlIsProven($row)) && !$atDeskAddress) {
                unset($rows[$index]);
                continue;
            }
            $this->journalService->log(
                'core',
                'member_email_unsubscribed',
                'info',
                'Adresse email désinscrite des emails groupés',
                ['member_id' => $row->memberId, 'member_email_id' => $row->id],
                null
            );

            if ($profile !== null) {
                $affectedMemberNames[$row->memberId] = trim(
                    TextNormalizerService::normalizeName($profile->firstName)
                        . ' '
                        . TextNormalizerService::normalizeName($profile->lastName)
                );
            }
        }

        // A contact or free-address message may precede the first member
        // freeze, so a Desk address need not have its lazy override row yet.
        foreach ($this->memberService->getLinkedMembers($email, (int) $currentYear['id']) as $profile) {
            if (mb_strtolower(trim($profile->email ?? '')) !== $email) {
                continue;
            }
            $affectedMemberNames[$profile->memberId] = trim(
                TextNormalizerService::normalizeName($profile->firstName)
                    . ' '
                    . TextNormalizerService::normalizeName($profile->lastName)
            );
        }

        $notify = function () use ($email, $affectedMemberNames, $rows): void {
            $this->sendUnsubscribeNotifications(
                $email,
                array_values($affectedMemberNames),
                $rows !== [] || $affectedMemberNames !== []
            );
        };
        if ($deferNotification !== null) {
            $deferNotification($notify);
        } else {
            $notify();
        }
    }

    /**
     * The row standing at the member's Desk address, read as that imported
     * address (issue #2143). It can be a `manual` one — the address typed by
     * hand before addEmail() refused it, or a secondary address a later
     * import made the Desk one — and a confirmation that one is still
     * waiting for holds nothing back: Desk already vouches for the address.
     * A deactivated row stays deactivated. Nothing is written: should Desk
     * change the address again, the row is a secondary address as before.
     */
    private function asDeskAddress(MemberEmail $row): MemberEmail
    {
        if ($row->isDeskSourced()) {
            return $row;
        }

        return new MemberEmail(
            id: $row->id,
            memberId: $row->memberId,
            email: $row->email,
            source: MemberEmail::SOURCE_DESK,
            status: $row->isPending() ? MemberEmail::STATUS_VALID : $row->status,
            confirmationTokenHash: null,
            confirmationExpiresAt: null,
            lastConfirmationSentAt: null,
            confirmedAt: $row->confirmedAt,
            deactivatedAt: $row->deactivatedAt,
            createdAt: $row->createdAt
        );
    }

    private function virtualDeskRow(int $memberId, string $deskEmail): MemberEmail
    {
        $now = new \DateTimeImmutable();
        return new MemberEmail(
            id: 0,
            memberId: $memberId,
            email: $deskEmail,
            source: MemberEmail::SOURCE_DESK,
            status: MemberEmail::STATUS_VALID,
            confirmationTokenHash: null,
            confirmationExpiresAt: null,
            lastConfirmationSentAt: null,
            confirmedAt: null,
            deactivatedAt: null,
            createdAt: $now
        );
    }

    /**
     * Member page display only (the real enforcement is
     * resendConfirmation()'s own isCooldownElapsed() check) — minutes
     * left before "Renvoyer" becomes available again, 0 once it is.
     */
    public function resendCooldownRemainingMinutes(MemberEmail $row): int
    {
        if ($this->isCooldownElapsed($row)) {
            return 0;
        }

        \assert($row->lastConfirmationSentAt !== null);
        $cooldownEnd = $row->lastConfirmationSentAt->modify('+' . self::RESEND_COOLDOWN_MINUTES . ' minutes');
        $remainingSeconds = $cooldownEnd->getTimestamp() - (new \DateTimeImmutable())->getTimestamp();

        return (int) max(1, ceil($remainingSeconds / 60));
    }

    private function isCooldownElapsed(MemberEmail $row): bool
    {
        if ($row->lastConfirmationSentAt === null) {
            return true;
        }

        $cooldownEnd = $row->lastConfirmationSentAt->modify('+' . self::RESEND_COOLDOWN_MINUTES . ' minutes');
        return new \DateTimeImmutable() >= $cooldownEnd;
    }

    /**
     * Counts one confirmation e-mail about to leave, or refuses it.
     *
     * @throws MemberEmailException once the account has spent its budget for this member
     */
    private function claimConfirmation(int $memberId, ?int $actorId): void
    {
        if ($this->actions === null || $actorId === null) {
            return;
        }
        $claimed = $this->actions->claim(
            'member_email.confirmation:' . $memberId,
            $actorId,
            self::CONFIRMATIONS_PER_WINDOW,
            self::CONFIRMATION_WINDOW_HOURS * 60
        );
        if (!$claimed) {
            throw new MemberEmailException(
                'Trop d\'emails de confirmation ont été envoyés pour ce membre : réessayez dans '
                . self::CONFIRMATION_WINDOW_HOURS . ' heures.'
            );
        }
    }

    private function regenerateAndSendConfirmation(MemberEmail $row, ?int $actorId): void
    {
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = password_hash($rawToken, PASSWORD_DEFAULT);
        $expiresAt = new \DateTimeImmutable('+' . self::CONFIRMATION_EXPIRY_HOURS . ' hours');

        $this->repository->refreshConfirmation($row->id, $tokenHash, $expiresAt);
        $this->sendConfirmationEmail($row->id, $row->memberId, $row->email, $rawToken, $actorId);
    }

    /**
     * Whose fiche the address was added to, as the confirmation names it
     * (issue #1765): « l'adresse ajoutée pour Camille ». A message that
     * asks a stranger to confirm « votre adresse » without saying for whom
     * is the shape of a phishing kit. The first name of the current year's
     * fiche; « un membre » when there is none, so the subject still reads.
     */
    private function confirmationNameOf(int $memberId): string
    {
        $year = $this->scoutYearResolver?->getCurrentPublicYear() ?? $this->scoutYearService->getCurrentYear();
        $profile = $this->memberService->findProfileByMemberAndYear($memberId, (int) $year['id']);
        $firstName = $profile !== null ? trim($profile->firstName) : '';

        return $firstName !== '' ? $firstName : 'un membre';
    }

    /**
     * @throws MailException on a send failure — journaled first (with the
     *         technical reason, e.g. "SMTP connect() failed", so a
     *         misconfigured mail transport is actually diagnosable from
     *         the journal instead of just a generic flash message) then
     *         rethrown so the caller's existing "row kept, retry with
     *         Renvoyer" handling is unaffected. $to is stripped out of the
     *         logged reason even though PHPMailer's ErrorInfo rarely
     *         includes it, since SECURITY.md §11 bars personal data from
     *         journal entries unconditionally.
     */
    private function sendConfirmationEmail(
        int $emailId,
        int $memberId,
        string $to,
        string $rawToken,
        ?int $actorId
    ): void
    {
        $confirmUrl = rtrim($this->baseUrl, '/') . "/members/emails/confirm/{$emailId}?token={$rawToken}";
        $context = [
            'site_name' => $this->siteName,
            'member_name' => $this->confirmationNameOf($memberId),
            'confirm_url' => $confirmUrl,
            'expiry_hours' => self::CONFIRMATION_EXPIRY_HOURS,
        ];

        // Declared `editable: false` (Core\Mail\Template) — an address
        // confirmation an administrator could reword is a way to lock
        // somebody out — so this always renders the shipped template. It
        // goes through the renderer anyway so there is one rendering path.
        $email = $this->emailTemplateRenderer->render('member_email_confirmation', $context);

        try {
            $this->mailService->send(
                to: $to,
                subject: $email->subject,
                bodyHtml: $email->bodyHtml,
                bodyText: $email->bodyText,
                // The authentication lane (#1831, D5): a confirmed address
                // becomes one that can sign in.
                purpose: MailPurpose::AccountAccess
            );
        } catch (MailException $e) {
            $reason = str_replace($to, '[adresse]', $e->getMessage());
            $this->journalService->log(
                'core',
                'member_email_confirmation_send_failed',
                'error',
                "Échec de l'envoi de l'email de confirmation d'une adresse email secondaire",
                ['member_id' => $memberId, 'member_email_id' => $emailId, 'error' => $reason],
                $actorId
            );
            throw $e;
        }
    }

    /**
     * Two best-effort emails (a send failure must never undo the
     * unsubscribe itself, which has already happened by the time this
     * runs): one to the Staff d'U section's configured address, flagging
     * that linked member(s) no longer receive group mail at this address,
     * and one to the address itself confirming how to restore consent.
     * A purely external address receives only its own confirmation.
     *
     * @param string[] $affectedMemberNames
     */
    private function sendUnsubscribeNotifications(
        string $unsubscribedEmail,
        array $affectedMemberNames,
        bool $hasLinkedMembers
    ): void {
        // Joined here rather than looped in the templates: `member_names`
        // is a DECLARED variable (Core\Mail\Template\EmailTemplateRegistry)
        // and a customised body substitutes plain strings, so a list would
        // simply vanish from the message the day a unit reworded it.
        $context = [
            'site_name' => $this->siteName,
            'unsubscribed_email' => $unsubscribedEmail,
            'member_names' => implode(', ', $affectedMemberNames),
        ];

        $staffduSection = $this->sectionService->findByDeskCode(UnitStaffSectionService::DESK_CODE);
        $staffduEmail = $staffduSection['email'] ?? null;
        if ($hasLinkedMembers && $staffduEmail !== null && $staffduEmail !== '') {
            $staffduEmailMessage = $this->emailTemplateRenderer->render('member_email_unsubscribe_staffdu', $context);

            try {
                $this->mailService->send(
                    to: $staffduEmail,
                    subject: $staffduEmailMessage->subject,
                    bodyHtml: $staffduEmailMessage->bodyHtml,
                    bodyText: $staffduEmailMessage->bodyText
                );
            } catch (MailException) {
                // Best-effort — the unsubscribe itself already succeeded.
            }
        }

        $confirmation = $this->emailTemplateRenderer->render(
            'member_email_unsubscribe_confirmation',
            $context + ['staffdu_email' => $staffduEmail ?? '']
        );

        try {
            $this->mailService->send(
                to: $unsubscribedEmail,
                subject: $confirmation->subject,
                bodyHtml: $confirmation->bodyHtml,
                bodyText: $confirmation->bodyText
            );
        } catch (MailException) {
            // Best-effort, same reasoning.
        }
    }

    /**
     * The member's own Desk address, for the one id that has no row.
     *
     * The address comes from the caller — the controller reads it off the
     * member's profile — so « la sienne » is established by the profile
     * lookup and not by anything the browser sent.
     */
    private function requireOwnDeskEmail(int $memberId, ?string $deskEmail): string
    {
        if ($deskEmail === null || trim($deskEmail) === '') {
            throw new MemberEmailException('Adresse introuvable.');
        }

        return $deskEmail;
    }

    private function requireOwnRow(int $memberId, int $emailId): MemberEmail
    {
        $row = $this->repository->findById($emailId);
        if ($row === null || $row->memberId !== $memberId) {
            throw new MemberEmailException('Adresse introuvable.');
        }
        return $row;
    }

    /**
     * Ownership AND proof of control, for the two calls that read or
     * write state belonging to the mailbox rather than to the row.
     *
     * `requireOwnRow()` alone is the right guard for « renvoyer »,
     * « supprimer » and « réactiver », which touch nothing outside the
     * member's own row. It is NOT enough here: `addEmail()` accepts any
     * syntactically valid address as a `pending` row — deliberately, it
     * is the very act of claiming one — and the unique index is per
     * member, so naming an address that already belongs to somebody else
     * succeeds. Without this second test, that unproven claim would lift
     * a block the site placed on the real owner's failing mailbox, and
     * the site would resume writing to an address that refuses it.
     */
    private function requireProvenOwnRow(int $memberId, int $emailId): MemberEmail
    {
        $row = $this->requireOwnRow($memberId, $emailId);
        // A row at the member's current Desk address is proven by Desk's own
        // word, whoever typed it (issue #2143).
        if (!$this->controlIsProven($row)
            && !MemberService::isSameDeskAddress($row->email, $this->memberService->currentDeskEmailOf($memberId))
        ) {
            // Deliberately the same wording as an id that belongs to
            // nobody: « confirmez d'abord cette adresse » would answer,
            // to whoever asked, that the address exists elsewhere on the
            // site and is currently suspended.
            throw new MemberEmailException('Adresse introuvable.');
        }

        return $row;
    }

    /**
     * requireProvenOwnRow(), plus: a Desk-sourced row must carry the
     * member's CURRENT Desk address (issue #1539).
     *
     * A Desk-sourced row proves control by being Desk's word — but only
     * Desk's word of the year it was imported. Once Desk has replaced or
     * removed the address, the row stays until the next import deletes it
     * (StaleDeskEmailCleanup, issue #1100), and the mailbox it names is
     * the former holder's: lifting its block or undoing its unsubscribe
     * would act for somebody who is no longer this member's contact. The
     * page never lists such a row (listForMember()), so only a crafted or
     * stale request names its id; it is refused with the sentence id 0
     * gets in the same situation. A manual row keeps its own test,
     * confirmation, unchanged.
     */
    private function requireCurrentProvenOwnRow(int $memberId, int $emailId): MemberEmail
    {
        $row = $this->requireProvenOwnRow($memberId, $emailId);
        if (
            $row->isDeskSourced()
            && !MemberService::isSameDeskAddress($row->email, $this->memberService->currentDeskEmailOf($memberId))
        ) {
            throw new MemberEmailException(self::FORMER_DESK_ADDRESS_MESSAGE);
        }

        return $row;
    }

    /**
     * Has this member shown they can read this mailbox?
     *
     * Two ways, and only two. A Desk-sourced row was imported from the
     * registry rather than typed in here, so the address is Desk's word
     * and not the member's claim. Any other row counts once its
     * confirmation link has been followed — `confirmedAt`, not
     * `isValid()`: a subsequently inactive address was proven all the
     * same, and the member may still manage its group-mail consent.
     */
    private function controlIsProven(MemberEmail $row): bool
    {
        return $row->isDeskSourced() || $row->confirmedAt !== null;
    }
}
