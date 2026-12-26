<?php

declare(strict_types=1);

namespace Tests\Core\Security\Firewall;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Http\Response;
use Core\Security\Firewall\AddressRange;
use Core\Security\Firewall\CheckPage;
use Core\Security\Firewall\FirewallCounterRepository;
use Core\Security\Firewall\FirewallMode;
use Core\Security\Firewall\FirewallModeSwitch;
use Core\Security\Firewall\FirewallSettings;
use Core\Security\Firewall\FirewallTier;
use Core\Security\Firewall\SourceLedger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tests\Architecture\Support\PublicRoutes;
use Tests\DatabaseTestHelper;

/** The guard as a whole: who is looked at, what follows, and in which mode (#2108). */
#[Group('database')]
final class FirewallTest extends TestCase
{
    private \PDO $pdo;
    private FirewallHarness $site;
    private mixed $remoteAddr;

    protected function setUp(): void
    {
        $this->remoteAddr = $_SERVER['REMOTE_ADDR'] ?? null;
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->site = new FirewallHarness($this->pdo);
    }

    protected function tearDown(): void
    {
        if ($this->remoteAddr === null) {
            unset($_SERVER['REMOTE_ADDR']);
        } else {
            $_SERVER['REMOTE_ADDR'] = $this->remoteAddr;
        }
    }

    private static function isCheck(?Response $response): bool
    {
        return $response !== null && $response->getStatusCode() === 403
            && str_contains($response->getBody(), 'Vérification rapide');
    }

    private static function isSuspended(?Response $response): bool
    {
        return $response !== null && $response->getStatusCode() === 403
            && str_contains($response->getBody(), 'Accès momentanément suspendu');
    }

    public function testObservationIsTheDefaultMode(): void
    {
        $settings = new SettingService(new SettingRepository(DatabaseTestHelper::createTestDatabase()));
        FirewallSettings::declare($settings);
        $this->assertSame(FirewallMode::Observe, (new FirewallSettings($settings))->mode());
        $this->assertSame(FirewallMode::Observe, FirewallMode::fromSetting('something else'));
    }

    public function testASignedInPersonIsNeverExamined(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->assertNull($this->site->send('/.env', ['q' => '../../etc/passwd'], identified: true));
        }
        $this->assertNull($this->site->source());
        $this->assertSame(0, $this->site->count(FirewallCounterRepository::PROBES));
    }

    public function testASignedInPersonIsLetThroughEvenBehindAHeldBackAddress(): void
    {
        $this->assertTrue(self::isCheck($this->site->scan()));
        $this->assertNull($this->site->send('/', identified: true));
    }

    public function testAnOrdinaryRequestReadsOneRowAndWritesNothing(): void
    {
        $pdo = new CountingPdo($this->pdo);
        $firewall = $this->site->firewall($pdo);

        $this->assertNull($firewall->intercept($this->site->request('/news', ['page' => '2']), false));
        $firewall->recordOutcome(false, false);

        $this->assertSame(['SELECT * FROM firewall_sources WHERE source_hash = ?'], $pdo->statements);
    }

    public function testOneSignatureAloneTriggersNothing(): void
    {
        $this->assertNull($this->site->send('/news', ['q' => '../../etc/passwd']));
        $this->assertNull($this->site->send('/news'));

        $this->assertSame(FirewallTier::None, $this->site->source()?->activeTier($this->site->now));
        $this->assertSame([], $this->site->events());
        $this->assertSame(1, $this->site->count(FirewallCounterRepository::PARAMETERS));
    }

    public function testTwoSignaturesTooFarApartTriggerNothing(): void
    {
        $this->site->send('/.env');
        $this->site->advance('+' . (SourceLedger::WINDOW_MINUTES + 1) . ' minutes');
        $this->assertNull($this->site->send('/.env'));
    }

    public function testTheTiersFollowOneAnother(): void
    {
        $this->assertTrue(self::isCheck($this->site->scan()));
        $this->assertTrue(self::isCheck($this->site->send('/')), 'every page asks for the check, not only the probes');

        $expected = [
            [FirewallTier::OneHour, '+1 hour'],
            [FirewallTier::OneDay, '+1 day'],
            [FirewallTier::OneWeek, '+7 days'],
            [FirewallTier::OneWeek, '+7 days'],
        ];
        $this->site->advance('+61 minutes');
        $this->assertNull($this->site->send('/'), 'a term that has passed is over');
        foreach ($expected as [$tier, $length]) {
            $this->assertTrue(self::isSuspended($this->site->scan()));
            $source = $this->site->source();
            $this->assertSame($tier, $source?->activeTier($this->site->now));
            $this->assertSame(
                $this->site->now->modify($length)->format('Y-m-d H:i:s'),
                $source->tierUntil?->format('Y-m-d H:i:s')
            );
            $this->site->advance($length . ' +1 minute');
        }
    }

    public function testThirtyQuietDaysStartAgainFromTheCheck(): void
    {
        $this->site->scan();
        $this->site->advance('+29 days');
        $this->assertTrue(self::isSuspended($this->site->scan()));
        $this->site->advance('+31 days');
        $this->assertTrue(self::isCheck($this->site->scan()));
    }

    public function testOneScanIsOneOffenceHoweverLong(): void
    {
        for ($i = 0; $i < 50; $i++) {
            $this->site->send('/.git/config');
        }
        $this->assertSame(FirewallTier::Check, $this->site->source()?->tier);

        // Still at it ten minutes later: that is insisting.
        $this->site->advance('+' . (SourceLedger::SERIES_GAP_MINUTES + 1) . ' minutes');
        $this->assertTrue(self::isSuspended($this->site->scan()));
    }

    public function testObservationCountsAndNeverBlocks(): void
    {
        $this->site->firewallSettings->setMode(FirewallMode::Observe);
        for ($i = 0; $i < 4; $i++) {
            $this->assertNull($this->site->scan());
            $this->assertNull($this->site->send('/'));
            $this->site->advance('+8 days');
        }
        $this->assertSame(8, $this->site->count(FirewallCounterRepository::PROBES));
        $this->assertSame(FirewallTier::OneWeek, $this->site->source()?->tier);
        $this->assertCount(4, $this->site->events());
        $this->assertStringContainsString('aurait été freinée', (string) $this->site->events()[0]['description']);
    }

    public function testOffExaminesNothing(): void
    {
        $this->site->firewallSettings->setMode(FirewallMode::Off);
        $this->assertNull($this->site->scan());
        $firewall = $this->site->firewall();
        $firewall->intercept($this->site->request('/absent'), false);
        $firewall->recordOutcome(true, false);

        $this->assertNull($this->site->source());
        $this->assertSame(0, $this->site->count(FirewallCounterRepository::PROBES));
    }

    public function testAnIpv6SourceIsItsSlash64(): void
    {
        $this->site->send('/.env', address: '2001:db8:1:2::1');
        $this->assertTrue(self::isCheck($this->site->send('/.env', address: '2001:db8:1:2:ffff::9')));
        $this->assertNull($this->site->send('/', address: '2001:db8:1:3::1'));
    }

    public function testTheAddressIsStoredAsABlindIndexOnly(): void
    {
        $this->site->scan();
        $row = $this->pdo->query('SELECT * FROM firewall_sources')->fetch(\PDO::FETCH_ASSOC);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $row['source_hash']);
        $this->assertStringNotContainsString(FirewallHarness::VISITOR, (string) json_encode($row));
    }

    /** @return iterable<string, array{string}> */
    public static function neverHeldBack(): iterable
    {
        yield 'the server itself' => ['192.0.2.1'];
        yield 'the loopback' => ['127.0.0.1'];
        yield 'the host\'s own proxy' => ['10.4.0.7'];
        yield 'an allowed address' => ['198.51.100.7'];
        yield 'an address of an allowed block' => ['2001:db8:aaaa::12'];
        yield 'no address at all' => [''];
    }

    #[DataProvider('neverHeldBack')]
    public function testAnExemptAddressIsNeverExamined(string $address): void
    {
        $this->site->firewallSettings->setAllowlist([
            ['range' => self::range('198.51.100.0/28'), 'note' => 'local'],
            ['range' => self::range('2001:db8:aaaa::/48'), 'note' => ''],
        ]);
        $this->assertNull($this->site->scan($address));
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM firewall_sources')->fetchColumn());
    }

    private static function range(string $text): AddressRange
    {
        $range = AddressRange::parse($text);
        self::assertNotNull($range);

        return $range;
    }

    public function testAProgramRouteAnswersAHeldBackSourceAndASignature(): void
    {
        $this->site->scan();
        $this->assertNull($this->site->send('/api/support/tickets', [], ['x' => 'php://input'], 'POST'));
        $this->assertNull($this->site->send('/carddav/staff/', ['q' => '../../etc/passwd'], [], 'PROPFIND'));
    }

    public function testA404BurstIsAnOffenceAndAFewAreNot(): void
    {
        for ($i = 1; $i <= SourceLedger::NOT_FOUND_BURST; $i++) {
            $firewall = $this->site->firewall();
            $this->assertNull($firewall->intercept($this->site->request('/page-' . $i), false), 'request ' . $i);
            $firewall->recordOutcome(true, false);
        }
        $this->assertTrue(self::isCheck($this->site->send('/')));
        $this->assertSame(1, $this->site->count(FirewallCounterRepository::BURSTS));
        $this->assertSame('waf_burst', $this->site->events()[0]['event_type']);
    }

    /**
     * Every engine asks for it, often: it is an address of the site now, and
     * stays out of the count whatever becomes of its route.
     */
    public function testAskingForRobotsTxtNeverCountsAsAnUnknownAddress(): void
    {
        $declared = array_column(PublicRoutes::all(), 'path');
        $this->assertContains('/robots.txt', $declared);

        for ($i = 1; $i <= SourceLedger::NOT_FOUND_BURST * 2; $i++) {
            $firewall = $this->site->firewall();
            $this->assertNull($firewall->intercept($this->site->request('/robots.txt'), false));
            $firewall->recordOutcome(true, false);
        }
        $this->assertNull($this->site->send('/'));
        $this->assertSame([], $this->site->events());
        $this->assertSame(0, $this->site->count(FirewallCounterRepository::BURSTS));
    }

    public function testRefusedFormsAreABurstOfTheirOwn(): void
    {
        for ($i = 1; $i <= SourceLedger::CSRF_BURST; $i++) {
            $firewall = $this->site->firewall();
            $this->assertNull($firewall->intercept($this->site->request('/login/password', [], [], 'POST'), false));
            $firewall->recordOutcome(false, true);
        }
        $this->assertTrue(self::isCheck($this->site->send('/')));
    }

    public function testRefusalsSpreadOverTimeAreNotABurst(): void
    {
        for ($i = 1; $i <= SourceLedger::CSRF_BURST * 2; $i++) {
            $firewall = $this->site->firewall();
            $firewall->intercept($this->site->request('/login/password', [], [], 'POST'), false);
            $firewall->recordOutcome(false, true);
            $this->site->advance('+2 minutes');
        }
        $this->assertNull($this->site->send('/'));
    }

    public function testTheJournalHoldsOneLinePerSourceAndHourAndNoParameter(): void
    {
        $this->site->send('/news', ['q' => '../../etc/passwd#PRIVATE-VALUE']);
        $this->site->send('/news/PRIVATE-PATH', ['q' => 'php://PRIVATE-VALUE']);
        $this->site->advance('+20 minutes');
        $this->site->scan();
        $this->assertSame(FirewallTier::OneHour, $this->site->source()?->tier, 'a second offence within the hour');

        $events = $this->site->events();
        $this->assertCount(1, $events);
        $this->assertSame('waf_parameter', $events[0]['event_type']);
        $this->assertSame('security', $events[0]['level']);
        $this->assertSame(FirewallHarness::VISITOR, $events[0]['ip_address']);
        $this->assertStringNotContainsString('PRIVATE', (string) json_encode($events));

        $this->site->advance('+2 hours');
        $this->site->scan();
        $this->assertCount(2, $this->site->events());
    }

    public function testAPassedCheckLiftsTheTierAndReturnsToThePage(): void
    {
        $this->site->scan();
        $page = $this->site->send('/locations/chalet', ['mois' => '2027-01']);
        $this->assertTrue(self::isCheck($page));

        $answer = $this->site->send(CheckPage::PATH, [], FirewallHarness::solve($page), 'POST');

        $this->assertSame(303, $answer?->getStatusCode());
        $this->assertSame('/locations/chalet?mois=2027-01', $answer->getHeaders()['Location']);
        $this->assertNull($this->site->send('/locations/chalet'));
        $this->assertSame(1, $this->site->count(FirewallCounterRepository::CHECKS_PASSED));

        // The offence is remembered: the next one suspends.
        $this->site->advance('+1 day');
        $this->assertTrue(self::isSuspended($this->site->scan()));
    }

    public function testThePageComesBackWithoutWhatSetTheFirewallOff(): void
    {
        $this->site->send('/news', ['q' => '../../etc/passwd']);
        $page = $this->site->send('/news', ['q' => '../../etc/passwd']);
        $this->assertNotNull($page);
        $this->assertSame('/news', FirewallHarness::solve($page)['return']);

        $this->assertSame('/', FirewallHarness::solve($this->site->send('/.env') ?? new Response(''))['return']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function returnTargets(): iterable
    {
        yield 'another site' => ['https://example.org/', '/'];
        yield 'another site, without its scheme' => ['//example.org/', '/'];
        yield 'the check itself' => [CheckPage::PATH, '/'];
        yield 'a page' => ['/calendar?mois=1', '/calendar?mois=1'];
    }

    #[DataProvider('returnTargets')]
    public function testTheReturnStaysOnTheSite(string $asked, string $expected): void
    {
        $page = $this->site->scan();
        $this->assertNotNull($page);
        $answer = $this->site->send(
            CheckPage::PATH,
            [],
            ['return' => $asked] + FirewallHarness::solve($page),
            'POST'
        );
        $this->assertSame($expected, $answer?->getHeaders()['Location'] ?? null);
    }

    public function testAFailedCheckSuspendsAtOnce(): void
    {
        $page = $this->site->scan();
        $this->assertNotNull($page);
        $answer = $this->site->send(
            CheckPage::PATH,
            [],
            ['proof' => 'forged'] + FirewallHarness::solve($page),
            'POST'
        );

        $this->assertTrue(self::isSuspended($answer));
        $this->assertSame(FirewallTier::OneHour, $this->site->source()?->activeTier($this->site->now));
        $this->assertSame(1, $this->site->count(FirewallCounterRepository::CHECKS_FAILED));
    }

    public function testAFilledHoneypotFailsTheCheck(): void
    {
        $page = $this->site->scan();
        $this->assertNotNull($page);
        $body = FirewallHarness::solve($page);
        foreach (array_keys($body) as $name) {
            if (str_starts_with($name, 'hc_')) {
                $body[$name] = 'https://example.org';
            }
        }
        $this->assertTrue(self::isSuspended($this->site->send(CheckPage::PATH, [], $body, 'POST')));
    }

    /** @return iterable<string, array{\Closure(FirewallHarness): void}> */
    public static function whatAPersonCanMeet(): iterable
    {
        yield 'a tab left open' => [static fn(FirewallHarness $site) => $site->advance('+6 minutes')];
        yield 'a page reloaded' => [static function (FirewallHarness $site): void {
            $site->pdo->exec('INSERT INTO firewall_used_puzzles SELECT challenge, expires_at FROM handed_in');
        }];
        yield 'a form sent by another site' => [static function (FirewallHarness $site): void {
            $site->server = ['HTTP_ORIGIN' => 'https://example.org', 'HTTP_HOST' => 'unite.example'];
        }];
    }

    /** @param \Closure(FirewallHarness): void $meanwhile */
    #[DataProvider('whatAPersonCanMeet')]
    public function testWhatAPersonCanMeetIsAskedAgainNotPunished(\Closure $meanwhile): void
    {
        $page = $this->site->scan();
        $this->assertNotNull($page);
        $body = FirewallHarness::solve($page);
        $proof = json_decode((string) base64_decode($body['proof'], true), true);
        $this->pdo->exec('CREATE TABLE handed_in (challenge TEXT, expires_at TEXT)');
        $this->pdo->prepare("INSERT INTO handed_in VALUES (?, '2099-01-01')")->execute([$proof['challenge']]);
        $meanwhile($this->site);

        $this->assertTrue(self::isCheck($this->site->send(CheckPage::PATH, [], $body, 'POST')));
        $this->assertSame(FirewallTier::Check, $this->site->source()?->tier);
    }

    public function testAForeignFormIsNotHeldAgainstThePersonEvenForged(): void
    {
        $this->site->scan();
        $this->site->server = ['HTTP_ORIGIN' => 'null', 'HTTP_HOST' => 'unite.example'];
        $this->assertTrue(self::isCheck($this->site->send(CheckPage::PATH, [], ['proof' => 'x'], 'POST')));
        // The site's own page, by contrast.
        $this->site->server = ['HTTP_ORIGIN' => 'https://unite.example', 'HTTP_HOST' => 'unite.example'];
        $this->assertTrue(self::isSuspended($this->site->send(CheckPage::PATH, [], ['proof' => 'x'], 'POST')));
    }

    public function testTheSecondOfTwoClicksGoesThroughToo(): void
    {
        $page = $this->site->scan();
        $this->assertNotNull($page);
        $body = FirewallHarness::solve($page);
        $this->assertSame(303, $this->site->send(CheckPage::PATH, [], $body, 'POST')?->getStatusCode());
        $this->assertSame(303, $this->site->send(CheckPage::PATH, [], $body, 'POST')?->getStatusCode());
        $this->assertSame(1, $this->site->source()?->offenceCount);
    }

    public function testAPuzzleSolvedOnAnotherNetworkIsAskedAgain(): void
    {
        $page = $this->site->scan();
        $this->assertNotNull($page);
        $body = FirewallHarness::solve($page);
        $this->site->scan('198.51.100.20');

        $answer = $this->site->send(CheckPage::PATH, [], $body, 'POST', '198.51.100.20');
        $this->assertTrue(self::isCheck($answer));
        $this->assertSame(FirewallTier::Check, $this->site->source('198.51.100.20')?->tier);
    }

    /** An image tag on somebody else's page must not get its visitors held back. */
    public function testWhatAnotherSiteMakesABrowserAskForIsNotCounted(): void
    {
        $this->site->server = ['HTTP_SEC_FETCH_SITE' => 'cross-site'];
        $this->assertNull($this->site->scan());
        $this->refuse(SourceLedger::NOT_FOUND_BURST, '/absent');
        $this->assertNull($this->site->source());
        // Two probes and the refusals: a figure, and nothing else anywhere.
        $this->assertSame(
            2 + SourceLedger::NOT_FOUND_BURST,
            $this->site->count(FirewallCounterRepository::FOREIGN)
        );
        $this->assertSame(0, $this->site->count(FirewallCounterRepository::PROBES));
        $this->assertSame([], $this->site->events());

        $this->site->server = [];
        $this->site->scan();
        $this->site->server = ['HTTP_SEC_FETCH_SITE' => 'cross-site'];
        $this->assertTrue(self::isCheck($this->site->send('/')), 'a tier already reached still applies');
    }

    /** Over plain http:// a browser sends no Sec-Fetch-Site. */
    public function testWithoutFetchMetadataThePageItComesFromIsRead(): void
    {
        foreach ([
            ['HTTP_REFERER' => 'http://ailleurs.example/page'],
            ['HTTP_ORIGIN' => 'http://ailleurs.example'],
        ] as $headers) {
            $this->site->server = ['HTTP_HOST' => 'unite.example:8080'] + $headers;
            $this->assertNull($this->site->scan());
            $this->refuse(SourceLedger::NOT_FOUND_BURST, '/absent');
            $this->assertNull($this->site->source());
        }

        $this->site->server = ['HTTP_HOST' => 'unite.example:8080', 'HTTP_REFERER' => 'http://Unite.example:8080/'];
        $this->assertTrue(self::isCheck($this->site->scan()), 'its own pages are not another site');
    }

    /** A visitor who follows a link is not suspicious, and costs no write. */
    public function testAnOrdinaryVisitFromAnotherSiteIsNotAFigure(): void
    {
        $this->site->server = ['HTTP_SEC_FETCH_SITE' => 'cross-site'];
        $this->assertNull($this->site->send('/'));
        $this->refuse(1, '/wp-content/uploads/2014/05/camp.jpg');
        $firewall = $this->site->firewall();
        $firewall->intercept($this->site->request('/actualites'), false);
        $firewall->recordOutcome(false, false);
        // Signed in: not looked at, whatever it asks for.
        $this->site->send('/.env', identified: true);

        $this->assertSame(0, $this->site->count(FirewallCounterRepository::FOREIGN));
    }

    #[TestWith(['/wp-content/uploads/2014/05/camp.jpg'])]
    #[TestWith(['/%77p-content/uploads/2014/05/camp.jpg'])]
    #[TestWith(['/blog//wp-content/uploads/2014/05/camp.jpg'])]
    public function testTheOldWordPressPhotosAreNotABurst(string $path): void
    {
        $this->refuse(SourceLedger::NOT_FOUND_BURST, $path);
        $this->assertNull($this->site->source());
    }

    /** Nobody could pass a check while nothing was shown: Active starts everybody from it. */
    public function testGoingActiveForgetsWhatWasOnlyObserved(): void
    {
        $modes = new FirewallModeSwitch($this->site->firewallSettings, $this->site->sources);
        $modes->to(FirewallMode::Observe);
        for ($i = 0; $i < 3; $i++) {
            $this->site->scan();
            $this->site->advance('+1 hour');
        }
        $this->assertSame(FirewallTier::OneDay, $this->site->source()?->activeTier($this->site->now));

        $modes->to(FirewallMode::Active);
        $this->assertNull($this->site->send('/'));
        $this->assertTrue(self::isCheck($this->site->scan()));
        // Saying « Active » again changes nothing.
        $modes->to(FirewallMode::Active);
        $this->assertTrue(self::isCheck($this->site->send('/')));
    }

    /** « sources concernées » counts whose requests the figures hold, suspended or not. */
    public function testASuspendedSourceThatKeepsProbingIsStillSeen(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->site->scan();
            $this->site->advance('+25 hours');
        }
        $this->site->advance('-24 hours');
        $before = $this->site->source();
        $this->assertSame(FirewallTier::OneWeek, $before?->activeTier($this->site->now));

        $this->site->advance('+2 days');
        $this->assertSame(0, $this->site->sources->countSeenSince($this->site->now));
        $this->site->scan();

        $this->assertSame(1, $this->site->sources->countSeenSince($this->site->now));
        $this->assertEquals($before, $this->site->source(), 'neither the score, the tier nor the offences moved');
    }

    private function refuse(int $times, string $path): void
    {
        for ($i = 0; $i < $times; $i++) {
            $firewall = $this->site->firewall();
            $firewall->intercept($this->site->request($path), false);
            $firewall->recordOutcome(true, false);
        }
    }

    public function testAnAnswerSentTooFastIsAskedAgainNotPunished(): void
    {
        $this->site->settings->set('human_check_min_delay_seconds', '60');
        $page = $this->site->scan();
        $this->assertNotNull($page);

        $this->assertTrue(self::isCheck(
            $this->site->send(CheckPage::PATH, [], FirewallHarness::solve($page), 'POST')
        ));
        $this->assertSame(FirewallTier::Check, $this->site->source()?->tier);
    }

    public function testThePagesShowNoRuleAndNoAddressAndAreNotKept(): void
    {
        $check = $this->site->scan();
        $this->assertNotNull($check);
        $this->site->advance('+2 hours');
        $suspended = $this->site->scan();
        $this->assertNotNull($suspended);

        foreach ([$check, $suspended] as $page) {
            $this->assertSame('no-store', $page->getHeaders()['Cache-Control']);
            $this->assertStringNotContainsString('@', $page->getBody());
            $this->assertStringNotContainsString('mailto:', $page->getBody());
            foreach (['probe', 'sonde', '.env', 'wp-login'] as $clue) {
                $this->assertStringNotContainsString($clue, $page->getBody());
            }
            // The policy forbids both, and the ticket asks for neither.
            $this->assertStringNotContainsString('style=', $page->getBody());
            $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc=)/', $page->getBody());
        }
        $this->assertStringContainsString(
            $this->site->now->modify('+1 hour')->format('d/m/Y \à H:i'),
            $suspended->getBody()
        );
    }

    public function testNeitherPageTouchesTheSession(): void
    {
        // A test before this one may have left its own session open.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $before = $_SESSION ?? null;
        $page = $this->site->scan();
        $this->assertNotNull($page);
        $this->site->send(CheckPage::PATH, [], FirewallHarness::solve($page), 'POST');

        $this->assertSame(PHP_SESSION_NONE, session_status());
        $this->assertSame($before, $_SESSION ?? null);
        $this->assertArrayNotHasKey('Set-Cookie', $page->getHeaders());
    }

    public function testTheCheckAddressSendsBackAVisitorWhoIsNotHeldBack(): void
    {
        foreach (FirewallMode::cases() as $mode) {
            $this->site->firewallSettings->setMode($mode);
            $answer = $this->site->send(CheckPage::PATH);
            $this->assertSame(303, $answer?->getStatusCode(), $mode->value);
            $this->assertSame('/', $answer->getHeaders()['Location']);
        }
    }

    public function testABrokenStorageLetsEverybodyThroughAndIsSaidOnce(): void
    {
        $this->pdo->exec('DROP TABLE firewall_sources');
        $log = ini_set('error_log', '/dev/null');
        try {
            for ($i = 0; $i < 3; $i++) {
                $firewall = $this->site->firewall();
                $this->assertNull($firewall->intercept($this->site->request('/.env'), false));
                $firewall->recordOutcome(true, false);
            }
        } finally {
            ini_set('error_log', (string) $log);
        }

        $this->assertSame(['waf_failure'], array_column($this->site->events(), 'event_type'));
    }

    /** The hour is given back when the line could not be written. */
    public function testAFailureTheJournalMissedIsSaidByTheNextOne(): void
    {
        $this->pdo->exec('DROP TABLE firewall_sources');
        $this->pdo->exec('ALTER TABLE event_log RENAME TO event_log_away');
        $log = ini_set('error_log', '/dev/null');
        try {
            $this->assertNull($this->site->send('/'));
            $this->pdo->exec('ALTER TABLE event_log_away RENAME TO event_log');
            $this->assertNull($this->site->send('/'));
        } finally {
            ini_set('error_log', (string) $log);
        }

        $this->assertSame(['waf_failure'], array_column($this->site->events(), 'event_type'));
    }

    public function testAnUnrecordedProofStillPasses(): void
    {
        $page = $this->site->scan();
        $this->assertNotNull($page);
        $body = FirewallHarness::solve($page);
        $this->pdo->exec('DROP TABLE firewall_used_puzzles');
        $log = ini_set('error_log', '/dev/null');
        try {
            $answer = $this->site->send(CheckPage::PATH, [], $body, 'POST');
        } finally {
            ini_set('error_log', (string) $log);
        }
        $this->assertSame(303, $answer?->getStatusCode());
    }
}
