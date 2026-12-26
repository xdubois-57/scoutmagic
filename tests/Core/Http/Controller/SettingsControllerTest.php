<?php

declare(strict_types=1);

namespace Tests\Core\Http\Controller;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Http\Controller\SettingsController;
use Core\Http\Request;
use Tests\RequestWithInput;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Notification\NotificationPreferenceRepository;
use Core\Notification\NotificationRepository;
use Core\Notification\NotificationService;
use Core\Notification\PushSubscriptionRepository;
use Core\Photo\UnitLogoProcessor;
use Core\Photo\UnitLogoService;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use Minishlink\WebPush\WebPush;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\TestTwig;

#[\PHPUnit\Framework\Attributes\Group('database')]
class SettingsControllerTest extends TestCase
{
    private \Twig\Environment $twigForModuleNames;

    private SettingsController $controller;
    private SettingService $settingService;
    private JournalService $journalService;
    private UnitLogoService $unitLogoService;
    private NotificationService $notificationService;
    private UserAccountRepository $userAccountRepository;
    private string $logoStoragePath;
    private \PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $settingRepo = new SettingRepository($this->pdo);
        $this->settingService = new SettingService($settingRepo);
        $journalRepo = new JournalRepository($this->pdo);
        $this->journalService = new JournalService($journalRepo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->userAccountRepository = new UserAccountRepository($this->pdo, $encryption);
        $this->notificationService = new NotificationService(
            new NotificationRepository($this->pdo, $encryption),
            new PushSubscriptionRepository($this->pdo, $encryption),
            new NotificationPreferenceRepository($this->pdo),
            $this->createStub(WebPush::class),
            $this->settingService,
            $this->journalService,
            new SchedulerService(new SchedulerRepository($this->pdo)),
            $this->userAccountRepository
        );

        $this->settingService->register('pwa_background_color', '#ffffff', 'color', 'L', 'D');
        $this->settingService->register('pwa_icon_version', '1', 'number', 'L', 'D', null, null, null, false);
        $this->logoStoragePath = sys_get_temp_dir() . '/scoutmagic_settings_ctrl_logo_' . uniqid();
        $defaultIconPath = sys_get_temp_dir() . '/scoutmagic_settings_ctrl_logo_defaults_' . uniqid();
        mkdir($defaultIconPath, 0755, true);
        $this->unitLogoService = new UnitLogoService(
            new UnitLogoProcessor(),
            $this->settingService,
            $this->logoStoragePath,
            $defaultIconPath
        );

        $twig = TestTwig::create([], ['param' => fn(string $k) => (string) ($this->settingService->get($k) ?? '')]);
        $twig->addGlobal('site_name', 'Test');
        $twig->addGlobal('is_authenticated', true);
        $twig->addGlobal('current_user_email', 'admin@test.com');
        $twig->addGlobal('current_user_role', 'admin');
        $twig->addGlobal('config_mode', false);
        $twig->addGlobal('cookie_consent_given', true);
        $twig->addGlobal('menus', null);

        $this->twigForModuleNames = $twig;
        $this->controller = new SettingsController(
            $twig,
            $this->settingService,
            $this->journalService,
            $this->unitLogoService,
            $this->notificationService,
            $this->userAccountRepository
        );
    }

    /**
     * The same controller, told where the modules are.
     */
    /** @param array<string, \Closure(string): ?string> $valueWarnings */
    private function controllerKnowingItsModules(array $valueWarnings = []): SettingsController
    {
        return new SettingsController(
            $this->twigForModuleNames,
            $this->settingService,
            $this->journalService,
            $this->unitLogoService,
            $this->notificationService,
            $this->userAccountRepository,
            new \Core\Module\ModuleManager(
                dirname(__DIR__, 3) . '/fixtures/modules',
                $this->settingService,
                new \Core\Cookie\CookieConsentService([]),
                new \Core\View\MenuBuilder(\Core\Security\Role::fromString('admin')),
                new \Core\Module\ModuleRegistryRepository($this->pdo),
                $this->journalService,
                new \Core\Http\Router()
            ),
            $valueWarnings
        );
    }

    /** The same controller, over another SettingService (another process, in effect). */
    private function controllerFor(SettingService $settingService): SettingsController
    {
        return new SettingsController(
            $this->twigForModuleNames,
            $settingService,
            $this->journalService,
            $this->unitLogoService,
            $this->notificationService,
            $this->userAccountRepository
        );
    }

    protected function tearDown(): void
    {
        if (is_dir($this->logoStoragePath)) {
            foreach (glob($this->logoStoragePath . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($this->logoStoragePath);
        }
    }

    private function solidPngBytes(int $side, int $r, int $g, int $b): string
    {
        $image = imagecreatetruecolor($side, $side);
        $color = imagecolorallocate($image, $r, $g, $b);
        imagefill($image, 0, 0, $color);
        ob_start();
        imagepng($image);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);
        return $bytes;
    }

    public function testIndexRendersPage(): void
    {
        $this->settingService->register('test_key', 'val', 'text', 'Test Key', 'A test setting');
        $this->settingService->clearCache();

        $request = new Request('GET', '/config/settings', [], [], [], []);
        $response = $this->controller->index($request, []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Paramètres', $response->getBody());
        $this->assertStringContainsString('Test Key', $response->getBody());
    }

    /** What a module says about a value in force stands under its setting (#2102). */
    public function testAValueItsModuleQuestionsCarriesTheWarning(): void
    {
        $this->settingService->register('ceiling', '25', 'number', 'Plafond', 'Texte.', 'demo');
        $this->settingService->clearCache();
        $controller = new SettingsController(
            $this->twigForModuleNames,
            $this->settingService,
            $this->journalService,
            $this->unitLogoService,
            $this->notificationService,
            $this->userAccountRepository,
            null,
            ['demo::ceiling' => static fn(string $value): ?string => $value === '25' ? 'Trop pour ce serveur.' : null]
        );
        $request = new Request('GET', '/config/settings', [], [], [], []);

        $this->assertStringContainsString('Trop pour ce serveur.', $controller->index($request, [])->getBody());

        $this->settingService->set('ceiling', '8', 'demo');
        $this->assertStringNotContainsString('Trop pour ce serveur.', $controller->index($request, [])->getBody());
    }

    /**
     * Issue #1660: a list replaced with one that shares no choice with the
     * stored one is offered beside the old choices on the page, and saving
     * one of the new choices through the page applies the list.
     */
    public function testAReplacedSelectListIsOfferedAndSavingANewChoiceAppliesIt(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        $this->settingService->register('mode', 'a', 'select', 'Mode', 'D', null, null, ['a', 'b']);
        $declaring = new SettingService(new SettingRepository($this->pdo));
        $declaring->register('mode', 'c', 'select', 'Mode', 'D', null, null, ['c', 'd']);

        $page = $this->controllerFor($declaring)
            ->index(new Request('GET', '/config/settings', [], [], [], []), [])
            ->getBody();
        $this->assertStringContainsString(
            'data-options=\'[&quot;c&quot;,&quot;d&quot;,&quot;a&quot;,&quot;b&quot;]\'',
            $page
        );

        $request = $this->createJsonRequest(['key' => 'mode', 'value' => 'd', '_csrf_token' => $token]);
        $decoded = json_decode($this->controllerFor($declaring)->update($request, [])->getBody(), true);

        $this->assertTrue($decoded['success']);
        $stored = (new SettingRepository($this->pdo))->findByModuleAndKey(null, 'mode');
        $this->assertSame('d', $stored['setting_value']);
        $this->assertSame(['c', 'd'], json_decode((string) $stored['select_options'], true));
    }

    /**
     * The logo upload block moved to Installation & serveur's "Paramètres
     * généraux" card (SetupControllerTest covers its presence there) — it
     * must no longer appear on this page at all, custom logo or not.
     */
    public function testIndexNoLongerShowsTheLogoUploadBlock(): void
    {
        $request = new Request('GET', '/config/settings', [], [], [], []);
        $response = $this->controller->index($request, []);

        $body = $response->getBody();
        $this->assertStringNotContainsString('Logo de l\'unité', $body);
        $this->assertStringNotContainsString('context=unit_logo', $body);
        $this->assertStringNotContainsString('unit-logo-delete-btn', $body);
    }

    public function testIndexNoLongerShowsTheLogoUploadBlockEvenWithACustomLogo(): void
    {
        $this->unitLogoService->storeUploadedLogo($this->solidPngBytes(400, 1, 2, 3), 'image/png');

        $request = new Request('GET', '/config/settings', [], [], [], []);
        $response = $this->controller->index($request, []);

        $this->assertStringNotContainsString('unit-logo-delete-btn', $response->getBody());
    }

    public function testIndexExcludesAutoUpdateSettingsFromTheGenericRendering(): void
    {
        $this->settingService->register('auto_update_enabled', '0', 'boolean', 'Mises à jour automatiques activées', 'D');
        $this->settingService->register('auto_update_level', 'patch', 'select', 'Niveau', 'D', null, null, ['patch', 'minor', 'major', 'dev']);
        $this->settingService->register('auto_update_day', 'monday', 'select', 'Jour', 'D', null, null, ['monday']);
        $this->settingService->register('auto_update_time', '03:00', 'text', 'Heure', 'D');
        $this->settingService->register('dev_update_branch', 'main', 'text', 'Branche', 'D');
        $this->settingService->register('an_ordinary_setting', 'val', 'text', 'Ordinaire', 'D');
        $this->settingService->clearCache();

        $request = new Request('GET', '/config/settings', [], [], [], []);
        $response = $this->controller->index($request, []);

        $body = $response->getBody();
        $this->assertStringNotContainsString('Mises à jour automatiques activées', $body);
        $this->assertStringContainsString('Ordinaire', $body);
    }

    public function testIndexExcludesStatisticsAndSupportSettingsFromTheGenericRendering(): void
    {
        $this->settingService->register('statistics_enabled', '1', 'boolean', 'Envoi automatique des statistiques d\'utilisation', 'D');
        $this->settingService->register('statistics_destination', 'https://www.scoutmagic.be', 'url', 'Destination des statistiques', 'D');
        $this->settingService->register('statistics_installation_id', '', 'text', 'Identifiant de cette installation', 'D', null, null, null, false);
        $this->settingService->register('support_email', 'support@scoutmagic.be', 'email', 'Adresse du support ScoutMagic', 'D', null, null, null, false);
        $this->settingService->register('installed_at', '', 'text', 'Date d\'installation de ScoutMagic', 'D', null, null, null, false);
        $this->settingService->register('an_ordinary_setting', 'val', 'text', 'Ordinaire', 'D');
        $this->settingService->clearCache();

        $request = new Request('GET', '/config/settings', [], [], [], []);
        $body = $this->controller->index($request, [])->getBody();

        $this->assertStringNotContainsString('Envoi automatique des statistiques', $body);
        $this->assertStringNotContainsString('Destination des statistiques', $body);
        $this->assertStringNotContainsString('Identifiant de cette installation', $body);
        $this->assertStringNotContainsString('Adresse du support ScoutMagic', $body);
        $this->assertStringNotContainsString('Date d\'installation de ScoutMagic', $body);
        $this->assertStringContainsString('Ordinaire', $body);
    }

    /**
     * A setting the application maintains for itself is not on this page.
     *
     * `editable = false` already means an administrator can do nothing
     * with it — `SettingService::set()` refuses to write one. The page
     * rendered it anyway, greyed out with a padlock, label and
     * description intact: a row that looks like a control among the rows
     * that are controls. `finance` alone declares five (#510).
     *
     * The module group matters here, and is why the sibling tests above
     * did not catch this: `EXCLUDED_FROM_GENERIC_PAGE` only ever covered
     * `core`, so a module's own bookkeeping flag went straight through.
     */
    public function testIndexShowsNoSettingTheApplicationMaintainsForItself(): void
    {
        $this->settingService->register('an_ordinary_setting', 'val', 'text', 'Ordinaire', 'D');
        $this->settingService->register(
            'bulk_categorization_running',
            '0',
            'boolean',
            'Catégorisation en masse en cours',
            'Drapeau interne posé pendant un traitement.',
            'finance',
            null,
            null,
            false
        );
        $this->settingService->clearCache();

        $request = new Request('GET', '/config/settings', [], [], [], []);
        $body = $this->controller->index($request, [])->getBody();

        $this->assertStringNotContainsString('Catégorisation en masse en cours', $body);
        $this->assertStringNotContainsString('Drapeau interne posé pendant un traitement.', $body);
        $this->assertStringContainsString('Ordinaire', $body);
    }

    /**
     * A section whose every setting was dropped is not rendered empty.
     *
     * An accordion announcing « 0 » is a promise of something to
     * configure, with nothing behind it — worse than absent, because a
     * reader opens it to find out.
     */
    public function testAGroupLeftWithNothingToShowIsNotRenderedAtAll(): void
    {
        $this->settingService->register('an_ordinary_setting', 'val', 'text', 'Ordinaire', 'D');
        $this->settingService->register(
            'formation_step_migration',
            '1',
            'boolean',
            'Migration des étapes de formation',
            'Marqueur interne.',
            'leadership',
            null,
            null,
            false
        );
        $this->settingService->clearCache();

        $request = new Request('GET', '/config/settings', [], [], [], []);
        $body = $this->controller->index($request, [])->getBody();

        $this->assertStringNotContainsString('settings-group-leadership', $body);
        $this->assertStringContainsString('Ordinaire', $body);
    }

    public function testUpdateWithInvalidCsrf(): void
    {
        $this->settingService->register('editable', 'old', 'text', 'L', 'D');

        $request = $this->createJsonRequest(['key' => 'editable', 'value' => 'new', '_csrf_token' => 'invalid']);
        $response = $this->controller->update($request, []);

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testUpdateWithValidCsrf(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        $this->settingService->register('editable', 'old', 'text', 'L', 'D');
        $this->settingService->clearCache();

        $request = $this->createJsonRequest(['key' => 'editable', 'value' => 'new_value', '_csrf_token' => $token]);
        $response = $this->controller->update($request, []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertTrue($decoded['success']);

        $this->settingService->clearCache();
        $this->assertSame('new_value', $this->settingService->get('editable'));
    }

    /**
     * #225. A setting is free text, and several of them hold an address —
     * the unit's alert e-mail, the SOS number, a contact. The journal
     * copied both values into `event_log.context`, a plain column any
     * chief reads and the support package exports, and it copied the IP a
     * second time next to the column that already holds it.
     */
    public function testTheJournalSaysWhichSettingChangedAndNeitherValue(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;
        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';

        $this->settingService->register('registration_unit_alert_email', 'ancienne@exemple.org', 'email', 'L', 'D');
        $this->settingService->clearCache();

        $this->controller->update(
            $this->createJsonRequest([
                'key' => 'registration_unit_alert_email',
                'value' => 'alerte.unite@exemple.org',
                '_csrf_token' => $token,
            ]),
            []
        );

        $row = $this->pdo->query(
            "SELECT context FROM event_log WHERE event_type = 'setting_changed' ORDER BY id DESC LIMIT 1"
        )->fetch(\PDO::FETCH_ASSOC);
        $context = json_decode((string) $row['context'], true);

        $this->assertSame('registration_unit_alert_email', $context['key']);
        $this->assertTrue($context['changed']);
        $this->assertArrayNotHasKey('old_value', $context);
        $this->assertArrayNotHasKey('new_value', $context);
        // Already in event_log.ip_address; a second copy is the same
        // personal datum stored twice in one row.
        $this->assertArrayNotHasKey('ip', $context);
        $this->assertArrayNotHasKey('before', $context);
        $this->assertArrayNotHasKey('after', $context);
        $this->assertStringNotContainsString('exemple.org', (string) $row['context']);
    }

    /** Issue #2039: a switch and a time of day carry nothing personal, and say what they were. */
    #[\PHPUnit\Framework\Attributes\TestWith(['text', '10:00', '03:00', true])]
    #[\PHPUnit\Framework\Attributes\TestWith(['boolean', '1', '0', true])]
    #[\PHPUnit\Framework\Attributes\TestWith(['text', '', '0470123456', false])]
    #[\PHPUnit\Framework\Attributes\TestWith(['text', '10:00', 'Marie', false])]
    #[\PHPUnit\Framework\Attributes\TestWith(['text', 'Marie', '10:00', false])]
    public function testOnlyASwitchOrATimeOfDayIsJournaledWithItsValues(
        string $type,
        string $before,
        string $after,
        bool $journaled
    ): void {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;
        $this->settingService->register('a_setting', $before, $type, 'L', 'D');
        $this->settingService->clearCache();

        $response = $this->controller->update(
            $this->createJsonRequest(['key' => 'a_setting', 'value' => $after, '_csrf_token' => $token]),
            []
        );

        $this->assertTrue(json_decode($response->getBody(), true)['success']);
        $context = json_decode((string) $this->pdo->query(
            "SELECT context FROM event_log WHERE event_type = 'setting_changed' ORDER BY id DESC LIMIT 1"
        )->fetchColumn(), true);
        $this->assertSame(
            $journaled ? ['before' => $before, 'after' => $after] : [],
            array_intersect_key($context, ['before' => 1, 'after' => 1])
        );
    }

    /**
     * The two days of the Desk import policy are saved one at a time but
     * only mean something together: each is checked against the other as
     * stored, and an incoherent pair is refused through this endpoint's
     * own JSON answer, naming both values, with nothing written.
     *
     * @return array{0: string, 1: callable(string, string): array<string, mixed>}
     */
    private function deskImportDatesFixture(): array
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        $regex = '^(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01])$';
        $this->settingService->register(\Core\Import\DeskImportYearDates::SETTING_NEXT_START, '07-01', 'text', 'L', 'D', null, $regex);
        $this->settingService->register(\Core\Import\DeskImportYearDates::SETTING_ENCODING, '08-15', 'text', 'L', 'D', null, $regex);
        $this->settingService->clearCache();

        $save = function (string $key, string $value) use ($token): array {
            $response = $this->controller->update(
                $this->createJsonRequest(['key' => $key, 'value' => $value, '_csrf_token' => $token]),
                []
            );
            $this->settingService->clearCache();

            return json_decode($response->getBody(), true);
        };

        return [$token, $save];
    }

    public function testAnOpeningAfterTheEncodingDateIsRefusedNamingBothValues(): void
    {
        [, $save] = $this->deskImportDatesFixture();

        $answer = $save(\Core\Import\DeskImportYearDates::SETTING_NEXT_START, '08-20');

        $this->assertFalse($answer['success']);
        $this->assertSame(
            "L'ouverture de l'import pour l'année suivante (08-20) doit précéder la date d'encodage Desk (08-15).",
            $answer['error']
        );
        $this->assertSame('07-01', $this->settingService->get(\Core\Import\DeskImportYearDates::SETTING_NEXT_START));
    }

    public function testAnEncodingDateBeforeTheOpeningIsRefusedToo(): void
    {
        [, $save] = $this->deskImportDatesFixture();

        $answer = $save(\Core\Import\DeskImportYearDates::SETTING_ENCODING, '06-30');

        $this->assertFalse($answer['success']);
        $this->assertStringContainsString('(07-01)', $answer['error']);
        $this->assertStringContainsString('(06-30)', $answer['error']);
        $this->assertSame('08-15', $this->settingService->get(\Core\Import\DeskImportYearDates::SETTING_ENCODING));
    }

    public function testADateInSeptemberIsRefused(): void
    {
        [, $save] = $this->deskImportDatesFixture();

        $answer = $save(\Core\Import\DeskImportYearDates::SETTING_ENCODING, '09-10');

        $this->assertFalse($answer['success']);
        $this->assertStringContainsString('avant le 1er septembre', $answer['error']);
    }

    public function testACoherentPairIsSavedOneValueAtATime(): void
    {
        [, $save] = $this->deskImportDatesFixture();

        // Moving both later, in the only order that never passes through
        // an incoherent pair.
        $this->assertTrue($save(\Core\Import\DeskImportYearDates::SETTING_ENCODING, '08-25')['success']);
        $this->assertTrue($save(\Core\Import\DeskImportYearDates::SETTING_NEXT_START, '08-10')['success']);

        $this->assertSame('08-10', $this->settingService->get(\Core\Import\DeskImportYearDates::SETTING_NEXT_START));
        $this->assertSame('08-25', $this->settingService->get(\Core\Import\DeskImportYearDates::SETTING_ENCODING));
    }

    public function testUpdateNonEditableReturnsError(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        $this->settingService->register('readonly', 'fixed', 'text', 'L', 'D', null, null, null, false);
        $this->settingService->clearCache();

        $request = $this->createJsonRequest(['key' => 'readonly', 'value' => 'hacked', '_csrf_token' => $token]);
        $response = $this->controller->update($request, []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertFalse($decoded['success']);
    }

    /**
     * The real point of retaining the uploaded source (Core\Photo\
     * UnitLogoService::rederiveFromSource()): changing this one setting
     * must re-bake the maskable icon immediately, without asking the
     * superadmin to re-upload anything.
     */
    public function testUpdatingBackgroundColorRederivesTheMaskableIconFromTheRetainedSource(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        $this->unitLogoService->storeUploadedLogo($this->solidPngBytes(400, 255, 0, 0), 'image/png');
        $versionAfterUpload = $this->unitLogoService->currentVersion();

        $request = $this->createJsonRequest(['key' => 'pwa_background_color', 'value' => '#00ff00', '_csrf_token' => $token]);
        $response = $this->controller->update($request, []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertTrue($decoded['success']);
        $this->assertGreaterThan($versionAfterUpload, $this->unitLogoService->currentVersion());

        $maskable = $this->unitLogoService->resolveIconContent('512-maskable');
        $decodedImg = imagecreatefromstring($maskable);
        $corner = imagecolorsforindex($decodedImg, imagecolorat($decodedImg, 2, 2));
        $this->assertSame(0, $corner['red']);
        $this->assertSame(255, $corner['green']);
        $this->assertSame(0, $corner['blue']);
        imagedestroy($decodedImg);
    }

    public function testUpdatingAnUnrelatedSettingDoesNotTriggerRederivation(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;
        $this->settingService->register('editable', 'old', 'text', 'L', 'D');
        $this->settingService->clearCache();

        $request = $this->createJsonRequest(['key' => 'editable', 'value' => 'new', '_csrf_token' => $token]);
        $this->controller->update($request, []);

        $this->assertSame(1, $this->unitLogoService->currentVersion());
    }

    public function testDeleteLogoRequiresValidCsrf(): void
    {
        $request = $this->createJsonRequest(['_csrf_token' => 'invalid'], '/config/settings/logo-delete');
        $response = $this->controller->deleteLogo($request, []);

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testDeleteLogoRemovesTheCustomLogoAndJournalsIt(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        $this->unitLogoService->storeUploadedLogo($this->solidPngBytes(400, 1, 2, 3), 'image/png');
        $this->assertTrue($this->unitLogoService->hasCustomLogo());

        $request = $this->createJsonRequest(['_csrf_token' => $token], '/config/settings/logo-delete');
        $response = $this->controller->deleteLogo($request, []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertTrue($decoded['success']);
        $this->assertFalse($this->unitLogoService->hasCustomLogo());

        $stmt = $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'unit_logo_deleted'");
        $this->assertSame(1, (int) $stmt->fetchColumn());
    }

    public function testNotifyIosLogoUpdateRequiresValidCsrf(): void
    {
        $request = $this->createJsonRequest(['_csrf_token' => 'invalid'], '/config/settings/logo-notify-ios');
        $response = $this->controller->notifyIosLogoUpdate($request, []);

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testNotifyIosLogoUpdateRejectsWhenNoCustomLogoExists(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        $request = $this->createJsonRequest(['_csrf_token' => $token], '/config/settings/logo-notify-ios');
        $response = $this->controller->notifyIosLogoUpdate($request, []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertFalse($decoded['success']);
    }

    /**
     * Broadcasts to every user account (dispatch(), not the single-
     * recipient notify() — see the controller's own docblock) and
     * journals the action.
     */
    public function testNotifyIosLogoUpdateDispatchesToEveryAccountAndJournalsIt(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        $this->unitLogoService->storeUploadedLogo($this->solidPngBytes(400, 1, 2, 3), 'image/png');

        $stmt = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $stmt->execute(['enc1', 'idx1']);
        $recipientId = (int) $this->pdo->lastInsertId();

        $request = $this->createJsonRequest(['_csrf_token' => $token], '/config/settings/logo-notify-ios');
        $response = $this->controller->notifyIosLogoUpdate($request, []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertTrue($decoded['success']);

        $notifStmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM notifications WHERE user_account_id = ? AND type_id = 'core.unit_logo_updated_ios'"
        );
        $notifStmt->execute([$recipientId]);
        $this->assertSame(1, (int) $notifStmt->fetchColumn());

        $journalStmt = $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'unit_logo_ios_notify_sent'");
        $this->assertSame(1, (int) $journalStmt->fetchColumn());
    }

    /**
     * @param array<string, mixed> $data
     */
    private function createJsonRequest(array $data, string $path = '/config/settings/update'): Request
    {
        $request = new RequestWithInput('POST', $path, [], [], [], [], json_encode($data));

        return $request;
    }
    /**
     * One section per module, named the way its own menu entry names it.
     * `SettingRepository` has no business knowing a module's name and
     * fell back to `ucfirst(module_id)` — which is how this page came to
     * offer « Inbound_mail », « Mass_mail » and « Sos_staff » to somebody
     * who has only ever read « Courrier entrant », « Envoi de mails » and
     * « SOS Staff d'U ».
     */
    public function testAModuleSectionIsNamedByItsManifestAndNotByItsId(): void
    {
        $this->settingService->register('un_reglage', 'x', 'text', 'Un réglage', 'x', 'valid_module');
        $this->settingService->clearCache();

        $body = $this->controllerKnowingItsModules()->index(
            new Request('GET', '/config/settings', [], [], [], []),
            []
        )->getBody();

        $this->assertStringContainsString('Module de test valide', $body);
        $this->assertStringNotContainsString('Valid_module', $body);
    }

    /**
     * A module whose settings outlived its removal from disk keeps the id
     * it had — there is nothing better to call it, and an unnamed section
     * is worse than a technical one.
     */
    public function testAModuleThatIsNoLongerOnDiskKeepsItsId(): void
    {
        $this->settingService->register('un_reglage', 'x', 'text', 'Un réglage', 'x', 'module_disparu');
        $this->settingService->clearCache();

        // Nor is it asked about a value (#2102): the class that would answer
        // left the disk too.
        $body = $this->controllerKnowingItsModules([
            'module_disparu::un_reglage' => static fn(string $value): string => throw new \Error('Class not found'),
        ])->index(
            new Request('GET', '/config/settings', [], [], [], []),
            []
        )->getBody();

        $this->assertStringContainsString('Module_disparu', $body);
    }

}
