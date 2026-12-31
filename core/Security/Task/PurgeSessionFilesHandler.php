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
use Core\Security\AuthSession;
use Core\Security\SessionManager;
use Core\Security\WebAuthnService;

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
 *   anyway. That lifetime is 30 days, or 90 after the installed
 *   application last had the cookie sent again (issue #2261, D17): a file
 *   idle for 30 to 90 days is read, and kept only while the date of that
 *   extension, which SessionStore::prepend() writes as its FIRST key, is
 *   less than 90 days old — the very rule SessionRevalidator applies.
 *   Past 90 days it goes unread;
 * - a PASSING file older than a day: empty, or holding nothing but what a
 *   visit leaves behind by itself — the CSRF token every page writes, the
 *   page to return to after signing in, a flash message never shown
 *   (issue #1918), a passkey challenge never answered (issue #2043).
 *   Such a visitor never signed in and did not come back; a
 *   form left open longer is answered « Votre session a expiré », which a
 *   reload settles.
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
 * keeps it, and one that holds it right now makes the purge pass it by. One
 * that had opened it and was still waiting for that lock finds it gone, and
 * SessionManager::reopenIfPurged() puts its file back (issue #2000).
 */
class PurgeSessionFilesHandler implements TaskHandlerInterface
{
    public const TASK_KEY = 'purge_session_files';
    public const REFERENCE = 'daily';

    /** How many directory entries one pass looks at, at most. */
    public const MAX_ENTRIES_PER_PASS = 20000;

    /** A passing file older than this was a visit that never signed in. */
    public const PASSING_FILE_MAX_AGE_SECONDS = 86400;

    /** A passing file is a few hundred octets; a larger one is not read. */
    private const PASSING_FILE_MAX_BYTES = 16384;

    /** Enough of a file's head to hold its first key when that is the extension's date. */
    private const EXTENSION_HEAD_BYTES = 64;

    /**
     * What a visit writes without anybody doing anything: CsrfGuard's token,
     * LoginReturn's path and FlashMessage's message — and the challenge of a
     * passkey sign-in never finished, which lapses within minutes and which
     * anybody can ask for (issue #2043). Any other key — a
     * sign-in, a link awaited, a code typed — keeps the file its 30 days
     * (or the installed application's 90, see above).
     */
    private const PASSING_KEYS = [
        '_csrf_token',
        '_login_return',
        '_flash_message',
        WebAuthnService::SESSION_AUTHENTICATION_CHALLENGE,
    ];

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
        if (!$this->mayBeStale(@filemtime($path), @filesize($path), $now)) {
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
            if ($stat === false || !$this->mayBeStale($stat['mtime'], $stat['size'], $now)) {
                return false;
            }
            $age = $now - $stat['mtime'];
            if ($age > SessionManager::INSTALLED_APP_IDLE_LIFETIME_SECONDS) {
                return @unlink($path);
            }
            if ($age > SessionManager::COOKIE_LIFETIME_SECONDS) {
                // Past a browser's thirty days: only the installed
                // application's session may still be live. A head that
                // could not be read proves nothing: kept, until 90 days.
                $head = fread($file, self::EXTENSION_HEAD_BYTES);

                return $head !== false && !self::isExtendedBeyond($head, $now) && @unlink($path);
            }
            // A file that could not be read whole proves nothing: kept.
            $data = stream_get_contents($file);
            if ($data === false || strlen($data) !== $stat['size'] || !self::isPassing($data)) {
                return false;
            }

            return @unlink($path);
        } finally {
            fclose($file);
        }
    }

    /** What the age and the size alone can tell, before the file is read. */
    private function mayBeStale(int|false $modified, int|false $size, int $now): bool
    {
        if ($modified === false || $size === false) {
            return false;
        }
        $age = $now - $modified;

        return $age > SessionManager::COOKIE_LIFETIME_SECONDS
            || ($size <= self::PASSING_FILE_MAX_BYTES && $age > self::PASSING_FILE_MAX_AGE_SECONDS);
    }

    /**
     * Whether a session file, of which $head is the start, was extended by the
     * installed application less than its idle lifetime before $now
     * (SessionManager::cookieExpiresAt()). Only its FIRST key is looked at,
     * an integer and nothing else: a value further on, which a visitor may
     * have typed, can never pass for it.
     */
    private static function isExtendedBeyond(string $head, int $now): bool
    {
        $pattern = '/\A' . preg_quote(AuthSession::COOKIE_EXTENDED_KEY, '/') . '\|i:(\d{1,19});/';
        if (preg_match($pattern, $head, $match) !== 1) {
            return false;
        }

        return min((int) $match[1], $now) + SessionManager::INSTALLED_APP_IDLE_LIFETIME_SECONDS > $now;
    }

    /**
     * Whether a session file holds nothing but the passing keys, in the
     * format of PHP's `php` serialize handler, which SessionManager sets.
     * The file is read, never unserialized: nothing is built from it, and
     * anything this does not recognise keeps the file. SessionManager asks
     * the same of a session before putting its purged file back.
     */
    public static function isPassing(string $data): bool
    {
        $offset = 0;
        while ($offset < strlen($data)) {
            if (preg_match('/\G([^|]++)\|/', $data, $key, 0, $offset) !== 1
                || !in_array($key[1], self::PASSING_KEYS, true)
            ) {
                return false;
            }
            $offset = self::skipValue($data, $offset + strlen($key[0]));
            if ($offset === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * The offset past one serialized string or integer, or one array of them, starting
     * at $offset — null for anything else.
     */
    private static function skipValue(string $data, int $offset): ?int
    {
        if (preg_match('/\Gs:(\d{1,5}):"/', $data, $string, 0, $offset) === 1) {
            $end = $offset + strlen($string[0]) + (int) $string[1];

            return substr($data, $end, 2) === '";' ? $end + 2 : null;
        }
        if (preg_match('/\Gi:\d{1,20};/', $data, $integer, 0, $offset) === 1) {
            return $offset + strlen($integer[0]);
        }
        if (preg_match('/\Ga:(\d{1,2}):\{/', $data, $array, 0, $offset) !== 1) {
            return null;
        }
        $offset += strlen($array[0]);
        // A key and a value for each entry.
        for ($i = 0; $i < 2 * (int) $array[1] && $offset !== null; $i++) {
            $offset = self::skipValue($data, $offset);
        }

        return $offset !== null && substr($data, $offset, 1) === '}' ? $offset + 1 : null;
    }
}
