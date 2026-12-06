<?php

declare(strict_types=1);

namespace Tests\Core\View;

use Core\Config\AppClock;
use Core\Config\ScoutYearService;
use Core\Config\SettingService;
use Core\Http\Controller\PageController;
use Core\Http\Request;
use Core\Journal\JournalService;
use Core\Member\SectionService;
use Core\Member\UnitStaffSectionService;
use Core\Privacy\Notice\PrivacyNotice;
use Core\Privacy\Policy\PolicyAcknowledgementRepository;
use Core\Privacy\Policy\PrivacyPolicyVersion;
use Core\Privacy\Policy\PrivacyPolicyVersionRepository;
use Core\Privacy\PrivacyPolicyService;
use Core\Security\EncryptionService;
use Core\View\EditableContentRepository;
use Core\View\EditableContentService;
use Core\View\RgpdContentService;
use Core\View\SectionRepository;
use PHPUnit\Framework\TestCase;
use Tests\Architecture\Support\RouteInventory;
use Tests\DatabaseTestHelper;
use Tests\Support\Privacy\BuildsPrivacyOrchestrator;
use Tests\TestTwig;
use Twig\Environment;

/**
 * The `/rgpd` page and `/rgpd/{version}` (chantier RGPD #1672, IT-05 and
 * IT-06): the text in force read through PrivacyPolicyService, archived on
 * read, dated by its version; an archived version served by its name, the
 * superseded ones saying so.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class RgpdPageTest extends TestCase
{
    use BuildsPrivacyOrchestrator;

    private const NOTICE = '<h2>Protection des données</h2><p><em>Dernière mise à jour : '
        . PrivacyNotice::LAST_UPDATED_PLACEHOLDER . '</em></p>';

    private \PDO $pdo;
    private Environment $twig;
    private EditableContentService $editableService;
    private SectionRepository $sectionRepo;
    private PrivacyPolicyVersionRepository $versions;

    /** @var list<array{string, array<string, mixed>}> journal lines: type, context */
    private array $journal = [];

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

        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $editableService = new EditableContentService(new EditableContentRepository($this->pdo));
        $twig->addGlobal('_editable_content_service', $editableService);

        $this->twig = $twig;
        $this->editableService = $editableService;
        $this->sectionRepo = new SectionRepository($this->pdo);
        $this->versions = new PrivacyPolicyVersionRepository($this->pdo);
    }

    /**
     * @param 'default'|'custom'|'ai' $mode
     */
    private function makeController(string $mode, ?RgpdContentService $content = null): PageController
    {
        return new PageController(
            $this->twig,
            $this->sectionRepo,
            $this->policy($mode, $content),
            $this->createStub(SectionService::class),
            $this->createStub(UnitStaffSectionService::class),
            $this->createStub(ScoutYearService::class)
        );
    }

    /**
     * @param 'default'|'custom'|'ai' $mode
     */
    private function policy(string $mode, ?RgpdContentService $content = null): PrivacyPolicyService
    {
        $settings = $this->createStub(SettingService::class);
        $settings->method('get')->willReturn($mode);

        if ($content === null) {
            $content = $this->createStub(RgpdContentService::class);
            $content->method('getDefaultContent')->willReturn(self::NOTICE);
        }

        $journal = $this->createStub(JournalService::class);
        $journal->method('log')->willReturnCallback(
            function (string $category, string $type, string $level, string $description, array $context = []): void {
                $this->journal[] = [$type, $context];
            }
        );

        return new PrivacyPolicyService(
            $settings,
            $this->editableService,
            $content,
            $this->versions,
            new PolicyAcknowledgementRepository(
                $this->pdo,
                new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
            ),
            $journal
        );
    }

    /** The notice archived at a known date, as an earlier request would have. */
    private function archive(string $html, string $at): PrivacyPolicyVersion
    {
        $version = PrivacyPolicyVersion::of($html, new \DateTimeImmutable($at, AppClock::zone()));
        $this->assertTrue($this->versions->insert($version));

        return $version;
    }

    private function versionCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM privacy_policy_versions')->fetchColumn();
    }

    private static function get(string $path): Request
    {
        return new Request('GET', $path, [], [], [], []);
    }

    public function testRgpdPageContainsReferenceToCookiesPreferencesPage(): void
    {
        // Since the cookie consent refactor, the RGPD page no longer embeds
        // a dynamic cookie list — it links to the dedicated /cookies page.
        // The default content stub doesn't include this link, so we
        // exercise the real notice here instead.
        $settings = $this->createStub(SettingService::class);
        $realRgpdContentService = new RgpdContentService(
            $this->createStub(\Core\Module\ModuleManager::class),
            $settings,
            self::privacyOrchestrator($settings, [])
        );

        $body = $this->makeController('default', $realRgpdContentService)->rgpd(self::get('/rgpd'), [])->getBody();

        $this->assertStringContainsString('href="/cookies"', $body);
        $this->assertStringContainsString(
            'Les versions précédentes restent consultables tant qu\'elles sont conservées.',
            $body
        );
    }

    /** The date shown is the version's — the day the text was first read — not the deployment's nor today's. */
    public function testDefaultModeShowsTheDateOfTheArchivedVersion(): void
    {
        $this->archive(self::NOTICE, '2026-01-01 10:30:00');

        $body = $this->makeController('default')->rgpd(self::get('/rgpd'), [])->getBody();

        $this->assertStringContainsString('01/01/2026 10:30', $body);
        $this->assertStringNotContainsString(PrivacyNotice::LAST_UPDATED_PLACEHOLDER, $body);
        $this->assertSame(1, $this->versionCount(), 'an archived text is not archived again');
    }

    public function testDefaultModeDoesNotUseTodaysDate(): void
    {
        // Regression test: the date must NOT be recomputed as "today" on
        // every page load — it must reflect the actual last content change.
        $this->archive(self::NOTICE, '2026-01-01 10:30:00');

        $body = $this->makeController('default')->rgpd(self::get('/rgpd'), [])->getBody();

        $this->assertStringNotContainsString(AppClock::now()->format('d/m/Y'), $body);
    }

    /**
     * Archived on read: the first reading of a new text makes its version,
     * dated now, and announces it once in the journal with its origin; the
     * readings after it find it.
     */
    public function testTheFirstReadingArchivesTheTextAndTheNextOnesFindIt(): void
    {
        $controller = $this->makeController('default');

        $first = $controller->rgpd(self::get('/rgpd'), [])->getBody();
        $second = $this->makeController('default')->rgpd(self::get('/rgpd'), [])->getBody();

        $this->assertSame(1, $this->versionCount());
        $this->assertStringContainsString(AppClock::now()->format('d/m/Y'), $first);
        $this->assertSame($first, $second);
        $version = PrivacyPolicyVersion::versionOf(PrivacyPolicyVersion::hashOf(self::NOTICE));
        $this->assertSame(
            [['privacy_policy_version_created', ['version' => $version, 'origin' => 'notice']]],
            $this->journal
        );
    }

    public function testCustomModeUsesTheStoredTextAndArchivesItAsAnEdit(): void
    {
        $this->archive(self::NOTICE, '2026-01-01 10:30:00');
        $this->editableService->set(
            'rgpd.text',
            '<p><span id="rgpd-last-updated">Date de publication</span></p><p>Contenu personnalisé</p>',
            'rich_text',
            1
        );

        $body = $this->makeController('custom')->rgpd(self::get('/rgpd'), [])->getBody();

        $this->assertStringContainsString('Contenu personnalisé', $body);
        $this->assertStringNotContainsString('01/01/2026 10:30', $body);
        $this->assertSame(2, $this->versionCount());
        $this->assertSame('edit', $this->journal[0][1]['origin']);
    }

    public function testAnAiTextIsArchivedWithTheAiOrigin(): void
    {
        $this->editableService->set('rgpd.text', '<p>Rédigé par l\'IA</p>', 'rich_text', 1);

        $this->makeController('ai')->rgpd(self::get('/rgpd'), []);

        $this->assertSame('ai', $this->journal[0][1]['origin']);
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

        $body = $this->makeController($mode)->rgpd(self::get('/rgpd'), [])->getBody();

        $this->assertStringContainsString('<h2>Notre politique</h2>', $body);
        $this->assertStringContainsString('Texte de l', $body);
        $this->assertStringNotContainsString('<h2>Protection des données</h2><p><em>', $body);
    }

    public function testCustomModeFallsBackToTheNoticeWhenNoContentSaved(): void
    {
        $this->archive(self::NOTICE, '2026-01-01 10:30:00');

        $body = $this->makeController('custom')->rgpd(self::get('/rgpd'), [])->getBody();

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

    // ── /rgpd/{version} ─────────────────────────────────────────────────

    /**
     * An older version is served by its name, with its own date, and says
     * it is no longer in force — with a link to the one that is.
     */
    public function testAnOlderVersionSaysItIsNoLongerInForceAndLinksToTheCurrentOne(): void
    {
        $old = $this->archive('<p>Ancienne politique ' . PrivacyNotice::LAST_UPDATED_PLACEHOLDER . '</p>', '2025-03-04 08:15:00');
        $this->archive(self::NOTICE, '2026-01-01 10:30:00');

        $response = $this->makeController('default')->rgpdVersion(self::get('/rgpd/' . $old->version), ['version' => $old->version]);
        $body = $response->getBody();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Ancienne politique', $body);
        $this->assertStringContainsString('04/03/2025 08:15', $body);
        $this->assertStringContainsString('Cette version n\'est plus celle en vigueur.', $body);
        $this->assertStringContainsString('href="/rgpd"', $body);
    }

    /** The version in force is archived too, and served by its name without the notice. */
    public function testTheVersionInForceSaysNothingAboutBeingSuperseded(): void
    {
        $current = $this->archive(self::NOTICE, '2026-01-01 10:30:00');

        $response = $this->makeController('default')->rgpdVersion(
            self::get('/rgpd/' . $current->version),
            ['version' => $current->version]
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('01/01/2026 10:30', $response->getBody());
        $this->assertStringNotContainsString('n\'est plus celle en vigueur', $response->getBody());
        $this->assertStringNotContainsString('n\'est plus celle en vigueur', $this->makeController('default')->rgpd(self::get('/rgpd'), [])->getBody());
    }

    /**
     * Serving an archive archives nothing (review of #1708): whether it is
     * still in force is decided on the hash of the live text, so a text in
     * force that was never read yet is not written on the way — a database
     * that refuses that write must not keep the archive from being read.
     */
    public function testAnArchiveIsServedWithoutArchivingTheTextInForce(): void
    {
        $old = $this->archive('<p>Ancienne politique</p>', '2025-03-04 08:15:00');

        $response = $this->makeController('default')->rgpdVersion(
            self::get('/rgpd/' . $old->version),
            ['version' => $old->version]
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Cette version n\'est plus celle en vigueur.', $response->getBody());
        $this->assertSame(1, $this->versionCount(), 'The text in force is archived by its own reading, not here.');
        $this->assertSame([], $this->journal);
    }

    /**
     * A text the unit wrote without the « Dernière mise à jour » placeholder
     * still shows the date of its version, on a line of its own — on /rgpd
     * and at its address —, and the text itself (so its hash) is unchanged.
     * A text that carries the placeholder gets no second date.
     */
    public function testATextWithoutTheDatePlaceholderStillShowsItsDate(): void
    {
        $bare = $this->archive('<p>Notre politique</p>', '2025-03-04 08:15:00');
        $this->editableService->set('rgpd.text', '<p>Notre politique</p>', 'rich_text', 1);

        $page = $this->makeController('custom')->rgpd(self::get('/rgpd'), [])->getBody();
        $archive = $this->makeController('custom')->rgpdVersion(
            self::get('/rgpd/' . $bare->version),
            ['version' => $bare->version]
        )->getBody();

        $this->assertSame(1, $this->versionCount(), 'The bare text was found, not archived again.');
        $this->assertStringContainsString('Dernière mise à jour : 04/03/2025 08:15', $page);
        $this->assertStringContainsString('Dernière mise à jour : 04/03/2025 08:15', $archive);
        $this->assertStringNotContainsString(
            'data-policy-date',
            $this->makeController('default')->rgpd(self::get('/rgpd'), [])->getBody()
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function versionsThatDoNotExist(): array
    {
        return [
            'well formed, unknown' => ['0123456789ab'],
            'uppercase' => ['0123456789AB'],
            'too short' => ['0123'],
            'not hexadecimal' => ['../../etc/pa'],
            'empty' => [''],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('versionsThatDoNotExist')]
    public function testAVersionThatDoesNotExistIsA404(string $version): void
    {
        $this->archive(self::NOTICE, '2026-01-01 10:30:00');

        $response = $this->makeController('default')->rgpdVersion(self::get('/rgpd/' . $version), ['version' => $version]);

        $this->assertSame(404, $response->getStatusCode());
    }

    /**
     * Both pages are public (AGENTS.md § Tests, the RBAC boundary): there is
     * no role below `public` to refuse, and the text every visitor was shown
     * is not a secret. Read from the composition root itself.
     */
    public function testBothRoutesArePublic(): void
    {
        $routes = [];
        foreach (RouteInventory::getRoutes() as $route) {
            $routes[$route['path']] = [$route['roleMin'], $route['action']];
        }

        $this->assertSame(['public', 'rgpd'], $routes['/rgpd'] ?? null);
        $this->assertSame(['public', 'rgpdVersion'], $routes['/rgpd/{version}'] ?? null);
    }
}
