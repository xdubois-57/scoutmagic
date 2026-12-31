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
use Core\Security\StrongAuthPolicy;
use Core\Security\StrongAuthRepository;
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
 * The payload carries account ids and the role each was required by — no
 * address — and each is checked again before anything is sent. The alert
 * counts in the switch's budget
 * (AccountSecurityAlertService::STRONG_AUTH_ALERTS_PER_WINDOW), so a role
 * ticked and unticked over and over does not flood anybody.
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
        $accounts = self::accountsOf($payload);
        if ($accounts === []) {
            return;
        }

        $alerts = $this->alerts !== null ? ($this->alerts)($context) : $this->buildAlerts($context);
        $deadline = microtime(true) + self::TIME_BUDGET_SECONDS;
        $timeLeft = $this->timeLeft ?? static fn(): bool => microtime(true) < $deadline;
        $facts = new StrongAuthRepository($context->connection->getPdo());

        $remaining = $accounts;
        while ($remaining !== [] && $timeLeft()) {
            $account = array_shift($remaining);
            if ($this->stillLifted($account, $facts, $context)) {
                $alerts->report($account['id'], AccountSecurityChange::StrongAuthNoLongerRequired);
            }
        }
        if ($remaining === []) {
            return;
        }

        (new SchedulerService(new SchedulerRepository($context->connection->getPdo())))->scheduleAfter(
            'core',
            StrongAuthRequirementService::TASK_NOTIFY_LIFTED,
            0,
            ['accounts' => $remaining]
        );
    }

    /**
     * Checked again at sending, since the task may run a while after the
     * save: the account still exists, has not chosen the connexion renforcée
     * since, and the role it was required by has not been ticked again. A
     * role that changed in between is the one case left — the e-mail then
     * says the requirement was lifted, and the next sign-in tells the truth.
     *
     * @param array{id: int, role: string} $account
     */
    private function stillLifted(array $account, StrongAuthRepository $facts, TaskContext $context): bool
    {
        $now = $facts->factsOf($account['id']);
        if ($now === null || $now['chosen']) {
            return false;
        }
        $required = explode(',', (string) ($context->settings->get(StrongAuthPolicy::SETTING_REQUIRED_ROLES) ?? ''));

        return !in_array($account['role'], $required, true);
    }

    /**
     * The accounts of the payload, each once, malformed entries dropped.
     *
     * @param array<string, mixed> $payload
     * @return list<array{id: int, role: string}>
     */
    private static function accountsOf(array $payload): array
    {
        $accounts = [];
        foreach ((array) ($payload['accounts'] ?? []) as $entry) {
            if (!is_array($entry) || !is_int($entry['id'] ?? null) || !is_string($entry['role'] ?? null)) {
                continue;
            }
            $accounts[$entry['id']] = ['id' => $entry['id'], 'role' => $entry['role']];
        }

        return array_values($accounts);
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
