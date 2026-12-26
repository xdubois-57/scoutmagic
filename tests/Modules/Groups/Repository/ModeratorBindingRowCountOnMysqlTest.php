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
 * `bindModeratorAccount()` decides on rowCount() after a guarded UPDATE
 * (issue #2100: only a binding that happened is journaled), which counts
 * changed rows on MySQL — so it is checked on the engine production runs.
 */
#[Group('database')]
final class ModeratorBindingRowCountOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    public function testOnlyTheCallThatBindsTheRowSaysSo(): void
    {
        $pdo = $this->productionEngine();
        $this->assertSame('mysql', $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME), 'the premise: the real engine');
        // The member the rows point to is not under test.
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $groupId = (new GroupRepository($pdo))->create('Louveteaux', null, null, 1);
        $members = new GroupMemberRepository($pdo);
        $members->add($groupId, 42, true);
        // The premise: a row matched but not changed counts for nothing here.
        $untouched = $pdo->prepare('UPDATE discussion_group_members SET is_moderator = 1 WHERE group_id = ?');
        $untouched->execute([$groupId]);
        $this->assertSame(0, $untouched->rowCount());

        $this->assertTrue($members->bindModeratorAccount($groupId, 42, 7));
        $this->assertFalse($members->bindModeratorAccount($groupId, 42, 7));
        $this->assertSame(7, $members->find($groupId, 42)?->moderatorUserAccountId);
    }
}
