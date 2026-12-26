<?php

declare(strict_types=1);

namespace Tests\Modules\Groups\Repository;

use Modules\Groups\Repository\GroupMemberRepository;
use Modules\Groups\Repository\GroupRepository;
use Modules\Groups\Repository\GroupSectionRepository;
use Modules\Groups\Service\GroupService;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * Issue #1685, on the production engine: a section has ONE group per
 * scout year, though the schema carries no unique index for it (the
 * maintainer chose not to touch existing installs). The daily task, a page
 * load and a chief's manual creation all go through
 * GroupRepository::createSectionGroupOnce(), and a second connection
 * arriving while the first is still writing the group stands down instead
 * of reading "absent" and writing another — shown here by running the
 * second connection from inside the first one's writes.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class SectionGroupCreateOnceOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private const SECTION = 41;
    private const OTHER_SECTION = 42;
    private const YEAR = 7;

    public function testASecondConnectionCreatesNothingWhileTheFirstIsWritingTheGroup(): void
    {
        [$pdo, $other] = $this->twoConnections();
        $repository = new GroupRepository($pdo);
        $secondAttempt = 'not run';

        $groupId = $repository->createSectionGroupOnce(
            self::SECTION,
            self::YEAR,
            function () use ($pdo, $other, &$secondAttempt): int {
                $groupId = $this->writeGroup($pdo, self::SECTION, null);
                $secondAttempt = (new GroupRepository($other))->createSectionGroupOnce(
                    self::SECTION,
                    self::YEAR,
                    fn (): int => $this->writeGroup($other, self::SECTION, null)
                );

                return $groupId;
            }
        );

        $this->assertNotNull($groupId);
        $this->assertNull($secondAttempt, 'the second connection must stand down, not write a second group');
        $this->assertSame(1, $this->countGroups($pdo, self::SECTION));
        $this->assertSame(1, $this->countLinks($pdo, self::SECTION));
    }

    /**
     * The chief arriving second — the manual path — is neither given a
     * second group nor made moderator of the one being created.
     */
    public function testAChiefCreatingTheSameGroupMeanwhileIsGrantedNothing(): void
    {
        [$pdo, $other] = $this->twoConnections();
        $manual = 'not run';

        (new GroupRepository($pdo))->createSectionGroupOnce(
            self::SECTION,
            self::YEAR,
            function () use ($pdo, $other, &$manual): int {
                $groupId = $this->writeGroup($pdo, self::SECTION, null);
                $manual = (new GroupService(
                    new GroupRepository($other),
                    new GroupSectionRepository($other),
                    new GroupMemberRepository($other),
                    $this->createStub(\Core\Journal\JournalService::class)
                ))->createSectionGroup('Louveteaux', self::SECTION, self::YEAR, 99, 5);

                return $groupId;
            }
        );

        $this->assertNull($manual);
        $this->assertSame(1, $this->countGroups($pdo, self::SECTION));
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM discussion_group_members')->fetchColumn());

        // Once the first has committed, a later attempt finds the group.
        $this->assertNull((new GroupService(
            new GroupRepository($other),
            new GroupSectionRepository($other),
            new GroupMemberRepository($other),
            $this->createStub(\Core\Journal\JournalService::class)
        ))->createSectionGroup('Louveteaux', self::SECTION, self::YEAR, 99, 5));
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM discussion_group_members')->fetchColumn());
    }

    /** The lock is per section and year: another section's group is not held up. */
    public function testAnotherSectionIsNotHeldUp(): void
    {
        [$pdo, $other] = $this->twoConnections();
        $otherSection = null;

        (new GroupRepository($pdo))->createSectionGroupOnce(
            self::SECTION,
            self::YEAR,
            function () use ($pdo, $other, &$otherSection): int {
                $otherSection = (new GroupRepository($other))->createSectionGroupOnce(
                    self::OTHER_SECTION,
                    self::YEAR,
                    fn (): int => $this->writeGroup($other, self::OTHER_SECTION, null)
                );

                return $this->writeGroup($pdo, self::SECTION, null);
            }
        );

        $this->assertNotNull($otherSection);
        $this->assertSame(1, $this->countGroups($pdo, self::SECTION));
        $this->assertSame(1, $this->countGroups($pdo, self::OTHER_SECTION));
    }

    /**
     * A failure between the group and its section link leaves neither —
     * the next run creates the pair whole, rather than finding a group with
     * no section behind it and skipping it for good.
     */
    public function testAFailureHalfwayLeavesNoGroupBehind(): void
    {
        [$pdo, $other] = $this->twoConnections();
        $repository = new GroupRepository($pdo);

        try {
            $repository->createSectionGroupOnce(self::SECTION, self::YEAR, function () use ($repository): int {
                $repository->create('Louveteaux', self::YEAR, self::SECTION, null);
                throw new \RuntimeException('link failed');
            });
            $this->fail('the failure must reach the caller');
        } catch (\RuntimeException $e) {
            $this->assertSame('link failed', $e->getMessage());
        }

        $this->assertSame(0, $this->countGroups($pdo, self::SECTION));
        // From the OTHER connection: GET_LOCK() is re-entrant within one
        // session, so a retry on $pdo would succeed even if the lock had
        // never been released.
        $this->assertNotNull(
            (new GroupRepository($other))->createSectionGroupOnce(
                self::SECTION,
                self::YEAR,
                fn (): int => $this->writeGroup($other, self::SECTION, null)
            ),
            'the lock was released: another connection gets through'
        );
    }

    /**
     * @return array{0: \PDO, 1: \PDO}
     */
    private function twoConnections(): array
    {
        $pdo = $this->productionEngine();
        $other = self::productionEngineConnection(self::$productionEngineDatabase)->getPdo();
        // The sections, the year and the members the rows point to are not
        // under test; their keys are not checked on either connection.
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $other->exec('SET FOREIGN_KEY_CHECKS = 0');

        return [$pdo, $other];
    }

    private function writeGroup(\PDO $pdo, int $sectionId, ?int $creator): int
    {
        $groupId = (new GroupRepository($pdo))->create('Louveteaux', self::YEAR, $sectionId, $creator);
        (new GroupSectionRepository($pdo))->add($groupId, $sectionId);

        return $groupId;
    }

    private function countGroups(\PDO $pdo, int $sectionId): int
    {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM discussion_groups WHERE section_id = ? AND scout_year_id = ?');
        $stmt->execute([$sectionId, self::YEAR]);

        return (int) $stmt->fetchColumn();
    }

    private function countLinks(\PDO $pdo, int $sectionId): int
    {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM discussion_group_sections WHERE section_id = ?');
        $stmt->execute([$sectionId]);

        return (int) $stmt->fetchColumn();
    }
}
