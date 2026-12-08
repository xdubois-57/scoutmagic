<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Retro\Repository;

use Core\Database\MigrationRunner;
use Core\Database\SchemaComparator;
use Core\Database\SchemaIntrospector;
use Core\Database\SqlParser;
use Core\Security\EncryptionService;
use Modules\Retro\Repository\BoardRepository;
use Modules\Retro\Repository\CommentRepository;
use Modules\Retro\Repository\FreeTextCarryOver;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * A comment's text and a board's AI summary are encrypted, and an upgraded
 * installation's plaintext columns are carried over and emptied — on the
 * engine production runs, over the schema the real migration builds.
 *
 * `retro_comments.body` is the trap the SQLite tests cannot show: it was
 * `NOT NULL` without a default, and MySQL's strict mode refuses an INSERT
 * that leaves such a column out. The migration must relax it, which is why
 * schema.sql still declares it, nullable.
 */
#[Group('database')]
final class FreeTextCarryOverOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;
    private EncryptionService $encryption;
    private BoardRepository $boards;
    private CommentRepository $comments;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        self::resetCarryOver();
        $this->boards = new BoardRepository($this->pdo, $this->encryption);
        $this->comments = new CommentRepository($this->pdo, $this->encryption);
    }

    protected function tearDown(): void
    {
        // A test skipped for want of a server never assigned the connection.
        if (isset($this->pdo) && $this->hasColumn('retro_boards', 'ai_summary')) {
            $this->pdo->exec('ALTER TABLE retro_boards DROP COLUMN ai_summary');
        }
        // The schema is shared by the class's tests: a test that stopped
        // half-way through rebuilding the tables must not break the next.
        if (isset($this->pdo)
            && (!$this->hasColumn('retro_comments', 'body_encrypted')
                || !$this->hasColumn('retro_boards', 'ai_summary_encrypted'))
        ) {
            $this->migrate();
        }
        self::resetCarryOver();
    }

    public function testTheMigratedSchemaStoresNoClearText(): void
    {
        $this->assertFalse($this->hasColumn('retro_boards', 'ai_summary'), 'the plaintext summary is still declared');
        $this->assertSame('YES', $this->nullability('retro_comments', 'body'));

        $board = $this->createBoard();
        $comment = $this->comments->create($board, 'good', 'Bravo à Zéphyrine');
        $this->boards->setAiSummary($board, '- Zéphyrine a tenu le feu');

        $this->assertSame('Bravo à Zéphyrine', $this->comments->findById($comment)?->body);
        $this->assertSame('- Zéphyrine a tenu le feu', $this->boards->findById($board)?->aiSummary);
        $this->assertNothingReadable('retro_comments', $comment, 'Zéphyrine');
        $this->assertNothingReadable('retro_boards', $board, 'Zéphyrine');
    }

    /**
     * The release before: `body` NOT NULL and no encrypted column, a clear
     * `ai_summary`. The migration relaxes `body` and adds both encrypted
     * columns; a new comment is accepted; the first read carries every old
     * value over and empties it.
     */
    public function testAnUpgradedDatabaseIsMigratedThenCarriedOver(): void
    {
        $this->rebuildAsBeforeTheEncryption();
        $board = $this->createBoardWithoutTheEncryptedSummary();
        $this->pdo->prepare('UPDATE retro_boards SET ai_summary = ? WHERE id = ?')->execute(['- Ancien résumé', $board]);
        $this->pdo->prepare('INSERT INTO retro_comments (board_id, column_key, body) VALUES (?, ?, ?)')
            ->execute([$board, 'good', 'Ancien mot']);
        $old = (int) $this->pdo->lastInsertId();

        $result = $this->migrate();
        // The one thing the migration leaves alone, and says so: the
        // retired summary column, which the carry-over empties.
        $this->assertCount(1, $result->warnings);
        $this->assertStringContainsString("'retro_boards.ai_summary'", $result->warnings[0]);
        $this->assertSame('YES', $this->nullability('retro_comments', 'body'));
        $this->assertTrue($this->hasColumn('retro_boards', 'ai_summary'), 'the migration dropped a retired column');

        $new = $this->comments->create($board, 'improve', 'Nouveau mot');

        $this->assertSame(['Ancien mot', 'Nouveau mot'], array_map(
            static fn($comment): string => $comment->body,
            $this->comments->findByBoardId($board)
        ));
        $this->assertSame('- Ancien résumé', $this->boards->findById($board)?->aiSummary);
        $this->assertNull($this->row('retro_comments', $old)['body'], 'the clear comment is still on disk');
        $this->assertNull($this->row('retro_comments', $new)['body']);
        $this->assertNull($this->row('retro_boards', $board)['ai_summary'], 'the clear summary is still on disk');
        $this->assertNothingReadable('retro_comments', $old, 'Ancien');
        $this->assertNothingReadable('retro_boards', $board, 'Ancien');

        $this->assertSame([], $this->migrate()->executedStatements, 'a second migration still had work');
    }

    /**
     * Interrupted after one row and run again: the row already carried is
     * left as it is (same ciphertext), the other is carried, and a third
     * pass changes nothing.
     */
    public function testTheCarryOverCanBeInterruptedAndRunAgain(): void
    {
        $board = $this->createBoard();
        $first = $this->legacyComment($board, 'Premier');
        $second = $this->legacyComment($board, 'Second');

        // What a pass that stopped after the first row leaves behind.
        $sealed = FreeTextCarryOver::commentBody($this->pdo, $this->encryption)->seal('Premier');
        $this->pdo->prepare('UPDATE retro_comments SET body_encrypted = ?, body = NULL WHERE id = ?')
            ->execute([$sealed, $first]);

        $this->comments->findByBoardId($board);
        $afterSecondPass = [$this->row('retro_comments', $first), $this->row('retro_comments', $second)];

        self::resetCarryOver();
        $this->comments->findByBoardId($board);

        $this->assertSame($sealed, $afterSecondPass[0]['body_encrypted']);
        $this->assertEquals(
            $afterSecondPass,
            [$this->row('retro_comments', $first), $this->row('retro_comments', $second)]
        );
        $this->assertSame('Second', $this->comments->findById($second)?->body);
        $this->assertNull($afterSecondPass[1]['body']);
    }

    /**
     * A summary written after the carry-over is never reverted by a stale
     * clear value, which goes too; and the write recovers from a retired
     * column it did not know to be gone.
     */
    public function testASummaryIsNeverRevertedAndAWriteLatchesTheAbsenceOfTheColumn(): void
    {
        $this->pdo->exec('ALTER TABLE retro_boards ADD COLUMN ai_summary TEXT NULL');
        $board = $this->createBoard();
        $this->boards->setAiSummary($board, '- Nouveau');
        $this->pdo->prepare('UPDATE retro_boards SET ai_summary = ? WHERE id = ?')->execute(['- Périmé', $board]);
        self::resetCarryOver();

        $this->assertSame('- Nouveau', $this->boards->findById($board)?->aiSummary);
        $this->assertNull($this->row('retro_boards', $board)['ai_summary'], 'a stale clear value stayed on disk');

        $this->pdo->exec('ALTER TABLE retro_boards DROP COLUMN ai_summary');
        self::resetCarryOver();
        $this->boards->setAiSummary($board, '- Encore');

        $this->assertFalse(
            (new \ReflectionProperty(FreeTextCarryOver::class, 'legacyColumnPresent'))->getValue()
                ['retro_boards.ai_summary'] ?? null,
            'the write did not latch the absence of the column'
        );
        $this->assertSame('- Encore', $this->boards->findById($board)?->aiSummary);
    }

    /**
     * The flag lives in the process, so every request makes a pass: once
     * the comments are done it is one SELECT, and no UPDATE — an UPDATE
     * over the whole table would lock every comment on every request,
     * beside the participants posting theirs. A stale clear text still
     * goes, by its id.
     */
    public function testAPassWithNothingLeftToDoWritesNothing(): void
    {
        $board = $this->createBoard();
        $comment = $this->comments->create($board, 'good', 'Bravo');
        $this->comments->findByBoardId($board);
        self::resetCarryOver();

        $before = $this->updatesRun();
        $this->comments->findByBoardId($board);
        $this->assertSame(0, $this->updatesRun() - $before, 'a pass with nothing to do ran an UPDATE');

        $this->pdo->prepare('UPDATE retro_comments SET body = ? WHERE id = ?')->execute(['Périmé', $comment]);
        self::resetCarryOver();
        $this->assertSame('Bravo', $this->comments->findById($comment)?->body);
        $this->assertNull($this->row('retro_comments', $comment)['body'], 'a stale clear text stayed on disk');
    }

    /** UPDATE statements this session has run (MySQL and MariaDB alike). */
    private function updatesRun(): int
    {
        $row = $this->pdo->query("SHOW SESSION STATUS LIKE 'Com_update'")->fetch(\PDO::FETCH_NUM);

        return (int) ($row[1] ?? 0);
    }

    private function createBoard(): int
    {
        return $this->boards->create(
            'Camp', '2026-07-01', null, bin2hex(random_bytes(8)), null, 'animators', 'unlimited', 5, true, 140,
            '7d', null, null, true, null
        );
    }

    /** A board row written by the release before, which knew no encrypted summary. */
    private function createBoardWithoutTheEncryptedSummary(): int
    {
        $token = bin2hex(random_bytes(8));
        $this->pdo->prepare(
            "INSERT INTO retro_boards (title, board_date, token_encrypted, token_blind_index)
             VALUES ('Camp', '2026-07-01', ?, ?)"
        )->execute([
            $this->encryption->encrypt($token, 'retro_boards.token'),
            $this->encryption->blindIndex($token, 'retro_board_token'),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function legacyComment(int $board, string $text): int
    {
        $this->pdo->prepare('INSERT INTO retro_comments (board_id, column_key, body) VALUES (?, ?, ?)')
            ->execute([$board, 'good', $text]);

        return (int) $this->pdo->lastInsertId();
    }

    /** The two tables as the release before this one left them. */
    private function rebuildAsBeforeTheEncryption(): void
    {
        $this->pdo->exec('ALTER TABLE retro_comments DROP COLUMN body_encrypted');
        $this->pdo->exec('ALTER TABLE retro_comments MODIFY COLUMN body VARCHAR(200) NOT NULL');
        $this->pdo->exec('ALTER TABLE retro_boards DROP COLUMN ai_summary_encrypted');
        $this->pdo->exec('ALTER TABLE retro_boards ADD COLUMN ai_summary TEXT NULL');
    }

    private function migrate(): \Core\Database\MigrationResult
    {
        $connection = $this->productionEngineSchemaConnection();

        return (new MigrationRunner(
            $connection,
            new SchemaIntrospector($connection->getPdo()),
            new SchemaComparator(),
            new SqlParser()
        ))->migrate([dirname(__DIR__, 4) . '/modules/retro/schema.sql']);
    }

    private function hasColumn(string $table, string $column): bool
    {
        return $this->nullability($table, $column) !== null;
    }

    private function nullability(string $table, string $column): ?string
    {
        $stmt = $this->pdo->prepare(
            'SELECT is_nullable FROM information_schema.columns
              WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?'
        );
        $stmt->execute([$table, $column]);
        $value = $stmt->fetchColumn();

        return $value === false ? null : (string) $value;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $table, int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM ' . $table . ' WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row);

        return $row;
    }

    private function assertNothingReadable(string $table, int $id, string $needle): void
    {
        foreach ($this->row($table, $id) as $column => $value) {
            $this->assertStringNotContainsStringIgnoringCase($needle, (string) $value, $table . '.' . $column);
        }
    }

    private static function resetCarryOver(): void
    {
        (new \ReflectionProperty(FreeTextCarryOver::class, 'carriedOver'))->setValue(null, []);
        (new \ReflectionProperty(FreeTextCarryOver::class, 'legacyColumnPresent'))->setValue(null, []);
    }
}
