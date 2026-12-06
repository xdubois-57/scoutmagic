<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy\Register;

use Core\Config\AppConfig;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Http\Controller\PrivacyRegisterController;
use Core\Http\FlashMessage;
use Core\Http\FrontController;
use Core\Http\Request;
use Core\Http\Router;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Module\ModuleManager;
use Core\Pdf\DocumentPdfService;
use Core\Privacy\ModulePrivacySource;
use Core\Privacy\Register\PrivacyRegisterService;
use Core\Privacy\Register\RegisterComplementRepository;
use Core\Privacy\Register\UnitProcessingRepository;
use Core\Scheduler\TaskContext;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use Core\View\RgpdContentService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Core\Http\Controller\PrivacyRegisterControllerRbacTest;
use Tests\TestTwig;
use Tests\UsesProductionEngine;

/**
 * Configuration › RGPD › Registre (chantier RGPD, IT-08) through its
 * controller, on the engine production runs: the page shows what the site
 * declares and what the unit wrote, a save is journaled by the KEYS of the
 * fields it changed and never by their text, a form without its token
 * writes nothing, and both exports are private downloads.
 */
#[Group('database')]
final class PrivacyRegisterControllerOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    /** A text that names somebody: it must never reach the journal. */
    private const NAMING_TEXT = 'Classeur tenu par Jeanne Dupont';

    private \PDO $pdo;

    private PrivacyRegisterController $controller;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }
        $_SESSION = [];
        $_POST = [];
        AuthSession::login(1, 'superadmin@test.be', 'superadmin');

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $settings = new SettingService(new SettingRepository($this->pdo));
        $journal = new JournalService(new JournalRepository($this->pdo));
        $context = new TaskContext(
            Connection::withPdo($this->pdo),
            $encryption,
            $this->createStub(MailService::class),
            $journal,
            $settings,
            new UserAccountRepository($this->pdo, $encryption),
            sys_get_temp_dir(),
            privacySource: new class () implements ModulePrivacySource {
                public function modulePrivacyEntries(): array
                {
                    return [];
                }
            }
        );
        $twig = TestTwig::create();
        $twig->addGlobal('is_authenticated', true);
        $twig->addGlobal('current_user_role', 'superadmin');
        $twig->addGlobal('current_path', PrivacyRegisterController::PATH);
        $twig->addGlobal('route_breadcrumb', ['label' => 'Registre des activités de traitement', 'parents' => ['Configuration']]);
        $twig->addGlobal('route_breadcrumb_ancestors', [['label' => 'RGPD', 'url' => '/config/rgpd']]);

        $this->controller = new PrivacyRegisterController(
            $twig,
            new PrivacyRegisterService(
                $context->privacy(),
                new RgpdContentService($this->createStub(ModuleManager::class), $settings, $context->privacy()),
                new RegisterComplementRepository($this->pdo, $encryption),
                new UnitProcessingRepository($this->pdo, $encryption)
            ),
            $journal,
            new DocumentPdfService()
        );
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        $_POST = [];
    }

    public function testThePageShowsTheDeclarationsTheRailAndTheUnitsOwnProcessing(): void
    {
        $this->controller->saveProcessing($this->form('/config/rgpd/registre/traitement', [
            'name' => 'Drive <b>partagé</b>',
            'purpose' => 'Partager les autorisations',
            'legal_basis' => 'legitimate_interest',
        ]), []);

        $response = $this->controller->index(new Request('GET', PrivacyRegisterController::PATH, [], [], [], []), []);
        $body = $response->getBody();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Registre', $body);
        $this->assertMatchesRegularExpression('#href="/config/rgpd/registre"[^>]*aria-current="page"|aria-current="page"[^>]*href="/config/rgpd/registre"#', $body);
        $this->assertStringContainsString('Traitements déclarés par le site', $body);
        $this->assertStringContainsString('id="registre-core-member_records"', $body);
        $this->assertStringContainsString('Drive &lt;b&gt;partagé&lt;/b&gt;', $body, 'A text of the unit is escaped.');
        $this->assertStringNotContainsString('<b>partagé</b>', $body);
        $this->assertStringContainsString('Exporter en Excel', $body);
    }

    public function testASaveIsJournaledByFieldKeysNeverByItsText(): void
    {
        $this->controller->saveComplement($this->form('/config/rgpd/registre/complement', [
            'processing' => 'core/member_records',
            'data_categories' => self::NAMING_TEXT,
        ]), []);
        $this->controller->saveProcessing($this->form('/config/rgpd/registre/traitement', [
            'name' => self::NAMING_TEXT,
            'purpose' => self::NAMING_TEXT,
            'legal_basis' => 'consent',
        ]), []);
        $id = (int) $this->pdo->query('SELECT id FROM privacy_register_processings')->fetchColumn();
        $this->controller->deleteProcessing($this->form('/config/rgpd/registre/traitement/supprimer', ['id' => (string) $id]), []);

        $lines = $this->pdo->query(
            "SELECT event_type, description, context FROM event_log WHERE event_type LIKE 'privacy_register_%' ORDER BY id"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertSame(
            ['privacy_register_complement_saved', 'privacy_register_processing_created', 'privacy_register_processing_deleted'],
            array_column($lines, 'event_type')
        );
        foreach ($lines as $line) {
            $this->assertStringNotContainsString('Jeanne', $line['description'] . $line['context']);
        }
        $this->assertEquals(
            ['module_id' => 'core', 'processing_key' => 'member_records', 'fields' => ['data_categories']],
            json_decode((string) $lines[0]['context'], true)
        );
        $this->assertEquals(
            ['processing_id' => $id, 'fields' => ['name', 'purpose', 'legal_basis']],
            json_decode((string) $lines[1]['context'], true)
        );
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM privacy_register_processings')->fetchColumn());
    }

    public function testARefusedEntryWritesNothingAndSaysWhyWithoutRepeatingIt(): void
    {
        $this->controller->saveProcessing($this->form('/config/rgpd/registre/traitement', [
            'name' => self::NAMING_TEXT,
            'purpose' => '',
            'legal_basis' => 'consent',
        ]), []);

        $flash = FlashMessage::get();
        $this->assertSame('error', $flash['type'] ?? null);
        $this->assertStringContainsString('« Finalité » est obligatoire', (string) ($flash['message'] ?? ''));
        $this->assertStringNotContainsString('Jeanne', (string) ($flash['message'] ?? ''));
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM privacy_register_processings')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type LIKE 'privacy_register_%'")->fetchColumn());
    }

    public function testAFormWithoutAValidTokenWritesNothing(): void
    {
        $fields = ['name' => 'N', 'purpose' => 'P', 'legal_basis' => 'consent'];
        $this->controller->saveProcessing(new Request('POST', '/config/rgpd/registre/traitement', [], $fields, [], []), []);
        $this->controller->saveComplement(
            new Request('POST', '/config/rgpd/registre/complement', [], ['processing' => 'core/security', 'notes' => 'x'], [], []),
            []
        );

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM privacy_register_processings')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM privacy_register_complements')->fetchColumn());
    }

    public function testBothExportsArePrivateDownloadsAndAreJournaled(): void
    {
        $this->controller->saveProcessing($this->form('/config/rgpd/registre/traitement', [
            'name' => 'Fichier papier',
            'purpose' => 'Camp',
            'legal_basis' => 'explicit_consent',
        ]), []);

        $excel = $this->controller->exportExcel(new Request('GET', '/config/rgpd/registre/excel', [], [], [], []), []);
        $pdf = $this->controller->exportPdf(new Request('GET', '/config/rgpd/registre/pdf', [], [], [], []), []);

        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $excel->getHeaders()['Content-Type'] ?? null);
        $this->assertSame('application/pdf', $pdf->getHeaders()['Content-Type'] ?? null);
        $this->assertStringStartsWith('%PDF', $pdf->getBody());
        foreach ([$excel, $pdf] as $response) {
            $this->assertSame('private, no-store', $response->getHeaders()['Cache-Control'] ?? null);
            $this->assertStringStartsWith('attachment; filename="registre-rgpd-', (string) ($response->getHeaders()['Content-Disposition'] ?? ''));
        }
        $formats = array_map(
            static fn (string $context): mixed => json_decode($context, true)['format'] ?? null,
            $this->pdo->query("SELECT context FROM event_log WHERE event_type = 'privacy_register_exported' ORDER BY id")
                ->fetchAll(\PDO::FETCH_COLUMN)
        );
        $this->assertSame(['xlsx', 'pdf'], $formats);
    }

    /**
     * Through the real Router, RbacGuard and FrontController at the role
     * public/index.php registers: a « chef d'unité » is refused, and
     * nothing is written.
     */
    public function testARoutedSaveFromAnAdminIsRefusedAndWritesNothing(): void
    {
        AuthSession::login(2, 'chef-unite@test.be', 'admin');
        $path = '/config/rgpd/registre/traitement';
        $route = PrivacyRegisterControllerRbacTest::registeredRoute('POST', $path);
        $router = new Router();
        $router->addRoute('POST', $path, PrivacyRegisterController::class, $route['action'], $route['role']);
        $configFile = sys_get_temp_dir() . '/test_privacy_register_config_' . uniqid() . '.php';
        file_put_contents($configFile, "<?php\nreturn ['site_name' => 'Test', 'debug' => false];");
        $front = new FrontController($router, TestTwig::create(), new AppConfig($configFile));
        $front->registerController(PrivacyRegisterController::class, $this->controller);
        @unlink($configFile);

        $response = $front->handle($this->form($path, ['name' => 'N', 'purpose' => 'P', 'legal_basis' => 'consent']));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM privacy_register_processings')->fetchColumn());
    }

    /** @param array<string, string> $fields */
    private function form(string $path, array $fields): Request
    {
        $token = CsrfGuard::generateToken();
        $_POST['_csrf_token'] = $token;

        return new Request('POST', $path, [], $fields + ['_csrf_token' => $token], [], []);
    }
}
