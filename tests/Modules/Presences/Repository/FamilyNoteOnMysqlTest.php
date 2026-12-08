<?php

declare(strict_types=1);

namespace Tests\Modules\Presences\Repository;

use Core\Security\EncryptionService;
use Modules\Presences\Repository\FamilyNoteRepository;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * Issue #1713, on the production engine: FamilyNoteRepository writes each
 * half with `ON DUPLICATE KEY UPDATE` and merges two identities with a
 * locking read and string-compared timestamps (AGENTS.md § Database).
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class FamilyNoteOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    public function testEachHalfIsUpsertedWithoutTouchingTheOther(): void
    {
        $pdo = $this->productionEngine();
        $notes = $this->notes($pdo);
        $member = $this->member($pdo, 'FN-UPSERT');

        $notes->saveExcused(20, $member, true, null);
        $notes->saveComment(20, $member, 'Arrivera tard', null);
        $notes->saveExcused(20, $member, false, null);

        $note = $notes->find(20, $member);
        $this->assertNotNull($note);
        $this->assertFalse($note->excused);
        $this->assertNull($note->excusedAt);
        $this->assertSame('Arrivera tard', $note->comment);
        $this->assertSame(1, $notes->countForMember($member));

        $notes->saveComment(20, $member, null, null);
        $this->assertNull($notes->find(20, $member), 'a row with nothing left is deleted');
    }

    public function testMergingKeepsTheLatestHalfOfEach(): void
    {
        $pdo = $this->productionEngine();
        $notes = $this->notes($pdo);
        $kept = $this->member($pdo, 'FN-KEPT');
        $merged = $this->member($pdo, 'FN-MERGED');
        $encryption = $this->encryption();
        $row = $pdo->prepare(
            'INSERT INTO presences_family_notes
                (calendar_event_id, member_id, excused, excused_at, comment_encrypted, comment_at)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $row->execute([
            30, $kept, 1, '2026-01-02 10:00:00',
            $encryption->encrypt('Ancien', FamilyNoteRepository::COMMENT_CONTEXT), '2026-01-01 10:00:00',
        ]);
        $row->execute([
            30, $merged, 0, null,
            $encryption->encrypt('Nouveau', FamilyNoteRepository::COMMENT_CONTEXT), '2026-01-03 10:00:00',
        ]);
        $row->execute([31, $merged, 1, '2026-01-04 10:00:00', null, null]);

        $pdo->beginTransaction();
        $this->assertSame(['handled' => 2, 'collisions' => 1], $notes->mergeMember($kept, $merged));
        $pdo->commit();

        $note = $notes->find(30, $kept);
        $this->assertTrue($note?->excused);
        $this->assertSame('Nouveau', $note->comment);
        $this->assertTrue($notes->find(31, $kept)?->excused);
        $this->assertSame(0, $notes->countForMember($merged));
    }

    public function testTheStaffCountsJoinTheFamilysExcuseOnTheProductionEngine(): void
    {
        // The UNION of an ENUM column and a string literal is where the two
        // engines could disagree (collation, types): proven here (#1713, D4).
        $pdo = $this->productionEngine();
        $notes = $this->notes($pdo);
        $records = new \Modules\Presences\Repository\PresenceRepository($pdo, $this->encryption());
        $pointed = $this->member($pdo, 'FN-COUNT-POINTED');
        $excused = $this->member($pdo, 'FN-COUNT-EXCUSED');
        $commented = $this->member($pdo, 'FN-COUNT-COMMENTED');

        $records->saveStatus(40, $pointed, \Modules\Presences\Value\PresenceStatus::ABSENT, null);
        $notes->saveExcused(40, $pointed, true, null);
        $notes->saveExcused(40, $excused, true, null);
        $records->saveComment(40, $commented, 'Prévenu.', null);
        $notes->saveExcused(40, $commented, true, null);

        $counts = $records->countByStatusForEvents([40, 41]);
        ksort($counts[40]);

        $this->assertSame(['absent' => 1, 'excused' => 2], $counts[40]);
        $this->assertSame([], $counts[41]);
    }

    private function notes(\PDO $pdo): FamilyNoteRepository
    {
        return new FamilyNoteRepository($pdo, $this->encryption());
    }

    private function encryption(): EncryptionService
    {
        return new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
    }

    private function member(\PDO $pdo, string $deskId): int
    {
        $pdo->prepare('INSERT INTO members (desk_id) VALUES (?)')->execute([$deskId]);

        return (int) $pdo->lastInsertId();
    }
}
