<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Help\Discovery;

use Core\GettingStarted\GettingStartedRepository;

/**
 * « Revoir les astuces » as one unit of work (§8.95, #1829): the tips
 * forgotten, their delay released and the « Bien démarrer » card given
 * back, all in one transaction.
 *
 * One transaction because the person is told either "done" or "nothing
 * happened, try again": a failure on the last write must not leave the
 * card's marks already erased behind an error message, nor the tips
 * forgotten without the delay released.
 */
class DiscoveryReset
{
    public function __construct(
        private readonly \PDO $pdo,
        private readonly SeenTopicRepository $seenTopics,
        private readonly GettingStartedRepository $gettingStarted,
    ) {
    }

    /**
     * All three writes or none; a PDOException is rethrown once the
     * transaction is rolled back. Repeating it changes nothing.
     */
    public function reset(int $accountId): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->gettingStarted->reset($accountId);
            $this->seenTopics->clear($accountId);
            $this->seenTopics->snooze($accountId, null);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }
}
