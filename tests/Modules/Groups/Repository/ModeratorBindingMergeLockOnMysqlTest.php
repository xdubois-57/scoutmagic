<?php

declare(strict_types=1);

namespace Tests\Modules\Groups\Repository;

use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Member\Duplicate\MergeRowRepository;
use Modules\Groups\Repository\GroupMemberRepository;
use Modules\Groups\Repository\PollRepository;
use Modules\Groups\Service\GroupMergeListener;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * Issue #1462, on the production engine: carryModeratorBinding() reads the
 * two memberships FOR UPDATE inside the merge's transaction, so a
 * revocation of the absorbed identity's grant cannot commit between the
 * read and the copy — it waits for the merge. Shown with a second
 * connection whose revocation has to wait.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class ModeratorBindingMergeLockOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    public function testARevocationWaitsForTheMergeThatReadTheGrant(): void
    {
        $pdo = $this->productionEngine();
        $pdo->exec("INSERT INTO members (id, desk_id) VALUES (10, 'ML-KEPT'), (20, 'ML-MERGED'), (30, 'ML-OTHER')");
        // The locks are what is under test; the group and the accounts the
        // memberships hang from are not, so the keys those would need are
        // not checked on this connection.
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $pdo->exec(
            'INSERT INTO discussion_group_members (group_id, member_id, is_moderator, moderator_user_account_id)
             VALUES (1, 10, 1, NULL), (1, 20, 1, 7), (1, 30, 1, 8)'
        );

        $other = self::productionEngineConnection(self::$productionEngineDatabase)->getPdo();
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');

        $pdo->beginTransaction();
        try {
            $this->assertSame(1, (new GroupMemberRepository($pdo))->carryModeratorBinding(10, 20));

            try {
                (new GroupMemberRepository($other))->demoteUnlessLastModerator(1, 20);
                $this->fail('the grant the merge read was revoked while the merge still held it');
            } catch (\PDOException $e) {
                $this->assertSame('HY000', $e->getCode());
                $this->assertStringContainsString('1205', $e->getMessage(), 'a lock wait, nothing else');
            }
        } finally {
            $pdo->rollBack();
        }
    }

    /**
     * The end of the race, on this engine: the merge commits on one
     * connection, and the revocation aimed at the absorbed identity runs
     * on another. A revocation that WAITED on the merge's locks reads the
     * same thing — a locking read returns the latest committed version —
     * so this is the outcome either way: the right is gone.
     */
    public function testARevocationAfterTheMergeCommitsTakesTheRightAway(): void
    {
        $pdo = $this->productionEngine();
        $pdo->exec("INSERT INTO members (id, desk_id) VALUES (10, 'MR-KEPT'), (20, 'MR-MERGED'), (30, 'MR-OTHER')");
        // The group and the accounts are not under test; their keys are
        // not checked on this connection.
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $pdo->exec(
            'INSERT INTO discussion_group_members (group_id, member_id, is_moderator, moderator_user_account_id)
             VALUES (1, 10, 1, NULL), (1, 20, 1, 7), (1, 30, 1, 8)'
        );

        $pdo->beginTransaction();
        (new GroupMergeListener(
            new MergeRowRepository($pdo),
            new PollRepository($pdo),
            new GroupMemberRepository($pdo),
            new JournalService(new JournalRepository($pdo))
        ))->onMembersMerged(10, 20);
        $pdo->exec('UPDATE members SET merged_into_member_id = 10 WHERE id = 20');
        $pdo->commit();

        $other = self::productionEngineConnection(self::$productionEngineDatabase)->getPdo();
        $this->assertTrue((new GroupMemberRepository($other))->demoteUnlessLastModerator(1, 20));

        $this->assertSame(
            [0, null],
            $pdo->query(
                'SELECT is_moderator, moderator_user_account_id FROM discussion_group_members
                 WHERE group_id = 1 AND member_id = 10'
            )->fetch(\PDO::FETCH_NUM)
        );
    }

    /** The grant a merge cannot keep is found on this engine too, under the merge's lock. */
    public function testTheGrantAMergeCannotKeepIsFoundUnderTheLock(): void
    {
        $pdo = $this->productionEngine();
        $pdo->exec("INSERT INTO members (id, desk_id) VALUES (10, 'MD-KEPT'), (20, 'MD-MERGED')");
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $pdo->exec(
            'INSERT INTO discussion_group_members (group_id, member_id, is_moderator, moderator_user_account_id)
             VALUES (1, 10, 1, 5), (1, 20, 1, 7), (2, 10, 1, 5), (2, 20, 1, 5)'
        );

        $pdo->beginTransaction();
        try {
            $this->assertSame(
                [['group_id' => 1, 'account_id' => 7]],
                (new GroupMemberRepository($pdo))->moderatorBindingsDroppedByMerge(10, 20),
                'group 2 has the same account on both rows: nothing is lost there'
            );
        } finally {
            $pdo->rollBack();
        }
    }
}
