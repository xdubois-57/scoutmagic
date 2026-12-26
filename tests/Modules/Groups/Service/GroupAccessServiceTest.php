<?php

declare(strict_types=1);

namespace Tests\Modules\Groups\Service;

use Core\Member\SectionMembershipRepository;
use Core\Security\Role;
use Modules\Groups\Repository\DiscussionGroup;
use Modules\Groups\Repository\GroupMemberRepository;
use Modules\Groups\Repository\GroupRepository;
use Modules\Groups\Repository\GroupSectionRepository;
use Modules\Groups\Repository\Post;
use Modules\Groups\Repository\PostRepository;
use Modules\Groups\Repository\Reply;
use Modules\Groups\Repository\ReplyRepository;
use Modules\Groups\Service\GroupAccessService;
use Modules\Groups\Service\GroupService;
use Modules\Groups\Service\GroupSessionContext;
use Modules\Groups\Service\PostPermission;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Groups\GroupsTestHelper;

/**
 * @group database
 */
#[Group('database')]
class GroupAccessServiceTest extends TestCase
{
    private \PDO $pdo;
    private GroupAccessService $access;
    private GroupService $groupService;
    private GroupRepository $groupRepo;
    private GroupMemberRepository $memberRepo;
    private int $currentYearId;
    private int $pastYearId;
    private int $louveteauxId;
    private int $eclaireursId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        GroupsTestHelper::createTables($this->pdo);

        $this->groupRepo = new GroupRepository($this->pdo);
        $sectionRepo = new GroupSectionRepository($this->pdo);
        $this->memberRepo = new GroupMemberRepository($this->pdo);
        $this->access = new GroupAccessService($this->memberRepo, $sectionRepo, new SectionMembershipRepository($this->pdo), \Tests\Modules\Groups\GroupsTestHelper::archiveRule($this->pdo));
        $this->groupService = new GroupService(
            $this->groupRepo,
            $sectionRepo,
            $this->memberRepo,
            $this->createStub(\Core\Journal\JournalService::class)
        );

        $this->currentYearId = GroupsTestHelper::createScoutYear($this->pdo, '2025-2026', true);
        $this->pastYearId = GroupsTestHelper::createScoutYear($this->pdo, '2024-2025', false);
        $this->louveteauxId = GroupsTestHelper::createSection($this->pdo, 'LOU', 'Louveteaux');
        $this->eclaireursId = GroupsTestHelper::createSection($this->pdo, 'ECL', 'Éclaireurs');
    }

    /**
     * @param int[] $linkedMemberIds
     */
    private function context(
        array $linkedMemberIds,
        string $role = 'identified',
        bool $completeProfile = true,
        ?int $yearId = null,
        int $accountId = 1
    ): GroupSessionContext {
        return new GroupSessionContext(
            $accountId,
            Role::fromString($role),
            $linkedMemberIds,
            $yearId ?? $this->currentYearId,
            $completeProfile
        );
    }

    private function sectionGroup(): int
    {
        $creator = GroupsTestHelper::createMember($this->pdo, 'CREATOR');

        // Granted to the account the context() above identifies as: the
        // flag names a login, so a fixture that names none moderates
        // nothing (Service\GroupAccessService::canModerate()).
        return $this->groupService->createSectionGroup(
            'Louveteaux 2025-2026',
            $this->louveteauxId,
            $this->currentYearId,
            $creator,
            1
        );
    }

    // --- canRead -------------------------------------------------------

    public function testDerivedMemberOfALinkedSectionCanRead(): void
    {
        $groupId = $this->sectionGroup();
        $memberId = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'M1', $this->louveteauxId, $this->currentYearId);

        $this->assertTrue($this->access->canRead($this->groupRepo->findById($groupId), $this->context([$memberId])));
    }

    public function testExplicitlyInvitedMemberCanRead(): void
    {
        $groupId = $this->sectionGroup();
        $memberId = GroupsTestHelper::createMember($this->pdo, 'M2');
        $this->groupService->inviteMember($this->groupRepo->findById($groupId), $memberId, 1);

        $this->assertTrue($this->access->canRead($this->groupRepo->findById($groupId), $this->context([$memberId])));
    }

    public function testANonMemberCannotRead(): void
    {
        $groupId = $this->sectionGroup();
        $outsider = GroupsTestHelper::createMember($this->pdo, 'OUT');

        $this->assertFalse($this->access->canRead($this->groupRepo->findById($groupId), $this->context([$outsider])));
    }

    public function testAMemberOfADifferentSectionGroupCannotRead(): void
    {
        $groupId = $this->sectionGroup();
        // Belongs to a section this group is not linked to.
        $other = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'M3', $this->eclaireursId, $this->currentYearId);

        $this->assertFalse($this->access->canRead($this->groupRepo->findById($groupId), $this->context([$other])));
    }

    public function testASiteAdminCanReadAnyGroup(): void
    {
        $groupId = $this->sectionGroup();
        $stranger = GroupsTestHelper::createMember($this->pdo, 'ADMINMEMBER');

        $this->assertTrue($this->access->canRead($this->groupRepo->findById($groupId), $this->context([$stranger], 'admin')));
    }

    public function testAChiefWhoIsNotAMemberCannotRead(): void
    {
        // Deliberately no chief bypass: only a site admin is an implicit
        // moderator, a chief is an ordinary member or nothing at all.
        $groupId = $this->sectionGroup();
        $chiefMember = GroupsTestHelper::createMember($this->pdo, 'CHIEFMEMBER');

        $this->assertFalse($this->access->canRead($this->groupRepo->findById($groupId), $this->context([$chiefMember], 'chief')));
    }

    // --- archives ------------------------------------------------------

    public function testAPastYearGroupStaysReadableByAThenMember(): void
    {
        $creator = GroupsTestHelper::createMember($this->pdo, 'C2');
        $groupId = $this->groupService->createSectionGroup('Louveteaux 2024-2025', $this->louveteauxId, $this->pastYearId, $creator);
        $thenMember = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'THEN', $this->louveteauxId, $this->pastYearId);

        $this->assertTrue($this->access->canRead($this->groupRepo->findById($groupId), $this->context([$thenMember])));
    }

    public function testAPastYearGroupIsInvisibleToACurrentMemberWhoWasNotThereThatYear(): void
    {
        $creator = GroupsTestHelper::createMember($this->pdo, 'C3');
        $groupId = $this->groupService->createSectionGroup('Louveteaux 2024-2025', $this->louveteauxId, $this->pastYearId, $creator);
        // Same section, but only from the current year onwards.
        $newcomer = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'NEW', $this->louveteauxId, $this->currentYearId);

        $this->assertFalse($this->access->canRead($this->groupRepo->findById($groupId), $this->context([$newcomer])));
    }

    // --- a change of section ------------------------------------------

    /**
     * The maintainer's rule: a family whose child changed section keeps
     * no access to the former section's group once the period there is
     * closed — they move to the new section's group, the same request.
     */
    public function testAMemberWhoChangedSectionLosesTheFormerSectionsGroup(): void
    {
        $louveteaux = $this->sectionGroup();
        $creator = GroupsTestHelper::createMember($this->pdo, 'CE');
        $eclaireurs = $this->groupService->createSectionGroup('Éclaireurs 2025-2026', $this->eclaireursId, $this->currentYearId, $creator);
        $moved = GroupsTestHelper::createMember($this->pdo, 'MOVED');
        GroupsTestHelper::addPeriod($this->pdo, $moved, $this->louveteauxId, $this->currentYearId, '2025-09-01', '2026-01-15');
        GroupsTestHelper::addPeriod($this->pdo, $moved, $this->eclaireursId, $this->currentYearId, '2026-01-15', null);

        $context = $this->context([$moved]);
        $this->assertFalse($this->access->canRead($this->groupRepo->findById($louveteaux), $context));
        $this->assertFalse($this->access->canParticipate($this->groupRepo->findById($louveteaux), $context)->allowed);
        $this->assertSame([], $this->access->memberIdsAllowedToPostAs($this->groupRepo->findById($louveteaux), $context));
        $this->assertTrue($this->access->canRead($this->groupRepo->findById($eclaireurs), $context));
    }

    /** A member who left and came back to the same section that year is in it again. */
    public function testAMemberBackInTheSectionReadsItsGroupAgain(): void
    {
        $groupId = $this->sectionGroup();
        $back = GroupsTestHelper::createMember($this->pdo, 'BACK');
        GroupsTestHelper::addPeriod($this->pdo, $back, $this->louveteauxId, $this->currentYearId, '2025-09-01', '2025-11-01');
        GroupsTestHelper::addPeriod($this->pdo, $back, $this->louveteauxId, $this->currentYearId, '2026-02-01', null);

        $this->assertTrue($this->access->canRead($this->groupRepo->findById($groupId), $this->context([$back])));
    }

    /**
     * A period closed by the end of its year is not a departure: the
     * rollover closes every period on the year's own end date, and that
     * is what keeps a past group readable by the people who were there.
     */
    public function testAPastYearGroupStaysReadableByAMemberWhosePeriodTheYearEndClosed(): void
    {
        $creator = GroupsTestHelper::createMember($this->pdo, 'C2B');
        $groupId = $this->groupService->createSectionGroup('Louveteaux 2024-2025', $this->louveteauxId, $this->pastYearId, $creator);
        $thenMember = GroupsTestHelper::createMember($this->pdo, 'THENB');
        GroupsTestHelper::addPeriod($this->pdo, $thenMember, $this->louveteauxId, $this->pastYearId, '2024-09-01', '2025-08-31');

        $this->assertTrue($this->access->canRead($this->groupRepo->findById($groupId), $this->context([$thenMember])));
    }

    public function testAPastYearGroupIsClosedToAMemberWhoLeftItsSectionDuringThatYear(): void
    {
        $creator = GroupsTestHelper::createMember($this->pdo, 'C2C');
        $groupId = $this->groupService->createSectionGroup('Louveteaux 2024-2025', $this->louveteauxId, $this->pastYearId, $creator);
        $left = GroupsTestHelper::createMember($this->pdo, 'LEFT');
        GroupsTestHelper::addPeriod($this->pdo, $left, $this->louveteauxId, $this->pastYearId, '2024-09-01', '2025-02-01');
        GroupsTestHelper::addPeriod($this->pdo, $left, $this->eclaireursId, $this->pastYearId, '2025-02-01', '2025-08-31');

        $this->assertFalse($this->access->canRead($this->groupRepo->findById($groupId), $this->context([$left])));
    }

    // --- canModerate ---------------------------------------------------

    public function testTheCreatorIsAModeratorThroughTheLoginTheyCreatedItWith(): void
    {
        $creator = GroupsTestHelper::createMember($this->pdo, 'C4');
        $groupId = $this->groupService->createSectionGroup('G', $this->louveteauxId, $this->currentYearId, $creator, 1);

        $this->assertTrue($this->access->canModerate($this->groupRepo->findById($groupId), $this->context([$creator])));
    }

    /**
     * The rule this whole column exists for: two addresses can reach the
     * same member, and only the one the flag was granted to moderates.
     */
    public function testAnotherLoginOfTheSameMemberDoesNotModerate(): void
    {
        $creator = GroupsTestHelper::createMember($this->pdo, 'C4B');
        $groupId = $this->groupService->createSectionGroup('G', $this->louveteauxId, $this->currentYearId, $creator, 1);

        $otherLogin = new GroupSessionContext(2, Role::fromString('identified'), [$creator], $this->currentYearId, true);

        $this->assertFalse($this->access->canModerate($this->groupRepo->findById($groupId), $otherLogin));
    }

    /**
     * A flag granted before it named a login moderates nothing — the
     * state Service\ModeratorBindingService exists to resolve.
     */
    public function testAFlagThatNamesNoLoginModeratesNothing(): void
    {
        $creator = GroupsTestHelper::createMember($this->pdo, 'C4C');
        $groupId = $this->groupService->createSectionGroup('G', $this->louveteauxId, $this->currentYearId, $creator);

        $this->assertFalse($this->access->canModerate($this->groupRepo->findById($groupId), $this->context([$creator])));
    }

    public function testAnOrdinaryMemberIsNotAModerator(): void
    {
        $groupId = $this->sectionGroup();
        $memberId = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'M4', $this->louveteauxId, $this->currentYearId);

        $this->assertTrue($this->access->canRead($this->groupRepo->findById($groupId), $this->context([$memberId])));
        $this->assertFalse($this->access->canModerate($this->groupRepo->findById($groupId), $this->context([$memberId])));
    }

    public function testASiteAdminIsAnImplicitModerator(): void
    {
        $groupId = $this->sectionGroup();
        $stranger = GroupsTestHelper::createMember($this->pdo, 'ADM2');

        $this->assertTrue($this->access->canModerate($this->groupRepo->findById($groupId), $this->context([$stranger], 'admin')));
    }

    public function testAModeratorRowMayExistPurelyForTheFlagOnASectionGroup(): void
    {
        $groupId = $this->sectionGroup();
        $derived = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'M5', $this->louveteauxId, $this->currentYearId);

        $this->groupService->setModerator($this->groupRepo->findById($groupId), $derived, true, 1, 1);

        $this->assertTrue($this->access->canModerate($this->groupRepo->findById($groupId), $this->context([$derived])));
    }

    // --- canPost -------------------------------------------------------

    public function testCanPostForAnOrdinaryMemberOfAnOpenCurrentYearGroup(): void
    {
        $groupId = $this->sectionGroup();
        $memberId = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'M6', $this->louveteauxId, $this->currentYearId);

        $this->assertTrue($this->access->canPost($this->groupRepo->findById($groupId), $this->context([$memberId]))->allowed);
    }

    public function testCanPostRefusesANonMember(): void
    {
        $groupId = $this->sectionGroup();
        $outsider = GroupsTestHelper::createMember($this->pdo, 'OUT2');

        $permission = $this->access->canPost($this->groupRepo->findById($groupId), $this->context([$outsider]));
        $this->assertFalse($permission->allowed);
        $this->assertSame(PostPermission::REASON_NOT_MEMBER, $permission->reason);
    }

    // --- archived (issue #1350): one refusal, three causes -------------

    /**
     * Archived by hand or for inactivity: both leave a date, and the date
     * alone is enough. Still readable — archiving is never hiding.
     */
    public function testAnArchivedGroupIsReadableButRefusesParticipation(): void
    {
        $groupId = $this->sectionGroup();
        $memberId = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'M7', $this->louveteauxId, $this->currentYearId);
        $this->groupRepo->setArchived($groupId, '2026-02-01 10:00:00');
        $group = $this->groupRepo->findById($groupId);

        $this->assertTrue($this->access->canRead($group, $this->context([$memberId])));
        $this->assertArchivedRefusal($this->access->canParticipate($group, $this->context([$memberId])));
        $this->assertArchivedRefusal($this->access->canPost($group, $this->context([$memberId])));
    }

    /**
     * The end-of-year cause, in the window between the public year
     * changing and the daily task stamping a date: no date at all, and
     * participation is refused from the first second all the same, with
     * the very same reason and sentence.
     */
    public function testAPastYearGroupWithNoDateYetIsAlreadyArchived(): void
    {
        $creator = GroupsTestHelper::createMember($this->pdo, 'C5');
        $groupId = $this->groupService->createSectionGroup('G', $this->louveteauxId, $this->pastYearId, $creator);
        $thenMember = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'THEN2', $this->louveteauxId, $this->pastYearId);
        $group = $this->groupRepo->findById($groupId);
        $this->assertNull($group->archivedAt);

        $this->assertTrue($this->access->canRead($group, $this->context([$thenMember])));
        $this->assertArchivedRefusal($this->access->canParticipate($group, $this->context([$thenMember])));
    }

    /**
     * The end-of-year task has run: the date is there too. Nothing about
     * the answer changes.
     */
    public function testAPastYearGroupArchivedByTheYearEndTaskRefusesParticipation(): void
    {
        $creator = GroupsTestHelper::createMember($this->pdo, 'C5B');
        $groupId = $this->groupService->createSectionGroup('G', $this->louveteauxId, $this->pastYearId, $creator);
        $thenMember = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'THEN3', $this->louveteauxId, $this->pastYearId);
        $this->groupRepo->setArchived($groupId, '2025-09-02 03:00:00');

        $this->assertArchivedRefusal(
            $this->access->canParticipate($this->groupRepo->findById($groupId), $this->context([$thenMember]))
        );
    }

    /**
     * A chief previewing the past year — the session's effective year IS
     * the group's — used to be let back in: « past » was "not the
     * session's year". It is measured against the public year now.
     */
    public function testPreviewingThePastYearDoesNotReopenItsGroups(): void
    {
        $creator = GroupsTestHelper::createMember($this->pdo, 'C5C');
        $groupId = $this->groupService->createSectionGroup('G', $this->louveteauxId, $this->pastYearId, $creator);
        $thenMember = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'THEN4', $this->louveteauxId, $this->pastYearId);

        $permission = $this->access->canParticipate(
            $this->groupRepo->findById($groupId),
            $this->context([$thenMember], 'chief', true, $this->pastYearId)
        );

        $this->assertArchivedRefusal($permission);
    }

    /**
     * The other direction: a session on the year being prepared (the
     * staff year) still takes part in the current year's groups, which
     * are not archived for anybody.
     */
    public function testASessionOnTheNextYearStillTakesPartInTheCurrentYearsGroups(): void
    {
        $nextYearId = GroupsTestHelper::createScoutYear($this->pdo, '2026-2027', false);
        $groupId = $this->sectionGroup();
        $memberId = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'M7B', $this->louveteauxId, $this->currentYearId);

        $this->assertTrue(
            $this->access->canParticipate(
                $this->groupRepo->findById($groupId),
                $this->context([$memberId], 'chief', true, $nextYearId)
            )->allowed
        );
    }

    /**
     * A future year's group is prepared in advance and is never « past »,
     * whatever year the session is on.
     */
    public function testAFutureYearGroupIsNotArchived(): void
    {
        $nextYearId = GroupsTestHelper::createScoutYear($this->pdo, '2026-2027', false);
        $creator = GroupsTestHelper::createMember($this->pdo, 'C5D');
        $groupId = $this->groupService->createSectionGroup('G', $this->louveteauxId, $nextYearId, $creator);
        $nextMember = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'NEXT1', $this->louveteauxId, $nextYearId);

        $this->assertTrue(
            $this->access->canParticipate(
                $this->groupRepo->findById($groupId),
                $this->context([$nextMember], 'identified', true, $nextYearId)
            )->allowed
        );
    }

    private function assertArchivedRefusal(PostPermission $permission): void
    {
        $this->assertFalse($permission->allowed);
        $this->assertSame(PostPermission::REASON_ARCHIVED, $permission->reason);
        $this->assertSame(GroupAccessService::ARCHIVED_MESSAGE, $permission->message);
        $this->assertSame(
            'Ce groupe est archivé : vous pouvez encore le consulter, mais plus y participer.',
            $permission->message
        );
    }

    public function testCanPostRefusesAnIncompleteProfileAndPointsAtMonCompte(): void
    {
        $groupId = $this->sectionGroup();
        $memberId = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'M8', $this->louveteauxId, $this->currentYearId);

        $permission = $this->access->canPost(
            $this->groupRepo->findById($groupId),
            $this->context([$memberId], 'identified', false)
        );
        $this->assertFalse($permission->allowed);
        $this->assertSame(PostPermission::REASON_INCOMPLETE_PROFILE, $permission->reason);
        $this->assertSame('/account', $permission->actionUrl);
        $this->assertSame('Mon compte', $permission->actionLabel);
    }

    public function testAYearLessInvitationGroupIsPostableWhateverTheEffectiveYear(): void
    {
        $creator = GroupsTestHelper::createMember($this->pdo, 'C6');
        $groupId = $this->groupService->createInvitationGroup('Groupe de travail', null, $creator);

        $this->assertTrue($this->access->canPost($this->groupRepo->findById($groupId), $this->context([$creator]))->allowed);
    }

    // --- posting policy -------------------------------------------------

    /**
     * The whole point of the policy, and the whole point of it being TWO
     * questions: an ordinary member of a moderators-only group stops
     * publishing and keeps everything else.
     */
    public function testAMemberOfAModeratorsOnlyGroupMayNotPostButMayStillTakePart(): void
    {
        $groupId = $this->sectionGroup();
        $memberId = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'M20', $this->louveteauxId, $this->currentYearId);
        $this->groupRepo->setPostingPolicy($groupId, DiscussionGroup::POSTING_MODERATORS);
        $group = $this->groupRepo->findById($groupId);

        $permission = $this->access->canPost($group, $this->context([$memberId]));
        $this->assertFalse($permission->allowed);
        $this->assertSame(PostPermission::REASON_MODERATORS_ONLY, $permission->reason);
        $this->assertStringContainsString('commenter', $permission->message);

        $this->assertTrue($this->access->canParticipate($group, $this->context([$memberId]))->allowed);
    }

    public function testAModeratorOfTheGroupStillPostsInAModeratorsOnlyGroup(): void
    {
        $groupId = $this->sectionGroup();
        $moderator = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'M21', $this->louveteauxId, $this->currentYearId);
        // Granted to the account context() identifies as — the flag names
        // a login, never a member.
        $this->memberRepo->add($groupId, $moderator, true, null, 1);
        $this->groupRepo->setPostingPolicy($groupId, DiscussionGroup::POSTING_MODERATORS);

        $this->assertTrue($this->access->canPost($this->groupRepo->findById($groupId), $this->context([$moderator]))->allowed);
    }

    /**
     * Staff d'U needs no grant anywhere: a site admin is an implicit
     * moderator of every group, so the policy never locks the unit's own
     * chiefs out of a group they have to be able to write in.
     */
    public function testStaffDUniteAlwaysPublishesInAModeratorsOnlyGroup(): void
    {
        $groupId = $this->sectionGroup();
        $chief = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'M22', $this->louveteauxId, $this->currentYearId);
        $this->groupRepo->setPostingPolicy($groupId, DiscussionGroup::POSTING_MODERATORS);

        $this->assertTrue(
            $this->access->canPost($this->groupRepo->findById($groupId), $this->context([$chief], 'admin'))->allowed
        );
    }

    /**
     * The policy is the LAST thing checked, so an archived group still
     * says "archivé" rather than blaming a restriction that is not the
     * reason this member cannot write.
     */
    public function testAnArchivedModeratorsOnlyGroupStillExplainsItselfAsArchived(): void
    {
        $groupId = $this->sectionGroup();
        $memberId = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'M23', $this->louveteauxId, $this->currentYearId);
        $this->groupRepo->setPostingPolicy($groupId, DiscussionGroup::POSTING_MODERATORS);
        $this->groupRepo->setArchived($groupId, '2026-02-01 10:00:00');

        $permission = $this->access->canPost($this->groupRepo->findById($groupId), $this->context([$memberId]));

        $this->assertSame(PostPermission::REASON_ARCHIVED, $permission->reason);
    }

    public function testAGroupPublishesToEveryMemberByDefault(): void
    {
        $groupId = $this->sectionGroup();

        $this->assertSame(DiscussionGroup::POSTING_MEMBERS, $this->groupRepo->findById($groupId)->postingPolicy);
    }

    public function testAnInventedPolicyIsStoredAsTheOpenDefault(): void
    {
        $groupId = $this->sectionGroup();

        $this->groupRepo->setPostingPolicy($groupId, 'personne');

        $this->assertSame(DiscussionGroup::POSTING_MEMBERS, $this->groupRepo->findById($groupId)->postingPolicy);
    }

    // --- posting identity ----------------------------------------------

    public function testMemberIdsAllowedToPostAsExcludesALinkedMemberWhoIsNotInTheGroup(): void
    {
        $groupId = $this->sectionGroup();
        $inGroup = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'CHILD1', $this->louveteauxId, $this->currentYearId);
        $otherSection = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'CHILD2', $this->eclaireursId, $this->currentYearId);

        $allowed = $this->access->memberIdsAllowedToPostAs(
            $this->groupRepo->findById($groupId),
            $this->context([$inGroup, $otherSection])
        );

        $this->assertSame([$inGroup], $allowed);
    }

    public function testAuthorMemberIsTheLinkedMemberThatBelongsToTheGroup(): void
    {
        $groupId = $this->sectionGroup();
        $otherSection = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'CHILD2', $this->eclaireursId, $this->currentYearId);
        $inGroup = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'CHILD1', $this->louveteauxId, $this->currentYearId);

        // Deliberately not first in the account's own order: the member
        // of THIS group is what signs, never simply the first link.
        $this->assertSame(
            $inGroup,
            $this->access->authorMemberIdFor(
                $this->groupRepo->findById($groupId),
                $this->context([$otherSection, $inGroup])
            )
        );
    }

    /**
     * The bug this fallback exists for: Staff d'U reads and moderates
     * every group (canRead()'s admin bypass), so the composer was shown
     * — and then every message was refused with "Aucun membre de ce
     * groupe n'est associé à votre compte." because their own children
     * are in another section.
     */
    public function testASiteAdminSignsWithTheirOwnMemberInAGroupThatDoesNotHoldIt(): void
    {
        $groupId = $this->sectionGroup();
        $ownMember = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'ADMINCHILD', $this->eclaireursId, $this->currentYearId);

        $this->assertSame(
            $ownMember,
            $this->access->authorMemberIdFor(
                $this->groupRepo->findById($groupId),
                $this->context([$ownMember], 'admin')
            )
        );
    }

    public function testASiteAdminMayPostInAGroupNoneOfTheirMembersBelongsTo(): void
    {
        $groupId = $this->sectionGroup();
        $ownMember = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'ADMINCHILD', $this->eclaireursId, $this->currentYearId);

        $this->assertTrue(
            $this->access->canPost($this->groupRepo->findById($groupId), $this->context([$ownMember], 'admin'))->allowed
        );
    }

    /**
     * The composer must say this rather than be offered and then refuse
     * the post: a post is recorded against a member, so an account linked
     * to none cannot start a conversation.
     */
    public function testAnAccountWithNoMemberAtAllIsRefusedBeforeTheComposerIsOffered(): void
    {
        $groupId = $this->sectionGroup();

        $permission = $this->access->canPost($this->groupRepo->findById($groupId), $this->context([], 'admin'));

        $this->assertFalse($permission->allowed);
        $this->assertSame(PostPermission::REASON_NO_MEMBER_IDENTITY, $permission->reason);
        $this->assertNull($this->access->authorMemberIdFor($this->groupRepo->findById($groupId), $this->context([], 'admin')));
    }

    /**
     * …but it may still ANSWER, and that distinction is the whole reason
     * the refusal hangs off canPost() rather than canParticipate().
     *
     * canParticipate() also gates answering a poll, and an ACCOUNT-scoped
     * ballot needs no member at all: Service\PollService::voterFor()
     * records it under `a:{userAccountId}` with a null member_id. Putting
     * the refusal on the shared permission took away a vote the schema
     * was perfectly happy to record.
     */
    public function testAnAccountWithNoMemberMayStillAnswerAnAccountScopedPoll(): void
    {
        $groupId = $this->sectionGroup();

        $permission = $this->access->canParticipate($this->groupRepo->findById($groupId), $this->context([], 'admin'));

        $this->assertTrue($permission->allowed, 'canParticipate() is what gates voting, and a ballot needs no member');
    }

    /**
     * The reaction picker lights from the one member a reaction is
     * written for, never from every child the account is linked to
     * (issue #1896): the state a button sends is weighed against that
     * member's row alone.
     */
    public function testTheReactingMemberIsTheOneMemberAReactionIsWrittenFor(): void
    {
        $groupId = $this->sectionGroup();
        $first = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'CHILD1', $this->louveteauxId, $this->currentYearId);
        $second = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'CHILD3', $this->louveteauxId, $this->currentYearId);
        $group = $this->groupRepo->findById($groupId);
        $context = $this->context([$first, $second]);

        $this->assertSame([$this->access->authorMemberIdFor($group, $context)], $this->access->reactingMemberIdsFor($group, $context));
        $this->assertCount(1, $this->access->reactingMemberIdsFor($group, $context));
    }

    /**
     * Nothing to react as, so nothing to click either: the picker keeps
     * showing whatever the account's members hold.
     */
    public function testAnAccountThatCannotReactKeepsEveryLinkedMemberForThePicker(): void
    {
        $groupId = $this->sectionGroup();
        $otherSection = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'CHILD2', $this->eclaireursId, $this->currentYearId);

        $this->assertSame(
            [$otherSection],
            $this->access->reactingMemberIdsFor($this->groupRepo->findById($groupId), $this->context([$otherSection]))
        );
    }

    public function testAnOrdinaryMemberOfAnotherSectionGetsNoAdminFallback(): void
    {
        $groupId = $this->sectionGroup();
        $otherSection = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'CHILD2', $this->eclaireursId, $this->currentYearId);

        // Not a reader of the group in the first place, so nothing to
        // sign with either — the fallback is the admin bypass's twin and
        // never widens to anybody else.
        $this->assertNull(
            $this->access->authorMemberIdFor(
                $this->groupRepo->findById($groupId),
                $this->context([$otherSection])
            )
        );
    }

    // --- answering a member-scoped poll ---------------------------------

    /**
     * An invitation group draws no section boundary of its own — a camp
     * staff, a project, the whole unit — so neither does its poll. A
     * parent of several is offered every member they reach, including the
     * ones this group does not hold: offering some of them would produce
     * a count that is quietly short.
     */
    public function testAnInvitationGroupOffersEveryLinkedMemberNotOnlyItsOwn(): void
    {
        $groupId = $this->invitationGroup();
        $invited = GroupsTestHelper::createMember($this->pdo, 'CHILD1');
        $this->memberRepo->add($groupId, $invited);
        $outside = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'CHILD2', $this->eclaireursId, $this->currentYearId);
        $noSectionAtAll = GroupsTestHelper::createMember($this->pdo, 'CHILD3');

        $allowed = $this->access->memberIdsAllowedToVoteAs(
            $this->groupRepo->findById($groupId),
            $this->context([$outside, $invited, $noSectionAtAll])
        );

        $this->assertSame([$invited, $outside, $noSectionAtAll], $allowed);
    }

    /**
     * A section group is ONE section's conversation, so its poll is that
     * section's question: "qui vient au week-end ?" asked in Louveteaux
     * is not asking about an éclaireur, and an answer given for one is a
     * head in a count that cannot use it.
     */
    public function testASectionGroupOffersOnlyTheMembersItHolds(): void
    {
        $groupId = $this->sectionGroup();
        $inSection = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'CHILD1', $this->louveteauxId, $this->currentYearId);
        $otherSection = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'CHILD2', $this->eclaireursId, $this->currentYearId);
        $noSectionAtAll = GroupsTestHelper::createMember($this->pdo, 'CHILD3');

        $allowed = $this->access->memberIdsAllowedToVoteAs(
            $this->groupRepo->findById($groupId),
            $this->context([$otherSection, $inSection, $noSectionAtAll])
        );

        $this->assertSame([$inSection], $allowed);
    }

    /**
     * A member invited into a section group by hand belongs to it as
     * surely as one the section derives — the rule is the group's reach,
     * never the section's roster read directly.
     */
    public function testASectionGroupStillOffersSomebodyInvitedIntoItByHand(): void
    {
        $groupId = $this->sectionGroup();
        $derived = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'CHILD1', $this->louveteauxId, $this->currentYearId);
        $invited = GroupsTestHelper::createMember($this->pdo, 'CHILD2');
        $this->memberRepo->add($groupId, $invited);

        $allowed = $this->access->memberIdsAllowedToVoteAs(
            $this->groupRepo->findById($groupId),
            $this->context([$derived, $invited])
        );

        $this->assertSame([$derived, $invited], $allowed);
    }

    /**
     * The group's own members come first whatever order the account
     * carries them in: the first option is the picker's default, which is
     * what a no-JavaScript submit sends and what Service\PollService
     * falls back to when the form names nobody.
     */
    public function testMemberIdsAllowedToVoteAsPutsTheGroupsOwnMembersFirst(): void
    {
        $groupId = $this->invitationGroup();
        $outside = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'CHILD1', $this->eclaireursId, $this->currentYearId);
        $invited = GroupsTestHelper::createMember($this->pdo, 'CHILD2');
        $this->memberRepo->add($groupId, $invited);

        $allowed = $this->access->memberIdsAllowedToVoteAs(
            $this->groupRepo->findById($groupId),
            $this->context([$outside, $invited])
        );

        $this->assertSame([$invited, $outside], $allowed);
    }

    /**
     * The household the defect was reported from, kept as its own case
     * because a rule is easiest to trust against the family that found
     * it: one account reaching four active members — two animés in one
     * section, one in another, and the parent's own Staff d'U membership.
     *
     * Asked by the unit, in a group that belongs to no section, all four
     * answer. The same family in that section's own group answers for the
     * two who are in it, which is the other half of the rule and the case
     * below.
     */
    public function testAParentOfFourIsOfferedFourAnswersWhenTheUnitAsks(): void
    {
        $groupId = $this->invitationGroup();
        $staffId = GroupsTestHelper::createSection($this->pdo, 'STAFF', "Staff d'U");
        $firstInSection = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'SV025E1-A', $this->eclaireursId, $this->currentYearId);
        $secondInSection = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'SV025E1-B', $this->eclaireursId, $this->currentYearId);
        $otherSection = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'SV025L1', $this->louveteauxId, $this->currentYearId);
        $theParent = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'STAFF-PARENT', $staffId, $this->currentYearId);
        $this->memberRepo->add($groupId, $theParent);

        $allowed = $this->access->memberIdsAllowedToVoteAs(
            $this->groupRepo->findById($groupId),
            $this->context([$firstInSection, $otherSection, $secondInSection, $theParent])
        );

        $this->assertSame([$theParent, $firstInSection, $otherSection, $secondInSection], $allowed);
    }

    public function testTheSameParentAnswersOnlyForThatSectionInItsOwnGroup(): void
    {
        $groupId = $this->sectionGroup();
        $inSection = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'SV025L1-A', $this->louveteauxId, $this->currentYearId);
        $otherSection = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'SV025E1', $this->eclaireursId, $this->currentYearId);

        $allowed = $this->access->memberIdsAllowedToVoteAs(
            $this->groupRepo->findById($groupId),
            $this->context([$inSection, $otherSection])
        );

        $this->assertSame([$inSection], $allowed);
    }

    /**
     * The picker has to be able to say which side each option is on, so
     * the two are resolved together rather than by asking the same
     * membership question twice from the Controller.
     */
    public function testMemberIdsAllowedToVoteAsBySideKeepsTheTwoSidesApart(): void
    {
        $groupId = $this->invitationGroup();
        $invited = GroupsTestHelper::createMember($this->pdo, 'CHILD1');
        $this->memberRepo->add($groupId, $invited);
        $outside = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'CHILD2', $this->eclaireursId, $this->currentYearId);

        $sides = $this->access->memberIdsAllowedToVoteAsBySide(
            $this->groupRepo->findById($groupId),
            $this->context([$outside, $invited])
        );

        $this->assertSame(['in_group' => [$invited], 'elsewhere' => [$outside]], $sides);
    }

    /**
     * A section group has no second side at all — which is also what
     * stops its picker drawing a heading over a list with nothing to
     * distinguish in it (partials/poll.html.twig).
     */
    public function testASectionGroupHasNoSecondSide(): void
    {
        $groupId = $this->sectionGroup();
        $inSection = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'CHILD1', $this->louveteauxId, $this->currentYearId);
        $otherSection = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'CHILD2', $this->eclaireursId, $this->currentYearId);

        $sides = $this->access->memberIdsAllowedToVoteAsBySide(
            $this->groupRepo->findById($groupId),
            $this->context([$inSection, $otherSection])
        );

        $this->assertSame(['in_group' => [$inSection], 'elsewhere' => []], $sides);
    }

    /**
     * And neither does an invitation group whose members are all inside
     * it: the empty side is what tells the picker there is nothing to
     * distinguish.
     */
    public function testAnInvitationGroupHasNoSecondSideWhenEverybodyIsInside(): void
    {
        $groupId = $this->invitationGroup();
        $first = GroupsTestHelper::createMember($this->pdo, 'CHILD1');
        $second = GroupsTestHelper::createMember($this->pdo, 'CHILD2');
        $this->memberRepo->add($groupId, $first);
        $this->memberRepo->add($groupId, $second);

        $sides = $this->access->memberIdsAllowedToVoteAsBySide(
            $this->groupRepo->findById($groupId),
            $this->context([$first, $second])
        );

        $this->assertSame(['in_group' => [$first, $second], 'elsewhere' => []], $sides);
    }

    /**
     * An account with a single member has nothing to pick between, and no
     * poll offers it a choice — the same list, one entry long.
     */
    public function testMemberIdsAllowedToVoteAsWithOneLinkedMemberIsThatMember(): void
    {
        $groupId = $this->sectionGroup();
        $only = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'CHILD1', $this->louveteauxId, $this->currentYearId);

        $allowed = $this->access->memberIdsAllowedToVoteAs(
            $this->groupRepo->findById($groupId),
            $this->context([$only])
        );

        $this->assertSame([$only], $allowed);
    }

    /**
     * A group belonging to no section, with the account this fixture's
     * context() identifies as its first moderator.
     */
    private function invitationGroup(): int
    {
        return $this->groupService->createInvitationGroup(
            'Camp d\'unité',
            $this->currentYearId,
            GroupsTestHelper::createMember($this->pdo, 'INVITE-CREATOR'),
            1
        );
    }

    // --- canReachPost / canReachReply (issue #1119) ---------------------

    /**
     * The one rule every post-scoped path asks: the feed, the vote, the
     * replies, the reactions, the reports, the deep link and the group's
     * images all answer from it.
     */
    public function testAHiddenPostIsReachableByAModeratorOnly(): void
    {
        [$group, $member, $post] = $this->groupWithPost();
        $memberContext = $this->memberContext($member);

        $this->assertTrue($this->access->canReachPost($group, $this->reload($post), $memberContext));

        (new PostRepository($this->pdo))->setHiddenAt($post, '2026-02-01 00:00:00');
        $hidden = $this->reload($post);

        $this->assertFalse($this->access->canReachPost($group, $hidden, $memberContext));
        $this->assertTrue($this->access->canReachPost($group, $hidden, $this->moderatorContext($group)));
        $this->assertTrue($this->access->canReachPost($group, $hidden, $this->context([], 'admin', true, null, 99)));
    }

    public function testAPostOfAnotherGroupIsNeverReachable(): void
    {
        [$group, $member] = $this->groupWithPost();
        $other = GroupsTestHelper::createPostAt($this->pdo, $group->id + 1000, 'ailleurs', '2026-01-01 10:00:00');

        $admin = $this->context([$member], 'admin');

        $this->assertFalse($this->access->canReachPost($group, $this->reload($other), $admin));
    }

    public function testAReplyGoesWithItsPost(): void
    {
        [$group, $member, $post] = $this->groupWithPost();
        $reply = $this->replyTo($post);
        $memberContext = $this->memberContext($member);

        $this->assertTrue($this->access->canReachReply($group, $this->reload($post), $reply, $memberContext));

        (new PostRepository($this->pdo))->setHiddenAt($post, '2026-02-01 00:00:00');
        $hidden = $this->reload($post);

        $this->assertFalse($this->access->canReachReply($group, $hidden, $reply, $memberContext));
        $this->assertTrue($this->access->canReachReply($group, $hidden, $reply, $this->moderatorContext($group)));
    }

    public function testAHiddenReplyIsReachableByAModeratorOnly(): void
    {
        [$group, $member, $post] = $this->groupWithPost();
        $replyId = $this->replyTo($post)->id;
        $replies = new ReplyRepository($this->pdo);
        $replies->setHiddenAt($replyId, '2026-02-01 00:00:00');
        $reply = $replies->findById($replyId);
        $this->assertNotNull($reply);

        $visiblePost = $this->reload($post);

        $this->assertFalse($this->access->canReachReply($group, $visiblePost, $reply, $this->memberContext($member)));
        $this->assertTrue($this->access->canReachReply($group, $visiblePost, $reply, $this->moderatorContext($group)));
    }

    /** A reply id paired with a post it does not answer is nobody's here. */
    public function testAReplyOfAnotherPostIsNotReachableThroughThisOne(): void
    {
        [$group, , $post] = $this->groupWithPost();
        $otherPost = GroupsTestHelper::createPostAt($this->pdo, $group->id, 'autre', '2026-01-01 12:00:00');
        $reply = $this->replyTo($otherPost);

        $admin = $this->context([], 'admin');

        $this->assertFalse($this->access->canReachReply($group, $this->reload($post), $reply, $admin));
    }

    /** An ordinary member, signed in with a login that moderates nothing. */
    private function memberContext(int $member): GroupSessionContext
    {
        return $this->context([$member], 'identified', true, null, 2);
    }

    private function replyTo(int $postId): Reply
    {
        $reply = (new ReplyRepository($this->pdo))->findById(
            GroupsTestHelper::createReplyAt($this->pdo, $postId, 'réponse', '2026-01-01 11:00:00')
        );
        $this->assertNotNull($reply);

        return $reply;
    }

    /**
     * A section group whose moderator is account 1 (context()'s default),
     * a derived member, and one visible post.
     *
     * @return array{0: DiscussionGroup, 1: int, 2: int}
     */
    private function groupWithPost(): array
    {
        $groupId = $this->sectionGroup();
        $member = GroupsTestHelper::createMemberWithPeriod($this->pdo, 'M1', $this->louveteauxId, $this->currentYearId);
        $post = GroupsTestHelper::createPostAt($this->pdo, $groupId, 'message', '2026-01-01 10:00:00');
        $group = $this->groupRepo->findById($groupId);
        $this->assertNotNull($group);

        return [$group, $member, $post];
    }

    /** The group's creator, signed in with the login the flag was granted to. */
    private function moderatorContext(DiscussionGroup $group): GroupSessionContext
    {
        $stmt = $this->pdo->prepare(
            'SELECT member_id FROM discussion_group_members WHERE group_id = ? AND is_moderator = 1'
        );
        $stmt->execute([$group->id]);

        return $this->context([(int) $stmt->fetchColumn()]);
    }

    private function reload(int $postId): Post
    {
        $post = (new PostRepository($this->pdo))->findById($postId);
        $this->assertNotNull($post);

        return $post;
    }
}
