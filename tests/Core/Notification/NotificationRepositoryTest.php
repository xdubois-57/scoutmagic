<?php

declare(strict_types=1);

namespace Tests\Core\Notification;

use Core\Notification\NotificationRepository;
use Core\Security\EncryptionService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class NotificationRepositoryTest extends TestCase
{
    private \PDO $pdo;
    private NotificationRepository $repository;
    private int $userId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->repository = new NotificationRepository($this->pdo, $encryption);

        $stmt = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $stmt->execute(['enc', 'idx']);
        $this->userId = (int) $this->pdo->lastInsertId();
    }

    public function testCreateAndFindByUserAccountId(): void
    {
        $this->repository->create($this->userId, null, 'core.system', 'Titre', 'Corps', '/path');

        $records = $this->repository->findByUserAccountId($this->userId);

        $this->assertCount(1, $records);
        $this->assertSame('Titre', $records[0]->title);
        $this->assertSame('Corps', $records[0]->body);
        $this->assertSame('/path', $records[0]->url);
        $this->assertSame('core.system', $records[0]->typeId);
        $this->assertNull($records[0]->memberId);
        $this->assertFalse($records[0]->isRead());
    }

    public function testCreateStoresTheAboutMemberId(): void
    {
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('D1')");
        $memberId = (int) $this->pdo->lastInsertId();

        $this->repository->create($this->userId, $memberId, 'core.system', 'Titre', 'Corps', null);

        $records = $this->repository->findByUserAccountId($this->userId);
        $this->assertSame($memberId, $records[0]->memberId);
    }

    public function testTitleAndBodyAreStoredEncryptedNotInPlaintext(): void
    {
        $this->repository->create($this->userId, null, 'core.system', 'Secret Title', 'Secret Body', null);

        $stmt = $this->pdo->prepare('SELECT title, body FROM notifications WHERE user_account_id = ?');
        $stmt->execute([$this->userId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        $this->assertStringNotContainsString('Secret Title', (string) $row['title']);
        $this->assertStringNotContainsString('Secret Body', (string) $row['body']);
    }

    public function testCreateAllowsNullUrl(): void
    {
        $this->repository->create($this->userId, null, 'core.system', 'Titre', 'Corps', null);

        $records = $this->repository->findByUserAccountId($this->userId);
        $this->assertNull($records[0]->url);
    }

    public function testFindByUserAccountIdOrdersNewestFirst(): void
    {
        $this->repository->create($this->userId, null, 'core.system', 'First', 'Body', null);
        $this->repository->create($this->userId, null, 'core.system', 'Second', 'Body', null);

        $records = $this->repository->findByUserAccountId($this->userId);

        $this->assertSame('Second', $records[0]->title);
        $this->assertSame('First', $records[1]->title);
    }

    public function testFindByUserAccountIdRespectsLimit(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->repository->create($this->userId, null, 'core.system', "Notif {$i}", 'Body', null);
        }

        $records = $this->repository->findByUserAccountId($this->userId, 2);

        $this->assertCount(2, $records);
    }

    public function testFindByIdReturnsNullWhenMissing(): void
    {
        $this->assertNull($this->repository->findById(999999));
    }

    public function testMarkReadSetsReadAt(): void
    {
        $id = $this->repository->create($this->userId, null, 'core.system', 'Titre', 'Corps', null);

        $this->repository->markRead($id);

        $records = $this->repository->findByUserAccountId($this->userId);
        $this->assertTrue($records[0]->isRead());
        $this->assertNotNull($records[0]->readAt);
    }

    public function testMarkAllReadForUserOnlyTouchesThatUser(): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $stmt->execute(['enc2', 'idx2']);
        $otherUserId = (int) $this->pdo->lastInsertId();

        $this->repository->create($this->userId, null, 'core.system', 'Mine', 'Corps', null);
        $this->repository->create($otherUserId, null, 'core.system', 'Theirs', 'Corps', null);

        $this->repository->markAllReadForUser($this->userId);

        $this->assertTrue($this->repository->findByUserAccountId($this->userId)[0]->isRead());
        $this->assertFalse($this->repository->findByUserAccountId($otherUserId)[0]->isRead());
    }

    public function testCountUnread(): void
    {
        $id1 = $this->repository->create($this->userId, null, 'core.system', 'A', 'Corps', null);
        $this->repository->create($this->userId, null, 'core.system', 'B', 'Corps', null);
        $this->repository->markRead($id1);

        $this->assertSame(1, $this->repository->countUnread($this->userId));
    }

    public function testFindRecentUnreadReturnsNothingWhenNoneExist(): void
    {
        $this->assertSame([], $this->repository->findRecentUnread($this->userId));
    }

    public function testFindRecentUnreadSkipsAlreadyReadNotifications(): void
    {
        // The most recent notification overall is already read (the
        // member followed a direct link to it without visiting the
        // centre) — the nav indicator must still surface the older,
        // still-unread one, not the read newest one.
        $olderUnread = $this->repository->create($this->userId, null, 'core.system', 'Older unread', 'Corps', '/a');
        $newerRead = $this->repository->create($this->userId, null, 'core.system', 'Newer read', 'Corps', '/b');
        $this->repository->markRead($newerRead);

        $recent = $this->repository->findRecentUnread($this->userId);

        $this->assertCount(1, $recent);
        $this->assertSame($olderUnread, $recent[0]->id);
        $this->assertSame('Older unread', $recent[0]->title);
    }

    /**
     * The bug this replaced a single-row lookup for: the panel announced
     * "2 notifications non lues" and listed one, which reads as the other
     * having gone missing.
     */
    public function testFindRecentUnreadReturnsSeveralNewestFirst(): void
    {
        $first = $this->repository->create($this->userId, null, 'core.system', 'First', 'Corps', null);
        $second = $this->repository->create($this->userId, null, 'core.system', 'Second', 'Corps', null);

        $recent = $this->repository->findRecentUnread($this->userId);

        $this->assertSame([$second, $first], array_map(fn($n) => $n->id, $recent));
    }

    public function testFindRecentUnreadIsBoundedByItsLimit(): void
    {
        for ($i = 0; $i < 8; $i++) {
            $this->repository->create($this->userId, null, 'core.system', 'N' . $i, 'Corps', null);
        }

        $this->assertCount(5, $this->repository->findRecentUnread($this->userId, 5));
        // A nonsense limit is clamped rather than passed through to a
        // LIMIT clause it is interpolated into.
        $this->assertCount(1, $this->repository->findRecentUnread($this->userId, 0));
    }

    public function testFindRecentUnreadOnlyReturnsTheRequestedUsersNotifications(): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $stmt->execute(['enc3', 'idx3']);
        $otherUserId = (int) $this->pdo->lastInsertId();

        $this->repository->create($otherUserId, null, 'core.system', 'Theirs', 'Corps', null);

        $this->assertSame([], $this->repository->findRecentUnread($this->userId));
    }

    public function testDeleteReadOlderThanOnlyDeletesReadRowsPastTheCutoff(): void
    {
        $oldRead = $this->repository->create($this->userId, null, 'core.system', 'Old read', 'Corps', null);
        $recentRead = $this->repository->create($this->userId, null, 'core.system', 'Recent read', 'Corps', null);
        $oldUnread = $this->repository->create($this->userId, null, 'core.system', 'Old unread', 'Corps', null);

        $this->pdo->prepare('UPDATE notifications SET read_at = ?, created_at = ? WHERE id = ?')
            ->execute(['2020-01-01 00:00:00', '2020-01-01 00:00:00', $oldRead]);
        $this->repository->markRead($recentRead);
        $this->pdo->prepare('UPDATE notifications SET created_at = ? WHERE id = ?')
            ->execute(['2020-01-01 00:00:00', $oldUnread]);

        $deleted = $this->repository->deleteReadOlderThan(new \DateTimeImmutable('2021-01-01'));

        $this->assertSame(1, $deleted);
        $remainingIds = array_map(fn($r) => $r->id, $this->repository->findByUserAccountId($this->userId));
        $this->assertContains($recentRead, $remainingIds);
        $this->assertContains($oldUnread, $remainingIds);
        $this->assertNotContains($oldRead, $remainingIds);
    }

    /**
     * A row that only carries a push or an e-mail (issue #1579): readable
     * by id for the senders, absent from the bell, the list and the count,
     * written already read — and so purged like any read row.
     */
    public function testARowHiddenFromTheCentreIsReadableByIdButNeverListedOrCounted(): void
    {
        $shown = $this->repository->create($this->userId, null, 'core.system', 'Vue', 'Corps', null);
        $hidden = $this->repository->create($this->userId, null, 'core.operational_alert', 'Cachée', 'Corps', null, false);

        $record = $this->repository->findById($hidden);
        $this->assertNotNull($record);
        $this->assertFalse($record->shownInCentre);
        $this->assertTrue($record->isRead());
        $this->assertTrue($this->repository->findById($shown)?->shownInCentre);

        $this->assertSame([$shown], array_map(static fn($r) => $r->id, $this->repository->findByUserAccountId($this->userId)));
        $this->assertSame(1, $this->repository->countByUserAccountId($this->userId));
        $this->assertSame(1, $this->repository->countUnread($this->userId));
        $this->assertSame([$shown], array_map(static fn($r) => $r->id, $this->repository->findRecentUnread($this->userId)));

        $this->repository->deleteReadOlderThan(new \DateTimeImmutable('+1 minute'));
        $this->assertNull($this->repository->findById($hidden));
        $this->assertNotNull($this->repository->findById($shown));
    }
}
