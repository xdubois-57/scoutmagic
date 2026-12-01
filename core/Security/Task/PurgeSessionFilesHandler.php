<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Task;

use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;
use Core\Security\SessionManager;

/**
 * Empties the session directory of what no browser can use any more
 * (issue #1537).
 *
 * Every request of an initialised site opens a session, and a request
 * without a cookie — a crawler, a webhook, a calendar client polling every
 * few minutes — leaves an empty file behind. PHP's own collector was
 * trusted to remove them, and on the Debian and Ubuntu packages it never
 * runs (`session.gc_probability = 0`, and their cron job cleans only
 * `/var/lib/php/sessions`): the files piled up for ever, until a
 * hosting account ran out of inodes.
 *
 * Two kinds go:
 *
 * - a file not written for longer than the cookie's lifetime: no browser
 *   still holds a cookie for it, and SessionRevalidator would refuse it
 *   anyway;
 * - an EMPTY file older than a day: a visit that never signed in and never
 *   came back.
 *
 * **Bounded per pass**: a directory that already holds hundreds of
 * thousands of files is not walked in one go — the scheduler pass would
 * stall on it. A pass that reaches the bound comes back in a few minutes
 * rather than a day, until the backlog is gone.
 */
class PurgeSessionFilesHandler implements TaskHandlerInterface
{
    public const TASK_KEY = 'purge_session_files';
    public const REFERENCE = 'daily';

    /** How many directory entries one pass looks at, at most. */
    public const MAX_ENTRIES_PER_PASS = 20000;

    /** An empty file older than this was a visit that never signed in. */
    public const EMPTY_FILE_MAX_AGE_SECONDS = 86400;

    private const INTERVAL_SECONDS = 86400;

    /** The next pass, when this one stopped at its bound. */
    private const CATCH_UP_SECONDS = 300;

    public function __construct(private ?string $directory = null)
    {
    }

    public function handle(array $payload, TaskContext $context): void
    {
        $result = ['deleted' => 0, 'complete' => true];
        try {
            $result = $this->purge(time());
            if ($result['deleted'] > 0) {
                // A count, never a session id: an id is a credential.
                $context->journal->log(
                    'core',
                    'session_files_purged',
                    'info',
                    sprintf('%d fichier(s) de session périmé(s) supprimé(s).', $result['deleted']),
                    ['deleted' => $result['deleted'], 'complete' => $result['complete']]
                );
            }
        } finally {
            // Armed whether the purge worked or threw, as the other purges.
            (new SchedulerService(new SchedulerRepository($context->connection->getPdo())))->rearmAfter(
                'core',
                self::TASK_KEY,
                self::REFERENCE,
                $result['complete'] ? self::INTERVAL_SECONDS : self::CATCH_UP_SECONDS
            );
        }
    }

    /**
     * @return array{deleted: int, complete: bool} how many files went, and
     *   whether the whole directory was looked at
     */
    public function purge(int $now, int $maxEntries = self::MAX_ENTRIES_PER_PASS): array
    {
        $directory = $this->directory ?? SessionManager::savePath();
        if (!is_dir($directory)) {
            return ['deleted' => 0, 'complete' => true];
        }

        $handle = @opendir($directory);
        if ($handle === false) {
            return ['deleted' => 0, 'complete' => true];
        }

        $deleted = 0;
        $seen = 0;
        $complete = true;
        try {
            while (($name = readdir($handle)) !== false) {
                // Only PHP's own files: anything else in the directory is
                // not this task's to judge.
                if (!str_starts_with($name, 'sess_')) {
                    continue;
                }
                if (++$seen > $maxEntries) {
                    $complete = false;
                    break;
                }

                $path = $directory . '/' . $name;
                clearstatcache(true, $path);
                $modified = @filemtime($path);
                $size = @filesize($path);
                if ($modified === false || $size === false) {
                    continue;
                }

                $age = $now - $modified;
                $stale = $age > SessionManager::COOKIE_LIFETIME_SECONDS
                    || ($size === 0 && $age > self::EMPTY_FILE_MAX_AGE_SECONDS);
                if ($stale && @unlink($path)) {
                    $deleted++;
                }
            }
        } finally {
            closedir($handle);
        }

        return ['deleted' => $deleted, 'complete' => $complete];
    }
}
