<?php

declare(strict_types=1);

namespace Tests\Core\Http\Controller;

use Core\Badge\BadgeRepository;
use Core\Badge\BadgeService;
use Core\Badge\MemberBadgeRepository;
use Core\Config\ScoutYearService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Http\Controller\StaffsController;
use Core\Http\Request;
use Tests\RequestWithInput;
use Core\Import\MemberYearRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Member\MemberService;
use Core\Member\SectionService;
use Core\Member\UnitStaffSectionService;
use Core\ScoutYear\ScoutYearResolver;
use Core\Security\AuthSession;
use Core\Security\EncryptionService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;
use Tests\TestTwig;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class StaffsControllerTest extends TestCase
{
    private \PDO $pdo;
    private StaffsController $controller;
    /** @var \Closure(?\Core\Module\HookRegistry): StaffsController */
    private \Closure $controllerFactory;
    private SectionService $sectionService;
    private MemberService $memberService;
    private BadgeService $badgeService;
    private \Core\Member\SectionDocumentService $sectionDocumentService;
    private EncryptionService $encryption;
    private \Core\View\EditableContentService $editableContent;
    private int $scoutYearId;

    private SettingService $settingService;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $connection = Connection::withPdo($this->pdo);

        $memberBadgeRepository = new MemberBadgeRepository($this->pdo);
        $this->sectionService = new SectionService(
    new SectionRepository($connection),
    new MemberProfileRepository($connection, $this->encryption, $memberBadgeRepository)
);
        $memberYearRepo = new MemberYearRepository($this->pdo);
        $this->memberService = new MemberService(
    $memberYearRepo,
    new MemberProfileRepository($connection, $this->encryption)
);
        $scoutYearService = new ScoutYearService($this->pdo);
        $settingService = $this->settingService = new SettingService(new SettingRepository($this->pdo));
        $scoutYearResolver = new ScoutYearResolver($scoutYearService, $settingService, $memberYearRepo);
        $journalRepo = new JournalRepository($this->pdo);
        $journalService = new JournalService($journalRepo);
        $this->badgeService = new BadgeService(new BadgeRepository($this->pdo), $memberBadgeRepository, $this->sectionService);

        $settingService->register('section_document_compression_enabled', '1', 'boolean', 'x', 'x');
        $settingService->register('section_document_compression_quality', \Core\Pdf\PdfCompressor::QUALITY_BALANCED, 'select', 'x', 'x');
        $settingService->register('section_document_compression_backend', \Core\Pdf\PdfCompressor::BACKEND_NONE, 'text', 'x', 'x', null, null, null, false);
        $storagePath = sys_get_temp_dir() . '/staffs_controller_test_' . uniqid();
        $this->sectionDocumentService = new \Core\Member\SectionDocumentService(
            new \Core\Member\SectionDocumentRepository($this->pdo),
            new \Core\Member\SectionMembershipRepository($this->pdo),
            new \Core\File\EncryptedFileStorageService(new \Core\File\FileRepository($this->pdo), $this->encryption, $storagePath),
            new \Core\File\FileRepository($this->pdo),
            $this->sectionService,
            $scoutYearService,
            $journalService,
            new \Core\Scheduler\SchedulerService(new \Core\Scheduler\SchedulerRepository($this->pdo)),
            $settingService
        );

        // Create scout year
        // The CURRENT year, not a year spelled out: this fixture means
        // « the year the application is in », and saying that as a
        // literal made it expire on 1 September. See
        // DatabaseTestHelper::scoutYear().
        [$label, $yearStart, $yearEnd] = DatabaseTestHelper::scoutYear();
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES ('{$label}', '{$yearStart}', '{$yearEnd}', 1)");
        $this->scoutYearId = (int) $this->pdo->lastInsertId();

        // Create Twig
        $twig = TestTwig::create([], ['param' => fn(string $k) => 'Test']);
        $twig->addGlobal('site_name', 'Test');
        $twig->addGlobal('is_authenticated', true);
        $twig->addGlobal('current_user_email', 'chief@test.be');
        $twig->addGlobal('current_user_role', 'chief');
        $twig->addGlobal('config_mode', false);
        $twig->addGlobal('cookie_consent_given', true);
        $twig->addGlobal('menus', null);
        $twig->addGlobal('current_path', '/chefs/staffs');
        $twig->addGlobal('route_breadcrumb', ['label' => 'Staffs', 'parents' => ['Espace animateurs']]);
        // The real section_photo() reads its service and the year from the
        // globals, as public/index.php supplies them.
        $sectionPhotoService = new \Core\Photo\SectionPhotoService(new \Core\Photo\SectionPhotoRepository($this->pdo));
        $twig->addGlobal('_section_photo_service', $sectionPhotoService);
        $twig->addGlobal('effective_scout_year_id', $this->scoutYearId);

        $this->controllerFactory = fn(?\Core\Module\HookRegistry $hooks = null) => new StaffsController(
            $twig,
            $this->sectionService,
            $this->memberService,
            $scoutYearResolver,
            $journalService,
            $this->badgeService,
            new UnitStaffSectionService(new \Core\Member\Repository\UnitStaffSectionRepository($this->pdo)),
            $this->sectionDocumentService,
            $settingService,
            new \Core\Member\SectionStaffAuthorizationService(
    new \Core\Member\Repository\StaffedSectionRepository($connection, $this->encryption, new \Core\Member\MemberEmailRepository($this->pdo, $this->encryption)),
    $this->sectionService
),
            $this->editableContent = new \Core\View\EditableContentService(new \Core\View\EditableContentRepository($this->pdo)),
            new \Core\Member\Repository\MemberSectionTotemRepository($this->pdo, $this->encryption),
            $hooks
        );
        $this->controller = ($this->controllerFactory)();


        // Set up session as chief
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        AuthSession::login(1, 'chief@test.be', 'chief');
    }

    private function createBranch(string $code, string $label, int $sortOrder): int
    {
        $stmt = $this->pdo->prepare('INSERT INTO age_branches (desk_code, label, sort_order) VALUES (?, ?, ?)');
        $stmt->execute([$code, $label, $sortOrder]);
        return (int) $this->pdo->lastInsertId();
    }

    private function createSection(string $deskCode, int $branchId, ?string $name = null, ?string $email = null): int
    {
        $stmt = $this->pdo->prepare('INSERT INTO sections (desk_code, age_branch_id, name, email) VALUES (?, ?, ?, ?)');
        $stmt->execute([$deskCode, $branchId, $name, $email]);
        return (int) $this->pdo->lastInsertId();
    }

    private function createMemberInSection(int $sectionId, string $firstName, string $functionRole = 'identified', string $email = 'member@test.be'): int
    {
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('DESK_" . uniqid() . "')");
        $memberId = (int) $this->pdo->lastInsertId();

        $stmt = $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, email_encrypted, email_blind_index, mobile_encrypted)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $memberId, $this->scoutYearId,
            $this->encryption->encrypt($firstName, 'member_years.first_name'),
            $this->encryption->encrypt('Dupont', 'member_years.last_name'),
            $this->encryption->encrypt($email, 'member_years.email'),
            $this->encryption->blindIndex(strtolower($email), 'email'),
            $this->encryption->encrypt('0498765432', 'member_years.mobile'),
        ]);
        $memberYearId = (int) $this->pdo->lastInsertId();

        $this->pdo->exec("INSERT OR IGNORE INTO functions (desk_code, label, role) VALUES ('{$functionRole}', 'Animateur', '{$functionRole}')");
        $stmt = $this->pdo->prepare('SELECT id FROM functions WHERE desk_code = ?');
        $stmt->execute([$functionRole]);
        $functionId = (int) $stmt->fetchColumn();

        $stmt = $this->pdo->prepare('SELECT age_branch_id FROM sections WHERE id = ?');
        $stmt->execute([$sectionId]);
        $branchId = (int) $stmt->fetchColumn();

        $stmt = $this->pdo->prepare(
            'INSERT INTO member_functions (member_year_id, function_id, section_id, age_branch_id, is_main_function)
             VALUES (?, ?, ?, ?, 1)'
        );
        $stmt->execute([$memberYearId, $functionId, $sectionId, $branchId]);

        return $memberYearId;
    }

    public function testIndexRendersWithSectionPickerAndStaffList(): void
    {
        $branchId = $this->createBranch('BAL', 'Baladins', 1);
        $sectionId = $this->createSection('BAL01', $branchId, 'Ma section');
        $this->createMemberInSection($sectionId, 'Alice', 'chief');

        $request = new Request('GET', '/chefs/staffs', [], [], [], []);
        $response = $this->controller->index($request, []);

        $this->assertSame(200, $response->getStatusCode());
        $body = $response->getBody();
        $this->assertStringContainsString('Staffs', $body);
        $this->assertStringContainsString('section-picker', $body);
        $this->assertStringContainsString('Ma section', $body);
        $this->assertStringContainsString('Alice', $body);
        // The section picker's colored dot — same single source of truth
        // (Core\Member\SectionService::colorForSection()) as every other
        // section picker/list across the site.
        $this->assertStringContainsString('background-color:', $body);
    }

    // ------------------------------------------------------------------
    // The section's responsable comes first (#1323-adjacent: #1324). The
    // definition is the trombinoscope's, reached through the core hook
    // `SectionResponsableProvider` — the page never names the module.
    // ------------------------------------------------------------------

    /** @return array{int, list<int>} the section id and the member year ids, in creation order */
    private function sectionWithStaff(string ...$firstNames): array
    {
        $branchId = $this->createBranch('BAL', 'Baladins', 1);
        $sectionId = $this->createSection('BAL01', $branchId, 'Ma section');
        $memberYearIds = [];
        foreach ($firstNames as $firstName) {
            $memberYearIds[] = $this->createMemberInSection($sectionId, $firstName, 'chief', strtolower($firstName) . '@test.be');
        }

        return [$sectionId, $memberYearIds];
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
        $sorted = $positions;
        asort($sorted);
        $this->assertSame($names, array_keys($sorted), 'order on the page');
    }

    /**
     * @param array<int, ?int> $responsableByMemberYear member year id answered for a section; null = no responsable
     */
    private function registryAnswering(?int $memberYearId, ?\ArrayObject $calls = null): \Core\Module\HookRegistry
    {
        $profile = $memberYearId === null ? null : $this->profileOf($memberYearId);
        $registry = new \Core\Module\HookRegistry();
        $registry->register(\Core\Module\SectionResponsableProvider::class, new class ($profile, $calls) implements \Core\Module\SectionResponsableProvider {
            public function __construct(private readonly ?\Core\Member\MemberProfile $profile, private readonly ?\ArrayObject $calls)
            {
            }

            public function getResponsable(int $sectionId, int $scoutYearId): ?\Core\Member\MemberProfile
            {
                $this->calls?->append([$sectionId, $scoutYearId]);

                return $this->profile;
            }

            public function getResponsables(array $sectionIds, int $scoutYearId): array
            {
                return [];
            }
        });

        return $registry;
    }

    private function profileOf(int $memberYearId): \Core\Member\MemberProfile
    {
        $stmt = $this->pdo->prepare('SELECT member_id FROM member_years WHERE id = ?');
        $stmt->execute([$memberYearId]);

        return new \Core\Member\MemberProfile(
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

    private function responsablePage(StaffsController $controller, int $sectionId): string
    {
        return $controller->index(
            new Request('GET', '/chefs/staffs', ['section' => (string) $sectionId], [], [], []),
            []
        )->getBody();
    }

    public function testTheResponsableComesFirstEvenWhenLastInAlphabeticalOrder(): void
    {
        [$sectionId, $ids] = $this->sectionWithStaff('Alice', 'Bob', 'Zoé');

        $controller = ($this->controllerFactory)($this->registryAnswering($ids[2]));

        $this->assertShownInOrder(['Zoé', 'Alice', 'Bob'], $this->responsablePage($controller, $sectionId));
    }

    public function testTheOthersKeepTheirAlphabeticalOrder(): void
    {
        [$sectionId, $ids] = $this->sectionWithStaff('Alice', 'Bob', 'Chloé', 'Zoé');

        $controller = ($this->controllerFactory)($this->registryAnswering($ids[2]));

        $this->assertShownInOrder(['Chloé', 'Alice', 'Bob', 'Zoé'], $this->responsablePage($controller, $sectionId));
    }

    public function testWithoutAResponsableTheOrderIsAlphabeticalAsBefore(): void
    {
        [$sectionId] = $this->sectionWithStaff('Zoé', 'Alice', 'Bob');

        $controller = ($this->controllerFactory)($this->registryAnswering(null));

        $this->assertShownInOrder(['Alice', 'Bob', 'Zoé'], $this->responsablePage($controller, $sectionId));
    }

    /** The trombinoscope module is off, or never was: the page degrades to what it did. */
    public function testWithoutAnyProviderTheOrderIsAlphabeticalAsBefore(): void
    {
        [$sectionId] = $this->sectionWithStaff('Zoé', 'Alice', 'Bob');

        foreach ([null, new \Core\Module\HookRegistry()] as $hooks) {
            $controller = ($this->controllerFactory)($hooks);
            $this->assertShownInOrder(['Alice', 'Bob', 'Zoé'], $this->responsablePage($controller, $sectionId));
        }
    }

    /** Nobody is added, dropped or shown twice. */
    public function testAResponsableWhoIsNotInThisListChangesNothing(): void
    {
        [$sectionId] = $this->sectionWithStaff('Alice', 'Bob');
        $otherSection = $this->createSection('BAL02', (int) $this->pdo->query('SELECT MIN(id) FROM age_branches')->fetchColumn(), 'Autre');
        $elsewhere = $this->createMemberInSection($otherSection, 'Zoé', 'chief', 'zoe@test.be');

        $controller = ($this->controllerFactory)($this->registryAnswering($elsewhere));
        $body = $this->responsablePage($controller, $sectionId);

        $this->assertShownInOrder(['Alice', 'Bob'], $body);
        $this->assertSame(1, substr_count($body, 'Alice'), 'Alice once');
        $this->assertSame(1, substr_count($body, 'Bob'), 'Bob once');
        $this->assertStringNotContainsString('Zoé', $body);
    }

    public function testTheResponsableIsAskedForTheSectionAndYearOnScreenOnceOnly(): void
    {
        [$sectionId, $ids] = $this->sectionWithStaff('Alice', 'Zoé');
        $calls = new \ArrayObject();

        $controller = ($this->controllerFactory)($this->registryAnswering($ids[1], $calls));
        $this->responsablePage($controller, $sectionId);

        $this->assertSame([[$sectionId, $this->scoutYearId]], $calls->getArrayCopy());
    }

    public function testAnotherSectionIsAskedForItsOwnResponsable(): void
    {
        [$first] = $this->sectionWithStaff('Alice', 'Zoé');
        $second = $this->createSection('BAL02', (int) $this->pdo->query('SELECT MIN(id) FROM age_branches')->fetchColumn(), 'Autre');
        $this->createMemberInSection($second, 'Bob', 'chief', 'bob@test.be');
        $this->createMemberInSection($second, 'Carl', 'chief', 'carl@test.be');
        $calls = new \ArrayObject();

        $controller = ($this->controllerFactory)($this->registryAnswering(null, $calls));
        $this->responsablePage($controller, $first);
        $this->responsablePage($controller, $second);

        $this->assertSame([[$first, $this->scoutYearId], [$second, $this->scoutYearId]], $calls->getArrayCopy());
    }

    /** The composition root hands the controller the hook registry — the test above proves nothing without it. */
    public function testTheCompositionRootWiresTheHookRegistryIntoTheController(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 4) . '/public/index.php');

        $this->assertMatchesRegularExpression(
            '/new StaffsController\((?:(?!\n\);).)*\$moduleHooks\s*\)/s',
            $source
        );
    }

    /** One person has no order to settle: nothing is asked of the module. */
    public function testASectionOfOneIsNotWorthAskingAbout(): void
    {
        [$sectionId, $ids] = $this->sectionWithStaff('Alice');
        $calls = new \ArrayObject();

        $controller = ($this->controllerFactory)($this->registryAnswering($ids[0], $calls));
        $body = $this->responsablePage($controller, $sectionId);

        $this->assertStringContainsString('Alice', $body);
        $this->assertSame([], $calls->getArrayCopy());
    }

    /** Reading and editing see the same order: the order belongs to the section, not to the viewer. */
    public function testTheOrderIsTheSameForAReaderAndForSomeoneWhoMayEditTheBadges(): void
    {
        [$sectionId, $ids] = $this->sectionWithStaff('Alice', 'Bob', 'Zoé');
        $controller = ($this->controllerFactory)($this->registryAnswering($ids[2]));

        $asChief = $this->responsablePage($controller, $sectionId);
        AuthSession::login(1, 'admin@test.be', 'admin');
        $asAdmin = $this->responsablePage($controller, $sectionId);

        $this->assertShownInOrder(['Zoé', 'Alice', 'Bob'], $asChief);
        $this->assertShownInOrder(['Zoé', 'Alice', 'Bob'], $asAdmin);
    }

    // ---- the phone row centres its icon on the number (#1352) ----

    public function testTheMobileRowCentresItsIconOnTheNumber(): void
    {
        $branchId = $this->createBranch('BAL', 'Baladins', 1);
        $sectionId = $this->createSection('BAL01', $branchId, 'Ma section');
        $this->createMemberInSection($sectionId, 'Alice', 'chief');

        $body = $this->responsablePage($this->controller, $sectionId);

        $this->assertStringContainsString('staff-contact-row staff-contact-row--phone', $body);
        $this->assertStringContainsString('bi-phone', $body);
    }

    /** The fallback branch: a landline when there is no mobile. */
    public function testTheLandlineFallbackRowIsCentredToo(): void
    {
        $branchId = $this->createBranch('BAL', 'Baladins', 1);
        $sectionId = $this->createSection('BAL01', $branchId, 'Ma section');
        $memberYearId = $this->createMemberInSection($sectionId, 'Alice', 'chief');
        $this->pdo->prepare('UPDATE member_years SET mobile_encrypted = NULL, phone_encrypted = ? WHERE id = ?')
            ->execute([$this->encryption->encrypt('02 123 45 67', 'member_years.phone'), $memberYearId]);

        $body = $this->responsablePage($this->controller, $sectionId);

        $this->assertStringContainsString('bi-telephone', $body);
        $this->assertStringContainsString('staff-contact-row staff-contact-row--phone', $body);
    }

    /** Only the phone row: a wrapped address or training level keeps its icon on the first line. */
    public function testOnlyThePhoneRowsAreCentred(): void
    {
        $template = (string) file_get_contents(dirname(__DIR__, 4) . '/core/View/templates/chefs/staffs.html.twig');
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/public/assets/css/components.css');

        $this->assertSame(2, substr_count($template, 'staff-contact-row staff-contact-row--phone'), 'mobile and landline');
        $this->assertMatchesRegularExpression('/\.staff-contact-row\s*\{[^}]*align-items:\s*start/s', $css);
        $this->assertMatchesRegularExpression('/\.staff-contact-row--phone\s*\{[^}]*align-items:\s*center/s', $css);
        foreach (['bi-mortarboard', 'bi-envelope'] as $icon) {
            $this->assertMatchesRegularExpression(
                '/<div class="staff-contact-row">\s*<i class="bi ' . $icon . '/',
                $template,
                $icon . ' row keeps the top alignment'
            );
        }
    }

    public function testIndexBreadcrumbReflectsTheSelectedSection(): void
    {
        // The section picker changes what this page shows without changing
        // its URL — the breadcrumb's own active segment must reflect the
        // currently selected section, not just the static "Staffs" label.
        $branchId = $this->createBranch('BAL', 'Baladins', 1);
        $sectionId = $this->createSection('BAL01', $branchId, 'Ma section');

        $request = new Request('GET', '/chefs/staffs', ['section' => (string) $sectionId], [], [], []);
        $response = $this->controller->index($request, []);

        $body = $response->getBody();
        $this->assertMatchesRegularExpression(
            '/aria-current="page">\s*Staffs · Ma section\s*</',
            $body
        );
    }

    public function testIndexRendersSectionDocumentsAccordionWithACompressedDocument(): void
    {
        $branchId = $this->createBranch('BAL', 'Baladins', 1);
        $sectionId = $this->createSection('BAL01', $branchId, 'Ma section');
        $this->createMemberInSection($sectionId, 'Alice', 'chief');

        $document = $this->sectionDocumentService->upload(
            $sectionId, $this->scoutYearId, str_repeat('%PDF-1.4 x', 500), 'application/pdf',
            'camp.pdf', 'Carnet de camp', 'Description du carnet', null
        );
        $this->sectionDocumentService->refreshDetectedBackend();
        // Simulate a completed compression for the size-badge assertion below.
        $repo = new \Core\Member\SectionDocumentRepository($this->pdo);
        $repo->markCompressed($document->id, 1000);

        $request = new Request('GET', '/chefs/staffs?section=' . $sectionId, ['section' => (string) $sectionId], [], [], []);
        $response = $this->controller->index($request, []);

        $body = $response->getBody();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Documents de section', $body);
        $this->assertStringContainsString('Carnet de camp', $body);
        $this->assertStringContainsString($this->scoutYear2025Label(), $body);
        $this->assertStringContainsString('Mo', $body);
    }

    /**
     * #804: the warning « aucun outil de compression » is the CRON's answer,
     * because it is the cron that compresses these documents. Measured by the
     * web PHP it announced « nothing will be compressed » on hosts where the
     * web is sandboxed and the cron compresses very well.
     *
     * @return iterable<string, array{?bool, ?string, bool}>
     */
    public static function cronMeasurements(): iterable
    {
        yield 'the cron found no tool' => [true, 'none', true];
        yield 'the cron cannot call proc_open' => [false, 'none', true];
        yield 'the cron found ghostscript' => [true, 'ghostscript', false];
        yield 'the cron has not measured PDFs yet' => [null, null, false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('cronMeasurements')]
    public function testTheNoCompressionToolWarningFollowsWhatTheCronMeasured(
        ?bool $procOpen,
        ?string $backend,
        bool $warns
    ): void {
        $this->settingService->register(
            \Core\System\CronExecutionFacts::SETTING,
            '',
            'text',
            'x',
            'x',
            null,
            null,
            null,
            false
        );
        $this->settingService->setInternal(\Core\System\CronExecutionFacts::SETTING, (string) json_encode(
            (new \Core\System\CronExecutionFacts(
                1_800_000_000, 'cli', true, true, 'exec', 'code 0', null, null, $procOpen, $backend
            ))->toArray()
        ));
        $branchId = $this->createBranch('BAL', 'Baladins', 1);
        $sectionId = $this->createSection('BAL01', $branchId, 'Ma section');
        $this->createMemberInSection($sectionId, 'Alice', 'chief');

        $body = $this->controller->index(
            new Request('GET', '/chefs/staffs', ['section' => (string) $sectionId], [], [], []),
            []
        )->getBody();

        $this->assertSame($warns, str_contains($body, 'aucun outil de compression n\'est disponible'));
    }

    private function scoutYear2025Label(): string
    {
        $stmt = $this->pdo->prepare('SELECT label FROM scout_years WHERE id = ?');
        $stmt->execute([$this->scoutYearId]);
        return (string) $stmt->fetchColumn();
    }

    public function testIndexRendersTheSectionStaffPhotoWhenOneExists(): void
    {
        $branchId = $this->createBranch('BAL', 'Baladins', 1);
        $sectionId = $this->createSection('BAL01', $branchId, 'Ma section');

        $stmt = $this->pdo->prepare(
            "INSERT INTO files (relative_path, original_name, mime_type, size_bytes) VALUES ('core/section_photos/x.jpg', 'x.jpg', 'image/jpeg', 100)"
        );
        $stmt->execute();
        $fileId = (int) $this->pdo->lastInsertId();
        (new \Core\Photo\SectionPhotoRepository($this->pdo))->upsert($sectionId, $this->scoutYearId, $fileId, null);

        $request = new Request('GET', '/chefs/staffs?section=' . $sectionId, [], [], [], []);
        $response = $this->controller->index($request, []);

        // The real section_photo(): the medium rendition, not the original
        // (the double this test used to register pointed at /files/{id}).
        $this->assertStringContainsString('src="/files/' . $fileId . '/md"', $response->getBody());
    }

    public function testIndexRendersNothingForTheSectionPhotoWhenNoneExists(): void
    {
        $branchId = $this->createBranch('BAL', 'Baladins', 1);
        $this->createSection('BAL01', $branchId, 'Ma section');

        $request = new Request('GET', '/chefs/staffs', [], [], [], []);
        $response = $this->controller->index($request, []);

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testChiefSeesAllSections(): void
    {
        $balId = $this->createBranch('BAL', 'Baladins', 1);
        $louId = $this->createBranch('LOU', 'Louveteaux', 2);
        $this->createSection('BAL01', $balId, 'Section Bal');
        $this->createSection('LOU01', $louId, 'Section Lou');

        $request = new Request('GET', '/chefs/staffs', [], [], [], []);
        $response = $this->controller->index($request, []);

        $body = $response->getBody();
        $this->assertStringContainsString('Section Bal', $body);
        $this->assertStringContainsString('Section Lou', $body);
    }

    public function testIntendantSeesOnlyLinkedSections(): void
    {
        // Set session as intendant
        AuthSession::login(2, 'intendant@test.be', 'intendant');

        $balId = $this->createBranch('BAL', 'Baladins', 1);
        $louId = $this->createBranch('LOU', 'Louveteaux', 2);
        $sectionA = $this->createSection('BAL01', $balId, 'Section Bal');
        $sectionB = $this->createSection('LOU01', $louId, 'Section Lou');

        // Link intendant to sectionA only
        $this->createMemberInSection($sectionA, 'Intendant', 'intendant', 'intendant@test.be');

        $request = new Request('GET', '/chefs/staffs', [], [], [], []);
        $response = $this->controller->index($request, []);

        $body = $response->getBody();
        $this->assertStringContainsString('Section Bal', $body);
        $this->assertStringNotContainsString('Section Lou', $body);
    }

    public function testChiefSeesUnitStaffWhenNoRealSections(): void
    {
        // A chief always sees "Staff d'U", even with no imported sections —
        // StaffsController::index() ensures the section exists on every
        // load, so the empty-state message does not apply to them.
        $request = new Request('GET', '/chefs/staffs', [], [], [], []);
        $response = $this->controller->index($request, []);

        $body = $response->getBody();
        $this->assertStringContainsString('Staff d', $body);
        $this->assertStringNotContainsString('Aucune section disponible', $body);
    }

    public function testUnconfiguredSectionShowsWarning(): void
    {
        $branchId = $this->createBranch('BAL', 'Baladins', 1);
        $sectionId = $this->createSection('BAL01', $branchId); // No name

        // Select the unconfigured section explicitly.
        $request = new Request('GET', '/chefs/staffs', ['section' => (string) $sectionId], [], [], []);
        $response = $this->controller->index($request, []);

        $body = $response->getBody();
        // Static template text is not HTML-escaped, so the apostrophe is literal.
        $this->assertStringContainsString("n'a pas encore de nom configuré", $body);
        // Renaming a section is no longer done from this page — the
        // warning must point chiefs to Correspondances Desk instead of a
        // now-removed inline edit affordance.
        $this->assertStringContainsString('Correspondances Desk', $body);
    }

    public function testIndexPassesActiveBadgesToChief(): void
    {
        $branchId = $this->createBranch('BAL', 'Baladins', 1);
        $sectionId = $this->createSection('BAL01', $branchId, 'Ma section');
        $this->createMemberInSection($sectionId, 'Alice', 'chief', 'chief@test.be');
        $this->badgeService->create('Communication');

        $request = new Request('GET', '/chefs/staffs', [], [], [], []);
        $response = $this->controller->index($request, []);

        $this->assertStringContainsString('Communication', $response->getBody());
    }

    public function testIndexRendersBadgesAsASelectBarPerMemberWithCorrectSelectionState(): void
    {
        // The badge picker reuses partials/select_bar.html.twig (mode
        // multi) — same component as the section picker above the staff
        // list, one instance per member so each keeps its own selection
        // independent of the others.
        $branchId = $this->createBranch('BAL', 'Baladins', 1);
        $sectionId = $this->createSection('BAL01', $branchId, 'Ma section');
        $memberYearId = $this->createMemberInSection($sectionId, 'Alice', 'chief', 'chief@test.be');
        $assignedBadge = $this->badgeService->create('Communication');
        $unassignedBadge = $this->badgeService->create('Animation');
        $this->badgeService->toggleAssignment($memberYearId, $assignedBadge->id, 1);

        $request = new Request('GET', '/chefs/staffs', [], [], [], []);
        $response = $this->controller->index($request, []);

        $body = $response->getBody();
        $this->assertStringContainsString('id="badge-picker-' . $memberYearId . '"', $body);
        $this->assertStringContainsString('data-mode="multi"', $body);
        $this->assertStringContainsString('data-member-year-id="' . $memberYearId . '"', $body);

        // The Communication chip (assigned) must be selected, Animation
        // (not assigned) must not — order in the DOM is available_badges'
        // own order, so locate each chip by its data-id.
        $this->assertMatchesRegularExpression(
            '/data-id="' . $assignedBadge->id . '"[^>]*data-selected="true"/',
            $body
        );
        $this->assertMatchesRegularExpression(
            '/data-id="' . $unassignedBadge->id . '"[^>]*data-selected="false"/',
            $body
        );
    }

    public function testToggleBadgeAssignsThenUnassigns(): void
    {
        $branchId = $this->createBranch('BAL', 'Baladins', 1);
        $sectionId = $this->createSection('BAL01', $branchId);
        $memberYearId = $this->createMemberInSection($sectionId, 'Alice', 'chief', 'chief@test.be');
        $badge = $this->badgeService->create('Communication');

        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        $request = $this->createJsonRequest([
            'member_year_id' => $memberYearId,
            'badge_id' => $badge->id,
            '_csrf_token' => $token,
        ]);
        $response = $this->controller->toggleBadge($request, []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertTrue($decoded['success']);
        $this->assertTrue($decoded['assigned']);
        $this->assertCount(1, $this->badgeService->getBadgesForMemberYear($memberYearId));
    }

    public function testToggleBadgeValidatesCsrf(): void
    {
        $branchId = $this->createBranch('BAL', 'Baladins', 1);
        $sectionId = $this->createSection('BAL01', $branchId);
        $memberYearId = $this->createMemberInSection($sectionId, 'Alice', 'chief');
        $badge = $this->badgeService->create('Communication');

        $request = $this->createJsonRequest([
            'member_year_id' => $memberYearId,
            'badge_id' => $badge->id,
            '_csrf_token' => 'invalid',
        ]);
        $response = $this->controller->toggleBadge($request, []);

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testToggleBadgeWithInactiveBadgeReturnsError(): void
    {
        $branchId = $this->createBranch('BAL', 'Baladins', 1);
        $sectionId = $this->createSection('BAL01', $branchId);
        $memberYearId = $this->createMemberInSection($sectionId, 'Alice', 'chief', 'chief@test.be');
        $badge = $this->badgeService->create('Communication');
        $this->badgeService->setActive($badge->id, false);

        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        $request = $this->createJsonRequest([
            'member_year_id' => $memberYearId,
            'badge_id' => $badge->id,
            '_csrf_token' => $token,
        ]);
        $response = $this->controller->toggleBadge($request, []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertFalse($decoded['success']);
    }

    // --- Section documents: the write affordance follows the SECTION, the
    // badge picker still follows the ROLE (IT-01) ---

    public function testTheAddDocumentButtonAppearsOnASectionTheChiefAnimates(): void
    {
        $branchId = $this->createBranch('BAL', 'Baladins', 1);
        $sectionId = $this->createSection('BAL01', $branchId, 'Section Bal');
        $this->createMemberInSection($sectionId, 'Alice', 'chief', 'chief@test.be');

        $request = new Request('GET', '/chefs/staffs', ['section' => (string) $sectionId], [], [], []);
        $body = $this->controller->index($request, [])->getBody();

        $this->assertStringContainsString('Ajouter un document', $body);
    }

    public function testTheAddDocumentButtonIsAbsentOnASectionTheChiefDoesNotAnimate(): void
    {
        $balId = $this->createBranch('BAL', 'Baladins', 1);
        $louId = $this->createBranch('LOU', 'Louveteaux', 2);
        $own = $this->createSection('BAL01', $balId, 'Section Bal');
        $other = $this->createSection('LOU01', $louId, 'Section Lou');
        $this->createMemberInSection($own, 'Alice', 'chief', 'chief@test.be');

        $request = new Request('GET', '/chefs/staffs', ['section' => (string) $other], [], [], []);
        $body = $this->controller->index($request, [])->getBody();

        $this->assertStringNotContainsString('Ajouter un document', $body);
    }

    public function testAnotherSectionsDocumentsRenderReadOnly(): void
    {
        $balId = $this->createBranch('BAL', 'Baladins', 1);
        $louId = $this->createBranch('LOU', 'Louveteaux', 2);
        $own = $this->createSection('BAL01', $balId, 'Section Bal');
        $other = $this->createSection('LOU01', $louId, 'Section Lou');
        $this->createMemberInSection($own, 'Alice', 'chief', 'chief@test.be');
        $this->sectionDocumentService->upload(
            $other, $this->scoutYearId, str_repeat('%PDF-1.4 x', 50), 'application/pdf',
            'camp.pdf', 'Carnet des Louveteaux', null, null
        );

        $request = new Request('GET', '/chefs/staffs', ['section' => (string) $other], [], [], []);
        $body = $this->controller->index($request, [])->getBody();

        // Still readable — narrowing the WRITE must never hide the section.
        $this->assertStringContainsString('Carnet des Louveteaux', $body);
        // But no editable control and no reorder/delete endpoint.
        $this->assertStringNotContainsString('section-document-title-input', $body);
        $this->assertStringNotContainsString('/chefs/staffs/documents/reorder', $body);
        $this->assertStringNotContainsString('/chefs/staffs/documents/delete', $body);
    }

    public function testAdminAnimatesEverySectionAndKeepsTheAddButtonEverywhere(): void
    {
        AuthSession::login(3, 'cu@test.be', 'admin');

        $louId = $this->createBranch('LOU', 'Louveteaux', 2);
        $sectionId = $this->createSection('LOU01', $louId, 'Section Lou');

        $request = new Request('GET', '/chefs/staffs', ['section' => (string) $sectionId], [], [], []);
        $body = $this->controller->index($request, [])->getBody();

        $this->assertStringContainsString('Ajouter un document', $body);
    }

    public function testAChiefWithoutAnyStaffedSectionIsToldWhy(): void
    {
        $branchId = $this->createBranch('BAL', 'Baladins', 1);
        $sectionId = $this->createSection('BAL01', $branchId, 'Section Bal');
        // Deliberately NOT linked to chief@test.be — the Desk import case
        // where the account carries no section-bound animateur function.
        $this->createMemberInSection($sectionId, 'Alice', 'chief', 'someone.else@test.be');

        $request = new Request('GET', '/chefs/staffs', ['section' => (string) $sectionId], [], [], []);
        $body = $this->controller->index($request, [])->getBody();

        $this->assertStringNotContainsString('Ajouter un document', $body);
        $this->assertStringContainsString('aucune fonction d\'animateur ne vous est rattachée', $body);
    }

    public function testTheExplanationIsNotShownToAChiefWhoDoesAnimateASection(): void
    {
        $branchId = $this->createBranch('BAL', 'Baladins', 1);
        $sectionId = $this->createSection('BAL01', $branchId, 'Section Bal');
        $this->createMemberInSection($sectionId, 'Alice', 'chief', 'chief@test.be');

        $request = new Request('GET', '/chefs/staffs', ['section' => (string) $sectionId], [], [], []);
        $body = $this->controller->index($request, [])->getBody();

        $this->assertStringNotContainsString('aucune fonction d\'animateur ne vous est rattachée', $body);
    }

    public function testTheBadgePickerFollowsTheSectionTheChiefAnimates(): void
    {
        // Issue #1107: badges are given and taken only on the sections the
        // chief animates. Another section's staff show their badges
        // read-only.
        $balId = $this->createBranch('BAL', 'Baladins', 1);
        $louId = $this->createBranch('LOU', 'Louveteaux', 2);
        $own = $this->createSection('BAL01', $balId, 'Section Bal');
        $other = $this->createSection('LOU01', $louId, 'Section Lou');
        $ownYearId = $this->createMemberInSection($own, 'Alice', 'chief', 'chief@test.be');
        $memberYearId = $this->createMemberInSection($other, 'Bob', 'chief', 'bob@test.be');
        $badge = $this->badgeService->create('Communication');
        $this->badgeService->toggleAssignment($memberYearId, $badge->id, 1);

        $body = $this->staffsPage($other);
        $this->assertStringNotContainsString('id="badge-picker-' . $memberYearId . '"', $body);
        $this->assertStringContainsString('Communication', $body, 'the badge Bob wears is still shown');

        $this->assertStringContainsString('id="badge-picker-' . $ownYearId . '"', $this->staffsPage($own));
    }

    /**
     * Issue #1107 (audit SEC-009): a chief of one section can neither give
     * nor take a badge on the staff of another — and nothing is written
     * before the refusal.
     */
    public function testAChiefCannotToggleABadgeOnAnotherSectionsStaff(): void
    {
        $balId = $this->createBranch('BAL', 'Baladins', 1);
        $louId = $this->createBranch('LOU', 'Louveteaux', 2);
        $this->createMemberInSection($this->createSection('BAL01', $balId), 'Alice', 'chief', 'chief@test.be');
        $other = $this->createSection('LOU01', $louId);
        $treasurer = $this->createMemberInSection($other, 'Bob', 'chief', 'bob@test.be');
        $stranger = $this->createMemberInSection($other, 'Carl', 'chief', 'carl@test.be');
        $badge = $this->treasurerBadge();
        $this->badgeService->toggleAssignment($treasurer, $badge->id, 1);

        $takeAway = $this->controller->toggleBadge($this->badgeToggle($treasurer, $badge->id), []);
        $give = $this->controller->toggleBadge($this->badgeToggle($stranger, $badge->id), []);

        $this->assertSame(403, $takeAway->getStatusCode());
        $this->assertSame(403, $give->getStatusCode());
        $this->assertFalse(json_decode($give->getBody(), true)['success']);
        $this->assertCount(1, $this->badgeService->getBadgesForMemberYear($treasurer), 'still the treasurer');
        $this->assertSame([], $this->badgeService->getBadgesForMemberYear($stranger));
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM event_log')->fetchColumn());
    }

    /**
     * The Trésorier badge opens the account of every section its holder
     * animates: a chief who shares only one of them cannot change it, while
     * an ordinary badge only needs one section in common.
     */
    public function testTheTreasurerBadgeNeedsEverySectionItsHolderAnimates(): void
    {
        $balId = $this->createBranch('BAL', 'Baladins', 1);
        $louId = $this->createBranch('LOU', 'Louveteaux', 2);
        $shared = $this->createSection('BAL01', $balId);
        $other = $this->createSection('LOU01', $louId);
        $alice = $this->createMemberInSection($shared, 'Alice', 'chief', 'chief@test.be');
        $bob = $this->createMemberInSection($shared, 'Bob', 'chief', 'bob@test.be');
        $this->addFunction($bob, $other);
        $treasurer = $this->treasurerBadge();
        $ordinary = $this->badgeService->create('Communication');

        $refused = $this->controller->toggleBadge($this->badgeToggle($bob, $treasurer->id), []);
        $this->assertSame(403, $refused->getStatusCode(), 'Alice does not animate the Louveteaux');
        $this->assertSame([], $this->badgeService->getBadgesForMemberYear($bob));

        $accepted = $this->controller->toggleBadge($this->badgeToggle($bob, $ordinary->id), []);
        $this->assertSame(200, $accepted->getStatusCode());

        $this->addFunction($alice, $other);
        $now = $this->controller->toggleBadge($this->badgeToggle($bob, $treasurer->id), []);
        $this->assertSame(200, $now->getStatusCode(), 'animating both, Alice may');
    }

    /**
     * #1933. On an older year's record the question is the same as on
     * today's: does the caller staff that section NOW. A former animateur
     * of the section is refused; its current one is not.
     */
    public function testOnAPastYearRecordOnlyTheSectionsCurrentStaffTogglesABadge(): void
    {
        $this->pdo->prepare('INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES (?, ?, ?, 0)')
            ->execute(['2023-2024', '2023-09-01', '2024-08-31']);
        $pastYearId = (int) $this->pdo->lastInsertId();
        $toPastYear = $this->pdo->prepare('UPDATE member_years SET scout_year_id = ? WHERE id = ?');
        $section = $this->createSection('BAL01', $this->createBranch('BAL', 'Baladins', 1));
        $elsewhere = $this->createSection('LOU01', $this->createBranch('LOU', 'Louveteaux', 2));
        $badge = $this->badgeService->create('Communication');

        // Alice animated the Baladins in 2023-2024 and the Louveteaux today.
        $alicePast = $this->createMemberInSection($section, 'Alice', 'chief', 'chief@test.be');
        $toPastYear->execute([$pastYearId, $alicePast]);
        $this->createMemberInSection($elsewhere, 'Alice', 'chief', 'chief@test.be');
        // Bob's 2023-2024 record, on the Baladins' staff that year.
        $bobPast = $this->createMemberInSection($section, 'Bob', 'chief', 'bob@test.be');
        $toPastYear->execute([$pastYearId, $bobPast]);

        $refused = $this->controller->toggleBadge($this->badgeToggle($bobPast, $badge->id), []);
        $this->assertSame(403, $refused->getStatusCode(), 'a former animateur of the section');
        $this->assertSame([], $this->badgeService->getBadgesForMemberYear($bobPast));

        // Carol animates the Baladins today.
        $this->createMemberInSection($section, 'Carol', 'chief', 'carol@test.be');
        AuthSession::login(2, 'carol@test.be', 'chief');
        $accepted = $this->controller->toggleBadge($this->badgeToggle($bobPast, $badge->id), []);
        $this->assertSame(200, $accepted->getStatusCode(), 'the section\'s current animateur');
    }

    /** Within their own section a chief toggles a colleague's badge. */
    public function testAChiefTogglesABadgeOnTheStaffOfTheirOwnSection(): void
    {
        $own = $this->createSection('BAL01', $this->createBranch('BAL', 'Baladins', 1));
        $this->createMemberInSection($own, 'Alice', 'chief', 'chief@test.be');
        $colleague = $this->createMemberInSection($own, 'Bob', 'chief', 'bob@test.be');
        $badge = $this->badgeService->create('Communication');

        $response = $this->controller->toggleBadge($this->badgeToggle($colleague, $badge->id), []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertCount(1, $this->badgeService->getBadgesForMemberYear($colleague));
    }

    /** A chef d'unité (admin) animates every section, as everywhere on this page. */
    public function testAChefDUniteTogglesABadgeInAnySection(): void
    {
        AuthSession::login(3, 'admin@test.be', 'admin');
        $section = $this->createSection('LOU01', $this->createBranch('LOU', 'Louveteaux', 2));
        $memberYearId = $this->createMemberInSection($section, 'Bob', 'chief', 'bob@test.be');
        $badge = $this->badgeService->create('Communication');

        $response = $this->controller->toggleBadge($this->badgeToggle($memberYearId, $badge->id), []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertCount(1, $this->badgeService->getBadgesForMemberYear($memberYearId));
    }

    /**
     * A « Référent » badge lives on Staff d'U members only: what matters is
     * animating Staff d'U, not another section the same person animates.
     */
    public function testAReferentBadgeNeedsTheCallerToAnimateStaffDU(): void
    {
        $balId = $this->createBranch('BAL', 'Baladins', 1);
        $bal = $this->createSection('BAL01', $balId, 'Section Bal');
        $unitStaff = $this->createSection(UnitStaffSectionService::DESK_CODE, $balId, "Staff d'U");
        $alice = $this->createMemberInSection($bal, 'Alice', 'chief', 'chief@test.be');
        $bob = $this->createMemberInSection($unitStaff, 'Bob', 'chief', 'bob@test.be');
        $this->addFunction($bob, $bal);
        $this->pdo->prepare("INSERT INTO badges (name, referent_section_id) VALUES ('Référent Bal', ?)")
            ->execute([$bal]);
        $referent = (int) $this->pdo->lastInsertId();

        $refused = $this->controller->toggleBadge($this->badgeToggle($bob, $referent), []);
        $this->assertSame(403, $refused->getStatusCode(), 'Alice animates Bob\'s Baladins, not his Staff d\'U');
        $this->assertSame([], $this->badgeService->getBadgesForMemberYear($bob));

        $this->addFunction($alice, $unitStaff);
        $accepted = $this->controller->toggleBadge($this->badgeToggle($bob, $referent), []);
        $this->assertSame(200, $accepted->getStatusCode());
        $this->assertCount(1, $this->badgeService->getBadgesForMemberYear($bob));
    }

    /** Giving or taking the Trésorier badge goes to the security journal; other badges stay at info. */
    public function testTheTreasurerBadgeIsJournalledAsSecurity(): void
    {
        $section = $this->createSection('BAL01', $this->createBranch('BAL', 'Baladins', 1));
        $memberYearId = $this->createMemberInSection($section, 'Alice', 'chief', 'chief@test.be');
        $treasurer = $this->treasurerBadge();
        $other = $this->badgeService->create('Communication');

        $this->controller->toggleBadge($this->badgeToggle($memberYearId, $treasurer->id), []);
        $this->controller->toggleBadge($this->badgeToggle($memberYearId, $treasurer->id), []);
        $this->controller->toggleBadge($this->badgeToggle($memberYearId, $other->id), []);

        $rows = $this->pdo->query('SELECT event_type, level, context FROM event_log ORDER BY id')
            ->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertSame(
            [['badge_assigned', 'security'], ['badge_unassigned', 'security'], ['badge_assigned', 'info']],
            array_map(static fn(array $row): array => [$row['event_type'], $row['level']], $rows)
        );
        $this->assertSame(
            ['member_year_id' => $memberYearId, 'badge_id' => $treasurer->id],
            json_decode((string) $rows[0]['context'], true),
            'identifiers only'
        );
    }

    private function treasurerBadge(): \Core\Badge\Badge
    {
        $this->badgeService->ensureDefaults();
        foreach ($this->badgeService->getAll() as $badge) {
            if ($badge->name === BadgeService::BADGE_TREASURER) {
                return $badge;
            }
        }
        $this->fail('the Trésorier badge is seeded by ensureDefaults()');
    }

    private function addFunction(int $memberYearId, int $sectionId): void
    {
        $this->pdo->prepare(
            "INSERT INTO member_functions (member_year_id, function_id, section_id, age_branch_id, is_main_function)
             SELECT ?, f.id, s.id, s.age_branch_id, 0 FROM functions f, sections s
              WHERE f.desk_code = 'chief' AND s.id = ?"
        )->execute([$memberYearId, $sectionId]);
    }

    private function badgeToggle(int $memberYearId, int $badgeId): Request
    {
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        return $this->createJsonRequest([
            'member_year_id' => $memberYearId,
            'badge_id' => $badgeId,
            '_csrf_token' => $token,
        ]);
    }

    // --- Section totem (issue #722) ---

    public function testSaveSectionTotemSetsChangesAndClears(): void
    {
        $branchId = $this->createBranch('LOU', 'Louveteaux', 1);
        $sectionId = $this->createSection('LOU01', $branchId, 'Meute');
        $this->createMemberInSection($sectionId, 'Alice', 'chief', 'chief@test.be');
        $memberYearId = $this->createMemberInSection($sectionId, 'Élie', 'chief');
        $totems = new \Core\Member\Repository\MemberSectionTotemRepository($this->pdo, $this->encryption);

        foreach (['Akela', 'Baloo', ''] as $totem) {
            $response = $this->controller->saveSectionTotem($this->sectionTotemRequest($memberYearId, $sectionId, $totem), []);
            $this->assertSame(200, $response->getStatusCode());
            $this->assertTrue(json_decode($response->getBody(), true)['success']);
            $expected = $totem === '' ? [] : [$memberYearId => [$sectionId => $totem]];
            $this->assertSame($expected, $totems->forMemberYears([$memberYearId]));
        }

        // The journal says what changed for whom, never the totem itself.
        $journal = (string) $this->pdo->query("SELECT GROUP_CONCAT(description || ' ' || COALESCE(context, '')) FROM event_log")->fetchColumn();
        $this->assertStringContainsString('Totem de section', $journal);
        $this->assertStringNotContainsString('Akela', $journal);
    }

    public function testSaveSectionTotemRefusesASectionTheMemberIsNotIn(): void
    {
        $branchId = $this->createBranch('LOU', 'Louveteaux', 1);
        $meute = $this->createSection('LOU01', $branchId, 'Meute');
        $autre = $this->createSection('LOU02', $branchId, 'Autre meute');
        $caller = $this->createMemberInSection($meute, 'Alice', 'chief', 'chief@test.be');
        $this->addFunction($caller, $autre);
        $memberYearId = $this->createMemberInSection($meute, 'Élie', 'chief');

        $response = $this->controller->saveSectionTotem($this->sectionTotemRequest($memberYearId, $autre, 'Akela'), []);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM member_section_totems')->fetchColumn());
    }

    public function testSaveSectionTotemRefusesAnAnimeOfTheSection(): void
    {
        $branchId = $this->createBranch('LOU', 'Louveteaux', 1);
        $meute = $this->createSection('LOU01', $branchId, 'Meute');
        $this->createMemberInSection($meute, 'Alice', 'chief', 'chief@test.be');
        $anime = $this->createMemberInSection($meute, 'Lou', 'identified', 'lou@test.be');

        $response = $this->controller->saveSectionTotem($this->sectionTotemRequest($anime, $meute, 'Akela'), []);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM member_section_totems')->fetchColumn());
    }

    public function testSaveSectionTotemRefusesAChiefOfAnotherScoutYear(): void
    {
        $branchId = $this->createBranch('LOU', 'Louveteaux', 1);
        $meute = $this->createSection('LOU01', $branchId, 'Meute');
        $this->createMemberInSection($meute, 'Alice', 'chief', 'chief@test.be');
        $memberYearId = $this->createMemberInSection($meute, 'Élie', 'chief');
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date) VALUES ('2010-2011', '2010-09-01', '2011-08-31')");
        $pastYear = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("UPDATE member_years SET scout_year_id = {$pastYear} WHERE id = {$memberYearId}");

        $response = $this->controller->saveSectionTotem($this->sectionTotemRequest($memberYearId, $meute, 'Akela'), []);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM member_section_totems')->fetchColumn());
    }

    /**
     * Issue #1544: a chief of another section can neither set nor clear the
     * totem of this section's staff, and the page offers no input there.
     */
    public function testAChiefOfAnotherSectionCannotSetASectionTotem(): void
    {
        $branchId = $this->createBranch('LOU', 'Louveteaux', 1);
        $meute = $this->createSection('LOU01', $branchId, 'Meute');
        $autre = $this->createSection('LOU02', $branchId, 'Autre meute');
        $this->createMemberInSection($autre, 'Alice', 'chief', 'chief@test.be');
        $memberYearId = $this->createMemberInSection($meute, 'Élie', 'chief');
        $totems = new \Core\Member\Repository\MemberSectionTotemRepository($this->pdo, $this->encryption);
        $totems->set($memberYearId, $meute, 'Akela');

        $set = $this->controller->saveSectionTotem($this->sectionTotemRequest($memberYearId, $meute, 'Baloo'), []);
        $clear = $this->controller->saveSectionTotem($this->sectionTotemRequest($memberYearId, $meute, ''), []);

        $this->assertSame(403, $set->getStatusCode());
        $this->assertSame(403, $clear->getStatusCode());
        $this->assertSame([$memberYearId => [$meute => 'Akela']], $totems->forMemberYears([$memberYearId]));
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM event_log')->fetchColumn());

        $body = $this->controller
            ->index(new Request('GET', '/chefs/staffs', ['section' => (string) $meute], [], [], []), [])
            ->getBody();
        $this->assertStringContainsString('Élie (Akela)', $body);
        $this->assertStringNotContainsString('section-totem-input', $body, 'no input that could only be refused');
    }

    /** A chef d'unité (admin) animates every section, as everywhere on this page. */
    public function testAChefDUniteSetsASectionTotemInAnySection(): void
    {
        AuthSession::login(3, 'admin@test.be', 'admin');
        $meute = $this->createSection('LOU01', $this->createBranch('LOU', 'Louveteaux', 1), 'Meute');
        $memberYearId = $this->createMemberInSection($meute, 'Élie', 'chief');

        $response = $this->controller->saveSectionTotem($this->sectionTotemRequest($memberYearId, $meute, 'Akela'), []);

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testSaveSectionTotemRefusesATooLongTotemAndABadToken(): void
    {
        $branchId = $this->createBranch('LOU', 'Louveteaux', 1);
        $sectionId = $this->createSection('LOU01', $branchId, 'Meute');
        $memberYearId = $this->createMemberInSection($sectionId, 'Élie', 'chief');

        $tooLong = $this->controller->saveSectionTotem($this->sectionTotemRequest($memberYearId, $sectionId, str_repeat('a', 101)), []);
        $this->assertSame(422, $tooLong->getStatusCode());

        $forged = $this->controller->saveSectionTotem($this->createJsonRequest([
            'member_year_id' => $memberYearId, 'section_id' => $sectionId, 'totem' => 'Akela', '_csrf_token' => 'invalid',
        ]), []);
        $this->assertSame(403, $forged->getStatusCode());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM member_section_totems')->fetchColumn());
    }

    public function testTheStaffCardShowsTheSectionTotemAndTheChiefCanEditIt(): void
    {
        $branchId = $this->createBranch('LOU', 'Louveteaux', 1);
        $sectionId = $this->createSection('LOU01', $branchId, 'Meute');
        $this->createMemberInSection($sectionId, 'Alice', 'chief', 'chief@test.be');
        $memberYearId = $this->createMemberInSection($sectionId, 'Élie', 'chief');
        (new \Core\Member\Repository\MemberSectionTotemRepository($this->pdo, $this->encryption))->set($memberYearId, $sectionId, 'Akela');

        $body = $this->controller->index(new Request('GET', '/chefs/staffs', ['section' => (string) $sectionId], [], [], []), [])->getBody();

        $this->assertStringContainsString('Élie (Akela)', $body);
        $this->assertMatchesRegularExpression('/class="[^"]*section-totem-input[^"]*"[^>]*value="Akela"/s', $body);
    }

    /**
     * Issue #1124: a totem is written in the authorization year only, so a
     * previewed year's staff shows its totems with no input to edit them —
     * an input there could only ever be refused.
     */
    public function testAPreviewedYearShowsTheSectionTotemWithoutAnInput(): void
    {
        $branchId = $this->createBranch('LOU', 'Louveteaux', 1);
        $sectionId = $this->createSection('LOU01', $branchId, 'Meute');
        $memberYearId = $this->createMemberInSection($sectionId, 'Élie', 'chief');
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date) VALUES ('2010-2011', '2010-09-01', '2011-08-31')");
        $pastYear = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("UPDATE member_years SET scout_year_id = {$pastYear} WHERE id = {$memberYearId}");
        (new \Core\Member\Repository\MemberSectionTotemRepository($this->pdo, $this->encryption))->set($memberYearId, $sectionId, 'Akela');

        \Core\ScoutYear\ScoutYearSession::setPreview($pastYear);
        try {
            $body = $this->controller->index(new Request('GET', '/chefs/staffs', ['section' => (string) $sectionId], [], [], []), [])->getBody();
        } finally {
            \Core\ScoutYear\ScoutYearSession::clear();
        }

        $this->assertStringContainsString('Élie (Akela)', $body);
        $this->assertStringNotContainsString('section-totem-input', $body);
    }

    public function testAnIntendantSeesTheSectionTotemButCannotEditIt(): void
    {
        AuthSession::login(2, 'intendant@test.be', 'intendant');
        $branchId = $this->createBranch('LOU', 'Louveteaux', 1);
        $sectionId = $this->createSection('LOU01', $branchId, 'Meute');
        $memberYearId = $this->createMemberInSection($sectionId, 'Élie', 'chief');
        $this->createMemberInSection($sectionId, 'Intendant', 'intendant', 'intendant@test.be');
        (new \Core\Member\Repository\MemberSectionTotemRepository($this->pdo, $this->encryption))->set($memberYearId, $sectionId, 'Akela');

        $body = $this->controller->index(new Request('GET', '/chefs/staffs', ['section' => (string) $sectionId], [], [], []), [])->getBody();

        $this->assertStringContainsString('Élie (Akela)', $body);
        $this->assertStringNotContainsString('section-totem-input', $body);
    }

    private function sectionTotemRequest(int $memberYearId, int $sectionId, string $totem): Request
    {
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        return $this->createJsonRequest([
            'member_year_id' => $memberYearId,
            'section_id' => $sectionId,
            'totem' => $totem,
            '_csrf_token' => $token,
        ]);
    }

    // --- The section's own text (#725) ---

    public function testTheSectionTextSitsBetweenThePhotoAndTheStaffAndIsTheSameEveryYear(): void
    {
        $branchId = $this->createBranch('LOU', 'Louveteaux', 1);
        $sectionId = $this->createSection('LOU01', $branchId, 'Meute');
        $this->createMemberInSection($sectionId, 'Alice', 'chief', 'chief@test.be');
        $this->editableContent->set('staff_text_' . $sectionId, '<p>Notre staff se présente.</p>', 'rich_text', 1);
        $this->pdo->exec("INSERT INTO files (relative_path, original_name, mime_type, size_bytes) VALUES ('core/section_photos/x.jpg', 'x.jpg', 'image/jpeg', 100)");
        $fileId = (int) $this->pdo->lastInsertId();
        (new \Core\Photo\SectionPhotoRepository($this->pdo))->upsert($sectionId, $this->scoutYearId, $fileId, null);

        $body = $this->staffsPage($sectionId);

        $text = strpos($body, 'Notre staff se présente.');
        $photo = strpos($body, 'src="/files/' . $fileId . '/md"');
        $this->assertNotFalse($text);
        $this->assertNotFalse($photo);
        $this->assertLessThan($text, $photo, 'the photo comes first');
        $this->assertLessThan(strpos($body, 'Alice'), $text, 'the text comes before the staff list');
        $this->assertStringContainsString('data-save-url="/chefs/staffs/text"', $body);
        $this->assertStringContainsString('rich-text-field.js', $body);
    }

    public function testAReaderWithoutTextSeesNoEmptyBlock(): void
    {
        AuthSession::login(2, 'intendant@test.be', 'intendant');
        $branchId = $this->createBranch('LOU', 'Louveteaux', 1);
        $sectionId = $this->createSection('LOU01', $branchId, 'Meute');
        $this->createMemberInSection($sectionId, 'Intendant', 'intendant', 'intendant@test.be');

        $body = $this->staffsPage($sectionId);

        $this->assertStringNotContainsString('section-text', $body);
        $this->assertStringNotContainsString('rich-text-field-edit-btn', $body);
    }

    public function testAReaderSeesAWrittenTextButNoEditButton(): void
    {
        AuthSession::login(2, 'intendant@test.be', 'intendant');
        $branchId = $this->createBranch('LOU', 'Louveteaux', 1);
        $sectionId = $this->createSection('LOU01', $branchId, 'Meute');
        $this->createMemberInSection($sectionId, 'Intendant', 'intendant', 'intendant@test.be');
        $this->editableContent->set('staff_text_' . $sectionId, '<p>Bienvenue.</p>', 'rich_text', 1);

        $body = $this->staffsPage($sectionId);

        $this->assertStringContainsString('Bienvenue.', $body);
        $this->assertStringNotContainsString('rich-text-field-edit-btn', $body);
    }

    public function testAnAnimateurWithoutTextIsInvitedToWrite(): void
    {
        $branchId = $this->createBranch('LOU', 'Louveteaux', 1);
        $sectionId = $this->createSection('LOU01', $branchId, 'Meute');
        $this->createMemberInSection($sectionId, 'Alice', 'chief', 'chief@test.be');

        $body = $this->staffsPage($sectionId);

        $this->assertStringContainsString('section-text-empty', $body);
        $this->assertStringContainsString('rich-text-field-edit-btn', $body);
    }

    /** No edit mode is involved: the session has none, and the save works. */
    public function testAnAnimateurSavesTheTextOfTheirOwnSectionOutsideEditMode(): void
    {
        $branchId = $this->createBranch('LOU', 'Louveteaux', 1);
        $sectionId = $this->createSection('LOU01', $branchId, 'Meute');
        $this->createMemberInSection($sectionId, 'Alice', 'chief', 'chief@test.be');
        unset($_SESSION['config_mode']);

        $response = $this->controller->saveSectionText($this->sectionTextRequest('staff_text_' . $sectionId, '<p>Coucou<script>x</script></p>'), []);

        $this->assertSame(200, $response->getStatusCode(), $response->getBody());
        $stored = (string) $this->editableContent->get('staff_text_' . $sectionId);
        $this->assertStringContainsString('Coucou', $stored);
        $this->assertStringNotContainsString('<script', $stored);
        $this->assertSame($stored, json_decode($response->getBody(), true)['value']);
    }

    public function testAnAnimateurCannotWriteAnotherSectionsText(): void
    {
        $branchId = $this->createBranch('LOU', 'Louveteaux', 1);
        $own = $this->createSection('LOU01', $branchId, 'Meute');
        $other = $this->createSection('LOU02', $branchId, 'Autre meute');
        $this->createMemberInSection($own, 'Alice', 'chief', 'chief@test.be');

        $response = $this->controller->saveSectionText($this->sectionTextRequest('staff_text_' . $other, '<p>Intrus</p>'), []);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertNull($this->editableContent->get('staff_text_' . $other));
        $this->assertStringNotContainsString(
            'rich-text-field-edit-btn',
            $this->staffsPage($other),
            'nor is the button offered there'
        );
    }

    public function testAChefDUniteWritesEverySectionsText(): void
    {
        AuthSession::login(3, 'admin@test.be', 'admin');
        $branchId = $this->createBranch('LOU', 'Louveteaux', 1);
        $sectionId = $this->createSection('LOU01', $branchId, 'Meute');

        $response = $this->controller->saveSectionText($this->sectionTextRequest('staff_text_' . $sectionId, '<p>Du Staff d’U</p>'), []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Du Staff d’U', (string) $this->editableContent->get('staff_text_' . $sectionId));
    }

    public function testTheEndpointWritesNoOtherKeyAndChecksTheToken(): void
    {
        AuthSession::login(3, 'admin@test.be', 'admin');
        $branchId = $this->createBranch('LOU', 'Louveteaux', 1);
        $sectionId = $this->createSection('LOU01', $branchId, 'Meute');

        foreach (['home_intro', 'staff_text_0', 'staff_text_' . $sectionId . '_x', 'staff_text_999'] as $key) {
            $status = $this->controller->saveSectionText($this->sectionTextRequest($key, '<p>x</p>'), [])->getStatusCode();
            $this->assertContains($status, [400, 403], $key);
            $this->assertNull($this->editableContent->get($key), $key);
        }

        $forged = $this->controller->saveSectionText($this->createJsonRequest([
            'key' => 'staff_text_' . $sectionId, 'value' => '<p>x</p>', 'type' => 'rich_text', '_csrf_token' => 'invalid',
        ]), []);
        $this->assertSame(403, $forged->getStatusCode());
        $this->assertNull($this->editableContent->get('staff_text_' . $sectionId));
    }

    private function staffsPage(int $sectionId): string
    {
        return $this->controller->index(new Request('GET', '/chefs/staffs', ['section' => (string) $sectionId], [], [], []), [])->getBody();
    }

    private function sectionTextRequest(string $key, string $value): Request
    {
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        return $this->createJsonRequest(['key' => $key, 'value' => $value, 'type' => 'rich_text', '_csrf_token' => $token]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function createJsonRequest(array $data): Request
    {
        $request = new RequestWithInput('POST', '/chefs/staffs/update-section', [], [], [], [], json_encode($data));

        return $request;
    }
}
