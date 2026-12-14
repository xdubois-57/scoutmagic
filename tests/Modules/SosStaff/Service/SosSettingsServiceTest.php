<?php

declare(strict_types=1);

namespace Tests\Modules\SosStaff\Service;

use Core\Badge\MemberBadgeRepository;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Import\MemberYearRepository;
use Core\Member\MemberProfile;
use Core\Member\SectionService;
use Core\Member\UnitStaffSectionService;
use Core\Module\SectionResponsableProvider;
use Core\Security\EncryptionService;
use Modules\SosStaff\Repository\ExcludedSectionRepository;
use Modules\SosStaff\Repository\SosSettingsRepository;
use Modules\SosStaff\Service\SosException;
use Modules\SosStaff\Service\SosSettingsService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\SosStaff\SosStaffTestHelper;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class SosSettingsServiceTest extends TestCase
{
    private \PDO $pdo;
    private SosSettingsService $service;
    private EncryptionService $encryption;
    private UnitStaffSectionService $unitStaffSectionService;
    private SectionService $sectionService;
    private MemberYearRepository $memberYearRepository;
    private SettingService $settingService;
    private int $scoutYearId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        SosStaffTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $connection = Connection::withPdo($this->pdo);

        $memberBadgeRepository = new MemberBadgeRepository($this->pdo);
        $this->sectionService = new SectionService(
    new SectionRepository($connection),
    new MemberProfileRepository($connection, $this->encryption, $memberBadgeRepository)
);
        $this->memberYearRepository = new MemberYearRepository($this->pdo);
        $this->unitStaffSectionService = new UnitStaffSectionService(new \Core\Member\Repository\UnitStaffSectionRepository($this->pdo));
        $this->settingService = new SettingService(new SettingRepository($this->pdo));
        $this->settingService->register('transition_hour', '10:00', 'text', 'Heure', 'desc', 'sos_staff');
        $this->settingService->register('email_notifications_enabled', '1', 'boolean', 'Emails', 'desc', 'sos_staff');

        $this->service = $this->buildService(null);

        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date) VALUES ('2025-2026', '2025-09-01', '2026-08-31')");
        $this->scoutYearId = (int) $this->pdo->lastInsertId();
    }

    private function buildService(?SectionResponsableProvider $sectionResponsableProvider): SosSettingsService
    {
        return new SosSettingsService(
            new ExcludedSectionRepository($this->pdo),
            new SosSettingsRepository($this->pdo),
            $this->sectionService,
            $this->memberYearRepository,
            $this->unitStaffSectionService,
            $this->settingService,
            $sectionResponsableProvider
        );
    }

    /**
     * A stub of the core hook the trombinoscope module implements — what
     * the composition root wires in. Answering with a fixed profile is
     * exactly the hook's contract (THE designated responsable, or null),
     * so the test needs no trombinoscope tables at all anymore.
     */
    private function providerReturning(?MemberProfile $profile): SectionResponsableProvider
    {
        return new class ($profile) implements SectionResponsableProvider {
            public function __construct(private readonly ?MemberProfile $profile)
            {
            }

            public function getResponsable(int $sectionId, int $scoutYearId): ?MemberProfile
            {
                return $this->profile;
            }

            public function getResponsables(array $sectionIds, int $scoutYearId): array
            {
                $byId = [];
                foreach ($sectionIds as $id) {
                    $byId[$id] = $this->getResponsable($id, $scoutYearId);
                }

                return $byId;
            }
        };
    }

    /**
     * The real MemberProfile for a member created by the helpers below —
     * hydrated through the same SectionService path production uses, so
     * the profile carries the member's true memberId and mobile.
     */
    private function profileFor(int $memberId): MemberProfile
    {
        $memberYear = $this->memberYearRepository->findByMemberAndYear($memberId, $this->scoutYearId);
        $this->assertNotNull($memberYear);
        $profile = $this->sectionService->hydrateMemberProfile($memberYear['id']);
        $this->assertNotNull($profile);
        return $profile;
    }

    private function createSection(string $deskCode, int $branchSortOrder = 10): int
    {
        $stmt = $this->pdo->prepare('INSERT INTO age_branches (desk_code, label, sort_order) VALUES (?, ?, ?)');
        $stmt->execute([$deskCode, $deskCode, $branchSortOrder]);
        $branchId = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare('INSERT INTO sections (desk_code, age_branch_id, name) VALUES (?, ?, ?)');
        $stmt->execute([$deskCode, $branchId, $deskCode]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return int member_id (persistent identity)
     */
    private function createStaffduMember(
        string $totem,
        ?string $mobile,
        string $firstName = 'Jean',
        string $lastName = 'Dupont'
    ): int
    {
        $staffduId = $this->unitStaffSectionService->ensureSection();

        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('DESK_" . uniqid() . "')");
        $memberId = (int) $this->pdo->lastInsertId();

        $stmt = $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, totem_encrypted, mobile_encrypted)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $memberId, $this->scoutYearId,
            $this->encryption->encrypt($firstName, 'member_years.first_name'),
            $this->encryption->encrypt($lastName, 'member_years.last_name'),
            $this->encryption->encrypt($totem, 'member_years.totem'),
            $mobile !== null ? $this->encryption->encrypt($mobile, 'member_years.mobile') : null,
        ]);
        $memberYearId = (int) $this->pdo->lastInsertId();

        $this->pdo->exec("INSERT OR IGNORE INTO functions (desk_code, label, role, confirmed) VALUES ('CU', 'Chef Unité', 'admin', 1)");
        $functionId = (int) $this->pdo->query("SELECT id FROM functions WHERE desk_code = 'CU'")->fetchColumn();

        $stmt = $this->pdo->prepare(
            'INSERT INTO member_functions (member_year_id, function_id, section_id, is_main_function) VALUES (?, ?, ?, 1)'
        );
        $stmt->execute([$memberYearId, $functionId, $staffduId]);

        return $memberId;
    }

    public function testGetExcludedSectionIdsAlwaysIncludesStaffdu(): void
    {
        $staffduId = $this->unitStaffSectionService->ensureSection();

        $excluded = $this->service->getExcludedSectionIds();

        $this->assertContains($staffduId, $excluded);
    }

    public function testUpdateExcludedSectionsPersistsNonStaffduSections(): void
    {
        $sectionA = $this->createSection('ROU01');

        $this->service->updateExcludedSections([$sectionA]);

        $excluded = $this->service->getExcludedSectionIds();
        $this->assertContains($sectionA, $excluded);
    }

    public function testUpdateExcludedSectionsCannotRemoveStaffduFromResult(): void
    {
        $staffduId = $this->unitStaffSectionService->ensureSection();

        // Attempt to submit only STAFFDU (as if trying to "deselect" it —
        // it's still forced back in by getExcludedSectionIds() regardless).
        $this->service->updateExcludedSections([$staffduId]);

        $this->assertContains($staffduId, $this->service->getExcludedSectionIds());
    }

    public function testGetExcludedSectionIdsSeedsCoreBranchesAsIncludedByDefault(): void
    {
        $baladins = $this->createSection('BAL01', 10);

        $excluded = $this->service->getExcludedSectionIds();

        $this->assertNotContains($baladins, $excluded);
    }

    public function testGetExcludedSectionIdsSeedsOtherBranchesAsExcludedByDefault(): void
    {
        $route = $this->createSection('ROU01', 60);

        $excluded = $this->service->getExcludedSectionIds();

        $this->assertContains($route, $excluded);
    }

    public function testDefaultSeedingRunsOnlyOnceAndNeverOverwritesAnExplicitChoice(): void
    {
        $route = $this->createSection('ROU01', 60);

        // First read seeds defaults — Route is excluded.
        $this->assertContains($route, $this->service->getExcludedSectionIds());

        // Admin explicitly re-includes everything.
        $this->service->updateExcludedSections([]);
        $this->assertNotContains($route, $this->service->getExcludedSectionIds());

        // A later read must not re-run the seeding and re-exclude Route.
        $this->assertNotContains($route, $this->service->getExcludedSectionIds());
    }

    public function testGetStaffOptionsListsMembersWithMobile(): void
    {
        $this->createStaffduMember('Akela', '+32470000001');

        $options = $this->service->getStaffOptions($this->scoutYearId);

        $this->assertCount(1, $options);
        $this->assertSame('Akela (Jean Dupont)', $options[0]['label']);
        $this->assertSame('+32470000001', $options[0]['mobile']);
    }

    public function testStaffLabelsDistinguishSharedTotemsAndKeepTheCommonSectionTotemFormat(): void
    {
        $first = $this->createStaffduMember('Fennec', '+32470000001');
        $second = $this->createStaffduMember('Fennec', '+32470000002', 'Pierre', 'Martin');
        $withoutTotem = $this->createStaffduMember('', '+32470000003', 'Élie', 'Wathelet');
        $memberYear = $this->memberYearRepository->findByMemberAndYear($first, $this->scoutYearId);
        $stmt = $this->pdo->prepare(
            'INSERT INTO member_section_totems (member_year_id, section_id, totem_encrypted) VALUES (?, ?, ?)'
        );
        $stmt->execute([
            $memberYear['id'], $this->unitStaffSectionService->ensureSection(),
            $this->encryption->encrypt('Akela', 'member_section_totems.totem'),
        ]);

        $labels = array_column($this->service->getStaffOptions($this->scoutYearId), 'label', 'member_id');
        ksort($labels);
        $this->assertSame([
            $first => 'Fennec – Akela (Jean Dupont)',
            $second => 'Fennec (Pierre Martin)',
            $withoutTotem => 'Élie Wathelet',
        ], $labels);
        foreach ($labels as $memberId => $label) {
            $this->assertSame($label, $this->service->labelForMember($memberId, $this->scoutYearId));
        }
    }

    public function testGetStaffOptionsExcludesMembersWithoutMobile(): void
    {
        $this->createStaffduMember('Akela', null);

        $options = $this->service->getStaffOptions($this->scoutYearId);

        $this->assertSame([], $options);
    }

    public function testGetDefaultNumberReturnsNullWhenNothingConfiguredAndNoRoster(): void
    {
        $this->assertNull($this->service->getDefaultNumber($this->scoutYearId));
    }

    public function testGetDefaultNumberResolvesLiveMobileForSelectedMember(): void
    {
        $memberId = $this->createStaffduMember('Akela', '+32470000001');

        $this->service->setDefaultNumberFromMember($memberId);

        $this->assertSame('+32470000001', $this->service->getDefaultNumber($this->scoutYearId));
    }

    public function testGetDefaultNumberReturnsNullWhenSelectedMemberHasNoRowThisYear(): void
    {
        $memberId = $this->createStaffduMember('Akela', '+32470000001');
        $this->service->setDefaultNumberFromMember($memberId);

        $this->assertNull($this->service->getDefaultNumber(999999));
    }

    public function testGetDefaultNumberAutoResolvesToFirstRosterMemberWhenNoExplicitChoice(): void
    {
        $memberId = $this->createStaffduMember('Akela', '+32470000001');

        // No setDefaultNumberFromMember() call — the module invariant is
        // "there is always a default number", so this must still resolve.
        $this->assertSame('+32470000001', $this->service->getDefaultNumber($this->scoutYearId));
        $this->assertSame($memberId, $this->service->resolveDefaultNumberMemberId($this->scoutYearId));
    }

    public function testResolveDefaultNumberMemberIdExplicitChoiceWinsOverAutoResolution(): void
    {
        $akela = $this->createStaffduMember('Akela', '+32470000001');
        $baloo = $this->createStaffduMember('Baloo', '+32470000002');

        $this->service->setDefaultNumberFromMember($baloo);

        $this->assertSame($baloo, $this->service->resolveDefaultNumberMemberId($this->scoutYearId));
        $this->assertNotSame($akela, $this->service->resolveDefaultNumberMemberId($this->scoutYearId));
    }

    /**
     * Issue #1125: the default number a chef d'unité chose follows its
     * holder out of the Staff d'U — the line falls back as if nothing had
     * been chosen, and the stale choice is reported, not silently kept.
     */
    public function testAChosenDefaultWhoLeftTheStaffDUIsSetAsideForTheFallback(): void
    {
        $akela = $this->createStaffduMember('Akela', '+32470000001');
        $baloo = $this->createStaffduMember('Baloo', '+32470000002');
        $this->service->setDefaultNumberFromMember($baloo);
        // Baloo stays in the unit, as an animateur of another section.
        $this->pdo->prepare(
            'UPDATE member_functions SET section_id = ? WHERE member_year_id IN '
            . '(SELECT id FROM member_years WHERE member_id = ?)'
        )->execute([$this->createSection('LOU01'), $baloo]);

        $this->assertSame($akela, $this->service->resolveDefaultNumberMemberId($this->scoutYearId));
        $this->assertSame('+32470000001', $this->service->getDefaultNumber($this->scoutYearId));
        $this->assertSame($baloo, $this->service->staleDefaultNumberMemberId($this->scoutYearId));
    }

    public function testAChosenDefaultWithNoRowThisYearFallsBackInsteadOfLeavingNoNumber(): void
    {
        $akela = $this->createStaffduMember('Akela', '+32470000001');
        $baloo = $this->createStaffduMember('Baloo', '+32470000002');
        $this->service->setDefaultNumberFromMember($baloo);
        $this->pdo->prepare('DELETE FROM member_functions WHERE member_year_id IN (SELECT id FROM member_years WHERE member_id = ?)')
            ->execute([$baloo]);
        $this->pdo->prepare('DELETE FROM member_years WHERE member_id = ?')->execute([$baloo]);

        $this->assertSame($akela, $this->service->resolveDefaultNumberMemberId($this->scoutYearId));
        $this->assertSame('+32470000001', $this->service->getDefaultNumber($this->scoutYearId));
        $this->assertSame($baloo, $this->service->staleDefaultNumberMemberId($this->scoutYearId));
    }

    public function testAChoiceThatStillHoldsIsNotStale(): void
    {
        $this->createStaffduMember('Akela', '+32470000001');
        $this->assertNull($this->service->staleDefaultNumberMemberId($this->scoutYearId), 'no choice at all');

        $baloo = $this->createStaffduMember('Baloo', '+32470000002');
        $this->service->setDefaultNumberFromMember($baloo);

        $this->assertNull($this->service->staleDefaultNumberMemberId($this->scoutYearId));
        $this->assertSame($baloo, $this->service->resolveDefaultNumberMemberId($this->scoutYearId));
    }

    /**
     * Issue #1125: a Desk GSM that is no phone number keeps its holder out
     * of the default number, and names them — but in the duty roster, whose
     * whole-month save would otherwise delete their recorded duties (review
     * of #1194).
     */
    public function testAnUnusableGsmIsKeptOffTheDefaultNumberButNotOffTheRoster(): void
    {
        $akela = $this->createStaffduMember('Akela', '0470 12 34 56');
        $baloo = $this->createStaffduMember('Baloo', '0470 12 34');

        $this->assertSame(
            [$akela],
            array_column($this->service->getDefaultNumberOptions($this->scoutYearId), 'member_id')
        );
        $this->assertSame(
            [$akela, $baloo],
            array_column($this->service->getStaffOptions($this->scoutYearId), 'member_id')
        );
        $this->assertSame(
            [$baloo],
            array_column($this->service->getStaffWithUnusableMobile($this->scoutYearId), 'member_id')
        );
    }

    public function testAChosenDefaultWhoseGsmBecameUnusableIsStale(): void
    {
        $akela = $this->createStaffduMember('Akela', '+32470000001');
        $baloo = $this->createStaffduMember('Baloo', '+32470000002');
        $this->service->setDefaultNumberFromMember($baloo);
        $this->pdo->prepare('UPDATE member_years SET mobile_encrypted = ? WHERE member_id = ?')
            ->execute([$this->encryption->encrypt('0470', 'member_years.mobile'), $baloo]);

        $this->assertSame($akela, $this->service->resolveDefaultNumberMemberId($this->scoutYearId));
        $this->assertSame($baloo, $this->service->staleDefaultNumberMemberId($this->scoutYearId));
    }

    public function testResolveDefaultNumberMemberIdPrefersSectionResponsableOverFirstRosterMember(): void
    {
        $first = $this->createStaffduMember('Akela', '+32470000001');
        $responsable = $this->createStaffduMember('Baloo', '+32470000002');

        $service = $this->buildService($this->providerReturning($this->profileFor($responsable)));

        $this->assertSame($responsable, $service->resolveDefaultNumberMemberId($this->scoutYearId));
        $this->assertNotSame($first, $service->resolveDefaultNumberMemberId($this->scoutYearId));
    }

    public function testResolveDefaultNumberMemberIdFallsBackToRosterWhenResponsableHasNoMobile(): void
    {
        $first = $this->createStaffduMember('Akela', '+32470000001');
        $responsable = $this->createStaffduMember('Baloo', null);

        // The hook designates ONE responsable per section — there is no
        // second lead to try, so a responsable without a reachable mobile
        // falls straight through to the first roster member with one.
        $service = $this->buildService($this->providerReturning($this->profileFor($responsable)));

        $this->assertSame($first, $service->resolveDefaultNumberMemberId($this->scoutYearId));
    }

    public function testResolveDefaultNumberMemberIdFallsBackToRosterWhenNoResponsableIsDesignated(): void
    {
        $first = $this->createStaffduMember('Akela', '+32470000001');

        $service = $this->buildService($this->providerReturning(null));

        $this->assertSame($first, $service->resolveDefaultNumberMemberId($this->scoutYearId));
    }

    public function testLabelForMemberReturnsDisplayName(): void
    {
        $memberId = $this->createStaffduMember('Akela', '+32470000001');

        $this->assertSame('Akela (Jean Dupont)', $this->service->labelForMember($memberId, $this->scoutYearId));
    }

    public function testLabelForMemberReturnsNullWhenNoRowForThatYear(): void
    {
        $memberId = $this->createStaffduMember('Akela', '+32470000001');

        $this->assertNull($this->service->labelForMember($memberId, 999999));
    }

    public function testGetTransitionHourReturnsRegisteredDefault(): void
    {
        $this->assertSame('10:00', $this->service->getTransitionHour());
    }

    public function testSetTransitionHourRejectsInvalidFormat(): void
    {
        $this->expectException(SosException::class);
        $this->service->setTransitionHour('25:99');
    }

    /**
     * Issue #1520: a stored hour that is no HH:MM hour — the generic
     * settings page used to accept any text — is read as the default hour,
     * and said so, instead of making every transition and check throw.
     */
    public function testAStoredHourThatIsNoHourIsReadAsTheDefaultAndReported(): void
    {
        $this->settingService->setInternal('transition_hour', '10h', 'sos_staff');

        $this->assertSame('10:00', $this->service->getTransitionHour());
        $this->assertSame('10h', $this->service->invalidStoredTransitionHour());

        $this->service->setTransitionHour('09:30');
        $this->assertSame('09:30', $this->service->getTransitionHour());
        $this->assertNull($this->service->invalidStoredTransitionHour());

        // `$` would let a final newline through, and every `{date} {hour}:00`
        // built from it would throw.
        $this->settingService->setInternal('transition_hour', "10:30\n", 'sos_staff');
        $this->assertSame('10:00', $this->service->getTransitionHour());
    }

    /**
     * …and the generic settings page refuses it in the first place: the
     * manifest declares the same HH:MM rule setTransitionHour() applies.
     */
    public function testTheGenericSettingsPageRefusesAnHourThatIsNoHour(): void
    {
        $manifest = \Core\Module\ModuleManifest::fromFile(dirname(__DIR__, 4) . '/modules/sos_staff/module.json');
        $settings = new SettingService(new SettingRepository(DatabaseTestHelper::createTestDatabase()));
        foreach ($manifest->settings as $setting) {
            $settings->register(
                $setting['key'],
                $setting['default_value'],
                $setting['type'],
                $setting['label'],
                $setting['description'],
                'sos_staff',
                $setting['validation_regex'],
                null,
                $setting['editable']
            );
        }

        foreach (['10h', '25:00', '9:30', '10:60', '10:00 ', "10:00\n"] as $notAnHour) {
            try {
                $settings->set('transition_hour', $notAnHour, 'sos_staff');
                $this->fail("« {$notAnHour} » was accepted");
            } catch (\Core\Config\SettingException) {
                $this->assertSame('10:00', $settings->get('transition_hour', 'sos_staff'));
            }
        }
        $settings->set('transition_hour', '23:59', 'sos_staff');
        $this->assertSame('23:59', $settings->get('transition_hour', 'sos_staff'));
    }

    public function testSetTransitionHourPersistsValidValue(): void
    {
        $this->service->setTransitionHour('08:30');

        $this->assertSame('08:30', $this->service->getTransitionHour());
    }

    public function testEmailNotificationsDefaultToEnabled(): void
    {
        $this->assertTrue($this->service->isEmailNotificationsEnabled());
    }

    public function testSetEmailNotificationsEnabledPersistsFalse(): void
    {
        $this->service->setEmailNotificationsEnabled(false);

        $this->assertFalse($this->service->isEmailNotificationsEnabled());
    }

    /** #718 § C point 9: a failed redirect is kept until one succeeds. */
    public function testTheLastRedirectFailureIsKeptUntilASuccess(): void
    {
        $this->settingService->register(
            'redirect_last_failure_at', '', 'text', 'Échec', 'desc', 'sos_staff', null, null, false
        );
        $this->assertNull($this->service->lastRedirectFailureAt());

        $this->service->recordRedirectOutcome(true, new \DateTimeImmutable('2026-10-18 10:00:00'));
        $this->assertSame('2026-10-18 10:00', $this->service->lastRedirectFailureAt()?->format('Y-m-d H:i'));

        $this->service->recordRedirectOutcome(false, new \DateTimeImmutable('2026-10-18 11:00:00'));
        $this->assertNull($this->service->lastRedirectFailureAt());
    }

    /** Issue #1260: who is on duty but cannot be reached, kept until it is no longer true. */
    public function testTheUnreachablePersonOnDutyIsKeptUntilCleared(): void
    {
        $this->settingService->register(
            'redirect_unreachable_member_id', '', 'text', 'GSM', 'desc', 'sos_staff', null, null, false
        );
        $this->assertNull($this->service->unreachablePlannedMemberId());

        $this->service->recordUnreachablePlannedMember(42);
        $this->assertSame(42, $this->service->unreachablePlannedMemberId());

        $this->service->recordUnreachablePlannedMember(null);
        $this->assertNull($this->service->unreachablePlannedMemberId());
    }

    public function testAMissingUnreachableSettingRowDoesNotThrow(): void
    {
        $this->service->recordUnreachablePlannedMember(42);

        $this->assertNull($this->service->unreachablePlannedMemberId());
    }

    /** The bookkeeping never masks the failure it records. */
    public function testAMissingSettingRowDoesNotThrow(): void
    {
        $this->service->recordRedirectOutcome(true, new \DateTimeImmutable('2026-10-18 10:00:00'));

        $this->assertNull($this->service->lastRedirectFailureAt());
    }
}
