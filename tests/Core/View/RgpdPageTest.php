<?php

declare(strict_types=1);

namespace Tests\Core\View;

use Core\Config\AppClock;
use Core\Config\ScoutYearService;
use Core\Config\SettingService;
use Core\Http\Controller\PageController;
use Core\Http\Request;
use Core\Member\SectionService;
use Core\Member\UnitStaffSectionService;
use Core\View\EditableContentRepository;
use Core\View\EditableContentService;
use Core\View\RgpdContentService;
use Core\View\SectionRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Privacy\BuildsPrivacyOrchestrator;
use Tests\TestTwig;
use Twig\Environment;

#[\PHPUnit\Framework\Attributes\Group('database')]
class RgpdPageTest extends TestCase
{
    use BuildsPrivacyOrchestrator;

    private Environment $twig;
    private EditableContentService $editableService;
    private SectionRepository $sectionRepo;
    private \DateTimeImmutable $defaultContentModifiedAt;

    protected function setUp(): void
    {
        $twig = TestTwig::create();
        $twig->addGlobal('site_name', 'Test');
        $twig->addGlobal('is_authenticated', false);
        $twig->addGlobal('current_user_email', null);
        $twig->addGlobal('current_user_role', 'public');
        $twig->addGlobal('config_mode', false);
        $twig->addGlobal('contact_email', 'test@example.com');
        $twig->addGlobal('cookie_consent_given', true);
        $twig->addGlobal('menus', null);

        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec("CREATE TABLE editable_contents (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            content_key TEXT NOT NULL UNIQUE,
            content_type TEXT NOT NULL,
            content_value TEXT,
            module_id TEXT,
            text_page_id INTEGER NULL,
            modified_at TEXT,
            modified_by INTEGER
        )");
        $pdo->exec("CREATE TABLE age_branches (id INTEGER PRIMARY KEY, desk_code TEXT, label TEXT, sort_order INTEGER)");
        $pdo->exec("CREATE TABLE sections (id INTEGER PRIMARY KEY, age_branch_id INTEGER, desk_code TEXT, name TEXT, email TEXT, is_visible INTEGER NOT NULL DEFAULT 1, is_active INTEGER NOT NULL DEFAULT 1, created_at TEXT)");

        $repo = new EditableContentRepository($pdo);
        $editableService = new EditableContentService($repo);
        $twig->addGlobal('_editable_content_service', $editableService);
        $sectionRepo = new SectionRepository($pdo);

        $this->twig = $twig;
        $this->editableService = $editableService;
        $this->sectionRepo = $sectionRepo;
        // On the application clock, like the real
        // RgpdContentService::getDefaultContentLastModified() — the page
        // renders it unlabelled, so the zone it carries is the zone the
        // reader sees (Core\Config\AppClock).
        $this->defaultContentModifiedAt = new \DateTimeImmutable('2026-01-01 10:30:00', AppClock::zone());
    }

    /**
     * @param 'default'|'custom'|'ai' $mode
     */
    private function makeController(string $mode): PageController
    {
        $settingService = $this->createStub(SettingService::class);
        $settingService->method('get')->willReturn($mode);

        $rgpdContentService = $this->createStub(RgpdContentService::class);
        $rgpdContentService->method('getDefaultContent')->willReturn('<h2>Protection des données</h2><p><span id="rgpd-last-updated">Date de publication</span></p>');
        $rgpdContentService->method('getDefaultContentLastModified')->willReturn($this->defaultContentModifiedAt);

        return new PageController(
            $this->twig,
            $this->editableService,
            $this->sectionRepo,
            $settingService,
            $rgpdContentService,
            $this->createStub(SectionService::class),
            $this->createStub(UnitStaffSectionService::class),
            $this->createStub(ScoutYearService::class)
        );
    }

    public function testRgpdPageContainsReferenceToCookiesPreferencesPage(): void
    {
        // Since the cookie consent refactor, the RGPD page no longer embeds
        // a dynamic cookie list — it links to the dedicated /cookies page.
        // The default content mock above doesn't include this link, so we
        // exercise the real default content here instead.
        $settings = $this->createStub(SettingService::class);
        $realRgpdContentService = new RgpdContentService(
            $this->createStub(\Core\Module\ModuleManager::class),
            $settings,
            self::privacyOrchestrator($settings, [])
        );
        $settingService = $this->createStub(SettingService::class);
        $settingService->method('get')->willReturn('default');

        $controller = new PageController(
            $this->twig,
            $this->editableService,
            $this->sectionRepo,
            $settingService,
            $realRgpdContentService,
            $this->createStub(SectionService::class),
            $this->createStub(UnitStaffSectionService::class),
            $this->createStub(ScoutYearService::class)
        );

        $request = new Request('GET', '/rgpd', [], [], [], []);
        $response = $controller->rgpd($request, []);

        $body = $response->getBody();
        $this->assertStringContainsString('href="/cookies"', $body);
    }

    public function testDefaultModeUsesDefaultContentFileModificationDate(): void
    {
        $controller = $this->makeController('default');

        $request = new Request('GET', '/rgpd', [], [], [], []);
        $response = $controller->rgpd($request, []);

        $body = $response->getBody();
        $this->assertStringContainsString('01/01/2026 10:30', $body);
    }

    public function testDefaultModeDoesNotUseTodaysDate(): void
    {
        // Regression test: the date must NOT be recomputed as "today" on
        // every page load — it must reflect the actual last content change.
        $controller = $this->makeController('default');

        $request = new Request('GET', '/rgpd', [], [], [], []);
        $response = $controller->rgpd($request, []);

        $body = $response->getBody();
        $this->assertStringNotContainsString(date('d/m/Y'), $body);
    }

    public function testCustomModeUsesActualContentChangeTimestamp(): void
    {
        $this->editableService->set(
            'rgpd.text',
            '<p><span id="rgpd-last-updated">Date de publication</span></p><p>Contenu personnalisé</p>',
            'rich_text',
            1
        );

        $controller = $this->makeController('custom');

        $request = new Request('GET', '/rgpd', [], [], [], []);
        $response = $controller->rgpd($request, []);

        $body = $response->getBody();
        $this->assertStringContainsString('Contenu personnalisé', $body);
        $this->assertStringNotContainsString('01/01/2026 10:30', $body);
    }

    /**
     * The notice was redesigned (chantier RGPD, IT-05): an installation in
     * « Par défaut » sees the new one, but a text an administrator saved in
     * « Personnalisé » or « Généré par IA » survives the update untouched —
     * it is what the page keeps publishing.
     *
     * @return array<string, array{string}>
     */
    public static function storedModes(): array
    {
        return ['custom' => ['custom'], 'ai' => ['ai']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('storedModes')]
    public function testAStoredTextSurvivesTheNewNotice(string $mode): void
    {
        $this->editableService->set('rgpd.text', '<h2>Notre politique</h2><p>Texte de l\'unité</p>', 'rich_text', 1);

        $body = $this->makeController($mode)->rgpd(new Request('GET', '/rgpd', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('<h2>Notre politique</h2>', $body);
        $this->assertStringContainsString('Texte de l', $body);
        $this->assertStringNotContainsString('<h2>Protection des données</h2><p><span', $body);
    }

    public function testCustomModeFallsBackToDefaultDateWhenNoContentSaved(): void
    {
        $controller = $this->makeController('custom');

        $request = new Request('GET', '/rgpd', [], [], [], []);
        $response = $controller->rgpd($request, []);

        $body = $response->getBody();
        $this->assertStringContainsString('01/01/2026 10:30', $body);
    }

    public function testSavingIdenticalContentDoesNotBumpLastUpdatedDate(): void
    {
        // Regression test: re-saving unchanged content (e.g. auto-save on
        // mode switch) must not shift the "last updated" date to now.
        $this->editableService->set('rgpd.text', '<p>Contenu stable</p>', 'rich_text', 1);
        $firstUpdate = $this->editableService->getLastUpdated('rgpd.text');

        sleep(1);
        $this->editableService->set('rgpd.text', '<p>Contenu stable</p>', 'rich_text', 1);
        $secondUpdate = $this->editableService->getLastUpdated('rgpd.text');

        $this->assertSame($firstUpdate, $secondUpdate);
    }
}
