<?php

declare(strict_types=1);

namespace Tests\Modules\Groups\Service;

use Modules\Groups\Repository\DiscussionGroup;
use Modules\Groups\Repository\GroupMemberRepository;
use Modules\Groups\Repository\GroupRepository;
use Modules\Groups\Repository\GroupSectionRepository;
use Modules\Groups\Service\GroupService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Groups\GroupsTestHelper;

/**
 * The last-moderator protection on the two MODERATOR-driven paths —
 * "Retirer la modération" and "Retirer ce membre" — which used to bypass
 * the guard the voluntary departure has always had
 * (GroupMemberRepository::removeUnlessLastModerator()): a group must keep
 * a moderator of its own (ARCHITECTURE.md §8.40), whoever is doing the
 * removing.
 *
 * @group database
 */
#[Group('database')]
class GroupServiceTest extends TestCase
{
    private \PDO $pdo;
    private GroupRepository $groupRepo;
    private GroupMemberRepository $memberRepo;
    private GroupService $service;
    private int $groupId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        GroupsTestHelper::createTables($this->pdo);

        $this->groupRepo = new GroupRepository($this->pdo);
        $this->memberRepo = new GroupMemberRepository($this->pdo);
        $this->service = new GroupService(
            $this->groupRepo,
            new GroupSectionRepository($this->pdo),
            $this->memberRepo,
            $this->createStub(\Core\Journal\JournalService::class)
        );

        $yearId = GroupsTestHelper::createScoutYear($this->pdo, '2025-2026', true);
        $this->groupId = $this->groupRepo->create('Projet camp', $yearId, null, 3);
        // Member 3 is the group's one bound moderator (account 300).
        $this->memberRepo->add($this->groupId, 3, true, null, 300);
    }

    private function group(): DiscussionGroup
    {
        $group = $this->groupRepo->findById($this->groupId);
        \assert($group !== null);

        return $group;
    }

    // ---- "Retirer la modération" ----

    public function testRevokingTheLastModeratorIsRefusedAndChangesNothing(): void
    {
        $this->assertFalse($this->service->setModerator($this->group(), 3, false, 1));

        $row = $this->memberRepo->find($this->groupId, 3);
        $this->assertNotNull($row);
        $this->assertTrue($row->isModerator);
        $this->assertSame(300, $row->moderatorUserAccountId);
    }

    public function testASecondModeratorMakesRevokingSucceedAndClearsBothColumns(): void
    {
        $this->memberRepo->add($this->groupId, 4, true, null, 400);

        $this->assertTrue($this->service->setModerator($this->group(), 3, false, 1));

        $row = $this->memberRepo->find($this->groupId, 3);
        $this->assertNotNull($row);
        $this->assertFalse($row->isModerator);
        $this->assertNull($row->moderatorUserAccountId);
        $this->assertSame(1, $this->memberRepo->countModerators($this->groupId));
    }

    /**
     * A flag granted before it named a login moderates nothing
     * (Service\ModeratorBindingService), so clearing it takes nothing
     * away — even when it is the only is_moderator row the group has.
     */
    public function testClearingAnUnboundModeratorFlagIsAlwaysAllowed(): void
    {
        $unboundOnlyGroup = $this->groupRepo->create('Ancien groupe', null, null, 5);
        $this->memberRepo->add($unboundOnlyGroup, 5, true, null, null);
        $group = $this->groupRepo->findById($unboundOnlyGroup);
        \assert($group !== null);

        $this->assertTrue($this->service->setModerator($group, 5, false, 1));

        $row = $this->memberRepo->find($unboundOnlyGroup, 5);
        $this->assertNotNull($row);
        $this->assertFalse($row->isModerator);
    }

    public function testGrantingStillNamesTheLogin(): void
    {
        $this->memberRepo->add($this->groupId, 4, false);

        $this->assertTrue($this->service->setModerator($this->group(), 4, true, 3, 400));

        $row = $this->memberRepo->find($this->groupId, 4);
        $this->assertNotNull($row);
        $this->assertTrue($row->isModerator);
        $this->assertSame(400, $row->moderatorUserAccountId);
    }

    // ---- "Retirer ce membre" ----

    public function testRemovingTheLastModeratorIsRefusedAndKeepsTheirRow(): void
    {
        $this->assertFalse($this->service->removeMember($this->group(), 3));

        $this->assertNotNull($this->memberRepo->find($this->groupId, 3));
        $this->assertSame(1, $this->memberRepo->countModerators($this->groupId));
    }

    public function testRemovingAnOrdinaryMemberStillWorks(): void
    {
        $this->memberRepo->add($this->groupId, 4, false);

        $this->assertTrue($this->service->removeMember($this->group(), 4));

        $this->assertNull($this->memberRepo->find($this->groupId, 4));
    }

    public function testASecondModeratorMakesRemovingAModeratorSucceed(): void
    {
        $this->memberRepo->add($this->groupId, 4, true, null, 400);

        $this->assertTrue($this->service->removeMember($this->group(), 3));

        $this->assertNull($this->memberRepo->find($this->groupId, 3));
        $this->assertSame(1, $this->memberRepo->countModerators($this->groupId));
    }

    /** Issue #2100: every grant of moderation is written down, ids only. */
    public function testEveryGrantOfModerationIsJournaledAsSecurity(): void
    {
        $lines = [];
        $journal = $this->createMock(\Core\Journal\JournalService::class);
        $journal->expects($this->exactly(2))->method('log')->willReturnCallback(
            static function (
                string $category,
                string $type,
                string $level,
                string $description,
                array $context = [],
                ?int $userId = null
            ) use (&$lines): void {
                $lines[] = [$category, $type, $level, $context, $userId];
            }
        );
        $service = new GroupService(
            $this->groupRepo,
            new GroupSectionRepository($this->pdo),
            $this->memberRepo,
            $journal
        );

        $service->setModerator($this->group(), 4, true, 3, 400, 300);
        // Revoking and a grant naming no account are no grant.
        $service->setModerator($this->group(), 4, false, 3, null, 300);
        $service->setModerator($this->group(), 5, true, 3, null, 300);
        $created = $service->createInvitationGroup('Camp', null, 6, 600);

        $this->assertSame([
            ['groups', 'group_moderator_granted', 'security',
                ['group_id' => $this->groupId, 'member_id' => 4, 'user_account_id' => 400], 300],
            ['groups', 'group_moderator_granted', 'security',
                ['group_id' => $created, 'member_id' => 6, 'user_account_id' => 600], 600],
        ], $lines);
    }

    /**
     * An invitation landing between the grant's read and its insert leaves a
     * row the insert must not replace: the grant is applied to it, so the
     * journal line stays true.
     */
    public function testAGrantRacedByAnInvitationIsStillApplied(): void
    {
        $this->memberRepo->add($this->groupId, 7);
        // The grant's own read predates the invitation; every later read is real.
        $raced = new class ($this->pdo) extends GroupMemberRepository {
            private bool $first = true;

            public function find(int $groupId, int $memberId): ?\Modules\Groups\Repository\GroupMember
            {
                if ($this->first) {
                    $this->first = false;

                    return null;
                }

                return parent::find($groupId, $memberId);
            }
        };

        $this->assertTrue($raced->setModerator($this->groupId, 7, true, 3, 700));

        $this->assertSame(700, $this->memberRepo->find($this->groupId, 7)?->moderatorUserAccountId);
    }

    /** A member removed while being named: nothing was granted, nothing is written. */
    public function testAGrantOnARowRemovedMeanwhileIsNotJournaled(): void
    {
        $this->memberRepo->add($this->groupId, 8);
        $row = $this->memberRepo->find($this->groupId, 8);
        $gone = $this->getMockBuilder(GroupMemberRepository::class)
            ->setConstructorArgs([$this->pdo])
            ->onlyMethods(['find'])
            ->getMock();
        $gone->expects($this->exactly(2))->method('find')->willReturnOnConsecutiveCalls($row, null);
        $journal = $this->createMock(\Core\Journal\JournalService::class);
        $journal->expects($this->never())->method('log');
        $service = new GroupService($this->groupRepo, new GroupSectionRepository($this->pdo), $gone, $journal);

        $this->assertTrue($service->setModerator($this->group(), 8, true, 3, 800));
    }
}
