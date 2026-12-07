<?php

declare(strict_types=1);

namespace Tests\Modules\Presences\Repository;

use Core\Security\EncryptionService;
use Modules\Presences\Repository\FamilyNoteRepository;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Presences\PresencesTestHelper;

/**
 * Issue #1713: what a family said about a meeting — the excuse and the
 * word, each half written without touching the other, the word encrypted,
 * a row with nothing left in it deleted.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class FamilyNoteRepositoryTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private FamilyNoteRepository $notes;
    private int $member;
    private int $other;
    private int $account;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        PresencesTestHelper::createTables($this->pdo);
        $this->encryption = PresencesTestHelper::encryption();
        $this->notes = new FamilyNoteRepository($this->pdo, $this->encryption);

        $year = PresencesTestHelper::createScoutYear($this->pdo, '2025-2026', '2025-09-01', '2026-08-31');
        $this->member = PresencesTestHelper::createMember(
            $this->pdo, $this->encryption, $year, 'Basile', 'Hargot', 'animated', null
        )['memberId'];
        $this->other = PresencesTestHelper::createMember(
            $this->pdo, $this->encryption, $year, 'Inès', 'Rolin', 'animated', null
        )['memberId'];
        $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)')
            ->execute(['x', 'parent-index']);
        $this->account = (int) $this->pdo->lastInsertId();
    }

    public function testAnExcuseIsRecordedWithItsAuthorAndDate(): void
    {
        $this->notes->saveExcused(10, $this->member, true, $this->account);

        $note = $this->notes->find(10, $this->member);
        self::assertNotNull($note);
        self::assertTrue($note->excused);
        self::assertSame($this->account, $note->excusedBy);
        self::assertNotNull($note->excusedAt);
        self::assertNull($note->comment);
    }

    public function testTheWordIsStoredEncryptedAndReadBackClear(): void
    {
        $this->notes->saveComment(10, $this->member, '  Arrivera vers 15 h  ', $this->account);

        $stored = (string) $this->pdo->query('SELECT comment_encrypted FROM presences_family_notes')->fetchColumn();
        self::assertStringNotContainsString('Arrivera', $stored);
        $note = $this->notes->find(10, $this->member);
        self::assertSame('Arrivera vers 15 h', $note?->comment);
        self::assertSame($this->account, $note->commentBy);
        self::assertFalse($note->excused);
    }

    public function testEachHalfIsWrittenWithoutTouchingTheOther(): void
    {
        $this->notes->saveExcused(10, $this->member, true, $this->account);
        $this->notes->saveComment(10, $this->member, 'Malade', null);
        $this->notes->saveExcused(10, $this->member, false, null);

        $note = $this->notes->find(10, $this->member);
        self::assertNotNull($note);
        self::assertFalse($note->excused);
        self::assertNull($note->excusedBy, 'a withdrawn excuse has no author');
        self::assertNull($note->excusedAt);
        self::assertSame('Malade', $note->comment);
    }

    public function testARowWithNothingLeftIsDeleted(): void
    {
        $this->notes->saveExcused(10, $this->member, true, $this->account);
        $this->notes->saveComment(10, $this->member, 'Malade', $this->account);
        $this->notes->saveComment(10, $this->member, '   ', $this->account);
        $this->notes->saveExcused(10, $this->member, false, $this->account);

        self::assertNull($this->notes->find(10, $this->member));
        self::assertSame(0, $this->notes->countForMember($this->member));
    }

    public function testTheWordIsBounded(): void
    {
        $this->notes->saveComment(10, $this->member, str_repeat('é', 600), null);

        $comment = (string) $this->notes->find(10, $this->member)?->comment;
        self::assertSame(FamilyNoteRepository::MAX_COMMENT_LENGTH, mb_strlen($comment));
        self::assertNull(FamilyNoteRepository::normalize(" \n "));
    }

    public function testNotesAreReadByEventAndByMember(): void
    {
        $this->notes->saveExcused(10, $this->member, true, null);
        $this->notes->saveExcused(10, $this->other, true, null);
        $this->notes->saveComment(11, $this->member, 'Mot', null);

        $byEvent = $this->notes->findByEvents([10, 11, 12]);
        self::assertSame([10, 11, 12], array_keys($byEvent));
        self::assertSame([], $byEvent[12], 'a meeting nobody wrote about is there, empty');
        self::assertSame([$this->member, $this->other], array_keys($this->notes->findByEvents([10])[10]));
        self::assertCount(2, $this->notes->findByEvent(10));
        self::assertSame([], $this->notes->findByEvents([]));
        self::assertSame([10, 11], array_keys($this->notes->findByMemberAndEvents($this->member, [10, 11])));
    }

    public function testDeletingAMeetingDeletesItsNotes(): void
    {
        $this->notes->saveExcused(10, $this->member, true, null);
        $this->notes->saveExcused(11, $this->member, true, null);

        $this->notes->deleteByEvent(10);

        self::assertNull($this->notes->find(10, $this->member));
        self::assertNotNull($this->notes->find(11, $this->member));
    }

    public function testErasingTheWordsKeepsTheExcusesAndDropsEmptyRows(): void
    {
        $this->notes->saveExcused(10, $this->member, true, null);
        $this->notes->saveComment(10, $this->member, 'Malade', null);
        $this->notes->saveComment(11, $this->member, 'Retard', null);
        $this->notes->saveComment(10, $this->other, 'Autre', null);

        self::assertSame(2, $this->notes->eraseComments([$this->member]));

        $kept = $this->notes->find(10, $this->member);
        self::assertTrue($kept?->excused);
        self::assertNull($kept->comment);
        self::assertNull($this->notes->find(11, $this->member));
        self::assertSame('Autre', $this->notes->find(10, $this->other)?->comment);
        self::assertSame(0, $this->notes->eraseComments([]));
    }

    public function testMergingKeepsTheLatestHalfOfEach(): void
    {
        $this->insert(10, $this->member, 1, '2026-01-02 10:00:00', 'Ancien mot', '2026-01-01 10:00:00');
        $this->insert(10, $this->other, 0, null, 'Nouveau mot', '2026-01-03 10:00:00');
        $this->insert(11, $this->other, 1, '2026-01-04 10:00:00', null, null);

        self::assertSame(['handled' => 2, 'collisions' => 1], $this->notes->mergeMember($this->member, $this->other));

        $merged = $this->notes->find(10, $this->member);
        self::assertTrue($merged?->excused, 'a dated excuse wins over an undated withdrawal');
        self::assertSame('Nouveau mot', $merged->comment);
        self::assertTrue($this->notes->find(11, $this->member)?->excused);
        self::assertSame(0, $this->notes->countForMember($this->other));
    }

    private function insert(
        int $event,
        int $member,
        int $excused,
        ?string $excusedAt,
        ?string $comment,
        ?string $commentAt
    ): void {
        $this->pdo->prepare(
            'INSERT INTO presences_family_notes
                (calendar_event_id, member_id, excused, excused_at, comment_encrypted, comment_at)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            $event,
            $member,
            $excused,
            $excusedAt,
            $comment !== null ? $this->encryption->encrypt($comment, FamilyNoteRepository::COMMENT_CONTEXT) : null,
            $commentAt,
        ]);
    }
}
