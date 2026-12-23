<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\News\Repository;

use Core\Security\EncryptionService;
use Modules\News\Repository\Article;
use Modules\News\Repository\ArticleRepository;
use Modules\News\Repository\FormRepository;
use Modules\News\Repository\FormResponseRepository;
use Modules\News\Repository\NewsForm;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * `FormResponseRepository::lockReceivableLink()` (issue #1525), on the
 * engine whose snapshots it reads past.
 *
 * An edit decides whether to raise a receivable from that link. Inside the
 * edit's REPEATABLE READ transaction a plain read returns the snapshot of
 * its first read, and a competing edit's committed link is invisible: two
 * receivables would be raised for one response. The `FOR UPDATE` read
 * sees the latest committed row, and holds it. SQLite has neither.
 */
#[Group('database')]
final class FormResponseRepositoryOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;
    private FormResponseRepository $responses;
    private int $responseId;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->responses = new FormResponseRepository($this->pdo, $encryption);

        $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)')
            ->execute(['enc', str_repeat('a', 64)]);
        $authorId = (int) $this->pdo->lastInsertId();
        $articleId = (new ArticleRepository($this->pdo))->create('Souper', Article::VISIBILITY_PUBLIC, true, null, null, $authorId);
        $formId = (new FormRepository($this->pdo))->create(
            $articleId, NewsForm::ACCESS_PUBLIC, NewsForm::RESPONSE_LIMIT_UNLIMITED, null, null, false, 'chief', null, null
        );
        $this->responseId = $this->responses->create($formId, null, null, 'a@test.com', [], null, null);
    }

    /** The premise: were this SQLite, there would be no snapshot to read past. */
    public function testThisEngineTakesTheLockingBranch(): void
    {
        $this->assertNotSame('sqlite', $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME));
    }

    public function testTheLinkACompetingEditCommittedIsSeenInsideAnOlderSnapshot(): void
    {
        $this->pdo->beginTransaction();
        try {
            // The edit's first read fixes its snapshot.
            $this->assertNull($this->responses->findById($this->responseId)?->receivableId);

            $database = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
            $other = self::productionEngineConnection($database)->getPdo();
            $other->prepare('UPDATE news_form_responses SET receivable_id = 77, structured_communication = ? WHERE id = ?')
                ->execute(['+++090/9337/55493+++', $this->responseId]);

            // The premise of the fix: a plain read still answers the snapshot.
            $this->assertNull(
                $this->responses->findById($this->responseId)?->receivableId,
                'this engine shows the edit a snapshot, which the locking read must see past'
            );

            $this->assertSame(
                ['receivable_id' => 77, 'structured_communication' => '+++090/9337/55493+++'],
                $this->responses->lockReceivableLink($this->responseId)
            );
        } finally {
            $this->pdo->rollBack();
        }
    }

    /**
     * Issue #1974: the address an edit's confirmation goes to is the one its
     * transaction replaces — a competing edit's committed address, not the
     * snapshot's.
     */
    public function testTheAddressACompetingEditCommittedIsSeenInsideAnOlderSnapshot(): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->assertSame('a@test.com', $this->responses->findById($this->responseId)?->contactEmail);

            $database = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
            $other = new FormResponseRepository(
                self::productionEngineConnection($database)->getPdo(),
                new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
            );
            $other->update($this->responseId, 'b@test.com', []);

            $this->assertSame(
                'a@test.com',
                $this->responses->findById($this->responseId)?->contactEmail,
                'this engine shows the edit a snapshot, which the locking read must see past'
            );
            $this->assertSame('b@test.com', $this->responses->lockContactEmail($this->responseId));
        } finally {
            $this->pdo->rollBack();
        }
    }

    public function testTheRowStaysHeldUntilTheEditEnds(): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->responses->lockReceivableLink($this->responseId);

            $database = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
            $other = self::productionEngineConnection($database)->getPdo();
            $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
            $blocked = false;
            try {
                $other->beginTransaction();
                $other->prepare('SELECT id FROM news_form_responses WHERE id = ? FOR UPDATE')->execute([$this->responseId]);
            } catch (\PDOException $e) {
                $blocked = str_contains(strtolower($e->getMessage()), 'lock');
            } finally {
                if ($other->inTransaction()) {
                    $other->rollBack();
                }
            }

            $this->assertTrue($blocked, 'a second edit can still decide on the link at the same time');
        } finally {
            $this->pdo->rollBack();
        }
    }

    /**
     * `claimConfirmation()` (issue #1914) decides on `rowCount()` after a
     * conditional UPDATE. The premise, asserted rather than assumed: this
     * engine counts rows CHANGED, so an UPDATE that rewrites a row with the
     * values it already has reports none — the case the claim's own WHERE
     * (another amount, an older send) keeps from ever being the winner.
     */
    public function testThisEngineCountsChangedRowsNotMatchedOnes(): void
    {
        $this->assertNotSame('sqlite', $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME));

        $same = $this->pdo->prepare('UPDATE news_form_responses SET confirmation_amount_cents = NULL WHERE id = ?');
        $same->execute([$this->responseId]);

        $this->assertSame(0, $same->rowCount());
    }

    public function testAConfirmationIsClaimedByOneCallerOnly(): void
    {
        $interval = 300;

        $this->assertTrue($this->responses->claimConfirmation($this->responseId, 3600, $interval));
        // Same amount, then another amount inside the interval: refused.
        $this->assertFalse($this->responses->claimConfirmation($this->responseId, 3600, $interval));
        $this->assertFalse($this->responses->claimConfirmation($this->responseId, 5400, $interval));

        $state = $this->responses->confirmationState($this->responseId);
        $this->assertSame(3600, $state['amount_cents']);
    }

    public function testAnotherAmountIsClaimedOnceTheIntervalHasPassed(): void
    {
        $this->assertTrue($this->responses->claimConfirmation($this->responseId, 3600, 300));
        $past = date('Y-m-d H:i:s', time() - 305);
        $this->pdo->prepare('UPDATE news_form_responses SET confirmation_sent_at = ? WHERE id = ?')
            ->execute([$past, $this->responseId]);

        $this->assertTrue($this->responses->claimConfirmation($this->responseId, 5400, 300));
        // The amount it announced last is never claimed again, however old.
        $this->pdo->prepare('UPDATE news_form_responses SET confirmation_sent_at = ? WHERE id = ?')
            ->execute([$past, $this->responseId]);
        $this->assertFalse($this->responses->claimConfirmation($this->responseId, 5400, 300));
    }

    public function testAClaimIsGivenBackAndNeverUndoesALaterOne(): void
    {
        $before = $this->responses->confirmationState($this->responseId);
        $this->assertTrue($this->responses->claimConfirmation($this->responseId, 3600, 300));

        $this->responses->releaseConfirmation($this->responseId, 3600, $before);
        $this->assertSame($before, $this->responses->confirmationState($this->responseId));

        $this->assertTrue($this->responses->claimConfirmation($this->responseId, 5400, 300));
        $this->responses->releaseConfirmation($this->responseId, 3600, $before);
        $this->assertSame(5400, $this->responses->confirmationState($this->responseId)['amount_cents']);
    }

    public function testTheSubmissionsRecordNeverOverwritesAClaim(): void
    {
        $this->assertTrue($this->responses->claimConfirmation($this->responseId, 5400, 300));

        $this->responses->markConfirmationSent($this->responseId, 3600, false);

        $state = $this->responses->confirmationState($this->responseId);
        $this->assertSame(5400, $state['amount_cents']);
        $this->assertNotNull($state['sent_at']);
    }
}
