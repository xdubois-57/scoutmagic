<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Groups\Repository;

use Modules\Groups\Repository\GroupRepository;
use Modules\Groups\Repository\PostRepository;
use Modules\Groups\Repository\RateLimitRepository;
use Modules\Groups\Repository\ReplyRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Groups\GroupsTestHelper;
use Tests\UsesProductionEngine;

/**
 * The request token of a post or a reply (issue #1896) on the engine
 * production runs, on the migrated schema: the whole guarantee rests on a
 * UNIQUE index over a nullable text column — answering the driver's
 * '23000' on a second copy, holding any number of rows with no token —
 * and on a two-statement "give back the latest slot", which is the kind of
 * thing AGENTS.md § Database sends to the real engine rather than trusting
 * the hand-written SQLite tables with.
 */
#[Group('database')]
final class RequestTokenOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private const TOKEN = '0f8e3c4a-1b2d-4e5f-8a9b-0c1d2e3f4a5b';

    private \PDO $pdo;
    private int $group;
    private int $member;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->member = $this->member('A1');
        $this->group = (new GroupRepository($this->pdo))->create('Louveteaux', null, null, $this->member);
    }

    public function testASecondPostClaimingATokenIsRefusedByTheEngine(): void
    {
        $this->assertSame('mysql', $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME), 'the premise: the real engine');
        $account = $this->account('chef@example.org');
        $posts = new PostRepository($this->pdo);
        $first = $posts->create($this->group, $account, $this->member, 'Bonjour', '2026-01-01 10:00:00');
        $second = $posts->create($this->group, $account, $this->member, 'Bonjour', '2026-01-01 10:00:01');
        $posts->claimRequestToken($first, self::TOKEN);

        try {
            $posts->claimRequestToken($second, self::TOKEN);
            $this->fail('A second post took the same token.');
        } catch (\PDOException $e) {
            $this->assertSame('23000', $e->getCode());
        }
        $this->assertSame($first, $posts->findByRequestToken($account, self::TOKEN)?->id);
    }

    public function testATokenIsPerLoginAndPostsWithoutOneNeverCollide(): void
    {
        $posts = new PostRepository($this->pdo);
        $one = $this->account('un@example.org');
        $two = $this->account('deux@example.org');

        $posts->claimRequestToken($posts->create($this->group, $one, $this->member, 'a', '2026-01-01 10:00:00'), self::TOKEN);
        $posts->claimRequestToken($posts->create($this->group, $two, $this->member, 'b', '2026-01-01 10:00:00'), self::TOKEN);
        $posts->create($this->group, $one, $this->member, 'c', '2026-01-01 10:00:00');
        $posts->create($this->group, $one, $this->member, 'd', '2026-01-01 10:00:00');

        $this->assertCount(4, $posts->findPage($this->group, 10));
    }

    public function testASecondReplyWithATokenIsRefusedAndRepliesWithoutOneNeverCollide(): void
    {
        $account = $this->account('chef@example.org');
        $post = (new PostRepository($this->pdo))->create($this->group, $account, $this->member, 'Bonjour', '2026-01-01 10:00:00');
        $replies = new ReplyRepository($this->pdo);
        $first = $replies->create($post, $account, $this->member, 'Oui', null, '2026-01-01 10:01:00', self::TOKEN);
        $replies->create($post, $account, $this->member, 'Sans jeton', null, '2026-01-01 10:02:00');
        $replies->create($post, $account, $this->member, 'Sans jeton', null, '2026-01-01 10:03:00');

        try {
            $replies->create($post, $account, $this->member, 'Oui', null, '2026-01-01 10:04:00', self::TOKEN);
            $this->fail('A second reply took the same token.');
        } catch (\PDOException $e) {
            $this->assertSame('23000', $e->getCode());
        }
        $this->assertSame($first, $replies->findByRequestToken($account, self::TOKEN)?->id);
        $this->assertSame(3, $replies->countForPost($post));
    }

    public function testGivingASlotBackRemovesOnlyTheLatestOfThatMemberAndAction(): void
    {
        $other = $this->member('B1');
        $limits = new RateLimitRepository($this->pdo);
        $limits->record($this->member, 'post');
        $limits->record($this->member, 'post');
        $limits->record($this->member, 'reply');
        $limits->record($other, 'post');

        $limits->deleteLatest($this->member, 'post');

        $this->assertSame(1, $limits->countSince($this->member, 'post', '2000-01-01 00:00:00'));
        $this->assertSame(1, $limits->countSince($this->member, 'reply', '2000-01-01 00:00:00'));
        $this->assertSame(1, $limits->countSince($other, 'post', '2000-01-01 00:00:00'));
    }

    private function account(string $email): int
    {
        $encryption = GroupsTestHelper::testEncryption();
        $this->pdo->prepare(
            'INSERT INTO user_accounts (email_encrypted, email_blind_index, first_name_encrypted, last_name_encrypted, is_super_admin)
             VALUES (?, ?, ?, ?, 0)'
        )->execute([
            $encryption->encrypt($email, 'user_accounts.email'),
            $encryption->blindIndex($email, 'email'),
            $encryption->encrypt('Ada', 'user_accounts.first_name'),
            $encryption->encrypt('Chef', 'user_accounts.last_name'),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function member(string $deskId): int
    {
        $this->pdo->prepare('INSERT INTO members (desk_id) VALUES (?)')->execute([$deskId]);

        return (int) $this->pdo->lastInsertId();
    }
}
