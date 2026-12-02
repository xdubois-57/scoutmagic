<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Attestations\Service;

use Core\Config\AppClock;
use Core\Journal\JournalService;
use Core\Member\MemberAccountResolver;
use Core\Mail\SuppressedRecipientException;
use Core\Member\MemberDocumentMailer;
use Core\Member\MemberService;
use Core\Notification\NotificationService;
use Modules\Attestations\Repository\BatchLineRepository;
use Modules\Attestations\Repository\BatchRepository;
use Modules\Attestations\Repository\MemberNameRepository;
use Modules\Attestations\Value\DeliveryState;

/**
 * Sends a published batch out, one slice at a time.
 *
 * The slice is the whole design: a batch of two hundred is two hundred SMTP
 * round trips, and doing them in one burst is what gets a domain's
 * deliverability reputation ruined — the same reason the mass-mail module
 * sends in batches through the scheduler rather than inside a request.
 *
 * **A send is never retried.** A transport failure cannot tell « never
 * left » from « left, and then the connection dropped », and a certificate
 * delivered twice is worse than one delivered once: the family cannot know
 * which is which. The line is marked `failed` and the screen counts it; the
 * certificate itself is on the member's page either way, which is where a
 * family with an account still finds it.
 */
class BatchDistributionService
{
    /**
     * How many messages one scheduler slice sends. Small enough that a
     * slice stays well short of a minute on a shared host where an SMTP
     * round trip is not fast — the crontab starts a pass every minute, and
     * a pass that overruns simply makes the next one stand down on
     * `Scheduler\CronPassLock` — and large enough that a unit of two
     * hundred drains in a handful of ticks.
     */
    public const SLICE_SIZE = 20;

    public const NOTIFICATION_TYPE = 'attestations.published';

    public function __construct(
        private BatchRepository $batches,
        private BatchLineRepository $lines,
        private MemberNameRepository $members,
        private MemberService $memberAddresses,
        private MemberDocumentMailer $mailer,
        private MemberAccountResolver $accounts,
        private JournalService $journal,
        private ?NotificationService $notifications = null
    ) {
    }

    /**
     * Send one slice.
     *
     * Only a single send is caught here. Anything else — the database, the
     * final notification — escapes, and the handler re-arms the chain in
     * its `finally` (issue #1447); every line this slice already settled
     * stays settled, so the next one starts where this one stopped.
     *
     * @return bool whether work remains — the caller re-arms itself on true
     */
    public function sendSlice(int $batchId, string $unitName): bool
    {
        $batch = $this->batches->findById($batchId);
        if ($batch === null || !$batch->isPublished() || $batch->notifiedAt !== null) {
            return false;
        }

        $pending = $this->lines->findPendingDelivery($batchId, self::SLICE_SIZE);

        if ($pending === []) {
            $this->finish($batchId, $unitName);

            return false;
        }

        $memberIds = [];
        foreach ($pending as $line) {
            if ($line->memberId !== null) {
                $memberIds[] = $line->memberId;
            }
        }
        // The member's addresses as they are NOW (issue #1543, the rule of
        // #1101 and SECURITY.md §3): the Desk address of the LATEST record,
        // read even when that record carries none — Desk removing a
        // family's address is never undone by an older record's — and every
        // confirmed secondary address, which already opens the member's
        // whole record, this certificate included. One rule, owned by
        // MemberService, for the access and for the sending.
        $addresses = [];
        foreach (array_unique($memberIds) as $memberId) {
            $addresses[$memberId] = $this->memberAddresses->currentAddressesOf($memberId);
        }
        // The name of the member each certificate BELONGS to, from the line
        // itself, never from the address it goes to: several children share
        // one parent's address (issue #1096). Their most recent year, so a
        // member who has left is still named.
        $summaries = $this->members->findSummaries($memberIds);

        $sent = 0;
        $failed = 0;
        $unreachable = 0;
        $suppressed = 0;

        $unreachedAddresses = 0;

        foreach ($pending as $line) {
            $lineAddresses = $line->memberId !== null ? ($addresses[$line->memberId] ?? []) : [];

            if ($lineAddresses === []) {
                // No current address for this member: none on the latest
                // record, no confirmed secondary one. Settled rather than
                // left pending: a line nothing can be done about must not
                // make the slice loop forever.
                $this->lines->recordDelivery($line->id, DeliveryState::NoAddress, null);
                $unreachable++;
                continue;
            }

            // Claimed before anything leaves: a line another run already
            // took is skipped, and one whose outcome cannot be written
            // below stays `failed` rather than going out a second time
            // from the re-armed slice or a resume (issue #1447).
            if (!$this->lines->claimForDelivery($line->id)) {
                continue;
            }

            // One message per address, never one message to all of them:
            // the Desk address and a secondary one are often two separated
            // parents, and neither is to learn the other's address here.
            $outcomes = ['sent' => 0, 'suppressed' => 0, 'failed' => 0];
            $memberName = $summaries[$line->memberId]->fullName ?? null;
            foreach ($lineAddresses as $address) {
                $outcomes[$this->sendTo($batch->label, $line->fileId, $address, $unitName, $memberName)]++;
            }
            if ($outcomes['sent'] > 0) {
                // Reached: at least one of the family's addresses has it. The
                // copies that did not leave are counted apart — a line none of
                // whose copies left is counted once, as `failed` or
                // `suppressed`, never twice.
                $unreachedAddresses += $outcomes['suppressed'] + $outcomes['failed'];
                $this->lines->recordDelivery($line->id, DeliveryState::Sent, AppClock::now()->format('Y-m-d H:i:s'));
                $sent++;
            } elseif ($outcomes['failed'] > 0) {
                // Never retried, and the reason is in sendTo(). The claim
                // already left the line `failed`.
                $failed++;
            } else {
                // Every address suspended: recorded apart from `Failed` on
                // purpose — « Envoi refusé » would send a chef d'unité after
                // the family's mail server, which is fine; what is needed is
                // the « Rebonds » page.
                $this->lines->recordDelivery($line->id, DeliveryState::Suppressed, null);
                $suppressed++;
            }
        }

        $this->journal->log(
            'attestations',
            'attestation_slice_sent',
            $failed > 0 ? 'warning' : 'info',
            sprintf(
                'Lot %d : %d envoyée(s), %d sans adresse, %d adresse(s) suspendue(s), %d refusée(s).',
                $batchId,
                $sent,
                $unreachable,
                $suppressed,
                $failed
            ),
            [
                'batch_id' => $batchId,
                'sent_count' => $sent,
                'no_address_count' => $unreachable,
                'suppressed_count' => $suppressed,
                'failed_count' => $failed,
                // Copies refused or suppressed on a line another of its
                // addresses still reached (issue #1543): counted, never named.
                'unreached_address_count' => $unreachedAddresses,
            ]
        );

        return true;
    }

    /**
     * One copy of one certificate to one address.
     *
     * @return 'sent'|'suppressed'|'failed'
     */
    private function sendTo(string $label, int $fileId, string $address, string $unitName, ?string $memberName): string
    {
        try {
            $this->mailer->send($label, $fileId, $address, $unitName, $memberName);
        } catch (SuppressedRecipientException) {
            // The site declined to write: this address is suspended after
            // repeated bounces.
            return 'suppressed';
        } catch (\Throwable) {
            // The exception's own text is a library's and may name the
            // recipient, so only the count is recorded (SECURITY.md §11).
            return 'failed';
        }

        return 'sent';
    }

    /**
     * The last slice is done: tell the families who still have an account,
     * once each.
     *
     * **One notification per account, never one per document.** A parent of
     * three children would otherwise get three in a row, which is how people
     * learn to swipe this kind of message away without reading it. The
     * recipients are resolved at this moment rather than at publication:
     * somebody who lost their access in between simply is not in the list,
     * with nothing to invalidate.
     */
    private function finish(int $batchId, string $unitName): void
    {
        $batch = $this->batches->findById($batchId);
        if ($batch === null) {
            return;
        }

        $recipients = [];
        foreach ($this->lines->findMemberIds($batchId) as $memberId) {
            foreach ($this->accounts->accountIdsForMember($memberId) as $accountId) {
                // Keyed by account: one message per login, whatever the
                // number of children behind it.
                $recipients[$accountId] = ['userAccountId' => $accountId, 'memberId' => $memberId];
            }
        }

        // Claimed before the dispatch, never stamped after it (issue
        // #1447): recipients are resolved first, so a failure up to here
        // leaves the batch unfinished and the retry sends nothing twice.
        // From here on, whatever happens, nobody dispatches again.
        if (!$this->batches->claimNotification($batchId)) {
            return;
        }

        if ($recipients !== [] && $this->notifications !== null) {
            try {
                $this->notifications->dispatch(
                    self::NOTIFICATION_TYPE,
                    array_values($recipients),
                    [
                        'title' => 'Un document vous attend',
                        // The batch's own label and nothing about anybody: a
                        // push lands on a lock screen, readable by whoever is
                        // holding the phone (SECURITY.md §19).
                        'body' => $batch->label,
                        'url' => '/',
                    ]
                );
            } catch (\Throwable $e) {
                // Not retried, for the reason a send is not: a dispatch
                // that died halfway cannot say who already has it, and a
                // second round notifies them all again. The certificates
                // themselves are in the families' inboxes and on the
                // members' pages; what is lost is the reminder.
                $this->journal->log(
                    'attestations',
                    'certificates_notification_failed',
                    'error',
                    sprintf(
                        'Lot %d : la notification aux comptes a échoué et ne sera pas renvoyée. '
                            . 'Les attestations, elles, sont parties.',
                        $batchId
                    ),
                    ['batch_id' => $batchId, 'account_count' => count($recipients), 'error_class' => $e::class]
                );

                return;
            }
        }

        $counts = $this->lines->countByDeliveryState($batchId);
        $this->journal->log(
            'attestations',
            'attestation_distribution_finished',
            ($counts[DeliveryState::Failed->value] ?? 0) > 0 ? 'warning' : 'info',
            sprintf(
                'Lot %d : envoi terminé, %d notification(s) de compte.',
                $batchId,
                count($recipients)
            ),
            ['batch_id' => $batchId, 'account_count' => count($recipients)] + $counts
        );
    }
}
