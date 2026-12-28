<?php

declare(strict_types=1);

namespace Tests\Modules\Registration\Service;

use Core\Badge\MemberBadgeRepository;
use Core\Database\Connection;
use Core\Member\AddressNormalizer;
use Core\Member\SectionService;
use Core\Security\EncryptionService;
use Modules\Registration\Repository\AgeBracketRepository;
use Modules\Registration\Repository\RegistrationRequestRepository;
use Modules\Registration\Repository\SectionTransferRepository;
use Modules\Registration\Service\ForecastService;
use Modules\Registration\Service\PassageService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Registration\RegistrationTestHelper;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;

/**
 * "Prévisions" page's domain logic: the four apports (real Desk data for
 * the target year, continuing animés projected forward, branch changes,
 * accepted new registrations) combine into one headcount without double
 * counting, "non attribués" is tracked separately but still counted in the
 * unit total, and the section/unassigned totals always reconcile.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class ForecastServiceTest extends TestCase
{
    private \PDO $pdo;
    private ForecastService $service;
    private RegistrationRequestRepository $requestRepository;
    private SectionTransferRepository $transferRepository;
    private EncryptionService $encryption;
    private int $currentYearId;
    private int $targetYearId;
    private int $louveteauxBranchId;
    private int $eclaireursBranchId;
    private int $louveteauxSectionId;
    private int $eclaireursSectionId;
    private int $baladinsSectionId;
    private int $pionniersSectionId;
    private int $eclaireursHiddenSectionId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RegistrationTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        $this->currentYearId = RegistrationTestHelper::insertScoutYear($this->pdo, '2026-2027', '2026-09-01', '2027-08-31');
        $this->targetYearId = RegistrationTestHelper::insertScoutYear($this->pdo, '2027-2028', '2027-09-01', '2028-08-31');

        $baladinsBranchId = RegistrationTestHelper::insertAgeBranch($this->pdo, 'BALA', 'Baladins', 10);
        $this->louveteauxBranchId = RegistrationTestHelper::insertAgeBranch($this->pdo, 'LOUV', 'Louveteaux', 20);
        $this->eclaireursBranchId = RegistrationTestHelper::insertAgeBranch($this->pdo, 'ECLA', 'Éclaireurs', 30);
        $pionniersBranchId = RegistrationTestHelper::insertAgeBranch($this->pdo, 'PION', 'Pionniers', 40);

        $ageBracketRepository = new AgeBracketRepository($this->pdo);

        $this->baladinsSectionId = $this->createSection('BALA1', $baladinsBranchId, 'Baladins A');
        $this->louveteauxSectionId = $this->createSection('LOUV1', $this->louveteauxBranchId, 'Louveteaux A');
        $this->eclaireursSectionId = $this->createSection('ECLA1', $this->eclaireursBranchId, 'Éclaireurs A');
        // Hidden but ACTIVE — the admin's own visibility toggle. Still a
        // perfectly assignable Passage destination.
        $this->eclaireursHiddenSectionId = $this->createSection('ECLA2', $this->eclaireursBranchId, 'Éclaireurs B', false);
        $this->pionniersSectionId = $this->createSection('PION1', $pionniersBranchId, 'Pionniers A');

        $connection = Connection::withPdo($this->pdo);
        $sectionService = new SectionService(
    new SectionRepository($connection),
    new MemberProfileRepository($connection, $this->encryption, new MemberBadgeRepository($this->pdo))
);
        $this->transferRepository = new SectionTransferRepository($this->pdo);
        $this->requestRepository = new RegistrationRequestRepository($this->pdo, $this->encryption);

        $passageService = new PassageService(
            new \Modules\Registration\Repository\PassageRosterRepository($this->pdo, $this->encryption), $this->encryption, $sectionService, $this->transferRepository, $this->requestRepository, $ageBracketRepository
        );

        $this->service = new ForecastService(new \Modules\Registration\Repository\PassageRosterRepository($this->pdo, $this->encryption), $this->encryption, $sectionService, $passageService);
    }

    private function createSection(string $deskCode, int $branchId, string $name, bool $visible = true): int
    {
        $stmt = $this->pdo->prepare('INSERT INTO sections (desk_code, age_branch_id, name, is_visible) VALUES (?, ?, ?, ?)');
        $stmt->execute([$deskCode, $branchId, $name, $visible ? 1 : 0]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return array{member_id: int, member_year_id: int}
     */
    private function createMember(
        int $scoutYearId,
        string $firstName,
        string $birthDate,
        int $sectionId,
        bool $leaving = false,
        string $gender = 'H',
        ?int $memberId = null,
        ?string $street = null,
        ?string $postalCode = null,
        int $scoutYearOffset = 0,
        string $lastName = 'Dupont'
    ): array {
        if ($memberId === null) {
            $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('DESK_" . uniqid() . "')");
            $memberId = (int) $this->pdo->lastInsertId();
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, birth_date_encrypted, gender_encrypted, leaving, scout_year_offset)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $memberId, $scoutYearId,
            $this->encryption->encrypt($firstName, 'member_years.first_name'), $this->encryption->encrypt($lastName, 'member_years.last_name'),
            $this->encryption->encrypt($birthDate, 'member_years.birth_date'), $this->encryption->encrypt($gender, 'member_years.gender'), $leaving ? 1 : 0,
            $scoutYearOffset,
        ]);
        $memberYearId = (int) $this->pdo->lastInsertId();

        $this->pdo->exec("INSERT OR IGNORE INTO functions (desk_code, label, role) VALUES ('identified', 'Fn identified', 'identified')");
        $functionId = (int) $this->pdo->query("SELECT id FROM functions WHERE desk_code = 'identified'")->fetchColumn();

        $branchId = (int) $this->pdo->query('SELECT age_branch_id FROM sections WHERE id = ' . $sectionId)->fetchColumn();
        $stmt = $this->pdo->prepare(
            'INSERT INTO member_functions (member_year_id, function_id, section_id, age_branch_id, is_main_function) VALUES (?, ?, ?, ?, 1)'
        );
        $stmt->execute([$memberYearId, $functionId, $sectionId, $branchId]);

        if ($street !== null) {
            $blind = $this->encryption->blindIndex(AddressNormalizer::normalize($street, '1', null, $postalCode ?? '1000'), 'address');
            $stmt = $this->pdo->prepare(
                'INSERT INTO member_addresses (member_year_id, address_type, street_encrypted, address_normalized_blind_index) VALUES (?, ?, ?, ?)'
            );
            $stmt->execute([$memberYearId, 'home', $this->encryption->encrypt($street, 'member_addresses.street'), $blind]);
        }

        return ['member_id' => $memberId, 'member_year_id' => $memberYearId];
    }

    /**
     * @return array{id: int}
     */
    private function createRequest(
        string $firstName,
        string $birthDate,
        ?int $intendedSectionId,
        string $gender = 'H',
        string $lastName = 'Nouveau'
    ): int {
        $created = $this->requestRepository->create($this->targetYearId, [
            'parent_name' => 'Parent', 'child_last_name' => $lastName, 'child_first_name' => $firstName,
            'gender' => $gender, 'birth_date' => $birthDate, 'street' => 'Avenue', 'number' => '1',
            'postal_code' => '1000', 'city' => 'Bruxelles', 'email' => strtolower($firstName) . uniqid() . '@example.com',
            'phone1' => '0470000000', 'phone2' => null, 'remarks' => null,
        ], null, []);
        $this->requestRepository->updateStatus($created['id'], 'accepted', null);
        if ($intendedSectionId !== null) {
            $this->requestRepository->updateIntendedSection($created['id'], $intendedSectionId);
        }

        return $created['id'];
    }

    // Reference year for '2026-2027' is 2026, for '2027-2028' is 2027.
    // Louveteaux: entry_age 8, duration 4 -> ages 8-11 (last rank: birth year 2015/2016 depending on reference year).

    public function testFourApportsCombineWithoutDoubleCounting(): void
    {
        // (a) Certain — already re-imported for the target year.
        $this->createMember($this->targetYearId, 'Certain', '2016-06-01', $this->louveteauxSectionId);

        // (b) Continuing — mid-branch this year, stays in Louveteaux A.
        $this->createMember($this->currentYearId, 'Continuant', '2017-06-01', $this->louveteauxSectionId);

        // (c) Branch change — last rank this year, destination chosen.
        $sacha = $this->createMember($this->currentYearId, 'Sacha', '2015-06-01', $this->louveteauxSectionId);
        $this->transferRepository->setDestination($sacha['member_id'], $this->targetYearId, $this->eclaireursSectionId);

        // (d) New registration — accepted, section prévue chosen.
        $this->createRequest('Emile', '2019-06-01', $this->louveteauxSectionId);

        $forecast = $this->service->getForecast($this->currentYearId, '2026-2027', $this->targetYearId, '2027-2028');

        $this->assertSame(4, $forecast['summary']['projected_total']);
        $this->assertSame(0, $forecast['unassigned']['total']);

        $bySectionId = [];
        foreach ($forecast['sections'] as $section) {
            $bySectionId[$section['id']] = $section;
        }
        $this->assertSame(3, $bySectionId[$this->louveteauxSectionId]['total']); // Certain, Continuant, Emile
        $this->assertSame(1, $bySectionId[$this->louveteauxSectionId]['certain_total']);
        $this->assertSame(2, $bySectionId[$this->louveteauxSectionId]['hypothesis_total']);
        $this->assertSame(1, $bySectionId[$this->eclaireursSectionId]['total']); // Sacha
    }

    /**
     * The module spec's own explicitly-flagged risk: a request encoded in
     * Desk and reimported exists both as a member and as a request — must
     * be counted exactly once (via the real member row), never twice.
     */
    public function testEncodedAndReimportedRequestCountedOnce(): void
    {
        $requestId = $this->createRequest('Encode', '2019-06-01', $this->louveteauxSectionId);
        $created = $this->requestRepository->findById($requestId);
        $memberId = RegistrationTestHelper::insertMember($this->pdo, 'DESK_ENCODED');
        $this->requestRepository->linkToMemberAndEncode($requestId, $memberId, new \DateTimeImmutable());

        // The now-real member is re-imported into the target year, same
        // section, same person.
        $this->createMember($this->targetYearId, 'Encode', '2019-06-01', $this->louveteauxSectionId, memberId: $memberId);

        $forecast = $this->service->getForecast($this->currentYearId, '2026-2027', $this->targetYearId, '2027-2028');

        $this->assertSame(1, $forecast['summary']['projected_total']);
        $bySectionId = [];
        foreach ($forecast['sections'] as $section) {
            $bySectionId[$section['id']] = $section;
        }
        $this->assertSame(1, $bySectionId[$this->louveteauxSectionId]['total']);
        $this->assertSame(1, $bySectionId[$this->louveteauxSectionId]['certain_total']);
        $this->assertSame(0, $bySectionId[$this->louveteauxSectionId]['hypothesis_total']);
    }

    /**
     * Issue #890. An accepted request whose child (same name and birth
     * date) is ALREADY in the projection — re-imported for the target year,
     * or a current animé carried forward, or changing branch — is that
     * child's place, not a second one. The request is `accepted` and not
     * linked, so nothing else reconciles the two rows: counted twice, the
     * unit total, the section and the capacity check all read one too many.
     */
    public function testAnAcceptedRequestForAChildAlreadyImportedForTheTargetYearCountsOnce(): void
    {
        $this->createMember($this->targetYearId, 'Alice', '2016-06-01', $this->louveteauxSectionId, lastName: 'Martin');
        $this->createRequest('Alice', '2016-06-01', $this->louveteauxSectionId, lastName: 'Martin');

        $forecast = $this->forecast();

        $this->assertSame(1, $forecast['summary']['projected_total'], 'One child, one place.');
        $this->assertSame(1, $this->sectionTotal($forecast, $this->louveteauxSectionId));
        $this->assertSame(0, $forecast['summary']['new_registrations_count'], 'The request is the member, not an extra registration.');
        $this->assertReconciles($forecast);
    }

    public function testAnAcceptedRequestForAContinuingAnimeCountsOnce(): void
    {
        $this->createMember($this->currentYearId, 'Basile', '2017-06-01', $this->louveteauxSectionId, lastName: 'Lambert');
        $this->createRequest('Basile', '2017-06-01', $this->louveteauxSectionId, lastName: 'Lambert');

        $forecast = $this->forecast();

        $this->assertSame(1, $forecast['summary']['projected_total']);
        $this->assertSame(1, $this->sectionTotal($forecast, $this->louveteauxSectionId));
        $this->assertSame(0, $forecast['summary']['new_registrations_count']);
        $this->assertReconciles($forecast);
    }

    public function testAnAcceptedRequestForAnAnimeChangingBranchCountsOnce(): void
    {
        $sacha = $this->createMember($this->currentYearId, 'Sacha', '2015-06-01', $this->louveteauxSectionId, lastName: 'Renard');
        $this->transferRepository->setDestination($sacha['member_id'], $this->targetYearId, $this->eclaireursSectionId);
        $this->createRequest('Sacha', '2015-06-01', null, lastName: 'Renard');

        $forecast = $this->forecast();

        $this->assertSame(1, $forecast['summary']['projected_total']);
        $this->assertSame(1, $this->sectionTotal($forecast, $this->eclaireursSectionId));
        $this->assertSame(0, $forecast['unassigned']['total'], 'The request did not add an unassigned child.');
        $this->assertReconciles($forecast);
    }

    /**
     * Same NAME AND BIRTH DATE is the identity, as everywhere else in this
     * module (R4's duplicate signal, the reconciliation): `Core\Member\
     * NameDobKey`. Twins share the birth date and not the first name — two
     * children, two places. Case does not split one child in two.
     *
     * A different SPELLING does (an accent dropped, a typo): the shared key
     * folds case, spacing and particles and nothing more, and the ticket
     * says in as many words that matching spellings is out of its scope.
     * Pinned below so that the day the key learns accents, this changes on
     * purpose — together with the indexes already stored on requests.
     */
    public function testTwinsAreTwoChildrenButACaseDifferenceIsOne(): void
    {
        $this->createMember($this->currentYearId, 'Élodie', '2017-06-01', $this->louveteauxSectionId, lastName: 'Fontaine');

        $this->createRequest('Élodie', '2017-06-01', $this->louveteauxSectionId, lastName: 'FONTAINE'); // the same child
        $this->createRequest('Eloïse', '2017-06-01', $this->louveteauxSectionId, lastName: 'Fontaine'); // her twin

        $forecast = $this->forecast();

        $this->assertSame(2, $forecast['summary']['projected_total'], 'Élodie once (member), Eloïse once (request).');
        $this->assertSame(1, $forecast['summary']['new_registrations_count']);
        $this->assertReconciles($forecast);
    }

    public function testADifferentSpellingIsNotMatchedAndStaysTheKnownLimit(): void
    {
        $this->createMember($this->currentYearId, 'Élodie', '2017-06-01', $this->louveteauxSectionId, lastName: 'Fontaine');
        $this->createRequest('Elodie', '2017-06-01', $this->louveteauxSectionId, lastName: 'Fontaine');

        $this->assertSame(2, $this->forecast()['summary']['projected_total']);
    }

    public function testLeavingMemberDoesNotAppearInProjection(): void
    {
        $this->createMember($this->currentYearId, 'Partant', '2017-06-01', $this->louveteauxSectionId, leaving: true);

        $forecast = $this->service->getForecast($this->currentYearId, '2026-2027', $this->targetYearId, '2027-2028');

        $this->assertSame(0, $forecast['summary']['projected_total']);
    }

    public function testUnassignedPassageAndRegistrationTrackedSeparatelyButCountedInTotal(): void
    {
        // Branch-change candidate, no destination chosen.
        $this->createMember($this->currentYearId, 'SansDestination', '2015-06-01', $this->louveteauxSectionId);
        // Accepted registration, no section prévue chosen.
        $this->createRequest('SansSection', '2019-06-01', null);

        $forecast = $this->service->getForecast($this->currentYearId, '2026-2027', $this->targetYearId, '2027-2028');

        $this->assertSame(2, $forecast['unassigned']['total']);
        $this->assertSame(1, $forecast['unassigned']['from_passage']);
        $this->assertSame(1, $forecast['unassigned']['from_registration']);
        $this->assertSame(2, $forecast['summary']['projected_total']);

        foreach ($forecast['sections'] as $section) {
            $this->assertSame(0, $section['total'], "Section {$section['label']} must not count unassigned members");
        }

        // Still in the unit-wide pyramid.
        $totalInPyramid = 0;
        foreach ($forecast['pyramid'] as $row) {
            $totalInPyramid += $row['male'] + $row['female'] + $row['other'];
        }
        $this->assertSame(2, $totalInPyramid);
    }

    public function testTotalEqualsSumOfSectionsPlusUnassigned(): void
    {
        $this->createMember($this->targetYearId, 'Certain', '2016-06-01', $this->louveteauxSectionId);
        $this->createMember($this->currentYearId, 'SansDestination', '2015-06-01', $this->louveteauxSectionId);
        $this->createRequest('SansSection', '2019-06-01', null);

        $forecast = $this->service->getForecast($this->currentYearId, '2026-2027', $this->targetYearId, '2027-2028');

        $sectionsSum = array_sum(array_column($forecast['sections'], 'total'));
        $this->assertSame($forecast['summary']['projected_total'], $sectionsSum + $forecast['unassigned']['total']);
    }

    public function testDeparturesCountedInSummary(): void
    {
        $this->createMember($this->currentYearId, 'Partant1', '2017-06-01', $this->louveteauxSectionId, leaving: true);
        $this->createMember($this->currentYearId, 'Partant2', '2017-06-01', $this->louveteauxSectionId, leaving: true);
        $this->createMember($this->currentYearId, 'Reste', '2017-06-01', $this->louveteauxSectionId);

        $forecast = $this->service->getForecast($this->currentYearId, '2026-2027', $this->targetYearId, '2027-2028');

        $this->assertSame(2, $forecast['summary']['departures_count']);
    }

    /**
     * countDeparturesForYear() must never count a leaving staff/intendant
     * member as an animé departure — chief/admin were already excluded,
     * but Intendant was missing from that filter.
     */
    public function testDeparturesCountExcludesLeavingIntendant(): void
    {
        $this->createMember($this->currentYearId, 'Partant', '2017-06-01', $this->louveteauxSectionId, leaving: true);

        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('DESK_" . uniqid() . "')");
        $intendantMemberId = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, birth_date_encrypted, gender_encrypted, leaving)
             VALUES (?, ?, ?, ?, ?, ?, 1)'
        );
        $stmt->execute([
            $intendantMemberId, $this->currentYearId,
            $this->encryption->encrypt('Intendant', 'member_years.first_name'), $this->encryption->encrypt('Dupont', 'member_years.last_name'),
            $this->encryption->encrypt('1990-01-01', 'member_years.birth_date'), $this->encryption->encrypt('H', 'member_years.gender'),
        ]);
        $intendantMemberYearId = (int) $this->pdo->lastInsertId();

        $this->pdo->exec("INSERT OR IGNORE INTO functions (desk_code, label, role) VALUES ('intendant', 'Intendant', 'intendant')");
        $functionId = (int) $this->pdo->query("SELECT id FROM functions WHERE desk_code = 'intendant'")->fetchColumn();
        $branchId = (int) $this->pdo->query('SELECT age_branch_id FROM sections WHERE id = ' . $this->louveteauxSectionId)->fetchColumn();
        $stmt = $this->pdo->prepare(
            'INSERT INTO member_functions (member_year_id, function_id, section_id, age_branch_id, is_main_function) VALUES (?, ?, ?, ?, 1)'
        );
        $stmt->execute([$intendantMemberYearId, $functionId, $this->louveteauxSectionId, $branchId]);

        $this->assertSame(1, $this->service->countDeparturesForYear($this->currentYearId));
    }

    public function testNewRegistrationsCountedInSummaryRegardlessOfPlacement(): void
    {
        $this->createRequest('Placee', '2019-06-01', $this->louveteauxSectionId);
        $this->createRequest('NonPlacee', '2019-06-01', null);

        $forecast = $this->service->getForecast($this->currentYearId, '2026-2027', $this->targetYearId, '2027-2028');

        $this->assertSame(2, $forecast['summary']['new_registrations_count']);
    }

    /**
     * The module spec requires this page to work with `statistics` (module
     * id member_stats) disabled — verified here structurally: ForecastService
     * has no constructor dependency on anything from that namespace, so a
     * disabled/absent module can never break it.
     */
    /**
     * groupCapacityByBranch() reshapes Service\SlotService::
     * capacityBreakdownForYear()'s flat row list — never recomputes
     * capacity/remaining itself — into per-branch groups in canonical
     * order, each row keeping its own (possibly negative, over-capacity)
     * remaining count and level untouched.
     */
    public function testGroupCapacityByBranchGroupsRowsByBranchInOrder(): void
    {
        $rows = [
            [
                'age_branch_id' => $this->louveteauxBranchId,
                'branch_label' => 'Louveteaux',
                'branch_sort_order' => 20,
                'year_in_branch' => 1,
                'capacity' => 10,
                'birth_year' => 2018,
                'projected' => 3,
                'accepted' => 2,
                'occupied' => 5,
                'remaining' => 5,
                'level' => 'yes',
            ],
            [
                'age_branch_id' => $this->louveteauxBranchId,
                'branch_label' => 'Louveteaux',
                'branch_sort_order' => 20,
                'year_in_branch' => 2,
                'capacity' => 10,
                'birth_year' => 2018,
                'projected' => 8,
                'accepted' => 1,
                'occupied' => 9,
                'remaining' => 1,
                'level' => 'no',
            ],
            [
                'age_branch_id' => $this->eclaireursBranchId,
                'branch_label' => 'Éclaireurs',
                'branch_sort_order' => 30,
                'year_in_branch' => 1,
                'capacity' => 8,
                'birth_year' => 2018,
                'projected' => 8,
                'accepted' => 2,
                'occupied' => 10,
                'remaining' => -2,
                'level' => 'no',
            ],
        ];

        $grouped = $this->service->groupCapacityByBranch($rows);

        $this->assertCount(2, $grouped);
        $this->assertSame('Louveteaux', $grouped[0]['label']);
        $this->assertCount(2, $grouped[0]['rows']);
        $this->assertSame(
            [
                'year_in_branch' => 1, 'birth_year' => 2018, 'capacity' => 10,
                'occupied' => 5, 'remaining' => 5, 'level' => 'yes',
            ],
            $grouped[0]['rows'][0]
        );
        $this->assertSame(
            [
                'year_in_branch' => 2, 'birth_year' => 2018, 'capacity' => 10,
                'occupied' => 9, 'remaining' => 1, 'level' => 'no',
            ],
            $grouped[0]['rows'][1]
        );

        $this->assertSame('Éclaireurs', $grouped[1]['label']);
        // Over capacity — a real, negative remaining is never clamped away.
        $this->assertSame(-2, $grouped[1]['rows'][0]['remaining']);
    }

    public function testGroupCapacityByBranchResolvesEachBranchsRepresentativeSectionColor(): void
    {
        $rows = [
            [
                'age_branch_id' => $this->louveteauxBranchId,
                'branch_label' => 'Louveteaux',
                'branch_sort_order' => 20,
                'year_in_branch' => 1,
                'capacity' => 10,
                'birth_year' => 2018,
                'projected' => 3,
                'accepted' => 2,
                'occupied' => 5,
                'remaining' => 5,
                'level' => 'yes',
            ],
        ];

        $grouped = $this->service->groupCapacityByBranch($rows);

        $this->assertSame(\Core\Member\MemberYearService::colorForBranchSortOrder(20), $grouped[0]['color']);
    }

    /**
     * @return array<string, array{list<array{capacity: ?int, occupied: int}>, int, list<int>}>
     */
    public static function capacityScales(): array
    {
        $row = static fn(?int $capacity, int $occupied): array => ['capacity' => $capacity, 'occupied' => $occupied];

        return [
            'headcount above every capacity' => [[$row(28, 31), $row(30, 1)], 35, [0, 10, 20, 30]],
            'capacity above every headcount' => [[$row(30, 4), $row(null, 2)], 35, [0, 10, 20, 30]],
            'everything at zero' => [[$row(0, 0), $row(null, 0)], 5, [0, 2, 4]],
            'no slot at all' => [[], 5, [0, 2, 4]],
            'a large unit' => [[$row(120, 96)], 125, [0, 50, 100]],
        ];
    }

    /**
     * @param list<array{capacity: ?int, occupied: int}> $rows
     * @param list<int> $ticks
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('capacityScales')]
    public function testCapacityScaleStaysAboveEveryFigure(array $rows, int $max, array $ticks): void
    {
        $this->assertSame(['max' => $max, 'ticks' => $ticks], $this->service->capacityScale($rows));
    }

    public function testGroupCapacityByBranchReturnsEmptyForEmptyInput(): void
    {
        $this->assertSame([], $this->service->groupCapacityByBranch([]));
    }

    // --- Hidden-but-active destination sections (regression) ---

    /**
     * @return array<string, mixed>
     */
    private function forecast(): array
    {
        return $this->service->getForecast($this->currentYearId, '2026-2027', $this->targetYearId, '2027-2028');
    }

    /**
     * @param array<string, mixed> $forecast
     */
    private function sectionTotal(array $forecast, int $sectionId): int
    {
        foreach ($forecast['sections'] as $section) {
            if ($section['id'] === $sectionId) {
                return $section['total'];
            }
        }

        return 0;
    }

    /**
     * @param array<string, mixed> $forecast
     */
    private function assertReconciles(array $forecast, string $message = ''): void
    {
        $this->assertSame(
            $forecast['summary']['projected_total'],
            array_sum(array_column($forecast['sections'], 'total')) + $forecast['unassigned']['total'],
            $message !== '' ? $message : 'sum(sections) + unassigned must always equal projected_total'
        );
    }

    /**
     * The Passage page offers destinations from getAllWithBranches(TRUE),
     * so a hidden-but-active section is assignable. ForecastService used
     * getAllWithBranches() (visible only), so such a passage fell through
     * the unknown-section guard: counted in the unit total, shown in no
     * section, and not "non attribué" either — the reported "passages pas
     * toutes prises en compte".
     */
    public function testPassageToAHiddenButActiveSectionIsStillCounted(): void
    {
        $sacha = $this->createMember($this->currentYearId, 'Sacha', '2015-06-01', $this->louveteauxSectionId);
        $this->transferRepository->setDestination($sacha['member_id'], $this->targetYearId, $this->eclaireursHiddenSectionId);

        $forecast = $this->forecast();

        $this->assertSame(1, $forecast['summary']['projected_total']);
        $this->assertSame(1, $this->sectionTotal($forecast, $this->eclaireursHiddenSectionId));
        $this->assertSame(0, $forecast['unassigned']['total']);
        $this->assertReconciles($forecast);
    }

    public function testAcceptedRegistrationIntoAHiddenButActiveSectionIsStillCounted(): void
    {
        $this->createRequest('Neo', '2019-06-01', $this->eclaireursHiddenSectionId);

        $forecast = $this->forecast();

        $this->assertSame(1, $this->sectionTotal($forecast, $this->eclaireursHiddenSectionId));
        $this->assertReconciles($forecast);
    }

    /**
     * A hidden section nobody is projected into stays off the page — it is
     * hidden for a reason and has nothing to contribute.
     */
    public function testAnEmptyHiddenSectionIsNotRendered(): void
    {
        $ids = array_column($this->forecast()['sections'], 'id');

        $this->assertNotContains($this->eclaireursHiddenSectionId, $ids);
        $this->assertContains($this->louveteauxSectionId, $ids, 'an empty VISIBLE section is still shown');
    }

    /**
     * A destination pointing at a section that has since disappeared must
     * never silently vanish: it lands in its own "non attribué" bucket so
     * the totals still reconcile and the page can say so.
     */
    public function testPassageToADeletedSectionFallsIntoTheUnknownSectionBucket(): void
    {
        $sacha = $this->createMember($this->currentYearId, 'Sacha', '2015-06-01', $this->louveteauxSectionId);
        $this->transferRepository->setDestination($sacha['member_id'], $this->targetYearId, 999999);

        $forecast = $this->forecast();

        $this->assertSame(1, $forecast['summary']['projected_total']);
        $this->assertSame(1, $forecast['unassigned']['from_unknown_section']);
        $this->assertSame(0, $forecast['unassigned']['from_passage']);
        $this->assertReconciles($forecast);
    }

    // --- Departures and end-of-journey must explain the variation ---

    /**
     * current_total used to come from a roster that already excluded
     * members marked leaving, so a unit losing someone to an announced
     * departure reported "Variation: 0" — the departure cancelled itself
     * out on both sides of the subtraction.
     */
    public function testCurrentTotalCountsLeavingMembersSoTheVariationShowsTheDeparture(): void
    {
        $this->createMember($this->currentYearId, 'Reste', '2017-06-01', $this->louveteauxSectionId);
        $this->createMember($this->currentYearId, 'Part', '2017-06-01', $this->louveteauxSectionId, leaving: true);

        $forecast = $this->forecast();

        $this->assertSame(2, $forecast['summary']['current_total'], 'the unit really has two members today');
        $this->assertSame(1, $forecast['summary']['projected_total']);
        $this->assertSame(1, $forecast['summary']['departures_count']);
        $this->assertSame(-1, $forecast['summary']['variation']);
    }

    /**
     * A last-year Pionnier leaves the animés population by age, not by a
     * "leaving" flag — the unit total drops by one and nothing on the page
     * used to account for it.
     */
    public function testLastYearPionnierIsCountedAsAgingOut(): void
    {
        // Pionniers 16-17: effective age 17 in 2026 => born 2009.
        $this->createMember($this->currentYearId, 'Pio', '2009-06-01', $this->pionniersSectionId);

        $forecast = $this->forecast();

        $this->assertSame(1, $forecast['summary']['current_total']);
        $this->assertSame(0, $forecast['summary']['projected_total']);
        $this->assertSame(1, $forecast['summary']['aging_out_count']);
        $this->assertSame(0, $forecast['summary']['departures_count'], 'aging out is not an announced departure');
        $this->assertSame(-1, $forecast['summary']['variation']);
    }

    public function testAMidJourneyPionnierIsNotCountedAsAgingOut(): void
    {
        // Effective age 16 in 2026 => born 2010, still Pionniers next year.
        $this->createMember($this->currentYearId, 'Pio', '2010-06-01', $this->pionniersSectionId);

        $forecast = $this->forecast();

        $this->assertSame(0, $forecast['summary']['aging_out_count']);
        $this->assertSame(1, $forecast['summary']['projected_total']);
    }

    // --- Members a year ahead / a year behind (scout_year_offset) ---

    /**
     * Held back by a year: effective age 5 today (below Baladins' entry age
     * 6) but effective 6 next year, i.e. Baladins 1st year. Gating the
     * projection on the CURRENT age dropped exactly these members; the gate
     * belongs on the projected age.
     */
    public function testMemberHeldBackBelowEntryAgeIsStillProjectedIntoNextYear(): void
    {
        $this->createMember(
            $this->currentYearId, 'Retard', '2020-06-01', $this->baladinsSectionId, scoutYearOffset: -1
        );

        $forecast = $this->forecast();

        $this->assertSame(1, $forecast['summary']['projected_total']);
        $this->assertSame(1, $this->sectionTotal($forecast, $this->baladinsSectionId));
        $this->assertSame(0, $forecast['summary']['aging_out_count']);
        $this->assertReconciles($forecast);
    }

    /**
     * Advanced by a year past the last animés branch: correctly absent from
     * the projection, but they ARE a member today, so they must still be in
     * current_total and be explained by aging_out_count.
     */
    public function testMemberAdvancedPastPionniersCountsTodayAndAsAgingOut(): void
    {
        // Effective age 18 in 2026 => born 2009 with offset +1.
        $this->createMember(
            $this->currentYearId, 'Avance', '2009-06-01', $this->pionniersSectionId, scoutYearOffset: 1
        );

        $forecast = $this->forecast();

        $this->assertSame(1, $forecast['summary']['current_total']);
        $this->assertSame(0, $forecast['summary']['projected_total']);
        $this->assertSame(1, $forecast['summary']['aging_out_count']);
        $this->assertSame(-1, $forecast['summary']['variation']);
    }

    /**
     * A passage row's year-in-branch is derived from the member's own
     * projected effective age (offset included), never hardcoded to 1.
     * Effective age 11 in 2026 with offset +1 (born 2016) => last-rank
     * Louveteau => Éclaireurs 1st year next year, and the segmented bar
     * must say 1st year, not 4th.
     */
    public function testPassageRankHonoursScoutYearOffset(): void
    {
        $sacha = $this->createMember(
            $this->currentYearId, 'Avance', '2016-06-01', $this->louveteauxSectionId, scoutYearOffset: 1
        );
        $this->transferRepository->setDestination($sacha['member_id'], $this->targetYearId, $this->eclaireursSectionId);

        $forecast = $this->forecast();

        foreach ($forecast['sections'] as $section) {
            if ($section['id'] === $this->eclaireursSectionId) {
                $this->assertSame([1 => 1], $section['year_segments'], 'arrives as a 1st-year Éclaireur');
                return;
            }
        }
        $this->fail('Éclaireurs A missing from the forecast');
    }

    /**
     * The certain bucket reads the target year's own offset, so an
     * advanced member re-imported by Desk is ranked by their real
     * effective age rather than a stale one.
     */
    public function testCertainBucketRanksAnAdvancedMemberByTheirOwnOffset(): void
    {
        // Born 2016, offset +1 => effective 12 in 2027 = Éclaireurs 1st year.
        $this->createMember(
            $this->targetYearId, 'Avance', '2016-06-01', $this->eclaireursSectionId, scoutYearOffset: 1
        );

        $forecast = $this->forecast();

        foreach ($forecast['sections'] as $section) {
            if ($section['id'] === $this->eclaireursSectionId) {
                $this->assertSame([1 => 1], $section['year_segments']);
                $this->assertSame(1, $section['certain_total']);
                return;
            }
        }
        $this->fail('Éclaireurs A missing from the forecast');
    }

    /**
     * The whole picture at once — departures, end-of-journey, passages
     * (including into a hidden section), offsets and new registrations —
     * with both invariants holding simultaneously.
     */
    public function testEveryoneIsAccountedForExactlyOnceAcrossAllSources(): void
    {
        // Stays: mid-branch Louveteau.
        $this->createMember($this->currentYearId, 'Reste', '2017-06-01', $this->louveteauxSectionId);
        // Announced departure.
        $this->createMember($this->currentYearId, 'Part', '2017-06-01', $this->louveteauxSectionId, leaving: true);
        // End of journey: last-year Pionnier.
        $this->createMember($this->currentYearId, 'Pio', '2009-06-01', $this->pionniersSectionId);
        // Passage into a hidden section.
        $sacha = $this->createMember($this->currentYearId, 'Sacha', '2015-06-01', $this->louveteauxSectionId);
        $this->transferRepository->setDestination($sacha['member_id'], $this->targetYearId, $this->eclaireursHiddenSectionId);
        // Passage with no destination yet.
        $this->createMember($this->currentYearId, 'SansDest', '2015-06-01', $this->louveteauxSectionId);
        // Held back a year, joins Baladins next year.
        $this->createMember($this->currentYearId, 'Retard', '2020-06-01', $this->baladinsSectionId, scoutYearOffset: -1);
        // New registration, placed.
        $this->createRequest('Neo', '2019-06-01', $this->louveteauxSectionId);

        $forecast = $this->forecast();

        // Today: 6 real members (the leaver included).
        $this->assertSame(6, $forecast['summary']['current_total']);
        // Next year: Reste, Sacha, SansDest, Retard, Neo = 5.
        $this->assertSame(5, $forecast['summary']['projected_total']);
        $this->assertSame(1, $forecast['summary']['departures_count']);
        $this->assertSame(1, $forecast['summary']['aging_out_count']);
        $this->assertSame(1, $forecast['summary']['new_registrations_count']);
        $this->assertSame(-1, $forecast['summary']['variation']);

        // Everyone leaving is explained: 6 - 1 departure - 1 aging out
        // + 1 new registration = 5.
        $this->assertSame(
            $forecast['summary']['projected_total'],
            $forecast['summary']['current_total']
                - $forecast['summary']['departures_count']
                - $forecast['summary']['aging_out_count']
                + $forecast['summary']['new_registrations_count'],
            'the variation is fully explained by the figures shown beside it'
        );

        $this->assertSame(1, $forecast['unassigned']['from_passage']);
        $this->assertReconciles($forecast);
    }

    public function testHasNoDependencyOnMemberStatsModule(): void
    {
        $reflection = new \ReflectionClass(ForecastService::class);
        foreach ($reflection->getConstructor()?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();
            $typeName = $type instanceof \ReflectionNamedType ? $type->getName() : '';
            $this->assertStringNotContainsStringIgnoringCase('MemberStats', $typeName);
        }
    }
}
