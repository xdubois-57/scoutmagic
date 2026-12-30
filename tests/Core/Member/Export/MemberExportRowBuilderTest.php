<?php

declare(strict_types=1);

namespace Tests\Core\Member\Export;

use Core\Config\ScoutYearService;
use Core\Database\Connection;
use Core\Member\Export\MemberExportRowBuilder;
use Core\Member\Movement\MemberMovementClassifierService;
use Core\Member\Movement\MemberMovementRepository;
use Core\Member\MemberEmailRepository;
use Core\Member\SectionContactAccess;
use Core\Member\SectionRosterRepository;
use Core\Member\SectionService;
use Core\Security\EncryptionService;
use Core\Security\Role;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;

#[Group('database')]
class MemberExportRowBuilderTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private MemberExportRowBuilder $builder;
    private int $scoutYearId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $connection = Connection::withPdo($this->pdo);

        $sectionService = new SectionService(
    new SectionRepository($connection),
    new MemberProfileRepository($connection, $this->encryption, new \Core\Badge\MemberBadgeRepository($this->pdo))
);
        $scoutYearService = new ScoutYearService($this->pdo);
        $memberEmailRepository = new MemberEmailRepository($this->pdo, $this->encryption);
        $movementClassifier = new MemberMovementClassifierService(new MemberMovementRepository($this->pdo), $scoutYearService);
        $rosterRepository = new SectionRosterRepository($this->pdo, $this->encryption);

        $this->builder = new MemberExportRowBuilder(
            $rosterRepository, $sectionService, $scoutYearService, $memberEmailRepository, $movementClassifier
        );

        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES ('2025-2026', '2025-09-01', '2026-08-31', 1)");
        $this->scoutYearId = (int) $this->pdo->lastInsertId();
    }

    public function testExportIncludesAnimateursIntendantsAndAnimes(): void
    {
        $branchId = $this->createBranch('LOU', 'Louveteaux', 20);
        $sectionId = $this->createSection('LOU01', $branchId, 'Ma section');
        $this->createMember($sectionId, 'Alice', 'chief');
        $this->createMember($sectionId, 'Bob', 'intendant');
        $this->createMember($sectionId, 'Chloé', 'identified');

        $rows = $this->builder->buildForSections([$sectionId], $this->scoutYearId, $this->everySection());

        $names = array_map(fn($r) => $r->firstName, $rows);
        $this->assertCount(3, $rows);
        $this->assertContains('Alice', $names);
        $this->assertContains('Bob', $names);
        $this->assertContains('Chloé', $names);
    }

    public function testExportRespectsTheSectionFilterScope(): void
    {
        $branchId = $this->createBranch('LOU', 'Louveteaux', 20);
        $sectionA = $this->createSection('LOU01', $branchId, 'Section A');
        $sectionB = $this->createSection('LOU02', $branchId, 'Section B');
        $this->createMember($sectionA, 'Alice', 'identified');
        $this->createMember($sectionB, 'Bob', 'identified');

        $rows = $this->builder->buildForSections([$sectionA], $this->scoutYearId, $this->everySection());

        $names = array_map(fn($r) => $r->firstName, $rows);
        $this->assertSame(['Alice'], $names);
    }

    public function testAllSectionsExportsEveryone(): void
    {
        $branchId = $this->createBranch('LOU', 'Louveteaux', 20);
        $sectionA = $this->createSection('LOU01', $branchId, 'Section A');
        $sectionB = $this->createSection('LOU02', $branchId, 'Section B');
        $this->createMember($sectionA, 'Alice', 'identified');
        $this->createMember($sectionB, 'Bob', 'identified');

        $rows = $this->builder->buildForSections([$sectionA, $sectionB], $this->scoutYearId, $this->everySection());

        $this->assertCount(2, $rows);
    }

    public function testMultipleEmailsAndPhonesAreAllPresent(): void
    {
        $branchId = $this->createBranch('LOU', 'Louveteaux', 20);
        $sectionId = $this->createSection('LOU01', $branchId, 'Ma section');
        $memberId = $this->insertMemberBase();
        $memberYearId = $this->insertMemberYear($memberId, 'Alice', 'primary@example.com', '024651234', '0470123456');
        $this->attachFunction($memberYearId, $sectionId, 'identified');
        $stmt = $this->pdo->prepare("INSERT INTO member_emails (member_id, email_encrypted, email_blind_index, source, status) VALUES (?, ?, ?, 'manual', 'valid')");
        $stmt->execute([$memberId, $this->encryption->encrypt('secondary@example.com', 'member_emails.email'), $this->encryption->blindIndex('secondary@example.com', 'email')]);

        $rows = $this->builder->buildForSections([$sectionId], $this->scoutYearId, $this->everySection());
        $row = $rows[0];

        $this->assertCount(2, $row->emails);
        // Landline and mobile share a single export column/cell — never
        // two separate columns.
        $this->assertCount(2, $row->phones);
        $this->assertSame('Téléphone : ' . \Core\Service\TextNormalizerService::normalizePhone('024651234'), $row->phones[0]);
        $this->assertSame('GSM : ' . \Core\Service\TextNormalizerService::normalizePhone('0470123456'), $row->phones[1]);
    }

    public function testASinglePhoneNumberProducesASingleEntry(): void
    {
        $branchId = $this->createBranch('LOU', 'Louveteaux', 20);
        $sectionId = $this->createSection('LOU01', $branchId, 'Ma section');
        $memberId = $this->insertMemberBase();
        $memberYearId = $this->insertMemberYear($memberId, 'Alice', null, null, '0470123456');
        $this->attachFunction($memberYearId, $sectionId, 'identified');

        $rows = $this->builder->buildForSections([$sectionId], $this->scoutYearId, $this->everySection());

        $this->assertSame(['GSM : ' . \Core\Service\TextNormalizerService::normalizePhone('0470123456')], $rows[0]->phones);
    }

    public function testNoPhoneNumberProducesAnEmptyList(): void
    {
        $branchId = $this->createBranch('LOU', 'Louveteaux', 20);
        $sectionId = $this->createSection('LOU01', $branchId, 'Ma section');
        $memberId = $this->insertMemberBase();
        $memberYearId = $this->insertMemberYear($memberId, 'Alice', null, null, null);
        $this->attachFunction($memberYearId, $sectionId, 'identified');

        $rows = $this->builder->buildForSections([$sectionId], $this->scoutYearId, $this->everySection());

        $this->assertSame([], $rows[0]->phones);
    }

    public function testAddressAndFunctionsAreIncludedInTheExportRow(): void
    {
        $branchId = $this->createBranch('LOU', 'Louveteaux', 20);
        $sectionId = $this->createSection('LOU01', $branchId, 'Ma section');
        $memberId = $this->insertMemberBase();
        $memberYearId = $this->insertMemberYear($memberId, 'Alice', null, null, null);
        $this->attachFunction($memberYearId, $sectionId, 'chief');

        $stmt = $this->pdo->prepare(
            'INSERT INTO member_addresses (member_year_id, address_type, street_encrypted, number_encrypted, postal_code_encrypted, city_encrypted, country_encrypted)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $memberYearId, 'main',
            $this->encryption->encrypt('Rue de la Station', 'member_addresses.street'),
            $this->encryption->encrypt('12', 'member_addresses.number'),
            $this->encryption->encrypt('1000', 'member_addresses.postal_code'),
            $this->encryption->encrypt('Bruxelles', 'member_addresses.city'),
            $this->encryption->encrypt('Belgique', 'member_addresses.country'),
        ]);

        $rows = $this->builder->buildForSections([$sectionId], $this->scoutYearId, $this->everySection());
        $row = $rows[0];

        $this->assertSame('Rue de la Station', $row->street);
        $this->assertSame('1000', $row->postalCode);
        $this->assertSame('Bruxelles', $row->city);
        $this->assertSame('Ma section', $row->sectionName);
        $this->assertSame('Louveteaux', $row->branchName);
        $this->assertSame('Animateur', $row->roleBucketLabel);
        $this->assertContains('Chief', $row->functionLabels);
    }

    // --- buildForMemberYears (member-search export — ARCHITECTURE.md §8.62) ---

    public function testBuildForMemberYearsExportsExactlyTheGivenSelection(): void
    {
        $branchId = $this->createBranch('LOU', 'Louveteaux', 20);
        $sectionId = $this->createSection('LOU01', $branchId, 'Ma section');
        $aliceId = $this->createMember($sectionId, 'Alice', 'identified');
        $this->createMember($sectionId, 'Bob', 'identified');

        $rows = $this->builder->buildForMemberYears([$aliceId], $this->scoutYearId);

        $this->assertSame(['Alice'], array_map(fn($r) => $r->firstName, $rows));
        $this->assertSame('Ma section', $rows[0]->sectionName);
    }

    public function testBuildForMemberYearsKeepsInactiveMembersUnlikeTheSectionRoster(): void
    {
        $branchId = $this->createBranch('LOU', 'Louveteaux', 20);
        $sectionId = $this->createSection('LOU01', $branchId, 'Ma section');
        $memberYearId = $this->createMember($sectionId, 'Alice', 'identified');
        $this->pdo->prepare('UPDATE member_years SET is_active = 0 WHERE id = ?')->execute([$memberYearId]);

        // The section roster (and its export) drops inactive members…
        $this->assertSame([], $this->builder->buildForSections([$sectionId], $this->scoutYearId, $this->everySection()));

        // …the search page lists them ("non inscrit"), so its export keeps them.
        $rows = $this->builder->buildForMemberYears([$memberYearId], $this->scoutYearId);
        $this->assertCount(1, $rows);
        $this->assertFalse($rows[0]->isActive);
    }

    public function testBuildForMemberYearsSynthesizesARowForAMemberWithoutAnyFunction(): void
    {
        $memberId = $this->insertMemberBase();
        $memberYearId = $this->insertMemberYear($memberId, 'Alice', null, null, null);

        $rows = $this->builder->buildForMemberYears([$memberYearId], $this->scoutYearId);

        $this->assertCount(1, $rows);
        $this->assertSame('Alice', $rows[0]->firstName);
        $this->assertNull($rows[0]->sectionName);
        $this->assertSame([], $rows[0]->functionLabels);
        // Excluded from the movement classifier's input — status honestly
        // "unknown", never guessed from a zero section id.
        $this->assertSame(\Core\Member\Movement\MemberMovementStatus::UNKNOWN->label(), $rows[0]->movementStatusLabel);
    }

    /**
     * Issue #1116: a section the viewer may not see the contacts of comes
     * back without them — address, e-mails, telephones, birth date — while
     * the person, their section and functions stay.
     */
    public function testARowOfASectionTheViewerIsNotLinkedToComesWithoutContacts(): void
    {
        $branchId = $this->createBranch('LOU', 'Louveteaux', 20);
        $sectionA = $this->createSection('LOU01', $branchId, 'Section A');
        $sectionB = $this->createSection('LOU02', $branchId, 'Section B');
        foreach ([[$sectionA, 'Alice', 'alice@example.com'], [$sectionB, 'Bob', 'bob@example.com']] as [$section, $name, $email]) {
            $memberId = $this->insertMemberBase();
            $memberYearId = $this->insertMemberYear($memberId, $name, $email, '024651234', '0470123456');
            $this->attachFunction($memberYearId, $section, 'identified');
        }
        $access = SectionContactAccess::forViewer(
            Role::INTENDANT,
            [\Tests\Core\Member\SectionContactAccessTest::linkedMemberIn('LOU01')]
        );

        $rows = [];
        foreach ($this->builder->buildForSections([$sectionA, $sectionB], $this->scoutYearId, $access) as $row) {
            $rows[$row->firstName] = $row;
        }

        $this->assertSame(['alice@example.com'], $rows['Alice']->emails);
        $this->assertCount(2, $rows['Alice']->phones);

        $bob = $rows['Bob'];
        $this->assertSame([], $bob->emails);
        $this->assertSame([], $bob->phones);
        $this->assertNull($bob->birthDate);
        $this->assertNull($bob->street);
        $this->assertNull($bob->postalCode);
        $this->assertNull($bob->city);
        $this->assertSame('LOU02', $bob->sectionCode);
        $this->assertSame('Section B', $bob->sectionName);
    }

    /**
     * Issue #2245: the fee category exactly as Desk wrote it, the one of the
     * exported year, and nothing when the year carries none.
     */
    public function testEachRowCarriesTheDeskFeeCodeOfTheExportedYear(): void
    {
        $branchId = $this->createBranch('LOU', 'Louveteaux', 20);
        $sectionId = $this->createSection('LOU01', $branchId, 'Ma section');
        $codes = ['N_N_COTISATION NORMALE', 'C_C_COTISATION COUPLE', 'F_F_COTISATION FAMILLE'];
        $memberYearIds = [];
        foreach (['Alice', 'Bob', 'Chloé', 'Denis'] as $index => $firstName) {
            $memberYearIds[$firstName] = $this->createMember($sectionId, $firstName, 'identified');
            if (isset($codes[$index])) {
                $this->setFeeCode($memberYearIds[$firstName], $codes[$index]);
            }
        }
        // Alice paid another fee the year before.
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date) VALUES ('2024-2025', '2024-09-01', '2025-08-31')");
        $pastYearId = (int) $this->pdo->lastInsertId();
        $memberOfAlice = $this->pdo->prepare('SELECT member_id FROM member_years WHERE id = ?');
        $memberOfAlice->execute([$memberYearIds['Alice']]);
        $memberId = (int) $memberOfAlice->fetchColumn();
        $currentYearId = $this->scoutYearId;
        $this->scoutYearId = $pastYearId;
        $pastMemberYearId = $this->insertMemberYear($memberId, 'Alice', null, null, null);
        $this->scoutYearId = $currentYearId;
        $this->setFeeCode($pastMemberYearId, 'F_F_COTISATION FAMILLE');

        $byName = [];
        foreach ($this->builder->buildForSections([$sectionId], $currentYearId, $this->everySection()) as $row) {
            $byName[$row->firstName] = $row->feeDeskCode;
        }
        $this->assertSame(
            ['Alice' => $codes[0], 'Bob' => $codes[1], 'Chloé' => $codes[2], 'Denis' => null],
            [
                'Alice' => $byName['Alice'],
                'Bob' => $byName['Bob'],
                'Chloé' => $byName['Chloé'],
                'Denis' => $byName['Denis'],
            ]
        );
        $this->assertSame(
            'F_F_COTISATION FAMILLE',
            $this->builder->buildForMemberYears([$pastMemberYearId], $pastYearId)[0]->feeDeskCode
        );
        $this->assertSame(
            'N_N_COTISATION NORMALE',
            $this->builder->buildForMemberYears([$memberYearIds['Alice']], $currentYearId)[0]->feeDeskCode
        );
    }

    private function setFeeCode(int $memberYearId, string $deskCode): void
    {
        $find = $this->pdo->prepare('SELECT id FROM fee_categories WHERE desk_code = ?');
        $find->execute([$deskCode]);
        $feeId = $find->fetchColumn();
        if ($feeId === false) {
            $this->pdo->prepare('INSERT INTO fee_categories (desk_code, label) VALUES (?, ?)')
                ->execute([$deskCode, 'Un libellé choisi par l\'unité']);
            $feeId = $this->pdo->lastInsertId();
        }
        $this->pdo->prepare('UPDATE member_years SET fee_category_id = ? WHERE id = ?')
            ->execute([(int) $feeId, $memberYearId]);
    }

    private function everySection(): SectionContactAccess
    {
        return SectionContactAccess::forViewer(Role::CHIEF, []);
    }

    private function createMember(int $sectionId, string $firstName, string $functionRole): int
    {
        $memberId = $this->insertMemberBase();
        $memberYearId = $this->insertMemberYear($memberId, $firstName, null, null, null);
        $this->attachFunction($memberYearId, $sectionId, $functionRole);
        return $memberYearId;
    }

    private function insertMemberBase(): int
    {
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('D" . uniqid() . "')");
        return (int) $this->pdo->lastInsertId();
    }

    private function insertMemberYear(int $memberId, string $firstName, ?string $email, ?string $phone, ?string $mobile): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, email_encrypted, email_blind_index, phone_encrypted, mobile_encrypted)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $memberId, $this->scoutYearId,
            $this->encryption->encrypt($firstName, 'member_years.first_name'),
            $this->encryption->encrypt('Dupont', 'member_years.last_name'),
            $email !== null ? $this->encryption->encrypt($email, 'member_years.email') : null,
            $email !== null ? $this->encryption->blindIndex($email, 'email') : null,
            $phone !== null ? $this->encryption->encrypt($phone, 'member_years.phone') : null,
            $mobile !== null ? $this->encryption->encrypt($mobile, 'member_years.mobile') : null,
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    private function attachFunction(int $memberYearId, int $sectionId, string $functionRole): void
    {
        $stmt = $this->pdo->prepare('SELECT id FROM functions WHERE desk_code = ?');
        $stmt->execute([$functionRole]);
        $functionId = $stmt->fetchColumn();
        if ($functionId === false) {
            $this->pdo->prepare('INSERT INTO functions (desk_code, label, role) VALUES (?, ?, ?)')->execute([$functionRole, ucfirst($functionRole), $functionRole]);
            $functionId = (int) $this->pdo->lastInsertId();
        }
        $stmt = $this->pdo->prepare('INSERT INTO member_functions (member_year_id, function_id, section_id, is_main_function) VALUES (?, ?, ?, 1)');
        $stmt->execute([$memberYearId, $functionId, $sectionId]);
    }

    private function createBranch(string $code, string $label, int $sortOrder): int
    {
        $stmt = $this->pdo->prepare('INSERT INTO age_branches (desk_code, label, sort_order) VALUES (?, ?, ?)');
        $stmt->execute([$code, $label, $sortOrder]);
        return (int) $this->pdo->lastInsertId();
    }

    private function createSection(string $deskCode, int $branchId, ?string $name): int
    {
        $stmt = $this->pdo->prepare('INSERT INTO sections (desk_code, age_branch_id, name) VALUES (?, ?, ?)');
        $stmt->execute([$deskCode, $branchId, $name]);
        return (int) $this->pdo->lastInsertId();
    }
}
