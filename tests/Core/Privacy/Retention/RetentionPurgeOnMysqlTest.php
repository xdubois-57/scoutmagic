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
use Core\Privacy\ErasureContext;
use Core\Privacy\ErasureOrigin;
use Core\Privacy\ModulePrivacyEntry;
use Core\Privacy\ModulePrivacySource;
use Core\Privacy\PrivacySubject;
use Core\Privacy\Request\PrivacyRequestRepository;
use Core\Privacy\Request\PrivacyRequestSubjectKind;
use Core\Privacy\Request\PrivacyRequestType;
use Core\Privacy\Retention\FormerMemberRetention;
use Core\Privacy\Retention\RetentionAttentionProvider;
use Core\Privacy\Retention\RetentionPurge;
use Core\Privacy\Task\PurgeFormerMembersHandler;
use Core\Scheduler\TaskContext;
use Core\Security\UserAccountRepository;
use Modules\Registration\Privacy\RegistrationPersonalDataProvider;
use Modules\Registration\Repository\RegistrationRequestRepository;
use PHPUnit\Framework\Attributes\Group;
use Tests\Core\Privacy\Fixtures\InterleavingDataProvider;
use Tests\Support\Privacy\ModulePrivacyTestCase;

require_once dirname(__DIR__) . '/Fixtures/ErasureEngineDataProviders.php';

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

    private string $storage;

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
        $this->settings->register(FormerMemberRetention::CURSOR_SETTING_KEY, '', 'text', 'Reprise', 'Reprise.', null, '^([0-9]+:[0-9]+(:[0-9]+:[0-9]+)?)?$', null, false);
        $this->storage = sys_get_temp_dir() . '/retention-purge-' . bin2hex(random_bytes(6));
        mkdir($this->storage, 0777, true);
        $this->purgeContext = $this->contextOn($this->pdo);
    }

    protected function tearDown(): void
    {
        InterleavingDataProvider::$whileErasing = null;
        exec('rm -rf ' . escapeshellarg($this->storage));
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
            'The pass folds what it counted: one person alone in a year leaves nothing (D3).'
        );
        $this->assertSame(1, $this->countWhere('event_log', "event_type = 'privacy_retention_pass'"));
    }

    /**
     * Issue #2103 (maintainer's decisions of 26 December 2026): a
     * registration request in progress, or received since the cutoff, is
     * activity. The account that filed it, and a former member it is about,
     * are left alone — the request with them — and do not bring the task
     * back every hour. A request closed and received before the cutoff
     * keeps nobody. Run with the real registration provider.
     */
    public function testARegistrationRequestInProgressOrJustEncodedKeepsItsAccountAndItsFormerMember(): void
    {
        $this->purgeContext = $this->contextOn($this->pdo, [RegistrationPersonalDataProvider::class => 'registration']);
        $requests = new RegistrationRequestRepository($this->pdo, $this->encryption);
        $pendingAccount = $this->oldAccount('cadet@example.org');
        $pending = $this->registration($requests, 'cadet@example.org', '2034-09-01 18:00:00', null);
        $recentAccount = $this->oldAccount('recent@example.org');
        $recent = $this->registration($requests, 'recent@example.org', '2031-05-01 10:00:00', 'encoded');
        // PR #2107 security review: anybody can file a request, so a
        // refused one keeps nobody, however recent.
        $refusedAccount = $this->oldAccount('refusee@example.org');
        $refused = $this->registration($requests, 'refusee@example.org', '2034-08-01 10:00:00', 'refused');
        $oldAccount = $this->oldAccount('ancienne@example.org');
        $old = $this->registration($requests, 'ancienne@example.org', '2027-05-01 10:00:00', 'encoded');
        $witness = $this->oldAccount('temoin@example.org');
        $former = $this->member('DESK-1');
        $reEnrolment = $this->registration($requests, 'famille@example.org', '2020-01-10 10:00:00', null);
        $this->pdo->prepare('UPDATE registration_requests SET linked_member_id = ? WHERE id = ?')->execute([$former, $reEnrolment]);
        $this->confirm(5);

        $result = $this->pass();

        $this->assertSame(['erased' => 3, 'skipped' => 0, 'remaining' => 0], array_intersect_key($result, ['erased' => 0, 'skipped' => 0, 'remaining' => 0]));
        $this->assertSame(1, $this->countWhere('user_accounts', 'id = ?', [$pendingAccount]), 'A request filed today keeps it.');
        $this->assertSame(1, $this->countWhere('registration_requests', 'id = ?', [$pending]));
        $this->assertSame(1, $this->countWhere('user_accounts', 'id = ?', [$recentAccount]), 'Encoded since the cutoff.');
        $this->assertSame(1, $this->countWhere('registration_requests', 'id = ?', [$recent]));
        $this->assertSame(1, $this->countWhere('members', 'id = ?', [$former]), 'A request about them still in progress.');
        $this->assertSame(1, $this->countWhere('registration_requests', 'id = ?', [$reEnrolment]));
        $this->assertSame(0, $this->countWhere('user_accounts', 'id IN (?, ?)', [$oldAccount, $witness]));
        $this->assertSame(0, $this->countWhere('registration_requests', 'id = ?', [$old]), 'Closed and old: it goes with them.');
        $this->assertSame(0, $this->countWhere('user_accounts', 'id = ?', [$refusedAccount]), 'A refused request holds nothing.');
        $this->assertSame(0, $this->countWhere('registration_requests', 'id = ?', [$refused]));

        $preview = (new RetentionPurge($this->purgeContext))->preview(new \DateTimeImmutable(self::NOW));
        $this->assertSame(3, $preview['kept_by_activity']);
        $this->assertSame(0, $preview['sampled'], 'Nobody else is left to erase.');
    }

    /**
     * PR #2107 review: the count that brings the task back within the hour
     * looks where the next pass will, after the cursor. Counted from the
     * lowest id, a first window of former members kept by a request in
     * progress hid the erasable one past it, and the backlog waited a day.
     */
    public function testFormerMembersKeptByARequestDoNotHideTheBacklogPastThem(): void
    {
        $this->purgeContext = $this->contextOn($this->pdo, [RegistrationPersonalDataProvider::class => 'registration']);
        $requests = new RegistrationRequestRepository($this->pdo, $this->encryption);
        foreach ([['DESK-1', 'Dupont', 'Léa'], ['DESK-2', 'Martin', 'Tom']] as $i => [$desk, $last, $first]) {
            $kept = $this->member($desk, $last, $first);
            $request = $this->registration($requests, "famille{$i}@example.org", '2020-01-10 10:00:00', null);
            $this->pdo->prepare('UPDATE registration_requests SET linked_member_id = ? WHERE id = ?')->execute([$kept, $request]);
        }
        $waiting = $this->member('DESK-3', 'Leroy', 'Zoé');
        $this->confirm(5);

        $first = (new RetentionPurge($this->purgeContext))->runPass(new \DateTimeImmutable(self::NOW), 1);

        $this->assertSame(0, $first['erased'], 'The first member of the batch is kept by their request.');
        $this->assertSame(1, $first['remaining'], 'The one past the kept ones is still waiting: come back soon.');
        $this->assertSame(1, $this->countWhere('members', 'id = ?', [$waiting]));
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

    /**
     * PR #1694 review: subjects refused on every pass must not keep the
     * ones after them waiting. With a batch of one, a former member whose
     * record cannot be read (refused: the preview is incomplete) took the
     * whole batch on every pass; the next pass now starts after it.
     */
    public function testASubjectRefusedOnEveryPassDoesNotKeepTheNextOnesWaiting(): void
    {
        $stuck = $this->member('DESK-1');
        $this->pdo->prepare('UPDATE member_years SET birth_date_encrypted = ? WHERE member_id = ?')->execute(['illisible', $stuck]);
        $next = $this->member('DESK-2', 'Martin', 'Tom');
        $this->confirm(5);

        $first = (new RetentionPurge($this->purgeContext))->runPass(new \DateTimeImmutable(self::NOW), 1);
        $this->assertSame(['erased' => 0, 'skipped' => 1], ['erased' => $first['erased'], 'skipped' => $first['skipped']]);

        $second = (new RetentionPurge($this->purgeContext))->runPass(new \DateTimeImmutable(self::NOW), 1);

        $this->assertSame(1, $second['erased']);
        $this->assertSame(0, $this->countWhere('members', 'id = ?', [$next]), 'The next one was reached.');
        $this->assertSame(1, $this->countWhere('members', 'id = ?', [$stuck]), 'The refused one is still refused, and kept.');

        $third = (new RetentionPurge($this->purgeContext))->runPass(new \DateTimeImmutable(self::NOW), 1);
        $this->assertSame(1, $third['skipped'], 'Wrapped round: the refused one is tried again.');
    }

    /**
     * PR #1694 review: eligibility is checked again inside each erasure's
     * transaction. A scout year imported for a selected member, or a
     * sign-in on a selected account, between the selection and the
     * erasure keeps them.
     */
    public function testASubjectThatStopsBeingEligibleAfterTheSelectionIsKept(): void
    {
        $lea = $this->member('DESK-1');
        $account = $this->oldAccount('orphelin@example.org');
        $this->confirm(5);
        $probe = function (string $query): void {
            if (str_starts_with($query, 'SELECT merged_into_member_id FROM members WHERE id = ?')) {
                // Desk imports her in the current year meanwhile.
                $this->pdo->prepare(
                    'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted) VALUES (?, ?, ?, ?)'
                )->execute([
                    (int) $this->pdo->query("SELECT id FROM members WHERE desk_id = 'DESK-1'")->fetchColumn(),
                    $this->year2034,
                    $this->encryption->encrypt('Léa', 'member_years.first_name'),
                    $this->encryption->encrypt('Dupont', 'member_years.last_name'),
                ]);
            }
            if (str_starts_with($query, 'SELECT email_encrypted FROM user_accounts WHERE id = ?')) {
                // The parent signs in meanwhile.
                $this->pdo->exec("UPDATE user_accounts SET last_login_at = '2034-09-01 20:00:00'");
            }
        };

        $result = (new RetentionPurge($this->contextOn($this->connectionThatInterleaves($probe))))
            ->runPass(new \DateTimeImmutable(self::NOW));

        $this->assertSame(['erased' => 0, 'skipped' => 2], ['erased' => $result['erased'], 'skipped' => $result['skipped']]);
        $this->assertSame(1, $this->countWhere('members', 'id = ?', [$lea]));
        $this->assertSame(1, $this->countWhere('user_accounts', 'id = ?', [$account]));
        $this->assertSame(0, $this->countWhere('privacy_erasures', '1 = 1'));
    }

    /**
     * PR #1694 review: the preview counts an account as erasable by the
     * same rule that keeps its record — a merged record's recent year keeps
     * the persistent one, and so the account its old year carries.
     */
    public function testTheAccountCountFollowsTheYearsOfAnAbsorbedRecordToo(): void
    {
        $kept = $this->memberIn('DESK-1', [$this->yearId], 'parent@example.org');
        $absorbed = $this->memberIn('DESK-9', [$this->year2034]);
        $this->merge($absorbed, $kept);
        $this->oldAccount('parent@example.org');
        $retention = $this->retention();
        $cutoff = $retention->cutoff(new \DateTimeImmutable(self::NOW), 5);

        $this->assertSame([], $retention->formerMembers($cutoff, 10), 'The absorbed record\'s recent year keeps it.');
        $this->assertSame(['members' => 0, 'accounts' => 0], $retention->counts($cutoff));
    }

    /**
     * PR #1694 review: a printable section list rendered from the roster
     * read just before an erasure can be written to the cache after it.
     * Every pass within two days of an erasure empties the cache again.
     */
    public function testAPassAfterAnErasureEmptiesTheSectionListsCacheAgain(): void
    {
        $cache = $this->storage . '/temp/section-roster';
        mkdir($cache, 0700, true);
        file_put_contents($cache . '/2026-all-late.pdf', '%PDF');

        $this->pass();
        $this->assertFileExists($cache . '/2026-all-late.pdf', 'No erasure recently: the cache is left alone.');

        $this->pdo->prepare(
            "INSERT INTO privacy_erasures (subject_kind, subject_id, subject_created_at, origin, erased_at)
             VALUES ('member', 999, '2020-01-01 00:00:00', 'retention', ?)"
        )->execute(['2034-09-01 10:00:00']);
        $this->pass();

        $this->assertFileDoesNotExist($cache . '/2026-all-late.pdf');
        $this->assertSame(0, $this->countWhere('privacy_pending_file_deletions', '1 = 1'));
    }

    /**
     * PR #1694 review: the section lists' cache is shared, so it is no
     * sampled person's: the preview's total does not grow with it, once
     * per person sampled.
     */
    public function testThePreviewTotalDoesNotCountTheSharedSectionListsCache(): void
    {
        $this->member('DESK-1');
        $this->member('DESK-2', 'Martin', 'Tom');
        $before = (new RetentionPurge($this->purgeContext))->preview(new \DateTimeImmutable(self::NOW));

        $cache = $this->storage . '/temp/section-roster';
        mkdir($cache, 0700, true);
        foreach (['a', 'b', 'c'] as $name) {
            file_put_contents($cache . "/2034-all-{$name}.pdf", '%PDF');
        }
        $after = (new RetentionPurge($this->purgeContext))->preview(new \DateTimeImmutable(self::NOW));

        $this->assertSame(2, $after['sampled']);
        $this->assertSame($before['rows_to_delete'], $after['rows_to_delete']);
    }

    /**
     * PR #1694 review: a restore from an old backup can bring back hundreds
     * of erased records. The replay takes a batch per pass, and what is
     * left is counted so the task comes back within the hour.
     */
    public function testTheReplayTakesABatchPerPassAndCountsTheRestAsLeft(): void
    {
        $restored = [];
        foreach (['DESK-1', 'DESK-2', 'DESK-3'] as $deskId) {
            $restored[] = $this->erasedThenRestored($deskId);
        }

        $results = [];
        for ($pass = 1; $pass <= 3; $pass++) {
            $result = (new RetentionPurge($this->purgeContext))->runPass(new \DateTimeImmutable(self::NOW), 1);
            $results[] = [$result['replayed'], $result['remaining']];
        }

        $this->assertSame([[1, 2], [1, 1], [1, 0]], $results, 'Unconfirmed: the replay alone keeps the task coming back.');
        $this->assertSame(0, $this->countWhere('members', 'id IN (?, ?, ?)', $restored));
    }

    /**
     * PR #1694 review: a restored record merged, before the replay, with a
     * member who was never erased resolves to both — the replay must not
     * erase the one the list does not name, whichever way the merge went.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('mergeDirections')]
    public function testAReplayNeverErasesAMemberMergedWithTheRestoredRecord(bool $restoredIsAbsorbed): void
    {
        $restored = $this->erasedThenRestored('DESK-1');
        $active = $this->member('DESK-2');
        [$absorbed, $kept] = $restoredIsAbsorbed ? [$restored, $active] : [$active, $restored];
        $this->pdo->prepare('UPDATE members SET merged_into_member_id = ? WHERE id = ?')->execute([$kept, $absorbed]);

        $result = (new RetentionPurge($this->purgeContext))->runPass(new \DateTimeImmutable(self::NOW));

        $this->assertSame([0, 1], [$result['replayed'], $result['skipped']]);
        $this->assertSame(2, $this->countWhere('members', 'id IN (?, ?)', [$restored, $active]), 'Neither record is erased.');
        $this->assertGreaterThan(0, $this->countWhere('member_years', 'member_id = ?', [$active]), 'The active member keeps her years.');
    }

    /** @return array<string, array{bool}> */
    public static function mergeDirections(): array
    {
        return ['the restored record was absorbed' => [true], 'the restored record absorbed the other' => [false]];
    }

    /**
     * PR #1694 review: an erasure leaves one raw row per person in the
     * statistics until the pass settles them; a pass that fails after its
     * erasures settles them all the same.
     */
    public function testAPassThatFailsStillSettlesTheStatisticsOfThoseItErased(): void
    {
        $this->erasedThenRestored('DESK-1');
        $this->assertGreaterThan(0, $this->countWhere('privacy_statistics', 'settled = 0 AND dim1 IS NOT NULL'));
        $this->pdo->exec('RENAME TABLE privacy_pending_file_deletions TO privacy_pending_file_deletions_away');

        try {
            (new RetentionPurge($this->purgeContext))->runPass(new \DateTimeImmutable(self::NOW));
            $this->fail('The pass was expected to fail on the missing table.');
        } catch (\PDOException) {
            // Expected: the file queue is gone.
        } finally {
            $this->pdo->exec('RENAME TABLE privacy_pending_file_deletions_away TO privacy_pending_file_deletions');
        }

        $this->assertSame(0, $this->countWhere('privacy_statistics', 'settled = 0 AND dim1 IS NOT NULL'));
    }

    /** PR #1694 review: a replayed record refused on every pass does not keep the next ones waiting. */
    public function testAReplayRefusedOnEveryPassDoesNotKeepTheNextOnesWaiting(): void
    {
        $stuck = $this->erasedThenRestored('DESK-1');
        $this->pdo->prepare('UPDATE member_years SET birth_date_encrypted = ? WHERE member_id = ?')->execute(['illisible', $stuck]);
        $next = $this->erasedThenRestored('DESK-2');

        $first = (new RetentionPurge($this->purgeContext))->runPass(new \DateTimeImmutable(self::NOW), 1);
        $this->assertSame([0, 1, 2], [$first['replayed'], $first['skipped'], $first['remaining']]);

        $second = (new RetentionPurge($this->purgeContext))->runPass(new \DateTimeImmutable(self::NOW), 1);
        $this->assertSame([1, 0, 1], [$second['replayed'], $second['skipped'], $second['remaining']]);
        $this->assertSame(0, $this->countWhere('members', 'id = ?', [$next]), 'The next one was reached.');

        $third = (new RetentionPurge($this->purgeContext))->runPass(new \DateTimeImmutable(self::NOW), 1);
        $this->assertSame(1, $third['skipped'], 'Wrapped round: the refused one is tried again.');
        $this->assertSame(1, $this->countWhere('members', 'id = ?', [$stuck]));
    }

    /**
     * PR #1694 review: once the eligibility is checked again inside the
     * erasure's transaction, a scout year another connection imports for
     * that member before the commit waits for it — it cannot make the
     * member current while she is being erased as a former one.
     */
    public function testAScoutYearImportedAfterTheRecheckWaitsForTheCommit(): void
    {
        $lea = $this->member('DESK-1');
        $this->confirm(5);
        $other = self::productionEngineConnection((string) $this->pdo->query('SELECT DATABASE()')->fetchColumn())->getPdo();
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $first = $this->encryption->encrypt('Léa', 'member_years.first_name');
        $last = $this->encryption->encrypt('Dupont', 'member_years.last_name');
        $year = $this->year2034;
        $outcome = 'not run';
        InterleavingDataProvider::$whileErasing = static function () use ($other, $lea, $year, $first, $last, &$outcome): void {
            try {
                $other->prepare(
                    'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted) VALUES (?, ?, ?, ?)'
                )->execute([$lea, $year, $first, $last]);
                $outcome = 'written';
            } catch (\PDOException $e) {
                $outcome = 'waited: ' . ($e->errorInfo[1] ?? '?');
            }
        };

        $result = (new RetentionPurge($this->contextOn($this->pdo, [InterleavingDataProvider::class => 'm_interleaving'])))
            ->runPass(new \DateTimeImmutable(self::NOW));

        $this->assertSame('waited: 1205', $outcome, 'The import waits for the commit (lock wait timeout).');
        $this->assertSame(1, $result['erased']);
        $this->assertSame(0, $this->countWhere('members', 'id = ?', [$lea]));
        $this->assertSame(0, $this->countWhere('member_years', 'member_id = ?', [$lea]), 'No year landed on a record erased as former.');
    }

    public function testRequestsClosedMoreThanThreeYearsAgoAreErasedWhateverTheConfirmation(): void
    {
        $requests = new PrivacyRequestRepository($this->pdo, $this->encryption);
        $old = $this->privacyRequest($requests, '2031-09-01 02:59:59');
        $requests->addNote($old, 'Note', new \DateTimeImmutable('2031-09-01'));
        $recent = $this->privacyRequest($requests, '2031-09-02 03:00:01');
        $open = $this->privacyRequest($requests, null);

        $result = $this->pass();

        $this->assertFalse($result['confirmed'], 'The former members\' duration was never confirmed.');
        $this->assertSame(0, $this->countWhere('privacy_requests', 'id = ?', [$old]));
        $this->assertSame(0, $this->countWhere('privacy_request_notes', 'request_id = ?', [$old]));
        $this->assertSame(2, $this->countWhere('privacy_requests', 'id IN (?, ?)', [$recent, $open]), 'Within three years, or open.');
        $statement = $this->pdo->prepare('SELECT context FROM event_log WHERE event_type = ?');
        $statement->execute(['privacy_requests_purged']);
        $this->assertSame([['purged' => 1]], array_map(
            static fn (string $context): mixed => json_decode($context, true),
            $statement->fetchAll(\PDO::FETCH_COLUMN)
        ));

        $this->pass();
        $this->assertSame(1, $this->countWhere('event_log', "event_type = 'privacy_requests_purged'"), 'Nothing to purge, nothing journaled.');
    }

    public function testTheAttentionPointNamesWhatIsWaiting(): void
    {
        $this->oldAccount('orphelin@example.org');
        $points = (new RetentionAttentionProvider($this->retention(), new \DateTimeImmutable(self::NOW)))->collect($this->yearId);

        $this->assertCount(1, $points);
        $this->assertStringContainsString('comptes d\'accès inutilisés', $points[0]->why);
        $this->assertStringNotContainsString('année scoute', $points[0]->why, 'An account has no scout year.');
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

    /** @param array<class-string, string> $providers the modules' fixtures, class => module id */
    private function contextOn(\PDO $pdo, array $providers = []): TaskContext
    {
        $entries = [];
        foreach ($providers as $class => $moduleId) {
            $entries[] = new ModulePrivacyEntry($moduleId, ucfirst($moduleId), true, null, $class);
        }

        return new TaskContext(
            Connection::withPdo($pdo),
            $this->encryption,
            $this->createStub(MailService::class),
            new JournalService(new JournalRepository($pdo)),
            new SettingService(new SettingRepository($pdo)),
            new UserAccountRepository($pdo, $this->encryption),
            $this->storage,
            privacySource: new class ($entries) implements ModulePrivacySource {
                /** @param list<ModulePrivacyEntry> $entries */
                public function __construct(private readonly array $entries)
                {
                }

                public function modulePrivacyEntries(): array
                {
                    return $this->entries;
                }
            }
        );
    }

    /** A connection that runs $probe with each query it prepares, before preparing it. */
    private function connectionThatInterleaves(\Closure $probe): \PDO
    {
        $credentials = self::productionEngineCredentials();
        $database = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();

        return new class (
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $credentials['host'], $credentials['port'], $database),
            $credentials['user'],
            $credentials['password'],
            $probe
        ) extends \PDO {
            public function __construct(string $dsn, string $user, string $password, private \Closure $probe)
            {
                parent::__construct($dsn, $user, $password, [
                    \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                    \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                    \PDO::ATTR_EMULATE_PREPARES => false,
                ]);
            }

            /** @param array<int, mixed> $options */
            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                ($this->probe)($query);

                return parent::prepare($query, $options);
            }
        };
    }

    /** A former member erased, then brought back as a restore would: the same id, the same creation stamp. */
    private function erasedThenRestored(string $deskId): int
    {
        $id = $this->member($deskId);
        $created = (string) $this->pdo->query("SELECT created_at FROM members WHERE id = {$id}")->fetchColumn();
        $this->purgeContext->privacy()->erase(
            new PrivacySubject([$id]),
            new ErasureContext(ErasureOrigin::Retention, new \DateTimeImmutable(self::NOW))
        );
        $this->pdo->prepare('INSERT INTO members (id, desk_id, created_at) VALUES (?, ?, ?)')->execute([$id, $deskId, $created]);
        $this->pdo->prepare('INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted) VALUES (?, ?, ?, ?)')
            ->execute([
                $id,
                $this->year2034,
                $this->encryption->encrypt('Léa', 'member_years.first_name'),
                $this->encryption->encrypt('Dupont', 'member_years.last_name'),
            ]);

        return $id;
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

    /** A request about an address, closed at $closedAt (null: still open); its id. */
    private function privacyRequest(PrivacyRequestRepository $requests, ?string $closedAt): int
    {
        $id = $requests->create([
            'type' => PrivacyRequestType::Access,
            'subject_kind' => PrivacyRequestSubjectKind::Email,
            'subject_member_id' => null,
            'subject_user_account_id' => null,
            'subject_email' => 'x@example.org',
            'subject_label' => 'x@example.org',
            'requester' => '',
            'details' => 'Contenu',
            'received_on' => new \DateTimeImmutable('2031-07-01'),
            'extension_notified_on' => null,
        ], new \DateTimeImmutable('2031-07-01'));
        if ($closedAt !== null) {
            $this->pdo->prepare("UPDATE privacy_requests SET status = 'completed', closed_at = ? WHERE id = ?")->execute([$closedAt, $id]);
        }

        return $id;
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

    /** A registration request filed from $email at $receivedAt, closed in $finalStatus (null: in progress). */
    private function registration(RegistrationRequestRepository $requests, string $email, string $receivedAt, ?string $finalStatus): int
    {
        $id = $requests->create($this->yearId, [
            'parent_name' => 'Parent', 'child_last_name' => 'Dupont', 'child_first_name' => 'Zoé',
            'gender' => 'F', 'birth_date' => '2028-01-01', 'street' => 'Rue du Bois', 'number' => '1',
            'postal_code' => '1340', 'city' => 'Ottignies', 'email' => $email,
            'phone1' => '0470 00 00 00', 'phone2' => null, 'remarks' => null,
        ], null, [])['id'];
        $this->pdo->prepare('UPDATE registration_requests SET received_at = ?, status = ?, final_at = ? WHERE id = ?')
            ->execute([$receivedAt, $finalStatus ?? 'pending', $finalStatus === null ? null : $receivedAt, $id]);

        return $id;
    }

    private function oldAccount(string $email, bool $superAdmin = false, ?string $lastLogin = null): int
    {
        $id = $this->account($email);
        $this->pdo->prepare("UPDATE user_accounts SET created_at = '2020-01-01 00:00:00', is_super_admin = ?, last_login_at = ? WHERE id = ?")
            ->execute([$superAdmin ? 1 : 0, $lastLogin, $id]);

        return $id;
    }
}
