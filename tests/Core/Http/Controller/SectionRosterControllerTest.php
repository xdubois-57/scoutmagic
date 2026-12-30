<?php

declare(strict_types=1);

namespace Tests\Core\Http\Controller;

use Core\Config\ScoutYearService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Http\Controller\SectionRosterController;
use Core\Http\Request;
use Core\Import\MemberYearRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Member\Export\MemberExportRowBuilder;
use Core\Member\Export\MemberExportService;
use Core\Member\Movement\MemberMovementClassifierService;
use Core\Member\Movement\MemberMovementRepository;
use Core\Member\MemberEmailRepository;
use Core\Member\SectionRosterRepository;
use Core\Member\Pdf\SectionRosterHtmlBuilder;
use Core\Member\SectionRosterPdfService;
use Core\Member\SectionRosterService;
use Core\Member\SectionService;
use Core\ScoutYear\ScoutYearResolver;
use Core\ScoutYear\ScoutYearSession;
use Core\Security\AuthSession;
use Core\Security\EncryptionService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;
use Tests\TestTwig;

#[Group('database')]
class SectionRosterControllerTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private SectionRosterController $controller;
    private SectionService $sectionService;
    private int $scoutYearId;
    private \Core\Module\HookRegistry $hooks;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $connection = Connection::withPdo($this->pdo);
        $memberBadgeRepository = new \Core\Badge\MemberBadgeRepository($this->pdo);
        $this->sectionService = new SectionService(
    new SectionRepository($connection),
    new MemberProfileRepository($connection, $this->encryption, $memberBadgeRepository)
);

        $memberEmailRepository = new MemberEmailRepository($this->pdo, $this->encryption);
        $scoutYearService = new ScoutYearService($this->pdo);
        $memberYearRepo = new MemberYearRepository($this->pdo);
        $settingService = new SettingService(new SettingRepository($this->pdo));
        $scoutYearResolver = new ScoutYearResolver($scoutYearService, $settingService, $memberYearRepo);
        $journalService = new JournalService(new JournalRepository($this->pdo));

        $movementClassifier = new MemberMovementClassifierService(new MemberMovementRepository($this->pdo), $scoutYearService);
        $rosterRepository = new SectionRosterRepository($this->pdo, $this->encryption);
        $rosterService = new SectionRosterService(
            $rosterRepository,
            $memberEmailRepository,
            $movementClassifier,
            new \Core\Member\Repository\MemberSectionTotemRepository($this->pdo, $this->encryption),
            // Empty until a test registers a responsable (issue #1336).
            $this->hooks = new \Core\Module\HookRegistry()
        );
        $exportRowBuilder = new MemberExportRowBuilder($rosterRepository, $this->sectionService, $scoutYearService, $memberEmailRepository, $movementClassifier);
        $exportService = new MemberExportService();

        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES ('2025-2026', '2025-09-01', '2026-08-31', 1)");
        $this->scoutYearId = (int) $this->pdo->lastInsertId();
        $settingService->register('current_scout_year_id', (string) $this->scoutYearId, 'text', 'x', 'x');

        $twig = TestTwig::create();
        $twig->addGlobal('site_name', 'Test');
        $twig->addGlobal('is_authenticated', true);
        $twig->addGlobal('current_user_email', 'chief@test.be');
        $twig->addGlobal('current_user_role', 'chief');
        $twig->addGlobal('config_mode', false);
        $twig->addGlobal('cookie_consent_given', true);
        $twig->addGlobal('menus', null);
        $twig->addGlobal('current_path', '/chefs/membres');
        $twig->addGlobal('route_breadcrumb', ['label' => 'Membres par section', 'parents' => ['Espace animateurs']]);

        $this->controller = new SectionRosterController(
            $twig,
            $this->sectionService,
            $rosterService,
            $exportRowBuilder,
            $exportService,
            $scoutYearResolver,
            $journalService,
            new \Core\Member\MemberService(
                $memberYearRepo,
                new MemberProfileRepository($connection, $this->encryption, $memberBadgeRepository),
                null,
                $memberEmailRepository
            ),
            // Null cache directory: every call renders, which is what
            // Core\Member\SectionRosterPdfService documents it for.
            new SectionRosterPdfService(new SectionRosterHtmlBuilder()),
            $settingService
        );

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        AuthSession::login(1, 'chief@test.be', 'chief');
        ScoutYearSession::clear();
    }

    protected function tearDown(): void
    {
        ScoutYearSession::clear();
    }

    public function testAllSectionsShownByDefault(): void
    {
        $branchId = $this->createBranch('LOU', 'Louveteaux', 20);
        $this->createSection('LOU01', $branchId, 'Section Un');
        $this->createSection('LOU02', $branchId, 'Section Deux');

        $request = new Request('GET', '/chefs/membres', [], [], [], []);
        $response = $this->controller->index($request, []);

        $body = $response->getBody();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Section Un', $body);
        $this->assertStringContainsString('Section Deux', $body);
    }

    public function testFilteringByASpecificSectionShowsOnlyThatSection(): void
    {
        $branchId = $this->createBranch('LOU', 'Louveteaux', 20);
        $sectionA = $this->createSection('LOU01', $branchId, 'Section Un');
        $this->createSection('LOU02', $branchId, 'Section Deux');

        $request = new Request('GET', '/chefs/membres', ['section' => (string) $sectionA], [], [], []);
        $response = $this->controller->index($request, []);

        $body = $response->getBody();
        // The picker itself still lists every section as a choice — only
        // the rendered section block below it must be limited to the
        // selection, so assert on the section HEADING, not mere presence
        // of the name anywhere on the page.
        $this->assertStringContainsString('<h2 class="h5 mb-0">Section Un</h2>', $body);
        $this->assertStringNotContainsString('<h2 class="h5 mb-0">Section Deux</h2>', $body);
    }

    public function testInvalidSectionIdFallsBackToAllSections(): void
    {
        $branchId = $this->createBranch('LOU', 'Louveteaux', 20);
        $this->createSection('LOU01', $branchId, 'Section Un');
        $this->createSection('LOU02', $branchId, 'Section Deux');

        $request = new Request('GET', '/chefs/membres', ['section' => '999999'], [], [], []);
        $response = $this->controller->index($request, []);

        $body = $response->getBody();
        $this->assertStringContainsString('Section Un', $body);
        $this->assertStringContainsString('Section Deux', $body);
    }

    public function testSectionOrderMatchesBranchSortOrderThenDeskCode(): void
    {
        $branchLou = $this->createBranch('LOU', 'Louveteaux', 20);
        $branchBal = $this->createBranch('BAL', 'Baladins', 10);
        $this->createSection('LOU01', $branchLou, 'Section Louveteaux');
        $this->createSection('BAL01', $branchBal, 'Section Baladins');

        $request = new Request('GET', '/chefs/membres', [], [], [], []);
        $response = $this->controller->index($request, []);

        $body = $response->getBody();
        $posBaladins = strpos($body, 'Section Baladins');
        $posLouveteaux = strpos($body, 'Section Louveteaux');
        $this->assertNotFalse($posBaladins);
        $this->assertNotFalse($posLouveteaux);
        $this->assertLessThan($posLouveteaux, $posBaladins);
    }

    public function testMemberNameIsALinkForAdminRole(): void
    {
        AuthSession::login(1, 'admin@test.be', 'admin');
        $branchId = $this->createBranch('LOU', 'Louveteaux', 20);
        $sectionId = $this->createSection('LOU01', $branchId, 'Ma section');
        $memberYearId = $this->createMemberInSection($sectionId, 'Alice', 'chief');

        $request = new Request('GET', '/chefs/membres', [], [], [], []);
        $response = $this->controller->index($request, []);

        $this->assertStringContainsString('href="/admin/members/' . $memberYearId . '"', $response->getBody());
    }

    public function testMemberNameIsNotALinkForChiefRole(): void
    {
        AuthSession::login(1, 'chief@test.be', 'chief');
        $branchId = $this->createBranch('LOU', 'Louveteaux', 20);
        $sectionId = $this->createSection('LOU01', $branchId, 'Ma section');
        $memberYearId = $this->createMemberInSection($sectionId, 'Alice', 'chief');

        $request = new Request('GET', '/chefs/membres', [], [], [], []);
        $response = $this->controller->index($request, []);

        $this->assertStringNotContainsString('href="/admin/members/' . $memberYearId . '"', $response->getBody());
    }

    /** Issue #722: the section totem follows the name, as « · Akela ». */
    public function testTheSectionTotemFollowsTheName(): void
    {
        AuthSession::login(1, 'chief@test.be', 'chief');
        $branchId = $this->createBranch('LOU', 'Louveteaux', 20);
        $sectionId = $this->createSection('LOU01', $branchId, 'Ma section');
        $memberYearId = $this->createMemberInSection($sectionId, 'Alice', 'chief');
        (new \Core\Member\Repository\MemberSectionTotemRepository($this->pdo, $this->encryption))->set($memberYearId, $sectionId, 'Akela');

        $response = $this->controller->index(new Request('GET', '/chefs/membres', [], [], [], []), []);

        $this->assertMatchesRegularExpression('/Alice · Akela\s*</', $response->getBody());
    }

    public function testMemberNameIsNotALinkForIntendantRole(): void
    {
        AuthSession::login(1, 'int@test.be', 'intendant');
        $branchId = $this->createBranch('LOU', 'Louveteaux', 20);
        $sectionId = $this->createSection('LOU01', $branchId, 'Ma section');
        $memberYearId = $this->createMemberInSection($sectionId, 'Alice', 'chief');

        $request = new Request('GET', '/chefs/membres', [], [], [], []);
        $response = $this->controller->index($request, []);

        $this->assertStringNotContainsString('href="/admin/members/' . $memberYearId . '"', $response->getBody());
    }

    public function testMemberNameIsALinkForSuperadminRole(): void
    {
        AuthSession::login(1, 'root@test.be', 'superadmin');
        $branchId = $this->createBranch('LOU', 'Louveteaux', 20);
        $sectionId = $this->createSection('LOU01', $branchId, 'Ma section');
        $memberYearId = $this->createMemberInSection($sectionId, 'Alice', 'chief');

        $request = new Request('GET', '/chefs/membres', [], [], [], []);
        $response = $this->controller->index($request, []);

        $this->assertStringContainsString('href="/admin/members/' . $memberYearId . '"', $response->getBody());
    }

    /**
     * The identifier, pinned — not merely the presence of a link.
     *
     * `/admin/members/{id}` takes a **member_years.id**: Core\Member\
     * Controller\MemberSearchController::show() resolves the parameter
     * through MemberYearRepository::findById() and then normalises onto
     * the member's most recent annual row. members.id and member_years.id
     * are both integers, so the wrong one does not 404 — it silently
     * opens somebody else's sheet, which is the failure this test exists
     * to catch and which no "there is an <a href> somewhere" assertion
     * would ever see.
     *
     * The fixture pushes the two sequences apart on purpose: in a fresh
     * database they advance in lock-step, so the member created here has
     * members.id and member_years.id equal and the assertion below would
     * hold for either value. Six spare `members` rows first, and they
     * cannot be confused again.
     */
    public function testTheMemberLinkCarriesTheMemberYearIdAndNotTheMemberId(): void
    {
        AuthSession::login(1, 'admin@test.be', 'admin');
        $branchId = $this->createBranch('LOU', 'Louveteaux', 20);
        $sectionId = $this->createSection('LOU01', $branchId, 'Ma section');
        $spare = $this->pdo->prepare('INSERT INTO members (desk_id) VALUES (?)');
        for ($i = 0; $i < 6; $i++) {
            $spare->execute(['SPARE_' . uniqid()]);
        }
        $memberYearId = $this->createMemberInSection($sectionId, 'Alice', 'chief');
        $lookup = $this->pdo->prepare('SELECT member_id FROM member_years WHERE id = ?');
        $lookup->execute([$memberYearId]);
        $memberId = (int) $lookup->fetchColumn();
        $this->assertNotSame($memberId, $memberYearId, 'the fixture must not let the two ids coincide');

        $request = new Request('GET', '/chefs/membres', [], [], [], []);
        $body = $this->controller->index($request, [])->getBody();

        $this->assertStringContainsString('href="/admin/members/' . $memberYearId . '"', $body);
        $this->assertStringNotContainsString('href="/admin/members/' . $memberId . '"', $body);
    }

    /**
     * And never the member's own page: /members/{id} is what a member
     * consults about themselves, with none of the internal notes, history
     * or module blocks the Staff d'unité opens this list to reach.
     */
    public function testTheMemberLinkIsNotTheMembersOwnPage(): void
    {
        AuthSession::login(1, 'admin@test.be', 'admin');
        $branchId = $this->createBranch('LOU', 'Louveteaux', 20);
        $sectionId = $this->createSection('LOU01', $branchId, 'Ma section');
        $memberYearId = $this->createMemberInSection($sectionId, 'Alice', 'chief');

        $request = new Request('GET', '/chefs/membres', [], [], [], []);

        $this->assertStringNotContainsString(
            'href="/members/' . $memberYearId . '"',
            $this->controller->index($request, [])->getBody()
        );
    }

    public function testUsesThePreviewYearWhenSetForAnAdmin(): void
    {
        AuthSession::login(1, 'admin@test.be', 'admin');
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date) VALUES ('2024-2025', '2024-09-01', '2025-08-31')");
        $previewYearId = (int) $this->pdo->lastInsertId();

        $branchId = $this->createBranch('LOU', 'Louveteaux', 20);
        $sectionId = $this->createSection('LOU01', $branchId, 'Ma section');
        $this->createMemberInSectionForYear($sectionId, 'Ancienne', 'chief', $previewYearId);

        ScoutYearSession::setPreview($previewYearId);

        $request = new Request('GET', '/chefs/membres', [], [], [], []);
        $response = $this->controller->index($request, []);

        $this->assertStringContainsString('Ancienne', $response->getBody());
    }

    public function testExportReturnsAValidXlsxFile(): void
    {
        $branchId = $this->createBranch('LOU', 'Louveteaux', 20);
        $sectionId = $this->createSection('LOU01', $branchId, 'Ma section');
        $this->createMemberInSection($sectionId, 'Alice', 'chief');

        $request = new Request('GET', '/chefs/membres/export', [], [], [], []);
        $response = $this->controller->export($request, []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $response->getHeaders()['Content-Type']
        );
        $this->assertStringContainsString('attachment; filename="membres-', $response->getHeaders()['Content-Disposition']);

        $path = sys_get_temp_dir() . '/section-roster-export-test-' . uniqid() . '.xlsx';
        file_put_contents($path, $response->getBody());
        $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
        $sheet = $spreadsheet->getActiveSheet();
        $this->assertGreaterThan(1, $sheet->getHighestRow());
        unlink($path);
    }

    /** Issue #2245: « Tarif Desk » follows the exporting account, on this page too. */
    public function testOnlyAUnitChiefsExportCarriesTheDeskFee(): void
    {
        $branchId = $this->createBranch('LOU', 'Louveteaux', 20);
        $sectionId = $this->createSection('LOU01', $branchId, 'Ma section');
        $this->createMemberInSection($sectionId, 'Alice', 'identified');
        $this->pdo->exec("INSERT INTO fee_categories (desk_code, label) VALUES ('N_N_COTISATION NORMALE', 'Normale')");
        $this->pdo->prepare('UPDATE member_years SET fee_category_id = ?')
            ->execute([(int) $this->pdo->lastInsertId()]);

        $this->assertArrayNotHasKey('Tarif Desk', $this->exportedRows($sectionId)['Alice']);

        AuthSession::login(1, 'admin@test.be', 'admin');
        $this->assertSame('N_N_COTISATION NORMALE', $this->exportedRows($sectionId)['Alice']['Tarif Desk']);
    }

    public function testExportRespectsTheSectionFilter(): void
    {
        $branchId = $this->createBranch('LOU', 'Louveteaux', 20);
        $sectionA = $this->createSection('LOU01', $branchId, 'Section A');
        $sectionB = $this->createSection('LOU02', $branchId, 'Section B');
        $this->createMemberInSection($sectionA, 'Alice', 'identified');
        $this->createMemberInSection($sectionB, 'Bob', 'identified');

        $request = new Request('GET', '/chefs/membres/export', ['section' => (string) $sectionA], [], [], []);
        $response = $this->controller->export($request, []);

        $path = sys_get_temp_dir() . '/section-roster-export-test-' . uniqid() . '.xlsx';
        file_put_contents($path, $response->getBody());
        $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
        $sheet = $spreadsheet->getActiveSheet();

        $names = [];
        for ($row = 2; $row <= $sheet->getHighestRow(); $row++) {
            $names[] = $sheet->getCell([3, $row])->getValue(); // "Prénom" is the 3rd canonical column
        }
        $this->assertContains('Alice', $names);
        $this->assertNotContains('Bob', $names);
        unlink($path);
    }

    // --- the responsable first (issue #1336) ----------------------------

    public function testThePageOpensEachSectionsAnimateursOnItsResponsable(): void
    {
        $branchId = $this->createBranch('LOU', 'Louveteaux', 20);
        $section = $this->createSection('LOU01', $branchId, 'Section Un');
        $this->createMemberInSection($section, 'Anouk', 'chief');
        $this->createMemberInSection($section, 'Benoît', 'chief');
        $zacharie = $this->createMemberInSection($section, 'Zacharie', 'chief');
        $this->answerResponsables([$section => $zacharie]);

        $this->assertShownInOrder(['Zacharie', 'Anouk', 'Benoît'], $this->page($section));
    }

    /**
     * The spreadsheet does not follow (issue #1336, point 9). It has no
     * « Animateurs » list: each section is one alphabetical run of every
     * member, animés included, with a function column to filter on — the
     * order a mail merge or a sort relies on. Moving one row to the top of
     * that would put the responsable before the section's animés, which is
     * not what the screen or the sheet shows either.
     */
    public function testTheSpreadsheetKeepsItsAlphabeticalOrder(): void
    {
        $branchId = $this->createBranch('LOU', 'Louveteaux', 20);
        $section = $this->createSection('LOU01', $branchId, 'Section Un');
        $this->createMemberInSection($section, 'Anouk', 'chief');
        $zacharie = $this->createMemberInSection($section, 'Zacharie', 'chief');
        $this->createMemberInSection($section, 'Martin', 'identified');
        $this->answerResponsables([$section => $zacharie]);

        $response = $this->controller->export(new Request('GET', '/chefs/membres/export', ['section' => (string) $section], [], [], []), []);
        $path = sys_get_temp_dir() . '/section-roster-export-test-' . uniqid() . '.xlsx';
        file_put_contents($path, $response->getBody());
        $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($path)->getActiveSheet();
        $names = [];
        for ($row = 2; $row <= $sheet->getHighestRow(); $row++) {
            $names[] = $sheet->getCell([3, $row])->getValue();
        }
        unlink($path);

        $this->assertSame(['Anouk', 'Martin', 'Zacharie'], $names);
    }

    /**
     * Registers a SectionResponsableProvider answering $responsableBySection
     * (section id => member year id).
     *
     * @param array<int, int> $responsableBySection
     */
    private function answerResponsables(array $responsableBySection): void
    {
        $profiles = [];
        foreach ($responsableBySection as $sectionId => $memberYearId) {
            $stmt = $this->pdo->prepare('SELECT member_id FROM member_years WHERE id = ?');
            $stmt->execute([$memberYearId]);
            $profiles[$sectionId] = new \Core\Member\MemberProfile(
                memberYearId: $memberYearId,
                memberId: (int) $stmt->fetchColumn(),
                deskId: 'x',
                firstName: 'x',
                lastName: 'x',
                totem: null,
                quali: null,
                gender: null,
                birthDate: null,
                phone: null,
                mobile: null,
                email: null,
                patrol: null,
                formationLevel: null,
                federationMailConsent: false,
                unitMailConsent: false,
                addresses: [],
                functions: [],
                scoutYearLabel: ''
            );
        }
        $this->hooks->register(\Core\Module\SectionResponsableProvider::class, new class ($profiles) implements \Core\Module\SectionResponsableProvider {
            /** @param array<int, \Core\Member\MemberProfile> $profiles */
            public function __construct(private readonly array $profiles)
            {
            }

            public function getResponsable(int $sectionId, int $scoutYearId): ?\Core\Member\MemberProfile
            {
                return $this->profiles[$sectionId] ?? null;
            }

            public function getResponsables(array $sectionIds, int $scoutYearId): array
            {
                $answer = [];
                foreach ($sectionIds as $sectionId) {
                    $answer[$sectionId] = $this->profiles[$sectionId] ?? null;
                }

                return $answer;
            }
        });
    }

    /** @param list<string> $names */
    private function assertShownInOrder(array $names, string $body): void
    {
        $positions = [];
        foreach ($names as $name) {
            $position = strpos($body, $name);
            $this->assertNotFalse($position, $name . ' must be on the page');
            $positions[$name] = $position;
        }
        asort($positions);
        $this->assertSame($names, array_keys($positions), 'order on the page');
    }

    // --- whose contacts (issue #1116) ----------------------------------

    /**
     * Two sections; the intendant's own record — the linked member — is in
     * A. Everybody else carries member@test.be.
     *
     * @return array{0: int, 1: int}
     */
    private function twoSectionsWithAnIntendantLinkedToA(): array
    {
        $branchId = $this->createBranch('LOU', 'Louveteaux', 20);
        $sectionA = $this->createSection('LOU01', $branchId, 'Section A');
        $sectionB = $this->createSection('LOU02', $branchId, 'Section B');
        $this->createMemberInSectionForYear($sectionA, 'Ines', 'intendant', $this->scoutYearId, 'int@test.be');
        $this->createMemberInSection($sectionA, 'Alice', 'identified');
        $this->createMemberInSection($sectionB, 'Bob', 'identified');

        return [$sectionA, $sectionB];
    }

    private function page(?int $sectionId): string
    {
        $query = $sectionId === null ? [] : ['section' => (string) $sectionId];

        return (string) $this->controller->index(new Request('GET', '/chefs/membres', $query, [], [], []), [])->getBody();
    }

    public function testAnIntendantSeesTheContactsOfTheSectionOfTheirLinkedMemberOnly(): void
    {
        [$sectionA, $sectionB] = $this->twoSectionsWithAnIntendantLinkedToA();
        AuthSession::login(1, 'int@test.be', 'intendant');

        $linked = $this->page($sectionA);
        $this->assertStringContainsString('mailto:member@test.be', $linked);
        $this->assertStringNotContainsString('Coordonnées non affichées', $linked);

        $other = $this->page($sectionB);
        $this->assertStringContainsString('Bob', $other, 'the people stay listed');
        $this->assertStringNotContainsString('member@test.be', $other);
        $this->assertStringContainsString('Coordonnées non affichées', $other);
    }

    public function testAnIntendantLinkedToNobodySeesNoContactAtAll(): void
    {
        $this->twoSectionsWithAnIntendantLinkedToA();
        AuthSession::login(1, 'stranger@test.be', 'intendant');

        $body = $this->page(null);

        $this->assertStringContainsString('Alice', $body);
        $this->assertStringContainsString('Bob', $body);
        $this->assertStringNotContainsString('member@test.be', $body);
        $this->assertStringNotContainsString('int@test.be', $body);
        $this->assertStringNotContainsString('mailto:', $body);
    }

    public function testAChiefAndAboveSeeEverySectionsContacts(): void
    {
        [, $sectionB] = $this->twoSectionsWithAnIntendantLinkedToA();

        foreach (['chief', 'admin', 'superadmin'] as $role) {
            AuthSession::login(1, 'stranger@test.be', $role);

            $body = $this->page($sectionB);

            $this->assertStringContainsString('mailto:member@test.be', $body, $role);
            $this->assertStringNotContainsString('Coordonnées non affichées', $body, $role);
        }
    }

    public function testAnIntendantsExportCarriesNoContactOfASectionTheyAreNotLinkedTo(): void
    {
        $this->twoSectionsWithAnIntendantLinkedToA();
        AuthSession::login(1, 'int@test.be', 'intendant');

        $rows = $this->exportedRows(null);

        $this->assertSame('member@test.be', $rows['Alice']['Email(s)']);
        $this->assertSame('int@test.be', $rows['Ines']['Email(s)']);
        $this->assertArrayHasKey('Bob', $rows, 'the person stays in the export');
        foreach (['Email(s)', 'Téléphone(s)', 'Rue', 'Code postal', 'Localité', 'Date de naissance'] as $column) {
            $this->assertEmpty($rows['Bob'][$column], "{$column} of section B");
        }
        $this->assertSame('Section B', $rows['Bob']['Section']);
    }

    public function testAChiefsExportCarriesEveryContact(): void
    {
        $this->twoSectionsWithAnIntendantLinkedToA();
        AuthSession::login(1, 'stranger@test.be', 'chief');

        $this->assertSame('member@test.be', $this->exportedRows(null)['Bob']['Email(s)']);
    }

    public function testTheExportIsJournaledAtTheSecurityLevelWithCountersOnly(): void
    {
        $this->twoSectionsWithAnIntendantLinkedToA();
        AuthSession::login(1, 'int@test.be', 'intendant');

        $this->exportedRows(null);

        $entry = $this->pdo->query(
            "SELECT level, context FROM event_log WHERE event_type = 'section_roster_exported'"
        )->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($entry);
        $this->assertSame('security', $entry['level']);
        $context = json_decode((string) $entry['context'], true);
        $this->assertSame(2, $context['section_count']);
        $this->assertSame(1, $context['sections_without_contacts']);
        $this->assertStringNotContainsString('Bob', (string) $entry['context']);
        $this->assertStringNotContainsString('@', (string) $entry['context']);
    }

    /**
     * The export's rows by first name, each as column header => value.
     *
     * @return array<string, array<string, mixed>>
     */
    private function exportedRows(?int $sectionId): array
    {
        $query = $sectionId === null ? [] : ['section' => (string) $sectionId];
        $response = $this->controller->export(new Request('GET', '/chefs/membres/export', $query, [], [], []), []);

        $path = sys_get_temp_dir() . '/section-roster-export-test-' . uniqid() . '.xlsx';
        file_put_contents($path, $response->getBody());
        try {
            $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($path)->getActiveSheet();
            $table = $sheet->toArray();
        } finally {
            unlink($path);
        }

        $headers = array_shift($table);
        $rows = [];
        foreach ($table as $line) {
            $row = array_combine($headers, $line);
            $rows[(string) $row['Prénom']] = $row;
        }

        return $rows;
    }

    // --- the roll-call sheet -------------------------------------------

    public function testPdfReturnsARealPdfDocument(): void
    {
        $branchId = $this->createBranch('LOU', 'Louveteaux', 20);
        $sectionId = $this->createSection('LOU01', $branchId, 'Ma section');
        $this->createMemberInSection($sectionId, 'Alice', 'chief');

        $request = new Request('GET', '/chefs/membres/pdf', [], [], [], []);
        $response = $this->controller->pdf($request, []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/pdf', $response->getHeaders()['Content-Type']);
        // The one header whose loss is silent: the sheet is member names in
        // the clear, and nothing else stops a shared browser or a proxy
        // keeping it after the session that was allowed to see it ends.
        $this->assertSame('private, no-store', $response->getHeaders()['Cache-Control']);
        $this->assertStringStartsWith('%PDF-', $response->getBody());
        $this->assertSame((string) strlen($response->getBody()), $response->getHeaders()['Content-Length']);
    }

    /**
     * The sheet prints what is being looked at: the button carries the
     * picker's own filter, so both must resolve the same perimeter.
     */
    public function testPdfRespectsTheSectionFilterAndNamesItInTheFile(): void
    {
        $branchId = $this->createBranch('LOU', 'Louveteaux', 20);
        $sectionA = $this->createSection('LOU01', $branchId, 'Section A');
        $sectionB = $this->createSection('LOU02', $branchId, 'Section B');
        $this->createMemberInSection($sectionA, 'Alice', 'chief');
        $this->createMemberInSection($sectionB, 'Bob', 'chief');

        $request = new Request('GET', '/chefs/membres/pdf', ['section' => (string) $sectionA], [], [], []);
        $response = $this->controller->pdf($request, []);

        $this->assertStringContainsString(
            'filename="appel-2025-2026-section-a.pdf"',
            $response->getHeaders()['Content-Disposition']
        );

        // The filename alone proves nothing: naming the file from the filter
        // while handing every section to the renderer would still pass, and
        // that is precisely the failure a roll-call sheet must not have — a
        // chief prints Section A and walks off with Section B's names too.
        // One section per sheet, so page count is the perimeter.
        $this->assertSame(1, $this->pageCountOf($response->getBody()), 'the filtered sheet must carry one section');

        $all = $this->controller->pdf(new Request('GET', '/chefs/membres/pdf', [], [], [], []), []);
        $this->assertSame(2, $this->pageCountOf($all->getBody()), 'unfiltered, both sections are printed');
    }

    /**
     * dompdf writes one `/Type /Page` object per page (and one `/Type
     * /Pages` for the tree, which the negative lookahead excludes).
     */
    private function pageCountOf(string $pdf): int
    {
        return preg_match_all('~/Type\s*/Page(?!s)~', $pdf);
    }

    public function testPdfWithoutAFilterNamesNoSection(): void
    {
        $branchId = $this->createBranch('LOU', 'Louveteaux', 20);
        $this->createSection('LOU01', $branchId, 'Section A');

        $request = new Request('GET', '/chefs/membres/pdf', [], [], [], []);
        $response = $this->controller->pdf($request, []);

        $this->assertStringContainsString(
            'filename="appel-2025-2026.pdf"',
            $response->getHeaders()['Content-Disposition']
        );
    }

    /**
     * Counters, never a name — the same rule the spreadsheet export's own
     * entry already follows (AGENTS.md § Security checklist).
     */
    public function testPdfIsJournaledWithCountersAndNoPersonalData(): void
    {
        $branchId = $this->createBranch('LOU', 'Louveteaux', 20);
        $sectionId = $this->createSection('LOU01', $branchId, 'Ma section');
        $this->createMemberInSection($sectionId, 'Alice', 'chief');

        $this->controller->pdf(new Request('GET', '/chefs/membres/pdf', [], [], [], []), []);

        $row = $this->pdo->query(
            "SELECT * FROM event_log WHERE event_type = 'section_roster_pdf_exported'"
        )->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotFalse($row);
        $context = json_decode((string) $row['context'], true);
        $this->assertSame(1, $context['section_count']);
        $this->assertSame(1, $context['member_count']);
        $this->assertStringNotContainsStringIgnoringCase('Alice', (string) $row['context']);
        $this->assertStringNotContainsStringIgnoringCase('Alice', (string) $row['description']);
    }

    public function testThePageOffersTheSheetBesideTheSpreadsheet(): void
    {
        $branchId = $this->createBranch('LOU', 'Louveteaux', 20);
        $this->createSection('LOU01', $branchId, 'Ma section');

        $body = $this->controller->index(new Request('GET', '/chefs/membres', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('href="/chefs/membres/pdf"', $body);
        $this->assertStringContainsString("Feuille d'appel PDF", $body);
        $this->assertStringContainsString('href="/chefs/membres/export"', $body);
    }

    public function testTheSheetButtonCarriesTheSelectedSection(): void
    {
        $branchId = $this->createBranch('LOU', 'Louveteaux', 20);
        $sectionA = $this->createSection('LOU01', $branchId, 'Section A');
        $this->createSection('LOU02', $branchId, 'Section B');

        $request = new Request('GET', '/chefs/membres', ['section' => (string) $sectionA], [], [], []);

        $this->assertStringContainsString(
            'href="/chefs/membres/pdf?section=' . $sectionA . '"',
            $this->controller->index($request, [])->getBody()
        );
    }

    private function createBranch(string $code, string $label, int $sortOrder): int
    {
        $stmt = $this->pdo->prepare('INSERT INTO age_branches (desk_code, label, sort_order) VALUES (?, ?, ?)');
        $stmt->execute([$code, $label, $sortOrder]);
        return (int) $this->pdo->lastInsertId();
    }

    private function createSection(string $deskCode, int $branchId, ?string $name = null): int
    {
        $stmt = $this->pdo->prepare('INSERT INTO sections (desk_code, age_branch_id, name) VALUES (?, ?, ?)');
        $stmt->execute([$deskCode, $branchId, $name]);
        return (int) $this->pdo->lastInsertId();
    }

    private function createMemberInSection(int $sectionId, string $firstName, string $functionRole): int
    {
        return $this->createMemberInSectionForYear($sectionId, $firstName, $functionRole, $this->scoutYearId);
    }

    private function createMemberInSectionForYear(
        int $sectionId,
        string $firstName,
        string $functionRole,
        int $scoutYearId,
        string $email = 'member@test.be'
    ): int {
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('DESK_" . uniqid() . "')");
        $memberId = (int) $this->pdo->lastInsertId();

        $stmt = $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, email_encrypted, email_blind_index)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $memberId, $scoutYearId,
            $this->encryption->encrypt($firstName, 'member_years.first_name'),
            $this->encryption->encrypt('Dupont', 'member_years.last_name'),
            $this->encryption->encrypt($email, 'member_years.email'),
            $this->encryption->blindIndex($email, 'email'),
        ]);
        $memberYearId = (int) $this->pdo->lastInsertId();

        $stmt = $this->pdo->prepare('SELECT id FROM functions WHERE desk_code = ?');
        $stmt->execute([$functionRole]);
        $functionId = $stmt->fetchColumn();
        if ($functionId === false) {
            $this->pdo->prepare('INSERT INTO functions (desk_code, label, role) VALUES (?, ?, ?)')->execute([$functionRole, ucfirst($functionRole), $functionRole]);
            $functionId = (int) $this->pdo->lastInsertId();
        }

        $stmt = $this->pdo->prepare('INSERT INTO member_functions (member_year_id, function_id, section_id, is_main_function) VALUES (?, ?, ?, 1)');
        $stmt->execute([$memberYearId, $functionId, $sectionId]);

        return $memberYearId;
    }
}
