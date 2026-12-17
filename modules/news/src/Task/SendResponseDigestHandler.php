<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\News\Task;

use Core\Scheduler\RecurringRun;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;
use Core\View\TwigFactory;
use Modules\News\Repository\ArticleRepository;
use Modules\News\Repository\FormRepository;
use Modules\News\Repository\FormResponseRepository;
use Modules\News\Service\DigestService;

/**
 * Self-rescheduling, once-daily task (same pattern as Modules\MassMail\
 * Task\SendBatchHandler's own SchedulerService reconstruction from
 * TaskContext — see docs/module-development.md). The very first run is
 * seeded by bootstrap(), from the scheduler bootstrap's news block, on every
 * request and every cron pass: it used to be armed by the chiefs' management
 * page alone, so a unit where nobody opened it never sent a digest (issue
 * #1594, the shape issue #1445 removed from Finance).
 */
class SendResponseDigestHandler implements TaskHandlerInterface
{
    public const TASK_KEY = 'send_response_digest';
    public const REFERENCE = 'daily';
    private const FIRST_RUN_DELAY_SECONDS = 86400;

    /**
     * Seed the chain — from the shared scheduler bootstrap. seed() and not
     * rearm(), see SchedulerService::seed(): a chain already live, running
     * included, is left alone, and one that was doubled collapses to one.
     */
    public static function bootstrap(SchedulerService $scheduler): void
    {
        $scheduler->seedAfter('news', self::TASK_KEY, self::REFERENCE, self::FIRST_RUN_DELAY_SECONDS);
    }

    public function handle(array $payload, TaskContext $context): void
    {
        $pdo = $context->connection->getPdo();

        RecurringRun::run(
            $context,
            'news',
            self::TASK_KEY,
            function () use ($context, $pdo): void {
                $this->sendPendingDigests($pdo, $context);
            },
            static function () use ($pdo): void {
                // Whatever happened: a pass that threw — the templates, the
                // database, a send nobody caught — must not be a chain that
                // stops (issue #1446). Every other recurring task of the
                // application does the same; an unrescheduled digest is a unit
                // that stops hearing about its registrations, and nothing says so.
                $schedulerService = new SchedulerService(new SchedulerRepository($pdo));
                $schedulerService->rearm('news', self::TASK_KEY, self::REFERENCE, new \DateTimeImmutable('+1 day'));
            }
        );
    }

    private function sendPendingDigests(\PDO $pdo, TaskContext $context): void
    {
        $twig = TwigFactory::create(
            dirname(__DIR__, 4) . '/core/View/templates',
            false,
            ['news' => dirname(__DIR__, 2) . '/views']
        );

        // Core's templates plus this module's own: a handler runs outside
        // the composition root, so nothing has aggregated the manifests
        // for it (ARCHITECTURE.md §8.7bis). A customisation is honoured
        // all the same — that lives in the database, not in the registry.
        $registry = new \Core\Mail\Template\EmailTemplateRegistry();
        $registry->registerModuleManifest(
            \Core\Module\ModuleManifest::fromFile(dirname(__DIR__, 2) . '/module.json')
        );

        $digestService = new DigestService(
            new FormRepository($pdo),
            new FormResponseRepository($pdo, $context->encryption),
            new ArticleRepository($pdo),
            $context->mailService,
            new \Core\Mail\Template\EmailTemplateRenderer(
                $twig,
                $registry,
                new \Core\Mail\Template\EmailTemplateOverrideRepository($pdo),
                $context->journal,
                frame: \Core\Mail\Template\EmailFrame::fromSettings($context->settings)
            ),
            (string) ($context->settings->get('site_name') ?: 'Unité scoute'),
            (string) ($context->settings->get('base_url') ?: ''),
            $context->journal
        );

        $digestService->sendPendingDigests();
    }
}
