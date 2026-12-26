<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Groups\Repository;

use Modules\Groups\Repository\GroupMemberRepository;
use Modules\Groups\Repository\GroupRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * The journal line of a moderation grant is written while the member's row
 * is locked (issue #2100), so no removal and new grant can overtake it. A
 * lock the engine decides: checked on the engine production runs.
 */
#[Group('database')]
final class ModeratorGrantLockOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    public function testTheRowCannotBeRemovedWhileTheGrantIsBeingWrittenDown(): void
    {
        $pdo = $this->productionEngine();
        $this->assertSame('mysql', $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME), 'the premise: the real engine');
        $other = self::productionEngineConnection(self::$productionEngineDatabase)->getPdo();
        // The member the rows point to is not under test.
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $other->exec('SET FOREIGN_KEY_CHECKS = 0');
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $groupId = (new GroupRepository($pdo))->create('Louveteaux', null, null, 1);
        $members = new GroupMemberRepository($pdo);
        $members->add($groupId, 42);
        $refused = null;

        $members->setModerator($groupId, 42, true, 1, 7, function () use ($other, $groupId, &$refused): void {
            try {
                $other->prepare('DELETE FROM discussion_group_members WHERE group_id = ? AND member_id = 42')
                    ->execute([$groupId]);
            } catch (\PDOException $e) {
                $refused = $e->errorInfo[1] ?? null;
            }
        });

        $this->assertSame(1205, $refused, 'the removal waits for the grant instead of slipping in');
        $this->assertSame(7, $members->find($groupId, 42)?->moderatorUserAccountId);
    }
}
