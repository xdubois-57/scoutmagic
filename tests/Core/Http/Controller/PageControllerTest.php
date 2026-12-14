<?php

declare(strict_types=1);

namespace Tests\Core\Http\Controller;

use Core\Config\ScoutYearService;
use Core\Database\Connection;
use Core\Http\Controller\PageController;
use Core\Http\Request;
use Core\Member\SectionService;
use Core\Member\UnitStaffSectionService;
use Core\Member\MemberProfile;
use Core\GettingStarted\GettingStartedCard;
use Core\GettingStarted\GettingStartedService;
use Core\Module\HomeBannerProvider;
use Core\Module\HomeGroupActivityProvider;
use Core\Module\HookRegistry;
use Core\Module\HomePaymentDueProvider;
use Core\Module\HomeNewsProvider;
use Core\Module\SectionResponsableProvider;
use Core\Security\AuthSession;
use Core\Security\EncryptionService;
use Core\View\EditableContentRepository;
use Core\View\EditableContentService;
use Core\Privacy\Policy\PrivacyPolicyVersion;
use Core\Privacy\PrivacyPolicyService;
use Core\Service\TextNormalizerService;
use Core\View\SectionRepository;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\TestTwig;
use Twig\Environment;
use Core\Member\Repository\MemberProfileRepository;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class PageControllerTest extends TestCase
{
    private \PDO $pdo;
    private PageController $controller;
    private Environment $twig;
    private EditableContentService $editableService;
    private SectionRepository $sectionRepo;
    private PrivacyPolicyService $privacyPolicy;
    private SectionService $sectionService;
    private UnitStaffSectionService $unitStaffSectionService;
    private ScoutYearService $scoutYearService;

    protected function setUp(): void
    {
        $twig = TestTwig::create([], ['param' => function (string $key): string {
            $params = ['contact_email' => 'test@example.com', 'site_name' => 'Test'];
            return $params[$key] ?? '';
        }]);
        $twig->addGlobal('site_name', 'Test');
        $twig->addGlobal('is_authenticated', false);
        $twig->addGlobal('current_user_email', null);
        $twig->addGlobal('current_user_role', 'public');
        $twig->addGlobal('config_mode', false);
        $twig->addGlobal('cookie_consent_given', true);
        $twig->addGlobal('menus', null);

        $this->pdo = DatabaseTestHelper::createTestDatabase();

        $repo = new EditableContentRepository($this->pdo);
        $editableService = new EditableContentService($repo);
        $twig->addGlobal('_editable_content_service', $editableService);

        $sectionRepo = new SectionRepository($this->pdo);

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $connection = Connection::withPdo($this->pdo);
        $memberBadgeRepository = new \Core\Badge\MemberBadgeRepository($this->pdo);
        $sectionService = new SectionService(
    new \Core\Member\Repository\SectionRepository($connection),
    new MemberProfileRepository($connection, $encryption, $memberBadgeRepository)
);
        $unitStaffSectionService = new UnitStaffSectionService(new \Core\Member\Repository\UnitStaffSectionRepository($this->pdo));
        $scoutYearService = new ScoutYearService($this->pdo);

        $privacyPolicy = $this->createStub(PrivacyPolicyService::class);
        $privacyPolicy->method('current')->willReturn(
            PrivacyPolicyVersion::of('<h2>Protection des données</h2>', new \DateTimeImmutable('2026-01-01 00:00:00'))
        );

        $this->twig = $twig;
        $this->editableService = $editableService;
        $this->sectionRepo = $sectionRepo;
        $this->privacyPolicy = $privacyPolicy;
        $this->sectionService = $sectionService;
        $this->unitStaffSectionService = $unitStaffSectionService;
        $this->scoutYearService = $scoutYearService;
        $this->controller = new PageController(
            $twig, $sectionRepo, $privacyPolicy,
            $sectionService, $unitStaffSectionService, $scoutYearService
        );
    }

    public function testHomePageRenders(): void
    {
        $request = new Request('GET', '/', [], [], [], []);
        $response = $this->controller->home($request, []);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Bienvenue', $response->getBody());
    }

    public function testHomePageRendersNoBannerWhenNoProviderWired(): void
    {
        // Banner module disabled — PageController's bannerProvider defaults
        // to null, and the homepage must render normally, without error.
        $request = new Request('GET', '/', [], [], [], []);
        $response = $this->controller->home($request, []);

        $this->assertStringNotContainsString('alert-info', $response->getBody());
    }

    public function testHomePageRendersBannerWhenProviderReturnsContent(): void
    {
        $provider = new class implements HomeBannerProvider {
            public function getRandomBannerHtml(string $viewerRole): ?string
            {
                return '<p>Message important</p>';
            }
        };
        $controller = new PageController($this->twig, $this->sectionRepo, $this->privacyPolicy, $this->sectionService, $this->unitStaffSectionService, $this->scoutYearService, $this->hooksWith(\Core\Module\HomeBannerProvider::class, $provider));

        $request = new Request('GET', '/', [], [], [], []);
        $response = $controller->home($request, []);

        $this->assertStringContainsString('Message important', $response->getBody());
    }

    /**
     * A parent of two sees ONE band with two lines, never two bands —
     * and the total is what the strong line says.
     */
    public function testHomePageRendersOneBandForTheWholeFamily(): void
    {
        $controller = $this->controllerWithPaymentDue([
            'total_cents' => 8325,
            'demands' => [
                ['member_year_id' => 11, 'member_name' => 'Margaux', 'label' => 'Cotisation', 'amount_cents' => 3825],
                ['member_year_id' => 12, 'member_name' => 'Antoine', 'label' => 'Week-end', 'amount_cents' => 4500],
            ],
            'single_member_year_id' => null,
            'statement_date' => '2026-02-20',
        ]);

        $body = $controller->home(new Request('GET', '/', [], [], [], []), [])->getBody();

        $this->assertSame(1, substr_count($body, 'id="home-payment-due"'), 'one band, not one per child');
        $this->assertStringContainsString('Margaux', $body);
        $this->assertStringContainsString('Antoine', $body);
        $this->assertStringContainsString('/members/11', $body);
        $this->assertStringContainsString('/members/12', $body);
    }

    /**
     * The warning quotes the last statement actually imported and then a
     * plain-prose delay — never a computed bank-closing time.
     */
    public function testTheBandQuotesTheImportDateAndTheDelayInProse(): void
    {
        $controller = $this->controllerWithPaymentDue([
            'total_cents' => 3825,
            'demands' => [['member_year_id' => 11, 'member_name' => 'Margaux', 'label' => 'Cotisation', 'amount_cents' => 3825]],
            'single_member_year_id' => 11,
            'statement_date' => '2026-02-20',
        ]);

        $body = $controller->home(new Request('GET', '/', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('20/02/2026', $body);
        $this->assertStringContainsString('un à deux jours ouvrables', $body);
    }

    /** Nothing imported: the promise is dropped rather than made up. */
    public function testTheBandDropsTheDateSentenceWhenNothingHasBeenImported(): void
    {
        $controller = $this->controllerWithPaymentDue([
            'total_cents' => 3825,
            'demands' => [['member_year_id' => 11, 'member_name' => 'Margaux', 'label' => 'Cotisation', 'amount_cents' => 3825]],
            'single_member_year_id' => 11,
            'statement_date' => null,
        ]);

        $body = $controller->home(new Request('GET', '/', [], [], [], []), [])->getBody();

        $this->assertStringNotContainsString('un à deux jours ouvrables', $body);
        $this->assertStringContainsString('Voir le détail et payer', $body);
    }

    /**
     * The provider answers null for everyone with nothing to pay, and the
     * band is then not rendered at all — there is no access check in the
     * template to get wrong.
     */
    public function testNoBandAtAllWhenTheProviderHasNothingToSay(): void
    {
        $request = new Request('GET', '/', [], [], [], []);

        $this->assertStringNotContainsString(
            'id="home-payment-due"',
            $this->controller->home($request, [])->getBody()
        );
    }

    /**
     * THE PRIORITY RULE, with all three candidates able to speak at once.
     *
     * The home page carries ONE band, and the order that picks it is a
     * business rule shared by PageController::home() and
     * pages/home.html.twig: money due first, group activity second, the
     * unit's editorial banner last. This is the case that used to render
     * a stack of three.
     */
    public function testOnlyThePaymentBandIsRenderedWhenAllThreeProvidersHaveSomethingToSay(): void
    {
        $banner = $this->spyBannerProvider('<p>Message important</p>');
        $activity = $this->spyGroupActivityProvider(self::GROUP_ACTIVITY);
        $controller = $this->controllerWithHooks([
            HomePaymentDueProvider::class => $this->paymentDueProvider(self::PAYMENT_DUE),
            HomeGroupActivityProvider::class => $activity,
            HomeBannerProvider::class => $banner,
        ]);

        $body = $controller->home(new Request('GET', '/', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('id="home-payment-due"', $body);
        $this->assertStringNotContainsString('Du nouveau dans vos groupes', $body);
        $this->assertStringNotContainsString('Message important', $body);
        $this->assertSame(1, substr_count($body, 'alert alert-info'), 'exactly one band, never a stack');

        // The order is meant to be short-circuited, not merely rendered
        // selectively: a provider whose answer can no longer be shown
        // goes to the database for nothing.
        $this->assertSame(0, $activity->calls, 'the group provider must not be asked once a payment band was chosen');
        $this->assertSame(0, $banner->calls, 'the banner provider must not be asked once a payment band was chosen');
    }

    /**
     * Second in the order: with nothing to pay, group activity outranks
     * the editorial banner — a message addressed to this visitor beats
     * one addressed to everybody.
     */
    public function testGroupActivityOutranksTheEditorialBannerWhenNothingIsDue(): void
    {
        $banner = $this->spyBannerProvider('<p>Message important</p>');
        $controller = $this->controllerWithHooks([
            HomeGroupActivityProvider::class => $this->spyGroupActivityProvider(self::GROUP_ACTIVITY),
            HomeBannerProvider::class => $banner,
        ]);

        $body = $controller->home(new Request('GET', '/', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('Du nouveau dans vos groupes', $body);
        $this->assertStringNotContainsString('Message important', $body);
        $this->assertSame(1, substr_count($body, 'alert alert-info'));
        $this->assertSame(0, $banner->calls, 'the banner provider must not be asked once the group band was chosen');
    }

    /**
     * Issue #704. The band is the server's answer when the page is built,
     * and the back button restores it from the browser's cache without
     * asking again — so the page marks the band, and loads the script that
     * asks again when that happens.
     */
    public function testTheGroupBandIsMarkedAndItsRefreshScriptLoaded(): void
    {
        $controller = $this->controllerWithHooks([
            HomeGroupActivityProvider::class => $this->spyGroupActivityProvider(self::GROUP_ACTIVITY),
        ]);

        $body = $controller->home(new Request('GET', '/', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('data-home-band', $body);
        $this->assertStringContainsString('data-home-group-activity', $body);
        $this->assertStringContainsString('/assets/js/home-group-activity.js', $body);
    }

    /**
     * Issue #1349. The band counts replies, and only replies, beside the
     * new posts: a reaction is nothing to read, so the old « réactions ou
     * réponses » wording is gone with the reactions it counted.
     */
    public function testTheGroupBandCountsNewReplies(): void
    {
        $controller = $this->controllerWithHooks([
            HomeGroupActivityProvider::class => $this->spyGroupActivityProvider(
                ['new_replies' => 3] + self::GROUP_ACTIVITY
            ),
        ]);

        $body = $controller->home(new Request('GET', '/', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('2 nouveaux messages · 3 nouvelles réponses', $body);
        $this->assertStringNotContainsString('réactions ou réponses', $body);

        $single = $this->controllerWithHooks([
            HomeGroupActivityProvider::class => $this->spyGroupActivityProvider(
                ['new_posts' => 0, 'new_replies' => 1] + self::GROUP_ACTIVITY
            ),
        ])->home(new Request('GET', '/', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('1 nouvelle réponse', $single);
    }

    /**
     * « Bien démarrer dans votre unité » (#1812) is a card of its own,
     * under the band and outside its priority rule: the band keeps its
     * order and its single slot, the card follows it, and the welcome text
     * follows the card. Its script comes with it.
     */
    public function testTheGettingStartedCardSitsUnderTheBandWithoutTouchingIt(): void
    {
        $gettingStarted = $this->createStub(GettingStartedService::class);
        $gettingStarted->method('cardForCurrentUser')->willReturn(
            new GettingStartedCard(true, true, 'BKey', '/calendar#calendar-subscribe', [])
        );
        $registry = new HookRegistry();
        $registry->register(HomePaymentDueProvider::class, $this->paymentDueProvider(self::PAYMENT_DUE));
        $controller = new PageController(
            $this->twig, $this->sectionRepo, $this->privacyPolicy,
            $this->sectionService, $this->unitStaffSectionService, $this->scoutYearService, $registry, $gettingStarted
        );

        $body = $controller->home(new Request('GET', '/', [], [], [], []), [])->getBody();

        $band = strpos($body, 'id="home-payment-due"');
        $card = strpos($body, 'data-getting-started');
        $welcome = strpos($body, 'Bienvenue sur le site');
        $this->assertNotFalse($band);
        $this->assertNotFalse($card);
        $this->assertNotFalse($welcome);
        $this->assertLessThan($card, $band, 'the band stays first');
        $this->assertLessThan($welcome, $card, 'the card comes before the welcome text');
        // Under the unit's photo, not above it (#1829): the photo's own
        // block — empty here, no image chosen — comes right before the card.
        $this->assertMatchesRegularExpression(
            '#<div class="mb-4">\s*</div>\s*<section id="getting-started"#',
            $body,
            'the photo stays the first thing presenting the unit'
        );
        $this->assertSame(1, substr_count($body, 'alert alert-info'), 'the card is not a second band');
        $this->assertStringContainsString('/assets/js/getting-started.js', $body);
    }

    /** No card — an anonymous visitor, a hidden card — and nothing loaded for it. */
    public function testWithoutACardTheHomePageCarriesNoneOfIt(): void
    {
        $gettingStarted = $this->createStub(GettingStartedService::class);
        $gettingStarted->method('cardForCurrentUser')->willReturn(null);
        $controller = new PageController(
            $this->twig, $this->sectionRepo, $this->privacyPolicy,
            $this->sectionService, $this->unitStaffSectionService, $this->scoutYearService, null, $gettingStarted
        );

        $body = $controller->home(new Request('GET', '/', [], [], [], []), [])->getBody();

        $this->assertStringNotContainsString('data-getting-started', $body);
        $this->assertStringNotContainsString('getting-started.js', $body);
    }

    /** A page with nothing new in the groups has nothing to refresh, and loads nothing for it. */
    public function testAPageWithoutTheGroupBandLoadsNoRefreshScript(): void
    {
        $controller = $this->controllerWithHooks([
            HomePaymentDueProvider::class => $this->paymentDueProvider(null),
            HomeGroupActivityProvider::class => $this->spyGroupActivityProvider(null),
            HomeBannerProvider::class => $this->spyBannerProvider('<p>Message important</p>'),
        ]);

        $body = $controller->home(new Request('GET', '/', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('Message important', $body);
        $this->assertStringNotContainsString('data-home-group-activity', $body);
        $this->assertStringNotContainsString('home-group-activity.js', $body);
    }

    /**
     * Last in the order: the editorial banner is the fallback, shown
     * exactly when the two bands above it stayed silent.
     */
    public function testTheEditorialBannerIsRenderedWhenTheTwoBandsAboveHaveNothingToSay(): void
    {
        $controller = $this->controllerWithHooks([
            HomePaymentDueProvider::class => $this->paymentDueProvider(null),
            HomeGroupActivityProvider::class => $this->spyGroupActivityProvider(null),
            HomeBannerProvider::class => $this->spyBannerProvider('<p>Message important</p>'),
        ]);

        $body = $controller->home(new Request('GET', '/', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('Message important', $body);
        $this->assertSame(1, substr_count($body, 'alert alert-info'));
    }

    /**
     * One style for all three: the Banners module's plain Bootstrap
     * alert-info. Three different colours in one slot read as a severity
     * scale the page never meant.
     *
     * Asserted on each band's own class attribute rather than on the
     * whole document — base.html.twig carries alert-warning bands of its
     * own (the offline and impersonation strips), so a document-wide
     * search would pass whatever the home page did.
     */
    public function testEveryBandWearsTheSameAlertInfoStyle(): void
    {
        $paymentBody = $this->controllerWithHooks([
            HomePaymentDueProvider::class => $this->paymentDueProvider(self::PAYMENT_DUE),
        ])->home(new Request('GET', '/', [], [], [], []), [])->getBody();

        $this->assertSame(
            1,
            preg_match('/<div id="home-payment-due" class="([^"]+)"/', $paymentBody, $paymentClasses),
            'the payment band was not rendered at all'
        );
        $this->assertStringContainsString('alert-info', $paymentClasses[1]);
        $this->assertStringNotContainsString('alert-warning', $paymentClasses[1]);

        $activityBody = $this->controllerWithHooks([
            HomeGroupActivityProvider::class => $this->spyGroupActivityProvider(self::GROUP_ACTIVITY),
        ])->home(new Request('GET', '/', [], [], [], []), [])->getBody();

        // The group band carries no id (only the data attribute the
        // back-navigation script finds it by); its own icon identifies it.
        $this->assertSame(
            1,
            preg_match('/<div class="([^"]*alert[^"]*)"[^>]*>\s*<i class="bi bi-chat-dots"/', $activityBody, $activityClasses),
            'the group activity band was not rendered at all'
        );
        $this->assertStringContainsString('alert-info', $activityClasses[1]);
        $this->assertStringNotContainsString('alert-primary', $activityClasses[1]);
        // The band's one action stays btn-primary — coherent inside an
        // alert-info, and unchanged by the restyling.
        $this->assertStringContainsString('btn btn-sm btn-primary', $activityBody);
    }

    /** A summary with something to pay, for the priority-order tests. */
    private const PAYMENT_DUE = [
        'total_cents' => 3825,
        'demands' => [['member_year_id' => 11, 'member_name' => 'Margaux', 'label' => 'Cotisation', 'amount_cents' => 3825]],
        'single_member_year_id' => 11,
        'statement_date' => '2026-02-20',
    ];

    /** A summary with unread group activity, for the same tests. */
    private const GROUP_ACTIVITY = [
        'group_count' => 1,
        'single_group' => ['id' => 7, 'name' => 'Staff Louveteaux'],
        'new_posts' => 2,
        'new_replies' => 0,
        'new_mentions' => 0,
    ];

    /**
     * @param array<string, mixed>|null $summary
     */
    private function paymentDueProvider(?array $summary): HomePaymentDueProvider
    {
        return new class ($summary) implements HomePaymentDueProvider {
            /** @param array<string, mixed>|null $summary */
            public function __construct(private ?array $summary)
            {
            }

            /**
             * @return null|array{total_cents: int, demands: list<array{member_year_id: int, member_name: string, label: string, amount_cents: int}>, single_member_year_id: ?int, statement_date: ?string}
             */
            public function getHomePaymentSummaryForCurrentUser(): ?array
            {
                /** @var null|array{total_cents: int, demands: list<array{member_year_id: int, member_name: string, label: string, amount_cents: int}>, single_member_year_id: ?int, statement_date: ?string} $summary */
                $summary = $this->summary;

                return $summary;
            }
        };
    }

    /**
     * Counts its calls, so a test can assert the controller stopped
     * asking once a higher-priority band had been chosen.
     *
     * @param array<string, mixed>|null $summary
     */
    private function spyGroupActivityProvider(?array $summary): HomeGroupActivityProvider
    {
        return new class ($summary) implements HomeGroupActivityProvider {
            public int $calls = 0;

            /** @param array<string, mixed>|null $summary */
            public function __construct(private ?array $summary)
            {
            }

            /**
             * @return null|array{group_count: int, single_group: null|array{id: int, name: string}, new_posts: int, new_replies: int, new_mentions: int}
             */
            public function getHomeActivitySummaryForCurrentUser(): ?array
            {
                ++$this->calls;
                /** @var null|array{group_count: int, single_group: null|array{id: int, name: string}, new_posts: int, new_replies: int, new_mentions: int} $summary */
                $summary = $this->summary;

                return $summary;
            }
        };
    }

    /** Counts its calls, for the same reason. */
    private function spyBannerProvider(?string $html): HomeBannerProvider
    {
        return new class ($html) implements HomeBannerProvider {
            public int $calls = 0;

            public function __construct(private ?string $html)
            {
            }

            public function getRandomBannerHtml(string $viewerRole): ?string
            {
                ++$this->calls;

                return $this->html;
            }
        };
    }

    /**
     * A PageController holding a registry of several hooks at once — what
     * the composition root builds on an install where more than one of
     * the home page's contributing modules is enabled.
     *
     * @param array<class-string, object> $hooks
     */
    private function controllerWithHooks(array $hooks): PageController
    {
        $registry = new HookRegistry();
        foreach ($hooks as $hookInterface => $implementation) {
            $registry->register($hookInterface, $implementation);
        }

        return new PageController(
            $this->twig, $this->sectionRepo, $this->privacyPolicy,
            $this->sectionService, $this->unitStaffSectionService, $this->scoutYearService, $registry
        );
    }

    /**
     * @param array{total_cents: int, demands: list<array{member_year_id: int, member_name: string, label: string, amount_cents: int}>, single_member_year_id: ?int, statement_date: ?string} $summary
     */
    private function controllerWithPaymentDue(array $summary): PageController
    {
        return $this->controllerWithHooks([
            HomePaymentDueProvider::class => $this->paymentDueProvider($summary),
        ]);
    }

    public function testHomePagePassesTheCurrentViewerRoleToTheBannerProvider(): void
    {
        $capture = new \stdClass();
        $capture->role = null;
        $provider = new class ($capture) implements HomeBannerProvider {
            public function __construct(private \stdClass $capture)
            {
            }
            public function getRandomBannerHtml(string $viewerRole): ?string
            {
                $this->capture->role = $viewerRole;
                return null;
            }
        };
        $controller = new PageController($this->twig, $this->sectionRepo, $this->privacyPolicy, $this->sectionService, $this->unitStaffSectionService, $this->scoutYearService, $this->hooksWith(\Core\Module\HomeBannerProvider::class, $provider));

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        AuthSession::login(1, 'chief@test.be', 'chief');

        $controller->home(new Request('GET', '/', [], [], [], []), []);

        AuthSession::logout();
        $this->assertSame('chief', $capture->role);
    }

    public function testHomePageRendersNothingWhenProviderReturnsNull(): void
    {
        $provider = new class implements HomeBannerProvider {
            public function getRandomBannerHtml(string $viewerRole): ?string
            {
                return null;
            }
        };
        $controller = new PageController($this->twig, $this->sectionRepo, $this->privacyPolicy, $this->sectionService, $this->unitStaffSectionService, $this->scoutYearService, $this->hooksWith(\Core\Module\HomeBannerProvider::class, $provider));

        $request = new Request('GET', '/', [], [], [], []);
        $response = $controller->home($request, []);

        $this->assertStringNotContainsString('alert-info', $response->getBody());
    }

    public function testHomePageRendersNoNewsColumnWhenNoProviderWired(): void
    {
        $request = new Request('GET', '/', [], [], [], []);
        $response = $this->controller->home($request, []);

        $this->assertStringNotContainsString('Actualités', $response->getBody());
    }

    public function testHomePageRendersNewsColumnWhenProviderReturnsArticles(): void
    {
        $provider = new class implements HomeNewsProvider {
            /** @var string[] */
            public array $rolesAsked = [];

            public function getLatestVisibleArticles(int $limit, string $role): array
            {
                $this->rolesAsked[] = $role;

                return [
                    ['id' => 1, 'title' => 'Camp ete', 'summary' => 'Inscriptions ouvertes.', 'image_url' => '/files/42', 'created_at' => '2026-01-01 00:00:00'],
                ];
            }
        };
        $controller = new PageController($this->twig, $this->sectionRepo, $this->privacyPolicy, $this->sectionService, $this->unitStaffSectionService, $this->scoutYearService, $this->hooksWith(\Core\Module\HomeNewsProvider::class, $provider));

        $request = new Request('GET', '/', [], [], [], []);
        $response = $controller->home($request, []);

        $this->assertStringContainsString('Actualités', $response->getBody());
        $this->assertStringContainsString('Camp ete', $response->getBody());
        $this->assertStringContainsString('/news/1', $response->getBody());
        // The provider filters by role itself (a Service never reads
        // $_SESSION), so the controller has to hand it one.
        $this->assertSame(['public'], $provider->rolesAsked);
    }

    /** #1359: the summary of a news item is read whole on the home page, not cut on one line. */
    public function testHomePageShowsTheWholeSummaryOfANewsItem(): void
    {
        $provider = new class implements HomeNewsProvider {
            public function getLatestVisibleArticles(int $limit, string $role): array
            {
                return [[
                    'id' => 1,
                    'title' => 'Camp ete',
                    'summary' => str_repeat('Inscriptions ouvertes pour tous les enfants de la meute. ', 5) . 'DERNIER-MOT',
                    'image_url' => '/files/42',
                    'created_at' => '2026-01-01 00:00:00',
                ]];
            }
        };
        $controller = new PageController($this->twig, $this->sectionRepo, $this->privacyPolicy, $this->sectionService, $this->unitStaffSectionService, $this->scoutYearService, $this->hooksWith(\Core\Module\HomeNewsProvider::class, $provider));

        $body = $controller->home(new Request('GET', '/', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('DERNIER-MOT', $body);
        $this->assertDoesNotMatchRegularExpression('/<p class="[^"]*text-truncate[^"]*">[^<]*DERNIER-MOT/u', $body);
    }

    public function testHomePageRendersNoNewsColumnWhenProviderReturnsNoArticles(): void
    {
        $provider = new class implements HomeNewsProvider {
            public function getLatestVisibleArticles(int $limit, string $role): array
            {
                return [];
            }
        };
        $controller = new PageController($this->twig, $this->sectionRepo, $this->privacyPolicy, $this->sectionService, $this->unitStaffSectionService, $this->scoutYearService, $this->hooksWith(\Core\Module\HomeNewsProvider::class, $provider));

        $request = new Request('GET', '/', [], [], [], []);
        $response = $controller->home($request, []);

        $this->assertStringNotContainsString('Actualités', $response->getBody());
    }

    public function testContactPageRenders(): void
    {
        $request = new Request('GET', '/contact', [], [], [], []);
        $response = $this->controller->contact($request, []);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Contact', $response->getBody());
    }

    /**
     * Issue #355: the federation link comes from the register of external
     * sources, which the weekly check and the release gate watch, rather
     * than from a copy of the URL in the template.
     */
    public function testContactPageLinksTheFederationFromTheRegister(): void
    {
        $request = new Request('GET', '/contact', [], [], [], []);
        $response = $this->controller->contact($request, []);

        $this->assertStringContainsString(
            'href="' . \Core\ExternalSource\ExternalSources::FEDERATION_PAGE . '"',
            $response->getBody()
        );
    }

    public function testContactPageListsStaffDuMembersInACardLikeTheEmailBox(): void
    {
        $scoutYearId = $this->scoutYearService->getCurrentYear()['id'];
        $staffduSectionId = $this->unitStaffSectionService->ensureSection();
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        $this->pdo->prepare("INSERT INTO functions (desk_code, label, role) VALUES ('FN1', ?, 'admin')")->execute(["Chef d'Unité"]);
        $functionId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('D1')");
        $memberId = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, totem_encrypted) VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([$memberId, $scoutYearId, $encryption->encrypt('Jean', 'member_years.first_name'), $encryption->encrypt('Dupont', 'member_years.last_name'), $encryption->encrypt('Baloo', 'member_years.totem')]);
        $memberYearId = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare(
            'INSERT INTO member_functions (member_year_id, function_id, section_id, is_main_function) VALUES (?, ?, ?, 1)'
        );
        $stmt->execute([$memberYearId, $functionId, $staffduSectionId]);

        $request = new Request('GET', '/contact', [], [], [], []);
        $response = $this->controller->contact($request, []);
        $body = $response->getBody();

        // Same card structure (card / card-body / card-title) as the email
        // box further down the page.
        $this->assertMatchesRegularExpression(
            '/<div class="card mb-4">\s*<div class="card-body">\s*<h5 class="card-title">.*Staff d\'Unité/s',
            $body
        );
    }

    /**
     * Issue #372 — one person reads the same way on both pages.
     *
     * This card built « Prénom Nom (Totem) » by hand while every other
     * page that shows a totem beside a name goes through
     * `display_name_full`, which renders « Totem (Prénom Nom) ». Two
     * orders for one fact, and the hand-written one belonged to no shared
     * filter — so a change of convention would have left this card behind
     * with nothing anywhere to say so.
     *
     * **Asserted as an agreement, not as a literal order**, and that is
     * the point of the test rather than a detail of it. #372 leaves open
     * which of the two orders the site should settle on; the cheap fix
     * (this one) aligns the page on the filter, the other answer would
     * change the filter and every page already using it, and choosing
     * between them is a content decision the issue puts to the
     * maintainer. A test naming the order outright survives only one of
     * those answers. This one renders the filter for the very profile the
     * page was given and looks for that string on both pages, so it holds
     * under either — and still fails the moment one page stops going
     * through the shared filter, which is the defect.
     */
    public function testTheContactPageNamesAMemberTheSameWayTheSectionsPageDoes(): void
    {
        $scoutYearId = $this->scoutYearService->getCurrentYear()['id'];
        $staffduSectionId = $this->unitStaffSectionService->ensureSection();
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        $this->pdo->prepare("INSERT INTO functions (desk_code, label, role) VALUES ('FN2', ?, 'admin')")->execute(["Chef d'Unité"]);
        $functionId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('D3')");
        $memberId = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, totem_encrypted) VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $memberId,
            $scoutYearId,
            $encryption->encrypt('Marie', 'member_years.first_name'),
            $encryption->encrypt('Curie', 'member_years.last_name'),
            $encryption->encrypt('Aigle', 'member_years.totem'),
        ]);
        $memberYearId = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare(
            'INSERT INTO member_functions (member_year_id, function_id, section_id, is_main_function) VALUES (?, ?, ?, 1)'
        );
        $stmt->execute([$memberYearId, $functionId, $staffduSectionId]);

        // The convention itself, rendered for this exact profile rather
        // than spelled out here — see the docblock.
        $expected = $this->twig
            ->createTemplate('{{ member|display_name_full }}')
            ->render(['member' => $this->sectionService->hydrateMemberProfile($memberYearId)]);

        $sectionsBody = $this->renderSectionsPageWithResponsable()['body'];

        $request = new Request('GET', '/contact', [], [], [], []);
        $contactBody = $this->controller->contact($request, [])->getBody();

        $this->assertStringContainsString($expected, $sectionsBody);
        $this->assertStringContainsString(
            $expected,
            $contactBody,
            'the Staff d\'Unité card names a member its own way instead of through display_name_full (#372).'
        );
    }

    public function testSectionsPageRendersEmptyState(): void
    {
        $request = new Request('GET', '/sections', [], [], [], []);
        $response = $this->controller->sections($request, []);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('premier import', $response->getBody());
    }

    /**
     * Issue #473 — where to sew the insignia, linked ONCE at the top of
     * /sections: in the template, not under each branch, and not in the
     * per-section editable blocks. Two branches and two sections here, so
     * a link that slid into the loop would be counted twice.
     */
    public function testSectionsPageLinksTheInsigniaGuideOnceAboveTheBranches(): void
    {
        $this->pdo->exec("INSERT INTO age_branches (desk_code, label, sort_order) VALUES ('B1', 'Louveteaux', 1)");
        $firstBranch = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO age_branches (desk_code, label, sort_order) VALUES ('B2', 'Éclaireurs', 2)");
        $secondBranch = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO sections (age_branch_id, desk_code, name) VALUES ($firstBranch, 'L1', 'Meute')");
        $this->pdo->exec("INSERT INTO sections (age_branch_id, desk_code, name) VALUES ($secondBranch, 'E1', 'Troupe')");

        $body = $this->controller->sections(new Request('GET', '/sections', [], [], [], []), [])->getBody();

        $link = '<a href="' . \Core\ExternalSource\ExternalSources::INSIGNIA_PLACEMENT_PAGE
            . '" target="_blank" rel="noopener" class="insignia-placement-link">'
            . "Où coudre les insignes sur l'uniforme ?";
        $this->assertSame(1, substr_count($body, $link), 'The insignia guide is linked exactly once, from the register.');
        $this->assertSame(1, substr_count($body, \Core\ExternalSource\ExternalSources::INSIGNIA_PLACEMENT_PAGE));

        // At the top: before the first branch heading.
        $this->assertLessThan(strpos($body, 'Louveteaux'), strpos($body, $link));
        // The article, never the PDF behind it (an internal file id).
        $this->assertStringNotContainsString('lesscouts.be/api/file/', $body);
        // « insignes » on screen, never « badges » or « écussons ».
        $this->assertStringNotContainsStringIgnoringCase('écussons', strip_tags($body));
    }

    /**
     * And on the empty page too: the question comes before the first
     * import as much as before a family has an account.
     */
    public function testSectionsPageLinksTheInsigniaGuideEvenWithNoSectionYet(): void
    {
        $body = $this->controller->sections(new Request('GET', '/sections', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('premier import', $body);
        $this->assertSame(1, substr_count($body, \Core\ExternalSource\ExternalSources::INSIGNIA_PLACEMENT_PAGE));
    }

    /**
     * Issue #359 — a signed-in member sees « Totem (Prénom Nom) », the
     * display_name_full filter the member page already uses for this same
     * "responsable" field. A bare totem names nobody: a parent looking up
     * who runs their child's section has never heard it.
     */
    public function testSectionsPageNamesTheResponsableInFullToAMember(): void
    {
        ['body' => $body, 'section_id' => $sectionId, 'scout_year_id' => $scoutYearId, 'calls' => $calls]
            = $this->renderSectionsPageWithResponsable();

        $this->assertStringContainsString(
            TextNormalizerService::normalizeTotem('Aigle')
                . ' (' . TextNormalizerService::normalizeName('Marie')
                . ' ' . TextNormalizerService::normalizeName('Curie') . ')',
            $body
        );
        $this->assertContains([$sectionId, $scoutYearId], $calls);

        // Issue #359 — and an icon in front of it, like the e-mail line
        // just below in the same card. It was the one fact on that card
        // with nothing to mark it. Asserted on both audiences, since the
        // icon is the half of this change that does not depend on who is
        // looking.
        $this->assertStringContainsString(
            '<i class="bi bi-person" aria-hidden="true"></i> '
                . TextNormalizerService::normalizeTotem('Aigle'),
            $body
        );
    }

    /**
     * The other half, and the one with an RGPD line behind it.
     *
     * `/sections` is registered role_min 'public', and the site's own
     * privacy notice says the designated responsable's full name is shown
     * to the accounts linked to a member and « n'est jamais publique ».
     * So an anonymous visitor gets the totem alone — the surname must not
     * reach somebody who never signed in, search engines included.
     *
     * Asserted on the SURNAME rather than on the whole rendered string: a
     * future filter change that reorders the parts would still have to
     * keep "Curie" off this page, and only naming the surname says that.
     */
    public function testSectionsPageWithholdsTheResponsableSurnameFromThePublic(): void
    {
        $body = $this->renderSectionsPageWithResponsable(false)['body'];

        $this->assertStringNotContainsString(TextNormalizerService::normalizeName('Curie'), $body);
        $this->assertStringContainsString(TextNormalizerService::normalizeTotem('Aigle'), $body);

        // Issue #359 — and an icon in front of it, like the e-mail line
        // just below in the same card. It was the one fact on that card
        // with nothing to mark it. Asserted on both audiences, since the
        // icon is the half of this change that does not depend on who is
        // looking.
        $this->assertStringContainsString(
            '<i class="bi bi-person" aria-hidden="true"></i> '
                . TextNormalizerService::normalizeTotem('Aigle'),
            $body
        );
    }

    /**
     * The case the notice has to be honest about: a responsable with no
     * totem.
     *
     * `display_name` is `totem ?? firstName`, so the anonymous branch
     * does not render « nothing » when there is no totem — it renders
     * the first name. The surname is still withheld, which is the
     * guarantee that matters, but « n'y voit que le totem » would have
     * been a promise this page does not keep, and the coverage test next
     * door only reads the words. This is what makes them true.
     */
    public function testAResponsableWithNoTotemIsNamedByFirstNameAloneToThePublic(): void
    {
        $body = $this->renderSectionsPageWithResponsable(false, null)['body'];

        $this->assertStringContainsString(TextNormalizerService::normalizeName('Marie'), $body);
        $this->assertStringNotContainsString(TextNormalizerService::normalizeName('Curie'), $body);
    }

    /**
     * One section, one designated responsable — Marie Curie, totem
     * "Aigle" — rendered through the real provider hook.
     *
     * @param bool $authenticated what the page is told about its visitor,
     *        which is the whole question on this page: the responsable's
     *        surname is shown to a member and withheld from the public
     *        (RGPD notice, « n'est jamais publique »).
     * @param string|null $totem null for a responsable who has none — an
     *        adult chef often does. `totem_encrypted` is nullable and
     *        display_name falls back to the FIRST NAME rather than to
     *        nothing, so that case is what an anonymous visitor actually
     *        reads, and it has to be exercised rather than assumed.
     * @return array{body: string, section_id: int, scout_year_id: int, calls: array<int, array{0: int, 1: int}>}
     */
    private function renderSectionsPageWithResponsable(bool $authenticated = true, ?string $totem = 'Aigle'): array
    {
        $this->twig->addGlobal('is_authenticated', $authenticated);

        $this->pdo->exec("INSERT INTO age_branches (desk_code, label, sort_order) VALUES ('BRANCH', 'Branche Test', 1)");
        $branchId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO sections (age_branch_id, desk_code, name, email) VALUES ($branchId, 'SEC1', 'Section Test', 'sec1@example.com')");
        $sectionId = (int) $this->pdo->lastInsertId();

        $scoutYearId = $this->scoutYearService->getCurrentYear()['id'];
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('D2')");
        $memberId = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, totem_encrypted) VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $memberId,
            $scoutYearId,
            $encryption->encrypt('Marie', 'member_years.first_name'),
            $encryption->encrypt('Curie', 'member_years.last_name'),
            $totem !== null ? $encryption->encrypt($totem, 'member_years.totem') : null,
        ]);
        $memberYearId = (int) $this->pdo->lastInsertId();

        $profile = $this->sectionService->hydrateMemberProfile($memberYearId);

        $provider = new class($profile, $sectionId, $scoutYearId) implements SectionResponsableProvider {
            /** @var array<int, array{0: int, 1: int}> */
            public array $calls = [];

            public function __construct(
                private ?MemberProfile $profile,
                private int $expectedSectionId,
                private int $expectedScoutYearId
            ) {
            }

            public function getResponsable(int $sectionId, int $scoutYearId): ?MemberProfile
            {
                $this->calls[] = [$sectionId, $scoutYearId];
                if ($sectionId === $this->expectedSectionId && $scoutYearId === $this->expectedScoutYearId) {
                    return $this->profile;
                }
                return null;
            }

            public function getResponsables(array $sectionIds, int $scoutYearId): array
            {
                $byId = [];
                foreach ($sectionIds as $id) {
                    $byId[$id] = $this->getResponsable($id, $scoutYearId);
                }

                return $byId;
            }
        };

        $controller = new PageController(
            $this->twig, $this->sectionRepo, $this->privacyPolicy,
            $this->sectionService, $this->unitStaffSectionService, $this->scoutYearService, $this->hooksWith(\Core\Module\SectionResponsableProvider::class, $provider)
        );

        $request = new Request('GET', '/sections', [], [], [], []);
        $response = $controller->sections($request, []);

        $this->assertSame(200, $response->getStatusCode());

        return [
            'body' => $response->getBody(),
            'section_id' => $sectionId,
            'scout_year_id' => $scoutYearId,
            'calls' => $provider->calls,
        ];
    }

    public function testRgpdPageRenders(): void
    {
        $request = new Request('GET', '/rgpd', [], [], [], []);
        $response = $this->controller->rgpd($request, []);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Protection des données', $response->getBody());
    }

    /**
     * The document reader (issue #1431) shows the canonical notice from this
     * page — its marked block, which holds the rendered notice and nothing
     * of the page around it.
     */
    public function testRgpdPageMarksTheNoticeForTheDocumentReader(): void
    {
        $response = $this->controller->rgpd(new Request('GET', '/rgpd', [], [], [], []), []);

        $page = new \DOMDocument();
        @$page->loadHTML((string) $response->getBody());
        $marked = (new \DOMXPath($page))->query('//*[@data-document-reader-content]');

        $this->assertSame(1, $marked->length);
        $block = $marked->item(0);
        $this->assertInstanceOf(\DOMElement::class, $block);
        $this->assertSame('Protection des données', $block->getAttribute('data-document-reader-title'));
        $this->assertSame(1, (new \DOMXPath($page))->query('.//*[contains(@class, "rich-text")]', $block)->length);
        $this->assertNotSame('', trim($block->textContent), 'the notice itself, not an empty shell');
        $this->assertSame(0, (new \DOMXPath($page))->query('.//form|.//script|.//nav', $block)->length);
    }
    /**
     * A registry carrying exactly one hook — what the composition root
     * builds, reduced to the hook under test.
     *
     * @param class-string $hookInterface
     */
    private function hooksWith(string $hookInterface, object $implementation): HookRegistry
    {
        $hooks = new HookRegistry();
        $hooks->register($hookInterface, $implementation);
        return $hooks;
    }
}
