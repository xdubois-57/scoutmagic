<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Task;

use Core\Mail\Template\EmailFrame;
use Core\Mail\Template\EmailTemplateOverrideRepository;
use Core\Mail\Template\EmailTemplateRegistry;
use Core\Mail\Template\EmailTemplateRenderer;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;
use Core\Security\AccountSecurityAlertService;
use Core\Security\AccountSecurityChange;
use Core\Security\SecurityAlertSlotRepository;
use Core\Security\StrongAuthRequirementService;
use Core\View\TwigFactory;

/**
 * Tells each account the unit staff gave the sign-in link back to — a role
 * unticked on Membres › Sécurité de la connexion (issue #2261, decision D9)
 * — by the security e-mail and the in-app notification, like every other
 * change to how an account is entered.
 *
 * A task, never the request: unticking « Membres et parents » can concern
 * hundreds of accounts, and each e-mail is its own SMTP send. A time budget
 * per run, like SendNotificationEmailsHandler's; what is left over is
 * rescheduled at once for the next tick, never dropped.
 *
 * The payload carries account ids only. The alert counts in the switch's
 * budget (AccountSecurityAlertService::STRONG_AUTH_ALERTS_PER_WINDOW), so a
 * role ticked and unticked over and over does not flood anybody.
 */
final class NotifyStrongAuthLiftedHandler implements TaskHandlerInterface
{
    private const TIME_BUDGET_SECONDS = 15;

    /** @var \Closure(): bool|null a seam for the tests: whether there is time left */
    private ?\Closure $timeLeft;

    /** @var (\Closure(TaskContext): AccountSecurityAlertService)|null a seam for the tests */
    private ?\Closure $alerts;

    /**
     * @param (\Closure(): bool)|null $timeLeft
     * @param (\Closure(TaskContext): AccountSecurityAlertService)|null $alerts
     */
    public function __construct(?\Closure $timeLeft = null, ?\Closure $alerts = null)
    {
        $this->timeLeft = $timeLeft;
        $this->alerts = $alerts;
    }

    public function handle(array $payload, TaskContext $context): void
    {
        $ids = array_values(array_unique(array_map('intval', (array) ($payload['user_account_ids'] ?? []))));
        if ($ids === []) {
            return;
        }

        $alerts = $this->alerts !== null ? ($this->alerts)($context) : $this->buildAlerts($context);
        $deadline = microtime(true) + self::TIME_BUDGET_SECONDS;
        $timeLeft = $this->timeLeft ?? static fn(): bool => microtime(true) < $deadline;

        $remaining = $ids;
        while ($remaining !== [] && $timeLeft()) {
            $alerts->report(array_shift($remaining), AccountSecurityChange::StrongAuthNoLongerRequired);
        }
        if ($remaining === []) {
            return;
        }

        (new SchedulerService(new SchedulerRepository($context->connection->getPdo())))->scheduleAfter(
            'core',
            StrongAuthRequirementService::TASK_NOTIFY_LIFTED,
            0,
            ['user_account_ids' => $remaining]
        );
    }

    /**
     * The alert service as the web request builds it, from what the context
     * holds: the core templates only, which is where the security e-mail is.
     */
    private function buildAlerts(TaskContext $context): AccountSecurityAlertService
    {
        $pdo = $context->connection->getPdo();
        $alerts = new AccountSecurityAlertService(
            $context->userAccounts,
            $context->mailService,
            new EmailTemplateRenderer(
                TwigFactory::create(dirname(__DIR__, 3) . '/core/View/templates'),
                new EmailTemplateRegistry(),
                new EmailTemplateOverrideRepository($pdo),
                $context->journal,
                frame: EmailFrame::fromSettings($context->settings)
            ),
            (string) ($context->settings->get('site_name') ?: 'Unité scoute'),
            (string) ($context->settings->get('base_url') ?? ''),
            $context->journal,
            $context->notifications
        );
        $alerts->setPushDeviceAlertSlots(new SecurityAlertSlotRepository($pdo));

        return $alerts;
    }
}
