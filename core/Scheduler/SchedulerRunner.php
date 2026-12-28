<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Scheduler;

use Core\Debug\RequestTimeline;
use Core\Exception\UserFacingMessage;
use Core\Journal\JournalService;
use Core\Mail\MailErrorRedaction;
use Core\Module\ModuleManager;

class SchedulerRunner
{
    /** How much of a failed task's exception message its journal line keeps, in characters. */
    private const ERROR_MAX = 2000;

    /** @var array<string, TaskHandlerInterface> */
    private array $handlers = [];

    /** @var array<string, callable(TaskContext): TaskHandlerInterface> */
    private array $handlerFactories = [];

    private ?ModuleManager $moduleManager = null;
    private ?TaskContext $taskContext = null;

    /** Whether the last processOverdue() was ended by a task (issue #1440). */
    private bool $passStopped = false;

    public function __construct(
        private SchedulerRepository $repository,
        private JournalService $journal
    ) {
    }

    public function setModuleManager(ModuleManager $moduleManager): void
    {
        $this->moduleManager = $moduleManager;
    }

    public function setTaskContext(TaskContext $context): void
    {
        $this->taskContext = $context;
    }

    /**
     * Register a task handler for a given module/task key combination.
     */
    public function registerHandler(string $moduleId, string $taskKey, TaskHandlerInterface $handler): void
    {
        $this->handlers[$moduleId . '::' . $taskKey] = $handler;
    }

    /**
     * Register a handler LAZILY: the factory is invoked — once, with the
     * TaskContext — only when a due task actually needs it. This is what
     * lets the shared scheduler bootstrap declare a handler whose
     * dependency graph is expensive to assemble (inbound mail's consumer
     * registry spans three modules) without every web request paying that
     * construction for a task that fires a few times a day.
     *
     * Resolution order: a directly registered instance wins over a
     * factory, and a factory wins over manifest auto-resolution.
     *
     * @param callable(TaskContext): TaskHandlerInterface $factory
     */
    public function registerHandlerFactory(string $moduleId, string $taskKey, callable $factory): void
    {
        $this->handlerFactories[$moduleId . '::' . $taskKey] = $factory;
    }

    /**
     * Process due tasks, optionally within a time budget.
     *
     * @param float|null $deadline microtime(true) value past which no
     *   further task is STARTED. A task already running always runs to
     *   completion — there is no way to interrupt a handler mid-flight,
     *   and pretending otherwise would leave whatever it was doing half
     *   done. So the budget bounds when the pass stops taking on new
     *   work, not how long the pass lasts; a single slow handler can
     *   still overrun it, which is why the budget is set well under
     *   max_execution_time rather than at it.
     *
     *   Null (the default) means "no budget": every claimed task runs.
     *   That is what the CLI entry point wants, where
     *   max_execution_time is 0 and a single uninterrupted pass is
     *   strictly better than a chain of them.
     *
     * Tasks claimed but not started are handed back to the pending pool
     * before returning — see SchedulerRepository::release().
     *
     * **A task can end the pass** (issue #1440): one that replaces the code
     * or the database under this process asks for it through
     * TaskContext::endPass(), and no task after it runs. Its rows not
     * started are handed back, or left alone when the database they came
     * from is gone ({@see PassEnd}); {@see passStopped()} then tells
     * `public/cron.php` to exit without its end of pass.
     *
     * **Called under `CronPassLock` only** (`public/cron.php`), and the
     * first step depends on it: a row an earlier pass claimed and never
     * started can only belong to a pass that is gone, so it goes straight
     * back to 'pending' (SchedulerRepository::releaseNeverStarted()).
     * `Tests\Architecture\CronPassSingleFlightTest` pins that cron.php is
     * the only production caller.
     */
    public function processOverdue(?float $deadline = null): int
    {
        $this->passStopped = false;
        // A request left by a task run outside a pass (a test, a direct
        // call) must not end this one.
        $this->taskContext?->takePassEnd();

        // First, what a pass that died in the middle of its list left
        // reserved without ever reaching. Without this they waited
        // RECLAIM_AFTER_HOURS behind the one task that killed the pass —
        // every queued mail, every mailbox sync, every reminder — and
        // nothing said so until the reclaim warning six hours later.
        $neverStarted = $this->repository->releaseNeverStarted();
        if ($neverStarted !== []) {
            $count = count($neverStarted);
            $this->journalSafely(
                'scheduler_tasks_released',
                'warning',
                $count === 1
                    ? 'Une tâche planifiée remise en file : un passage précédent du cron l\'avait réservée puis '
                        . 's\'est interrompu avant de la démarrer.'
                    : "{$count} tâches planifiées remises en file : un passage précédent du cron les avait "
                        . 'réservées puis s\'est interrompu avant de les démarrer.',
                ['count' => $count, 'task_ids' => $neverStarted]
            );
        }

        // Then hand back the rows a previous pass STARTED and never
        // finished. Nothing else does — a handler killed outright takes
        // none of the three ways out of a claim, and its row then reads as
        // a live chain forever, so seed() stops re-arming and the task
        // simply stops happening. Reclaiming first means a row freed here
        // is picked up by this very pass rather than waiting for the next
        // one. Each reclaim is an attempt; past the ceiling the row is
        // given up on, since it is the likeliest cause of the dead pass.
        foreach ($this->repository->reclaimAbandoned() as $abandoned) {
            if ($abandoned['abandoned']) {
                $this->journalSafely(
                    'scheduler_task_abandoned',
                    'error',
                    "Tâche planifiée « {$abandoned['task_key']} » abandonnée après {$abandoned['attempts']} "
                        . "tentatives infructueuses, la dernière interrompue avec le passage du cron. "
                        . "Elle est marquée en échec.",
                    [
                        'task_id' => $abandoned['id'],
                        'module_id' => $abandoned['module_id'],
                        'attempts' => $abandoned['attempts'],
                    ]
                );
                $this->tellHandlerItWasAbandoned($abandoned);
                continue;
            }

            $this->journalSafely(
                'scheduler_task_reclaimed',
                'warning',
                "Tâche planifiée « {$abandoned['task_key']} » reprise : elle était retenue depuis trop "
                    . 'longtemps par une passe qui ne l\'a jamais terminée.',
                [
                    'task_id' => $abandoned['id'],
                    'module_id' => $abandoned['module_id'],
                    'attempts' => $abandoned['attempts'],
                ]
            );
        }

        RequestTimeline::mark('scheduler_claim_overdue_start');
        $tasks = $this->repository->claimOverdue();
        RequestTimeline::mark('scheduler_claim_overdue_done', ['task_count' => count($tasks)]);
        $processed = 0;
        $released = 0;
        $started = 0;

        foreach ($tasks as $index => $task) {
            // Checked before starting a task, never in the middle of one.
            // The first task of a pass always runs, however late the pass
            // began: a budget that can decline to do anything at all would
            // let a chain spin forever, hopping and achieving nothing.
            // Counted as STARTED, not as succeeded — a first task that
            // throws still consumed the pass's one guaranteed slot, and
            // gating on $processed would let a queue of failing tasks
            // ignore the budget entirely.
            if ($deadline !== null && $started > 0 && microtime(true) >= $deadline) {
                foreach (array_slice($tasks, $index) as $unrun) {
                    $this->repository->release((int) $unrun['id']);
                    $released++;
                }
                RequestTimeline::mark('scheduler_budget_exhausted', [
                    'processed' => $processed,
                    'released' => $released,
                ]);
                break;
            }

            // Stamped before anything can fail, so that a pass dying from
            // here on leaves THIS row as the one that was running, and the
            // rows after it as never started. A row this call cannot stamp
            // is no longer this pass's to run.
            if (!$this->markStarted((int) $task['id'])) {
                continue;
            }

            $started++;
            $handlerKey = $task['module_id'] . '::' . $task['task_key'];
            $taskStart = microtime(true);
            $doneInMs = null;
            RequestTimeline::mark('scheduler_task_start:' . $handlerKey, ['task_id' => $task['id']]);
            $handler = $this->resolveHandler((string) $task['module_id'], (string) $task['task_key']);

            if ($handler === null) {
                $this->repository->markFailed(
                    (int) $task['id'],
                    'No handler registered for ' . $handlerKey
                );
                $this->journalSafely(
                    'scheduler_task_failed',
                    'error',
                    "Tâche planifiée « {$task['task_key']} » échouée : aucun gestionnaire enregistré",
                    ['task_id' => $task['id'], 'module_id' => $task['module_id']]
                );
                continue;
            }

            try {
                $payload = $task['payload'] !== null ? json_decode($task['payload'], true) : [];
                $payload = is_array($payload) ? $payload : [];
                // Reserved key: available to every handler regardless of
                // what it originally passed as payload, so any
                // TaskHandlerInterface can call
                // $context->notifications->notify(...) without every
                // caller of SchedulerService::schedule() having to thread
                // this through manually.
                $payload['requested_by_user_account_id'] = isset($task['requested_by_user_account_id'])
                    ? (int) $task['requested_by_user_account_id']
                    : null;
                // A second reserved key, for the same reason and with a
                // narrower use: a handler that creates something the rest
                // of the site must not destroy while the task runs has to
                // be able to say so in its OWN row, which means knowing
                // which row it is. RestoreBackupHandler is the caller —
                // its safety copy exists from the moment it is written,
                // and nothing outside the task could tell it apart from
                // an ordinary old backup until the payload said so.
                $payload['scheduled_action_id'] = (int) $task['id'];
                $context = $this->taskContext ?? $this->createFallbackContext();
                $handler->handle($payload, $context);
                $this->repository->markDone((int) $task['id']);
                $processed++;
                $durationMs = (int) round((microtime(true) - $taskStart) * 1000);
                RequestTimeline::mark(
                    'scheduler_task_done:' . $handlerKey,
                    ['task_id' => $task['id'], 'duration_ms' => $durationMs]
                );
                $doneInMs = $durationMs;
            } catch (\Throwable $e) {
                // scheduled_actions.last_error is written here and rendered
                // much later, inside a <pre>, on Configuration > Actions
                // planifiées (config/scheduled.html.twig). This is a
                // background handler catching \Throwable, so without the
                // gate any library's own English — a PDO error naming a
                // column, an SMTP transcript — lands on that page. The
                // journal entry below still carries the real text.
                $this->repository->markFailed(
                    (int) $task['id'],
                    UserFacingMessage::from(
                        $e,
                        "La tâche « {$task['task_key']} » a échoué. Le détail technique est dans le journal des "
                        . 'événements (Configuration > Journal).'
                    )
                );
                $durationMs = (int) round((microtime(true) - $taskStart) * 1000);
                RequestTimeline::mark(
                    'scheduler_task_failed:' . $handlerKey,
                    ['task_id' => $task['id'], 'duration_ms' => $durationMs]
                );
                // The exception's own text goes in the context, bounded, and
                // never in the description: a remote service's answer or a
                // SQL error quoting its query easily passes the column's 500
                // characters (issue #1438).
                $this->journalSafely(
                    'scheduler_task_failed',
                    'error',
                    "Tâche planifiée « {$task['task_key']} » échouée",
                    [
                        'task_id' => $task['id'],
                        'module_id' => $task['module_id'],
                        'duration_ms' => $durationMs,
                        'error_class' => $e::class,
                        // Addresses removed, as from every mail error that
                        // reaches the journal (SECURITY.md §11, #1522 review):
                        // a task's exception can quote a recipient.
                        'error' => JournalService::fit(
                            MailErrorRedaction::addressesRemoved($e->getMessage()),
                            self::ERROR_MAX
                        ),
                    ]
                );
            }

            // Only a task someone asked for says it finished (issue #1451).
            // A recurring chain's run is routine: Configuration > Actions
            // planifiées shows each row's status and planned time, and a line
            // per run made the journal some 700 lines a day of « terminée »
            // on an idle installation, burying the one a reader came for.
            // A failure is journaled above whoever scheduled the task.
            //
            // Journaled once the task is settled, outside the try: a
            // journal line that went wrong must not turn a task that
            // succeeded into one marked failed (issue #1438).
            if ($doneInMs !== null && self::wasRequested($task)) {
                $this->journalSafely(
                    'scheduler_task_done',
                    'info',
                    "Tâche planifiée « {$task['task_key']} » terminée",
                    ['task_id' => $task['id'], 'module_id' => $task['module_id'], 'duration_ms' => $doneInMs]
                );
            }

            // Read whether the task succeeded or threw: one that replaced
            // half the tree or half the database before failing leaves the
            // next task no sounder ground than one that finished.
            $end = $this->taskContext?->takePassEnd();
            if ($end !== null) {
                $this->stopPass($task, array_slice($tasks, $index + 1), $end);
                break;
            }
        }

        return $processed;
    }

    /**
     * Whether a person asked for this run — « générer maintenant », an
     * update started from the page — rather than a recurring chain
     * re-arming itself. Its finish is what that person comes to the
     * journal to check, so it keeps its line.
     *
     * @param array<string, mixed> $task
     */
    private static function wasRequested(array $task): bool
    {
        return isset($task['requested_by_user_account_id']) && (int) $task['requested_by_user_account_id'] > 0;
    }

    /**
     * Whether the last processOverdue() was ended by a task that replaced
     * the code or the database (issue #1440). `public/cron.php` exits on
     * true: its end of pass — the probes, the purges, the end stamp —
     * would run on the very ground the task replaced.
     */
    public function passStopped(): bool
    {
        return $this->passStopped;
    }

    /**
     * End the pass after $task, which asked for it, and settle the rows it
     * claimed and has not started.
     *
     * @param array<string, mixed> $task
     * @param array<int, array<string, mixed>> $notStarted
     */
    private function stopPass(array $task, array $notStarted, PassEnd $end): void
    {
        $this->passStopped = true;
        $released = 0;
        if ($end === PassEnd::ReleaseRemaining) {
            foreach ($notStarted as $row) {
                // A row this cannot hand back stays reserved and never
                // started, which the next pass's releaseNeverStarted()
                // hands back anyway: a database the task left half-written
                // must not turn the end of the pass into a crash.
                try {
                    $this->repository->release((int) $row['id']);
                    $released++;
                } catch (\Throwable) {
                }
            }
        }
        $abandoned = count($notStarted) - $released;

        RequestTimeline::mark('scheduler_pass_stopped', [
            'task_id' => $task['id'],
            'released' => $released,
            'abandoned' => $abandoned,
        ]);
        $this->journalSafely(
            'scheduler_pass_stopped',
            'info',
            "Passage du cron arrêté après la tâche « {$task['task_key']} », qui a remplacé le code ou la base "
                . 'de données : les tâches suivantes attendent le prochain passage.',
            [
                'task_id' => $task['id'],
                'task_key' => $task['task_key'],
                'released' => $released,
                'abandoned' => $abandoned,
            ]
        );
    }

    /**
     * SchedulerRepository::markStarted(), on a table that may not have the
     * column yet.
     *
     * Some tasks replace the whole database under the pass that runs them
     * (`Task\RestoreBackupHandler`, an update's rollback), and a backup
     * taken before `started_at` existed has none. Such a task ends its pass
     * since issue #1440, so no row after it is stamped on the restored
     * schema any more; the tolerance stays, because an error here would
     * kill a pass over a column the next migration adds. The task runs as
     * it would have before the column existed; the next pass migrates the
     * schema first.
     */
    private function markStarted(int $taskId): bool
    {
        try {
            return $this->repository->markStarted($taskId);
        } catch (\PDOException $e) {
            // Only the missing column. Any other failure goes up before the
            // handler runs (#1554 review): a task started without its stamp
            // and then killed would be handed back as never started,
            // escaping both the six-hour delay and the attempt count. Left
            // unstamped, the row is released at the next pass — correctly,
            // since nothing of it ran.
            if (!SchedulerRepository::isMissingColumn($e)) {
                throw $e;
            }

            return true;
        }
    }

    private function createFallbackContext(): TaskContext
    {
        // Should never be called in production — TaskContext must be set during boot
        throw new \RuntimeException('TaskContext not set on SchedulerRunner');
    }

    /**
     * The handler for a task: one registered directly, else one a registered
     * factory builds on first use (the instance then serves the rest of the
     * pass), else the class the module declares.
     */
    private function resolveHandler(string $moduleId, string $taskKey): ?TaskHandlerInterface
    {
        $handlerKey = $moduleId . '::' . $taskKey;
        $handler = $this->handlers[$handlerKey] ?? null;

        if ($handler === null && isset($this->handlerFactories[$handlerKey])) {
            $handler = ($this->handlerFactories[$handlerKey])($this->taskContext ?? $this->createFallbackContext());
            $this->handlers[$handlerKey] = $handler;
        }

        if ($handler === null && $this->moduleManager !== null) {
            $handlerClass = $this->moduleManager->getTaskHandler($moduleId, $taskKey);
            if ($handlerClass !== null && class_exists($handlerClass)) {
                /** @var TaskHandlerInterface $handler */
                $handler = new $handlerClass();
            }
        }

        return $handler;
    }

    /**
     * A task given up on tells its handler, when the handler has something
     * to put right (#2148): the video it was converting, the album it was
     * moving. Whatever goes wrong here is journaled and the pass goes on —
     * the row is already failed, and the next task must still run.
     *
     * @param array{
     *     id: int, module_id: string, task_key: string, attempts: int, abandoned: bool, payload: ?string
     * } $abandoned
     */
    private function tellHandlerItWasAbandoned(array $abandoned): void
    {
        try {
            $handler = $this->resolveHandler($abandoned['module_id'], $abandoned['task_key']);
            if (!$handler instanceof AbandonAwareTaskHandler) {
                return;
            }
            $payload = $abandoned['payload'] !== null ? json_decode($abandoned['payload'], true) : [];
            $handler->onAbandoned(
                is_array($payload) ? $payload : [],
                $this->taskContext ?? $this->createFallbackContext()
            );
        } catch (\Throwable $e) {
            $this->journalSafely(
                'scheduler_task_abandon_hook_failed',
                'error',
                "Tâche planifiée « {$abandoned['task_key']} » abandonnée : ce qu'elle traitait n'a pas pu être "
                    . 'marqué en échec.',
                [
                    'task_id' => $abandoned['id'],
                    'module_id' => $abandoned['module_id'],
                    'error' => $e::class,
                ]
            );
        }
    }

    /**
     * A journal line of the runner's own, written without ever stopping
     * the pass (issue #1438). The runner writes from the catch block that
     * reports a failed task and between two tasks of one pass: a journal
     * that cannot be written there would replace the task's own failure
     * with its own, end the loop, and leave the tasks claimed by this pass
     * stuck in `processing`. The line goes to the PHP error log instead.
     *
     * @param array<string, mixed> $context
     */
    private function journalSafely(string $type, string $level, string $description, array $context): void
    {
        try {
            $this->journal->log('core', $type, $level, $description, $context);
        } catch (\Throwable $e) {
            // The line itself, then why it could not be written: what the
            // journal would have kept (which task, and why it failed) is
            // the part an operator needs (#1522 review).
            $encoded = json_encode($context, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            error_log(sprintf(
                'ScoutMagic scheduler: could not journal %s « %s » %s (%s: %s)',
                $type,
                JournalService::fit($description, JournalService::DESCRIPTION_MAX),
                $encoded !== false ? $encoded : '{}',
                $e::class,
                JournalService::fit($e->getMessage(), 300)
            ));
        }
    }
}
