<?php

declare(strict_types=1);

namespace Tests\Core\Import;

use Core\Import\AgeBranchRepository;
use Core\Import\DeskCsvParser;
use Core\Import\DeskImportService;
use Core\Import\FeeCategoryRepository;
use Core\Import\FunctionRepository;
use Core\Import\ImportJournalRepository;
use Core\Import\ImportSectionRepository;
use Core\Import\MappingResolver;
use Core\Import\MemberRepository;
use Core\Import\MemberYearRepository;
use Core\Member\UnitStaffSectionService;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class DeskImportServiceTest extends TestCase
{
    private \PDO $pdo;
    private DeskImportService $service;
    private EncryptionService $encryption;
    private string $fixturePath;
    private string $storagePath;
    private int $scoutYearId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->encryption = new EncryptionService(
            str_repeat('a', 32),
            str_repeat('b', 32)
        );
        $this->fixturePath = dirname(__DIR__, 2) . '/fixtures/desk_export_sample.csv';
        $this->storagePath = sys_get_temp_dir() . '/scoutmagic_test_' . bin2hex(random_bytes(8));
        mkdir($this->storagePath, 0777, true);

        // Create scout year
        $stmt = $this->pdo->prepare(
            "INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES ('2025-2026', '2025-09-01', '2026-08-31', 1)"
        );
        $stmt->execute();
        $this->scoutYearId = (int) $this->pdo->lastInsertId();

        // Create an admin user as the importer
        $stmt = $this->pdo->prepare(
            "INSERT INTO user_accounts (email_encrypted, email_blind_index, is_super_admin) VALUES (?, 'admin_idx', 1)"
        );
        $stmt->execute([$this->encryption->encrypt('admin@example.com', 'user_accounts.email')]);

        $this->service = $this->createService();
    }

    private function createService(
        ?\Core\Import\DeskImportYearPolicy $policy = null,
        ?\Core\Member\Duplicate\DuplicateMemberDetector $duplicateDetector = null,
        ?\Core\Import\DeskImportListenerRegistry $listeners = null,
        ?\Core\Journal\JournalService $journal = null
    ): DeskImportService {
        $functionRepo = new FunctionRepository($this->pdo);
        $ageBranchRepo = new AgeBranchRepository($this->pdo);
        $sectionRepo = new ImportSectionRepository($this->pdo);
        $feeRepo = new FeeCategoryRepository($this->pdo);
        $memberRepo = new MemberRepository($this->pdo);
        $memberYearRepo = new MemberYearRepository($this->pdo);
        $importJournalRepo = new ImportJournalRepository($this->pdo);
        $userAccountRepo = new UserAccountRepository($this->pdo, $this->encryption);
        $mappingResolver = new MappingResolver($functionRepo, $ageBranchRepo, $sectionRepo, $feeRepo);
        $parser = new DeskCsvParser();

        return new DeskImportService(
            $this->pdo, $this->encryption, $parser, $mappingResolver,
            $memberRepo, $memberYearRepo, $importJournalRepo, $userAccountRepo,
            new UnitStaffSectionService(new \Core\Member\Repository\UnitStaffSectionRepository($this->pdo)),
            new \Core\Member\SectionMembershipService(new \Core\Member\SectionMembershipRepository($this->pdo), new \Core\Config\ScoutYearService($this->pdo)),
            new \Core\Import\RosterReplacementGuard(
                new \Core\Import\RosterComparisonRepository($this->pdo),
                new \Core\ScoutYear\ScoutYearResolver(
                    new \Core\Config\ScoutYearService($this->pdo),
                    new \Core\Config\SettingService(new \Core\Config\SettingRepository($this->pdo)),
                    $memberYearRepo
                )
            ),
            $journal ?? new \Core\Journal\JournalService(new \Core\Journal\JournalRepository($this->pdo)),
            new \Core\Import\RosterSnapshotRepository($this->pdo),
            new \Core\File\EncryptedFileStorageService(
                new \Core\File\FileRepository($this->pdo),
                $this->encryption,
                $this->storagePath
            ),
            new \Core\Import\ImportDiffCalculator(new \Core\Import\RosterSnapshotRepository($this->pdo)),
            new \Core\Config\ScoutYearService($this->pdo),
            $policy ?? \Core\Import\DeskImportYearPolicy::unrestricted(),
            staleDeskEmails: new \Core\Member\StaleDeskEmailCleanup(
                new \Core\Member\MemberEmailRepository($this->pdo, $this->encryption),
                new \Core\ScoutYear\AuthorizationYearService(
                    new \Core\Config\ScoutYearService($this->pdo),
                    new \Core\Config\SettingService(new \Core\Config\SettingRepository($this->pdo))
                )
            ),
            duplicateDetector: $duplicateDetector,
            importListeners: $listeners
        );
    }

    /**
     * The site policy on a given day, with 2025-2026 as the public year.
     */
    private function sitePolicy(string $today, bool $configurationMode = false): \Core\Import\DeskImportYearPolicy
    {
        $settings = new \Core\Config\SettingService(new \Core\Config\SettingRepository($this->pdo));
        $settings->register('current_scout_year_id', '0', 'number', 'L', 'D', null, null, null, false);
        $settings->setInternal('current_scout_year_id', (string) $this->scoutYearId);
        $scoutYears = new \Core\Config\ScoutYearService($this->pdo);

        return \Core\Import\DeskImportYearPolicy::forSite(
            new \Core\ScoutYear\ScoutYearResolver($scoutYears, $settings, new MemberYearRepository($this->pdo)),
            $scoutYears,
            $settings,
            static fn(): \DateTimeImmutable => new \DateTimeImmutable($today),
            static fn(): bool => $configurationMode
        );
    }

    /**
     * From the Desk-encoding date on, the public year is closed to the
     * import: refused before the file is even read, nothing written,
     * nothing kept, one journal line with ids and the reason.
     */
    public function testAYearThePolicyRefusesIsRefusedBeforeAnythingIsWritten(): void
    {
        $service = $this->createService($this->sitePolicy('2026-08-20'));
        $tmpFile = tempnam(sys_get_temp_dir(), 'csv');
        copy($this->fixturePath, $tmpFile);

        try {
            $service->import($tmpFile, $this->scoutYearId, 1, true, $this->scoutYearId);
            $this->fail('The public year must be refused once the Desk-encoding date has passed.');
        } catch (\Core\Import\DeskImportYearRefusedException $e) {
            $this->assertSame(\Core\Import\DeskImportYearRefusedException::REASON_NOT_OFFERED, $e->reason);
            $this->assertInstanceOf(\Core\Exception\UserFacingException::class, $e);
        } finally {
            @unlink($tmpFile);
        }

        foreach (['members', 'member_years', 'import_journal', 'files', 'fees_roster_snapshots'] as $table) {
            $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn(), $table);
        }

        $row = $this->pdo->query("SELECT * FROM event_log WHERE event_type = 'desk_import_year_refused'")
            ->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        $this->assertSame('warning', $row['level']);
        $context = json_decode((string) $row['context'], true);
        $this->assertSame(
            ['scout_year_id' => $this->scoutYearId, 'confirmed_year_id' => $this->scoutYearId, 'reason' => 'not_offered'],
            $context
        );
    }

    /** The same file, the same year, on a day the policy allows it: imported. */
    public function testAYearThePolicyAllowsIsImported(): void
    {
        $service = $this->createService($this->sitePolicy('2026-03-01'));
        $tmpFile = tempnam(sys_get_temp_dir(), 'csv');
        copy($this->fixturePath, $tmpFile);

        $result = $service->import($tmpFile, $this->scoutYearId, 1);

        $this->assertSame(3, $result->memberCount);
    }

    // ------------------------------------------------- section activity (#1460)

    /**
     * July: the public year is 2025-2026 and next year's file may already
     * be imported. A section nobody is in YET next year — closing, or not
     * encoded so far — stays on every list of the year still being served,
     * in the middle of the camps.
     */
    public function testImportingNextYearWithoutASectionLeavesItVisibleThisYear(): void
    {
        $next = $this->scoutYear('2026-2027', '2026-09-01', '2026-08-31');
        $service = $this->createService($this->sitePolicy('2026-07-20'));

        $service->import($this->sectionRows(['SV025L1', 'SV025L2']), $this->scoutYearId, 1, false, $this->scoutYearId);
        $service->import($this->sectionRows(['SV025L1']), $next, 1);

        $this->assertTrue($this->sectionIsActive('SV025L1'));
        $this->assertTrue($this->sectionIsActive('SV025L2'), 'a section of the public year was hidden by next year\'s file');
        $this->assertTrue($this->sectionIsActive(UnitStaffSectionService::DESK_CODE));
    }

    /**
     * The other way round: re-importing the public year after next year's
     * file keeps the sections that only exist next year, which the staff
     * preparing it is working on.
     */
    public function testReimportingThisYearKeepsNextYearsOwnSections(): void
    {
        $next = $this->scoutYear('2026-2027', '2026-09-01', '2026-08-31');
        $service = $this->createService($this->sitePolicy('2026-07-20'));

        $service->import($this->sectionRows(['SV025L1', 'SV025L3']), $next, 1);
        $service->import($this->sectionRows(['SV025L1']), $this->scoutYearId, 1, false, $this->scoutYearId);

        $this->assertTrue($this->sectionIsActive('SV025L1'));
        $this->assertTrue($this->sectionIsActive('SV025L3'), 'a section of next year was hidden by the public year\'s file');
    }

    /**
     * A past year replayed in configuration mode changes nothing the
     * public year shows — and a section only that past year had does not
     * reappear on the public lists either.
     */
    public function testImportingAPastYearChangesNothingForThePublicYear(): void
    {
        $past = $this->scoutYear('2024-2025', '2024-09-01', '2025-08-31');
        $service = $this->createService($this->sitePolicy('2026-03-01', true));

        $service->import($this->sectionRows(['SV025L1', 'SV025L2']), $this->scoutYearId, 1);
        $service->import($this->sectionRows(['SV025L4']), $past, 1, false, $past);

        $this->assertTrue($this->sectionIsActive('SV025L1'));
        $this->assertTrue($this->sectionIsActive('SV025L2'));
        $this->assertFalse($this->sectionIsActive('SV025L4'), 'a past-year-only section came back on the public lists');
        $this->assertTrue($this->sectionIsActive(UnitStaffSectionService::DESK_CODE));
    }

    /**
     * What still deactivates: a section emptied in the public year and in
     * every later one. Kept, never deleted, and the import's journal line
     * says how many sections it turned on and off.
     */
    public function testASectionEmptiedEverywhereFromThePublicYearOnGoesInactiveAndTheJournalCountsIt(): void
    {
        $service = $this->createService($this->sitePolicy('2026-03-01'));

        $service->import($this->sectionRows(['SV025L1', 'SV025L2']), $this->scoutYearId, 1);
        // Half the roster gone: the replacement barrier asks, and is told yes.
        $service->import($this->sectionRows(['SV025L1']), $this->scoutYearId, 1, true);

        $this->assertFalse($this->sectionIsActive('SV025L2'));
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM sections WHERE desk_code = 'SV025L2'")->fetchColumn());

        $contexts = array_map(
            static fn(string $json): array => (array) json_decode($json, true),
            $this->pdo->query("SELECT context FROM event_log WHERE event_type = 'roster_snapshot_taken' ORDER BY id")
                ->fetchAll(\PDO::FETCH_COLUMN)
        );
        $this->assertCount(2, $contexts);
        $this->assertSame($this->scoutYearId, $contexts[1]['scout_year_id']);
        $this->assertSame(0, $contexts[1]['sections_activated']);
        $this->assertSame(1, $contexts[1]['sections_deactivated']);
        // The first import turned on the two sections it created and
        // Staff d'U — created active, but not active BEFORE the import.
        $this->assertSame(0, $contexts[0]['sections_deactivated']);
    }

    private function scoutYear(string $label, string $start, string $end): int
    {
        $stmt = $this->pdo->prepare('INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES (?, ?, ?, 0)');
        $stmt->execute([$label, $start, $end]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * A Desk file with one animé in each of $sectionCodes.
     *
     * @param list<string> $sectionCodes
     */
    private function sectionRows(array $sectionCodes): string
    {
        $rows = [];
        foreach ($sectionCodes as $i => $code) {
            $rows[] = $this->row([
                'Tiers' => 'T7' . str_pad((string) $i, 2, '0', STR_PAD_LEFT),
                'Nom' => 'Section' . $i,
                'Section' => $code,
                'SECTION' => 'Section ' . $code,
                // Valid in whichever year the file is imported into.
                'Date début' => '',
            ]);
        }

        return $this->writeRows($rows);
    }

    private function sectionIsActive(string $deskCode): bool
    {
        $stmt = $this->pdo->prepare('SELECT is_active FROM sections WHERE desk_code = ?');
        $stmt->execute([$deskCode]);
        $value = $stmt->fetchColumn();
        $this->assertNotFalse($value, "section {$deskCode} does not exist");

        return (bool) $value;
    }

    private function importFixture(): \Core\Import\ImportResult
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'csv');
        copy($this->fixturePath, $tmpFile);
        return $this->service->import($tmpFile, $this->scoutYearId, 1);
    }

    private function importFixtureInto(int $scoutYearId): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'csv');
        copy($this->fixturePath, $tmpFile);
        $this->service->import($tmpFile, $scoutYearId, 1);
    }

    private function createScoutYear(string $label, string $startDate, string $endDate): int
    {
        $this->pdo->prepare('INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES (?, ?, ?, 0)')
            ->execute([$label, $startDate, $endDate]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sectionPeriodsClosedLines(): array
    {
        $rows = $this->pdo->query(
            "SELECT level, context FROM event_log WHERE category = 'core'
             AND event_type = 'section_periods_closed_by_import' ORDER BY id"
        )->fetchAll(\PDO::FETCH_ASSOC);

        // Keys sorted: MySQL 8 stores a JSON column with its keys reordered.
        return array_map(static function (array $row): array {
            $line = ['level' => $row['level']] + json_decode((string) $row['context'], true);
            ksort($line);

            return $line;
        }, $rows);
    }

    /**
     * Issue #1461: the periods an earlier year left open, closed by the
     * import of a later one, are journalled once per import — a count
     * and a year.
     */
    public function testImportingALaterYearJournalsThePeriodsItClosed(): void
    {
        $this->importFixture();
        $openPeriods = (int) $this->pdo->query(
            'SELECT COUNT(*) FROM member_section_periods WHERE end_date IS NULL'
        )->fetchColumn();
        $this->assertGreaterThan(0, $openPeriods);

        $nextYearId = $this->createScoutYear('2026-2027', '2026-09-01', '2027-08-31');
        $this->importFixtureInto($nextYearId);

        $this->assertSame(
            [['closed' => $openPeriods, 'level' => 'info', 'scout_year_id' => $nextYearId]],
            $this->sectionPeriodsClosedLines()
        );
    }

    /**
     * Issue #1461: re-importing an earlier year after a later one closes
     * nothing of the later year, so no line is written.
     */
    public function testReImportingAnEarlierYearClosesNothingAndWritesNoLine(): void
    {
        $nextYearId = $this->createScoutYear('2026-2027', '2026-09-01', '2027-08-31');
        $this->importFixtureInto($nextYearId);

        $this->importFixture();

        $this->assertSame([], $this->sectionPeriodsClosedLines());
        $this->assertSame(0, (int) $this->pdo->query(
            'SELECT COUNT(*) FROM member_section_periods
             WHERE scout_year_id = ' . $nextYearId . ' AND end_date IS NOT NULL'
        )->fetchColumn());
    }

    public function testFullImportCycleCreatesMembersAndFunctions(): void
    {
        $result = $this->importFixture();

        $this->assertSame(3, $result->memberCount);
        $this->assertSame(5, $result->lineCount);
        $this->assertGreaterThan(0, $result->newFunctionsCount);
    }

    public function testMembersCreatedInDatabase(): void
    {
        $this->importFixture();

        $stmt = $this->pdo->query('SELECT COUNT(*) FROM members');
        $this->assertSame(3, (int) $stmt->fetchColumn());
    }

    public function testMemberYearsCreated(): void
    {
        $this->importFixture();

        $stmt = $this->pdo->query('SELECT COUNT(*) FROM member_years');
        $this->assertSame(3, (int) $stmt->fetchColumn());
    }

    public function testReImportUpdatesExistingDataNoDuplicates(): void
    {
        $this->importFixture();

        // Re-import (need a fresh service because MappingResolver has state)
        $this->service = $this->createService();
        $tmpFile = tempnam(sys_get_temp_dir(), 'csv');
        copy($this->fixturePath, $tmpFile);
        $result = $this->service->import($tmpFile, $this->scoutYearId, 1);

        // Should still have 3 members, not 6
        $stmt = $this->pdo->query('SELECT COUNT(*) FROM members');
        $this->assertSame(3, (int) $stmt->fetchColumn());

        $stmt = $this->pdo->query('SELECT COUNT(*) FROM member_years');
        $this->assertSame(3, (int) $stmt->fetchColumn());

        $this->assertSame(3, $result->memberCount);
    }

    /**
     * Issue #2184: a Windows-1252 file used to be stored with control
     * characters in place of « ’ » and « œ ». Importing the year again
     * repairs the name and the street, on the same member.
     */
    public function testReImportingRepairsADamagedNameWithoutCreatingASecondMember(): void
    {
        $content = (string) file_get_contents($this->fixturePath);
        $renamed = static fn(string $name, string $street): string => str_replace(
            ['Dupont;', 'Rue de la Liberté;'],
            [$name . ';', $street . ';'],
            $content
        );

        $this->importContent($renamed("D\u{92}H\u{9C}dt", "Rue du Sacré-C\u{9C}ur"));
        $this->service = $this->createService();
        $this->importContent((string) mb_convert_encoding(
            $renamed('D’Hœdt', 'Rue du Sacré-Cœur'),
            'Windows-1252',
            'UTF-8'
        ));

        $this->assertSame(3, (int) $this->pdo->query('SELECT COUNT(*) FROM members')->fetchColumn());
        $names = $this->decrypted('SELECT last_name_encrypted FROM member_years', 'member_years.last_name');
        $this->assertContains('D’Hœdt', $names);
        $streets = $this->decrypted('SELECT street_encrypted FROM member_addresses', 'member_addresses.street');
        $this->assertContains('Rue du Sacré-Cœur', $streets);
        $this->assertDoesNotMatchRegularExpression('/[\x{80}-\x{9F}]/u', implode('', [...$names, ...$streets]));
    }

    private function importContent(string $content): void
    {
        $tmpFile = (string) tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($tmpFile, $content);
        $this->service->import($tmpFile, $this->scoutYearId, 1);
    }

    /**
     * @return list<string>
     */
    private function decrypted(string $sql, string $field): array
    {
        $values = [];
        foreach ($this->pdo->query($sql)->fetchAll(\PDO::FETCH_COLUMN) as $value) {
            if ($value !== null) {
                $values[] = $this->encryption->decrypt((string) $value, $field);
            }
        }

        return $values;
    }

    /**
     * Issue #722: a section totem (« Akela ») is set by a chief, never by
     * Desk — so a re-import, which rewrites the Desk totem, must leave it.
     */
    public function testASectionTotemSurvivesAReImport(): void
    {
        $this->importFixture();
        $memberYearId = (int) $this->pdo->query('SELECT id FROM member_years ORDER BY id LIMIT 1')->fetchColumn();
        $sectionId = (int) $this->pdo->query('SELECT id FROM sections ORDER BY id LIMIT 1')->fetchColumn();
        $totems = new \Core\Member\Repository\MemberSectionTotemRepository($this->pdo, $this->encryption);
        $totems->set($memberYearId, $sectionId, 'Akela');

        $this->service = $this->createService();
        $this->importFixture();

        $this->assertSame(
            (string) $memberYearId,
            (string) $this->pdo->query('SELECT id FROM member_years ORDER BY id LIMIT 1')->fetchColumn(),
            'the import updates the member-year in place'
        );
        $this->assertSame([$sectionId => 'Akela'], $totems->forMemberYears([$memberYearId])[$memberYearId] ?? []);
    }

    public function testImportJournalEntryCreated(): void
    {
        $this->importFixture();

        $stmt = $this->pdo->query('SELECT COUNT(*) FROM import_journal');
        $this->assertSame(1, (int) $stmt->fetchColumn());

        $stmt = $this->pdo->query('SELECT * FROM import_journal LIMIT 1');
        $journal = $stmt->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame($this->scoutYearId, (int) $journal['scout_year_id']);
        $this->assertSame(3, (int) $journal['member_count']);
    }

    public function testImportCreatesStaffduSection(): void
    {
        $this->importFixture();

        $stmt = $this->pdo->query("SELECT is_active FROM sections WHERE desk_code = 'STAFFDU'");
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotFalse($row);
        $this->assertSame(1, (int) $row['is_active']);
    }

    public function testImportSyncsExistingAdminFunctionsIntoStaffdu(): void
    {
        $this->importFixture();

        // The fixture's "Intendant d'unité" CSV row has no Section/Branche
        // column, so it always imports with section_id NULL — the exact
        // shape a future chef d'unité function has once confirmed on Config
        // Desk (role is only ever set post-import, never by the CSV itself).
        $stmt = $this->pdo->prepare(
            'SELECT mf.id, mf.function_id FROM member_functions mf
             JOIN functions f ON mf.function_id = f.id
             WHERE mf.section_id IS NULL AND f.desk_code = ?'
        );
        $stmt->execute(["Intendant d'unité"]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotFalse($row, 'fixture must contain a function row with no section');
        $functionId = (int) $row['function_id'];

        // Simulate that function being confirmed as chef d'unité on Config
        // Desk before the next import runs.
        $this->pdo->exec("UPDATE functions SET role = 'admin' WHERE id = {$functionId}");

        $this->service = $this->createService();
        $tmpFile = tempnam(sys_get_temp_dir(), 'csv');
        copy($this->fixturePath, $tmpFile);
        $this->service->import($tmpFile, $this->scoutYearId, 1);

        $stmt = $this->pdo->query("SELECT id FROM sections WHERE desk_code = 'STAFFDU'");
        $staffduId = (int) $stmt->fetchColumn();

        $stmt = $this->pdo->prepare('SELECT section_id FROM member_functions WHERE function_id = ?');
        $stmt->execute([$functionId]);
        $this->assertSame($staffduId, (int) $stmt->fetchColumn());
    }

    /**
     * The import no longer deletes the file it is handed — it keeps an
     * encrypted copy of it instead (SECURITY.md §13), and closing the
     * plaintext window is `ImportController`'s `finally`, which owns the
     * deposited file because it is the one that wrote it.
     *
     * That reversal is why the reference dataset can now replay its
     * committed exports without them being consumed.
     */
    public function testTheDepositedFileIsLeftForItsOwnerToDelete(): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'csv');
        copy($this->fixturePath, $tmpFile);

        $this->service->import($tmpFile, $this->scoutYearId, 1);

        $this->assertFileExists($tmpFile);
        unlink($tmpFile);
    }

    public function testTheConsumedCsvIsKeptEncryptedAndAttachedToItsImport(): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'csv');
        copy($this->fixturePath, $tmpFile);
        $this->service->import($tmpFile, $this->scoutYearId, 1);
        unlink($tmpFile);

        $row = $this->pdo->query(
            'SELECT ij.id AS import_id, f.id AS file_id, f.role_min, f.encrypted, f.owner_type, f.owner_id, f.relative_path
             FROM import_journal ij JOIN files f ON f.id = ij.file_id'
        )->fetch(\PDO::FETCH_ASSOC);

        $this->assertIsArray($row, 'The import must have kept its CSV.');
        $this->assertSame('admin', $row['role_min']);
        $this->assertSame(1, (int) $row['encrypted']);
        $this->assertSame('desk_import', $row['owner_type']);
        $this->assertSame((int) $row['import_id'], (int) $row['owner_id']);

        // On disk, and not in clear: the stored bytes must not be the CSV.
        $onDisk = file_get_contents($this->storagePath . '/' . $row['relative_path']);
        $this->assertIsString($onDisk);
        $this->assertStringNotContainsString('Dupont', $onDisk);
        $this->assertStringNotContainsString('jean.dupont@example.com', $onDisk);

        // And it comes back out through the storage service, unchanged.
        $storage = new \Core\File\EncryptedFileStorageService(
            new \Core\File\FileRepository($this->pdo),
            $this->encryption,
            $this->storagePath
        );
        $this->assertStringContainsString('Dupont', $storage->retrieve((int) $row['file_id']));
    }

    public function testTheFirstImportOfASeasonStoresAnUnavailableDiff(): void
    {
        $this->importFixture();

        $importId = (int) $this->pdo->query('SELECT id FROM import_journal')->fetchColumn();
        $diff = (new \Core\Import\ImportJournalRepository($this->pdo))->findDiff($importId);

        $this->assertNotNull($diff, 'Every import stores a diff, even when there is nothing to compare against.');
        $this->assertFalse($diff->available);
        $this->assertSame(\Core\Import\ImportDiff::UNAVAILABLE_FIRST_OF_SEASON, $diff->unavailableReason);
    }

    public function testTheSecondImportStoresARealDiffAgainstTheFirst(): void
    {
        $this->importFixture();
        $firstImportId = (int) $this->pdo->query('SELECT id FROM import_journal')->fetchColumn();

        $this->importFixture();
        $secondImportId = (int) $this->pdo->query('SELECT MAX(id) FROM import_journal')->fetchColumn();

        $diff = (new \Core\Import\ImportJournalRepository($this->pdo))->findDiff($secondImportId);

        $this->assertNotNull($diff);
        $this->assertTrue($diff->available);
        $this->assertSame($firstImportId, $diff->previousImportId);
        // Same file twice: nothing moved, and saying so is not the same
        // as having nothing to say.
        $this->assertTrue($diff->isEmpty());
    }

    public function testTheFirstImportReportsTheFunctionsItHadToCreate(): void
    {
        $this->importFixture();
        $this->importFixture();

        $secondImportId = (int) $this->pdo->query('SELECT MAX(id) FROM import_journal')->fetchColumn();
        $diff = (new \Core\Import\ImportJournalRepository($this->pdo))->findDiff($secondImportId);

        $this->assertNotNull($diff);
        // The second import creates nothing: the fixture's functions,
        // sections and tariffs all already exist.
        $this->assertSame([], $diff->newFunctionIds);
        $this->assertSame([], $diff->newSectionIds);
    }

    public function testTheSnapshotIsAttachedToItsImport(): void
    {
        $this->importFixture();

        $row = $this->pdo->query(
            'SELECT s.import_journal_id, ij.id FROM fees_roster_snapshots s
             JOIN import_journal ij ON ij.id = s.import_journal_id'
        )->fetch(\PDO::FETCH_ASSOC);

        $this->assertIsArray($row);
        $this->assertSame((int) $row['id'], (int) $row['import_journal_id']);
    }

    public function testPersonalDataIsEncryptedInDatabase(): void
    {
        $this->importFixture();

        $stmt = $this->pdo->query('SELECT first_name_encrypted, last_name_encrypted FROM member_years LIMIT 1');
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        // Encrypted data should not be readable as plain text
        $this->assertNotSame('Jean', $row['first_name_encrypted']);
        $this->assertNotSame('Dupont', $row['last_name_encrypted']);

        // But decryption should work
        $firstName = $this->encryption->decrypt($row['first_name_encrypted'], 'member_years.first_name');
        $this->assertContains($firstName, ['Jean', 'Sophie', 'Marc']);
    }

    public function testEmailBlindIndexIsCorrect(): void
    {
        $this->importFixture();

        $expectedIndex = $this->encryption->blindIndex('jean.dupont@example.com', 'email');

        $stmt = $this->pdo->prepare('SELECT id FROM member_years WHERE email_blind_index = ?');
        $stmt->execute([$expectedIndex]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        $this->assertNotFalse($row);
    }

    public function testUserAccountsAutoCreatedForMembersWithEmail(): void
    {
        $this->importFixture();

        // Should have created accounts for 3 members + 1 existing admin = at least 4
        $stmt = $this->pdo->query('SELECT COUNT(*) FROM user_accounts');
        $count = (int) $stmt->fetchColumn();
        $this->assertGreaterThanOrEqual(4, $count);

        // Check Jean's account
        $jeanIdx = $this->encryption->blindIndex('jean.dupont@example.com', 'email');
        $stmt = $this->pdo->prepare('SELECT id FROM user_accounts WHERE email_blind_index = ?');
        $stmt->execute([$jeanIdx]);
        $this->assertNotFalse($stmt->fetch());
    }

    public function testAddressesStoredCorrectly(): void
    {
        $this->importFixture();

        // T001 (Jean) has 2 addresses
        $stmt = $this->pdo->query(
            'SELECT COUNT(*) FROM member_addresses ma
             JOIN member_years my ON ma.member_year_id = my.id
             JOIN members m ON my.member_id = m.id
             WHERE m.desk_id = \'T001\''
        );
        $this->assertSame(2, (int) $stmt->fetchColumn());
    }

    public function testAddressBlindIndexComputedOnImport(): void
    {
        $this->importFixture();

        $stmt = $this->pdo->query(
            'SELECT ma.address_normalized_blind_index FROM member_addresses ma
             JOIN member_years my ON ma.member_year_id = my.id
             JOIN members m ON my.member_id = m.id
             WHERE m.desk_id = \'T001\' ORDER BY ma.id'
        );
        $blindIndexes = $stmt->fetchAll(\PDO::FETCH_COLUMN);

        $this->assertCount(2, $blindIndexes);
        foreach ($blindIndexes as $blindIndex) {
            $this->assertNotNull($blindIndex);
        }

        $expected = $this->encryption->blindIndex(
            \Core\Member\AddressNormalizer::normalize('Rue de la Liberté', '12', null, '1000'),
            'address'
        );
        $this->assertSame($expected, $blindIndexes[0]);
    }

    public function testFunctionsStoredCorrectly(): void
    {
        $this->importFixture();

        // T002 (Sophie) has 2 functions
        $stmt = $this->pdo->query(
            'SELECT COUNT(*) FROM member_functions mf
             JOIN member_years my ON mf.member_year_id = my.id
             JOIN members m ON my.member_id = m.id
             WHERE m.desk_id = \'T002\''
        );
        $this->assertSame(2, (int) $stmt->fetchColumn());
    }

    public function testSectionsReferencedByImportAreActive(): void
    {
        $this->importFixture();

        $stmt = $this->pdo->query("SELECT is_active FROM sections WHERE desk_code = 'SV025L1'");
        $this->assertSame(1, (int) $stmt->fetchColumn());

        $stmt = $this->pdo->query("SELECT is_active FROM sections WHERE desk_code = 'SV025B1'");
        $this->assertSame(1, (int) $stmt->fetchColumn());
    }

    public function testSectionNotReferencedByImportBecomesInactive(): void
    {
        // A section left over from a previous year, no longer in the CSV.
        $stmt = $this->pdo->prepare("INSERT INTO age_branches (desk_code, label, sort_order) VALUES ('ROU', 'Route', 60)");
        $stmt->execute();
        $branchId = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare('INSERT INTO sections (desk_code, age_branch_id, is_active) VALUES (?, ?, 1)');
        $stmt->execute(['OLD_SECTION', $branchId]);
        $oldSectionId = (int) $this->pdo->lastInsertId();

        $this->importFixture();

        $stmt = $this->pdo->prepare('SELECT is_active FROM sections WHERE id = ?');
        $stmt->execute([$oldSectionId]);
        $this->assertSame(0, (int) $stmt->fetchColumn());
    }

    public function testReimportReactivatesPreviouslyInactiveSection(): void
    {
        $this->importFixture();
        $this->pdo->exec("UPDATE sections SET is_active = 0 WHERE desk_code = 'SV025L1'");

        $this->service = $this->createService();
        $tmpFile = tempnam(sys_get_temp_dir(), 'csv');
        copy($this->fixturePath, $tmpFile);
        $this->service->import($tmpFile, $this->scoutYearId, 1);

        $stmt = $this->pdo->query("SELECT is_active FROM sections WHERE desk_code = 'SV025L1'");
        $this->assertSame(1, (int) $stmt->fetchColumn());
    }

    // ── one Desk row per (function × address) ─────────────────────────

    /** A sole function is stored as main after collapsing its address copies. */
    #[\PHPUnit\Framework\Attributes\DataProvider('unmarkedMainFlags')]
    public function testAnUnmarkedOnlyFunctionIsStoredAsMain(string $flag): void
    {
        $function = [
            'Tiers' => 'T900', 'FONCTION' => 'Intendant',
            'Branche' => '', 'Section' => '', 'Date début' => '',
            'Fonction principale' => $flag,
        ];
        $this->importRows([
            $this->row($function),
            $this->row(array_replace($function, [
                'Fonction principale' => 'false', "Type d'adresse" => 'Adresse secondaire', 'Rue' => 'Rue B',
            ])),
        ]);

        $this->assertSame(2, $this->addressCountFor('T900'));
        $this->assertSame(1, $this->functionCountFor('T900'));
        $stmt = $this->pdo->prepare(
            'SELECT mf.is_main_function, f.desk_code, f.role, f.confirmed FROM member_functions mf
             JOIN member_years my ON mf.member_year_id = my.id
             JOIN members m ON my.member_id = m.id
             JOIN functions f ON mf.function_id = f.id WHERE m.desk_id = ?'
        );
        $stmt->execute(['T900']);
        $stored = $stmt->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame(1, (int) $stored['is_main_function']);
        $this->assertSame('Intendant', $stored['desk_code']);
        $this->assertSame('identified', $stored['role']);
        $this->assertSame(0, (int) $stored['confirmed']);
    }

    /** @return iterable<string, array{string}> */
    public static function unmarkedMainFlags(): iterable
    {
        yield 'false' => ['false'];
        yield 'empty' => [''];
        yield 'case-insensitive false' => ['FALSE'];
    }

    /**
     * A Desk export emits ONE ROW PER (function × address), so a member
     * with two addresses and one function arrives as that function twice,
     * identical in every field. Written through as-is it became two
     * strictly identical `member_functions` rows and every reader without
     * a DISTINCT counted the person twice.
     */
    public function testTwoAddressesAndOneFunctionProduceOneFunctionRow(): void
    {
        $this->importRows([
            $this->row(['Tiers' => 'T900', 'Nom' => 'Leroy', 'Prenom' => 'Alix', 'Rue' => 'Rue A', 'No' => '1']),
            $this->row(['Tiers' => 'T900', 'Nom' => 'Leroy', 'Prenom' => 'Alix', 'Rue' => 'Rue B', 'No' => '2', "Type d'adresse" => 'Adresse secondaire']),
        ]);

        $this->assertSame(2, $this->addressCountFor('T900'), 'both addresses must survive');
        $this->assertSame(1, $this->functionCountFor('T900'));
    }

    /**
     * Issue #1100. A mailing wrote a status row for the member's Desk
     * address; Desk then gives the member another one. The import deletes
     * the former address's row — the row of the new one, written by the
     * next mailing, starts fresh — and leaves the member's own confirmed
     * secondary address alone.
     */
    public function testAChangedDeskAddressLosesTheStatusRowOfTheFormerOne(): void
    {
        $member = ['Tiers' => 'T950', 'Nom' => 'Leroy', 'Prenom' => 'Noa'];
        $this->importRows([$this->row($member + ['Email Tiers' => 'former@example.com'])]);
        $memberId = (int) $this->pdo->query("SELECT id FROM members WHERE desk_id = 'T950'")->fetchColumn();

        $memberEmails = new \Core\Member\MemberEmailRepository($this->pdo, $this->encryption);
        $memberEmails->findOrCreateDeskOverride($memberId, 'former@example.com');
        $memberEmails->create(
            $memberId,
            'alias@example.com',
            \Core\Member\MemberEmail::SOURCE_MANUAL,
            \Core\Member\MemberEmail::STATUS_VALID,
            null,
            null
        );

        // Re-imported unchanged, the address is still the member's: its row stays.
        $this->importRows([$this->row($member + ['Email Tiers' => 'former@example.com'])]);
        $this->assertNotNull($memberEmails->findByMemberAndEmail($memberId, 'former@example.com'));

        $this->importRows([$this->row($member + ['Email Tiers' => 'current@example.com'])]);

        $this->assertNull($memberEmails->findByMemberAndEmail($memberId, 'former@example.com'));
        $this->assertNotNull($memberEmails->findByMemberAndEmail($memberId, 'alias@example.com'));
    }

    /**
     * The other half of the same rule: two rows differing on ANY field
     * are two real functions. « Animateur / Louveteaux » and « Animateur /
     * Baladins » is the ordinary case, and merging them would lose
     * information rather than restore it.
     */
    public function testTheSameFunctionInTwoSectionsStaysTwoRows(): void
    {
        $this->importRows([
            $this->row(['Tiers' => 'T901', 'Nom' => 'Leroy', 'Prenom' => 'Camille']),
            $this->row([
                'Tiers' => 'T901', 'Nom' => 'Leroy', 'Prenom' => 'Camille',
                'Branche' => 'Baladins', 'Section' => 'SV025B1', 'Fonction principale' => 'false',
            ]),
        ]);

        $this->assertSame(2, $this->functionCountFor('T901'));
    }

    /**
     * Deduplication keeps the FIRST occurrence, so the main function
     * survives and stays at the head of the list —
     * Core\Member\MemberProfile::getMainFunction() falls back to the
     * first entry when nothing is flagged, and a reordering here would be
     * invisible until somebody's page named the wrong section.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unmarkedMainFlags')]
    public function testTheMainFunctionSurvivesDeduplicationAndStaysFirst(string $secondaryFlag): void
    {
        $this->importRows([
            $this->row(['Tiers' => 'T902', 'Nom' => 'Leroy', 'Prenom' => 'Dominique']),
            $this->row([
                'Tiers' => 'T902', 'Nom' => 'Leroy', 'Prenom' => 'Dominique',
                'Branche' => 'Baladins', 'Section' => 'SV025B1', 'Fonction principale' => $secondaryFlag,
            ]),
            $this->row(['Tiers' => 'T902', 'Nom' => 'Leroy', 'Prenom' => 'Dominique', 'Rue' => 'Rue B', "Type d'adresse" => 'Adresse secondaire']),
            $this->row([
                'Tiers' => 'T902', 'Nom' => 'Leroy', 'Prenom' => 'Dominique',
                'Rue' => 'Rue B', "Type d'adresse" => 'Adresse secondaire',
                'Branche' => 'Baladins', 'Section' => 'SV025B1', 'Fonction principale' => $secondaryFlag,
            ]),
        ]);

        $this->assertSame(2, $this->functionCountFor('T902'));

        $stmt = $this->pdo->prepare(
            'SELECT mf.is_main_function FROM member_functions mf
             JOIN member_years my ON mf.member_year_id = my.id
             JOIN members m ON my.member_id = m.id
             WHERE m.desk_id = ? ORDER BY mf.id'
        );
        $stmt->execute(['T902']);

        $this->assertSame([1, 0], array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN)));
    }

    /**
     * The view-model both member pages read is collapsed too, so a year
     * imported BEFORE this fix reads correctly without waiting for the
     * next import. The two rows are inserted by hand here for exactly
     * that reason — the importer would no longer write them.
     */
    public function testTwoIdenticalStoredRowsHydrateAsOneFunction(): void
    {
        $this->importRows([$this->row(['Tiers' => 'T903', 'Nom' => 'Leroy', 'Prenom' => 'Eli'])]);

        $stmt = $this->pdo->prepare(
            'SELECT mf.* FROM member_functions mf
             JOIN member_years my ON mf.member_year_id = my.id
             JOIN members m ON my.member_id = m.id WHERE m.desk_id = ?'
        );
        $stmt->execute(['T903']);
        $existing = $stmt->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($existing);

        $insert = $this->pdo->prepare(
            'INSERT INTO member_functions (member_year_id, function_id, section_id, age_branch_id, start_date, end_date, mandate_end, is_main_function)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $insert->execute([
            $existing['member_year_id'], $existing['function_id'], $existing['section_id'],
            $existing['age_branch_id'], $existing['start_date'], $existing['end_date'],
            $existing['mandate_end'], $existing['is_main_function'],
        ]);

        $this->assertSame(2, $this->functionCountFor('T903'), 'the fixture must really hold two rows');

        $sectionService = new \Core\Member\SectionService(
    new \Core\Member\Repository\SectionRepository(\Core\Database\Connection::withPdo($this->pdo)),
    new \Core\Member\Repository\MemberProfileRepository(\Core\Database\Connection::withPdo($this->pdo), $this->encryption, new \Core\Badge\MemberBadgeRepository($this->pdo))
);
        $profile = $sectionService->hydrateMemberProfile((int) $existing['member_year_id']);

        self::assertNotNull($profile);
        $this->assertCount(1, $profile->functions);

        $memberService = new \Core\Member\MemberService(
    new MemberYearRepository($this->pdo),
    new \Core\Member\Repository\MemberProfileRepository(\Core\Database\Connection::withPdo($this->pdo), $this->encryption)
);
        $single = $memberService->getMemberProfile((int) $existing['member_year_id']);

        self::assertNotNull($single);
        $this->assertCount(1, $single->functions, 'the single-member path must collapse them too');
    }

    // ── issue #854: a broken file is refused whole ───────────────────

    /**
     * The issue's « Terminé quand »: a file breaking a single rule is
     * refused in its entirety and NOTHING is written — no member, no
     * member_years, no login, no kept file (on disk or in `files`), no
     * import row, no roster snapshot. The one good line next to the bad
     * one is not imported either.
     */
    public function testARefusedFileWritesNothingAtAll(): void
    {
        try {
            $this->importRows([
                $this->row(['Tiers' => 'T910', 'Nom' => 'Valide', 'Email Tiers' => 'valide@example.com']),
                $this->row(['Tiers' => 'T911', 'Nom' => 'Casse', 'Date de naissance' => '28/11/20']),
            ]);
            self::fail('A file with an unreadable birth date must be refused.');
        } catch (\Core\Import\DeskImportRejectedException $e) {
            $this->assertStringContainsString(
                'Ligne 3 (T911) — Date de naissance « 28/11/20 » illisible : format attendu JJ/MM/AAAA.',
                $e->getMessage()
            );
        }

        $tables = [
            'members', 'member_years', 'member_functions', 'member_addresses',
            'files', 'import_journal', 'fees_roster_snapshots', 'fees_roster_snapshot_members',
        ];
        foreach ($tables as $table) {
            $this->assertSame(0, $this->countRows($table), "A refused import wrote into {$table}.");
        }
        // The importer's own account, created by setUp(), and nobody else.
        $this->assertSame(1, $this->countRows('user_accounts'), 'A refused import created a login.');
        $this->assertSame([], $this->filesUnder($this->storagePath), 'A refused import kept a copy of the file.');
    }

    /**
     * A failure inside the transaction — here the roster snapshot refused
     * by the database — rolls the import back and takes the encrypted copy
     * of the file with it: an import that never happened keeps no copy of
     * the unit's personal data. The failure reaches the caller.
     */
    public function testAnImportFailingInsideItsTransactionKeepsNoCopyOfTheFile(): void
    {
        $this->pdo->exec(
            "CREATE TRIGGER refuse_snapshot BEFORE INSERT ON fees_roster_snapshots
             BEGIN SELECT RAISE(ABORT, 'snapshot refused'); END"
        );

        try {
            $this->importRows([$this->row(['Tiers' => 'T930'])]);
            self::fail('A refused snapshot must fail the import.');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('snapshot refused', $e->getMessage());
        }

        foreach (['members', 'member_years', 'files', 'import_journal'] as $table) {
            $this->assertSame(0, $this->countRows($table), "A rolled-back import left a row in {$table}.");
        }
        $this->assertSame([], $this->filesUnder($this->storagePath), 'A rolled-back import kept a copy of the file.');
    }

    /**
     * The duplicate detection runs after the commit, and its failure — here
     * the table its candidates go to is gone — never undoes an import that
     * already succeeded: the member re-created under a new Desk code is
     * imported, and the import is journaled.
     */
    public function testAFailingDuplicateDetectionDoesNotUndoTheImport(): void
    {
        $this->pdo->prepare('INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES (?, ?, ?, 0)')
            ->execute(['2024-2025', '2024-09-01', '2025-08-31']);
        $earlierYearId = (int) $this->pdo->lastInsertId();
        $service = $this->createService(
            null,
            new \Core\Member\Duplicate\DuplicateMemberDetector(
                new \Core\Member\Duplicate\DuplicateMemberRepository($this->pdo, $this->encryption)
            )
        );
        $earlier = $this->writeRows([$this->row(['Tiers' => 'T940', 'Date début' => '01/09/2024'])]);
        $service->import($earlier, $earlierYearId, 1);
        unlink($earlier);
        $this->pdo->exec('DROP TABLE member_duplicate_candidates');

        $now = $this->writeRows([$this->row(['Tiers' => 'T941'])]);
        $result = $service->import($now, $this->scoutYearId, 1);
        unlink($now);

        $this->assertSame(1, $result->memberCount);
        $this->assertSame(2, $this->countRows('members'));
        $this->assertSame(2, $this->countRows('import_journal'));
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM members WHERE desk_id = ?');
        $statement->execute(['T941']);
        $this->assertSame(1, (int) $statement->fetchColumn());
    }

    /**
     * A refused RE-import leaves the roster exactly as the previous import
     * left it — the case the issue started from: a birth date column
     * damaged by a spreadsheet overwrote every good one.
     */
    public function testARefusedReImportLeavesThePreviousImportUntouched(): void
    {
        $this->importFixture();
        $before = $this->pdo->query(
            'SELECT member_id, is_active, birth_date_encrypted FROM member_years ORDER BY id'
        )->fetchAll(\PDO::FETCH_ASSOC);

        try {
            $this->importRows([$this->row(['Date de naissance' => ''])]);
            self::fail('A file with an empty birth date must be refused.');
        } catch (\Core\Import\DeskImportRejectedException) {
            // expected
        }

        $after = $this->pdo->query(
            'SELECT member_id, is_active, birth_date_encrypted FROM member_years ORDER BY id'
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertSame($before, $after);
        $this->assertSame('2012-03-15', $this->birthDateOf('T001'));
        $this->assertSame(1, $this->countRows('import_journal'));
        $this->assertSame(1, $this->countRows('files'));
    }

    /**
     * The journal keeps a count per rule and nothing else: no value, no
     * Tiers, no sentence of the refusal (SECURITY.md §13).
     */
    public function testARefusalIsJournaledAsCountsOnly(): void
    {
        try {
            $this->importRows([
                $this->row(['Tiers' => 'T920', 'Date de naissance' => '28/11/20', 'Courrier fédération' => 'VRAI']),
                $this->row(['Tiers' => 'T921', 'Date de naissance' => '', 'Email Tiers' => 'secret@']),
            ]);
            self::fail('The file must be refused.');
        } catch (\Core\Import\DeskImportRejectedException) {
            // expected
        }

        $entry = $this->pdo->query(
            "SELECT level, description, context FROM event_log WHERE event_type = 'desk_import_rejected'"
        )->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($entry, 'The refusal must be journaled.');

        $this->assertSame('warning', $entry['level']);
        $this->assertSame(
            [
                'scout_year_id' => $this->scoutYearId,
                'error_count' => 4,
                'errors_by_rule' => ['birth_date' => 2, 'boolean' => 1, 'email' => 1],
            ],
            json_decode((string) $entry['context'], true)
        );
        foreach (['T920', 'T921', '28/11/20', 'VRAI', 'secret@', 'Dupont', 'Jean'] as $leak) {
            $this->assertStringNotContainsString($leak, $entry['description'] . $entry['context']);
        }
    }

    // ── a refused or rolled-back import leaves a line (issue #1501) ──

    /**
     * @return array<int, array{level: string, user_account_id: ?string, description: string, context: string}>
     */
    private function journalRows(string $eventType): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT level, user_account_id, description, context FROM event_log WHERE event_type = ? ORDER BY id'
        );
        $stmt->execute([$eventType]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function testAFileWithTheWrongHeadersLeavesOneRefusalLineWithTheActingAccount(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($path, "Colonne A;Colonne B\nsecret-cell;autre\n");

        try {
            $this->service->import($path, $this->scoutYearId, 1);
            $this->fail('A file with the wrong headers must be refused.');
        } catch (\Core\Import\ImportException $e) {
            $this->assertSame(\Core\Import\ImportException::KIND_HEADERS, $e->refusalKind);
        } finally {
            @unlink($path);
        }

        $rows = $this->journalRows('desk_import_refused');
        $this->assertCount(1, $rows);
        $this->assertSame('warning', $rows[0]['level']);
        $this->assertSame('1', (string) $rows[0]['user_account_id']);
        $this->assertSame(
            ['scout_year_id' => $this->scoutYearId, 'reason' => 'headers'],
            json_decode($rows[0]['context'], true)
        );
        foreach (['secret-cell', 'Colonne A', 'import_', '.csv'] as $leak) {
            $this->assertStringNotContainsString($leak, $rows[0]['description'] . $rows[0]['context']);
        }
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM members')->fetchColumn());
    }

    public function testAnEmptyFileIsRefusedWithTheFormatReason(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'csv');

        try {
            $this->service->import($path, $this->scoutYearId, 1);
            $this->fail('An empty file must be refused.');
        } catch (\Core\Import\ImportException) {
            // expected
        } finally {
            @unlink($path);
        }

        $rows = $this->journalRows('desk_import_refused');
        $this->assertCount(1, $rows);
        $this->assertSame('format', json_decode($rows[0]['context'], true)['reason']);
    }

    public function testAYearThatDoesNotExistIsRefusedWithTheOtherReason(): void
    {
        try {
            $this->service->import($this->fixturePath, 999999, 1);
            $this->fail('An unknown scout year must be refused.');
        } catch (\Core\Import\ImportException) {
            // expected
        }

        $rows = $this->journalRows('desk_import_refused');
        $this->assertCount(1, $rows);
        $this->assertSame(['scout_year_id' => 999999, 'reason' => 'other'], json_decode($rows[0]['context'], true));
    }

    public function testARefusalAlreadyJournaledRuleByRuleAddsNoSecondLine(): void
    {
        try {
            $this->importRows([$this->row(['Tiers' => 'T920', 'Date de naissance' => '28/11/20'])]);
            $this->fail('The file must be refused.');
        } catch (\Core\Import\DeskImportRejectedException) {
            // expected
        }

        $this->assertCount(1, $this->journalRows('desk_import_rejected'));
        $this->assertSame([], $this->journalRows('desk_import_refused'));
    }

    public function testAnErrorInTheTransactionLeavesARolledBackLineAndImportsNothing(): void
    {
        $registry = new \Core\Import\DeskImportListenerRegistry();
        $registry->register(new class implements \Core\Import\DeskImportListener {
            public function onDeskImportCompleted(int $scoutYearId, array $activeMemberIds): void
            {
                throw new \LogicException('Jean Dupont, 12 rue des Lilas');
            }
        });
        $service = $this->createService(null, null, $registry);
        $tmpFile = tempnam(sys_get_temp_dir(), 'csv');
        copy($this->fixturePath, $tmpFile);

        try {
            $service->import($tmpFile, $this->scoutYearId, 1);
            $this->fail('The listener failure must surface.');
        } catch (\LogicException) {
            // expected
        } finally {
            @unlink($tmpFile);
        }

        $rows = $this->journalRows('desk_import_rolled_back');
        $this->assertCount(1, $rows);
        $this->assertSame('warning', $rows[0]['level']);
        $this->assertSame('1', (string) $rows[0]['user_account_id']);
        $this->assertSame(
            ['scout_year_id' => $this->scoutYearId, 'error_class' => \LogicException::class],
            json_decode($rows[0]['context'], true)
        );
        $this->assertStringNotContainsString('Dupont', $rows[0]['description'] . $rows[0]['context']);
        foreach (['members', 'member_years', 'import_journal', 'files'] as $table) {
            $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn(), $table);
        }
        $this->assertSame([], $this->journalRows('desk_import_refused'));
    }

    /**
     * The journal being unable to write must neither keep the encrypted
     * copy of a rolled-back file on disk nor hide the failure that rolled
     * the import back.
     */
    public function testAJournalThatCannotBeWrittenNeitherKeepsTheEncryptedCopyNorHidesTheFailure(): void
    {
        $registry = new \Core\Import\DeskImportListenerRegistry();
        $registry->register(new class implements \Core\Import\DeskImportListener {
            public function onDeskImportCompleted(int $scoutYearId, array $activeMemberIds): void
            {
                throw new \LogicException('the original failure');
            }
        });
        $brokenJournal = new \Core\Journal\JournalService(
            new class ($this->pdo) extends \Core\Journal\JournalRepository {
                public function insert(
                    string $category,
                    string $type,
                    string $level,
                    string $description,
                    ?string $contextJson,
                    ?int $userId,
                    ?string $ipAddress = null
                ): void {
                    throw new \PDOException('event_log is unwritable');
                }
            }
        );
        $service = $this->createService(null, null, $registry, $brokenJournal);
        $tmpFile = tempnam(sys_get_temp_dir(), 'csv');
        copy($this->fixturePath, $tmpFile);

        try {
            $service->import($tmpFile, $this->scoutYearId, 1);
            $this->fail('The listener failure must surface.');
        } catch (\LogicException $e) {
            $this->assertSame('the original failure', $e->getMessage());
        } finally {
            @unlink($tmpFile);
        }

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM files')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM members')->fetchColumn());
    }

    /** Rule 2: whatever shape Desk wrote, the birth date is stored as Y-m-d. */
    public function testTheBirthDateIsStoredAsIsoWhateverShapeDeskUsed(): void
    {
        $this->importRows([
            $this->row(['Tiers' => 'T930', 'Date de naissance' => '28/11/2020']),
            $this->row(['Tiers' => 'T931', 'Date de naissance' => '2019-05-22']),
            $this->row(['Tiers' => 'T932', 'Date de naissance' => '03-04-2015']),
        ]);

        $this->assertSame('2020-11-28', $this->birthDateOf('T930'));
        $this->assertSame('2019-05-22', $this->birthDateOf('T931'));
        $this->assertSame('2015-04-03', $this->birthDateOf('T932'));
    }

    /** Rule 11: the function dates go through the same reader. */
    public function testTheFunctionDatesAreStoredAsIso(): void
    {
        $this->importRows([
            $this->row([
                'Tiers' => 'T940',
                'Date début' => '01/09/2020',
                'Date fin' => '2026-08-31',
                'fin de mandat' => '31-08-2027',
            ]),
        ]);

        $stmt = $this->pdo->prepare(
            'SELECT mf.start_date, mf.end_date, mf.mandate_end FROM member_functions mf
             JOIN member_years my ON mf.member_year_id = my.id
             JOIN members m ON my.member_id = m.id WHERE m.desk_id = ?'
        );
        $stmt->execute(['T940']);

        $this->assertSame(
            ['start_date' => '2020-09-01', 'end_date' => '2026-08-31', 'mandate_end' => '2027-08-31'],
            $stmt->fetch(\PDO::FETCH_ASSOC)
        );
    }

    /**
     * The display half of the issue: a Desk birth date written
     * `15/03/2012` used to be stored verbatim, and `date_fr` — which both
     * member pages use — and the printed health sheet both read only
     * Y-m-d, so they showed nothing. Stored as Y-m-d, it shows.
     */
    public function testAnImportedBirthDateIsDisplayedOnTheMemberPagesAndTheHealthSheet(): void
    {
        $this->importFixture();

        $memberYearId = (int) $this->pdo->query(
            "SELECT my.id FROM member_years my JOIN members m ON m.id = my.member_id WHERE m.desk_id = 'T001'"
        )->fetchColumn();
        $memberService = new \Core\Member\MemberService(
            new MemberYearRepository($this->pdo),
            new \Core\Member\Repository\MemberProfileRepository(
                \Core\Database\Connection::withPdo($this->pdo),
                $this->encryption
            )
        );
        $profile = $memberService->getMemberProfile($memberYearId);

        $this->assertSame('15/03/2012', \Core\View\DateFilterExtension::dateFr($profile->birthDate));
        $this->assertSame(
            '15/03/2012',
            \Modules\OfficialDocuments\Service\HealthSheetFilling::values(
                $profile,
                \Modules\OfficialDocuments\Value\HealthSheet::empty()
            )['member_birth_date']
        );
    }

    /**
     * Rule 13 is measured against the scout year the file is imported
     * INTO: the same line is refused for the year before and accepted for
     * its own.
     */
    public function testAFunctionStartingAfterTheTargetedYearIsRefused(): void
    {
        $this->pdo->exec(
            "INSERT INTO scout_years (label, start_date, end_date, is_current)
             VALUES ('2024-2025', '2024-09-01', '2025-08-31', 0)"
        );
        $previousYearId = (int) $this->pdo->lastInsertId();

        $path = $this->writeRows([$this->row(['Date début' => '01/09/2025'])]);

        try {
            $this->service->import($path, $previousYearId, 1);
            self::fail('A function starting after 31/08/2025 cannot belong to 2024-2025.');
        } catch (\Core\Import\DeskImportRejectedException $e) {
            $this->assertSame(\Core\Import\DeskImportRule::FUNCTION_AFTER_YEAR, $e->errors[0]->rule);
        }

        $this->service->import($path, $this->scoutYearId, 1);
        $this->assertSame(1, $this->countRows('members'));
    }

    private function birthDateOf(string $deskId): ?string
    {
        $stmt = $this->pdo->prepare(
            'SELECT my.birth_date_encrypted FROM member_years my
             JOIN members m ON my.member_id = m.id WHERE m.desk_id = ?'
        );
        $stmt->execute([$deskId]);
        $encrypted = $stmt->fetchColumn();

        return is_string($encrypted) ? $this->encryption->decrypt($encrypted, 'member_years.birth_date') : null;
    }

    private function countRows(string $table): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
    }

    /** @return list<string> every regular file below $directory */
    private function filesUnder(string $directory): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    // ── CSV composition helpers ───────────────────────────────────────

    /**
     * One CSV line, built from the sample export's own header and its
     * second data line, with the named columns overridden. Composing from
     * the committed fixture rather than writing a header out by hand is
     * what keeps these cases valid when the Desk format gains a column.
     *
     * @param array<string, string> $overrides
     * @return array<int, string>
     */
    private function row(array $overrides): array
    {
        $lines = file($this->fixturePath, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($lines);
        $header = str_getcsv($lines[0], ';', '"', '\\');
        $template = str_getcsv($lines[1], ';', '"', '\\');

        foreach ($overrides as $column => $value) {
            $index = array_search($column, $header, true);
            self::assertIsInt($index, "unknown CSV column '{$column}'");
            $template[$index] = $value;
        }

        return $template;
    }

    /**
     * @param array<int, array<int, string>> $rows
     */
    private function importRows(array $rows): void
    {
        $this->service->import($this->writeRows($rows), $this->scoutYearId, 1);
    }

    /**
     * @param array<int, array<int, string>> $rows
     */
    private function writeRows(array $rows): string
    {
        $lines = file($this->fixturePath, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($lines);

        $path = (string) tempnam(sys_get_temp_dir(), 'csv');
        $handle = fopen($path, 'w');
        self::assertNotFalse($handle);
        fwrite($handle, $lines[0] . "\n");
        foreach ($rows as $row) {
            fputcsv($handle, $row, ';', '"', '\\');
        }
        fclose($handle);

        return $path;
    }

    private function functionCountFor(string $deskId): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM member_functions mf
             JOIN member_years my ON mf.member_year_id = my.id
             JOIN members m ON my.member_id = m.id
             WHERE m.desk_id = ?'
        );
        $stmt->execute([$deskId]);

        return (int) $stmt->fetchColumn();
    }

    private function addressCountFor(string $deskId): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM member_addresses ma
             JOIN member_years my ON ma.member_year_id = my.id
             JOIN members m ON my.member_id = m.id
             WHERE m.desk_id = ?'
        );
        $stmt->execute([$deskId]);

        return (int) $stmt->fetchColumn();
    }
}
