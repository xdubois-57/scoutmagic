<?php

declare(strict_types=1);

namespace Tests\Modules\Calendar\Repository;

use Modules\Calendar\Repository\CalendarPersonalTokenRepository;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Calendar\CalendarTestHelper;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class CalendarPersonalTokenRepositoryTest extends TestCase
{
    private \PDO $pdo;
    private CalendarPersonalTokenRepository $repository;
    private int $userAccountId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        CalendarTestHelper::createTables($this->pdo);
        $this->repository = new CalendarPersonalTokenRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32)));

        $this->pdo->exec("INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES ('enc', 'idx')");
        $this->userAccountId = (int) $this->pdo->lastInsertId();
    }

    public function testFindTokenByUserAccountIdReturnsNullWhenNoToken(): void
    {
        $this->assertNull($this->repository->findTokenByUserAccountId($this->userAccountId));
    }

    public function testSetTokenCreatesRowWhenNoneExists(): void
    {
        $this->repository->setToken($this->userAccountId, 'tok-1');

        $this->assertSame('tok-1', $this->repository->findTokenByUserAccountId($this->userAccountId));
    }

    public function testSetTokenReplacesExistingToken(): void
    {
        $this->repository->setToken($this->userAccountId, 'tok-1');
        $this->repository->setToken($this->userAccountId, 'tok-2');

        $this->assertSame('tok-2', $this->repository->findTokenByUserAccountId($this->userAccountId));
        $this->assertNull($this->repository->findUserAccountIdByToken('tok-1'));
    }

    public function testFindUserAccountIdByToken(): void
    {
        $this->repository->setToken($this->userAccountId, 'tok-1');

        $this->assertSame($this->userAccountId, $this->repository->findUserAccountIdByToken('tok-1'));
    }

    public function testFindUserAccountIdByTokenReturnsNullForUnknownToken(): void
    {
        $this->assertNull($this->repository->findUserAccountIdByToken('nope'));
    }

    public function testTheTokenIsNeverStoredInPlaintext(): void
    {
        // A long-lived feed credential: any DB read must not yield a working
        // ICS URL. Encrypted at rest; the blind index is a keyed HMAC.
        $token = bin2hex(random_bytes(32));
        $this->repository->setToken($this->userAccountId, $token);

        $row = $this->pdo->query('SELECT token_encrypted, token_blind_index FROM calendar_personal_tokens')->fetch(\PDO::FETCH_ASSOC);
        $this->assertStringNotContainsString($token, (string) $row['token_encrypted']);
        $this->assertNotSame($token, $row['token_blind_index']);
        $this->assertNotSame(hash('sha256', $token), $row['token_blind_index']);

        $this->assertSame($token, $this->repository->findTokenByUserAccountId($this->userAccountId));
    }

    public function testATokenWhoseStoredCopyNoLongerDecryptsOpensNoFeed(): void
    {
        // The blind index still matches, but the ciphertext was sealed under
        // another key (a rotated key nobody re-encrypted with): the exact
        // match cannot be verified, so the token identifies no one.
        $this->repository->setToken($this->userAccountId, 'tok-1');
        $other = new \Core\Security\EncryptionService(str_repeat('c', 32), str_repeat('b', 32));
        $stmt = $this->pdo->prepare(
            'UPDATE calendar_personal_tokens SET token_encrypted = ? WHERE user_account_id = ?'
        );
        $stmt->execute([$other->encrypt('tok-1', 'calendar_personal_tokens.token'), $this->userAccountId]);

        $this->assertNull($this->repository->findUserAccountIdByToken('tok-1'));
    }

    // ---- the fetches that presume a subscription (#1867) ----

    private const T0 = '2026-12-01 08:00:00';
    private const NEVER_FETCHED = ['first_fetched_at' => null, 'last_fetched_at' => null];

    private function at(string $time, int $plusSeconds = 0): \DateTimeImmutable
    {
        return (new \DateTimeImmutable($time, new \DateTimeZone('UTC')))->modify('+' . $plusSeconds . ' seconds');
    }

    /** @return array{first_fetched_at: ?string, last_fetched_at: ?string} */
    private function fetches(int $accountId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT first_fetched_at, last_fetched_at FROM calendar_personal_tokens WHERE user_account_id = ?'
        );
        $stmt->execute([$accountId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        \assert(is_array($row));

        return ['first_fetched_at' => $row['first_fetched_at'], 'last_fetched_at' => $row['last_fetched_at']];
    }

    public function testANewLinkHasBeenFetchedByNobody(): void
    {
        $this->repository->setToken($this->userAccountId, 'tok-1');

        $this->assertSame(self::NEVER_FETCHED, $this->fetches($this->userAccountId));
        $this->assertFalse($this->repository->isSubscriptionPresumed($this->userAccountId));
    }

    public function testAnAccountWithNoLinkIsNotPresumedSubscribed(): void
    {
        $this->assertFalse($this->repository->isSubscriptionPresumed($this->userAccountId));
    }

    public function testOneFetchIsNotASubscription(): void
    {
        $this->repository->setToken($this->userAccountId, 'tok-1');

        $this->repository->recordFeedFetch($this->userAccountId, 'tok-1', $this->at(self::T0));

        $this->assertSame(
            ['first_fetched_at' => self::T0, 'last_fetched_at' => self::T0],
            $this->fetches($this->userAccountId)
        );
        $this->assertFalse($this->repository->isSubscriptionPresumed($this->userAccountId));
    }

    public function testFetchesCloseTogetherAreNotASubscriptionAndWriteNothing(): void
    {
        $this->repository->setToken($this->userAccountId, 'tok-1');
        $this->repository->recordFeedFetch($this->userAccountId, 'tok-1', $this->at(self::T0));

        foreach ([60, 600, 3599] as $later) {
            $this->repository->recordFeedFetch($this->userAccountId, 'tok-1', $this->at(self::T0, $later));
        }

        $this->assertSame(self::T0, $this->fetches($this->userAccountId)['last_fetched_at']);
        $this->assertFalse($this->repository->isSubscriptionPresumed($this->userAccountId));
    }

    public function testFetchesJustShortOfTheSpanAreNotASubscription(): void
    {
        $this->repository->setToken($this->userAccountId, 'tok-1');
        $this->repository->recordFeedFetch($this->userAccountId, 'tok-1', $this->at(self::T0));

        $this->repository->recordFeedFetch(
            $this->userAccountId,
            'tok-1',
            $this->at(self::T0, CalendarPersonalTokenRepository::PRESUMED_SUBSCRIPTION_SECONDS - 1)
        );

        $this->assertFalse($this->repository->isSubscriptionPresumed($this->userAccountId));
    }

    public function testTwoFetchesSixHoursApartPresumeASubscription(): void
    {
        $this->assertSame(6 * 3600, CalendarPersonalTokenRepository::PRESUMED_SUBSCRIPTION_SECONDS);
        $this->repository->setToken($this->userAccountId, 'tok-1');
        $this->repository->recordFeedFetch($this->userAccountId, 'tok-1', $this->at(self::T0));

        $this->repository->recordFeedFetch($this->userAccountId, 'tok-1', $this->at(self::T0, 6 * 3600));

        $this->assertTrue($this->repository->isSubscriptionPresumed($this->userAccountId));
    }

    public function testAnAgendaPollingOftenGetsThereThroughHourlyWrites(): void
    {
        $this->repository->setToken($this->userAccountId, 'tok-1');

        for ($minutes = 0; $minutes <= 7 * 60; $minutes += 5) {
            $this->repository->recordFeedFetch($this->userAccountId, 'tok-1', $this->at(self::T0, $minutes * 60));
        }

        $this->assertTrue($this->repository->isSubscriptionPresumed($this->userAccountId));
        $this->assertSame(self::T0, $this->fetches($this->userAccountId)['first_fetched_at']);
    }

    public function testNothingMoreIsWrittenOnceTheSubscriptionIsPresumed(): void
    {
        $this->repository->setToken($this->userAccountId, 'tok-1');
        $this->repository->recordFeedFetch($this->userAccountId, 'tok-1', $this->at(self::T0));
        $this->repository->recordFeedFetch($this->userAccountId, 'tok-1', $this->at(self::T0, 6 * 3600));
        $before = $this->fetches($this->userAccountId);

        $this->repository->recordFeedFetch($this->userAccountId, 'tok-1', $this->at(self::T0, 30 * 86400));

        $this->assertSame($before, $this->fetches($this->userAccountId));
    }

    public function testAClockGoingBackwardsNeverMovesTheLastFetchBack(): void
    {
        $this->repository->setToken($this->userAccountId, 'tok-1');
        $this->repository->recordFeedFetch($this->userAccountId, 'tok-1', $this->at(self::T0, 3 * 3600));

        $this->repository->recordFeedFetch($this->userAccountId, 'tok-1', $this->at(self::T0));

        $this->assertSame(
            ['first_fetched_at' => '2026-12-01 11:00:00', 'last_fetched_at' => '2026-12-01 11:00:00'],
            $this->fetches($this->userAccountId)
        );
    }

    public function testRegeneratingTheLinkForgetsWhatWasObservedOfTheOldOne(): void
    {
        $this->repository->setToken($this->userAccountId, 'tok-1');
        $this->repository->recordFeedFetch($this->userAccountId, 'tok-1', $this->at(self::T0));
        $this->repository->recordFeedFetch($this->userAccountId, 'tok-1', $this->at(self::T0, 6 * 3600));

        $this->repository->setToken($this->userAccountId, 'tok-2');

        $this->assertFalse($this->repository->isSubscriptionPresumed($this->userAccountId));
        $this->assertSame(self::NEVER_FETCHED, $this->fetches($this->userAccountId));
    }

    /**
     * The race the ticket names: an agenda still holding the old link is
     * served while the account regenerates it. Its fetch was matched to the
     * account before the replacement, and must not count for the new link.
     */
    public function testAFetchOfAReplacedLinkMarksNothing(): void
    {
        $this->repository->setToken($this->userAccountId, 'tok-1');
        $this->repository->recordFeedFetch($this->userAccountId, 'tok-1', $this->at(self::T0));
        $this->repository->setToken($this->userAccountId, 'tok-2');

        $this->repository->recordFeedFetch($this->userAccountId, 'tok-1', $this->at(self::T0, 6 * 3600));
        $this->repository->recordFeedFetch($this->userAccountId, 'tok-1', $this->at(self::T0, 12 * 3600));

        $this->assertSame(self::NEVER_FETCHED, $this->fetches($this->userAccountId));
    }

    public function testAnotherAccountsFetchesNeverMarkThisOne(): void
    {
        $this->pdo->exec("INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES ('enc2', 'idx2')");
        $other = (int) $this->pdo->lastInsertId();
        $this->repository->setToken($this->userAccountId, 'tok-1');
        $this->repository->setToken($other, 'tok-other');

        // Even handed the wrong account for a token, nothing is written:
        // the row must hold that very token.
        $this->repository->recordFeedFetch($this->userAccountId, 'tok-other', $this->at(self::T0));
        $this->repository->recordFeedFetch($other, 'tok-other', $this->at(self::T0));
        $this->repository->recordFeedFetch($other, 'tok-other', $this->at(self::T0, 6 * 3600));

        $this->assertTrue($this->repository->isSubscriptionPresumed($other));
        $this->assertFalse($this->repository->isSubscriptionPresumed($this->userAccountId));
        $this->assertSame(self::NEVER_FETCHED, $this->fetches($this->userAccountId));
    }

    public function testTheAutumnClockChangeDoesNotBlurTheSpan(): void
    {
        // In Brussels, 02:30 happens twice on 25 October 2026. Six hours
        // after the first one presumes a subscription; five hours after
        // the second one does not — the stored values must tell them apart.
        $this->pdo->exec("INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES ('enc2', 'idx2')");
        $other = (int) $this->pdo->lastInsertId();
        $this->repository->setToken($this->userAccountId, 'tok-1');
        $this->repository->setToken($other, 'tok-other');

        foreach (['2026-10-25T02:30:00+02:00', '2026-10-25T07:30:00+01:00'] as $at) {
            $this->repository->recordFeedFetch($this->userAccountId, 'tok-1', new \DateTimeImmutable($at));
        }
        foreach (['2026-10-25T02:30:00+01:00', '2026-10-25T07:30:00+01:00'] as $at) {
            $this->repository->recordFeedFetch($other, 'tok-other', new \DateTimeImmutable($at));
        }

        $this->assertTrue($this->repository->isSubscriptionPresumed($this->userAccountId));
        $this->assertFalse($this->repository->isSubscriptionPresumed($other));
        $this->assertSame(
            ['first_fetched_at' => '2026-10-25 00:30:00', 'last_fetched_at' => '2026-10-25 06:30:00'],
            $this->fetches($this->userAccountId)
        );
    }
}
