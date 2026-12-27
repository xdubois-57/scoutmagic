<?php

declare(strict_types=1);

namespace Tests\Core\Http\Controller;

use Core\Http\FlashMessage;
use Core\Scheduler\SchedulerRepository;
use Core\Security\Firewall\FirewallMode;
use Core\Security\Firewall\FirewallTier;
use Core\Security\Firewall\SecondOpinion\CredentialRepository;
use Core\Security\Firewall\SecondOpinion\SecondOpinion;
use Core\Security\Firewall\Task\DownloadBlocklistHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Core\Security\Firewall\FirewallHarness;
use Tests\Support\UnremovableFiles;

/**
 * The « Second avis » card and its buttons (#2108): every state it can be
 * in, and no credential anywhere but encrypted in its table.
 */
#[Group('database')]
final class FirewallSecondOpinionControllerTest extends FirewallPageTestCase
{
    private const INTEGRATION = 'https://admin.api.crowdsec.net/v1/integrations/00000000-test/content';
    private const USERNAME = 'identifiant-de-test';
    private const PASSWORD = 'mot-de-passe-de-test';
    private const KEY = 'clef-secrete-de-test';
    private const VALID_KEY = '{"data":{"valid":true}}';

    // ————— The token —————

    public function testNothingChangesWithoutTheToken(): void
    {
        $this->saveAccess(200, "192.0.2.1\n");
        $this->saveKey('reportedip', 200, self::VALID_KEY);
        $asked = count($this->harness->http->requests);
        $before = $this->stored();

        foreach (
            [
                '/crowdsec' => $this->access(),
                '/crowdsec/tester' => [],
                '/crowdsec/retirer' => [],
                '/service' => ['service' => 'none'],
                '/cle' => ['service' => 'abuseipdb', 'key' => 'autre'],
                '/cle/tester' => [],
                '/cle/retirer' => [],
                '/seuil' => ['threshold' => '50'],
            ] as $path => $body
        ) {
            FlashMessage::get();
            $response = $this->handle('POST', self::OPINION . $path, $body + ['_csrf_token' => 'wrong']);
            $this->assertSame(302, $response->getStatusCode());
            $this->assertSame('error', FlashMessage::get()['type'] ?? null, $path);
        }

        $this->assertSame($before, $this->stored());
        $this->assertCount($asked, $this->harness->http->requests, 'nothing was sent');
    }

    /** A change nobody could trace is not made, and the list stays in place. */
    public function testNothingChangesWhenItsJournalLineCannotBeWritten(): void
    {
        $this->saveAccess(200, "192.0.2.1\n");
        $this->saveKey('reportedip', 200, self::VALID_KEY);
        $before = $this->stored();
        $this->harness->pdo->exec(
            "CREATE TRIGGER journal_down BEFORE INSERT ON event_log BEGIN SELECT RAISE(ABORT, 'journal down'); END"
        );

        foreach (
            [
                ['/crowdsec/retirer', []],
                ['/service', ['service' => 'none']],
                ['/cle', ['service' => 'abuseipdb', 'key' => 'autre']],
                ['/cle/retirer', ['service' => 'reportedip']],
                ['/seuil', ['threshold' => '50']],
            ] as [$path, $body]
        ) {
            $this->harness->http->answer(200, '{"data":{"abuseConfidenceScore":0}}');
            try {
                $this->post('/second-avis' . $path, $body);
                $this->fail($path . ' went through');
            } catch (\PDOException $e) {
                $this->assertStringContainsString('journal down', $e->getMessage());
            }
            $this->assertSame($before, $this->stored(), $path);
        }
        $this->assertStringContainsString('1 adresse', $this->text($this->card()));
    }

    // ————— What the card shows —————

    public function testWithNothingSetUpItAsksForTheAccessAndProposesTheServices(): void
    {
        $card = $this->card();

        $this->assertStringContainsString('action="' . self::OPINION . '/crowdsec"', $card);
        $this->assertStringNotContainsString('/crowdsec/tester', $card);
        $this->assertStringContainsString('ReportedIP — Allemagne, 1 000 consultations par jour gratuites', $card);
        $this->assertStringContainsString('AbuseIPDB — États-Unis, 1 000 consultations par jour gratuites', $card);
        $this->assertMatchesRegularExpression('/<option value="none"[^>]*selected/', $card);
        $this->assertStringNotContainsString('name="key"', $card, 'a service first');
        $this->assertStringNotContainsString('/seuil', $card);
        $this->assertSame([], $this->harness->http->requests);
    }

    public function testObservationHasTheCardAndOffHasNot(): void
    {
        $this->harness->firewallSettings->setMode(FirewallMode::Observe);
        $this->assertStringContainsString('id="firewall-second-opinion"', $this->page());

        $this->harness->firewallSettings->setMode(FirewallMode::Off);
        $this->assertStringNotContainsString('id="firewall-second-opinion"', $this->page());
    }

    public function testAListInPlaceSaysItsDateItsSizeAndTheNextUpdate(): void
    {
        $this->saveAccess(200, "192.0.2.1\n198.51.100.0/24\n");
        $this->plan('2099-01-02 03:14:00');

        $card = $this->text($this->card());

        $this->assertMatchesRegularExpression('#Liste du \d\d/\d\d/\d{4} à \d\d:\d\d · 2 adresses#', $card);
        $this->assertStringContainsString('prochaine mise à jour le 02/01/2099 à 03:14', $card);
        $this->assertStringContainsString("Tester l'accès", $card);
        $this->assertStringNotContainsString('Mot de passe', $card);
        $this->assertStringNotContainsString('Dernier essai', $card);
    }

    public function testAnUpdateThatIsDueDoesNotGiveAnHourGoneBy(): void
    {
        $this->saveAccess(200, "192.0.2.1\n");
        $this->plan('2001-01-02 03:14:00');

        $card = $this->text($this->card());

        $this->assertStringContainsString('au prochain passage des tâches planifiées', $card);
        $this->assertStringNotContainsString('02/01/2001', $card);
    }

    public function testAnOldListSaysItIsNoLongerConsulted(): void
    {
        $this->saveAccess(200, "192.0.2.1\n");
        $this->harness->advance('-31 days');
        $this->harness->putOnTheList('192.0.2.1');

        $this->assertStringContainsString(
            'plus consultée après 30 jours sans mise à jour',
            $this->text($this->card())
        );
    }

    /** @return iterable<string, array{int, string, string, string}> */
    public static function accessTests(): iterable
    {
        yield 'a new list' => [200, "192.0.2.2\n", 'success', 'vient'];
        yield 'already today' => [429, '', 'success', "Ce n'est pas une panne"];
        yield 'refused' => [401, 'secret-du-fournisseur', 'error', 'refuse'];
        yield 'a list with nothing in it' => [200, "\n", 'warning', 'aucune adresse'];
        yield 'a breakdown' => [500, 'secret-du-fournisseur', 'warning', "n'a pas répondu"];
    }

    #[DataProvider('accessTests')]
    public function testTheAccessIsTested(int $status, string $answer, string $type, string $words): void
    {
        $this->saveAccess(200, "192.0.2.1\n");
        $this->harness->http->answer($status, $answer);

        $response = $this->post('/second-avis/crowdsec/tester', []);

        $this->assertSame(self::PAGE . '#firewall-second-opinion', $response->getHeaders()['Location']);
        $flash = FlashMessage::get();
        $this->assertSame($type, $flash['type'] ?? null);
        $this->assertStringContainsString($words, $flash['message'] ?? '');
        $card = $this->card();
        $this->assertSame($status !== 200 || $type !== 'success', str_contains($card, 'Dernier essai'));
        $this->assertStringContainsString('Liste du', $card, 'the list in place stays');
        $this->assertNoSecretIn($card . ($flash['message'] ?? ''));
    }

    /** @return iterable<string, array{int, string, string, bool}> */
    public static function savedAccesses(): iterable
    {
        yield 'a list came' => [200, "192.0.2.1\n", 'success', true];
        yield 'too soon to be checked' => [429, '', 'warning', true];
        yield 'refused' => [401, '', 'error', false];
        yield 'an empty list' => [200, '', 'warning', true];
        yield 'a breakdown' => [503, '', 'warning', true];
    }

    #[DataProvider('savedAccesses')]
    public function testARefusedAccessAloneIsNotKept(int $status, string $answer, string $type, bool $isKept): void
    {
        $this->saveAccess($status, $answer);

        $flash = FlashMessage::get();
        $this->assertSame($type, $flash['type'] ?? null);
        $this->assertSame($isKept, $this->credentials()->has(SecondOpinion::CROWDSEC));
        $card = $this->card();
        $this->assertSame($isKept, str_contains($card, '/crowdsec/tester'));
        if ($isKept && $type !== 'success') {
            $this->assertStringContainsString("aucune liste sur place pour l'instant", $card);
        }
        $this->assertNoSecretIn($card . ($flash['message'] ?? '') . $this->events());
    }

    public function testAnAddressThatIsNotCrowdSecsIsRefusedAndNothingIsSent(): void
    {
        $this->post('/second-avis/crowdsec', ['url' => 'https://example.org/content'] + $this->access());

        $flash = FlashMessage::get();
        $this->assertSame('error', $flash['type'] ?? null);
        $this->assertNoSecretIn($flash['message'] ?? '');
        $this->assertSame([], $this->harness->http->requests);
        // Not a string at all.
        $this->post('/second-avis/crowdsec', ['password' => ['x']] + $this->access());
        $this->assertSame([], $this->harness->http->requests);
    }

    public function testDroppingTheAccessGivesTheFormBack(): void
    {
        $this->saveAccess(200, "192.0.2.1\n");

        $this->post('/second-avis/crowdsec/retirer', []);

        $this->assertFalse($this->credentials()->has(SecondOpinion::CROWDSEC));
        $this->assertNull($this->harness->blocklist()->header());
        $this->assertStringContainsString('id="firewall-crowdsec-password"', $this->card());
    }

    public function testAServiceIsChosenThenItsKeyAsked(): void
    {
        $this->post('/second-avis/service', ['service' => 'reportedip']);
        $card = $this->card();
        $this->assertStringContainsString('Clé API ReportedIP', $card);
        $this->assertStringNotContainsString('compte pour une consultation', $card);

        $this->post('/second-avis/service', ['service' => 'abuseipdb']);
        $card = $this->card();
        $this->assertStringContainsString('Clé API AbuseIPDB', $card);
        $this->assertStringContainsString('Le test compte pour une consultation du jour.', $card);

        $this->post('/second-avis/service', ['service' => 'un-autre']);
        $this->assertSame('error', FlashMessage::get()['type'] ?? null);
        $this->assertStringContainsString('Clé API AbuseIPDB', $this->card());

        $this->post('/second-avis/service', ['service' => 'none']);
        $this->assertStringNotContainsString('Clé API', $this->card());
    }

    public function testAKeySavedShowsTheLookupsTheThresholdAndNeverItself(): void
    {
        $this->saveKey('abuseipdb', 200, '{"data":{"abuseConfidenceScore":0}}');

        $card = $this->card();
        $this->assertStringContainsString(
            "Clé enregistrée · 1 consultation aujourd'hui sur 1 000 · résultats gardés 24 h",
            $this->text($card)
        );
        $this->assertMatchesRegularExpression('/min="25" max="100" step="1"\s+value="75"/', $card);
        $this->assertStringContainsString('Chaque test de la clé compte', $card);
        $this->assertStringNotContainsString('name="key"', $card);
        $this->assertNoSecretIn($card . $this->events());
    }

    /** @return iterable<string, array{int, string, string, bool}> */
    public static function savedKeys(): iterable
    {
        yield 'accepted' => [200, self::VALID_KEY, 'success', true];
        yield 'refused' => [401, 'secret-du-fournisseur', 'error', false];
        yield 'too many' => [429, 'secret-du-fournisseur', 'warning', true];
        yield 'a breakdown' => [500, 'secret-du-fournisseur', 'warning', true];
    }

    #[DataProvider('savedKeys')]
    public function testARefusedKeyAloneIsNotKept(int $status, string $answer, string $type, bool $isKept): void
    {
        $this->saveKey('reportedip', $status, $answer);

        $flash = FlashMessage::get();
        $this->assertSame($type, $flash['type'] ?? null);
        $this->assertSame($isKept, $this->credentials()->has('reportedip'));
        $this->assertNoSecretIn(($flash['message'] ?? '') . $this->card() . $this->events());
    }

    #[DataProvider('savedKeys')]
    public function testASavedKeyIsTestedAndKept(int $status, string $answer, string $type, bool $wouldBeSaved): void
    {
        $this->saveKey('reportedip', 200, self::VALID_KEY);
        $this->harness->http->answer($status, $answer);

        $this->post('/second-avis/cle/tester', ['service' => 'reportedip']);

        $flash = FlashMessage::get();
        $this->assertSame($type, $flash['type'] ?? null);
        $this->assertTrue($this->credentials()->has('reportedip'), $wouldBeSaved ? 'as it would be' : 'refused later');
        $this->assertNoSecretIn($flash['message'] ?? '');
    }

    public function testAKeyIsNeitherSavedEmptyNorForAnUnknownServiceAndTestingNoneSaysSo(): void
    {
        $this->saveKey('reportedip', 200, self::VALID_KEY, ' ');
        $this->assertSame('error', FlashMessage::get()['type'] ?? null);
        $this->saveKey('un-autre', 200, self::VALID_KEY);
        $this->assertSame('error', FlashMessage::get()['type'] ?? null);
        $this->post('/second-avis/service', ['service' => 'reportedip']);
        $this->post('/second-avis/cle/tester', ['service' => 'reportedip']);
        $this->assertSame('warning', FlashMessage::get()['type'] ?? null);

        $this->assertSame([], $this->harness->http->requests);
        $this->assertSame([], $this->stored()['credentials']);
    }

    public function testDroppingTheKeyAsksForAnother(): void
    {
        $this->saveKey('reportedip', 200, self::VALID_KEY);

        $this->post('/second-avis/cle/retirer', ['service' => 'reportedip']);

        $this->assertFalse($this->credentials()->has('reportedip'));
        $event = $this->journal()->findLatestEvent('core', 'firewall_reputation_key_removed');
        $this->assertSame(1, (int) ($event['user_account_id'] ?? 0), 'who did it');
        $this->assertStringContainsString('Clé API ReportedIP', $this->card());
    }

    /** Another superadmin chose another service since the page was opened. */
    public function testAButtonActsOnTheServiceItNamedOrOnNone(): void
    {
        $this->saveKey('reportedip', 200, self::VALID_KEY);
        $this->assertSame(2, substr_count($this->card(), 'name="service" value="reportedip"'));
        $this->saveKey('abuseipdb', 200, '{"data":{"abuseConfidenceScore":0}}');
        $asked = count($this->harness->http->requests);

        foreach (['/cle/retirer', '/cle/tester'] as $path) {
            $this->post('/second-avis' . $path, ['service' => 'reportedip']);
            $flash = FlashMessage::get();
            $this->assertSame('error', $flash['type'] ?? null);
            $this->assertStringContainsString("rien n'a été fait", $flash['message'] ?? '');
        }

        $this->assertTrue($this->credentials()->has('reportedip'));
        $this->assertTrue($this->credentials()->has('abuseipdb'));
        $this->assertCount($asked, $this->harness->http->requests);
    }

    public function testAListWhoseFileCannotBeDeletedIsNoLongerConsultedAndThePageSaysSo(): void
    {
        $this->harness->saveCrowdSecAccess();
        $this->harness->storage = UnremovableFiles::root();

        $this->post('/second-avis/crowdsec/retirer', []);

        $flash = FlashMessage::get();
        $this->assertSame('warning', $flash['type'] ?? null);
        $this->assertStringContainsString("n'est plus consultée", $flash['message'] ?? '');
        $this->assertFalse($this->credentials()->has(SecondOpinion::CROWDSEC));
    }

    public function testTheThresholdIsChangedWithinItsRange(): void
    {
        $this->saveKey('reportedip', 200, self::VALID_KEY);

        $this->post('/second-avis/seuil', ['threshold' => '60']);
        $this->assertSame('success', FlashMessage::get()['type'] ?? null);
        foreach (['24', '101', '60.5', 'beaucoup', '', ['80']] as $refused) {
            $this->post('/second-avis/seuil', ['threshold' => $refused]);
            $this->assertSame('error', FlashMessage::get()['type'] ?? null);
        }

        $this->assertStringContainsString('value="60"', $this->card());
    }

    /** @return iterable<string, array{int, string}> */
    public static function problems(): iterable
    {
        yield 'the key' => [401, 'ReportedIP a refusé la clé.'];
        yield 'too many' => [429, "ReportedIP n'accepte plus de consultation"];
        yield 'a breakdown' => [500, "ReportedIP n'a pas répondu"];
    }

    #[DataProvider('problems')]
    public function testWhatStopsTheServiceIsSaid(int $status, string $words): void
    {
        $this->harness->askReportedIp(0);
        $this->assertStringNotContainsString('firewall-reputation-problem', $this->card());
        $this->harness->http->answer($status, 'secret-du-fournisseur');
        $this->harness->send('/wp-login.php');

        $card = $this->card();

        $this->assertStringContainsString($words, $this->text($card));
        $this->assertNoSecretIn($card . $this->events());
    }

    public function testADaysQuotaSpentIsSaid(): void
    {
        $this->harness->askReportedIp(0);
        $this->harness->pdo->prepare('INSERT INTO firewall_daily_counts (count_date, counter, total) VALUES (?, ?, ?)')
            ->execute([gmdate('Y-m-d'), SecondOpinion::quotaCounter('reportedip'), 1000]);

        $card = $this->text($this->card());

        $this->assertStringContainsString("1 000 consultations aujourd'hui sur 1 000", $card);
        $this->assertStringContainsString('Les consultations du jour sont épuisées.', $card);
    }

    /** The page is where a superadmin goes when something is wrong: it must open then. */
    public function testASecondOpinionThatCannotBeReadLeavesTheRestOfThePage(): void
    {
        $this->harness->scan();
        $this->harness->pdo->exec('DROP TABLE firewall_credentials');

        $page = $this->page();

        $this->assertStringContainsString('id="firewall-second-opinion-unreadable"', $page);
        $this->assertStringNotContainsString(self::OPINION . '/', $page);
        $this->assertStringContainsString('id="firewall-allowlist"', $page);
        $this->assertStringContainsString(FirewallHarness::VISITOR, $page);
        $this->assertStringNotContainsString('aucun second avis', $page, 'not known, so not said');
        $this->assertStringContainsString('waf_opinion_failed', $this->events());
    }

    // ————— The honeypots and the badges —————

    public function testTheHoneypotsAreCountedWithWhoConfirmedThem(): void
    {
        $this->fillAHoneypot('203.0.113.1');
        $this->assertStringContainsString(
            '1 honeypot rempli refus du formulaire seulement : aucun second avis',
            $this->text($this->page())
        );

        $this->harness->askReportedIp(10);
        $this->fillAHoneypot('203.0.113.2');
        $this->assertStringContainsString(
            '2 honeypots remplis aucun confirmé par le second avis',
            $this->text($this->page())
        );

        $this->harness->putOnTheList('203.0.113.3', '203.0.113.4');
        $this->fillAHoneypot('203.0.113.3');
        $this->assertStringContainsString('dont 1 confirmé par CrowdSec', $this->text($this->page()));

        $this->fillAHoneypot('203.0.113.4');
        $this->harness->askReportedIp(92);
        $this->fillAHoneypot('203.0.113.5');
        $page = $this->text($this->page());
        $this->assertStringContainsString(
            '5 honeypots remplis dont 3 confirmés (CrowdSec 2, ReportedIP 1)',
            $page
        );
        $this->assertStringContainsString('Honeypot rempli Absente de la liste CrowdSec ReportedIP 92', $page);
    }

    public function testEachSourceSaysWhatWasAskedAboutIt(): void
    {
        $this->harness->scan('203.0.113.1');
        $this->harness->putOnTheList('203.0.113.2');
        $this->harness->scan('203.0.113.2');
        $this->harness->scan('203.0.113.3');
        $this->harness->askReportedIp(0);
        $this->harness->scan('203.0.113.4');
        $this->harness->askReportedIp(40);
        $this->harness->scan('203.0.113.5');
        $this->harness->askReportedIp(100);
        $this->harness->scan('203.0.113.6');

        $this->assertSame([
            '203.0.113.1' => [],
            '203.0.113.2' => ['Liste CrowdSec' => 'bad'],
            '203.0.113.3' => ['Absente de la liste CrowdSec' => 'good'],
            '203.0.113.4' => ['Absente de la liste CrowdSec' => 'good', 'ReportedIP 0' => 'good'],
            '203.0.113.5' => ['Absente de la liste CrowdSec' => 'good', 'ReportedIP 40' => 'neutral'],
            '203.0.113.6' => ['Absente de la liste CrowdSec' => 'neutral', 'ReportedIP 100' => 'bad'],
        ], $this->badges());
        $this->assertStringContainsString(
            '<span class="badge text-bg-danger">ReportedIP 100</span>',
            $this->page()
        );
    }

    /** A week outlives the score, which is kept a day: the badge keeps the name, without the number. */
    public function testTheNameOfWhoConfirmedStaysAsLongAsTheSourceIsHeldBack(): void
    {
        $this->harness->askReportedIp(100);
        $this->harness->send('/wp-login.php');
        $this->assertSame(['ReportedIP 100' => 'bad'], $this->badges()[FirewallHarness::VISITOR]);

        $this->harness->sources->forgetReputations($this->harness->now->modify('+1 day'));
        $this->harness->sources->forgetConfirmations($this->harness->now->modify('+1 day'));
        $this->assertSame(['ReportedIP' => 'bad'], $this->badges()[FirewallHarness::VISITOR]);
        $this->assertNull($this->harness->source()?->reputationScore);

        $this->harness->sources->forgetConfirmations($this->harness->now->modify('+8 days'));
        $this->assertNull($this->harness->source()?->confirmedBy);
        $this->assertSame(1, $this->harness->source()?->offenceCount, 'the offence still counts');
    }

    public function testLiftingForgetsWhoConfirmedIt(): void
    {
        $this->harness->askReportedIp(100);
        $this->harness->send('/wp-login.php');
        $this->assertSame(FirewallTier::OneWeek, $this->harness->source()?->tier);

        $this->post('/lever', ['source' => $this->hash(FirewallHarness::VISITOR)]);

        $this->assertNull($this->harness->source()?->confirmedBy);
    }

    // ————— Helpers —————

    /** @return array<string, string> */
    private function access(): array
    {
        return ['url' => self::INTEGRATION, 'username' => self::USERNAME, 'password' => self::PASSWORD];
    }

    private function saveAccess(int $status, string $answer): void
    {
        $this->harness->http->answer($status, $answer);
        $this->post('/second-avis/crowdsec', $this->access());
    }

    private function saveKey(string $service, int $status, string $answer, string $key = self::KEY): void
    {
        $this->harness->http->answer($status, $answer);
        $this->post('/second-avis/cle', ['service' => $service, 'key' => $key]);
    }

    private function plan(string $runAt): void
    {
        (new SchedulerRepository($this->harness->pdo))->create(
            'core',
            DownloadBlocklistHandler::TASK_KEY,
            $runAt,
            null,
            DownloadBlocklistHandler::REFERENCE
        );
    }

    private function fillAHoneypot(string $address): void
    {
        $firewall = $this->harness->firewall();
        $firewall->intercept($this->harness->request('/contact', method: 'POST', address: $address), false);
        $firewall->noteFilledHoneypot();
        $firewall->recordOutcome(false, false);
    }

    private function card(): string
    {
        $page = $this->page();
        $start = strpos($page, 'id="firewall-second-opinion"');
        $end = strpos($page, 'id="firewall-allowlist"');
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);

        return substr($page, $start, $end - $start);
    }

    /** @return array<string, array<string, string>> address => badge => tone */
    private function badges(): array
    {
        $badges = [];
        foreach ($this->overview()->heldBack($this->harness->now) as $source) {
            $badges[(string) $source->address] = array_column($source->badges, 'tone', 'label');
        }
        ksort($badges);

        return $badges;
    }

    private function credentials(): CredentialRepository
    {
        return new CredentialRepository($this->harness->pdo, $this->harness->encryption);
    }

    /** @return array{credentials: list<mixed>, settings: list<mixed>} */
    private function stored(): array
    {
        return [
            'credentials' => array_values(
                $this->harness->pdo->query('SELECT * FROM firewall_credentials')->fetchAll(\PDO::FETCH_ASSOC)
            ),
            'settings' => array_values($this->harness->pdo->query(
                "SELECT setting_key, setting_value FROM settings WHERE setting_key LIKE 'firewall_%'"
            )->fetchAll(\PDO::FETCH_ASSOC)),
        ];
    }

    private function events(): string
    {
        return (string) json_encode(
            $this->harness->pdo->query('SELECT * FROM event_log')->fetchAll(\PDO::FETCH_ASSOC),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
    }

    private function assertNoSecretIn(string $text): void
    {
        foreach (
            [self::INTEGRATION, self::USERNAME, self::PASSWORD, self::KEY, 'clef-de-test', 'secret-du-fournisseur'] as $secret
        ) {
            $this->assertStringNotContainsString($secret, $text);
        }
    }
}
