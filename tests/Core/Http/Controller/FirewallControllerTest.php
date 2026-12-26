<?php

declare(strict_types=1);

namespace Tests\Core\Http\Controller;

use Core\Config\AppConfig;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Http\Controller\FirewallController;
use Core\Http\FlashMessage;
use Core\Http\FrontController;
use Core\Http\Request;
use Core\Http\Response;
use Core\Http\Router;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Security\AuthSession;
use Core\Security\Firewall\Firewall;
use Core\Security\Firewall\FirewallAllowlist;
use Core\Security\Firewall\FirewallCounterRepository;
use Core\Security\Firewall\FirewallMode;
use Core\Security\Firewall\FirewallModeSwitch;
use Core\Security\Firewall\FirewallOverview;
use Core\Security\Firewall\FirewallSettings;
use Core\Security\Firewall\FirewallTier;
use Core\Security\Firewall\SourceLedger;
use Core\Security\Role;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Core\Security\Firewall\FirewallHarness;
use Tests\DatabaseTestHelper;
use Tests\TestTwig;
use Twig\Environment;

if (!defined('AUTHZ_SUPPORT_TEST')) {
    define('AUTHZ_SUPPORT_TEST', true);
}
require_once dirname(__DIR__, 4) . '/scripts/authz-support.php';

/**
 * Configuration › Maintenance › Pare-feu (#2108), over the real firewall:
 * what the page shows is what the scans it recognised left behind.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class FirewallControllerTest extends TestCase
{
    private const PAGE = '/config/maintenance/pare-feu';
    private const TOKEN = 'known-token';

    private FirewallHarness $harness;
    private mixed $remoteAddress;

    protected function setUp(): void
    {
        $this->remoteAddress = $_SERVER['REMOTE_ADDR'] ?? null;
        if (session_status() !== PHP_SESSION_ACTIVE) {
            ini_set('session.use_cookies', '0');
            ini_set('session.cache_limiter', '');
            session_start();
        }
        $this->harness = new FirewallHarness(DatabaseTestHelper::createTestDatabase());
        $this->signIn('superadmin');
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        if ($this->remoteAddress === null) {
            unset($_SERVER['REMOTE_ADDR']);
        } else {
            $_SERVER['REMOTE_ADDR'] = $this->remoteAddress;
        }
    }

    // ————— Who may —————

    /** @return iterable<string, array{string, string}> */
    public static function routes(): iterable
    {
        yield 'the page' => ['GET', self::PAGE];
        yield 'the mode' => ['POST', self::PAGE . '/mode'];
        yield 'lifting' => ['POST', self::PAGE . '/lever'];
        yield 'adding' => ['POST', self::PAGE . '/adresses/ajouter'];
        yield 'removing' => ['POST', self::PAGE . '/adresses/retirer'];
    }

    #[DataProvider('routes')]
    public function testOnlyASuperAdministratorGetsThrough(string $method, string $path): void
    {
        foreach (Role::cases() as $role) {
            $this->signIn($role->value);
            $status = $this->handle($method, $path, ['_csrf_token' => self::TOKEN])->getStatusCode();
            if ($role === Role::SUPERADMIN) {
                $this->assertSame($method === 'GET' ? 200 : 302, $status, $role->value);
            } else {
                $this->assertSame(403, $status, $role->value);
            }
        }
    }

    #[DataProvider('routes')]
    public function testAVisitorIsSentToTheLoginPage(string $method, string $path): void
    {
        $_SESSION = ['_csrf_token' => self::TOKEN];

        $response = $this->handle($method, $path, ['_csrf_token' => self::TOKEN]);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/login', $response->getHeaders()['Location']);
    }

    public function testNothingChangesWithoutTheToken(): void
    {
        $this->post('/adresses/ajouter', ['range' => '192.0.2.15']);
        $this->harness->scan();

        foreach (
            [
                ['/mode', ['mode' => 'off']],
                ['/lever', ['source' => $this->hash(FirewallHarness::VISITOR)]],
                ['/adresses/ajouter', ['range' => '192.0.2.16']],
                ['/adresses/retirer', ['range' => '192.0.2.15']],
            ] as [$path, $body]
        ) {
            FlashMessage::get();
            $response = $this->handle('POST', self::PAGE . $path, $body + ['_csrf_token' => 'wrong']);
            $this->assertSame(302, $response->getStatusCode());
            $this->assertSame('error', FlashMessage::get()['type'] ?? null, $path);
        }

        $this->assertSame(FirewallMode::Active, $this->harness->firewallSettings->mode());
        $this->assertSame(['192.0.2.15'], $this->ranges());
        $this->assertSame(FirewallTier::Check, $this->harness->source()?->tier);
    }

    /** A change nobody could trace is not made. */
    public function testNothingChangesWhenItsJournalLineCannotBeWritten(): void
    {
        $this->post('/adresses/ajouter', ['range' => '192.0.2.15']);
        $this->harness->scan();
        $this->harness->firewallSettings->setMode(FirewallMode::Observe);
        $this->harness->pdo->exec(
            "CREATE TRIGGER journal_down BEFORE INSERT ON event_log BEGIN SELECT RAISE(ABORT, 'journal down'); END"
        );
        $source = $this->harness->source();
        $this->assertSame(FirewallTier::Check, $source?->tier);

        foreach (
            [
                ['/mode', ['mode' => 'active']],
                ['/lever', ['source' => $this->hash(FirewallHarness::VISITOR)]],
                ['/adresses/ajouter', ['range' => FirewallHarness::VISITOR]],
                ['/adresses/retirer', ['range' => '192.0.2.15']],
            ] as [$path, $body]
        ) {
            try {
                $this->post($path, $body);
                $this->fail($path . ' went through');
            } catch (\PDOException $e) {
                $this->assertStringContainsString('journal down', $e->getMessage());
            }
            // Through the same settings, cache included, and what is stored.
            $this->assertSame(FirewallMode::Observe, $this->harness->firewallSettings->mode(), $path);
            $this->assertSame(['192.0.2.15'], $this->ranges(), $path);
            $this->assertEquals($source, $this->harness->source(), $path);
            $this->assertSame(0, $this->harness->count(FirewallCounterRepository::LIFTED), $path);
        }
    }

    // ————— The mode —————

    public function testGoingActiveForgetsWhatWasOnlyObserved(): void
    {
        $this->harness->firewallSettings->setMode(FirewallMode::Observe);
        $this->harness->scan();
        $this->assertSame(1, $this->harness->source()?->offenceCount);

        $this->post('/mode', ['mode' => 'active']);

        $this->assertSame(FirewallMode::Active, $this->harness->firewallSettings->mode());
        $this->assertSame(0, $this->harness->source()?->offenceCount);
        $event = $this->journal()->findLatestEvent('core', 'firewall_mode_changed');
        $this->assertNotNull($event);
        $this->assertSame(
            ['mode' => 'active', 'previous' => 'observe'],
            json_decode((string) $event['context'], true)
        );
    }

    public function testAnUnknownModeOrTheSameOneChangesNothing(): void
    {
        $this->post('/mode', ['mode' => 'agressif']);
        $this->assertSame('error', FlashMessage::get()['type'] ?? null);
        $this->post('/mode', ['mode' => ['off']]);
        $this->post('/mode', ['mode' => 'active']);

        $this->assertSame(FirewallMode::Active, $this->harness->firewallSettings->mode());
        $this->assertNull($this->journal()->findLatestEvent('core', 'firewall_mode_changed'));
    }

    public function testEachModeShowsItsOwnPage(): void
    {
        $this->harness->scan();

        $active = $this->page();
        $this->assertStringNotContainsString('id="firewall-state"', $active);
        $this->assertStringContainsString('Sources freinées en ce moment', $active);
        $this->assertStringContainsString('Requêtes suspectes repérées.', $active);

        $this->harness->firewallSettings->setMode(FirewallMode::Observe);
        $observe = $this->page();
        $this->assertStringContainsString('<strong>Mode observation.</strong>', $observe);
        $this->assertStringContainsString('Requêtes suspectes repérées.', $observe);
        $this->assertStringContainsString('Sources qui seraient freinées', $observe);
        $this->assertStringNotContainsString(self::PAGE . '/lever', $observe, 'nothing is held back: nothing to lift');

        $this->harness->firewallSettings->setMode(FirewallMode::Off);
        $off = $this->page();
        $this->assertStringContainsString('<strong>Pare-feu désactivé.</strong>', $off);
        foreach (['firewall-week', 'firewall-held-back', 'firewall-allowlist'] as $card) {
            $this->assertStringNotContainsString('id="' . $card . '"', $off);
        }
    }

    // ————— The figures and the sources —————

    public function testTheFiguresAndTheSourcesAreThoseOfTheFirewall(): void
    {
        $this->harness->scan();
        $this->harness->scan('2001:db8:1:2::7');
        $this->harness->send('/photos', ['f' => '../../../../etc/passwd'], address: '198.51.100.4');
        $this->harness->send('/photos', ['f' => '../../../../etc/passwd'], address: '198.51.100.4');

        $week = $this->overview()->week($this->harness->now);
        $this->assertSame([4, 2, 0, 3], [$week->probes, $week->parameters, $week->bursts, $week->sources]);
        $this->assertSame(6, $this->overview()->requestsThisWeek($this->harness->now));

        $page = $this->page();
        $this->assertStringContainsString('>203.0.113.9</span>', $page, 'read back from the journal');
        $this->assertStringContainsString('>2001:db8:1:2::/64</span>', $page, 'an IPv6 source is its /64');
        $this->assertStringNotContainsString('2001:db8:1:2::7', $page);
        $this->assertStringContainsString('(traversée de chemin)', $page);
        $this->assertStringContainsString('<strong>3 sources</strong>', $page);
        $this->assertStringContainsString('<span class="badge text-bg-secondary">3</span>', $page);
        $this->assertSame(3, substr_count($page, 'title="Lever le blocage"'));
    }

    public function testASecondScanSaysWhichSeriesItIs(): void
    {
        $this->harness->scan();
        $this->harness->advance('+20 minutes');
        $this->harness->scan();

        $line = $this->overview()->heldBack($this->harness->now)[0];
        $this->assertSame(2, $line->series);
        $this->assertSame('Bloquée 1 h', $line->tierLabel);
        $this->assertStringContainsString('2<sup>e</sup> série de sondes', $this->page());
    }

    public function testASourceWhoseJournalLineIsGoneIsStillShownAndCanBeLifted(): void
    {
        $this->harness->scan();
        $this->harness->pdo->prepare('DELETE FROM event_log')->execute();

        $page = $this->page();
        $this->assertStringContainsString('plus au journal', $page);
        $this->assertStringContainsString('value="' . $this->hash(FirewallHarness::VISITOR) . '"', $page);
    }

    public function testASourceThatAlsoSignedInIsPointedOutBeforeGoingActive(): void
    {
        $this->harness->firewallSettings->setMode(FirewallMode::Observe);
        $this->harness->scan();
        $this->assertStringContainsString("Aucune ne s'est ensuite connectée au site.", $this->text($this->page()));

        $_SERVER['REMOTE_ADDR'] = FirewallHarness::VISITOR;
        (new JournalService($this->journal()))->log('core', 'login_success', 'security', 'Connexion');

        $this->assertStringContainsString('aussi servi à une connexion au site', $this->text($this->page()));
        $this->assertSame(1, $this->overview()->week($this->harness->now)->signedInSources);
    }

    /** In Active mode it may be the superadmin's own connection: its line says so, and no other. */
    public function testAHeldBackSourceThatAlsoSignedInIsMarked(): void
    {
        $this->harness->scan();
        $this->harness->scan('198.51.100.4');
        $this->assertStringNotContainsString('A aussi servi à une connexion au site', $this->page());

        $_SERVER['REMOTE_ADDR'] = FirewallHarness::VISITOR;
        (new JournalService($this->journal()))->log('core', 'login_success', 'security', 'Connexion');

        $marked = [];
        foreach ($this->overview()->heldBack($this->harness->now) as $source) {
            $marked[$source->address] = $source->hasSignedIn;
        }
        $this->assertSame(true, $marked[FirewallHarness::VISITOR]);
        $this->assertSame(false, $marked['198.51.100.4']);
        $this->assertSame(1, substr_count($this->page(), 'A aussi servi à une connexion au site'));
    }

    public function testWhatSaysItComesFromAnotherSiteIsAFigureApart(): void
    {
        $this->harness->server = ['HTTP_REFERER' => 'https://ailleurs.example/', 'HTTP_HOST' => 'unite.example'];
        $this->harness->scan();

        $week = $this->overview()->week($this->harness->now);
        $this->assertSame([2, 0, 0], [$week->foreign, $week->probes, $week->sources]);
        $this->assertSame(0, $this->overview()->requestsThisWeek($this->harness->now));
        $said = "Non comptées ici : 2 requêtes suspectes qui se disent venues d'un autre site.";
        $this->assertStringContainsString($said, $this->text($this->page()));
        $this->harness->firewallSettings->setMode(FirewallMode::Observe);
        $this->assertStringContainsString($said, $this->text($this->page()));
    }

    /** Before the switch, not after: then it is too late to be told. */
    public function testTheSuperadminIsWarnedAboutTheirOwnConnectionBeforeGoingActive(): void
    {
        foreach ([FirewallMode::Off, FirewallMode::Observe] as $mode) {
            $this->harness->firewallSettings->setMode($mode);
            $this->assertStringContainsString('id="firewall-active-warning"', $this->page());
        }
        $this->harness->firewallSettings->setMode(FirewallMode::Active);
        $this->assertStringNotContainsString('id="firewall-active-warning"', $this->page());
    }

    // ————— Lifting —————

    public function testLiftingForgetsTheOffencesAndIsJournalled(): void
    {
        $this->harness->scan();

        $response = $this->post('/lever', ['source' => $this->hash(FirewallHarness::VISITOR)]);

        $this->assertSame(self::PAGE . '#firewall-held-back', $response->getHeaders()['Location']);
        $this->assertSame(FirewallTier::None, $this->harness->source()?->tier);
        $this->assertSame(0, $this->harness->source()?->offenceCount);
        $this->assertSame(1, $this->harness->count(FirewallCounterRepository::LIFTED));
        $event = $this->journal()->findLatestEvent('core', 'firewall_source_lifted');
        $this->assertNotNull($event);
        $this->assertStringNotContainsString(FirewallHarness::VISITOR, $event['description'] . $event['context']);
        $this->assertStringContainsString('1 blocage levé à la main', $this->text($this->page()));
    }

    public function testLiftingWhatIsNotHeldBackSaysSo(): void
    {
        $this->post('/lever', ['source' => 'anything']);

        $this->assertSame('warning', FlashMessage::get()['type'] ?? null);
        $this->assertSame(0, $this->harness->count(FirewallCounterRepository::LIFTED));
    }

    // ————— « Jamais freinées » —————

    /** @return iterable<string, array{string, string}> */
    public static function acceptedRanges(): iterable
    {
        yield 'an IPv4' => ['192.0.2.15', '192.0.2.15'];
        yield 'an IPv4 block, host bits dropped' => [' 192.0.2.15/24 ', '192.0.2.0/24'];
        yield 'an IPv6' => ['2001:DB8::1', '2001:db8::1'];
        yield 'an IPv6 block' => ['2001:db8:aa::/48', '2001:db8:aa::/48'];
    }

    #[DataProvider('acceptedRanges')]
    public function testAnAddressOrABlockIsAddedAsStored(string $typed, string $stored): void
    {
        $this->post('/adresses/ajouter', ['range' => $typed, 'note' => "  Local <b>scout</b>\n"]);

        $this->assertSame([$stored], $this->ranges());
        $page = $this->page();
        $this->assertStringContainsString('— Local &lt;b&gt;scout&lt;/b&gt;', $page);
        $this->assertStringContainsString('aria-label="Retirer ' . $stored . '"', $page);
        $event = $this->journal()->findLatestEvent('core', 'firewall_allowlist_added');
        $this->assertNotNull($event);
        $this->assertStringNotContainsString($stored, $event['description'] . $event['context']);
    }

    /** @return iterable<string, array{string}> */
    public static function refusedRanges(): iterable
    {
        $refused = [
            '', 'chez moi', '192.0.2', '192.0.2.300', '192.0.2.0/33', '192.0.2.0/', '192.0.2.0/24/8',
            '2001:db8::/129', '2001:db8:::1', '192.0.2.0/-1', '0.0.0.0/0', '192.0.0.0/7', '::/0', '2001::/15',
        ];
        foreach ($refused as $range) {
            yield 'refused: ' . $range => [$range];
        }
    }

    #[DataProvider('refusedRanges')]
    public function testAnInvalidOrSprawlingBlockIsRefused(string $typed): void
    {
        $this->post('/adresses/ajouter', ['range' => $typed]);

        $this->assertSame([], $this->ranges());
        $this->assertSame('error', FlashMessage::get()['type'] ?? null);
    }

    public function testTheSameBlockIsNotAddedTwiceAndTheListHasAnEnd(): void
    {
        $this->post('/adresses/ajouter', ['range' => '192.0.2.0/24']);
        $this->post('/adresses/ajouter', ['range' => '192.0.2.77/24']);
        $this->assertSame(['192.0.2.0/24'], $this->ranges());

        for ($i = 1; $i <= FirewallAllowlist::MAX_ENTRIES; $i++) {
            $this->post('/adresses/ajouter', ['range' => '198.51.100.' . $i, 'note' => str_repeat('é', 200)]);
        }
        $entries = $this->harness->firewallSettings->allowlist();
        $this->assertCount(FirewallAllowlist::MAX_ENTRIES, $entries);
        $this->assertSame(FirewallAllowlist::NOTE_MAX, mb_strlen($entries[1]['note']));
    }

    public function testAddingAnAddressAlsoLiftsWhatHeldItBack(): void
    {
        $this->harness->scan();
        $this->harness->scan('198.51.100.4');

        $this->post('/adresses/ajouter', ['range' => '203.0.113.0/24', 'note' => 'Local']);

        $this->assertSame(FirewallTier::None, $this->harness->source()?->tier);
        $this->assertSame(FirewallTier::Check, $this->harness->source('198.51.100.4')?->tier);
        $this->assertNull($this->harness->send('/wp-login.php'), 'no longer examined');
    }

    /** @return iterable<string, array{string, string}> */
    public static function exemptions(): iterable
    {
        yield 'an IPv4 address' => ['203.0.113.9', '203.0.113.9'];
        yield 'an IPv6 address' => ['2001:db8:1:2::7', '2001:db8:1:2::7'];
        yield 'another address of the same /64' => ['2001:db8:1:2::7', '2001:db8:1:2::8'];
        yield 'the /64' => ['2001:db8:1:2::7', '2001:db8:1:2::/64'];
    }

    #[DataProvider('exemptions')]
    public function testAnExactEntryLiftsItsSourceWithoutTheJournal(string $visitor, string $range): void
    {
        $this->harness->scan($visitor);
        $this->harness->scan('198.51.100.4');
        $this->harness->pdo->prepare('DELETE FROM event_log')->execute();

        $this->post('/adresses/ajouter', ['range' => $range]);

        $this->assertSame(FirewallTier::None, $this->harness->source($visitor)?->tier);
        $this->assertSame(FirewallTier::Check, $this->harness->source('198.51.100.4')?->tier);
    }

    public function testAnEntryIsTakenOut(): void
    {
        $this->post('/adresses/ajouter', ['range' => '192.0.2.15']);
        $this->post('/adresses/ajouter', ['range' => '2001:db8::/48']);

        $this->post('/adresses/retirer', ['range' => '192.0.2.15']);
        $this->assertSame('success', FlashMessage::get()['type'] ?? null);
        $this->assertSame(['2001:db8::/48'], $this->ranges());

        $this->post('/adresses/retirer', ['range' => '192.0.2.15']);
        $this->assertSame('warning', FlashMessage::get()['type'] ?? null);
        $this->post('/adresses/retirer', ['range' => 'nonsense']);
        $this->assertSame(['2001:db8::/48'], $this->ranges());
    }

    /** The type ConfigurationParametersCollector writes as [REDACTED]. */
    public function testTheListNeverLeavesInASupportPackage(): void
    {
        $this->assertSame('secret', $this->allowlistRow()['setting_type']);
    }

    /** Lot 1 shipped the row as `text`: an installed site follows at its next boot, its list kept. */
    public function testAnAlreadyInstalledListBecomesSecretToo(): void
    {
        $this->post('/adresses/ajouter', ['range' => '192.0.2.15', 'note' => 'Local']);
        $this->harness->pdo->prepare('UPDATE settings SET setting_type = ? WHERE setting_key = ?')
            ->execute(['text', 'firewall_allowlist']);
        $before = $this->allowlistRow();

        FirewallSettings::declare(new SettingService(new SettingRepository($this->harness->pdo)));

        $after = $this->allowlistRow();
        $this->assertSame('text', $before['setting_type']);
        $this->assertSame('secret', $after['setting_type']);
        $this->assertSame($before['setting_value'], $after['setting_value']);
        $this->assertStringContainsString('192.0.2.15', $after['setting_value']);
    }

    /** @return array{setting_type: string, setting_value: string} */
    private function allowlistRow(): array
    {
        $stmt = $this->harness->pdo->prepare('SELECT setting_type, setting_value FROM settings WHERE setting_key = ?');
        $stmt->execute(['firewall_allowlist']);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row);

        return ['setting_type' => (string) $row['setting_type'], 'setting_value' => (string) $row['setting_value']];
    }

    // ————— Helpers —————

    private function signIn(string $role): void
    {
        $_SESSION = [];
        AuthSession::login(1, 'quelquun@example.org', $role);
        $_SESSION['_csrf_token'] = self::TOKEN;
    }

    private function hash(string $address): string
    {
        return Firewall::sourceHash($this->harness->encryption, $address);
    }

    /** @return list<string> */
    private function ranges(): array
    {
        return array_map(
            static fn(array $entry): string => $entry['range']->toString(),
            $this->harness->firewallSettings->allowlist()
        );
    }

    private function journal(): JournalRepository
    {
        return new JournalRepository($this->harness->pdo);
    }

    private function overview(): FirewallOverview
    {
        return new FirewallOverview(
            $this->harness->firewallSettings,
            $this->harness->sources,
            new FirewallCounterRepository($this->harness->pdo),
            $this->journal(),
            $this->harness->encryption
        );
    }

    private function page(): string
    {
        $response = $this->handle('GET', self::PAGE);
        $this->assertSame(200, $response->getStatusCode());

        return $response->getBody();
    }

    private function text(string $html): string
    {
        return (string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES));
    }

    /** @param array<string, mixed> $body */
    private function post(string $path, array $body): Response
    {
        FlashMessage::get();

        return $this->handle('POST', self::PAGE . $path, $body + ['_csrf_token' => self::TOKEN]);
    }

    /** A fresh one per request: Twig freezes its globals at the first render. */
    private static function twig(): Environment
    {
        $twig = TestTwig::create();
        $globals = [
            'site_name' => 'Unité de test',
            'is_authenticated' => true,
            'current_user_email' => null,
            'current_user_role' => 'superadmin',
            'menus' => null,
            'cookie_consent_given' => true,
            'current_path' => self::PAGE,
        ];
        foreach ($globals as $name => $value) {
            $twig->addGlobal($name, $value);
        }

        return $twig;
    }

    /**
     * Through the router, at the action and the floor public/index.php
     * declares.
     *
     * @param array<string, mixed> $body
     */
    private function handle(string $method, string $path, array $body = []): Response
    {
        $twig = self::twig();
        $sources = $this->harness->sources;
        $settings = $this->harness->firewallSettings;
        $journal = new JournalService($this->journal());
        $ledger = new SourceLedger($sources, new FirewallCounterRepository($this->harness->pdo), $journal);
        $actions = [
            self::PAGE => 'index',
            self::PAGE . '/mode' => 'changeMode',
            self::PAGE . '/lever' => 'lift',
            self::PAGE . '/adresses/ajouter' => 'allow',
            self::PAGE . '/adresses/retirer' => 'disallow',
        ];
        $router = new Router();
        $found = 0;
        foreach (\authzCoreRoutes() as $route) {
            $action = $actions[$route['path']] ?? null;
            if ($action !== null) {
                $found++;
                $router->addRoute(
                    $route['method'],
                    $route['path'],
                    FirewallController::class,
                    $action,
                    $route['role_min']
                );
            }
        }
        $this->assertSame(count($actions), $found);

        $configFile = (string) tempnam(sys_get_temp_dir(), 'firewall_config_');
        file_put_contents($configFile, "<?php\nreturn ['site_name' => 'Test', 'debug' => false];");
        $front = new FrontController($router, $twig, new AppConfig($configFile));
        unlink($configFile);
        $front->registerController(FirewallController::class, new FirewallController(
            $twig,
            $this->harness->settings,
            $settings,
            new FirewallModeSwitch($settings, $sources),
            $this->overview(),
            new FirewallAllowlist($settings, $this->overview(), $ledger),
            $ledger,
            $journal
        ));

        return $front->handle(new Request($method, $path, [], $body, [], ['SERVER_ADDR' => '192.0.2.1']));
    }
}
