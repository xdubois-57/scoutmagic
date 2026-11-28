<?php

declare(strict_types=1);

namespace Tests\Modules\Registration\Service;

use Core\Config\ScoutYearService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\ScoutYear\ScoutYearResolver;
use Core\Security\EncryptionService;
use Modules\Registration\Repository\ExistingMemberRefusalRepository;
use Modules\Registration\Service\ExistingMemberGuard;
use Modules\Registration\Service\ExistingMemberProbeLimiter;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Registration\RegistrationTestHelper;

/**
 * #1575 review: the « enfant déjà membre » refusal is a membership oracle,
 * so it is capped per account and per address. The property under test is
 * the oracle's, not the counter's: once a source is capped, a member and a
 * non-member get the SAME answer.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class ExistingMemberProbeLimiterTest extends TestCase
{
    private const ADDRESS = '203.0.113.7';
    private const OTHER_ADDRESS = '198.51.100.9';
    private const ATTACKER = 7;

    private \PDO $pdo;
    private EncryptionService $encryption;
    private ExistingMemberProbeLimiter $limiter;
    private int $yearId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RegistrationTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        $settings = new SettingService(new SettingRepository($this->pdo));
        $settings->register(ScoutYearResolver::SETTING_PUBLIC_YEAR, '0', 'number', 'Public', 'desc', null, '^[0-9]+$');
        $this->yearId = (new ScoutYearService($this->pdo))->ensureYear('2026-2027');
        $settings->setInternal(ScoutYearResolver::SETTING_PUBLIC_YEAR, (string) $this->yearId);

        // The member whose existence the attacker wants to learn.
        $memberId = RegistrationTestHelper::insertMember($this->pdo, 'TARGET');
        RegistrationTestHelper::insertMemberYearRow(
            $this->pdo,
            $this->encryption,
            $memberId,
            $this->yearId,
            'Dupont',
            'Léa',
            '2019-06-01'
        );

        $this->limiter = new ExistingMemberProbeLimiter(
            $this->pdo,
            RegistrationTestHelper::existingMemberGuard($this->pdo, $this->encryption),
            new ExistingMemberRefusalRepository($this->pdo),
            $this->encryption,
            new JournalService(new JournalRepository($this->pdo))
        );
    }

    public function testBelowTheCapAMemberIsRefusedWithTheGuardsSentenceAndTheRefusalIsCounted(): void
    {
        $this->assertSame(ExistingMemberGuard::MESSAGE, $this->askMember(self::ATTACKER, self::ADDRESS));

        $rows = $this->pdo->query('SELECT user_account_id, ip_hash FROM registration_existing_member_refusals')
            ->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $rows);
        $this->assertSame(self::ATTACKER, (int) $rows[0]['user_account_id']);
        // The address is stored as its blind index, never in clear.
        $this->assertSame($this->limiter->addressHash(self::ADDRESS), $rows[0]['ip_hash']);
        $this->assertStringNotContainsString(self::ADDRESS, (string) $rows[0]['ip_hash']);
    }

    /** A real request is never brought nearer the cap. */
    public function testANonMemberGoesOnAndIsNotCounted(): void
    {
        $this->assertNull($this->askNonMember(self::ATTACKER, self::ADDRESS));
        $this->assertSame(0, $this->refusalRows());
    }

    /**
     * The oracle closed: a capped account reads the same sentence whether
     * the child is a member or not — from another address too, so the
     * address axis is not what refuses here.
     */
    public function testACappedAccountGetsTheSameAnswerForAMemberAndANonMember(): void
    {
        $this->refuseLimitTimes(self::ATTACKER, self::ADDRESS);

        $member = $this->askMember(self::ATTACKER, self::OTHER_ADDRESS);
        $nonMember = $this->askNonMember(self::ATTACKER, self::OTHER_ADDRESS);

        $this->assertSame(ExistingMemberProbeLimiter::NEUTRAL_MESSAGE, $member);
        $this->assertSame($member, $nonMember);
        $this->assertStringNotContainsString('membre', ExistingMemberProbeLimiter::NEUTRAL_MESSAGE);
        $this->assertSame(ExistingMemberProbeLimiter::LIMIT, $this->refusalRows(), 'a capped answer counts nothing');
    }

    /** The cap is the account's, not everybody's. */
    public function testAnotherAccountUnderTheCapStillGetsTheTrueAnswers(): void
    {
        $this->refuseLimitTimes(self::ATTACKER, self::ADDRESS);

        $this->assertSame(ExistingMemberGuard::MESSAGE, $this->askMember(8, self::OTHER_ADDRESS));
        $this->assertNull($this->askNonMember(8, self::OTHER_ADDRESS));
    }

    /**
     * The address on its own: anonymous refusals fill it, and then every
     * submission from it is answered alike — anonymous, or signed in with
     * an account that has never been refused. Another address is untouched.
     */
    public function testTheAddressIsCappedIndependentlyOfTheAccount(): void
    {
        $this->refuseLimitTimes(null, self::ADDRESS);

        $this->assertSame(ExistingMemberProbeLimiter::NEUTRAL_MESSAGE, $this->askMember(null, self::ADDRESS));
        $this->assertSame(ExistingMemberProbeLimiter::NEUTRAL_MESSAGE, $this->askNonMember(null, self::ADDRESS));
        $this->assertSame(ExistingMemberProbeLimiter::NEUTRAL_MESSAGE, $this->askMember(8, self::ADDRESS));
        $this->assertSame(ExistingMemberProbeLimiter::NEUTRAL_MESSAGE, $this->askNonMember(8, self::ADDRESS));

        $this->assertSame(ExistingMemberGuard::MESSAGE, $this->askMember(null, self::OTHER_ADDRESS));
        $this->assertNull($this->askNonMember(null, self::OTHER_ADDRESS));
    }

    /** One IPv6 subscriber, many addresses: one /64, one count (Core\Security\RateLimitAddress). */
    public function testAnIpv6SubscriberIsCountedByItsSlash64(): void
    {
        for ($i = 1; $i <= ExistingMemberProbeLimiter::LIMIT; $i++) {
            $this->assertSame(ExistingMemberGuard::MESSAGE, $this->askMember(null, '2001:db8:1:2::' . dechex($i)));
        }

        $this->assertSame(ExistingMemberProbeLimiter::NEUTRAL_MESSAGE, $this->askNonMember(null, '2001:db8:1:2::ff'));
    }

    /** Rolling: once the refusals are more than an hour old, the true answers come back. */
    public function testTheCapLiftsOnceTheHourHasPassed(): void
    {
        $this->refuseLimitTimes(self::ATTACKER, self::ADDRESS);
        $capped = $this->askNonMember(self::ATTACKER, self::ADDRESS);
        $this->assertSame(ExistingMemberProbeLimiter::NEUTRAL_MESSAGE, $capped);

        $this->ageRefusals('-61 minutes');

        $this->assertNull($this->askNonMember(self::ATTACKER, self::ADDRESS));
        $this->assertSame(ExistingMemberGuard::MESSAGE, $this->askMember(self::ATTACKER, self::ADDRESS));
    }

    /** Within the hour, still capped: the window is an hour, not a few minutes. */
    public function testTheCapHoldsForTheWholeHour(): void
    {
        $this->refuseLimitTimes(self::ATTACKER, self::ADDRESS);

        $this->ageRefusals('-59 minutes');

        $this->assertSame(ExistingMemberProbeLimiter::NEUTRAL_MESSAGE, $this->askMember(self::ATTACKER, self::ADDRESS));
    }

    /**
     * One journal line when the cap is reached — at the refusal that
     * reaches it, none before, none for the answers after — with neither
     * the child's name, nor the birth date, nor the address in it.
     */
    public function testReachingTheCapWritesOneJournalLineWithoutAnythingTried(): void
    {
        for ($i = 1; $i < ExistingMemberProbeLimiter::LIMIT; $i++) {
            $this->askMember(self::ATTACKER, self::ADDRESS);
        }
        $this->assertSame([], $this->capLines(), 'no line below the cap');

        $this->askMember(self::ATTACKER, self::ADDRESS);
        $this->askMember(self::ATTACKER, self::ADDRESS);
        $this->askNonMember(self::ATTACKER, self::ADDRESS);

        $lines = $this->capLines();
        $this->assertCount(1, $lines);
        $this->assertSame('warning', $lines[0]['level']);
        $this->assertSame(self::ATTACKER, (int) $lines[0]['user_account_id']);
        $this->assertSame(
            ['account_capped' => true, 'address_capped' => true, 'limit' => ExistingMemberProbeLimiter::LIMIT],
            json_decode((string) $lines[0]['context'], true)
        );
        $written = $lines[0]['description'] . $lines[0]['context'];
        $everythingTried = ['Dupont', 'Léa', '2019-06-01', self::ADDRESS, $this->limiter->addressHash(self::ADDRESS)];
        foreach ($everythingTried as $tried) {
            $this->assertStringNotContainsString($tried, $written);
        }
    }

    /** A capped answer writes nothing at all — not even a counter row. */
    public function testACappedAnswerWritesNothing(): void
    {
        $this->refuseLimitTimes(self::ATTACKER, self::ADDRESS);
        $before = DatabaseTestHelper::snapshot($this->pdo);

        $this->askMember(self::ATTACKER, self::ADDRESS);
        $this->askNonMember(self::ATTACKER, self::ADDRESS);

        $this->assertSame($before, DatabaseTestHelper::snapshot($this->pdo));
    }

    private function askMember(?int $accountId, string $address): ?string
    {
        return $this->limiter->check($accountId, $address, $this->yearId, 'Dupont', 'Léa', '2019-06-01');
    }

    /** The same name, born another day: nobody in the unit. */
    private function askNonMember(?int $accountId, string $address): ?string
    {
        return $this->limiter->check($accountId, $address, $this->yearId, 'Dupont', 'Léa', '2019-06-02');
    }

    private function refuseLimitTimes(?int $accountId, string $address): void
    {
        for ($i = 1; $i <= ExistingMemberProbeLimiter::LIMIT; $i++) {
            $this->assertSame(ExistingMemberGuard::MESSAGE, $this->askMember($accountId, $address), 'refusal ' . $i);
        }
    }

    private function ageRefusals(string $age): void
    {
        $this->pdo->prepare('UPDATE registration_existing_member_refusals SET created_at = ?')
            ->execute([\Core\Config\AppClock::now()->modify($age)->format('Y-m-d H:i:s')]);
    }

    private function refusalRows(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM registration_existing_member_refusals')->fetchColumn();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function capLines(): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM event_log WHERE event_type = ?');
        $stmt->execute(['registration_existing_member_refusals_capped']);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }
}
