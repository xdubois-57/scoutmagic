<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Support\Ticket;

use Core\Config\SettingService;
use Core\File\EncryptedFileStorageService;
use Core\Journal\JournalService;
use Core\Support\SupportPackageState;

/**
 * Transmits the diagnostic archive of a ticket already sent
 * (roadmap IT-26).
 *
 * **Nothing here happens without an explicit act.** The archive is
 * generated on the administrator's own request, its contents are listed
 * on screen in French with its size, and this service refuses to send
 * anything unless the acknowledgement checkbox came back ticked — checked
 * **here**, on the server, not merely in the browser, because a checkbox
 * enforced only in the page is a decoration.
 *
 * **A failure never costs the ticket.** The ticket was created by its own
 * call and stands whatever happens to this one; what is recorded locally
 * is « archive non transmise » and a retry, which is the entire reason
 * the two are separate calls.
 *
 * **What travels is what was already on disk.** The archive is read back
 * through `EncryptedFileStorageService` — secrets were redacted when it
 * was built, and nothing here rebuilds or re-reads a collector. Which is
 * why a package that does not record the current log masking
 * (SupportPackageState::LOG_REDACTION_VERSION) is refused outright.
 */
class SupportArchiveSender
{
    /** When the last archive left, for the « transmise » line. */
    public const ARCHIVE_SENT_AT_SETTING = 'support_last_ticket_archive_sent_at';
    /** Which ticket it was attached to, so a later ticket reads as untransmitted. */
    public const ARCHIVE_REFERENCE_SETTING = 'support_last_ticket_archive_reference';

    public const FAILURE_NOT_ACKNOWLEDGED = 'not_acknowledged';
    public const FAILURE_NO_TICKET = 'no_ticket';
    public const FAILURE_NO_ARCHIVE = 'no_archive';
    public const FAILURE_UNREADABLE_ARCHIVE = 'unreadable_archive';
    /**
     * The stored package predates the log masking it would be sent under
     * (SupportPackageState::LOG_REDACTION_VERSION): it must be regenerated,
     * never transmitted as it is.
     */
    public const FAILURE_UNMASKED_ARCHIVE = 'unmasked_archive';
    public const FAILURE_REFUSED = 'refused';
    public const FAILURE_UNREACHABLE = ReceiverFailure::UNREACHABLE;
    /** It answered 2xx with something this version cannot read: not a refusal, so not final. */
    public const FAILURE_MALFORMED_ANSWER = SupportTicketSender::FAILURE_MALFORMED_ANSWER;

    public function __construct(
        private SettingService $settingService,
        private TicketIdentityService $identityService,
        private EncryptedFileStorageService $storage,
        private ArchiveTransportInterface $transport,
        private JournalService $journalService,
        private string $appVersion
    ) {
    }

    /**
     * @param string $reference the ticket the archive belongs to
     * @param bool $acknowledged what the administrator ticked
     * @param int $attempt which try this is, for the journal: 1 for a hand
     *        or immediate send, the task's own count for a deferred one
     */
    public function send(string $reference, bool $acknowledged, int $attempt = 1): SupportTicketResult
    {
        $result = $this->attempt($reference, $acknowledged);

        // Every failure leaves a line (issue #1493): only the success used
        // to, so « l'archive n'est jamais arrivée » had nothing to be read
        // from. `warning`, not `error` — an attempt that did not get
        // through is not a broken site. The reason is a category, the
        // receiver's own closed reason and the HTTP status are numbers and
        // codes; the reference is the ticket's, which the receiver minted.
        if (!$result->sent) {
            $this->journalFailure($reference, $result, $attempt);
        }

        return $result;
    }

    private function attempt(string $reference, bool $acknowledged): SupportTicketResult
    {
        if (!$acknowledged) {
            return SupportTicketResult::failed(self::FAILURE_NOT_ACKNOWLEDGED);
        }

        if ($reference === '') {
            return SupportTicketResult::failed(self::FAILURE_NO_TICKET);
        }

        $guard = $this->identityService->firstFailingGuard();
        if ($guard !== null) {
            return SupportTicketResult::failed($guard);
        }

        $fileId = (int) ($this->settingService->get(SupportPackageState::FILE_ID) ?? '0');
        if ($fileId <= 0) {
            return SupportTicketResult::failed(self::FAILURE_NO_ARCHIVE);
        }

        // The one gate every transmission passes — the ticket's immediate
        // send, the hand resend and the deferred task alike. The consent box
        // says the logs' tokens are masked; a package built before that
        // masking (or before a stronger one) does not leave under it.
        if (!SupportPackageState::logsMaskedAtCurrentVersion(
            $this->settingService->get(SupportPackageState::LOG_REDACTION_VERSION)
        )) {
            return SupportTicketResult::failed(self::FAILURE_UNMASKED_ARCHIVE);
        }

        try {
            $bytes = $this->storage->retrieve($fileId);
        } catch (\Throwable) {
            return SupportTicketResult::failed(self::FAILURE_UNREADABLE_ARCHIVE);
        }

        $identity = $this->identityService->ensureIdentity();
        if ($identity === null) {
            return SupportTicketResult::failed(SupportTicketSender::FAILURE_NO_IDENTITY);
        }

        $endpoint = $this->identityService->endpoint();
        if ($endpoint === null) {
            return SupportTicketResult::failed(TicketIdentityService::GUARD_NO_DESTINATION);
        }

        try {
            $response = $this->transport->postArchive(
                $endpoint . '/' . rawurlencode($reference) . '/archive',
                $bytes,
                $identity->secret,
                'ScoutMagic/' . $this->appVersion . ' (+support-archive)'
            );
        } catch (\Throwable) {
            return SupportTicketResult::failed(self::FAILURE_UNREACHABLE);
        }

        // 403 and 404 are answers, not silence: « injoignable » invites a
        // retry that cannot work (issue #1493).
        $failure = ReceiverFailure::fromResponse($response);
        if ($failure !== null) {
            return SupportTicketResult::failed($failure, null, $response->statusCode);
        }

        $answer = json_decode((string) $response->body, true);
        // A body that is not JSON is a hiccup on the way, like the ticket's
        // own `malformed_answer`, and worth another look; only an answer
        // that SAYS « not accepted » is a refusal (issue #1493).
        if (!is_array($answer)) {
            return SupportTicketResult::failed(self::FAILURE_MALFORMED_ANSWER, null, $response->statusCode);
        }
        if (($answer['status'] ?? '') !== 'accepted') {
            return SupportTicketResult::failed(
                self::FAILURE_REFUSED,
                ReceiverFailure::receiverReason($answer),
                $response->statusCode
            );
        }

        $this->writeSetting(self::ARCHIVE_REFERENCE_SETTING, $reference);
        $this->writeSetting(self::ARCHIVE_SENT_AT_SETTING, (new \DateTimeImmutable())->format('Y-m-d H:i:s'));

        // The transmission itself is worth a `security` entry rather than
        // an `info` one: this is the moment a unit's diagnostics — server
        // logs with visitor IP addresses among them — left the
        // installation. Whoever audits this site later should find it
        // beside the other decisions of that weight, not among the
        // routine ones.
        $this->journalService->log(
            'core',
            'support_archive_transmitted',
            'security',
            "Archive de diagnostic transmise au support pour le ticket {$reference}",
            ['reference' => $reference, 'bytes' => strlen($bytes)]
        );

        return SupportTicketResult::sent($reference);
    }

    private function journalFailure(string $reference, SupportTicketResult $result, int $attempt): void
    {
        try {
            $this->journalService->log(
                'core',
                'support_ticket_archive_failed',
                'warning',
                "L'archive de diagnostic n'a pas pu être transmise au support",
                array_filter(
                    [
                        'ticket_reference' => $reference,
                        'reason' => $result->failureReason,
                        'receiver_reason' => $result->receiverReason,
                        'http_status' => $result->httpStatus,
                        'attempt' => $attempt,
                    ],
                    static fn (mixed $value): bool => $value !== null
                )
            );
        } catch (\Throwable) {
            // A journal that cannot be written must not turn one failure
            // into another.
        }
    }

    /**
     * Whether the archive of THIS ticket has been transmitted. A later
     * ticket reads as untransmitted, which is what it is.
     */
    public function wasTransmittedFor(string $reference): bool
    {
        return $reference !== ''
            && (string) ($this->settingService->get(self::ARCHIVE_REFERENCE_SETTING) ?? '') === $reference;
    }

    public function transmittedAt(): string
    {
        return (string) ($this->settingService->get(self::ARCHIVE_SENT_AT_SETTING) ?? '');
    }

    private function writeSetting(string $key, string $value): void
    {
        try {
            $this->settingService->setInternal($key, $value);
        } catch (\Throwable) {
            // Bookkeeping must never turn a transmitted archive into a
            // failure the administrator would repeat.
        }
    }
}
