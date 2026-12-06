<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Erasure;

use Core\Journal\JournalService;
use Core\Privacy\Statistics\ErasedMemberStatisticsRepository;
use Core\Scheduler\TaskContext;

/**
 * What executing an erasure needs besides the providers
 * (Core\Privacy\PrivacyOrchestrator::erase()): the connection whose
 * transaction holds every provider's rows, the journal, the erasure list
 * (D7), the statistics kept (D3) and the files deleted after the commit.
 *
 * Built from the context only, so the engine runs on the same connection
 * the providers were built on — under cron as on a page.
 */
final class ErasureServices
{
    public function __construct(
        public readonly \PDO $pdo,
        public readonly JournalService $journal,
        public readonly ErasureLog $log,
        public readonly ErasedMemberStatisticsRepository $statistics,
        public readonly ErasedFileDeleter $files
    ) {
    }

    public static function fromContext(TaskContext $context): self
    {
        $pdo = $context->connection->getPdo();

        return new self(
            $pdo,
            $context->journal,
            new ErasureLog($pdo),
            new ErasedMemberStatisticsRepository($pdo, $context->encryption),
            new ErasedFileDeleter($pdo, $context->storagePath)
        );
    }
}
