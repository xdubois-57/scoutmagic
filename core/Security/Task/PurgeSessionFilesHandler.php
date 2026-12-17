<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Task;

use Core\Scheduler\RecurringRun;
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
 * rather than a day, until the backlog is gone, and carries in its payload
 * how many session files it kept: the next pass skips that many before
 * judging any. Reopening the directory starts again in the same order, so
 * without that offset a first stretch of live sessions larger than the
 * bound would take every pass and never let one reach the files after it.
 * Skipping a name costs no `stat()`, so the bound on the work still holds.
 *
 * **Never a file in use**: PHP holds an exclusive lock on a session file
 * while a request uses it. A file is deleted only under that same lock,
 * after its age and size are read again — a request that wrote to it since
 * keeps it, and one that holds it right now makes the purge pass it by.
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
        /** @var array{deleted: int, complete: bool, skip: int} $result set by the run, read by the re-arm */
        $result = ['deleted' => 0, 'complete' => true, 'skip' => 0];
        RecurringRun::run(
            $context,
            'core',
            self::TASK_KEY,
            function () use ($context, $payload, &$result): void {
                $skip = $payload['skip'] ?? 0;
                $result = $this->purge(time(), self::MAX_ENTRIES_PER_PASS, is_int($skip) ? max(0, $skip) : 0);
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
            },
            static function () use ($context, &$result): void {
                // Armed whether the purge worked or threw, as the other purges.
                (new SchedulerService(new SchedulerRepository($context->connection->getPdo())))->rearmAfter(
                    'core',
                    self::TASK_KEY,
                    self::REFERENCE,
                    $result['complete'] ? self::INTERVAL_SECONDS : self::CATCH_UP_SECONDS,
                    $result['complete'] ? [] : ['skip' => $result['skip']]
                );
            }
        );
    }

    /**
     * @param int $skip session files a previous pass kept, passed over
     *   without being judged
     * @return array{deleted: int, complete: bool, skip: int} how many files
     *   went, whether the directory was looked at to its end, and the offset
     *   the next pass starts from when it was not
     */
    public function purge(int $now, int $maxEntries = self::MAX_ENTRIES_PER_PASS, int $skip = 0): array
    {
        $directory = $this->directory ?? SessionManager::savePath();
        if (!is_dir($directory)) {
            return ['deleted' => 0, 'complete' => true, 'skip' => 0];
        }

        $handle = @opendir($directory);
        if ($handle === false) {
            return ['deleted' => 0, 'complete' => true, 'skip' => 0];
        }

        $deleted = 0;
        $kept = 0;
        $passed = 0;
        $seen = 0;
        $complete = true;
        try {
            while (($name = readdir($handle)) !== false) {
                // Only PHP's own files: anything else in the directory is
                // not this task's to judge.
                if (!str_starts_with($name, 'sess_')) {
                    continue;
                }
                if ($passed < $skip) {
                    $passed++;
                    continue;
                }
                if (++$seen > $maxEntries) {
                    $complete = false;
                    break;
                }

                if ($this->deleteIfStale($directory . '/' . $name, $now)) {
                    $deleted++;
                } else {
                    $kept++;
                }
            }
        } finally {
            closedir($handle);
        }

        return ['deleted' => $deleted, 'complete' => $complete, 'skip' => $complete ? 0 : $passed + $kept];
    }

    private function deleteIfStale(string $path, int $now): bool
    {
        clearstatcache(true, $path);
        if (!$this->isStale(@filemtime($path), @filesize($path), $now)) {
            return false;
        }

        $file = @fopen($path, 'r+');
        if ($file === false) {
            return false;
        }
        try {
            // A request using the file holds this lock: leave it alone.
            if (!flock($file, LOCK_EX | LOCK_NB)) {
                return false;
            }
            clearstatcache(true, $path);
            $stat = fstat($file);
            // Read again under the lock: a request may have written since.
            if ($stat === false || !$this->isStale($stat['mtime'], $stat['size'], $now)) {
                return false;
            }

            return @unlink($path);
        } finally {
            fclose($file);
        }
    }

    private function isStale(int|false $modified, int|false $size, int $now): bool
    {
        if ($modified === false || $size === false) {
            return false;
        }
        $age = $now - $modified;

        return $age > SessionManager::COOKIE_LIFETIME_SECONDS
            || ($size === 0 && $age > self::EMPTY_FILE_MAX_AGE_SECONDS);
    }
}
