<?php

declare(strict_types=1);

namespace Tests\Modules\Retro\Repository;

use Modules\Retro\Repository\BoardRepository;
use Modules\Retro\Repository\CommentRepository;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Retro\RetroTestHelper;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class CommentRepositoryTest extends TestCase
{
    private \PDO $pdo;
    private CommentRepository $repository;
    private int $boardId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RetroTestHelper::createTables($this->pdo);
        $this->repository = new CommentRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32)));

        $boardRepository = new BoardRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32)));
        $this->boardId = $boardRepository->create(
            'Board', '2026-07-01', null, 'tok', null, 'public', 'unlimited', 5, true, 140, '7d', null, null
        );
    }

    public function testCreateAndFindById(): void
    {
        $id = $this->repository->create($this->boardId, 'good', 'Super ambiance !');

        $comment = $this->repository->findById($id);

        $this->assertNotNull($comment);
        $this->assertSame('good', $comment->columnKey);
        $this->assertSame('Super ambiance !', $comment->body);
        $this->assertSame(0, $comment->votes);
        $this->assertFalse($comment->hidden);
    }

    public function testFindByBoardIdOrdersOldestFirst(): void
    {
        $first = $this->repository->create($this->boardId, 'good', 'First');
        $second = $this->repository->create($this->boardId, 'improve', 'Second');

        $comments = $this->repository->findByBoardId($this->boardId);

        $this->assertCount(2, $comments);
        $this->assertSame($first, $comments[0]->id);
        $this->assertSame($second, $comments[1]->id);
    }

    public function testSetHidden(): void
    {
        $id = $this->repository->create($this->boardId, 'good', 'Text');

        $this->repository->setHidden($id, true);

        $this->assertTrue($this->repository->findById($id)->hidden);
    }

    public function testSetVotes(): void
    {
        $id = $this->repository->create($this->boardId, 'good', 'Text');

        $this->repository->setVotes($id, 7);

        $this->assertSame(7, $this->repository->findById($id)->votes);
    }

    /**
     * A comment is free text that names people as often as not: nothing in
     * the row may read it back without the key.
     */
    public function testTheTextIsNeverStoredInClear(): void
    {
        $id = $this->repository->create($this->boardId, 'improve', 'Merci à Zéphyrine pour le feu');

        $this->assertSame('Merci à Zéphyrine pour le feu', $this->repository->findById($id)?->body);
        $row = $this->row($id);
        $this->assertNull($row['body']);
        foreach ($row as $column => $value) {
            $this->assertStringNotContainsString('Zéphyrine', (string) $value, $column);
        }
    }

    /**
     * An upgraded installation's clear text is encrypted and emptied on the
     * first read, and a pass rolled back with the caller's transaction is
     * not counted as done: the text is still read from the old column, and
     * the next read carries it over.
     */
    public function testAClearTextIsReadThenCarriedOverEvenAfterARollback(): void
    {
        $id = $this->legacyComment('Ancien mot en clair');
        self::resetCarryOver();

        try {
            $this->pdo->beginTransaction();
            $this->assertSame('Ancien mot en clair', $this->repository->findById($id)?->body);
            $this->pdo->rollBack();
            $this->assertSame('Ancien mot en clair', $this->row($id)['body'], 'the rollback did not restore it');

            $this->assertSame('Ancien mot en clair', $this->repository->findByBoardId($this->boardId)[0]->body);
            $row = $this->row($id);
            $this->assertNull($row['body'], 'the rolled-back carry-over was never run again');
            $this->assertNotNull($row['body_encrypted']);
            $this->assertSame('Ancien mot en clair', $this->repository->findById($id)?->body);
        } finally {
            self::resetCarryOver();
        }
    }

    /**
     * A clear value beside one already encrypted is stale and goes, and the
     * encrypted one is never overwritten by it.
     */
    public function testAStaleClearValueBesideAnEncryptedOneIsErasedNotCarried(): void
    {
        $id = $this->repository->create($this->boardId, 'good', 'Texte chiffré');
        $this->pdo->prepare('UPDATE retro_comments SET body = ? WHERE id = ?')->execute(['Texte périmé', $id]);
        self::resetCarryOver();

        try {
            $this->assertSame('Texte chiffré', $this->repository->findById($id)?->body);
            $this->assertNull($this->row($id)['body']);
        } finally {
            self::resetCarryOver();
        }
    }

    private function legacyComment(string $text): int
    {
        $this->pdo->prepare('INSERT INTO retro_comments (board_id, column_key, body) VALUES (?, ?, ?)')
            ->execute([$this->boardId, 'good', $text]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return array<string, mixed>
     */
    private function row(int $id): array
    {
        $row = $this->pdo->query('SELECT * FROM retro_comments WHERE id = ' . $id)->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row);

        return $row;
    }

    private static function resetCarryOver(): void
    {
        (new \ReflectionProperty(\Modules\Retro\Repository\FreeTextCarryOver::class, 'carriedOver'))
            ->setValue(null, []);
        (new \ReflectionProperty(\Modules\Retro\Repository\FreeTextCarryOver::class, 'legacyColumnPresent'))
            ->setValue(null, []);
    }
}
