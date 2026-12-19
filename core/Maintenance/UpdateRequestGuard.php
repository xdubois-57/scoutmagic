<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Maintenance;

use Core\Database\AdvisoryLock;
use Core\Scheduler\SchedulerService;

/**
 * One installation per target, whoever asks for it (issue #1869).
 *
 * Every entry point that queues an install — « Installer maintenant » on
 * either channel, the push webhook, the release webhook — used to create a
 * new `update_history` row and a new `install_update` task without asking
 * whether one was already alive for that version. Two clicks a minute apart
 * on the development channel queued two installs of the same commit, both
 * waiting for its CI artifact; nothing below the entry points could tell
 * that the second was a duplicate rather than a deliberate retry, so each
 * could go on to take its own safety backup and install.
 *
 * **What this guards, and what it leaves alone.** It sits in front of the
 * entry points only. The install itself — `Task\InstallUpdateHandler`,
 * `InstallLock`, `UpdateHistoryRepository::claimPendingForBackup()`, the
 * watchdog, the push supersede chain, the migration resume — is untouched:
 * those protect the phases they protect, and this answers a different
 * question, « is this request a duplicate? », before any of them is asked.
 *
 * **Atomic, not read-then-create.** {@see serialized()} holds a named lock
 * ({@see AdvisoryLock}) across the check and the creation, so two tabs, two
 * administrators, or a click and a webhook arriving together are put one
 * after the other: the second finds the row the first wrote. It waits a few
 * seconds for the holder rather than refusing at once, because the holder's
 * critical section is a couple of queries long.
 *
 * **Alive, not merely unfinished.** A row is a live attempt when it is
 * `pending` AND a queued or running `install_update` task carries its id —
 * the same test `AbandonedInstallSweeper` closes orphans by — or when it is
 * running and has not gone silent past the watchdog's threshold
 * ({@see UpdateHistoryRepository::isStalled()}). An orphaned or stalled row
 * therefore never blocks a legitimate retry, and a failed, rolled back or
 * skipped one is not looked at at all.
 */
final class UpdateRequestGuard
{
    public const LOCK_NAME = 'scoutmagic_update_request';

    /**
     * How long a request waits for another one's check-and-create. That
     * section is a few queries; five seconds is only ever reached by a
     * request stuck on something else, and refusing then is the honest
     * answer.
     */
    private const LOCK_WAIT_SECONDS = 5;

    private const UNFINISHED_ACTIVE = ['backing_up', 'downloading', 'installing', 'migrating'];

    /**
     * Built from the two collaborators every entry point already holds, so
     * no constructor of theirs had to move: the lock is taken on the
     * repository's own connection, the one its rows are written through.
     */
    public function __construct(
        private UpdateHistoryRepository $updateHistoryRepository,
        private SchedulerService $schedulerService
    ) {
    }

    /**
     * Runs $work with the request lock held, and answers its result — or
     * null when the lock could not be had, which the caller reports as
     * « another request is being handled ».
     *
     * @template T
     * @param callable(): T $work
     * @return T|null
     */
    public function serialized(callable $work): mixed
    {
        $pdo = $this->updateHistoryRepository->connection();
        if (!AdvisoryLock::acquire($pdo, self::LOCK_NAME, self::LOCK_WAIT_SECONDS)) {
            return null;
        }

        try {
            return $work();
        } finally {
            AdvisoryLock::release($pdo, self::LOCK_NAME);
        }
    }

    /**
     * The newest live attempt — at $versionTo when one is given, at any
     * version otherwise (what the Maintenance page reports).
     *
     * $downloadUrl narrows « the same target » further when both sides know
     * it: the same version number fetched from another repository, after
     * the settings changed, is not the same install.
     */
    public function liveAttempt(?string $versionTo = null, ?string $downloadUrl = null): ?LiveUpdateAttempt
    {
        return $this->liveAttempts($versionTo, $downloadUrl)[0] ?? null;
    }

    /**
     * Every live attempt, newest first, under the same filters as
     * {@see liveAttempt()} — which answers the first of them. The newest one
     * is not the one aiming highest: a manual install of an older version can
     * be created after a scheduled install of a newer one (issue #1897).
     *
     * @return list<LiveUpdateAttempt>
     */
    public function liveAttempts(?string $versionTo = null, ?string $downloadUrl = null): array
    {
        $unfinished = $this->updateHistoryRepository->findUnfinished();
        if ($unfinished === []) {
            return [];
        }

        $tasks = $this->liveTasksByHistoryId();
        $live = [];
        foreach ($unfinished as $history) {
            if ($versionTo !== null && $history->versionTo !== $versionTo) {
                continue;
            }

            $task = $tasks[$history->id] ?? null;
            if (!$this->isAlive($history, $task)) {
                continue;
            }

            if ($downloadUrl !== null && $task !== null && !self::sameDownloadUrl($task, $downloadUrl)) {
                continue;
            }

            $live[] = new LiveUpdateAttempt($history, $task);
        }

        return $live;
    }

    /**
     * @param array<string, mixed>|null $task
     */
    private function isAlive(UpdateHistory $history, ?array $task): bool
    {
        if ($history->status === 'pending') {
            return $task !== null;
        }

        return in_array($history->status, self::UNFINISHED_ACTIVE, true)
            && !$this->updateHistoryRepository->isStalled($history);
    }

    /**
     * Case-insensitive (#1869 review): the webhook builds a development
     * artifact URL from GitHub's own spelling of the repository, the manual
     * install from the settings as typed, and isConfiguredRepository()
     * already holds the two the same repository — GitHub names and commit
     * SHAs are case-insensitive.
     *
     * @param array<string, mixed> $task
     */
    private static function sameDownloadUrl(array $task, string $downloadUrl): bool
    {
        $payload = json_decode((string) ($task['payload'] ?? ''), true);
        $queued = is_array($payload) ? (string) ($payload['download_url'] ?? '') : '';

        return $queued === '' || strcasecmp($queued, $downloadUrl) === 0;
    }

    /**
     * Queued or running `install_update` tasks, by the history row they
     * carry. The same reading `AbandonedInstallSweeper` closes orphans by,
     * so the two can never disagree about which pending row is alive.
     *
     * @return array<int, array<string, mixed>>
     */
    private function liveTasksByHistoryId(): array
    {
        $tasks = [];
        foreach ($this->schedulerService->findLiveForTask('core', 'install_update') as $row) {
            if (!in_array((string) ($row['status'] ?? ''), ['pending', 'processing'], true)) {
                continue;
            }
            $payload = json_decode((string) ($row['payload'] ?? ''), true);
            $historyId = is_array($payload) ? (int) ($payload['history_id'] ?? 0) : 0;
            if ($historyId > 0 && !isset($tasks[$historyId])) {
                $tasks[$historyId] = $row;
            }
        }

        return $tasks;
    }
}
