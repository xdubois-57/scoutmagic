<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\DataMigration\Controller;

use Core\Config\AppConfig;
use Core\Config\ScoutYearService;
use Core\File\ChunkedUploadStore;
use Core\Http\FlashMessage;
use Core\Http\FrontController;
use Core\Http\Request;
use Core\Http\Response;
use Core\Http\Router;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Module\ModuleManifest;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\EncryptionService;
use Modules\DataMigration\Controller\DataMigrationController;
use Modules\DataMigration\Importer\FormSourceImporter;
use Modules\DataMigration\Importer\ImporterRegistry;
use Modules\DataMigration\Manifest\ManifestReader;
use Modules\DataMigration\Repository\ItemMappingRepository;
use Modules\DataMigration\Repository\RunRepository;
use Modules\DataMigration\Service\ImportEngine;
use Modules\DataMigration\Service\MissingScoutYears;
use Modules\DataMigration\Service\RunService;
use Modules\DataMigration\Service\UploadStorage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Modules\DataMigration\Support\TestArchive;
use Tests\Modules\DataMigration\Support\TestFormImporter;
use Tests\Modules\DataMigration\Support\TestImporter;
use Tests\TestTwig;
use Tests\UsesProductionEngine;

/**
 * Every route of the module through the real Router, RBAC guard and
 * FrontController, and the real templates — the routes read from the
 * module's own manifest, so a route added there is exercised here.
 *
 * Three things are held: the RBAC boundary of each route (`superadmin`
 * in, an `admin` — a chef d'unité — refused: the page lives in
 * Configuration), an import whose module is off answering 404 at its
 * address AND at its AJAX endpoints, and the shared page drawing each of
 * the six steps as a run goes through them.
 */
#[Group('database')]
final class DataMigrationControllerTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;
    private string $storage;
    /** @var array<string, bool> */
    private array $enabledModules = ['gallery' => false];

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        // The superadmin every test logs in as: runs record their author.
        $this->pdo->prepare('INSERT INTO user_accounts (id, email_encrypted, email_blind_index) VALUES (1, ?, ?)')
            ->execute(['x', str_repeat('a', 64)]);
        $this->storage = sys_get_temp_dir() . '/dm_ctrl_' . bin2hex(random_bytes(6));
        mkdir($this->storage, 0700, true);

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $_SESSION = [];
        $_FILES = [];
    }

    protected function tearDown(): void
    {
        AuthSession::logout();
        $_SESSION = [];
        $_FILES = [];
        foreach (array_reverse(self::tree($this->storage)) as $entry) {
            is_dir($entry) ? @rmdir($entry) : @unlink($entry);
        }
        @rmdir($this->storage);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function routes(): array
    {
        $routes = [];
        $manifest = ModuleManifest::fromFile(dirname(__DIR__, 4) . '/modules/data_migration/module.json');
        foreach ($manifest->routes as $route) {
            $path = str_replace('{importer}', 'essai', $route['path']);
            $routes[$route['method'] . ' ' . $path] = [$route['method'], $path];
        }

        return $routes;
    }

    #[DataProvider('routes')]
    public function testAChefDUniteIsRefusedOnEveryRoute(string $method, string $path): void
    {
        AuthSession::login(2, 'chef@test.be', 'admin');

        $response = $this->handle($method, $path, ['_csrf_token' => CsrfGuard::generateToken()]);

        $this->assertSame(403, $response->getStatusCode(), $method . ' ' . $path);
    }

    #[DataProvider('routes')]
    public function testAnAnonymousVisitorIsSentToTheLoginPage(string $method, string $path): void
    {
        $response = $this->handle($method, $path);

        $this->assertSame(302, $response->getStatusCode(), $method . ' ' . $path);
        $this->assertStringStartsWith('/login', (string) $response->getHeaders()['Location']);
    }

    #[DataProvider('routes')]
    public function testASuperadminIsLetThroughEveryRoute(string $method, string $path): void
    {
        AuthSession::login(1, 'superadmin@test.be', 'superadmin');

        $response = $this->handle($method, $path, ['_csrf_token' => CsrfGuard::generateToken()]);

        $this->assertNotSame(403, $response->getStatusCode(), $method . ' ' . $path);
        $this->assertStringStartsNotWith('/login', (string) ($response->getHeaders()['Location'] ?? ''), $method . ' ' . $path);
        if ($method === 'GET') {
            $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        }
    }

    public function testTheHomePageListsOnlyTheImportsWhoseModuleIsActive(): void
    {
        AuthSession::login(1, 'superadmin@test.be', 'superadmin');

        $body = (string) $this->handle('GET', '/config/migration-donnees')->getBody();

        $this->assertStringContainsString('Imports disponibles', $body);
        $this->assertStringContainsString('Éléments d&#039;essai', $body);
        $this->assertStringContainsString('Jamais lancé', $body);
        $this->assertStringNotContainsString('/config/migration-donnees/galeries', $body);

        $this->enabledModules['gallery'] = true;
        $body = (string) $this->handle('GET', '/config/migration-donnees')->getBody();
        $this->assertStringContainsString('/config/migration-donnees/galeries', $body);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function inactiveModuleRoutes(): array
    {
        return [
            'the page' => ['GET', '/config/migration-donnees/galeries'],
            'the deposit (AJAX)' => ['POST', '/config/migration-donnees/galeries/depot'],
            'a slice (AJAX)' => ['POST', '/config/migration-donnees/galeries/avancer'],
            'the confirmation' => ['POST', '/config/migration-donnees/galeries/confirmer'],
            'an import that does not exist' => ['GET', '/config/migration-donnees/inconnu'],
        ];
    }

    #[DataProvider('inactiveModuleRoutes')]
    public function testAnImportWhoseModuleIsOffIsNotFoundByItsAddressNorByAjax(string $method, string $path): void
    {
        AuthSession::login(1, 'superadmin@test.be', 'superadmin');

        $response = $this->handle($method, $path, ['_csrf_token' => CsrfGuard::generateToken()]);

        $this->assertSame(404, $response->getStatusCode(), $method . ' ' . $path);
    }

    public function testASliceWithoutAValidTokenIsRefused(): void
    {
        AuthSession::login(1, 'superadmin@test.be', 'superadmin');

        $response = $this->handle('POST', '/config/migration-donnees/essai/avancer', ['_csrf_token' => 'faux']);

        $this->assertSame(403, $response->getStatusCode());
    }

    /**
     * A fragment that does not start where the stored file ends — a resume
     * from the wrong place — is refused with the store's own sentence, and
     * the answer says how much was really received so the page resumes
     * from there.
     */
    public function testAFragmentOutOfSequenceIsRefusedWithWhatWasReallyReceived(): void
    {
        AuthSession::login(1, 'superadmin@test.be', 'superadmin');
        $chunk = sys_get_temp_dir() . '/dm_ctrl_chunk_' . bin2hex(random_bytes(6));
        file_put_contents($chunk, str_repeat('z', 64));
        $_FILES['file'] = [
            'name' => 'chunk',
            'type' => 'application/octet-stream',
            'tmp_name' => $chunk,
            'error' => UPLOAD_ERR_OK,
            'size' => 64,
        ];

        try {
            $response = $this->handle('POST', '/config/migration-donnees/essai/depot', [
                '_csrf_token' => CsrfGuard::generateToken(),
                'upload_id' => bin2hex(random_bytes(16)),
                'chunk_offset' => '128',
                'last' => '0',
                'file_name' => 'export.zip',
            ]);
        } finally {
            $_FILES = [];
            @unlink($chunk);
        }

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame(
            ['success' => false, 'error' => 'Fragment hors séquence (reçu : 0 octets).', 'received' => 0],
            json_decode((string) $response->getBody(), true)
        );
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM data_migration_runs')->fetchColumn());
    }

    /**
     * The page asks how much of an upload already arrived before resuming
     * it. An id the store would never have issued is not an error to show:
     * nothing arrived under it.
     */
    public function testAProbeUnderAMalformedUploadIdHasReceivedNothing(): void
    {
        AuthSession::login(1, 'superadmin@test.be', 'superadmin');

        $response = $this->handle('POST', '/config/migration-donnees/essai/depot', [
            '_csrf_token' => CsrfGuard::generateToken(),
            'upload_id' => '../../etc',
            'probe' => '1',
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['success' => true, 'received' => 0], json_decode((string) $response->getBody(), true));
    }

    /**
     * The six steps of the shared page, driven the way the browser does:
     * a deposit, slices, the confirmation with a year ticked, slices, the
     * report.
     */
    public function testTheSharedPageWalksThroughTheSixSteps(): void
    {
        AuthSession::login(1, 'superadmin@test.be', 'superadmin');
        $page = '/config/migration-donnees/essai';

        $body = $this->page($page);
        $this->assertStringContainsString('id="data-migration-drop-zone"', $body);
        $this->assertStringContainsString("Rien n'est écrit tant que vous n'avez pas confirmé", $body);

        $start = (int) substr(ScoutYearService::labelForDate(new \DateTimeImmutable()), 0, 4);
        $pastYear = sprintf('%d-%d', $start - 9, $start - 8);
        $this->deposit($page, TestArchive::items([
            ['id' => '1', 'name' => 'Un'],
            ['id' => '2', 'name' => 'Deux', 'year' => $pastYear],
            ['id' => '3', 'name' => ''],
        ]));

        $this->assertStringContainsString('Analyse du fichier', $this->page($page));

        $last = $this->slicesUntil($page, 'analysed');
        $this->assertSame('analysed', $last['state']);

        $body = $this->page($page);
        $run = $this->latestRunId();
        $this->assertStringContainsString('name="run_id" value="' . $run . '"', $body);
        $this->assertStringContainsString('export.zip est valable.', $body);
        $this->assertStringContainsString('Années scoutes manquantes', $body);
        $this->assertStringContainsString('value="' . $pastYear . '"', $body);
        $this->assertStringContainsString('Importer 2 éléments', $body);
        $this->assertStringContainsString('2 éléments portent un nom.', $body);
        $this->assertStringContainsString('Sans nom', $body);

        $response = $this->handle('POST', $page . '/confirmer', [
            '_csrf_token' => CsrfGuard::generateToken(),
            'run_id' => (string) $run,
            'years' => [$pastYear],
        ]);
        $this->assertSame(302, $response->getStatusCode());
        $this->assertStringContainsString('Import en cours', $this->page($page));

        $this->handle('POST', $page . '/avancer', ['_csrf_token' => CsrfGuard::generateToken()]);
        $this->act($page . '/pause', $run);
        $this->assertStringContainsString("Reprendre l'import", $this->page($page));
        $this->assertStringContainsString(
            'Interrompu à',
            (string) $this->handle('GET', '/config/migration-donnees')->getBody()
        );

        $this->act($page . '/reprendre', $run);
        $this->slicesUntil($page, 'done');

        $body = $this->page($page);
        $this->assertStringContainsString('Import terminé le', $body);
        $this->assertStringContainsString('Ignorés : données manquantes ou non reconnues', $body);
        // The import's report notes, from the tags of the items it wrote (#1259).
        $this->assertStringContainsString('2 éléments importés portaient un nom.', $body);
        $this->assertStringContainsString('Relancer le même fichier', $body);
        $this->assertSame(2, (int) $this->pdo->query('SELECT COUNT(*) FROM data_migration_items')->fetchColumn());
        $this->assertNotNull((new ScoutYearService($this->pdo))->findByLabel($pastYear));
    }

    /**
     * Issue #2078: another tab, or another superadmin, deposits a second
     * file while the first preview is still on screen. « Importer » clicked
     * there must not confirm the file nobody read.
     */
    public function testAConfirmationSentFromAnOlderPreviewConfirmsNothing(): void
    {
        AuthSession::login(1, 'superadmin@test.be', 'superadmin');
        $page = '/config/migration-donnees/essai';

        $this->deposit($page, TestArchive::items([['id' => '1', 'name' => 'Un']]));
        $this->slicesUntil($page, 'analysed');
        $seen = $this->latestRunId();

        $this->deposit($page, TestArchive::items([['id' => '2', 'name' => 'Deux']]));
        $this->slicesUntil($page, 'analysed');
        $this->assertNotSame($seen, $this->latestRunId());

        $this->assertSame(302, $this->act($page . '/confirmer', $seen)->getStatusCode());

        $this->assertSame('analysed', $this->stateOf($this->latestRunId()));
        $flash = FlashMessage::get();
        $this->assertSame('warning', $flash['type'] ?? null);
        $this->assertStringContainsString("Rien n'a été fait", (string) ($flash['message'] ?? ''));

        // From the page of the file now on screen, it goes through.
        $this->act($page . '/confirmer', $this->latestRunId());
        $this->assertSame('confirmed', $this->stateOf($this->latestRunId()));
    }

    /**
     * @return array<string, array{string, string}> route and the state it would have acted on
     */
    public static function actionsOfARun(): array
    {
        return [
            'confirm' => ['confirmer', 'analysed'],
            'pause' => ['pause', 'confirmed'],
            'resume' => ['reprendre', 'interrupted'],
            'abandon' => ['abandonner', 'analysed'],
            'restart' => ['relancer', 'done'],
        ];
    }

    #[DataProvider('actionsOfARun')]
    public function testEveryActionRefusesARunThatIsNotTheCurrentOne(string $route, string $state): void
    {
        AuthSession::login(1, 'superadmin@test.be', 'superadmin');
        $page = '/config/migration-donnees/essai';

        $this->deposit($page, TestArchive::items([['id' => '1', 'name' => 'Un']]));
        $this->slicesUntil($page, 'analysed');
        $run = $this->latestRunId();
        if ($state !== 'analysed') {
            $this->act($page . '/confirmer', $run);
        }
        if ($state === 'interrupted') {
            $this->act($page . '/pause', $run);
        }
        if ($state === 'done') {
            $this->slicesUntil($page, 'done');
        }
        $this->assertSame($state, $this->stateOf($run));
        FlashMessage::get();

        // Another run's id, and no id at all.
        foreach ([['run_id' => (string) ($run + 1000)], []] as $sent) {
            $this->handle('POST', $page . '/' . $route, ['_csrf_token' => CsrfGuard::generateToken()] + $sent);

            $this->assertSame($run, $this->latestRunId(), 'A run was created.');
            $this->assertSame($state, $this->stateOf($run));
            $this->assertSame('warning', FlashMessage::get()['type'] ?? null);
        }
    }

    public function testARejectedArchiveSaysWhyOnTheSourceStep(): void
    {
        AuthSession::login(1, 'superadmin@test.be', 'superadmin');
        $page = '/config/migration-donnees/essai';

        $this->deposit($page, TestArchive::build(['items.jsonl' => "{}\n"], ['format_version' => '3.0.0']));

        $body = $this->page($page);
        $this->assertStringContainsString("Ce fichier a été refusé. Rien n'a été importé.", $body);
        $this->assertStringContainsString('version 3.0.0', $body);
        $this->assertStringContainsString('id="data-migration-drop-zone"', $body);
    }

    /**
     * An import whose source is a form (lot B's shape) gets its own step 1
     * and then the shared steps, without the shared page knowing anything
     * about it.
     */
    public function testAFormSourceImportUsesItsOwnFirstStepAndTheSharedOthers(): void
    {
        AuthSession::login(1, 'superadmin@test.be', 'superadmin');
        $page = '/config/migration-donnees/formulaire';

        $body = $this->page($page);
        $this->assertStringContainsString('name="adresse"', $body);
        $this->assertStringNotContainsString('id="data-migration-drop-zone"', $body);

        $refused = $this->handle('POST', $page . '/source', [
            '_csrf_token' => CsrfGuard::generateToken(),
            'adresse' => 'http://exemple.test/agenda.ics',
        ]);
        $this->assertSame(302, $refused->getStatusCode());

        $this->handle('POST', $page . '/source', [
            '_csrf_token' => CsrfGuard::generateToken(),
            'adresse' => 'https://exemple.test/agenda.ics',
            'nombre' => '3',
        ]);
        $this->slicesUntil($page, 'analysed');
        $this->assertStringContainsString('Importer 3 événements', $this->page($page));
    }

    /**
     * A form source may carry a file (the finance export, issue #2074): the
     * shared form is multipart, and the file reaches the import's
     * acceptSource() under FormSourceImporter::FILE_FIELD.
     */
    public function testAFileSentWithASourceFormReachesTheImport(): void
    {
        AuthSession::login(1, 'superadmin@test.be', 'superadmin');
        $page = '/config/migration-donnees/formulaire';
        $this->assertStringContainsString('enctype="multipart/form-data"', $this->page($page));

        $upload = sys_get_temp_dir() . '/dm_ctrl_form_' . bin2hex(random_bytes(6));
        file_put_contents($upload, "a\nb\nc\nd\n");
        $_FILES[FormSourceImporter::FILE_FIELD] = [
            'name' => 'liste.txt',
            'type' => 'text/plain',
            'tmp_name' => $upload,
            'error' => UPLOAD_ERR_OK,
            'size' => (int) filesize($upload),
        ];
        try {
            $this->handle('POST', $page . '/source', [
                '_csrf_token' => CsrfGuard::generateToken(),
                'adresse' => 'https://exemple.test/agenda.ics',
                'nombre' => '1',
            ]);
        } finally {
            $_FILES = [];
            @unlink($upload);
        }
        $this->slicesUntil($page, 'analysed');
        $this->assertStringContainsString('Importer 4 événements', $this->page($page));
    }

    /**
     * The file field is the upload's alone: an ordinary form field posted
     * under its name — a path the caller chose — never reaches the import.
     */
    public function testAFormFieldNamedLikeTheUploadNeverReachesTheImport(): void
    {
        AuthSession::login(1, 'superadmin@test.be', 'superadmin');
        $page = '/config/migration-donnees/formulaire';
        $elsewhere = sys_get_temp_dir() . '/dm_ctrl_elsewhere_' . bin2hex(random_bytes(6));
        file_put_contents($elsewhere, "a\nb\nc\nd\ne\nf\n");

        try {
            $this->handle('POST', $page . '/source', [
                '_csrf_token' => CsrfGuard::generateToken(),
                'adresse' => 'https://exemple.test/agenda.ics',
                'nombre' => '2',
                FormSourceImporter::FILE_FIELD => ['tmp_name' => $elsewhere, 'error' => '0', 'name' => 'x.xlsx'],
            ]);
        } finally {
            @unlink($elsewhere);
        }
        $this->slicesUntil($page, 'analysed');
        $this->assertStringContainsString('Importer 2 événements', $this->page($page), 'the posted path was not read');
    }

    // --- harness --------------------------------------------------------

    private function page(string $path): string
    {
        $response = $this->handle('GET', $path);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return (string) preg_replace('/\s+/', ' ', (string) $response->getBody());
    }

    private function deposit(string $page, string $zip): void
    {
        $chunk = sys_get_temp_dir() . '/dm_ctrl_chunk_' . bin2hex(random_bytes(6));
        rename($zip, $chunk);
        $_FILES['file'] = [
            'name' => 'chunk',
            'type' => 'application/octet-stream',
            'tmp_name' => $chunk,
            'error' => UPLOAD_ERR_OK,
            'size' => (int) filesize($chunk),
        ];

        try {
            $response = $this->handle('POST', $page . '/depot', [
                '_csrf_token' => CsrfGuard::generateToken(),
                'upload_id' => bin2hex(random_bytes(16)),
                'chunk_offset' => '0',
                'last' => '1',
                'file_name' => 'export.zip',
            ]);
            $data = json_decode((string) $response->getBody(), true);
            $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
            $this->assertTrue($data['complete']);
        } finally {
            $_FILES = [];
            @unlink($chunk);
        }
    }

    /**
     * @return array<string, mixed> the last answer
     */
    private function slicesUntil(string $page, string $state): array
    {
        $data = [];
        for ($i = 0; $i < 100; $i++) {
            $response = $this->handle('POST', $page . '/avancer', ['_csrf_token' => CsrfGuard::generateToken()]);
            $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
            $data = json_decode((string) $response->getBody(), true);
            if ($data['state'] === $state) {
                return $data;
            }
        }
        $this->fail('The run never reached ' . $state . ': ' . json_encode($data));
    }

    private function act(string $path, int $runId): Response
    {
        return $this->handle('POST', $path, [
            '_csrf_token' => CsrfGuard::generateToken(),
            'run_id' => (string) $runId,
        ]);
    }

    private function latestRunId(): int
    {
        return (int) $this->pdo->query('SELECT MAX(id) FROM data_migration_runs')->fetchColumn();
    }

    private function stateOf(int $runId): string
    {
        $stmt = $this->pdo->prepare('SELECT state FROM data_migration_runs WHERE id = ?');
        $stmt->execute([$runId]);

        return (string) $stmt->fetchColumn();
    }

    /**
     * @param array<string, mixed> $body
     */
    private function handle(string $method, string $path, array $body = []): Response
    {
        return $this->frontController()->handle(new Request($method, $path, [], $body, [], []));
    }

    private function frontController(): FrontController
    {
        $router = new Router();
        $manifest = ModuleManifest::fromFile(dirname(__DIR__, 4) . '/modules/data_migration/module.json');
        foreach ($manifest->routes as $route) {
            $router->addRoute($route['method'], $route['path'], $route['controller'], $route['action'], $route['role_min']);
        }

        $configFile = sys_get_temp_dir() . '/dm_config_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($configFile, "<?php\nreturn ['site_name' => 'Test', 'debug' => false];");
        $twig = TestTwig::withTemplates(
            [TestFormImporter::TEMPLATE => '<label for="adresse">Adresse</label>'
                . '<input id="adresse" name="adresse" value="{{ default_address }}">'
                . '<button type="submit" class="btn btn-primary">Lire la source</button>'],
            ['data_migration']
        );
        foreach ([
            'site_name' => 'Test', 'is_authenticated' => true, 'current_user_email' => 'superadmin@test.be',
            'current_user_role' => 'superadmin', 'config_mode' => false, 'cookie_consent_given' => true,
            'menus' => null, 'current_path' => '/', 'csp_nonce' => 'test-nonce',
        ] as $name => $value) {
            $twig->addGlobal($name, $value);
        }
        $frontController = new FrontController($router, $twig, new AppConfig($configFile));

        $registry = new ImporterRegistry(fn (string $module): bool => $this->enabledModules[$module] ?? false);
        $registry->add(new TestImporter($this->pdo, 'essai'));
        $registry->add(new TestImporter($this->pdo, 'galeries', 'gallery'));
        $registry->add(new TestFormImporter());

        $encryption = new EncryptionService(str_repeat('k', 32), str_repeat('b', 32));
        $journal = new JournalService(new JournalRepository($this->pdo));
        $runs = new RunRepository($this->pdo, $encryption);
        $uploads = new UploadStorage($this->storage);
        $years = new MissingScoutYears(new ScoutYearService($this->pdo));

        $frontController->registerController(
            DataMigrationController::class,
            new DataMigrationController(
                $twig,
                $registry,
                new RunService(
                    $runs,
                    new ImportEngine(
                        $this->pdo,
                        $runs,
                        new ItemMappingRepository($this->pdo),
                        $years,
                        $uploads,
                        new ManifestReader(),
                        $journal,
                        0.0
                    ),
                    $years,
                    $uploads,
                    new ChunkedUploadStore($this->storage),
                    $journal
                ),
                ['gallery' => 'Photos']
            )
        );

        return $frontController;
    }

    /**
     * @return list<string>
     */
    private static function tree(string $directory): array
    {
        if (!is_dir($directory)) {
            return [];
        }
        $entries = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $entry) {
            $entries[] = $entry->getPathname();
        }

        return $entries;
    }
}
