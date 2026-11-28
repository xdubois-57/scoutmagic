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
     */
    public function report(
        int $userAccountId,
        AccountSecurityChange $change,
        ?int $credentialId = null,
        ?string $credentialLabel = null
    ): void {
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

        try {
            $this->sendEmail($userAccountId, $change, $credentialLabel);
        } catch (\Throwable) {
            $this->journalFailure($userAccountId, $change, 'email');
        }

        $this->notify($userAccountId, $change);
    }

    /**
     * Report a notification device new to the account — within the
     * budget above. Called AFTER the registration has been journaled
     * (`push_subscription_created` at level `security`, which only a new
     * device gets — Core\Http\Controller\PushSubscriptionController): the
     * journal is the counter. Alerts sent in the window are the new
     * devices journaled in it, this one excepted, minus those whose alert
     * was withheld (`push_device_alert_suppressed`). Without a journal, or
     * when it cannot be read, the alert is sent: a missing counter must
     * never silence the first warning.
     *
     * @return bool whether the alert was sent
     */
    public function reportNewPushDevice(int $userAccountId, ?string $deviceLabel): bool
    {
        $alreadySent = 0;
        $since = (new \DateTimeImmutable('-' . self::PUSH_DEVICE_WINDOW_HOURS . ' hours'))->format('Y-m-d H:i:s');
        try {
            if ($this->journal !== null) {
                $newDevices = $this->journal->countForAccountSince(
                    'core',
                    'push_subscription_created',
                    $userAccountId,
                    $since,
                    'security'
                );
                $suppressed = $this->journal->countForAccountSince(
                    'core',
                    'push_device_alert_suppressed',
                    $userAccountId,
                    $since
                );
                $alreadySent = max(0, $newDevices - 1 - $suppressed);
            }
        } catch (\Throwable) {
            $alreadySent = 0;
        }

        if ($alreadySent >= self::PUSH_DEVICE_ALERTS_PER_WINDOW) {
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
                    ],
                    $userAccountId
                );
            } catch (\Throwable) {
                // Nothing to report it to; the device stays registered.
            }

            return false;
        }

        $this->report($userAccountId, AccountSecurityChange::PushDeviceAdded, null, $deviceLabel);

        return true;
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
        ?string $detail = null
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
                $this->sendEmailTo($recipient, $change, $detail);
            } catch (\Throwable) {
                $this->journalFailure($actorAccountId, $change, 'email');
            }
        }

        if ($actorAccountId !== null) {
            $this->notify($actorAccountId, $change);
        }
    }

    private function notify(int $userAccountId, AccountSecurityChange $change): void
    {
        try {
            $this->notifications?->notify(
                $userAccountId,
                'Alerte de sécurité',
                $change->label() . '. ' . $change->advice(),
                $change->reviewPath()
            );
        } catch (\Throwable) {
            $this->journalFailure($userAccountId, $change, 'notification');
        }
    }

    private function sendEmail(int $userAccountId, AccountSecurityChange $change, ?string $credentialLabel): void
    {
        $account = $this->userAccounts->findById($userAccountId);
        if ($account === null || $account->email === '') {
            return;
        }

        $this->sendEmailTo($account->email, $change, $credentialLabel);
    }

    private function sendEmailTo(string $to, AccountSecurityChange $change, ?string $credentialLabel): void
    {
        $baseUrl = rtrim($this->baseUrl, '/');
        $email = $this->renderer->render(self::TEMPLATE_ID, [
            'site_name' => $this->siteName,
            'change_label' => $change->label(),
            // The site's own time zone, whatever the server's: the holder
            // compares it with what they were doing at that moment.
            'changed_at' => AppClock::now()->format('d/m/Y à H:i'),
            'credential_label' => trim((string) $credentialLabel),
            'login_url' => $baseUrl . '/login',
            'account_url' => $baseUrl . $change->reviewPath(),
            'review_page' => $change->concernsSuperAdmins() ? 'la page « Comptes superadmin »' : '« Mon compte »',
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
