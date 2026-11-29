<?php

declare(strict_types=1);

namespace Tests\Modules\Finance\Repository;

use Core\Badge\BadgeRepository;
use Core\Member\MemberEmailRepository;
use Core\Security\EncryptionService;
use Modules\Finance\Repository\SenderStaffRepository;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * Who counts as staff for a receipt from the mail to be matched on its own
 * (#1526, the maintainer's answer): the sender rule's chiefs and stewards of
 * a section, plus the chef d'unité and the treasurer even without one — in
 * one scout year, on an active member year. Never an animé.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class SenderStaffRepositoryTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private int $nextMember = 0;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        $this->pdo->exec("INSERT INTO scout_years (id, label, start_date, end_date, is_current)
                          VALUES (1, '2026-2027', '2026-09-01', '2027-08-31', 1),
                                 (2, '2025-2026', '2025-09-01', '2026-08-31', 0)");
        $this->pdo->exec("INSERT INTO age_branches (id, desk_code, label, sort_order) VALUES (1, 'LOU', 'Louveteaux', 20)");
        $this->pdo->exec("INSERT INTO sections (id, age_branch_id, desk_code, name) VALUES (10, 1, 'LOU1', 'Meute')");
        $this->pdo->exec("INSERT INTO functions (id, desk_code, label, role) VALUES
            (1, 'ANIM', 'Animateur', 'chief'),
            (2, 'INT', 'Intendant', 'intendant'),
            (3, 'CU', 'Chef d''unité', 'admin'),
            (4, 'LOUV', 'Louveteau', 'identified')");
    }

    public function testAChiefOfASectionIsStaff(): void
    {
        $this->member('chef@unite.be', 1, functionId: 1, sectionId: 10);

        $this->assertTrue($this->repository()->isStaffOrTreasurer('chef@unite.be', 1));
    }

    public function testTheStewardOfASectionIsStaff(): void
    {
        $this->member('intendant@unite.be', 1, functionId: 2, sectionId: 10);

        $this->assertTrue($this->repository()->isStaffOrTreasurer('Intendant@Unite.be ', 1));
    }

    /** The Staff d'U before its membership is synced into its section: role admin, no section. */
    public function testAChefDUniteWithNoSectionIsStaff(): void
    {
        $this->member('cu@unite.be', 1, functionId: 3, sectionId: null);

        $this->assertTrue($this->repository()->isStaffOrTreasurer('cu@unite.be', 1));
    }

    public function testATreasurerWithNoSectionIsStaff(): void
    {
        $memberYearId = $this->member('tresorier@unite.be', 1, functionId: null, sectionId: null);
        $this->treasurerBadge($memberYearId);

        $this->assertTrue($this->repository()->isStaffOrTreasurer('tresorier@unite.be', 1));
    }

    /** No badge in force, no treasurer this way — the rule of #1107. */
    public function testADeactivatedTreasurerBadgeMakesNobodyStaff(): void
    {
        $memberYearId = $this->member('tresorier@unite.be', 1, functionId: null, sectionId: null);
        $this->treasurerBadge($memberYearId, active: false);

        $this->assertFalse($this->repository()->isStaffOrTreasurer('tresorier@unite.be', 1));
    }

    /** An animé carries their section on their own function row: the role is what tells them apart. */
    public function testAnAnimeIsNotStaff(): void
    {
        $this->member('parent@example.be', 1, functionId: 4, sectionId: 10);

        $this->assertFalse($this->repository()->isStaffOrTreasurer('parent@example.be', 1));
    }

    /** A former animateur: staff last year, nothing this year. */
    public function testStaffOfAnotherYearIsNotStaffThisYear(): void
    {
        $this->member('ancien@unite.be', 2, functionId: 1, sectionId: 10);

        $this->assertFalse($this->repository()->isStaffOrTreasurer('ancien@unite.be', 1));
        $this->assertTrue($this->repository()->isStaffOrTreasurer('ancien@unite.be', 2));
    }

    public function testAnInactiveMemberYearIsNotStaff(): void
    {
        $this->member('parti@unite.be', 1, functionId: 1, sectionId: 10, active: false);

        $this->assertFalse($this->repository()->isStaffOrTreasurer('parti@unite.be', 1));
    }

    /** A confirmed secondary address is the member's own; a pending one proves nothing. */
    public function testAConfirmedSecondaryAddressCountsAndAPendingOneDoesNot(): void
    {
        $this->member('desk@unite.be', 1, functionId: 1, sectionId: 10);
        $memberId = $this->nextMember;
        $this->secondaryAddress($memberId, 'perso@example.be', 'valid');
        $this->secondaryAddress($memberId, 'pas-encore@example.be', 'pending');

        $this->assertTrue($this->repository()->isStaffOrTreasurer('perso@example.be', 1));
        $this->assertFalse($this->repository()->isStaffOrTreasurer('pas-encore@example.be', 1));
    }

    public function testAnUnknownOrMalformedAddressIsNobody(): void
    {
        $this->assertFalse($this->repository()->isStaffOrTreasurer('inconnu@example.be', 1));
        $this->assertFalse($this->repository()->isStaffOrTreasurer('pas une adresse', 1));
        $this->assertFalse($this->repository()->isStaffOrTreasurer('', 1));
    }

    private function repository(): SenderStaffRepository
    {
        return new SenderStaffRepository(
            $this->pdo,
            $this->encryption,
            new MemberEmailRepository($this->pdo, $this->encryption),
            new BadgeRepository($this->pdo)
        );
    }

    private function member(string $email, int $yearId, ?int $functionId, ?int $sectionId, bool $active = true): int
    {
        $this->nextMember++;
        $this->pdo->prepare('INSERT INTO members (id, desk_id) VALUES (?, ?)')->execute([$this->nextMember, 'D' . $this->nextMember]);
        $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted,
                                       email_blind_index, is_active)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            $this->nextMember,
            $yearId,
            'x',
            'y',
            $this->encryption->blindIndex(strtolower($email), 'email'),
            $active ? 1 : 0,
        ]);
        $memberYearId = (int) $this->pdo->lastInsertId();

        if ($functionId !== null) {
            $this->pdo->prepare('INSERT INTO member_functions (member_year_id, function_id, section_id) VALUES (?, ?, ?)')
                ->execute([$memberYearId, $functionId, $sectionId]);
        }

        return $memberYearId;
    }

    private function treasurerBadge(int $memberYearId, bool $active = true): void
    {
        $this->pdo->prepare('INSERT INTO badges (name, is_default, is_active) VALUES (?, 1, ?)')
            ->execute([\Core\Badge\BadgeService::BADGE_TREASURER, $active ? 1 : 0]);
        $this->pdo->prepare('INSERT INTO member_badges (member_year_id, badge_id) VALUES (?, ?)')
            ->execute([$memberYearId, (int) $this->pdo->lastInsertId()]);
    }

    private function secondaryAddress(int $memberId, string $email, string $status): void
    {
        $this->pdo->prepare(
            "INSERT INTO member_emails (member_id, email_encrypted, email_blind_index, source, status)
             VALUES (?, 'x', ?, 'manual', ?)"
        )->execute([$memberId, $this->encryption->blindIndex($email, 'email'), $status]);
    }
}
