<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\SupportDashboard\Task;

use Core\Net\DnsRecordReader;
use Core\Net\DomainName;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;
use Modules\SupportDashboard\Repository\SupportInstallationRepository;
use Modules\SupportDashboard\Repository\SupportTicketRepository;

/**
 * Reads one ticket's installation zone, out of the request that filed it
 * (`support_dashboard`/`snapshot_ticket_dns`, one-shot, issue #198).
 *
 * **Why it is not done inline.** The zone is served by whoever the
 * installation's `instance_url` names, and one whose servers drop packets
 * takes the reader's whole budget. A sender must not wait for that, nor
 * hold the intake worker with it.
 *
 * **And why it is bounded here too** (issue #2040). A ticket needs no
 * account and names the zone to read, so a pass that read them all would
 * be held for as long as the senders like. One reading ends at the
 * reader's deadline ({@see DnsRecordReader::BUDGET_SECONDS}), a pass makes
 * {@see self::MAX_READS_PER_MINUTE} of them, an hour
 * {@see self::MAX_READS_PER_HOUR}, every sender together. The others wait
 * for a later pass, and one that waited too long is given up and says so
 * on the ticket.
 *
 * **What it costs is the word « immediately », and that word was never
 * load-bearing.** The point of reading at intake rather than at reading
 * time is that a zone is answered days after a ticket is written and half
 * of « le site ne répond plus » is a record the reporter has corrected in
 * between (ARCHITECTURE.md §8.49septies). The cron runs every minute, so
 * the snapshot is still the zone as the ticket arrived, to within a
 * minute, against the days that argument is about.
 *
 * **A ticket that already carries a snapshot is left alone**, so a task
 * that ran, died after the write and got retried does not read the zone a
 * second time and does not overwrite a reading with a later one. The
 * moment recorded has to be the moment the ticket arrived.
 */
class SnapshotTicketDnsHandler implements TaskHandlerInterface
{
    public const TASK_KEY = 'snapshot_ticket_dns';

    /**
     * How long after the ticket the read is queued for.
     *
     * Zero: as soon as the next cron pass. The delay in practice is the
     * cron's own period, and adding to it here would only make the
     * snapshot less contemporary for no gain.
     */
    public const DELAY_SECONDS = 0;

    /**
     * Readings in one minute, every sender together: what one pass of the
     * scheduler makes, about fifteen seconds of it at worst.
     */
    public const MAX_READS_PER_MINUTE = 3;

    /** Readings in one hour, every sender together. */
    public const MAX_READS_PER_HOUR = 30;

    /** How long a reading over either limit waits before it asks again. */
    public const DEFER_SECONDS = 300;

    /**
     * How old a ticket may be when its zone is read. Past it the reading
     * no longer says how the zone stood when the ticket arrived.
     */
    public const MAX_WAIT_SECONDS = 3 * 3600;

    public function __construct(
        /**
         * Defaulted rather than injected: the scheduler resolves a handler
         * with `new $handlerClass()` and has nothing to pass. The
         * parameter exists so a test can hand in a reader that answers
         * from a script — a test that queried a real resolver would be a
         * test of the runner's network.
         */
        private ?DnsRecordReader $dns = null
    ) {
    }

    /**
     * The ticket repository, alone in its own method so a test can hand
     * back one whose write throws — the « the database went away » case,
     * which is the only thing this handler's catch is for and which
     * nothing else can produce, the reader below answering rather than
     * throwing.
     */
    protected function tickets(\PDO $pdo, TaskContext $context): SupportTicketRepository
    {
        return new SupportTicketRepository($pdo, $context->encryption);
    }

    /**
     * @param array<string, mixed> $payload {reference: the ticket's own
     *   `SUP-` reference — the ticket is looked up again rather than
     *   carried, because between the queueing and the pass it may have
     *   been purged; host: on a reading that was put off, the zone it was
     *   to read, so that a later report cannot change it}
     */
    public function handle(array $payload, TaskContext $context): void
    {
        $reference = (string) ($payload['reference'] ?? '');
        if ($reference === '') {
            return;
        }

        $pdo = $context->connection->getPdo();
        $tickets = $this->tickets($pdo, $context);
        $installations = new SupportInstallationRepository($pdo, $context->encryption);

        try {
            $target = $tickets->findDnsTarget($reference);
            if ($target === null || $target['has_snapshot']) {
                // Purged, already read or given up: all are ordinary, and neither
                // is worth a journal entry on a receiver whose journal is
                // read to find out what went wrong.
                return;
            }

            $installation = $installations->findById($target['installation_id']);
            $host = DomainName::hostOf((string) ($payload['host'] ?? $installation['instance_url'] ?? ''));

            if ($host === null) {
                $context->journal->log(
                    'support_dashboard',
                    'support_ticket_dns_skipped',
                    'info',
                    'Aucun relevé DNS : cette installation n\'a pas d\'URL exploitable',
                    ['ticket_reference' => $reference]
                );

                return;
            }

            $now = new \DateTimeImmutable();
            $oldest = $now->modify('-' . self::MAX_WAIT_SECONDS . ' seconds')->format('Y-m-d H:i:s');
            if ($target['created_at'] < $oldest) {
                self::giveUp($reference, $host, $tickets, $context);

                return;
            }
            if (!self::mayRead($tickets, $now)) {
                self::defer($reference, $host, $context);

                return;
            }

            $tickets->markDnsReadStarted($reference, $now);
            $tickets->recordDnsSnapshot(
                $reference,
                ($this->dns ?? new DnsRecordReader())->read($host, new \DateTimeImmutable()),
                new \DateTimeImmutable()
            );
        } catch (\Throwable $e) {
            // The reader answers rather than throwing, so what reaches
            // here is the database or the encryption — and the ticket
            // itself is long since stored and answered for.
            $context->journal->log(
                'support_dashboard',
                'support_ticket_dns_failed',
                'warning',
                'Le relevé DNS du ticket n\'a pas pu être enregistré',
                ['ticket_reference' => $reference, 'exception' => $e::class]
            );
        }
    }

    /** Whether one more zone may be read now, under both limits. */
    private static function mayRead(SupportTicketRepository $tickets, \DateTimeImmutable $now): bool
    {
        return $tickets->countDnsReadsSince($now->modify('-1 minute')) < self::MAX_READS_PER_MINUTE
            && $tickets->countDnsReadsSince($now->modify('-1 hour')) < self::MAX_READS_PER_HOUR;
    }

    private static function defer(string $reference, string $host, TaskContext $context): void
    {
        (new SchedulerService(new SchedulerRepository($context->connection->getPdo())))->scheduleAfter(
            'support_dashboard',
            self::TASK_KEY,
            self::DEFER_SECONDS,
            ['reference' => $reference, 'host' => $host],
            $reference
        );
    }

    /** The ticket keeps a snapshot that says it was not read, and stays usable. */
    private static function giveUp(
        string $reference,
        string $host,
        SupportTicketRepository $tickets,
        TaskContext $context
    ): void {
        $tickets->recordDnsSnapshot($reference, DnsRecordReader::notRead($host, new \DateTimeImmutable()), null);
        $context->journal->log(
            'support_dashboard',
            'support_ticket_dns_skipped',
            'info',
            'DNS non lu : le relevé de ce ticket a attendu trop longtemps',
            ['ticket_reference' => $reference]
        );
    }
}
