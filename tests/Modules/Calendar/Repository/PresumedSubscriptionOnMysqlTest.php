<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Calendar\Repository;

use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use Modules\Calendar\Repository\CalendarPersonalTokenRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * The fetches that presume a subscription to a personal feed (#1867), on
 * the engine an installation runs: the columns are the ones
 * `modules/calendar/schema.sql` declares (DATETIME, read back as text and
 * compared in PHP), the conditional writes are MySQL's, and the cascade
 * that erases them with the account is a real foreign key — SQLite in the
 * other tests enforces none of that.
 */
#[Group('database')]
final class PresumedSubscriptionOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;
    private CalendarPersonalTokenRepository $tokens;
    private int $accountId;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->tokens = new CalendarPersonalTokenRepository($this->pdo, $encryption);
        $this->accountId = (new UserAccountRepository($this->pdo, $encryption))->create('abonne@test.be')->id;
        $this->tokens->setToken($this->accountId, 'tok-1');
    }

    private function fetch(string $token, string $at): void
    {
        $this->tokens->recordFeedFetch($this->accountId, $token, new \DateTimeImmutable($at));
    }

    public function testTwoFetchesSixHoursApartPresumeASubscription(): void
    {
        $this->fetch('tok-1', '2026-12-01 08:00:00');
        $this->assertFalse($this->tokens->isSubscriptionPresumed($this->accountId));

        $this->fetch('tok-1', '2026-12-01 14:00:00');

        $this->assertTrue($this->tokens->isSubscriptionPresumed($this->accountId));
    }

    public function testFetchesCloseTogetherAreNotASubscription(): void
    {
        $this->fetch('tok-1', '2026-12-01 08:00:00');
        $this->fetch('tok-1', '2026-12-01 08:30:00');
        $this->fetch('tok-1', '2026-12-01 13:59:59');

        $this->assertFalse($this->tokens->isSubscriptionPresumed($this->accountId));
    }

    public function testRegeneratingTheLinkForgetsItsFetchesAndTheOldLinkCountsForNothing(): void
    {
        $this->fetch('tok-1', '2026-12-01 08:00:00');
        $this->fetch('tok-1', '2026-12-01 14:00:00');

        $this->tokens->setToken($this->accountId, 'tok-2');
        $this->fetch('tok-1', '2026-12-01 20:00:00');
        $this->fetch('tok-1', '2026-12-02 08:00:00');

        $this->assertFalse($this->tokens->isSubscriptionPresumed($this->accountId));
        $this->assertSame(
            [null, null],
            array_values((array) $this->pdo->query(
                'SELECT first_fetched_at, last_fetched_at FROM calendar_personal_tokens WHERE user_account_id = '
                    . $this->accountId
            )->fetch(\PDO::FETCH_ASSOC))
        );
    }

    public function testDeletingTheAccountErasesWhatWasObserved(): void
    {
        $this->fetch('tok-1', '2026-12-01 08:00:00');

        $this->pdo->prepare('DELETE FROM user_accounts WHERE id = ?')->execute([$this->accountId]);

        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM calendar_personal_tokens WHERE user_account_id = ?');
        $stmt->execute([$this->accountId]);
        $this->assertSame(0, (int) $stmt->fetchColumn());
    }
}
