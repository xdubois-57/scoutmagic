<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental\Repository;

use Core\Security\EncryptionService;
use Modules\Rental\Mail\SentEmail;
use Modules\Rental\Repository\RentalSentEmailRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * How the outgoing queue settles an e-mail to a renter (issue #2188), on
 * the engine production runs.
 *
 * `claimForQueue()`, `settlePendingAsSent()` and `settlePendingAsFailed()`
 * decide from `rowCount()` whether they were the call that changed the
 * row — the last one decides whether the managers are told. MySQL counts
 * the rows a write CHANGED, SQLite the rows it matched, so this is pinned
 * here, on the production schema (`Tests\UsesProductionEngine`).
 */
#[Group('database')]
final class RentalSentEmailSettlementOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private const MESSAGE_ID = '<attempt-1@example.test>';

    private \PDO $pdo;
    private RentalSentEmailRepository $log;
    private int $bookingId;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->log = new RentalSentEmailRepository(
            $this->pdo,
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );
        $this->bookingId = RentalMilestoneMarkRepositoryOnMysqlTest::booking($this->pdo);
    }

    public function testThisEngineCountsChangedRowsNotMatchedOnes(): void
    {
        $this->assertNotSame('sqlite', $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME));
    }

    /** Abandoned once: the first report settles it and tells, the second does neither. */
    public function testAnAbandonmentSettlesOnce(): void
    {
        $id = $this->row(SentEmail::STATUS_PENDING);

        $this->assertTrue($this->log->settlePendingAsFailed($id, self::MESSAGE_ID, 'expired'));
        $this->assertFalse($this->log->settlePendingAsFailed($id, self::MESSAGE_ID, 'expired'));
        $this->assertSame(SentEmail::STATUS_FAILED, $this->log->findById($id)?->status);
    }

    /** Sent once: settled, reason cleared; a second report changes nothing. */
    public function testADepartureSettlesOnce(): void
    {
        $id = $this->row(SentEmail::STATUS_SENDING);

        $this->assertTrue($this->log->settlePendingAsSent($id, self::MESSAGE_ID, new \DateTimeImmutable()));
        $this->assertFalse($this->log->settlePendingAsSent($id, self::MESSAGE_ID, new \DateTimeImmutable()));
        $this->assertSame(SentEmail::STATUS_SENT, $this->log->findById($id)?->status);
    }

    /** The queue claims a failed row once; « Renvoyer » then finds it taken. */
    public function testTheQueueClaimsAFailedRowOnceAndRenvoyerFindsItTaken(): void
    {
        $id = $this->row(SentEmail::STATUS_FAILED);

        $this->assertTrue($this->log->claimForQueue($id, self::MESSAGE_ID));
        $this->assertFalse($this->log->claimForQueue($id, self::MESSAGE_ID));
        $this->assertFalse($this->log->claimForRetry($id, new \DateTimeImmutable(), '<attempt-2@example.test>'));
    }

    /** Another attempt's Message-ID settles nothing and claims nothing. */
    public function testAnOlderAttemptChangesNothing(): void
    {
        $id = $this->row(SentEmail::STATUS_FAILED);
        $this->assertTrue($this->log->claimForRetry($id, new \DateTimeImmutable(), '<attempt-2@example.test>'));

        $this->assertFalse($this->log->claimForQueue($id, self::MESSAGE_ID));
        $this->assertFalse($this->log->settlePendingAsFailed($id, self::MESSAGE_ID, 'expired'));
        $this->assertFalse($this->log->settlePendingAsSent($id, self::MESSAGE_ID, new \DateTimeImmutable()));
        $this->assertSame(SentEmail::STATUS_SENDING, $this->log->findById($id)?->status);
        $this->assertSame('<attempt-2@example.test>', $this->log->findById($id)?->messageId);
    }

    private function row(string $status): int
    {
        return $this->log->record(
            $this->bookingId,
            SentEmail::KIND_WRITTEN,
            'locataire@example.test',
            'Sujet',
            'Texte',
            '',
            [],
            self::MESSAGE_ID,
            $status,
            new \DateTimeImmutable()
        );
    }
}
