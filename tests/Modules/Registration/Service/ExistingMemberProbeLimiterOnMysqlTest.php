<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Registration\Service;

use Core\Config\AppClock;
use Core\Database\AdvisoryLock;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Security\EncryptionService;
use Modules\Registration\Repository\ExistingMemberRefusalRepository;
use Modules\Registration\Service\ExistingMemberGuard;
use Modules\Registration\Service\ExistingMemberProbeLimiter;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * #1575 review, on the engine production runs: the cap's count-then-record
 * is serialised by named advisory locks (`GET_LOCK()`), which SQLite does
 * not have — there, AdvisoryLock always succeeds — and the rolling window
 * compares DATETIME columns with PHP-computed bounds. A second session on
 * the same database plays the concurrent submission.
 *
 * The guard is a stub that always answers « member »: what is under test is
 * the limiter's decision, and ExistingMemberGuard's own query on this
 * engine is Tests\Modules\Registration\Repository\
 * ImportedMemberRepositoryOnMysqlTest's.
 */
#[Group('database')]
class ExistingMemberProbeLimiterOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private const ADDRESS = '203.0.113.7';
    private const ACCOUNT = 7;

    private ?\PDO $requester = null;
    private ?\PDO $holder = null;
    private EncryptionService $encryption;
    private bool $guardAsked = false;

    protected function setUp(): void
    {
        $this->requester = $this->productionEngine();
        $this->holder = self::productionEngineConnection(
            (string) $this->requester->query('SELECT DATABASE()')->fetchColumn()
        )->getPdo();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->guardAsked = false;
    }

    protected function tearDown(): void
    {
        if ($this->holder instanceof \PDO && $this->requester instanceof \PDO) {
            AdvisoryLock::release($this->holder, ExistingMemberProbeLimiter::addressLockName($this->addressHash()));
            AdvisoryLock::release($this->holder, ExistingMemberProbeLimiter::accountLockName(self::ACCOUNT));
        }
        $this->holder = null;
        $this->requester = null;
    }

    /** The premise: on this engine a lock one session holds is refused to another. */
    public function testTheEngineRefusesALockAnotherSessionHolds(): void
    {
        $name = ExistingMemberProbeLimiter::accountLockName(self::ACCOUNT);
        $this->assertTrue(AdvisoryLock::acquire($this->holderPdo(), $name));

        $this->assertFalse(AdvisoryLock::acquire($this->pdo(), $name));
    }

    /**
     * A submission from an address another one is being checked for gets
     * the neutral sentence — the guard not even asked, nothing written —
     * so a burst cannot each count LIMIT - 1 and each get a true answer.
     */
    public function testASubmissionWhileTheAddressIsBeingCheckedIsAnsweredNeutrally(): void
    {
        $this->assertTrue(
            AdvisoryLock::acquire($this->holderPdo(), ExistingMemberProbeLimiter::addressLockName($this->addressHash()))
        );

        $this->assertSame(ExistingMemberProbeLimiter::NEUTRAL_MESSAGE, $this->check(null));
        $this->assertFalse($this->guardAsked);
        $this->assertSame(0, $this->refusalRows());
    }

    /** The same for the account axis — and the address lock taken first is let go. */
    public function testASubmissionWhileTheAccountIsBeingCheckedIsAnsweredNeutrally(): void
    {
        $this->assertTrue(
            AdvisoryLock::acquire($this->holderPdo(), ExistingMemberProbeLimiter::accountLockName(self::ACCOUNT))
        );

        $this->assertSame(ExistingMemberProbeLimiter::NEUTRAL_MESSAGE, $this->check(self::ACCOUNT));
        $this->assertFalse($this->guardAsked);
        $this->assertSame(0, $this->refusalRows());
        $addressLock = ExistingMemberProbeLimiter::addressLockName($this->addressHash());
        $this->assertTrue(AdvisoryLock::acquire($this->holderPdo(), $addressLock), 'the address lock was left held');
    }

    /** Both locks live for the check only: afterwards another session can take them. */
    public function testTheLocksAreReleasedWhenTheCheckReturns(): void
    {
        $this->assertSame(ExistingMemberGuard::MESSAGE, $this->check(self::ACCOUNT));

        $this->assertTrue(
            AdvisoryLock::acquire($this->holderPdo(), ExistingMemberProbeLimiter::addressLockName($this->addressHash()))
        );
        $this->assertTrue(
            AdvisoryLock::acquire($this->holderPdo(), ExistingMemberProbeLimiter::accountLockName(self::ACCOUNT))
        );
    }

    /**
     * The rolling hour on DATETIME columns: LIMIT refusals cap the source,
     * and the same refusals aged past the hour no longer do. The journal
     * line is written on this engine's ENUM level, once.
     */
    public function testTheWindowCountsOnThisEngine(): void
    {
        for ($i = 1; $i <= ExistingMemberProbeLimiter::LIMIT; $i++) {
            $this->assertSame(ExistingMemberGuard::MESSAGE, $this->check(self::ACCOUNT));
        }
        $this->assertSame(ExistingMemberProbeLimiter::NEUTRAL_MESSAGE, $this->check(self::ACCOUNT));
        $this->assertSame(ExistingMemberProbeLimiter::LIMIT, $this->refusalRows());
        $stmt = $this->pdo()->prepare('SELECT level FROM event_log WHERE event_type = ?');
        $stmt->execute(['registration_existing_member_refusals_capped']);
        $this->assertSame(['warning'], $stmt->fetchAll(\PDO::FETCH_COLUMN));

        $this->pdo()->prepare('UPDATE registration_existing_member_refusals SET created_at = ?')
            ->execute([AppClock::now()->modify('-61 minutes')->format('Y-m-d H:i:s')]);

        $this->assertSame(ExistingMemberGuard::MESSAGE, $this->check(self::ACCOUNT));
    }

    private function check(?int $accountId): ?string
    {
        $guard = $this->createStub(ExistingMemberGuard::class);
        $guard->method('isAlreadyMember')->willReturnCallback(function (): bool {
            $this->guardAsked = true;

            return true;
        });

        return (new ExistingMemberProbeLimiter(
            $this->pdo(),
            $guard,
            new ExistingMemberRefusalRepository($this->pdo()),
            $this->encryption,
            new JournalService(new JournalRepository($this->pdo()))
        ))->check($accountId, self::ADDRESS, 1, 'Dupont', 'Léa', '2019-06-01');
    }

    /** The address's blind index, as the limiter itself computes it. */
    private function addressHash(): string
    {
        return (new ExistingMemberProbeLimiter(
            $this->pdo(),
            $this->createStub(ExistingMemberGuard::class),
            new ExistingMemberRefusalRepository($this->pdo()),
            $this->encryption,
            new JournalService(new JournalRepository($this->pdo()))
        ))->addressHash(self::ADDRESS);
    }

    private function refusalRows(): int
    {
        return (int) $this->pdo()->query('SELECT COUNT(*) FROM registration_existing_member_refusals')->fetchColumn();
    }

    private function pdo(): \PDO
    {
        \assert($this->requester instanceof \PDO);

        return $this->requester;
    }

    private function holderPdo(): \PDO
    {
        \assert($this->holder instanceof \PDO);

        return $this->holder;
    }
}
