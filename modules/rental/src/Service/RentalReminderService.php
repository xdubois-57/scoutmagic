<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Service;

use Core\Journal\JournalService;
use Core\Member\MemberAccountResolver;
use Core\Config\SettingService;
use Core\Notification\NotificationService;
use Modules\Rental\Booking\BookingMilestones;
use Modules\Rental\Payment\HandTickedPayments;
use Modules\Rental\Reminder\DueReminder;
use Modules\Rental\Reminder\ReminderKind;
use Modules\Rental\Reminder\ReminderPlanner;
use Modules\Rental\Reminder\ReminderSchedule;
use Modules\Rental\Repository\RentalAsset;
use Modules\Rental\Repository\RentalAssetManagerRepository;
use Modules\Rental\Repository\RentalAssetReminderRepository;
use Modules\Rental\Repository\RentalAssetRepository;
use Modules\Rental\Repository\RentalBookingRepository;
use Modules\Rental\Repository\RentalReminderRepository;

/**
 * Sending what `ReminderPlanner` says is due (§6.29).
 *
 * **Two channels that must never be confused**, and this class is the only
 * place that knows which is which:
 *
 * - The unit's own people get a `NotificationService::dispatch()`, which
 *   targets `user_accounts` and honours each person's channel settings.
 * - **The renter has no `user_account`**, so their one reminder — the
 *   practical-info email — goes out through `MailService`. Dispatching it
 *   as a notification would not fail; it would silently reach nobody, which
 *   is far worse.
 *
 * **Addressed, not broadcast.** A reminder about a hall goes to the people
 * who manage *that* hall, not to every manager in the unit — the ones who
 * cannot act on it would learn to ignore the channel, and the ones who can
 * would lose the signal in the noise.
 *
 * **No personal data leaves this class.** Titles and bodies name a booking
 * by its reference and an asset by its name, never a renter: a notification
 * lands in a push payload, a notification centre and possibly an email
 * subject, and none of those is a place for somebody's name (SECURITY.md
 * §5). The journal entries follow the same rule.
 */
class RentalReminderService
{
    private const MODULE = 'rental';

    public function __construct(
        private RentalBookingRepository $bookingRepository,
        private RentalAssetRepository $assetRepository,
        private RentalAssetManagerRepository $managerRepository,
        private RentalComplianceService $complianceService,
        private RentalReminderRepository $reminderRepository,
        private ReminderPlanner $planner,
        /** Every account of a manager is told (#2015). */
        private MemberAccountResolver $memberAccounts,
        private JournalService $journal,
        private ?NotificationService $notificationService = null,
        private ?RentalPaymentService $paymentService = null,
        private ?RentalDocumentService $documentService = null,
        private ?RentalStayService $stayService = null,
        private ?RentalBookingMailService $mailService = null,
        /**
         * What each asset changed about its reminders (§6.29). Optional so
         * the constructor stays additive; a null simply means every asset
         * runs on the unit's defaults, which is what an installation that
         * has never opened the screen does anyway.
         */
        private ?RentalAssetReminderRepository $assetReminderRepository = null,
        /**
         * The unit-wide defaults, one setting per reminder. Null falls back
         * to the values shipped in `ReminderKind::defaultDays()`.
         */
        private ?SettingService $settingService = null,
        /**
         * Who hears about an asset — the rule a new request uses too
         * (#708, IT-05). Null builds one with no Staff d'U fallback.
         */
        private ?ManagerRecipientResolver $recipientResolver = null,
        /**
         * The steps ticked by hand (#708, IT-14): a deposit paid in cash
         * must not go on being chased as « acompte non reçu ». Null reads
         * as no tick at all.
         */
        private ?\Modules\Rental\Repository\RentalMilestoneMarkRepository $markRepository = null,
        /**
         * Who the renter can call, for the practical-info email's « Vos
         * contacts sur place » (issue #1597). Both of these or neither: with
         * either missing the email goes without the block, as it always did.
         */
        private ?RentalManagerService $managerService = null,
        private ?\Core\Config\ScoutYearService $scoutYearService = null
    ) {
    }

    /**
     * The unit's defaults, read once per pass rather than per asset: twelve
     * settings times every hall, every morning, for numbers that cannot
     * change while the pass runs.
     *
     * @var array<string, int>|null
     */
    private ?array $unitDefaults = null;

    /**
     * Every asset's overrides, likewise read once.
     *
     * @var array<int, array<string, array{days: int|null, active: bool}>>|null
     */
    private ?array $overrides = null;

    private function scheduleFor(int $assetId): ReminderSchedule
    {
        if ($this->unitDefaults === null) {
            $defaults = [];
            foreach (ReminderKind::cases() as $kind) {
                // **`self::MODULE`, never a bare key.** `SettingService`
                // keys its cache on `($moduleId ?? '_core_') . '::' . $key`,
                // so an unscoped read looks under `_core_::` — a row this
                // module never writes. It does not fail: it returns null,
                // and every reminder quietly runs on its shipped value while
                // the « Rappels » screen shows the number the unit saved.
                // Every other setting this module reads passes the scope.
                $stored = $this->settingService?->get($kind->settingKey(), self::MODULE);
                // A setting somebody blanked, or one this installation has
                // never had, is the shipped value — never zero, which would
                // silently turn every delay into "today".
                if (is_string($stored) && trim($stored) !== '' && is_numeric(trim($stored))) {
                    $defaults[$kind->value] = max(0, (int) trim($stored));
                }
            }
            $this->unitDefaults = $defaults;
        }

        $this->overrides ??= $this->assetReminderRepository?->findAll() ?? [];

        return ReminderSchedule::of($this->unitDefaults, $this->overrides[$assetId] ?? []);
    }

    /**
     * The widest compliance window any asset is configured for.
     *
     * `RentalComplianceService::dueForReminder()` narrows the query by a
     * date, so it has to choose that date before it knows whose entries it
     * will get back. Asking for the most generous window and letting
     * `ReminderPlanner` reject what falls outside each asset's own is the
     * only order that works: the other way round, an asset configured for
     * ninety days would never even be offered the entries it cares about.
     *
     * The unit's own default counts too — it is what every asset without an
     * override uses.
     */
    private function widestComplianceWindow(): int
    {
        $this->overrides ??= $this->assetReminderRepository?->findAll() ?? [];

        $widest = $this->scheduleFor(0)->daysFor(ReminderKind::COMPLIANCE_EXPIRING);
        foreach (array_keys($this->overrides) as $assetId) {
            $widest = max($widest, $this->scheduleFor($assetId)->daysFor(ReminderKind::COMPLIANCE_EXPIRING));
        }

        return $widest;
    }

    /**
     * One pass over everything that could be due.
     *
     * @return int how many reminders actually went out
     */
    public function run(\DateTimeImmutable $today): int
    {
        // The module's daily pass also brings a debt written off at the
        // closure and paid since into the receivable (#2216, part B), so
        // that Finance stops offering it as a surplus. Never a reason for
        // the reminders not to go: a failure is journaled and retried.
        try {
            $this->paymentService?->collectAbandonedDebtsPaidLate();
        } catch (\Throwable $e) {
            $this->journal->log(
                'rental',
                'rental_abandoned_debt_pass_failed',
                'warning',
                'Report des dettes abandonnées payées après la clôture interrompu',
                ['error' => $e::class]
            );
        }

        return $this->runForBookings($today) + $this->runForCompliance($today);
    }

    private function runForBookings(\DateTimeImmutable $today): int
    {
        $assets = [];
        foreach ($this->assetRepository->findAll() as $asset) {
            $assets[$asset->id] = $asset;
        }

        if ($assets === []) {
            return 0;
        }

        $sent = 0;
        foreach ($this->bookingRepository->findAllForAssets(array_keys($assets)) as $booking) {
            $asset = $assets[$booking->assetId] ?? null;
            if ($asset === null) {
                continue;
            }

            // A step ticked by hand counts exactly like the site's own
            // answer (#708, IT-14): the reminder that chases it stops. Not
            // an inventory, which is signed and never ticked (#989, lot G):
            // a mark stored for one counts for nothing.
            $marks = $this->markRepository?->findForBooking($booking->id) ?? [];
            $ticked = array_keys($marks);
            $inventory = $this->inventoryState($booking);

            [$contractSent, $hasSignedCopy] = $this->contractState($booking->id, $ticked);
            $due = $this->planner->forBooking(
                $booking,
                $asset,
                self::withHandTicks($this->paymentStatus($booking, $asset), $marks),
                $inventory,
                $hasSignedCopy,
                in_array(BookingMilestones::FINAL_SETTLEMENT, $ticked, true)
                    || ($this->stayService?->settlementsFor($booking->id) ?? []) !== [],
                $today,
                $schedule = $this->scheduleFor($asset->id),
                $contractSent && !$hasSignedCopy
            );

            foreach ($due as $reminder) {
                if ($this->send($reminder, $booking->renterEmail, $today, $schedule)) {
                    $sent++;
                }
            }
        }

        return $sent;
    }

    /**
     * Whether the contract went out, and whether the renter's signed copy
     * came back (#708, IT-16) — a copy refused does not count, nor does
     * anything a newer contract replaced; a step ticked by hand counts like
     * the site's own answer (IT-14).
     *
     * @param list<string> $ticked
     * @return array{0: bool, 1: bool}
     */
    private function contractState(int $bookingId, array $ticked): array
    {
        $sent = in_array(BookingMilestones::CONTRACT_SENT, $ticked, true);
        $copy = in_array(BookingMilestones::SIGNED_COPY_RECEIVED, $ticked, true)
            || in_array(BookingMilestones::CONTRACT_COUNTERSIGNED, $ticked, true);

        foreach ($this->documentService?->forBooking($bookingId) ?? [] as $document) {
            // A replacement contract's paperwork belongs to its project
            // until the countersignature (#927, chantier §2.3).
            if (!$document->countsForTheBooking()) {
                continue;
            }
            if ($document->type === \Modules\Rental\Document\DocumentType::CONTRACT && $document->sentAt !== null) {
                $sent = true;
            }
            if ($document->type === \Modules\Rental\Document\DocumentType::SIGNED_CONTRACT
                || ($document->type === \Modules\Rental\Document\DocumentType::SIGNED_COPY && !$document->isRefused())
            ) {
                $copy = true;
            }
        }

        return [$sent, $copy];
    }

    private function runForCompliance(\DateTimeImmutable $today): int
    {
        $sent = 0;

        foreach ($this->complianceService->dueForReminder($today, $this->widestComplianceWindow()) as $item) {
            $asset = $this->assetRepository->findById($item->assetId);
            if ($asset === null) {
                continue;
            }

            $schedule = $this->scheduleFor($asset->id);
            $reminder = $this->planner->forComplianceItem($item, $asset, $today, $schedule);
            if ($reminder === null) {
                continue;
            }

            if ($this->send($reminder, null, $today, $schedule)) {
                // Stamped on the entry as well as in the sent table: the
                // entry's own stamp is what a manager sees on the page
                // ("last warned on…"), and the table is what stops a repeat.
                $this->complianceService->markReminded($item->id, $today);
                $sent++;
            }
        }

        return $sent;
    }

    /**
     * Claim the reminder, then send it down the right channel.
     *
     * Claiming first is deliberate: two scheduler ticks overlapping — which
     * shared hosting makes entirely possible when one run is slow — would
     * otherwise both find "not sent yet" and both send. The insert is the
     * compare-and-set, and the loser simply does nothing.
     */
    private function send(
        DueReminder $reminder,
        ?string $renterEmail,
        \DateTimeImmutable $today,
        ?ReminderSchedule $schedule = null
    ): bool {
        if (!$this->reminderRepository->claim(
            $reminder->subjectType(),
            $reminder->subjectId,
            $reminder->kind,
            $today,
            ($schedule ?? ReminderSchedule::shipped())->repeatAfterDaysFor($reminder->kind)
        )) {
            return false;
        }

        $delivered = $reminder->kind->isInternal()
            ? $this->dispatchInternal($reminder)
            : $this->mailRenter($reminder, $renterEmail);

        if (!$delivered) {
            // Nothing went out, so nothing has been said: release the claim
            // rather than leaving the reminder permanently suppressed by a
            // failure nobody saw. For one that repeats, this also drops the
            // record of the earlier sends — which is the right answer, not
            // a loss: the next pass says it again tomorrow rather than in a
            // week, and a send nobody received is not a send.
            $this->reminderRepository->forget($reminder->subjectType(), $reminder->subjectId, $reminder->kind);

            return false;
        }

        $this->journal->log(
            'rental',
            'rental_reminder_sent',
            'info',
            'Rappel envoyé : ' . $reminder->kind->label(),
            [
                'reminder' => $reminder->kind->value,
                'subject_type' => $reminder->subjectType(),
                'subject_id' => $reminder->subjectId,
            ]
        );

        return true;
    }

    private function dispatchInternal(DueReminder $reminder): bool
    {
        if ($this->notificationService === null || $reminder->assetId === null) {
            return false;
        }

        $recipients = $this->recipients()->recipientsFor($reminder->assetId, $reminder->kind->value);
        if ($recipients === []) {
            // Nobody on the asset nor on the Staff d'U with an account —
            // journaled by the resolver; there is nobody to notify.
            return false;
        }

        $this->notificationService->dispatch(
            $reminder->kind->notificationTypeId(),
            $recipients,
            [
                'title' => $reminder->title,
                'body' => $reminder->body,
                'url' => $reminder->url,
            ]
        );

        return true;
    }

    /**
     * The renter's own reminder — email, and only email (§6.29).
     */
    private function mailRenter(DueReminder $reminder, ?string $renterEmail): bool
    {
        if ($this->mailService === null || $renterEmail === null || $renterEmail === '') {
            return false;
        }

        $booking = $this->bookingRepository->findById($reminder->subjectId);
        $asset = $reminder->assetId !== null ? $this->assetRepository->findById($reminder->assetId) : null;
        if ($booking === null || $asset === null) {
            return false;
        }

        return match ($reminder->kind) {
            ReminderKind::SIGNED_COPY_DUE => $this->mailService->sendSignedCopyReminder(
                $booking,
                $asset,
                $this->bookingRepository->trackingTokenOf($booking->id)
            ),
            default => $this->mailService->sendPracticalInfo($booking, $asset, $this->renterContactsFor($asset)),
        };
    }

    /**
     * The managers the asset's renters may call — the ones flagged « contact
     * du locataire », named with their mobile first — for the current scout
     * year, as the booking's tracking page lists them (issue #1597). Nobody
     * when the lookup is not wired: the email then goes without the block.
     *
     * **A manager whose stored data cannot be read does not cost the renter
     * their reminder.** The practical-info email is said once, and the claim
     * is recorded before this runs: an exception here would leave it
     * recorded with nothing sent — suppressed for good — and stop the pass
     * at this reminder on every run. So the email goes without the block, as
     * it did before the contacts existed, and the journal says so (the
     * exception's class, never its message or a name — SECURITY.md §5).
     *
     * @return array<int, array{display_name: string, phone: ?string}>
     */
    private function renterContactsFor(RentalAsset $asset): array
    {
        if ($this->managerService === null || $this->scoutYearService === null) {
            return [];
        }

        try {
            return $this->managerService->listRenterContactsForAsset(
                $asset->id,
                (int) $this->scoutYearService->getCurrentYear()['id']
            );
        } catch (\Throwable $e) {
            $this->journal->log(
                self::MODULE,
                'rental_reminder_contacts_unreadable',
                'warning',
                'Contacts du locataire illisibles : l\'e-mail d\'informations pratiques part sans eux',
                ['asset_id' => $asset->id, 'error' => $e::class]
            );

            return [];
        }
    }

    private function recipients(): ManagerRecipientResolver
    {
        return $this->recipientResolver ??= new ManagerRecipientResolver(
            $this->managerRepository,
            $this->memberAccounts,
            $this->journal
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function paymentStatus(\Modules\Rental\Booking\RentalBooking $booking, RentalAsset $asset): array
    {
        // **Without Finance, nothing is said about money at all.** The
        // stored due dates survive its absence but the received amounts do
        // not, so a deposit that was paid would read as unpaid — and
        // telling a unit their renter has not paid when they have is worse
        // than saying nothing.
        if ($this->paymentService === null || !$this->paymentService->isAvailable()) {
            return ['enabled' => false];
        }

        return $this->paymentService->statusFor($booking, $this->paymentService->settingsFor($asset->id));
    }

    /**
     * @return array{arrival: bool, departure: bool}
     */
    private function inventoryState(\Modules\Rental\Booking\RentalBooking $booking): array
    {
        if ($this->stayService === null) {
            // Without the stay features there is no inventory to be
            // missing, so nothing is ever chased.
            return ['arrival' => true, 'departure' => true];
        }

        // Done means VALIDATED (#708, IT-17): a line filled in is not an
        // inventory the renter has been sent. An asset with nothing to
        // walk is no exception any more: its minimal inventory is signed
        // on the site too (#989, lot G), and chased like any other.
        $validations = $this->stayService->inventoryValidations($booking->id);

        return ['arrival' => isset($validations['arrival']), 'departure' => isset($validations['departure'])];
    }

    /**
     * The payment status as the reminders read it, with the money a
     * manager ticked by hand counted as received (#708, IT-14; #2216): the
     * amount stored with each tick, the same count the renter's page makes.
     * A step ticked before a price rise is chased again for the difference.
     *
     * @param array<string, mixed> $payment
     * @param array<string, array{marked_at: \DateTimeImmutable, marked_by_member_id: ?int}> $marks
     * @return array<string, mixed>
     */
    private static function withHandTicks(array $payment, array $marks): array
    {
        // The money ticked by hand counts as the renter's page counts it
        // (#2216): one rule, HandTickedPayments, for what is still due.
        $payment = HandTickedPayments::forRenter($payment);

        $returned = $marks[BookingMilestones::SECURITY_DEPOSIT_RETURNED] ?? null;
        if ($returned !== null) {
            $security = is_array($payment['security_deposit'] ?? null) ? $payment['security_deposit'] : [];
            $security['returned_at'] ??= $returned['marked_at']->format('Y-m-d');
            $payment['security_deposit'] = $security;
        }

        return $payment;
    }

    /**
     * Every notification type this module declares, for the manifest test
     * to check against — a reminder whose type is not declared throws at
     * dispatch time, which is a runtime failure for a code-level mistake.
     *
     * @return string[]
     */
    public static function declaredNotificationTypeIds(): array
    {
        return array_map(
            static fn(ReminderKind $kind) => $kind->notificationTypeId(),
            ReminderKind::internalCases()
        );
    }
}
