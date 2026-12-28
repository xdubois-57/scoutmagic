<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Database;

/**
 * A named MySQL/MariaDB advisory lock — the mechanism, once.
 *
 * Three places serialise work this way, and each had its own copy of these
 * twenty lines: `Maintenance\InstallLock` (nothing overwrites the live
 * tree twice at once), `MigrationRunner` (one process diffs and applies
 * the schema), and `Scheduler\CronPassLock` (one cron pass at a time).
 * Three copies of a concurrency primitive is three places for it to drift,
 * and the copies had already begun to: two spelled the SQLite fallback
 * differently and one had lost the `closeCursor()` rationale. A fourth
 * caller, `Modules\SupportDashboard\Repository\SupportReportRateLimitRepository::
 * reserve()`, takes a lock PER ADDRESS rather than one global name, to make
 * a count-then-insert atomic; the rules below hold for it unchanged.
 *
 * What each caller keeps is what is actually specific to it — its lock
 * NAME and the docblock explaining what it protects and why. What lives
 * here is the mechanism and its three non-obvious rules:
 *
 * **Timeout 0 by default, and three bounded exceptions.** Every caller here
 * but three wants the loser to find out immediately and stand down. A
 * blocking wait would pile processes up behind the winner — on shared
 * hosting, against an entry-processes ceiling around twenty, that is the
 * failure this is meant to prevent, arriving by another road. The
 * exception is `Maintenance\UpdateRequestGuard` (issue #1869), which waits
 * up to 5 seconds: two requests to install the same update arriving
 * together is the very case it exists for, its critical section is a few
 * queries, and only administrators reach it. The second is
 * `Creation\CreationGuard` (issue #2144), where a second tap waits for the
 * first: it takes a second lock, without waiting, before it waits, so that
 * one process per person waits at most. The third is
 * `Modules\Registration\Repository\ReenrollmentRepository::withAnswersLocked()`
 * (issue #2153), which argues it where it takes it. Any other wait needs the
 * same argument written down.
 *
 * **A driver without `GET_LOCK()` gets `true`, not `false` — and only that
 * driver.** The function is MySQL/MariaDB-only and absent from the SQLite
 * connections the fast tests use. Proceeding without mutual exclusion is
 * right there: those tests never run two of anything at once against one
 * in-memory database, and refusing instead would turn every such test into
 * a silent no-op that still passes — the worst of both. On MySQL or MariaDB
 * the same exception means the lock query FAILED, and that is answered
 * `false`: the caller stands down as if another process held the lock. It
 * used to be `true` on every driver, so a transient error there ran the
 * critical section unserialised (issue #1113).
 *
 * **The name is BOUND, never interpolated.** The three copies this
 * replaces each spliced a class constant into the SQL, which is a literal
 * and therefore harmless — but a shared helper takes its name as an
 * argument, and a primitive that merely happens to be called with
 * constants today is one refactor away from being called with a request
 * value. `Tests\Security\SqlInjectionAuditTest` caught exactly that the
 * moment the constant became a parameter, which is what that audit is
 * for. Prepared statement, bound parameter, no exception for "it is only
 * a lock name".
 *
 * **A name holds for its own database, not for the whole server.**
 * `GET_LOCK()` names are SERVER-wide, and shared hosting puts many
 * customers' databases on one MySQL server — so two ScoutMagic sites there
 * took the same `scoutmagic_cron_pass` or `scoutmagic_schema_migration`,
 * and one site's cron pass or migration made the other stand down. Every
 * lock here guards work of one site, so the name the server sees is the
 * caller's name scoped to the connection's current database, hashed:
 * {@see SCOPED_NAME} computes it in the same statement (no extra round
 * trip), and the hash keeps it at 51 characters, under the server's cap of
 * 64, however long the caller's name and the database's are. Callers and
 * tests never spell that name out: they take the lock through here, which
 * is what makes them hold the very same one.
 *
 * **The cursor is closed explicitly.** `GET_LOCK()`/`RELEASE_LOCK()` return
 * a result set, and leaving one open breaks the very next query on the
 * connection with "Cannot execute queries while other unbuffered queries
 * are active". MigrationRunner learned that the hard way.
 */
final class AdvisoryLock
{
    /**
     * The name the server sees for the bound `?`: `scoutmagic:` and the
     * SHA-1 of « current database, NUL, caller's name » — 51 characters.
     * NUL cannot occur in a database name, so no pair of (database, name)
     * spells another's. `CHAR(0)` is a binary string, which makes the whole
     * CONCAT binary and so free of any mix of collations between
     * `DATABASE()` and the connection's character set. COALESCE covers a
     * connection with no database selected, which the site never opens.
     */
    private const SCOPED_NAME = "CONCAT('scoutmagic:', SHA1(CONCAT(COALESCE(DATABASE(), ''), CHAR(0), ?)))";

    /**
     * True when this connection now holds $name for its current database,
     * false when another connection to that database does.
     *
     * $waitSeconds is how long to wait for a holder to let go — 0, the
     * default every existing caller relies on, answers at once. A caller
     * that serialises two short critical sections (issue #1869: two
     * requests to install the same update) waits a few seconds instead, so
     * that the second request finds what the first one wrote rather than
     * being refused for arriving a millisecond too early.
     */
    public static function acquire(\PDO $pdo, string $name, int $waitSeconds = 0): bool
    {
        try {
            $stmt = $pdo->prepare('SELECT GET_LOCK(' . self::SCOPED_NAME . ', ?)');
            if ($stmt === false) {
                return false;
            }
            $stmt->execute([$name, max(0, $waitSeconds)]);
            $acquired = (int) $stmt->fetchColumn();
            $stmt->closeCursor();

            return $acquired === 1;
        } catch (\PDOException) {
            // The SQLite fallback below, and only that: on MySQL or MariaDB
            // the statement exists, so an error means the lock is NOT known
            // to be held, and proceeding would run the caller's critical
            // section unserialised (issue #1113 — two requests passing the
            // same quota at once). Standing down is what every caller is
            // written for: the loser of a lock retries on its next pass.
            return self::hasNoAdvisoryLocks($pdo);
        }
    }

    /**
     * Whether $pdo speaks to an engine without `GET_LOCK()` at all — SQLite,
     * the fast tests' engine — where proceeding without mutual exclusion is
     * the documented fallback. Any other driver has the function, so a
     * failure there is a failure, never a licence.
     */
    private static function hasNoAdvisoryLocks(\PDO $pdo): bool
    {
        try {
            return $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite';
        } catch (\PDOException) {
            return false;
        }
    }

    /**
     * Best-effort: the server drops every advisory lock a connection holds
     * the moment that connection closes, so a process that dies without
     * reaching here never wedges the next one. Releasing explicitly only
     * frees the lock at a point the code chose rather than whenever the
     * connection happens to be collected.
     */
    public static function release(\PDO $pdo, string $name): void
    {
        try {
            $stmt = $pdo->prepare('SELECT RELEASE_LOCK(' . self::SCOPED_NAME . ')');
            if ($stmt !== false) {
                $stmt->execute([$name]);
                $stmt->closeCursor();
            }
        } catch (\PDOException) {
        }
    }
}
