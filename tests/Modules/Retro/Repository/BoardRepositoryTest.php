<?php

declare(strict_types=1);

namespace Tests\Modules\Retro\Repository;

use Modules\Retro\Repository\BoardRepository;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Retro\RetroTestHelper;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class BoardRepositoryTest extends TestCase
{
    private \PDO $pdo;
    private BoardRepository $repository;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RetroTestHelper::createTables($this->pdo);
        $this->repository = new BoardRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32)));
    }

    private function createBoard(array $overrides = []): int
    {
        $defaults = [
            'title' => 'Camp 2026', 'boardDate' => '2026-07-01', 'calendarEventId' => null,
            'token' => bin2hex(random_bytes(8)), 'shortCode' => null, 'accessMode' => 'animators',
            'voteMode' => 'unlimited', 'voteBudget' => 5, 'votesVisible' => true,
            'maxCommentLength' => 140, 'autoCloseDelay' => '7d',
            'autoCloseAt' => null, 'createdBy' => null,
            'closeNotifyEnabled' => true, 'closeNotifyEmail' => null,
        ];
        $p = array_merge($defaults, $overrides);

        return $this->repository->create(
            $p['title'], $p['boardDate'], $p['calendarEventId'], $p['token'], $p['shortCode'], $p['accessMode'],
            $p['voteMode'], $p['voteBudget'], $p['votesVisible'], $p['maxCommentLength'],
            $p['autoCloseDelay'], $p['autoCloseAt'], $p['createdBy'], $p['closeNotifyEnabled'], $p['closeNotifyEmail']
        );
    }

    public function testCreateAndFindById(): void
    {
        $id = $this->createBoard(['title' => 'Weekend']);

        $board = $this->repository->findById($id);

        $this->assertNotNull($board);
        $this->assertSame('Weekend', $board->title);
        $this->assertSame('open', $board->status);
        $this->assertTrue($board->isOpen());
    }

    public function testFindByToken(): void
    {
        $this->createBoard(['token' => 'abc123']);

        $board = $this->repository->findByToken('abc123');

        $this->assertNotNull($board);
        $this->assertSame('abc123', $board->token);
    }

    public function testFindByTokenReturnsNullForUnknownToken(): void
    {
        $this->assertNull($this->repository->findByToken('does-not-exist'));
    }

    public function testTheTokenIsNeverStoredInPlaintext(): void
    {
        // A long-lived bearer credential: any DB read (SQLi, stolen dump)
        // must not yield a working /r/{token} URL. Encrypted at rest, and
        // the blind index is a keyed HMAC — neither column contains the
        // token itself.
        $token = bin2hex(random_bytes(32));
        $id = $this->createBoard(['token' => $token]);

        $row = $this->pdo->query('SELECT token_encrypted, token_blind_index FROM retro_boards WHERE id = ' . $id)->fetch(\PDO::FETCH_ASSOC);
        $this->assertStringNotContainsString($token, (string) $row['token_encrypted']);
        $this->assertNotSame($token, $row['token_blind_index']);
        $this->assertNotSame(hash('sha256', $token), $row['token_blind_index']);

        // Still fully usable: lookup by value, and re-displayable.
        $this->assertSame($token, $this->repository->findByToken($token)?->token);
    }

    public function testFindOpenExcludesClosedBoards(): void
    {
        $openId = $this->createBoard(['token' => 'open1']);
        $closedId = $this->createBoard(['token' => 'closed1']);
        $this->repository->close($closedId);

        $openIds = array_map(fn($b) => $b->id, $this->repository->findOpen());

        $this->assertContains($openId, $openIds);
        $this->assertNotContains($closedId, $openIds);
    }

    public function testCloseSetsStatusAndClosedAt(): void
    {
        $id = $this->createBoard();

        $this->repository->close($id);
        $board = $this->repository->findById($id);

        $this->assertSame('closed', $board->status);
        $this->assertFalse($board->isOpen());
        $this->assertNotNull($board->closedAt);
    }

    public function testUpdateChangesFields(): void
    {
        $id = $this->createBoard(['title' => 'Old title']);

        $this->repository->update($id, 'New title', '2026-08-01', null, 'identified', 'budget', 3, false, 160, 'none', null);
        $board = $this->repository->findById($id);

        $this->assertSame('New title', $board->title);
        $this->assertSame('budget', $board->voteMode);
        $this->assertSame('identified', $board->accessMode);
        $this->assertFalse($board->votesVisible);
    }

    public function testCloseNotifyFieldsRoundTripThroughCreateAndUpdate(): void
    {
        $id = $this->createBoard(['closeNotifyEnabled' => true, 'closeNotifyEmail' => 'chief@example.com']);
        $board = $this->repository->findById($id);
        $this->assertTrue($board->closeNotifyEnabled);
        $this->assertSame('chief@example.com', $board->closeNotifyEmail);

        $this->repository->update(
            $id, $board->title, $board->boardDate, null, $board->accessMode, $board->voteMode, $board->voteBudget,
            $board->votesVisible, $board->maxCommentLength, $board->autoCloseDelay,
            null, false, null
        );
        $updated = $this->repository->findById($id);
        $this->assertFalse($updated->closeNotifyEnabled);
        $this->assertNull($updated->closeNotifyEmail);
    }

    public function testTheCloseNotifyAddressIsStoredEncryptedWithABlindIndex(): void
    {
        $id = $this->createBoard(['closeNotifyEmail' => 'Chief@Example.com']);
        $board = $this->repository->findById($id);
        $this->repository->update(
            $id, $board->title, $board->boardDate, null, $board->accessMode, $board->voteMode, $board->voteBudget,
            $board->votesVisible, $board->maxCommentLength, $board->autoCloseDelay,
            null, true, 'staff@example.com'
        );

        $this->assertSame('staff@example.com', $this->repository->findById($id)->closeNotifyEmail);
        $row = $this->pdo->query('SELECT * FROM retro_boards WHERE id = ' . $id)->fetch(\PDO::FETCH_ASSOC);
        foreach ($row as $column => $value) {
            $this->assertStringNotContainsStringIgnoringCase('example.com', (string) $value, $column);
        }
        $encryption = new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->assertSame(
            $encryption->blindIndex('staff@example.com', 'retro_board_close_notify_email'),
            $row['close_notify_email_blind_index']
        );
    }

    /**
     * A carry-over rolled back with the caller's transaction (a refused
     * purge) leaves the address in the retired column only. It is still
     * the board's address — read as « none », the settings form would show
     * an empty field and the next save would erase it — and the carry-over
     * runs again rather than counting the rolled-back pass as done.
     */
    public function testAnAddressLeftInTheRetiredColumnIsReadAndCarriedOverAgain(): void
    {
        $this->pdo->exec('ALTER TABLE retro_boards ADD COLUMN close_notify_email VARCHAR(255) NULL');
        $id = $this->createBoard();
        $this->pdo->prepare('UPDATE retro_boards SET close_notify_email = ? WHERE id = ?')
            ->execute(['chef@example.org', $id]);
        self::resetCarryOver();

        try {
            $this->pdo->beginTransaction();
            $this->assertSame('chef@example.org', $this->repository->findById($id)?->closeNotifyEmail);
            $this->pdo->rollBack();

            $this->assertSame('chef@example.org', $this->repository->findOpen()[0]->closeNotifyEmail);
            $row = $this->pdo->query('SELECT * FROM retro_boards WHERE id = ' . $id)->fetch(\PDO::FETCH_ASSOC);
            $this->assertNull($row['close_notify_email'], 'the rolled-back carry-over was never run again');
            $this->assertNotNull($row['close_notify_email_encrypted']);
        } finally {
            self::resetCarryOver();
        }
    }

    private static function resetCarryOver(): void
    {
        (new \ReflectionProperty(\Modules\Retro\Repository\NotifyAddressCarryOver::class, 'carriedOver'))
            ->setValue(null, false);
        (new \ReflectionProperty(\Modules\Retro\Repository\NotifyAddressCarryOver::class, 'legacyColumnPresent'))
            ->setValue(null, null);
    }

    public function testRegenerateLinkChangesTokenAndInvalidatesOld(): void
    {
        $id = $this->createBoard(['token' => 'old-token']);

        $this->repository->regenerateLink($id, 'new-token', 'sc1');

        $this->assertNull($this->repository->findByToken('old-token'));
        $this->assertNotNull($this->repository->findByToken('new-token'));
    }

    public function testSetAiSummary(): void
    {
        $id = $this->createBoard();

        $this->repository->setAiSummary($id, '- Theme one\n- Theme two');
        $board = $this->repository->findById($id);

        $this->assertSame('- Theme one\n- Theme two', $board->aiSummary);
    }

    /**
     * The summary is drawn from the participants' comments: encrypted, and
     * nothing in the row reads it back.
     */
    public function testTheAiSummaryIsNeverStoredInClear(): void
    {
        $id = $this->createBoard();

        $this->repository->setAiSummary($id, '- Remercier Zéphyrine');

        $this->assertSame('- Remercier Zéphyrine', $this->repository->findById($id)?->aiSummary);
        $row = $this->pdo->query('SELECT * FROM retro_boards WHERE id = ' . $id)->fetch(\PDO::FETCH_ASSOC);
        foreach ($row as $column => $value) {
            $this->assertStringNotContainsString('Zéphyrine', (string) $value, $column);
        }
    }

    /**
     * An upgraded installation still has the clear `ai_summary`: it is read
     * as long as it holds the summary, carried over on the first read, and
     * a later summary empties it in the same statement.
     */
    public function testAClearSummaryIsCarriedOverAndASaveEmptiesTheRetiredColumn(): void
    {
        $this->pdo->exec('ALTER TABLE retro_boards ADD COLUMN ai_summary TEXT NULL');
        $carried = $this->createBoard();
        $saved = $this->createBoard();
        $this->pdo->prepare('UPDATE retro_boards SET ai_summary = ? WHERE id = ?')->execute(['- Ancien', $carried]);
        self::resetFreeTextCarryOver();

        try {
            $this->assertSame('- Ancien', $this->repository->findById($carried)?->aiSummary);
            $row = $this->pdo->query('SELECT * FROM retro_boards WHERE id = ' . $carried)->fetch(\PDO::FETCH_ASSOC);
            $this->assertNull($row['ai_summary']);
            $this->assertNotNull($row['ai_summary_encrypted']);

            $this->pdo->prepare('UPDATE retro_boards SET ai_summary = ? WHERE id = ?')->execute(['- Périmé', $saved]);
            $this->repository->setAiSummary($saved, '- Nouveau');
            $row = $this->pdo->query('SELECT * FROM retro_boards WHERE id = ' . $saved)->fetch(\PDO::FETCH_ASSOC);
            $this->assertNull($row['ai_summary'], 'the save left the clear column behind');
            $this->assertSame('- Nouveau', $this->repository->findById($saved)?->aiSummary);
        } finally {
            self::resetFreeTextCarryOver();
        }
    }

    private static function resetFreeTextCarryOver(): void
    {
        (new \ReflectionProperty(\Modules\Retro\Repository\FreeTextCarryOver::class, 'carriedOver'))
            ->setValue(null, []);
        (new \ReflectionProperty(\Modules\Retro\Repository\FreeTextCarryOver::class, 'legacyColumnPresent'))
            ->setValue(null, []);
    }

    public function testResultsRevealedWhenVotesVisible(): void
    {
        $id = $this->createBoard(['votesVisible' => true]);
        $board = $this->repository->findById($id);

        $this->assertTrue($board->resultsRevealed());
    }

    public function testResultsRevealedWhenVotesHiddenButBoardClosed(): void
    {
        $id = $this->createBoard(['votesVisible' => false]);
        $this->repository->close($id);
        $board = $this->repository->findById($id);

        $this->assertTrue($board->resultsRevealed());
    }

    public function testResultsNotRevealedWhenVotesHiddenAndOpen(): void
    {
        $id = $this->createBoard(['votesVisible' => false]);
        $board = $this->repository->findById($id);

        $this->assertFalse($board->resultsRevealed());
    }

    /**
     * The chief list reads the archive capped: only the most recent
     * $limit archived boards, with the true total counted in SQL — the
     * archive grows by one per auto-created retro forever.
     */
    public function testArchivedBoardsAreReadCappedAndCountedApart(): void
    {
        $open = $this->createBoard(['title' => 'Ouverte']);
        $oldArchived = $this->createBoard(['title' => 'Archivée ancienne']);
        $newArchived = $this->createBoard(['title' => 'Archivée récente']);
        $this->pdo->exec("UPDATE retro_boards SET status = 'archived', created_at = '2020-01-01 00:00:00' WHERE id = {$oldArchived}");
        $this->pdo->exec("UPDATE retro_boards SET status = 'archived' WHERE id = {$newArchived}");

        $unarchived = $this->repository->findUnarchivedOrderedByCreated();
        $this->assertSame([$open], array_map(fn($b) => $b->id, $unarchived));

        $recent = $this->repository->findRecentArchived(1);
        $this->assertSame([$newArchived], array_map(fn($b) => $b->id, $recent));

        $this->assertSame(2, $this->repository->countArchived());
    }

}
