<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy\Retention;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Privacy\ModulePrivacySource;
use Core\Privacy\Retention\FormerMemberRetention;
use Core\Privacy\Retention\RetentionAttentionProvider;
use Core\Privacy\Retention\RetentionPurge;
use Core\Privacy\Task\PurgeFormerMembersHandler;
use Core\Scheduler\TaskContext;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Privacy\ModulePrivacyTestCase;

/**
 * The retention purge of the RGPD chantier (IT-04, decisions D1, D2, D7)
 * on the production engine. Above all, what it does NOT erase: a current
 * member, a former member whose last year ended less than the duration
 * ago, a superadmin's account, an account a kept record carries.
 */
#[Group('database')]
final class RetentionPurgeOnMysqlTest extends ModulePrivacyTestCase
{
    /** The pass runs on 2 September 2034: with 5 years, the cutoff is 2 September 2029. */
    private const NOW = '2034-09-02 03:00:00';

    private TaskContext $purgeContext;

    private SettingService $settings;

    private int $year2030;

    private int $year2034;

    protected function setUp(): void
    {
        parent::setUp();
        // parent: 2026-2027, ended 2027-08-31 — more than five years before NOW.
        $this->year2030 = $this->year('2030-2031', '2030-09-01', '2031-08-31');
        $this->year2034 = $this->year('2034-2035', '2034-09-01', '2035-08-31');
        $this->settings = new SettingService(new SettingRepository($this->pdo));
        $this->settings->register(FormerMemberRetention::SETTING_KEY, '5', 'number', 'Conservation', 'Années.', null, '^[1-9][0-9]*$');
        $this->settings->register(FormerMemberRetention::CONFIRMED_SETTING_KEY, '', 'text', 'Confirmé', 'Années.', null, '^([1-9][0-9]*)?$', null, false);
        $this->purgeContext = new TaskContext(
            Connection::withPdo($this->pdo),
            $this->encryption,
            $this->createStub(MailService::class),
            new JournalService(new JournalRepository($this->pdo)),
            $this->settings,
            new UserAccountRepository($this->pdo, $this->encryption),
            sys_get_temp_dir(),
            privacySource: new class () implements ModulePrivacySource {
                public function modulePrivacyEntries(): array
                {
                    return [];
                }
            }
        );
    }

    public function testNobodyIsErasedByTheDurationBeforeASuperadminConfirmed(): void
    {
        $lea = $this->member('DESK-1');

        $result = $this->pass();

        $this->assertFalse($result['confirmed']);
        $this->assertSame(0, $result['erased']);
        $this->assertSame(1, $this->countWhere('members', 'id = ?', [$lea]));
        $points = (new RetentionAttentionProvider($this->retention(), new \DateTimeImmutable(self::NOW)))->collect($this->yearId);
        $this->assertCount(1, $points, 'An attention point invites the superadmin to the preview.');
        $this->assertSame('/config/rgpd/purge', $points[0]->actionUrl);

        $preview = (new RetentionPurge($this->purgeContext))->preview(new \DateTimeImmutable(self::NOW));
        $this->assertSame(1, $preview['members']);
        $this->assertGreaterThan(0, $preview['rows_to_delete']);
        $this->assertFalse($preview['incomplete']);
        $this->assertSame(1, $this->countWhere('members', 'id = ?', [$lea]), 'A preview writes nothing.');
    }

    public function testAConfirmedPassErasesTheFormerMembersAndNobodyElse(): void
    {
        $former = $this->member('DESK-1');
        $absorbed = $this->memberIn('DESK-9', []);
        $this->merge($absorbed, $former);
        $recent = $this->memberIn('DESK-2', [$this->year2030]);
        $current = $this->memberIn('DESK-3', [$this->yearId, $this->year2034]);
        $this->confirm(5);

        $result = $this->pass();

        $this->assertSame(['erased' => 1, 'skipped' => 0, 'remaining' => 0, 'replayed' => 0, 'confirmed' => true], $result);
        $this->assertSame(0, $this->countWhere('members', 'id IN (?, ?)', [$former, $absorbed]), 'The absorbed record follows.');
        $this->assertSame(1, $this->countWhere('members', 'id = ?', [$recent]), 'Last year ended less than five years ago.');
        $this->assertSame(1, $this->countWhere('members', 'id = ?', [$current]), 'A current member.');
        $this->assertSame(1, $this->countWhere('member_years', 'member_id = ? AND scout_year_id = ?', [$current, $this->yearId]), 'Their old year stays too.');
        $this->assertSame(1, $this->countWhere('privacy_erasures', "subject_kind = 'member' AND subject_id = ?", [$former]));
        $this->assertSame(
            0,
            $this->countWhere('privacy_statistics', 'settled = 0 AND dim1 IS NOT NULL'),
            'The pass folds what it counted: one person alone in a year leaves a bare total, no detail.'
        );
        $this->assertSame(1, $this->countWhere('event_log', "event_type = 'privacy_retention_pass'"));
    }

    public function testAccountsAreKeptWhileARecordOrTheSuperadminRoleCarriesThem(): void
    {
        $admin = $this->oldAccount('admin@example.org', superAdmin: true);
        $parentOfCurrent = $this->oldAccount('parent@example.org');
        $this->memberIn('DESK-3', [$this->year2034], 'parent@example.org');
        $parentOfFormer = $this->oldAccount('ancien@example.org');
        $this->memberIn('DESK-1', [$this->yearId], 'ancien@example.org');
        $orphan = $this->oldAccount('orphelin@example.org');
        $active = $this->oldAccount('actif@example.org', lastLogin: '2033-05-01 10:00:00');
        $this->confirm(5);

        $result = $this->pass();

        $this->assertSame(3, $result['erased'], 'The former member, then their parent\'s account and the orphan.');
        $this->assertSame(1, $this->countWhere('user_accounts', 'id = ?', [$admin]), 'A superadmin is never erased.');
        $this->assertSame(1, $this->countWhere('user_accounts', 'id = ?', [$parentOfCurrent]), 'A kept record carries it.');
        $this->assertSame(1, $this->countWhere('user_accounts', 'id = ?', [$active]), 'Used less than five years ago.');
        $this->assertSame(0, $this->countWhere('user_accounts', 'id = ?', [$parentOfFormer]), 'Its record is gone in the same pass.');
        $this->assertSame(0, $this->countWhere('user_accounts', 'id = ?', [$orphan]));
    }

    public function testAShorterDurationThanTheConfirmedOnePausesThePurge(): void
    {
        $this->member('DESK-1');
        $this->confirm(7);
        $this->settings->set(FormerMemberRetention::SETTING_KEY, '5');

        $this->assertFalse($this->pass()['confirmed']);
        $this->assertSame(1, $this->countWhere('members', '1 = 1'));
    }

    public function testABatchLeavesTheRestForTheNextPassWhichComesWithinTheHour(): void
    {
        $this->member('DESK-1');
        $this->member('DESK-2', 'Martin', 'Tom');
        $this->confirm(5);

        $first = (new RetentionPurge($this->purgeContext))->runPass(new \DateTimeImmutable(self::NOW), 1);
        $this->assertSame(1, $first['erased']);
        $this->assertSame(1, $first['remaining']);

        $second = (new RetentionPurge($this->purgeContext))->runPass(new \DateTimeImmutable(self::NOW), 1);
        $this->assertSame(['erased' => 1, 'remaining' => 0], ['erased' => $second['erased'], 'remaining' => $second['remaining']]);
    }

    public function testAnInvalidDurationFallsBackToFiveAndIsJournaledWhileAnAbsentOneIsSilent(): void
    {
        // The page refuses « 0 »; a value written by another path is read all the same.
        $this->pdo->prepare("UPDATE settings SET setting_value = '0' WHERE setting_key = ?")
            ->execute([FormerMemberRetention::SETTING_KEY]);
        $journal = new JournalService(new JournalRepository($this->pdo));
        $this->assertSame(5, (new FormerMemberRetention($this->pdo, new SettingService(new SettingRepository($this->pdo))))->years($journal));
        $this->assertSame(1, $this->countWhere('event_log', "event_type = 'privacy_retention_setting_invalid' AND level = 'warning'"));

        $this->pdo->exec("DELETE FROM settings WHERE setting_key = '" . FormerMemberRetention::SETTING_KEY . "'");
        $this->assertSame(5, (new FormerMemberRetention($this->pdo, new SettingService(new SettingRepository($this->pdo))))->years($journal));
        $this->assertSame(1, $this->countWhere('event_log', "event_type = 'privacy_retention_setting_invalid'"), 'Absent: silent.');
    }

    /**
     * Read like every declared retention (RetentionRule::amount()): only a
     * strictly positive integer is a duration. Anything else is the default
     * and says so — never zero, never a negative duration that would put
     * the cutoff in the future.
     *
     * @return iterable<string, array{string, int, bool}>
     */
    public static function settingValues(): iterable
    {
        yield 'zero' => ['0', 5, true];
        yield 'negative' => ['-3', 5, true];
        yield 'decimal' => ['2.5', 5, true];
        yield 'text' => ['cinq', 5, true];
        yield 'empty' => ['', 5, true];
        yield 'beyond an integer' => ['99999999999999999999', 5, true];
        yield 'leading zeros' => ['007', 7, false];
        yield 'absurd but valid: capped' => ['100000', FormerMemberRetention::MAX_YEARS, false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('settingValues')]
    public function testOnlyAStrictlyPositiveDurationIsReadAndAnAbsurdOneIsCapped(string $value, int $years, bool $journaled): void
    {
        $this->pdo->prepare('UPDATE settings SET setting_value = ? WHERE setting_key = ?')
            ->execute([$value, FormerMemberRetention::SETTING_KEY]);
        $retention = new FormerMemberRetention($this->pdo, new SettingService(new SettingRepository($this->pdo)));

        $this->assertSame($years, $retention->years(new JournalService(new JournalRepository($this->pdo))));
        $this->assertSame(
            $journaled ? 1 : 0,
            $this->countWhere('event_log', "event_type = 'privacy_retention_setting_invalid'")
        );
        $this->assertLessThan(
            '2034-09-02',
            $retention->cutoff(new \DateTimeImmutable(self::NOW), $retention->years()),
            'The cutoff is always in the past.'
        );
    }

    public function testACutoffIsInThePastWhateverTheYearsItIsGiven(): void
    {
        $retention = new FormerMemberRetention($this->pdo, $this->settings);
        $now = new \DateTimeImmutable(self::NOW);

        $this->assertSame('1834-09-02', $retention->cutoff($now, PHP_INT_MAX), 'Capped, not wrapped into the future.');
        $this->assertSame('2033-09-02', $retention->cutoff($now, 0), 'Never below one year.');
        $this->assertSame('2033-09-02', $retention->cutoff($now, -5));
    }

    /** D7: a record a restore brought back is erased again by the next pass. */
    public function testARestoredRecordIsErasedAgain(): void
    {
        $lea = $this->member('DESK-1');
        $created = (string) $this->pdo->query("SELECT created_at FROM members WHERE id = {$lea}")->fetchColumn();
        $this->confirm(5);
        $this->pass();
        $this->assertSame(0, $this->countWhere('members', 'id = ?', [$lea]));

        // A restore puts the database back, and the list across it.
        $this->pdo->prepare("INSERT INTO members (id, desk_id, created_at) VALUES (?, 'DESK-1', ?)")->execute([$lea, $created]);
        $this->pdo->prepare('INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted) VALUES (?, ?, ?, ?)')
            ->execute([$lea, $this->year2034, 'x', 'x']);
        $this->settings->setInternal(FormerMemberRetention::CONFIRMED_SETTING_KEY, '');

        $result = $this->pass();

        $this->assertSame(1, $result['replayed'], 'Erased again, confirmation or not, current year or not.');
        $this->assertSame(0, $this->countWhere('members', 'id = ?', [$lea]));
    }

    public function testTheTaskIsDeclaredAndReArmsItself(): void
    {
        $this->assertSame(
            PurgeFormerMembersHandler::class,
            \Core\Scheduler\CoreTaskHandlers::all()[PurgeFormerMembersHandler::TASK_KEY] ?? null
        );
        (new PurgeFormerMembersHandler())->handle([], $this->purgeContext);
        $this->assertSame(1, $this->countWhere(
            'scheduled_actions',
            "module_id = 'core' AND task_key = ? AND status = 'pending'",
            [PurgeFormerMembersHandler::TASK_KEY]
        ));
    }

    /** @return array{erased: int, skipped: int, remaining: int, replayed: int, confirmed: bool} */
    private function pass(): array
    {
        return (new RetentionPurge($this->purgeContext))->runPass(new \DateTimeImmutable(self::NOW));
    }

    private function retention(): FormerMemberRetention
    {
        return new FormerMemberRetention($this->pdo, $this->settings);
    }

    private function confirm(int $years): void
    {
        $this->settings->set(FormerMemberRetention::SETTING_KEY, (string) $years);
        $this->settings->setInternal(FormerMemberRetention::CONFIRMED_SETTING_KEY, (string) $years);
    }

    private function year(string $label, string $start, string $end): int
    {
        $this->pdo->prepare('INSERT INTO scout_years (label, start_date, end_date) VALUES (?, ?, ?)')->execute([$label, $start, $end]);

        return (int) $this->pdo->lastInsertId();
    }

    /** @param list<int> $yearIds */
    private function memberIn(string $deskId, array $yearIds, ?string $email = null): int
    {
        $this->pdo->prepare('INSERT INTO members (desk_id) VALUES (?)')->execute([$deskId]);
        $memberId = (int) $this->pdo->lastInsertId();
        foreach ($yearIds as $yearId) {
            $this->pdo->prepare(
                'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, email_blind_index)
                 VALUES (?, ?, ?, ?, ?)'
            )->execute([
                $memberId,
                $yearId,
                $this->encryption->encrypt('Léa', 'member_years.first_name'),
                $this->encryption->encrypt('Dupont', 'member_years.last_name'),
                $email !== null ? $this->encryption->blindIndex($email, 'email') : null,
            ]);
        }

        return $memberId;
    }

    private function oldAccount(string $email, bool $superAdmin = false, ?string $lastLogin = null): int
    {
        $id = $this->account($email);
        $this->pdo->prepare("UPDATE user_accounts SET created_at = '2020-01-01 00:00:00', is_super_admin = ?, last_login_at = ? WHERE id = ?")
            ->execute([$superAdmin ? 1 : 0, $lastLogin, $id]);

        return $id;
    }
}
