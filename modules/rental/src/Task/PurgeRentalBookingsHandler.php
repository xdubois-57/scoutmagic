<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Task;

use Core\File\FileRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;
use Modules\Rental\Repository\RentalAggregateRepository;
use Modules\Rental\Repository\RentalBookingRepository;
use Modules\Rental\Repository\RentalDocumentRepository;
use Modules\Rental\Repository\RentalReminderRepository;
use Modules\Rental\Service\RentalRetentionService;

/**
 * The retention purge (§6.35).
 *
 * Self-reschedules daily rather than being a first-class recurring task —
 * the same pattern as `Core\Notification\Task\PurgeNotificationsHandler`,
 * which §6.35 names as the model.
 *
 * **`inbound_mail` and Finance arrive as capabilities** —
 * `TaskContext::getOptional()` for what Finance is asked to DO,
 * `TaskContext::getForErasure()` for `inbound_mail` and for Finance's
 * receivables (ARCHITECTURE.md §7.5 on the scheduled path; the latter
 * answers while the module is DISABLED, because a disabled module keeps
 * the mail and the receivables attached to a booking, #1682, #1806) — so the purge takes a
 * booking's emails and its receivables with it on BOTH entry points, from one single construction. It used to be
 * hand-registered with a wired service in each entry point instead, and
 * the two constructions drifted (`public/cron.php`'s could never reach
 * `inbound_mail`, leaving a purged booking's mail behind under a real
 * crontab). Auto-resolved from the manifest now; the injected-service
 * constructor parameter remains for tests.
 */
class PurgeRentalBookingsHandler implements TaskHandlerInterface
{
    public const TASK_KEY = 'purge_rental_bookings';
    private const REFERENCE = 'daily';
    private const INTERVAL_SECONDS = 86400;

    public function __construct(private ?RentalRetentionService $service = null)
    {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload, TaskContext $context): void
    {
        $pdo = $context->connection->getPdo();

        ($this->service ?? $this->selfBuiltService($context))->purge(new \DateTimeImmutable('today'));

        // Unconditionally, and NOT through bootstrap(): SchedulerRunner
        // marks a task done only after handle() returns, so this very task
        // is still `pending` right now and bootstrap()'s guard would find
        // it, skip, and end the chain after a single run.
        SchedulerService::forPdo($pdo)
            ->rearmAfter('rental', self::TASK_KEY, self::REFERENCE, self::INTERVAL_SECONDS);
    }

    private function selfBuiltService(TaskContext $context): RentalRetentionService
    {
        $pdo = $context->connection->getPdo();

        // No ActorAccountResolver on the scheduled path: every change is
        // the application acting on its own, rendered by Core\Audit as an
        // automatic entry.
        $bookingAudit = new \Modules\Rental\Audit\BookingAudit(
            new \Core\Audit\AuditService(new \Core\Audit\AuditRepository($pdo, $context->encryption))
        );

        // A purged booking's receivables must go with it: Finance's tables
        // are outside every cascade this module's schema declares — and
        // they go whether or not Finance is enabled right now (#1806).
        $payments = new \Modules\Rental\Service\RentalPaymentService(
            new \Modules\Rental\Repository\RentalPaymentRepository($pdo, $context->encryption),
            $bookingAudit,
            $context->journal,
            $context->getOptional(\Modules\Finance\Api\ExpectedReceivableInterface::class),
            $context->getOptional(\Modules\Finance\Api\StructuredCommunicationInterface::class),
            $context->getOptional(\Modules\Finance\Api\SepaQrCodeInterface::class),
            $context->getOptional(\Modules\Finance\Api\FinanceAccountInterface::class),
            null,
            // The one thing the purge asks of Finance that it must still do
            // with Finance DISABLED (#1806): a disabled module keeps its
            // tables, so the receivables a booking raised while it was on
            // would outlive the booking, naming a renter, with no deadline.
            // The other capabilities above stay refused to a disabled one.
            $context->getForErasure(\Modules\Finance\Api\ExpectedReceivableInterface::class)
        );

        return new RentalRetentionService(
            new RentalBookingRepository($pdo, $context->encryption),
            new RentalDocumentRepository($pdo),
            new RentalAggregateRepository($pdo),
            new RentalReminderRepository($pdo),
            $context->settings,
            $context->journal,
            $pdo,
            new FileRepository($pdo),
            // And its correspondence — resolved even with inbound_mail
            // disabled (#1682): a disabled module keeps its data and its
            // files, so mail attached to this booking while it was on is
            // still there, and nothing else would ever erase it. Null only
            // where the module was never registered at all.
            $context->getForErasure(\Modules\InboundMail\Api\InboundMailInterface::class),
            $context->storagePath,
            $payments,
            $bookingAudit,
            // The photos of its incidents and readings (#989).
            new \Modules\Rental\Repository\RentalStayRepository($pdo, $context->encryption)
        );
    }

    /**
     * Called from a composition root, so on every request — see
     * SchedulerService::seed() for why that must not be rearm().
     */
    public static function bootstrap(SchedulerService $scheduler): void
    {
        $scheduler->seedAfter('rental', self::TASK_KEY, self::REFERENCE, self::INTERVAL_SECONDS);
    }
}
