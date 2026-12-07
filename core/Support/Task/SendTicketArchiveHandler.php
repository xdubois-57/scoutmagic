<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Support\Task;

use Core\Config\SettingService;
use Core\File\FileRepository;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;
use Core\Statistics\InstallationIdentityService;
use Core\Statistics\StatisticsServiceFactory;
use Core\Service\DateInput;
use Core\Support\SupportPackageState;
use Core\Support\Ticket\ArchiveTransportInterface;
use Core\Support\Ticket\StreamArchiveTransport;
use Core\Support\Ticket\SupportArchiveSender;
use Core\Support\Ticket\TicketIdentityService;

/**
 * Sends a ticket's diagnostic archive once one exists.
 *
 * **Why this is a task and not a line in the controller.** Opening a
 * ticket now transmits the archive without asking a second time, and an
 * installation that has never generated one would otherwise send a ticket
 * with nothing attached — the case « on est sûr de tout recevoir » exists
 * to prevent. Generating takes seconds to minutes and belongs nowhere near
 * a form submission, so the controller schedules the generation and this
 * handler waits for its result.
 *
 * **It waits rather than assumes.** The generation is its own task with
 * its own queue position; this one re-queues itself while no package has
 * appeared, up to a bounded number of attempts. A task that retried for
 * ever would be a task nobody notices has been failing since March.
 *
 * **It waits for the RIGHT package.** When the ticket found an archive
 * too old to describe it (Core\Support\SupportPackageFreshness, issue
 * #1481), that old archive is still the current one until the new
 * generation replaces it, and « a package exists » would have sent it at
 * the first look. The payload then carries `generated_after`, the Unix
 * time the ticket was opened at, and a package stamped before it counts
 * as no package at all.
 *
 * The archive itself is sent by `Ticket\SupportArchiveSender`, unchanged:
 * the consent was given on the form, and this handler carries it rather
 * than inventing one.
 */
class SendTicketArchiveHandler implements TaskHandlerInterface
{
    public const TASK_KEY = 'send_ticket_archive';

    /** How long to wait between two looks for a finished package. */
    public const RETRY_SECONDS = 60;

    /**
     * Roughly ten minutes of waiting. A package that has not appeared by
     * then is one whose generation failed, and the ticket says « archive
     * non transmise » with a button to retry by hand — which is a better
     * end than a task still hoping at midnight.
     */
    public const MAX_ATTEMPTS = 10;

    /**
     * How long a queued look may be overdue before it stops counting as
     * « still being waited for » (issue #1613). A look is due within a
     * minute; one still `pending` half an hour later means nothing is
     * running tasks, and a button kept hidden for that would be the end of
     * the manual retry the ticket page promises.
     */
    public const OVERDUE_GRACE_SECONDS = 1800;

    /**
     * Whether this ticket's archive is still being GENERATED for it: the task
     * that joins it to the ticket is queued or running, and the package in
     * place is still too old for the ticket (issue #1613).
     *
     * Asked by the support page before it offers « Réessayer la
     * transmission »: until the new package exists, the one in place is the
     * OLD one — too old to describe the incident, which is why a new one is
     * being built — and a hand resending it would be the very archive the
     * ticket was careful not to send.
     *
     * **Both halves matter.** The task also stays queued while it retries a
     * SEND that failed after the new package was built (a network hiccup,
     * a 5xx): there the archive is fresh, a hand resend sends the right one,
     * and « en cours de génération » would be false. So a live task counts
     * only while the package is older than the `generated_after` its payload
     * carries — or missing — and not once it has been replaced. When the
     * task has given up (MAX_ATTEMPTS, then `support_ticket_archive_not_sent`)
     * there is no live row and the manual retry is back.
     */
    public static function isWaitingFor(SchedulerService $scheduler, SettingService $settings, string $reference): bool
    {
        if ($reference === '') {
            return false;
        }

        $live = $scheduler->findLive('core', self::TASK_KEY, $reference);
        if ($live === null) {
            return false;
        }

        if (($live['status'] ?? '') !== 'processing') {
            $dueAt = DateInput::fromStorage(is_string($live['run_at'] ?? null) ? $live['run_at'] : null);
            if ($dueAt === null || $dueAt->getTimestamp() < time() - self::OVERDUE_GRACE_SECONDS) {
                return false;
            }
        }

        $payload = json_decode(is_string($live['payload'] ?? null) ? $live['payload'] : '', true);
        $generatedAfter = is_array($payload) && is_int($payload['generated_after'] ?? null)
            ? $payload['generated_after']
            : null;
        $fileId = (int) ($settings->get(SupportPackageState::FILE_ID) ?? '0');

        return $fileId <= 0
            || !self::isRecentEnough($settings->get(SupportPackageState::GENERATED_AT), $generatedAfter);
    }

    /**
     * @param ArchiveTransportInterface|null $transport how the archive
     *        travels; null is the real one. A seam for the tests, which
     *        must prove the archive is joined without reaching a network.
     */
    public function __construct(private ?ArchiveTransportInterface $transport = null)
    {
    }

    public function handle(array $payload, TaskContext $context): void
    {
        $reference = is_string($payload['reference'] ?? null) ? (string) $payload['reference'] : '';
        $attempt = is_int($payload['attempt'] ?? null) ? (int) $payload['attempt'] : 1;
        $generatedAfter = is_int($payload['generated_after'] ?? null) ? (int) $payload['generated_after'] : null;

        if ($reference === '') {
            return;
        }

        $settings = $context->settings;
        $fileId = (int) ($settings->get(SupportPackageState::FILE_ID) ?? '0');

        if ($fileId <= 0 || !self::isRecentEnough($settings->get(SupportPackageState::GENERATED_AT), $generatedAfter)) {
            $this->retryOrGiveUp($reference, $attempt, $context, $generatedAfter, 'no_archive');

            return;
        }

        // A package built before the log masking it would be sent under is
        // waited past like a missing one — the generation queued with the
        // ticket replaces it — and never sent: a look queued before the
        // upgrade, with no `generated_after`, would otherwise take it.
        // SupportArchiveSender refuses it as well; this keeps the wait.
        $redactionVersion = $settings->get(SupportPackageState::LOG_REDACTION_VERSION);
        if (!SupportPackageState::logsMaskedAtCurrentVersion($redactionVersion)) {
            $this->retryOrGiveUp(
                $reference,
                $attempt,
                $context,
                $generatedAfter,
                SupportArchiveSender::FAILURE_UNMASKED_ARCHIVE
            );

            return;
        }

        $sender = new SupportArchiveSender(
            $settings,
            new TicketIdentityService(
                $settings,
                new InstallationIdentityService($settings, StatisticsServiceFactory::secretManager($context)),
                $context->journal
            ),
            new \Core\File\EncryptedFileStorageService(
                new FileRepository($context->connection->getPdo()),
                $context->encryption,
                $context->storagePath
            ),
            $this->transport ?? new StreamArchiveTransport(),
            $context->journal,
            \Core\Maintenance\VersionFile::read(StatisticsServiceFactory::projectRoot($context))
        );

        // Already on its way — a hand resend got there first (issue #1613:
        // once the new package exists the page offers one): sent once.
        if ($sender->wasTransmittedFor($reference)) {
            return;
        }

        // The acknowledgement travelled with the form that queued this
        // task; the handler carries it rather than inventing one, and
        // there is no path here that reaches this line without it.
        $result = $sender->send($reference, true, $attempt);

        if (!$result->sent) {
            // A refusal the receiver made on purpose, or credentials or an
            // address that are wrong, answers the same way ten times: the
            // retries would only spend the receiver's hourly allowance
            // for this address and delay the manual retry the ticket page
            // offers (issue #1493). That includes « rate_limited » and
            // « archive_storage_full »: neither clears within the minute
            // between two looks, and the manual retry is the one that
            // waits for them. A server that did not answer, answered with
            // an error of its own, or answered something unreadable, is
            // worth another look.
            $this->retryOrGiveUp(
                $reference,
                $attempt,
                $context,
                $generatedAfter,
                (string) $result->failureReason,
                $result->httpStatus,
                $result->receiverReason,
                $result->isDefinitive()
            );
        }
    }

    /**
     * Whether the current package was generated at or after
     * $generatedAfter. Without that bound any package will do, as before.
     * A stamp that cannot be read is never recent enough: it is also what
     * the stamp briefly is while a generation replaces the package.
     */
    private static function isRecentEnough(mixed $generatedAt, ?int $generatedAfter): bool
    {
        if ($generatedAfter === null) {
            return true;
        }
        $stamp = DateInput::fromStorage(is_string($generatedAt) ? $generatedAt : null);

        return $stamp !== null && $stamp->getTimestamp() >= $generatedAfter;
    }

    private function retryOrGiveUp(
        string $reference,
        int $attempt,
        TaskContext $context,
        ?int $generatedAfter,
        string $lastReason,
        ?int $httpStatus = null,
        ?string $receiverReason = null,
        bool $definitive = false
    ): void {
        if ($definitive || $attempt >= self::MAX_ATTEMPTS) {
            $context->journal->log(
                'core',
                'support_ticket_archive_not_sent',
                'warning',
                "L'archive de diagnostic n'a pas pu être jointe au ticket : elle reste à transmettre à la main.",
                array_filter(
                    [
                        'ticket_reference' => $reference,
                        'attempts' => $attempt,
                        'last_reason' => $lastReason,
                        'receiver_reason' => $receiverReason,
                        'http_status' => $httpStatus,
                    ],
                    static fn (mixed $value): bool => $value !== null
                )
            );

            return;
        }

        (new SchedulerService(new SchedulerRepository($context->connection->getPdo())))->scheduleAfter(
            'core',
            self::TASK_KEY,
            self::RETRY_SECONDS,
            array_filter(
                ['reference' => $reference, 'attempt' => $attempt + 1, 'generated_after' => $generatedAfter],
                static fn (mixed $value): bool => $value !== null
            ),
            // The ticket's reference, so that isWaitingFor() finds the chain.
            $reference
        );
    }
}
