<?php

declare(strict_types=1);

namespace Tests\Modules\MassMail\Service;

use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Badge\MemberBadgeRepository;
use Core\Database\Connection;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;
use Core\Member\SectionService;
use Tests\Modules\MassMail\MassMailAccessFactory;
use Core\Security\EncryptionService;
use Modules\MassMail\Repository\AudienceRepository;
use Modules\MassMail\Repository\MemberResolutionRepository;
use Modules\MassMail\Service\AudienceImportException;
use Modules\MassMail\Service\AudienceImportService;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\MassMail\MassMailTestHelper;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class AudienceImportServiceTest extends TestCase
{
    private \PDO $pdo;
    private AudienceImportService $service;
    private AudienceRepository $audienceRepository;
    private EncryptionService $encryption;
    /** @var string[] */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        MassMailTestHelper::createTables($this->pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->encryption = $encryption;
        $this->audienceRepository = new AudienceRepository($this->pdo, $encryption);
        $this->service = new AudienceImportService(
            $this->audienceRepository,
            new MemberResolutionRepository($this->pdo, $encryption),
            new JournalService(new JournalRepository($this->pdo)),
            MassMailAccessFactory::create($this->pdo, $encryption, new SectionService(
                new SectionRepository(Connection::withPdo($this->pdo)),
                new MemberProfileRepository(
                    Connection::withPdo($this->pdo),
                    $encryption,
                    new MemberBadgeRepository($this->pdo)
                )
            ))
        );
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }
    }

    public function testTheJournalSaysWhichMembersTheTiersColumnReached(): void
    {
        [$year, $own, $other] = $this->seedSections();
        $this->staffMember('CHEF', 'chef@example.test', $year, $own);
        $mine = $this->identifiedMember('100', $year, $own);
        $elsewhere = $this->identifiedMember('200', $year, $other);
        $former = $this->createMember('300');

        $path = $this->writeXlsx([['Tiers'], ['100'], ['200'], ['300'], ['100']]);
        $this->service->import($path, 'f.xlsx', 7, 'chef@example.test');

        $line = $this->journalLine();
        $this->assertSame('warning', $line['level']);
        $context = $line['context'];
        $this->assertSame(4, $context['tiers_row_count']);
        $this->assertSame(2, $context['outside_sections_count']);
        $this->assertSame(1, $context['former_member_count']);
        $this->assertSame([$mine, $elsewhere, $former], $context['member_ids']);
        $this->assertStringNotContainsString('example.test', (string) json_encode($context));
    }

    /** A chef d'unité targets every section: only a former member stands out. */
    public function testAUnitWideImportIsOrdinaryUnlessItReachesAFormerMember(): void
    {
        [$year, $own, $other] = $this->seedSections();
        $this->identifiedMember('200', $year, $other);
        $this->createMember('300');

        $this->service->import($this->writeXlsx([['Tiers'], ['200']]), 'f.xlsx', 7, 'cu@example.test', true);
        $line = $this->journalLine();
        $this->assertSame('info', $line['level']);
        $this->assertSame(1, $line['context']['outside_sections_count']);

        $this->pdo->exec('DELETE FROM event_log');
        $this->service->import($this->writeXlsx([['Tiers'], ['300']]), 'f.xlsx', 7, 'cu@example.test', true);
        $this->assertSame('warning', $this->journalLine()['level']);
    }

    public function testAFileOfOnesOwnSectionIsAnOrdinaryLine(): void
    {
        [$year, $own] = $this->seedSections();
        $this->staffMember('CHEF', 'chef@example.test', $year, $own);
        $mine = $this->identifiedMember('100', $year, $own);

        $path = $this->writeXlsx([['Tiers'], ['100']]);
        $this->service->import($path, 'f.xlsx', 7, 'chef@example.test');

        $line = $this->journalLine();
        $this->assertSame('info', $line['level']);
        $this->assertSame(0, $line['context']['outside_sections_count']);
        $this->assertSame(0, $line['context']['former_member_count']);
        $this->assertSame([$mine], $line['context']['member_ids']);
    }

    public function testBeyondTheBoundOnlyTheCountsAreKept(): void
    {
        $rows = [['Tiers']];
        for ($i = 1; $i <= AudienceImportService::MAX_JOURNALED_MEMBER_IDS + 1; $i++) {
            $this->createMember('M' . $i);
            $rows[] = ['M' . $i];
        }

        $this->service->import($this->writeXlsx($rows), 'f.xlsx', 7, null);

        $context = $this->journalLine()['context'];
        $this->assertSame(AudienceImportService::MAX_JOURNALED_MEMBER_IDS + 1, $context['former_member_count']);
        $this->assertArrayNotHasKey('member_ids', $context);
    }

    /** @return array{level: string, context: array<string, mixed>} */
    private function journalLine(): array
    {
        $row = $this->pdo->query(
            "SELECT level, context FROM event_log WHERE event_type = 'audience_imported'"
        )->fetch(\PDO::FETCH_ASSOC);

        return ['level' => (string) $row['level'], 'context' => json_decode((string) $row['context'], true)];
    }

    /** @return array{0: int, 1: int, 2: int} the year, one section, another */
    private function seedSections(): array
    {
        [$label, $start, $end] = DatabaseTestHelper::scoutYear();
        $this->pdo->prepare(
            'INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES (?, ?, ?, 1)'
        )->execute([$label, $start, $end]);
        $year = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO age_branches (desk_code, label, sort_order) VALUES (?, ?, 1)')
            ->execute(['LOU', 'Louveteaux']);
        $branch = (int) $this->pdo->lastInsertId();
        $sections = [];
        $insert = $this->pdo->prepare('INSERT INTO sections (desk_code, age_branch_id, name) VALUES (?, ?, ?)');
        foreach (['LOU01', 'LOU02'] as $code) {
            $insert->execute([$code, $branch, $code]);
            $sections[] = (int) $this->pdo->lastInsertId();
        }

        return [$year, $sections[0], $sections[1]];
    }

    private function staffMember(string $deskId, string $email, int $year, int $sectionId): int
    {
        return $this->member($deskId, $email, $year, $sectionId, 'chief');
    }

    private function identifiedMember(string $deskId, int $year, int $sectionId): int
    {
        return $this->member($deskId, 'famille-' . $deskId . '@example.test', $year, $sectionId, 'identified');
    }

    private function member(string $deskId, string $email, int $year, int $sectionId, string $role): int
    {
        $memberId = $this->createMember($deskId);
        $this->pdo->prepare(
            'INSERT INTO member_years
                (member_id, scout_year_id, first_name_encrypted, last_name_encrypted,
                 email_encrypted, email_blind_index)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            $memberId,
            $year,
            $this->encryption->encrypt($deskId, 'member_years.first_name'),
            $this->encryption->encrypt('Famille', 'member_years.last_name'),
            $this->encryption->encrypt($email, 'member_years.email'),
            $this->encryption->blindIndex(EncryptionService::normalizeEmailForIndex($email), 'email'),
        ]);
        $memberYearId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO functions (desk_code, label, role, confirmed) VALUES (?, ?, ?, 1)')
            ->execute(['F-' . $deskId, 'Fonction ' . $deskId, $role]);
        $this->pdo->prepare(
            'INSERT INTO member_functions (member_year_id, function_id, section_id, is_main_function)
             VALUES (?, ?, ?, 1)'
        )->execute([$memberYearId, (int) $this->pdo->lastInsertId(), $sectionId]);

        return $memberId;
    }

    private function createMember(string $deskId): int
    {
        $stmt = $this->pdo->prepare('INSERT INTO members (desk_id) VALUES (?)');
        $stmt->execute([$deskId]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param array<int, array<int, string>> $rows Header row included.
     */
    private function writeXlsx(array $rows, string $sheetTitle = 'Feuille1', ?callable $configure = null): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle($sheetTitle);
        foreach ($rows as $rowIndex => $cells) {
            foreach ($cells as $colIndex => $value) {
                $sheet->setCellValueExplicit([$colIndex + 1, $rowIndex + 1], $value, DataType::TYPE_STRING);
            }
        }
        if ($configure !== null) {
            $configure($spreadsheet);
        }

        $path = tempnam(sys_get_temp_dir(), 'mm_audience_') . '.xlsx';
        (new Xlsx($spreadsheet))->save($path);
        $this->tempFiles[] = $path;
        return $path;
    }

    public function testImportsAMixedTiersAndEmailFile(): void
    {
        $memberId = $this->createMember('456789');
        $path = $this->writeXlsx([
            ['Tiers', 'Email', 'Prenom', 'Montant'],
            ['456789', '', 'Louis', '145'],
            ['', 'parent@example.be', 'Emma', '80'],
        ], 'Camp');

        $result = $this->service->import($path, 'convocations.xlsx', 7, null);

        $this->assertSame([], $result->warnings);
        $audience = $result->audience;
        $this->assertSame('convocations.xlsx', $audience->sourceFilename);
        $this->assertSame('Camp', $audience->sheetName);
        $this->assertSame(['Tiers', 'Email', 'Prenom', 'Montant'], $audience->columns);
        $this->assertSame(2, $audience->rowCount);
        $this->assertSame(7, $audience->createdBy);

        $rows = $this->audienceRepository->findRowsByAudience($audience->id);
        $this->assertCount(2, $rows);
        $this->assertSame($memberId, $rows[0]->memberId);
        $this->assertNull($rows[0]->email);
        $this->assertSame(2, $rows[0]->rowIndex);
        $this->assertSame(['Tiers' => '456789', 'Email' => '', 'Prenom' => 'Louis', 'Montant' => '145'], $rows[0]->data);
        $this->assertNull($rows[1]->memberId);
        $this->assertSame('parent@example.be', $rows[1]->email);
        // The tracking page's « ligne N », read without decrypting a row.
        $this->assertSame(
            [$rows[0]->id => $rows[0]->rowIndex, $rows[1]->id => $rows[1]->rowIndex],
            $this->audienceRepository->findRowIndexesByAudience($audience->id)
        );
    }

    /**
     * Issue #2189: an unformatted number arrives as French Excel shows it,
     * a formatted one and a text exactly as before.
     */
    public function testNumbersArriveAsExcelShowsThem(): void
    {
        $this->createMember('456789');
        $header = [
            'Tiers', 'A', 'B', 'C', 'D', 'Formule', 'Prix', 'Part', 'Jour', 'Texte', 'Zero', 'Grand', 'Petit', 'Long',
        ];
        // Excel stores all seventeen digits of a float (« 80.099999999999994 »);
        // PHP writes the short form unless told otherwise, which would hide the defect.
        $precision = ini_set('serialize_precision', '17');
        $written = ini_set('precision', '17');
        $path = $this->writeXlsx([$header], 'Feuille1', static function (Spreadsheet $spreadsheet): void {
            $sheet = $spreadsheet->getActiveSheet();
            foreach ([456789, 80.1, 145.55, 1250.6, 1234567.891] as $index => $number) {
                $sheet->setCellValueExplicit([$index + 1, 2], $number, DataType::TYPE_NUMERIC);
            }
            $sheet->setCellValue('F2', '=B2+C2');
            $sheet->setCellValueExplicit('G2', 19.99, DataType::TYPE_NUMERIC);
            $sheet->getStyle('G2')->getNumberFormat()->setFormatCode('#,##0.00 €');
            $sheet->setCellValueExplicit('H2', 0.21, DataType::TYPE_NUMERIC);
            $sheet->getStyle('H2')->getNumberFormat()->setFormatCode('0%');
            $sheet->setCellValueExplicit('I2', 46023, DataType::TYPE_NUMERIC);
            $sheet->getStyle('I2')->getNumberFormat()->setFormatCode('dd/mm/yyyy');
            $sheet->setCellValueExplicit('J2', '80.10', DataType::TYPE_STRING);
            $sheet->setCellValueExplicit('K2', 0, DataType::TYPE_NUMERIC);
            $sheet->setCellValueExplicit('L2', 1.0E+20, DataType::TYPE_NUMERIC);
            $sheet->setCellValueExplicit('M2', -0.0000005, DataType::TYPE_NUMERIC);
            // Not a power of ten: its float has a binary tail past fifteen digits.
            $sheet->setCellValueExplicit('N2', 1.23456789012345E+20, DataType::TYPE_NUMERIC);
        });
        ini_set('serialize_precision', (string) $precision);
        ini_set('precision', (string) $written);

        $result = $this->service->import($path, 'f.xlsx', null, null);

        $data = $this->audienceRepository->findRowsByAudience($result->audience->id)[0]->data;
        $this->assertSame(
            [
                'Tiers' => '456789',
                'A' => '80,1',
                'B' => '145,55',
                'C' => '1250,6',
                'D' => '1234567,891',
                'Formule' => '225,65',
                'Prix' => '19.99 €',
                'Part' => '21%',
                'Jour' => '01/01/2026',
                'Texte' => '80.10',
                'Zero' => '0',
                'Grand' => '100000000000000000000',
                'Petit' => '-0,0000005',
                'Long' => '123456789012345000000',
            ],
            $data
        );
    }

    public function testRowDataIsStoredEncrypted(): void
    {
        $this->createMember('456789');
        $path = $this->writeXlsx([['Tiers', 'Prenom'], ['456789', 'Louis']]);

        $this->service->import($path, 'f.xlsx', null, null);

        $raw = $this->pdo->query('SELECT data_encrypted FROM mass_mail_audience_rows')->fetchColumn();
        $this->assertStringNotContainsString('Louis', (string) $raw);
    }

    public function testAcceptsExportAliasHeadersAndMultiAddressCells(): void
    {
        $memberId = $this->createMember('123');
        $path = $this->writeXlsx([
            ['Identifiant Desk', 'Contact'],
            ['123', ''],
            ['', 'a@example.be; b@example.be'],
        ]);

        $result = $this->service->import($path, 'export-membres.xlsx', null, null);

        $rows = $this->audienceRepository->findRowsByAudience($result->audience->id);
        $this->assertSame($memberId, $rows[0]->memberId);
        $this->assertSame('a@example.be; b@example.be', $rows[1]->email);
    }

    public function testTiersWinsOverEmailOnTheSameRow(): void
    {
        $memberId = $this->createMember('456789');
        $path = $this->writeXlsx([
            ['Tiers', 'Email'],
            ['456789', 'ignored@example.be'],
        ]);

        $result = $this->service->import($path, 'f.xlsx', null, null);
        $rows = $this->audienceRepository->findRowsByAudience($result->audience->id);
        $this->assertSame($memberId, $rows[0]->memberId);
        $this->assertNull($rows[0]->email);
        // Ignored for delivery, still a merge variable.
        $this->assertSame('ignored@example.be', $rows[0]->data['Email']);
        $this->assertSame(
            ["Ligne 2 : la colonne Email est ignorée, les messages partent aux adresses connues de l'animé (Tiers)."],
            $result->warnings
        );
    }

    /**
     * Issue #999, maquette envois-groupes écran 5: every line whose Email
     * cell a Tiers overrides is named, in one warning — and a Tiers line
     * with an EMPTY Email cell is not, since nothing was ignored there.
     */
    public function testEveryLineWhoseEmailATiersOverridesIsNamedOnce(): void
    {
        $this->createMember('111');
        $this->createMember('222');
        $path = $this->writeXlsx([
            ['Tiers', 'Email'],
            ['111', ''],
            ['', 'parent@example.be'],
            ['111', 'a@example.be'],
            ['222', 'b@example.be'],
        ]);

        $warnings = $this->service->import($path, 'f.xlsx', null, null)->warnings;

        $this->assertContains(
            "Lignes 4, 5 : la colonne Email est ignorée, les messages partent aux adresses connues de l'animé (Tiers).",
            $warnings
        );
    }

    /**
     * One row sends one message per DISTINCT address: the same address
     * twice in a cell is stored once, and the import says so with the
     * cell as written. Not mistaken either for the cross-row duplicate,
     * which it is not.
     */
    public function testAnAddressRepeatedInOneCellIsKeptOnceAndWarned(): void
    {
        $path = $this->writeXlsx([
            ['Email', 'Prenom'],
            ['a@x.be ; A@x.be, b@x.be', 'Alice'],
            ['c@x.be', 'Charlie'],
        ]);

        $result = $this->service->import($path, 'f.xlsx', null, null);

        $rows = $this->audienceRepository->findRowsByAudience($result->audience->id);
        $this->assertSame('a@x.be; b@x.be', $rows[0]->email, 'first spelling kept, the repetition dropped');
        $this->assertSame(
            ["Ligne 2 : « a@x.be ; A@x.be, b@x.be » — l'adresse en double ne recevra qu'un message pour cette ligne."],
            $result->warnings
        );
    }

    /**
     * The federation's exports keep carrying the Desk id a merge
     * abandoned. A file built from one reaches the member the merge KEPT
     * — the same rule as `Core\Import\MemberRepository::findByDeskId()` —
     * and not the abandoned row, nor a refusal.
     */
    public function testAMergedMembersOldTiersLeadsToTheMemberKept(): void
    {
        $kept = $this->createMember('1000001');
        $abandoned = $this->createMember('1000002');
        $this->pdo->prepare('UPDATE members SET merged_into_member_id = ? WHERE id = ?')->execute([$kept, $abandoned]);
        $this->pdo->prepare('INSERT INTO member_desk_id_aliases (member_id, desk_id) VALUES (?, ?)')
            ->execute([$kept, '1000002']);
        $path = $this->writeXlsx([['Tiers', 'Prenom'], ['1000002', 'Lucie'], ['1000001', 'Lucie bis']]);

        $audienceId = $this->service->import($path, 'f.xlsx', null, null)->audience->id;
        $rows = $this->audienceRepository->findRowsByAudience($audienceId);

        $this->assertSame([$kept, $kept], [$rows[0]->memberId, $rows[1]->memberId]);
    }

    public function testAnAliasWithNoMemberRowOfItsOwnLeadsToItsMember(): void
    {
        $memberId = $this->createMember('2000001');
        $this->pdo->prepare('INSERT INTO member_desk_id_aliases (member_id, desk_id) VALUES (?, ?)')
            ->execute([$memberId, 'OLD-77']);
        $path = $this->writeXlsx([['Tiers'], ['OLD-77']]);

        $audienceId = $this->service->import($path, 'f.xlsx', null, null)->audience->id;
        $rows = $this->audienceRepository->findRowsByAudience($audienceId);

        $this->assertSame($memberId, $rows[0]->memberId);
    }

    /**
     * Recognising old ids widens nothing: a Tiers nobody knows still
     * refuses the WHOLE file, even next to a row that resolves fine.
     */
    public function testAnUnknownTiersBesideAValidRowStillRefusesTheWholeFile(): void
    {
        $this->createMember('3000001');
        $path = $this->writeXlsx([['Tiers', 'Prenom'], ['3000001', 'Connu'], ['3999999', 'Inconnu']]);

        try {
            $this->service->import($path, 'f.xlsx', null, null);
            $this->fail('Expected AudienceImportException');
        } catch (AudienceImportException $e) {
            $this->assertSame(['Ligne 3 — aucun membre ne correspond au Tiers « 3999999 ».'], $e->errors);
        }

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM mass_mail_audiences')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM mass_mail_audience_rows')->fetchColumn());
    }

    public function testRefusesTheWholeFileListingEveryOffendingLine(): void
    {
        $this->createMember('456789');
        $path = $this->writeXlsx([
            ['Tiers', 'Email', 'Prenom'],
            ['456789', '', 'OK'],
            ['', 'jean.dupont@', 'Bad email'],
            ['789123', '', 'Unknown tiers'],
            ['', '', 'Neither'],
        ]);

        try {
            $this->service->import($path, 'f.xlsx', null, null);
            $this->fail('Expected AudienceImportException');
        } catch (AudienceImportException $e) {
            $this->assertCount(3, $e->errors);
            $this->assertStringContainsString('Ligne 3', $e->errors[0]);
            $this->assertStringContainsString('jean.dupont@', $e->errors[0]);
            $this->assertStringContainsString('Ligne 4', $e->errors[1]);
            $this->assertStringContainsString('789123', $e->errors[1]);
            $this->assertStringContainsString('Ligne 5', $e->errors[2]);
        }

        // All-or-nothing: nothing was stored.
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM mass_mail_audiences')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM mass_mail_audience_rows')->fetchColumn());
    }

    public function testRefusesAFileWithNeitherTiersNorEmailColumn(): void
    {
        $path = $this->writeXlsx([['Prenom', 'Montant'], ['Louis', '145']]);

        $this->expectException(AudienceImportException::class);
        $this->service->import($path, 'f.xlsx', null, null);
    }

    public function testRefusesDuplicateHeaders(): void
    {
        $path = $this->writeXlsx([['Email', 'E-mail'], ['a@example.be', 'b@example.be']]);

        try {
            $this->service->import($path, 'f.xlsx', null, null);
            $this->fail('Expected AudienceImportException');
        } catch (AudienceImportException $e) {
            $this->assertStringContainsString('même en-tête', $e->errors[0]);
        }
    }

    public function testRefusesAnEmptyOrHeaderOnlyFile(): void
    {
        $path = $this->writeXlsx([['Email']]);

        $this->expectException(AudienceImportException::class);
        $this->service->import($path, 'f.xlsx', null, null);
    }

    public function testRefusesAFileThatIsNotXlsx(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'mm_notxlsx_');
        file_put_contents($path, 'this is not a spreadsheet');
        $this->tempFiles[] = $path;

        $this->expectException(AudienceImportException::class);
        $this->service->import($path, 'f.xlsx', null, null);
    }

    public function testSkipsEntirelyEmptyRows(): void
    {
        $path = $this->writeXlsx([
            ['Email', 'Prenom'],
            ['a@example.be', 'A'],
            ['', ''],
            ['b@example.be', 'B'],
        ]);

        $result = $this->service->import($path, 'f.xlsx', null, null);

        $this->assertSame(2, $result->audience->rowCount);
        $rows = $this->audienceRepository->findRowsByAudience($result->audience->id);
        // Excel line numbers survive the skip — the second data row is line 4.
        $this->assertSame(4, $rows[1]->rowIndex);
    }

    public function testOnlyTheFirstSheetIsRead(): void
    {
        // Second sheet full of invalid rows — must not matter.
        $path = $this->writeXlsx(
            [['Email'], ['ok@example.be']],
            'Feuille1',
            function (Spreadsheet $spreadsheet): void {
                $second = $spreadsheet->createSheet();
                $second->setTitle('Ignorée');
                $second->setCellValue('A1', 'Email');
                $second->setCellValue('A2', 'not-an-email');
            }
        );

        $result = $this->service->import($path, 'f.xlsx', null, null);

        $this->assertSame(1, $result->audience->rowCount);
    }

    public function testWarnsOnDuplicateTiersAndAddresses(): void
    {
        $this->createMember('456789');
        $path = $this->writeXlsx([
            ['Tiers', 'Email'],
            ['456789', ''],
            ['456789', ''],
            ['', 'dup@example.be'],
            ['', 'DUP@example.be'],
        ]);

        $result = $this->service->import($path, 'f.xlsx', null, null);

        $this->assertCount(2, $result->warnings);
        $this->assertStringContainsString('Tiers', $result->warnings[0]);
        $this->assertStringContainsString('adresse email', $result->warnings[1]);
    }

    public function testImportIsJournaledWithoutPersonalData(): void
    {
        $this->createMember('456789');
        $path = $this->writeXlsx([['Tiers'], ['456789']]);

        $this->service->import($path, 'f.xlsx', null, null);

        $row = $this->pdo->query("SELECT * FROM event_log WHERE event_type = 'audience_imported'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        $this->assertStringNotContainsString('456789', (string) $row['context']);
    }
}
