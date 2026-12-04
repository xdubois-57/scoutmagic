<?php

declare(strict_types=1);

namespace Tests\Modules\Fees\Controller;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\File\PdfTextExtractor;
use Core\Http\Request;
use Core\Import\MemberYearRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\ScoutYear\ScoutYearResolver;
use Core\ScoutYear\ScoutYearSession;
use Core\Security\AuthSession;
use Core\Security\EncryptionService;
use Modules\Fees\Controller\InvoiceController;
use Modules\Fees\Controller\InvoiceReportController;
use Modules\Fees\FeeTariff;
use Modules\Fees\Invoice\InvoiceParser;
use Modules\Fees\Invoice\InvoiceReader;
use Modules\Fees\Repository\FeesImportRepository;
use Modules\Fees\Repository\HouseholdDetailRepository;
use Modules\Fees\Repository\InvoiceMemberMatchRepository;
use Modules\Fees\Service\InvoiceImportService;
use Modules\Fees\Service\InvoiceSeasonService;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Fees\InvoiceVerificationFixture;
use Tests\TestTwig;

#[Group('database')]
final class InvoiceVerificationPresentationTest extends TestCase
{
    private InvoiceVerificationFixture $fixture;
    private InvoiceReportController $reportController;
    private InvoiceController $listController;
    private int $nameReads = 0;

    protected function setUp(): void
    {
        $fixture = $this->fixture = new InvoiceVerificationFixture();
        $fixture->names = new class (
            $fixture->pdo,
            new EncryptionService(str_repeat('e', 32), str_repeat('b', 32)),
            function (): void { ++$this->nameReads; }
        ) extends HouseholdDetailRepository {
            public function __construct(\PDO $pdo, EncryptionService $encryption, private \Closure $onRead)
            {
                parent::__construct($pdo, $encryption);
            }

            public function findNamesByMemberId(array $memberIds, int $scoutYearId): array
            {
                ($this->onRead)();
                return parent::findNamesByMemberId($memberIds, $scoutYearId);
            }
        };
        $settings = new SettingService(new SettingRepository($fixture->pdo));
        foreach ([ScoutYearResolver::SETTING_PUBLIC_YEAR, ScoutYearResolver::SETTING_STAFF_YEAR] as $key) {
            $settings->register($key, '0', 'number', 'Année fictive', 'Test', null, '^[0-9]+$', null, false);
        }
        $settings->setInternal(ScoutYearResolver::SETTING_PUBLIC_YEAR, (string) $fixture->yearId);
        $resolver = new ScoutYearResolver($fixture->years, $settings, new MemberYearRepository($fixture->pdo));
        $journal = new JournalService(new JournalRepository($fixture->pdo));
        $twig = TestTwig::create(['fees']);
        foreach ([
            'site_name' => 'Unité fictive', 'is_authenticated' => true, 'current_user_role' => 'admin',
            'config_mode' => false, 'cookie_consent_given' => true, 'menus' => null,
            'current_path' => '/admin/fees/factures', 'csp_nonce' => 'synthetic-nonce',
        ] as $key => $value) {
            $twig->addGlobal($key, $value);
        }
        $this->reportController = new InvoiceReportController(
            $twig, $fixture->invoices, $fixture->service(), $resolver, $journal
        );
        $this->listController = new InvoiceController(
            $twig,
            new InvoiceImportService(
                new InvoiceReader(new PdfTextExtractor(), new InvoiceParser()),
                $fixture->invoices,
                new InvoiceMemberMatchRepository($fixture->pdo, new EncryptionService(str_repeat('e', 32), str_repeat('b', 32))),
                $fixture->snapshots,
                $fixture->sections,
                $journal,
                $fixture->years
            ),
            new InvoiceSeasonService($fixture->invoices),
            $fixture->service(),
            $fixture->invoices,
            $fixture->snapshots,
            new FeesImportRepository($fixture->pdo),
            $resolver,
            [],
            $journal
        );
        ScoutYearSession::clear();
        AuthSession::login(1, 'fictif@example.invalid', 'admin');
    }

    protected function tearDown(): void
    {
        AuthSession::logout();
        ScoutYearSession::clear();
    }

    /** @return iterable<string, array{string, string, bool, bool}> */
    public static function listStates(): iterable
    {
        yield 'unknown reference' => ['unknown', 'Non vérifiable', false, false];
        yield 'unconfirmed price' => ['unconfirmed', 'Vérification partielle', false, false];
        yield 'price error without snapshot' => ['price error', 'Vérification partielle', false, true];
        yield 'complete checks' => ['complete', 'Conforme', true, false];
    }

    #[DataProvider('listStates')]
    public function testTheListDistinguishesConformityFromPartialAndUnavailableChecks(
        string $case,
        string $label,
        bool $green,
        bool $error
    ): void {
        $fixture = $this->fixture;
        $member = $fixture->member();
        if ($case === 'unconfirmed') {
            (new SettingService(new SettingRepository($fixture->pdo)))->setInternal('fees_scale_year', '', 'fees');
        }
        $fixture->invoice([
            $fixture->line($case === 'unknown' ? 'FICTIF_INCONNU' : 'COT_NORM', $case === 'price error' ? 4200 : 4100, [$member]),
        ], $case === 'price error' ? null : 0);
        $body = (string) $this->listController->index($this->request('/admin/fees/factures'), [])->getBody();
        $document = \Dom\HTMLDocument::createFromString($body, LIBXML_NOERROR);
        $badge = $document->querySelector('tbody .badge');

        self::assertSame([$label, $green, $error], [
            trim($badge?->textContent ?? ''), $badge?->classList->contains('text-bg-success') ?? false,
            str_contains($body, '1 ligne en écart'),
        ]);
    }

    public function testAMatchingQuantityWithAnUnknownPriceStaysOutsideTheConformingCollapse(): void
    {
        $fixture = $this->fixture;
        (new SettingService(new SettingRepository($fixture->pdo)))->setInternal('fees_scale_year', '', 'fees');
        $member = $fixture->member();
        $invoice = $fixture->invoice([$fixture->line('COT_NORM', 4100, [$member])]);
        $body = (string) $this->reportController->show($this->request(), ['id' => (string) $invoice->id])->getBody();
        $document = \Dom\HTMLDocument::createFromString($body, LIBXML_NOERROR);

        self::assertSame([false, true, true], [
            $document->querySelector('#fees-conforming-lines') !== null,
            str_contains($body, 'Prix de référence non confirmé pour cette année scoute'),
            str_contains($body, 'Vérification partielle'),
        ]);
    }

    /** @return iterable<string, array{bool, bool, string, int}> */
    public static function nominalListStates(): iterable
    {
        yield 'known nominal error without line checks' => [false, false, 'Vérification partielle', 1];
        yield 'informational departure with complete checks' => [true, true, 'Conforme', 0];
        yield 'informational departure without line checks' => [true, false, 'Non vérifiable', 0];
    }

    #[DataProvider('nominalListStates')]
    public function testTheListKeepsNominalFindingsWithoutReadingNamesNeededOnlyByDetailAndExport(
        bool $leaving,
        bool $knownReference,
        string $status,
        int $errors
    ): void {
        $fixture = $this->fixture;
        $member = $fixture->member(sectionId: $leaving ? 0 : $fixture->otherSectionId, leaving: $leaving);
        $invoice = $fixture->invoice([
            $fixture->line($knownReference ? 'COT_NORM' : 'FICTIF_INCONNU', 4100, [$member]),
        ]);
        $list = (string) $this->listController->index($this->request('/admin/fees/factures'), [])->getBody();
        $listNameReads = $this->nameReads;
        $document = \Dom\HTMLDocument::createFromString($list, LIBXML_NOERROR);
        $badge = $document->querySelector('tbody .badge');
        $this->reportController->show($this->request(), ['id' => (string) $invoice->id]);
        $lineNameReads = $this->nameReads;
        $detail = (string) $this->reportController->show(
            new Request('GET', '/admin/fees/factures/' . $invoice->id, ['vue' => 'nominatif'], [], [], []),
            ['id' => (string) $invoice->id]
        )->getBody();
        $detailNameReads = $this->nameReads;
        $workbook = $this->workbook($invoice->id);

        self::assertSame([0, 0, $status, $errors > 0, false, 1, true, 2, 'EssaiA FictifA', '0', (string) $errors], [
            $listNameReads, $lineNameReads, trim($badge?->textContent ?? ''), str_contains($list, '1 constat nominatif'),
            str_contains(mb_strtolower($list), 'essaia'), $detailNameReads,
            str_contains(mb_strtolower($detail), 'essaia fictifa'), $this->nameReads,
            $workbook->getSheet(1)->getCell('B2')->getValue(), $workbook->getSheet(2)->getCell('B2')->getValue(),
            $workbook->getSheet(2)->getCell('B3')->getValue(),
        ]);
    }

    /** @return iterable<string, array{int, bool, int, int}> */
    public static function overlappingFindings(): iterable
    {
        yield 'one missing person' => [1, false, 1, 1];
        yield 'two missing people' => [2, false, 1, 2];
        yield 'price alone' => [0, true, 1, 0];
        yield 'missing person and wrong price' => [1, true, 1, 1];
        yield 'no findings' => [0, false, 0, 0];
    }

    #[DataProvider('overlappingFindings')]
    public function testLineAndNominativeFindingsStaySeparateOnTheListReportAndWorkbook(
        int $missingCount,
        bool $wrongPrice,
        int $expectedLines,
        int $expectedNominative
    ): void {
        $fixture = $this->fixture;
        $billed = [$fixture->member()];
        for ($index = 0; $index < $missingCount; ++$index) {
            $fixture->member();
        }
        $invoice = $fixture->invoice([$fixture->line('COT_NORM', $wrongPrice ? 4300 : 4100, $billed)]);
        $list = (string) $this->listController->index($this->request('/admin/fees/factures'), [])->getBody();
        $detail = (string) $this->reportController->show($this->request(), ['id' => (string) $invoice->id])->getBody();
        $summary = $this->workbook($invoice->id)->getSheet(2);

        self::assertSame([
            [$expectedLines, $expectedNominative], [$expectedLines, $expectedNominative], false,
            'Lignes en écart', (string) $expectedLines, 'Constats nominatifs', (string) $expectedNominative,
            'Personnes non reconnues', '0',
        ], [
            self::displayedFindingCounts($list), self::displayedFindingCounts($detail),
            str_contains($list . $detail, 'écart(s) constaté(s)'),
            $summary->getCell('A2')->getValue(), $summary->getCell('B2')->getValue(),
            $summary->getCell('A3')->getValue(), $summary->getCell('B3')->getValue(),
            $summary->getCell('A4')->getValue(), $summary->getCell('B4')->getValue(),
        ]);
    }

    public function testTheDownloadedWorkbookSeparatesUnknownQuantityFromAKnownPriceError(): void
    {
        $invoice = $this->fixture->invoice([
            $this->fixture->line('COT_IAM_LOCAL', 2000, [], null, 1),
        ], null);
        $workbook = $this->workbook($invoice->id);
        $lines = $workbook->getSheet(0);
        $summary = $workbook->getSheet(2);

        self::assertSame([null, '19,00', '1,00', 'Aucune photographie', null, 'Vérification partielle', '1',
            'Écart — vérification partielle'], [
            $lines->getCell('F2')->getValue(), $lines->getCell('J2')->getValue(),
            $lines->getCell('K2')->getValue(), $lines->getCell('L2')->getValue(), $lines->getCell('M2')->getValue(),
            $summary->getCell('B1')->getValue(), $summary->getCell('B2')->getValue(), $lines->getCell('I2')->getValue(),
        ]);
    }

    public function testEveryExportedCellKeepsUntrustedFormulaPrefixesLiteral(): void
    {
        $fixture = $this->fixture;
        $member = $fixture->member(leaving: true);
        $encryption = new EncryptionService(str_repeat('e', 32), str_repeat('b', 32));
        $fixture->pdo->prepare('UPDATE member_years SET first_name_encrypted = ? WHERE id = ?')
            ->execute([$encryption->encrypt('=Essai', 'member_years.first_name'), $member['year_id']]);
        $fixture->pdo->prepare('UPDATE sections SET name = ? WHERE id = ?')
            ->execute(['@SectionFictive', $fixture->sectionId]);
        $invoice = $fixture->invoice([$fixture->line('COT_NORM', 4100, [$member])]);
        $fixture->pdo->prepare('UPDATE fees_invoice_lines SET reference = ?, descriptor = ? WHERE invoice_id = ?')
            ->execute(['=FICTIF', '+Description fictive', $invoice->id]);
        $workbook = $this->workbook($invoice->id);
        $types = [];
        foreach ($workbook->getAllSheets() as $sheet) {
            foreach ($sheet->getCellCollection()->getCoordinates() as $coordinate) {
                $cell = $sheet->getCell($coordinate);
                if ($cell->getValue() !== null && $cell->getValue() !== '') {
                    $types[] = $cell->getDataType();
                }
            }
        }

        self::assertSame(['=FICTIF', '+Description fictive', '@SectionFictive', '=Essai FictifA', [DataType::TYPE_STRING]], [
            $workbook->getSheet(0)->getCell('A2')->getValue(), $workbook->getSheet(0)->getCell('B2')->getValue(),
            $workbook->getSheet(0)->getCell('C2')->getValue(), $workbook->getSheet(1)->getCell('B2')->getValue(),
            array_values(array_unique($types)),
        ]);
    }

    public function testTheExportIdentifiesDeparturesAsInformationAndKeepsTheirAmount(): void
    {
        $member = $this->fixture->member(leaving: true);
        $invoice = $this->fixture->invoice([$this->fixture->line('COT_NORM', 4100, [$member])]);
        $workbook = $this->workbook($invoice->id);

        self::assertSame(['Information — Facturé mais parti', '41,00', '0'], [
            $workbook->getSheet(1)->getCell('A2')->getValue(),
            $workbook->getSheet(1)->getCell('G2')->getValue(),
            $workbook->getSheet(2)->getCell('B2')->getValue(),
        ]);
    }

    /** @return array{int, int} */
    private static function displayedFindingCounts(string $body): array
    {
        preg_match('/\b(\d+) lignes? en écart\b/u', $body, $lines);
        preg_match('/\b(\d+) constats? nominatifs?\b/u', $body, $nominative);

        return [(int) ($lines[1] ?? 0), (int) ($nominative[1] ?? 0)];
    }

    private function request(string $path = '/admin/fees/factures/1'): Request
    {
        return new Request('GET', $path, [], [], [], []);
    }

    private function workbook(int $invoiceId): Spreadsheet
    {
        $response = $this->reportController->export($this->request(), ['id' => (string) $invoiceId]);
        $path = tempnam(sys_get_temp_dir(), 'synthetic-invoice-export-');
        if ($path === false) {
            throw new \RuntimeException('Could not create a synthetic workbook file.');
        }
        try {
            file_put_contents($path, (string) $response->getBody());
            return IOFactory::load($path);
        } finally {
            unlink($path);
        }
    }
}
