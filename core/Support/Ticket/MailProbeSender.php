<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Support\Ticket;

use Core\Config\SettingService;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Statistics\DestinationMatcher;
use Core\Statistics\StatisticsTransportInterface;

/**
 * Sends the diagnostic mail probes an installation's own mail
 * configuration is tested with (roadmap IT-27).
 *
 * **The point is the path, not the message.** « L'envoi a réussi » on the
 * Mail configuration page means PHPMailer handed the message to a relay;
 * it says nothing about SPF, DKIM, DMARC, a greylist adding forty
 * minutes, or a provider dropping the message silently. A probe answers
 * that, because the message is sent to somewhere that will say what
 * arrived and what the headers looked like when it did.
 *
 * **The receiver issues the key, this side only carries it.** Asking for
 * addresses and getting a key back is one call — `POST
 * /api/support/mail-probes`, the same bearer identity and the same guards
 * as a ticket, through the same transport, so the timeouts a page must
 * not exceed live in one place.
 *
 * **The prefix is the whole pitfall.** `MailService` prepends
 * `[{short_name}] ` to every subject, so a key anchored at the start of
 * the subject is a key the receiver never finds again. It is placed
 * inside the subject and matched with a word boundary on the other side
 * (`Modules\SupportDashboard\Service\MailProbeService::keyIn()`).
 *
 * **A failure per mailbox is not a failure of the run.** One address
 * refusing while two go out is exactly the kind of asymmetry the probe
 * exists to reveal, so a send that throws is counted and the loop
 * continues.
 */
class MailProbeSender
{
    /** When the last run was asked for — the local half of the rate limit. */
    public const LAST_SENT_AT_SETTING = 'support_last_mail_probe_at';
    /** The key of that run, so the page can name what to look for. */
    public const LAST_KEY_SETTING = 'support_last_mail_probe_key';


    /** No identity could be provisioned — `secrets.enc` is unavailable. */
    public const FAILURE_NO_IDENTITY = 'no_identity';
    /** The receiver never answered, or answered nothing readable. */
    public const FAILURE_UNREACHABLE = 'unreachable';
    /** It answered something this version cannot read. */
    public const FAILURE_MALFORMED_ANSWER = 'malformed_answer';
    /** It answered that it synchronises no mailbox at all. */
    public const FAILURE_NO_MAILBOX = 'no_mailbox';
    /**
     * The receiver refused because a run was asked for too recently.
     *
     * **Nothing on this side produces it any more.** Both halves of the
     * hourly limit are gone — see `send()` — and this is kept for the one
     * case that survives it: a receiver still running a version from
     * before the change, which answers `rate_limited` and whose answer
     * this side must still read rather than call malformed.
     */
    public const FAILURE_RATE_LIMITED = 'rate_limited';
    /** Every address refused — the local mail configuration is the suspect. */
    public const FAILURE_MAIL_REFUSED = 'mail_refused';
    /** It named addresses, and not one is at the receiver's own domain. */
    public const FAILURE_FOREIGN_ADDRESSES = 'foreign_addresses';

    /** A receiver has a few mailboxes; a longer list is not one (issue #1919). */
    public const MAX_ADDRESSES = 5;

    public function __construct(
        private SettingService $settingService,
        private TicketIdentityService $identityService,
        private StatisticsTransportInterface $transport,
        private MailService $mailService,
        private JournalService $journalService,
        private string $appVersion
    ) {
    }

    public function send(\DateTimeImmutable $now): MailProbeResult
    {
        // **No local hour to wait out.** This used to refuse a second run
        // inside an hour before travelling, matching what the receiver
        // enforced. Both are gone: a ticket now always carries a probe,
        // and the case the probe exists for — « mes e-mails ne partent
        // pas » — is exactly the one where somebody presses twice.
        $guard = $this->identityService->firstFailingGuard();
        if ($guard !== null) {
            return $this->refuse($guard);
        }

        $endpoint = $this->identityService->endpointFor(TicketIdentityService::MAIL_PROBE_PATH);
        if ($endpoint === null) {
            return $this->refuse(TicketIdentityService::GUARD_NO_DESTINATION);
        }

        $identity = $this->identityService->ensureIdentity();
        if ($identity === null) {
            return $this->refuse(self::FAILURE_NO_IDENTITY);
        }

        try {
            $response = $this->transport->post(
                $endpoint,
                (string) json_encode(['installation_id' => $identity->installationId]),
                $identity->secret,
                'ScoutMagic/' . $this->appVersion . ' (+mail-probe)'
            );
        } catch (\Throwable) {
            return $this->refuse(self::FAILURE_UNREACHABLE);
        }

        if (!$response->isSuccessful()) {
            return $this->refuse(self::FAILURE_UNREACHABLE);
        }

        $answer = json_decode((string) $response->body, true);
        if (!is_array($answer)) {
            return $this->refuse(self::FAILURE_MALFORMED_ANSWER);
        }

        $status = is_string($answer['status'] ?? null) ? (string) $answer['status'] : '';
        if ($status === 'rate_limited') {
            // Deliberately NOT recorded locally. The local stamp means
            // « this installation sent probes at T », and a refusal is
            // not a send: stamping it restarted the local hour from the
            // moment of the refusal, so pressing the button every few
            // minutes pushed the window ahead of itself and it never
            // reopened at all. The cost of not stamping is one round trip
            // per press inside the receiver's own window, which is what
            // the honest answer costs.
            return $this->refuse(self::FAILURE_RATE_LIMITED);
        }
        if ($status === 'unavailable') {
            return $this->refuse(self::FAILURE_NO_MAILBOX);
        }
        if ($status !== 'issued') {
            return $this->refuse(self::FAILURE_MALFORMED_ANSWER);
        }

        $key = is_string($answer['correlation_key'] ?? null) ? (string) $answer['correlation_key'] : '';
        $named = $this->addressesIn($answer['addresses'] ?? null);
        if ($key === '' || $named === []) {
            return $this->refuse(self::FAILURE_MALFORMED_ANSWER);
        }

        // The unit's own relay serves this list, on its own daily quota and
        // its own reputation, and the list comes from outside (issue #1919):
        // only the receiver's own domain, and only a few of them.
        $own = array_values(array_filter(
            $named,
            static fn (string $address): bool => DestinationMatcher::isAddressAt($address, $endpoint)
        ));
        if ($own === []) {
            return $this->refuse(self::FAILURE_FOREIGN_ADDRESSES);
        }
        $addresses = array_slice($own, 0, self::MAX_ADDRESSES);
        if (count($addresses) < count($named)) {
            $this->journalService->log(
                'core',
                'support_mail_probe_addresses_refused',
                'warning',
                'Sonde e-mail de diagnostic : des adresses demandées ont été écartées',
                // Counts, never the addresses: they are somebody's.
                [
                    'named' => count($named),
                    'foreign' => count($named) - count($own),
                    'over_ceiling' => count($own) - count($addresses),
                ]
            );
        }

        // Written before the first send: a key that was issued has to be
        // recoverable even if this request dies half-way through the
        // loop, and the rate limit has to hold from the moment the
        // receiver started expecting messages.
        $this->writeSetting(self::LAST_SENT_AT_SETTING, $now->format('Y-m-d H:i:s'));
        $this->writeSetting(self::LAST_KEY_SETTING, $key);

        $delivered = 0;
        foreach ($addresses as $address) {
            if ($this->deliver($address, $key)) {
                $delivered++;
            }
        }

        if ($delivered === 0) {
            // Nothing left, so there is nothing to remember. The stamp
            // held anyway, and that was the whole of the bug: an
            // administrator whose relay was misconfigured watched the
            // probe fail, fixed the relay, pressed again — and was told
            // « il y en a déjà eu un il y a moins d'une heure », which
            // was not true and had no way of becoming untrue for an
            // hour. A rate limit exists to cap what actually goes out;
            // capping what did not go out is just a lock with no key.
            //
            // Only a run that completed and delivered nothing clears it:
            // a request that dies inside the loop above never reaches
            // here, and its key stays recoverable exactly as intended.
            $this->writeSetting(self::LAST_SENT_AT_SETTING, '');
            $this->writeSetting(self::LAST_KEY_SETTING, '');
        }

        $this->journalService->log(
            'core',
            'support_mail_probe_sent',
            $delivered === 0 ? 'warning' : 'info',
            'Sonde e-mail de diagnostic envoyée',
            // The key, and counts. The addresses are the receiver's own
            // boxes and there is no reason for a copy of them to settle
            // in this installation's journal.
            ['correlation_key' => $key, 'mailboxes' => count($addresses), 'delivered' => $delivered]
        );

        if ($delivered === 0) {
            // The run itself is already journaled just above, delivered=0
            // and all; a second entry would say the same thing twice, and
            // the reason each address refused is MailService's own
            // `mail_send_failed`, one per box.
            return MailProbeResult::failed(self::FAILURE_MAIL_REFUSED);
        }

        return MailProbeResult::sent($key, count($addresses), $delivered);
    }

    /**
     * The last run's key and the moment it was asked for, if any.
     *
     * @return array{key: string, sent_at: string}|null
     */
    public function lastRun(): ?array
    {
        $key = (string) ($this->settingService->get(self::LAST_KEY_SETTING) ?? '');
        if ($key === '') {
            return null;
        }

        return [
            'key' => $key,
            'sent_at' => (string) ($this->settingService->get(self::LAST_SENT_AT_SETTING) ?? ''),
        ];
    }

    /**
     * @return bool whether the relay accepted this one message
     */
    private function deliver(string $address, string $key): bool
    {
        try {
            $this->mailService->send(
                $address,
                // Deliberately NOT starting with the key: MailService
                // prefixes the subject, and a key that has to survive a
                // prefix is a key that must not depend on its position.
                'Sonde de diagnostic ' . $key,
                $this->bodyHtml($key),
                $this->bodyText($key)
            );

            return true;
        } catch (\Throwable) {
            // One box refusing is a finding, not an interruption.
            return false;
        }
    }

    private function bodyHtml(string $key): string
    {
        return '<p>Message de diagnostic automatique envoyé par une installation ScoutMagic.</p>'
            . '<p>Clé de corrélation : <strong>' . htmlspecialchars($key, ENT_QUOTES, 'UTF-8') . '</strong></p>'
            . "<p>Il ne contient aucune donnée personnelle et n'attend aucune réponse.</p>";
    }

    private function bodyText(string $key): string
    {
        return "Message de diagnostic automatique envoyé par une installation ScoutMagic.\n\n"
            . 'Clé de corrélation : ' . $key . "\n\n"
            . "Il ne contient aucune donnée personnelle et n'attend aucune réponse.\n";
    }

    /**
     * The readable addresses of the answer, each once.
     *
     * @return list<string>
     */
    private function addressesIn(mixed $addresses): array
    {
        if (!is_array($addresses)) {
            return [];
        }

        $valid = [];
        foreach ($addresses as $address) {
            if (is_string($address) && filter_var($address, FILTER_VALIDATE_EMAIL) !== false) {
                $valid[strtolower($address)] ??= $address;
            }
        }

        return array_values($valid);
    }

    /**
     * A probe run that never got as far as sending anything, written
     * down — same posture, and the same reason, as the ticket sender's
     * own refusals.
     *
     * All the person sees is « L'e-mail de test n'a pas pu partir »,
     * whether the receiver was unreachable, refused the run, or named no
     * mailbox at all. Only the run that DID send was journaled, so the
     * one place anybody looks afterwards — the event journal, which is
     * also what the diagnostic archive carries — said nothing whatsoever
     * about a probe the administrator had just watched fail.
     *
     * `warning`, not `error`: nothing here is broken, an attempt did not
     * get through. The reason is one of this class's own constants; the
     * receiver's prose stays out, exactly as it does for a ticket.
     */
    private function refuse(string $reason): MailProbeResult
    {
        $this->journalService->log(
            'core',
            'support_mail_probe_not_sent',
            'warning',
            'Sonde e-mail de diagnostic non envoyée',
            ['reason' => $reason]
        );

        return MailProbeResult::failed($reason);
    }

    /**
     * Bookkeeping must never be the reason a run that DID go out reads as
     * a failure — same posture as the ticket sender's own state writes.
     */
    private function writeSetting(string $key, string $value): void
    {
        try {
            $this->settingService->setInternal($key, $value);
        } catch (\Throwable) {
            // Swallowed on purpose — see the docblock.
        }
    }
}
