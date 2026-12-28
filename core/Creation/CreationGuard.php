<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Creation;

use Core\Database\AdvisoryLock;

/**
 * One send, one object (issue #2144): two requests carrying the same
 * single-use token create one object, and the second is answered as if it
 * had created it.
 *
 * Two mechanisms, each for its own half:
 *
 * - **The UNIQUE key of `creation_claims` decides who creates.** The row is
 *   inserted before anything is created, so no two requests can both
 *   believe they are first.
 * - **An advisory lock makes the second wait for the first**, which is what
 *   lets it lead to the object instead of apologising. Holding the lock
 *   also tells a creation still running from one whose process died: a row
 *   without an object, seen by whoever holds the lock, belongs to nobody
 *   any more and is taken over.
 *
 * **A send that creates nothing gives its token back** — a refused input,
 * an exception, a rolled-back transaction — so the same page can be sent
 * again. The callback therefore says when the object exists
 * ({@see CreationClaim::created()}); returning without having said so is
 * what a refusal is.
 *
 * Without a repository (the default of the controllers' constructors) or
 * without a token, the callback simply runs.
 */
final class CreationGuard
{
    /**
     * How long a second send waits for the first. The longest creation
     * reads a spreadsheet or hands two e-mails to a mail server. Only one
     * send per person ever waits ({@see acquire()}), so it does not pile
     * processes up the way an open wait would (see {@see AdvisoryLock}).
     */
    public const WAIT_SECONDS = 20;

    public const STILL_RUNNING_MESSAGE = 'Votre premier envoi est encore en cours. '
        . 'Rechargez cette page dans un instant : inutile de recommencer.';

    public function __construct(
        private readonly ?CreationClaimRepository $claims = null,
        private readonly int $waitSeconds = self::WAIT_SECONDS
    ) {
    }

    /**
     * @template T
     * @param string $action what is being created, e.g. `finance.campaign`
     * @param string $owner {@see CreationOwner}
     * @param mixed $token the submitted field, as received
     * @param callable(CreationClaim): T $create creates and answers, refusals included
     * @param callable(int): T $existing the same answer, for the object the first send created
     * @param callable(): T $stillRunning the first send has not finished within the wait
     * @return T
     */
    public function once(
        string $action,
        string $owner,
        mixed $token,
        callable $create,
        callable $existing,
        callable $stillRunning
    ): mixed {
        $claims = $this->claims;
        $token = CreationToken::from($token);
        if ($claims === null || $token === null) {
            return $create(new CreationClaim());
        }

        $lock = 'creation:' . $owner . ':' . $action . ':' . $token;
        if (!$this->acquire($claims->pdo(), $lock, $owner)) {
            return $stillRunning();
        }

        try {
            if (!$claims->insert($owner, $action, $token)) {
                $objectId = $claims->findObjectId($owner, $action, $token);
                if ($objectId !== null) {
                    return $existing($objectId);
                }
                // Left by a process that died: taken over, and dated from
                // now, so the purge does not drop it while it is in use.
                $claims->renew($owner, $action, $token);
            }

            try {
                return $create(new CreationClaim(
                    static function (int $objectId) use ($claims, $owner, $action, $token): void {
                        $claims->recordObject($owner, $action, $token, $objectId);
                    }
                ));
            } finally {
                try {
                    $claims->deleteUnused($owner, $action, $token);
                } catch (\PDOException) {
                    // Never over the answer, nor over the failure that broke
                    // the connection. The row left is one without an object:
                    // the next send takes it over.
                }
            }
        } finally {
            AdvisoryLock::release($claims->pdo(), $lock);
        }
    }

    /**
     * The creation's lock, waited for by one send per person at most.
     *
     * The public registration form is open to everybody and this runs before
     * its human check: without a limit, one visitor sending the same page
     * many times at once would hold as many PHP processes for the whole wait.
     * A double tap is two sends, one creating and one waiting; any further
     * one is answered at once that the first is still running.
     */
    private function acquire(\PDO $pdo, string $lock, string $owner): bool
    {
        if (AdvisoryLock::acquire($pdo, $lock)) {
            return true;
        }

        $waiting = 'creation-waiting:' . $owner;
        if ($this->waitSeconds <= 0 || !AdvisoryLock::acquire($pdo, $waiting)) {
            return false;
        }

        try {
            return AdvisoryLock::acquire($pdo, $lock, $this->waitSeconds);
        } finally {
            AdvisoryLock::release($pdo, $waiting);
        }
    }
}
