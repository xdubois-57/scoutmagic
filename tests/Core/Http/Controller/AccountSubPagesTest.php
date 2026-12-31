<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Http\Controller;

use Core\Http\Controller\AccountController;
use Core\Http\Request;
use Core\Http\Response;
use Core\Security\AuthenticatorAppService;
use Core\Security\AuthSession;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use Core\Security\WebAuthnCredentialRepository;
use Core\Security\WebAuthnService;
use Core\Signature\PersonalSignatureService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\TestTwig;

if (!defined('AUTHZ_SUPPORT_TEST')) {
    define('AUTHZ_SUPPORT_TEST', true);
}
require_once dirname(__DIR__, 4) . '/scripts/authz-support.php';

/**
 * « Mon compte » in sub-pages (issue #2261, decision D18): the rail each
 * page draws, where each card went, and the old addresses that still have
 * to lead to it.
 *
 * Rendered through the real controller and the real templates
 * (Tests\TestTwig), against the test database.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class AccountSubPagesTest extends TestCase
{
    /** The fragments links pointed at while « Mon compte » was one page (grep of the repository, #2261). */
    private const OLD_ANCHORS = ['account-passkeys', 'account-authenticator-app', 'account-notifications'];

    private const ACTIONS = [
        '/account' => 'index',
        '/account/security' => 'security',
        '/account/notifications' => 'notifications',
        '/account/preferences' => 'preferences',
    ];

    private \PDO $pdo;
    private EncryptionService $encryption;
    private UserAccountRepository $userRepo;
    private WebAuthnCredentialRepository $webAuthnRepo;
    private int $userId;
    /** The roles the connexion renforcée is required of (issue #2261). */
    private string $strongAuthRoles = '';

    protected function setUp(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            ini_set('session.use_cookies', '0');
            ini_set('session.cache_limiter', '');
            session_start();
        }
        $_SESSION = [];

        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->encryption = new EncryptionService(random_bytes(32), random_bytes(32));
        $this->userRepo = new UserAccountRepository($this->pdo, $this->encryption);
        $this->webAuthnRepo = new WebAuthnCredentialRepository($this->pdo);

        $account = $this->userRepo->create('parent@example.com');
        $this->userRepo->updateProfile($account->id, 'Claire', 'Dupont');
        $this->userId = $account->id;
        AuthSession::login($this->userId, 'parent@example.com', 'identified');
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    private function signatures(): PersonalSignatureService
    {
        return new PersonalSignatureService(
            new \Core\Signature\PersonalSignatureRepository($this->pdo, $this->encryption),
            new \Core\Journal\JournalService(new \Core\Journal\JournalRepository($this->pdo))
        );
    }

    private function page(string $path, string $role = 'identified', ?PersonalSignatureService $signatures = null): string
    {
        $twig = TestTwig::create([], ['param' => fn (string $key): string => 'Test Unité']);
        $twig->addGlobal('is_authenticated', true);
        $twig->addGlobal('config_mode', false);
        $twig->addGlobal('cookie_consent_given', true);
        $twig->addGlobal('current_user_role', $role);
        $twig->addGlobal('current_user_email', 'parent@example.com');
        $twig->addGlobal('current_path', $path);
        $twig->addGlobal('vapid_public_key', 'test');

        $controller = new AccountController(
            $twig,
            $this->userRepo,
            $this->webAuthnRepo,
            new WebAuthnService($this->webAuthnRepo, $this->userRepo, 'localhost', 'Test Scout', 'https://localhost'),
            null,
            null,
            $signatures ?? $this->signatures()
        );
        // Wired over the test database: with no app saved, the card offers
        // « Configurer ».
        $connection = $this->createStub(\Core\Database\Connection::class);
        $connection->method('getPdo')->willReturn($this->pdo);
        $controller->setAuthenticatorApps(new AuthenticatorAppService(
            new \Core\Security\AuthenticatorAppRepository($this->pdo, $this->encryption),
            new \Core\Security\LoginThrottler($connection, $this->encryption),
            $this->encryption,
            'Test Unité'
        ));
        $controller->setStrongAuth(new \Core\Security\StrongAuthPolicy(
            new \Core\Security\StrongAuthRepository($this->pdo),
            fn(): string => $this->strongAuthRoles
        ));
        $action = self::ACTIONS[$path];
        $response = $controller->$action(new Request('GET', $path, [], [], [], []), []);
        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame(200, $response->getStatusCode(), $path);

        return $response->getBody();
    }

    /**
     * The rail's tabs, in order, as label => address, and the one marked as
     * the current page.
     *
     * @return array{tabs: array<string, string>, current: list<string>}
     */
    private static function rail(string $html): array
    {
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
        $xpath = new \DOMXPath($dom);
        $tabs = [];
        $current = [];
        foreach ($xpath->query('//nav[@id="account-page-picker"]//a') ?: [] as $link) {
            \assert($link instanceof \DOMElement);
            $tabs[trim($link->textContent)] = $link->getAttribute('href');
            if ($link->getAttribute('aria-current') === 'page') {
                $current[] = $link->getAttribute('href');
            }
        }

        return ['tabs' => $tabs, 'current' => $current];
    }

    public function testAParentSeesFourSubPagesOnEachOfThem(): void
    {
        foreach (array_keys(self::ACTIONS) as $path) {
            $rail = self::rail($this->page($path));

            $this->assertSame([
                'Profil' => '/account',
                'Sécurité' => '/account/security',
                'Notifications' => '/account/notifications',
                'Préférences' => '/account/preferences',
            ], $rail['tabs'], $path);
            $this->assertSame([$path], $rail['current'], 'exactly the page being read is selected');
        }
    }

    public function testTheSignatureTabIsOfferedToAnAccountThatKeepsOne(): void
    {
        $signatures = $this->signatures();
        $image = imagecreatetruecolor(10, 10);
        ob_start();
        imagepng($image);
        $signatures->save(
            $this->userId,
            \Core\Signature\SignatureImage::fromBytes((string) ob_get_clean()),
            new \DateTimeImmutable()
        );

        $tabs = self::rail($this->page('/account', 'identified', $signatures))['tabs'];

        $this->assertSame(
            ['Profil', 'Sécurité', 'Notifications', 'Signature', 'Préférences'],
            array_keys($tabs)
        );
        $this->assertSame('/account/signature', $tabs['Signature']);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function roles(): iterable
    {
        yield 'parent' => ['identified', false];
        yield 'intendant' => ['intendant', false];
        yield 'animateur' => ['chief', false];
        yield "staff d'unité" => ['admin', true];
        yield 'superadmin' => ['superadmin', true];
    }

    /**
     * « Carnet d'adresses » is for unit staff and the super-admin only — the
     * same floor as its route (`admin`), which stays the boundary.
     */
    #[DataProvider('roles')]
    public function testTheAddressBookTabIsForUnitStaffAndSuperAdminOnly(string $role, bool $offered): void
    {
        $tabs = self::rail($this->page('/account/security', $role))['tabs'];

        $this->assertSame($offered, isset($tabs["Carnet d'adresses"]), $role);
        if ($offered) {
            $this->assertSame('/account/devices', $tabs["Carnet d'adresses"]);
            $this->assertSame(
                ['Profil', 'Sécurité', 'Notifications', "Carnet d'adresses", 'Préférences'],
                array_keys($tabs)
            );
        }
    }

    /**
     * The fragment→address map of public/assets/js/account-anchors.js, read
     * from the file the browser runs.
     *
     * @return array<string, string>
     */
    private static function movedAnchors(): array
    {
        $source = (string) file_get_contents(dirname(__DIR__, 4) . '/public/assets/js/account-anchors.js');
        preg_match_all("#'([a-z-]+)':\\s*'(/account/[a-z]+)\\#([a-z-]+)'#", $source, $matches, PREG_SET_ORDER);
        $map = [];
        foreach ($matches as [, $fragment, $path, $target]) {
            self::assertSame($fragment, $target, 'the fragment is kept on its new page');
            $map[$fragment] = $path;
        }

        return $map;
    }

    /**
     * Every old anchor leads to its sub-page: the Profil page, where the
     * old address lands, loads the script that forwards it, and the page
     * it is forwarded to carries the element the fragment names.
     */
    public function testEachOldAnchorReachesTheSubPageThatHoldsItsCard(): void
    {
        $map = self::movedAnchors();
        $this->assertSame(self::OLD_ANCHORS, array_keys($map), 'every known old anchor is forwarded');
        $this->assertSame('/account/security', $map['account-passkeys']);
        $this->assertSame('/account/security', $map['account-authenticator-app']);
        $this->assertSame('/account/notifications', $map['account-notifications']);

        $profile = $this->page('/account');
        $this->assertStringContainsString('src="/assets/js/account-anchors.js', $profile);

        foreach ($map as $fragment => $path) {
            $this->assertStringNotContainsString('id="' . $fragment . '"', $profile, "{$fragment} left /account");
            $this->assertStringContainsString('id="' . $fragment . '"', $this->page($path), "{$fragment} on {$path}");
        }
    }

    /** No template still links to an old « Mon compte » fragment. */
    public function testNoTemplateLinksToAnOldAnchorAnyMore(): void
    {
        $root = dirname(__DIR__, 4);
        $offenders = [];
        foreach (['/core/View/templates', '/modules'] as $dir) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . $dir));
            foreach ($files as $file) {
                $path = (string) $file;
                if (str_ends_with($path, '.twig') && str_contains((string) file_get_contents($path), 'href="/account#')) {
                    $offenders[] = substr($path, strlen($root) + 1);
                }
            }
        }

        $this->assertSame([], $offenders);
    }

    /** Sécurité: the cards of decision D19, as far as they exist, in its order. */
    public function testTheSecurityPageCarriesItsCardsInOrder(): void
    {
        $html = $this->page('/account/security');

        preg_match_all('#<h2 class="h5[^"]*">([^<]+)</h2>#u', $html, $headings);
        $this->assertSame(
            [
                'Connexion renforcée',
                'Mot de passe',
                "Application d'authentification",
                'Clés numériques',
                'Déconnecter partout',
            ],
            array_map('trim', $headings[1])
        );
        $this->assertStringContainsString('action="/account/password"', $html);
        $this->assertStringContainsString('action="/account/sign-out-everywhere"', $html);
        $this->assertStringContainsString('src="/assets/js/account-passkeys.js', $html);
        $this->assertStringContainsString('Recommandé', $html, 'D19: the keys are the recommended way in.');
    }

    /** Off, a piece missing: the switch opens « Protégez votre compte ». */
    public function testTheSwitchOpensTheAssistantWhileAPieceIsMissing(): void
    {
        $card = self::strongAuthCard($this->page('/account/security'));

        $this->assertStringContainsString('method="get" action="/account/strong-auth"', $card);
        // Off: no `checked` attribute, and the switch says so (Web:S6807).
        $this->assertDoesNotMatchRegularExpression('#\schecked[\s>]#', $card);
        $this->assertStringContainsString('aria-checked="false"', $card);
    }

    /** Off, both pieces there: the switch turns it on in one POST. */
    public function testTheSwitchTurnsItOnWhenNothingIsMissing(): void
    {
        $this->givePasswordAndApp();

        $card = self::strongAuthCard($this->page('/account/security'));

        $this->assertStringContainsString('action="/account/strong-auth/enable"', $card);
    }

    /** On by choice: turning it off asks first, and the app cannot be removed (D8). */
    public function testOnByChoiceTheSwitchAsksBeforeTurningItOff(): void
    {
        $this->givePasswordAndApp();
        (new \Core\Security\StrongAuthRepository($this->pdo))->choose($this->userId, new \DateTimeImmutable());

        $html = $this->page('/account/security');
        $card = self::strongAuthCard($html);

        $this->assertStringContainsString('action="/account/strong-auth/disable"', $card);
        $this->assertStringContainsString('data-confirm-title="Désactiver la connexion renforcée ?"', $card);
        $this->assertMatchesRegularExpression('#\schecked[\s>]#', $card);
        $this->assertStringContainsString('aria-checked="true"', $card);
        $this->assertStringNotContainsString('action="/account/authenticator-app/delete"', $html);
        $this->assertStringContainsString('Nécessaire à la connexion renforcée', $html);
    }

    /** Required by the role: ticked, greyed, and why — no form to turn it off. */
    public function testRequiredTheSwitchIsGreyedWithTheReason(): void
    {
        $this->strongAuthRoles = 'identified';

        $card = self::strongAuthCard($this->page('/account/security'));

        $this->assertMatchesRegularExpression('#role="switch"[^>]*checked disabled#', $card);
        $this->assertStringContainsString('Exigée par l&#039;unité pour les membres et parents.', $card);
        $this->assertStringNotContainsString('<form', $card);
    }

    /** What the card says of the e-mail link follows the state: off, on and incomplete, enforced. */
    public function testTheCardSaysWhatBecomesOfTheLinkInEachState(): void
    {
        $this->assertStringContainsString(
            'Une fois activée',
            self::strongAuthCard($this->page('/account/security'))
        );

        $choices = new \Core\Security\StrongAuthRepository($this->pdo);
        $choices->choose($this->userId, new \DateTimeImmutable());
        $this->assertStringContainsString(
            'Le lien de connexion par e-mail fonctionne encore',
            self::strongAuthCard($this->page('/account/security'))
        );

        $this->givePasswordAndApp();
        $html = $this->page('/account/security');
        $this->assertStringContainsString('ne fonctionne plus pour votre compte', self::strongAuthCard($html));
        // « Déconnecter partout » takes the app too, and says what is left to redo.
        $this->assertStringContainsString('La connexion renforcée est à configurer de nouveau ensuite', $html);
    }

    private function givePasswordAndApp(): void
    {
        $this->pdo->prepare('UPDATE user_accounts SET password_hash = ? WHERE id = ?')
            ->execute([password_hash('Synthetique-2026!', PASSWORD_DEFAULT), $this->userId]);
        (new \Core\Security\AuthenticatorAppRepository($this->pdo, $this->encryption))
            ->save($this->userId, random_bytes(\Core\Security\Totp::SECRET_BYTES), 1);
    }

    private static function strongAuthCard(string $html): string
    {
        $start = strpos($html, 'id="account-strong-auth"');
        self::assertNotFalse($start, 'The card is on the page.');
        $end = strpos($html, 'id="account-password"', $start) ?: strpos($html, '<h2 class="h5 mb-3">Mot de passe', $start);

        return substr($html, $start, ($end ?: strlen($html)) - $start);
    }

    /** Notifications opens on what reaches the account, chosen on /notifications/preferences. */
    public function testTheNotificationsPageStartsWithWhatYouReceive(): void
    {
        $html = $this->page('/account/notifications');

        preg_match_all('#<h2 class="h5[^"]*">([^<]+)</h2>#u', $html, $headings);
        $this->assertSame(['Ce que vous recevez', 'Notifications'], array_map('trim', $headings[1]));
        $this->assertMatchesRegularExpression(
            '#<a href="/notifications/preferences" class="btn[^"]*">\s*<i class="bi bi-sliders[^"]*" aria-hidden="true"></i>#',
            $html
        );
        $this->assertStringContainsString('id="push-toggle"', $html);
        $this->assertStringContainsString('src="/assets/js/push-notifications.js', $html);
    }

    /** Profil keeps the photo and the name; Préférences the tips and the cookies. */
    public function testTheOtherCardsAreWhereTheyMoved(): void
    {
        $profile = $this->page('/account');
        preg_match_all('#<h2 class="h5[^"]*">([^<]+)</h2>#u', $profile, $headings);
        $this->assertSame(['Photo', 'Profil'], array_map('trim', $headings[1]));
        $this->assertStringContainsString('action="/account/profile"', $profile);

        $preferences = $this->page('/account/preferences');
        $this->assertStringContainsString('Préférences cookies', $preferences);
        $this->assertStringContainsString('href="/cookies"', $preferences);
    }

    /**
     * RBAC boundary: each sub-page is `identified`, the lowest signed-in
     * floor — the route declares it, and a visitor with no session who
     * reaches the action anyway is sent to the login page.
     */
    public function testEverySubPageIsForASignedInAccountOnly(): void
    {
        $floors = [];
        foreach (\authzCoreRoutes() as $route) {
            if ($route['method'] === 'GET' && str_starts_with($route['path'], '/account')) {
                $floors[$route['path']] = $route['role_min'];
            }
        }
        foreach (array_keys(self::ACTIONS) as $path) {
            $this->assertSame('identified', $floors[$path] ?? null, $path);
        }
        $this->assertSame('admin', $floors['/account/devices'] ?? null);
        $this->assertSame('identified', $floors['/account/signature'] ?? null);

        AuthSession::logout();
        $_SESSION = [];
        $controller = new AccountController(
            TestTwig::create(),
            $this->userRepo,
            $this->webAuthnRepo,
            new WebAuthnService($this->webAuthnRepo, $this->userRepo, 'localhost', 'Test Scout', 'https://localhost')
        );
        foreach (self::ACTIONS as $path => $action) {
            $response = $controller->$action(new Request('GET', $path, [], [], [], []), []);
            $this->assertSame(302, $response->getStatusCode(), $path);
            $this->assertSame('/login', $response->getHeaders()['Location'] ?? null, $path);
        }
    }
}
