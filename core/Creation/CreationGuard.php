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
     * reads a spreadsheet or hands two e-mails to a mail server; the wait
     * is one person's second tap on their own form, which the browser
     * already holds back, so it does not pile processes up the way a wait
     * shared by every visitor would (see {@see AdvisoryLock}).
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
        if (!AdvisoryLock::acquire($claims->pdo(), $lock, $this->waitSeconds)) {
            return $stillRunning();
        }

        try {
            if (!$claims->insert($owner, $action, $token)) {
                $objectId = $claims->findObjectId($owner, $action, $token);
                if ($objectId !== null) {
                    return $existing($objectId);
                }
            }

            try {
                return $create(new CreationClaim(
                    static function (int $objectId) use ($claims, $owner, $action, $token): void {
                        $claims->recordObject($owner, $action, $token, $objectId);
                    }
                ));
            } finally {
                $claims->deleteUnused($owner, $action, $token);
            }
        } finally {
            AdvisoryLock::release($claims->pdo(), $lock);
        }
    }
}
