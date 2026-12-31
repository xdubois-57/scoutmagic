<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

use Core\Config\AppClock;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Mail\Template\EmailTemplateRenderer;
use Core\Notification\NotificationService;

/**
 * Tells an account's holder that a way into their account was just added,
 * changed or removed (issue #1115, audit SEC-018) — a first password, a
 * new password, a passkey added or removed, a contact-synchronisation
 * device credential created, a device registered for push notifications —
 * and, since issue #1531, tells the people concerned when a secondary
 * address is added to a member's record or confirmed there
 * (reportToAddresses()) and every super admin when the super-admin right
 * is granted or withdrawn.
 *
 * Each of those used to happen in silence, so an attacker holding a
 * stolen session could give themselves a password or a passkey of their
 * own and keep the account after the session was gone, with nothing ever
 * reaching the real holder. The holder now hears about it three ways:
 *
 * - **an e-mail to the account's own address**, through the register
 *   (`account_security_change`, declared `editable: false` like the other
 *   authentication e-mails: a unit that reworded it into silence would
 *   switch the alarm off). It names what happened and when, and says what
 *   to do if it was not them. It never carries an IP address;
 * - **an in-app notification**, through NotificationService::notify()
 *   — the direct, untyped path, so there is no preference row anybody can
 *   switch it off with;
 * - **a `security` journal entry**, holding identifiers only — never the
 *   address, never a label somebody typed (SECURITY.md §11).
 *
 * **An alert never undoes or fails the action it reports.** The change has
 * already happened when this runs: a mail server being down must not turn
 * a password that was set into an error page. A failed e-mail or
 * notification is journaled as a warning, without anything personal, and
 * the caller carries on.
 */
class AccountSecurityAlertService
{
    public const TEMPLATE_ID = 'account_security_change';

    /**
     * At most this many « nouvel appareil de notification » alerts per
     * account in any PUSH_DEVICE_WINDOW_HOURS (issue #1531). Any public
     * HTTPS address is accepted as an endpoint, so a stolen session could
     * register hundreds and bury the one alert that mattered under them —
     * the mail-bomb MemberEmailService::MAX_MANUAL_EMAILS closes for
     * secondary addresses (audit M15). The holder is always told at least
     * once; past the budget the device is still registered, listed in
     * « Mon compte » and journaled, and the withheld alert is journaled.
     */
    public const PUSH_DEVICE_ALERTS_PER_WINDOW = 3;
    public const PUSH_DEVICE_WINDOW_HOURS = 24;

    /**
     * The connexion renforcée's switch (issue #2261): turned on and off by
     * a plain POST each, as often as a recent sign-in lasts, so its alerts
     * have a budget too — four in 24 hours per account, both directions
     * together, with the unit staff's two repeatable actions on it (issue
     * #2261, D9 and D16). Past it the change is still journaled, only the
     * e-mail and the notification are withheld (`strong_auth_alert_suppressed`). Same
     * slot store as the devices', under its own kind; without one, sent.
     */
    public const STRONG_AUTH_ALERTS_PER_WINDOW = 4;
    public const STRONG_AUTH_WINDOW_HOURS = 24;

    /**
     * The budget's atomic store (issue #1531). Without it — a test, a
     * caller that wires none — the budget falls back to counting
     * `push_device_alert_sent` journal lines, which is exact only under
     * PushDeviceRegistration's lock.
     */
    private ?SecurityAlertSlotRepository $pushDeviceAlertSlots = null;

    public function setPushDeviceAlertSlots(SecurityAlertSlotRepository $slots): void
    {
        $this->pushDeviceAlertSlots = $slots;
    }

    public function __construct(
        private UserAccountRepository $userAccounts,
        private MailService $mailService,
        private EmailTemplateRenderer $renderer,
        private string $siteName,
        private string $baseUrl,
        // Trailing and optional, like every other late collaborator in
        // this codebase: without a journal nothing is recorded, without a
        // notification centre only the e-mail goes out.
        private ?JournalService $journal = null,
        private ?NotificationService $notifications = null
    ) {
    }

    /**
     * Report $change on account $userAccountId. $credentialId is the
     * passkey's or device credential's row id (journaled — an identifier,
     * never personal); $credentialLabel is the name its holder gave it,
     * shown to that holder in the e-mail and nowhere else.
     *
     * Never throws, whatever fails inside: see the class docblock.
     *
     * @return bool whether the holder was actually reached — the e-mail
     *         handed to the transport, or the in-app notification written
     */
    public function report(
        int $userAccountId,
        AccountSecurityChange $change,
        ?int $credentialId = null,
        ?string $credentialLabel = null
    ): bool {
        $entry = $change->journalEntry();
        if ($entry !== null) {
            try {
                $this->journal?->log(
                    'core',
                    $entry['action'],
                    'security',
                    $entry['description'],
                    $credentialId !== null ? ['credential_id' => $credentialId] : [],
                    $userAccountId
                );
            } catch (\Throwable) {
                // The change has happened; throwing now would only turn it
                // into an error page — or, for a device credential, lose
                // the one copy of its secret — without filling the gap.
            }
        }

        // Two staff actions count with the switch: ticking and unticking a
        // role (D9), and « Réinitialiser le mot de passe » (D16), whose
        // second press has nothing left to take but would still e-mail.
        $isSwitch = $change === AccountSecurityChange::StrongAuthEnabled
            || $change === AccountSecurityChange::StrongAuthDisabled
            || $change === AccountSecurityChange::StrongAuthNoLongerRequired
            || $change === AccountSecurityChange::PasswordResetByStaff;
        if ($isSwitch && !$this->claimStrongAuthSwitchSlot($userAccountId)) {
            return false;
        }

        $emailed = false;
        try {
            $emailed = $this->sendEmail($userAccountId, $change, $credentialLabel);
        } catch (\Throwable) {
            $this->journalFailure($userAccountId, $change, 'email');
        }

        $notified = $this->notify($userAccountId, $change);

        return $emailed || $notified;
    }

    /**
     * Report a notification device new to the account — within the
     * budget above (issue #1531). The budget counts alerts that actually
     * REACHED the holder, each journaled `push_device_alert_sent`: a send
     * that failed, or an account with neither an address nor a
     * notification centre to reach, spends nothing, so the next new device
     * tries again. Past the budget, `push_device_alert_suppressed` is
     * journaled instead (counts only).
     *
     * $serialised says whether the caller holds the account's registration
     * lock (Core\Notification\PushDeviceRegistration), so that the count
     * read here includes every decision taken before. Without it, two
     * registrations side by side could both read the same count: the alert
     * is then sent only while none has been sent in the window — the
     * holder is told at least once, and a burst that defeats the lock is
     * not announced in full.
     *
     * Without a journal, or when it cannot be read, the alert is sent: a
     * missing counter must never silence the first warning.
     *
     * @return bool whether the holder was reached
     */
    public function reportNewPushDevice(int $userAccountId, ?string $deviceLabel, bool $serialised = true): bool
    {
        if ($this->pushDeviceAlertSlots !== null) {
            return $this->reportNewPushDeviceInASlot($userAccountId, $deviceLabel);
        }

        $alreadySent = 0;
        $since = (new \DateTimeImmutable('-' . self::PUSH_DEVICE_WINDOW_HOURS . ' hours'))->format('Y-m-d H:i:s');
        try {
            $alreadySent = $this->journal?->countForAccountSince(
                'core',
                'push_device_alert_sent',
                $userAccountId,
                $since
            ) ?? 0;
        } catch (\Throwable) {
            $alreadySent = 0;
        }

        $limit = $serialised ? self::PUSH_DEVICE_ALERTS_PER_WINDOW : 1;
        if ($alreadySent >= $limit) {
            try {
                $this->journal?->log(
                    'core',
                    'push_device_alert_suppressed',
                    'warning',
                    'Alerte « nouvel appareil de notification » non envoyée : plafond atteint pour ce compte',
                    [
                        'alerts_sent' => $alreadySent,
                        'limit' => self::PUSH_DEVICE_ALERTS_PER_WINDOW,
                        'window_hours' => self::PUSH_DEVICE_WINDOW_HOURS,
                        'serialised' => $serialised,
                    ],
                    $userAccountId
                );
            } catch (\Throwable) {
                // Nothing to report it to; the device stays registered.
            }

            return false;
        }

        if (!$this->report($userAccountId, AccountSecurityChange::PushDeviceAdded, null, $deviceLabel)) {
            return false;
        }
        $this->journalPushDeviceAlertSent($userAccountId);

        return true;
    }

    /**
     * The budget as slots (SecurityAlertSlotRepository): the decision
     * is the claim itself, one statement, so registrations racing each
     * other — with or without the per-account lock — never send more than
     * PUSH_DEVICE_ALERTS_PER_WINDOW in a window, and the first claimant
     * always sends. A claim whose alert did not reach the holder is given
     * back. A slot store that fails is answered like a missing counter:
     * the alert is sent.
     */
    private function reportNewPushDeviceInASlot(int $userAccountId, ?string $deviceLabel): bool
    {
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $windowStart = (new \DateTimeImmutable('-' . self::PUSH_DEVICE_WINDOW_HOURS . ' hours'))
            ->format('Y-m-d H:i:s');
        $claimed = 0;
        try {
            $claimed = $this->pushDeviceAlertSlots?->claim(
                $userAccountId,
                SecurityAlertSlotRepository::KIND_PUSH_DEVICE,
                self::PUSH_DEVICE_ALERTS_PER_WINDOW,
                $windowStart,
                $now
            );
        } catch (\Throwable $error) {
            // Fail open, deliberately, and say so: a broken slot table must
            // never silence the holder's security alert, but the cap does
            // not hold while it is broken, which somebody must hear about.
            $claimed = 0;
            $this->journalSlotFailure(SecurityAlertSlotRepository::KIND_PUSH_DEVICE, $userAccountId, $error);
        }

        if ($claimed === null) {
            try {
                $this->journal?->log(
                    'core',
                    'push_device_alert_suppressed',
                    'warning',
                    'Alerte « nouvel appareil de notification » non envoyée : plafond atteint pour ce compte',
                    [
                        'alerts_sent' => self::PUSH_DEVICE_ALERTS_PER_WINDOW,
                        'limit' => self::PUSH_DEVICE_ALERTS_PER_WINDOW,
                        'window_hours' => self::PUSH_DEVICE_WINDOW_HOURS,
                    ],
                    $userAccountId
                );
            } catch (\Throwable) {
                // Nothing to report it to; the device stays registered.
            }

            return false;
        }

        if (!$this->report($userAccountId, AccountSecurityChange::PushDeviceAdded, null, $deviceLabel)) {
            if ($claimed > 0) {
                try {
                    $this->pushDeviceAlertSlots?->release(
                        $userAccountId,
                        SecurityAlertSlotRepository::KIND_PUSH_DEVICE,
                        $claimed,
                        $now
                    );
                } catch (\Throwable) {
                    // The slot stays spent: one alert fewer, never one more.
                }
            }

            return false;
        }
        $this->journalPushDeviceAlertSent($userAccountId);

        return true;
    }

    /**
     * Whether the switch's alert may go: a slot claimed, or no slot store
     * at all, or a store that failed (fail open, journaled — a broken table
     * must never silence the holder). Past the budget, journaled.
     */
    private function claimStrongAuthSwitchSlot(int $userAccountId): bool
    {
        if ($this->pushDeviceAlertSlots === null) {
            return true;
        }
        try {
            $claimed = $this->pushDeviceAlertSlots->claim(
                $userAccountId,
                SecurityAlertSlotRepository::KIND_STRONG_AUTH_SWITCH,
                self::STRONG_AUTH_ALERTS_PER_WINDOW,
                (new \DateTimeImmutable('-' . self::STRONG_AUTH_WINDOW_HOURS . ' hours'))->format('Y-m-d H:i:s'),
                (new \DateTimeImmutable())->format('Y-m-d H:i:s')
            );
        } catch (\Throwable $error) {
            $this->journalSlotFailure(SecurityAlertSlotRepository::KIND_STRONG_AUTH_SWITCH, $userAccountId, $error);

            return true;
        }
        if ($claimed !== null) {
            return true;
        }
        try {
            $this->journal?->log(
                'core',
                'strong_auth_alert_suppressed',
                'warning',
                'Alerte « connexion renforcée » non envoyée : plafond atteint pour ce compte',
                ['limit' => self::STRONG_AUTH_ALERTS_PER_WINDOW, 'window_hours' => self::STRONG_AUTH_WINDOW_HOURS],
                $userAccountId
            );
        } catch (\Throwable) {
            // Nothing to report it to; the switch has moved, and is journaled.
        }

        return false;
    }

    /**
     * The slot store failed and the alert goes out unbudgeted: journaled
     * (`security_alert_slot_failed`, `warning`), identifiers and the
     * exception's class only.
     */
    private function journalSlotFailure(string $kind, int $userAccountId, \Throwable $error): void
    {
        try {
            $this->journal?->log(
                'core',
                'security_alert_slot_failed',
                'warning',
                'Plafond des alertes de sécurité illisible : alerte envoyée sans réservation',
                ['kind' => $kind, 'user_account_id' => $userAccountId, 'error_class' => $error::class],
                $userAccountId
            );
        } catch (\Throwable) {
            // Nothing left to report it to; the alert still goes out.
        }
    }

    private function journalPushDeviceAlertSent(int $userAccountId): void
    {
        try {
            $this->journal?->log(
                'core',
                'push_device_alert_sent',
                'info',
                'Alerte « nouvel appareil de notification » envoyée au titulaire du compte',
                [],
                $userAccountId
            );
        } catch (\Throwable) {
            // A record only: the budget is the slots, or, without them,
            // uncounted — the next one is sent too, never the other way round.
        }
    }

    /**
     * Report $change to a list of ADDRESSES rather than to one account
     * (issue #1531): a secondary address added to a member's record, or
     * confirmed there, concerns everybody who can sign in as that member
     * — the member's current addresses, whether or not each has ever
     * signed in and so has an account — and the account that acted, which
     * is not one of them under a temporary member addition (SECURITY.md
     * §32).
     *
     * Each address gets the e-mail once, whatever its case or how many
     * times it is listed. The account that acted, when there is one, gets
     * the e-mail at its own address and the in-app notification; nobody
     * else gets a notification, since an address is not an account.
     * $detail is shown in the e-mail (the new address, for instance) and
     * nowhere else. No journal entry: the action journals itself (see
     * AccountSecurityChange::journalEntry()).
     *
     * Never throws, whatever fails inside: see the class docblock.
     *
     * @param list<string> $addresses
     */
    public function reportToAddresses(
        array $addresses,
        ?int $actorAccountId,
        AccountSecurityChange $change,
        ?string $detail = null,
        ?string $reviewPath = null
    ): void {
        $actorEmail = null;
        if ($actorAccountId !== null) {
            try {
                $actorEmail = $this->userAccounts->findById($actorAccountId)?->email;
            } catch (\Throwable) {
                $actorEmail = null;
            }
        }

        $recipients = [];
        foreach ([...$addresses, $actorEmail ?? ''] as $address) {
            $normalized = strtolower(trim($address));
            if ($normalized !== '' && !in_array($normalized, $recipients, true)) {
                $recipients[] = $normalized;
            }
        }

        foreach ($recipients as $recipient) {
            try {
                $this->sendEmailTo($recipient, $change, $detail, $reviewPath);
            } catch (\Throwable) {
                $this->journalFailure($actorAccountId, $change, 'email');
            }
        }

        if ($actorAccountId !== null) {
            $this->notify($actorAccountId, $change, $reviewPath);
        }
    }

    /** @return bool whether the notification was written */
    private function notify(int $userAccountId, AccountSecurityChange $change, ?string $reviewPath = null): bool
    {
        if ($this->notifications === null) {
            return false;
        }
        try {
            $this->notifications->notify(
                $userAccountId,
                // What changed, not an alarm (issue #1765): a member who
                // turned on e-mail for this type gets it as the subject.
                $change->subject(),
                $change->label() . '. ' . $change->advice(),
                $reviewPath ?? $change->reviewPath()
            );

            return true;
        } catch (\Throwable) {
            $this->journalFailure($userAccountId, $change, 'notification');

            return false;
        }
    }

    /** @return bool whether an e-mail was handed to the transport */
    private function sendEmail(int $userAccountId, AccountSecurityChange $change, ?string $credentialLabel): bool
    {
        $account = $this->userAccounts->findById($userAccountId);
        if ($account === null || $account->email === '') {
            return false;
        }

        $this->sendEmailTo($account->email, $change, $credentialLabel);

        return true;
    }

    private function sendEmailTo(
        string $to,
        AccountSecurityChange $change,
        ?string $credentialLabel,
        ?string $reviewPath = null
    ): void {
        $baseUrl = rtrim($this->baseUrl, '/');
        $detail = trim((string) $credentialLabel);
        $email = $this->renderer->render(self::TEMPLATE_ID, [
            'site_name' => $this->siteName,
            // One subject per change, never an alarm (issue #1765).
            'change_subject' => $change->subject(),
            'change_label' => $change->label(),
            // The site's own time zone, whatever the server's: the holder
            // compares it with what they were doing at that moment.
            'changed_at' => AppClock::now()->format('d/m/Y à H:i'),
            'credential_label' => $detail,
            'detail_label' => $detail !== '' ? ($change->detailLabel() ?? '') : '',
            // Written out, never a link (issue #1765): a security message
            // that sends the reader to reset a password through a link is
            // the shape of account phishing. They go to the site themselves.
            'site_address' => \Core\Mail\Template\EmailFrame::displayAddress($baseUrl),
            'account_url' => $baseUrl . ($reviewPath ?? $change->reviewPath()),
            'review_page' => match (true) {
                $change->concernsSuperAdmins() => 'la page « Comptes superadmin »',
                $change->concernsRequest() => 'la page de suivi de votre demande',
                default => '« Mon compte »',
            },
        ]);

        $this->mailService->send(
            to: $to,
            subject: $email->subject,
            bodyHtml: $email->bodyHtml,
            bodyText: $email->bodyText
        );
    }

    /**
     * Never more than which alert and which channel: the reason is
     * MailService's to journal (it does), and the address is personal.
     */
    private function journalFailure(?int $userAccountId, AccountSecurityChange $change, string $channel): void
    {
        try {
            $this->journal?->log(
                'core',
                'account_security_alert_failed',
                'warning',
                $channel === 'email'
                    ? 'Alerte de sécurité non envoyée par email au titulaire du compte'
                    : 'Alerte de sécurité non notifiée au titulaire du compte',
                ['change' => $change->value, 'channel' => $channel],
                $userAccountId
            );
        } catch (\Throwable) {
            // Nothing left to report it to; the action itself stands.
        }
    }
}
