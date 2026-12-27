<?php

declare(strict_types=1);

namespace Tests\Core\Security\Firewall;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Http\Request;
use Core\Http\Response;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Security\EncryptionService;
use Core\Security\Firewall\AddressRange;
use Core\Security\Firewall\FailureNotice;
use Core\Security\Firewall\Firewall;
use Core\Security\Firewall\FirewallFactory;
use Core\Security\Firewall\FirewallMode;
use Core\Security\Firewall\FirewallSettings;
use Core\Security\Firewall\FirewallSource;
use Core\Security\Firewall\FirewallSourceRepository;
use Core\Security\Firewall\SecondOpinion\Blocklist;
use Core\Security\Firewall\SecondOpinion\CredentialRepository;
use Core\Security\Firewall\SecondOpinion\CrowdSecAccess;
use Core\Security\Firewall\SecondOpinion\OpinionSettings;
use Core\Security\Firewall\SecondOpinion\ReportedIpService;
use Core\Security\Firewall\SecondOpinion\SecondOpinion;
use Core\Security\Firewall\SecondOpinion\SecondOpinionFactory;
use Tests\TestTwig;

/**
 * The real firewall over a test database and a clock the test moves. One
 * visitor per address, all from the documentation ranges.
 */
final class FirewallHarness
{
    public const VISITOR = '203.0.113.9';

    public readonly SettingService $settings;
    public readonly FirewallSettings $firewallSettings;
    public readonly EncryptionService $encryption;
    public readonly FirewallSourceRepository $sources;
    public \DateTimeImmutable $now;
    /** @var array<string, string> */
    public array $server = [];
    /** What the second opinion's services answer. Nothing leaves the machine. */
    public readonly FakeHttpClient $http;
    public string $storage;

    public function __construct(public readonly \PDO $pdo, FirewallMode $mode = FirewallMode::Active)
    {
        $this->settings = new SettingService(new SettingRepository($pdo));
        FirewallSettings::declare($this->settings);
        FailureNotice::declare($this->settings);
        OpinionSettings::declare($this->settings);
        // The human check has its own tests, and counts in real seconds.
        $this->settings->register('human_check_min_delay_seconds', '0', 'number', 'Délai', 'Délai.');
        $this->firewallSettings = new FirewallSettings($this->settings);
        $this->firewallSettings->setMode($mode);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->sources = new FirewallSourceRepository($pdo);
        $this->http = new FakeHttpClient();
        $this->storage = sys_get_temp_dir() . '/firewall_' . bin2hex(random_bytes(6));
        // The real clock to start from: the human check's own window reads it.
        $this->now = new \DateTimeImmutable('now');
    }

    public function __destruct()
    {
        $this->blocklist()->remove();
        foreach (['/core/firewall', '/core', ''] as $directory) {
            if (is_dir($this->storage . $directory)) {
                rmdir($this->storage . $directory);
            }
        }
    }

    public function secondOpinion(): SecondOpinionFactory
    {
        return new SecondOpinionFactory(
            $this->pdo,
            $this->settings,
            new JournalService(new JournalRepository($this->pdo)),
            $this->encryption,
            $this->storage,
            $this->http
        );
    }

    public function blocklist(): Blocklist
    {
        return new Blocklist($this->storage . '/core/firewall');
    }

    public function saveCrowdSecAccess(): void
    {
        $access = CrowdSecAccess::of(
            'https://admin.api.crowdsec.net/v1/integrations/00000000-test/content',
            'visiteur',
            'mot-de-passe'
        );
        assert($access !== null);
        (new CredentialRepository($this->pdo, $this->encryption))->save(SecondOpinion::CROWDSEC, $access->toJson());
    }

    /** @param string ...$entries addresses and blocks; with the access without which no list is consulted */
    public function putOnTheList(string ...$entries): void
    {
        $this->saveCrowdSecAccess();
        $this->blocklist()->replace(array_map(static function (string $entry): string {
            $range = AddressRange::parse($entry);
            assert($range !== null);

            return Blocklist::record($range);
        }, array_values($entries)), $this->now);
    }

    /** ReportedIP chosen with a key, answering this score. */
    public function askReportedIp(int $score): void
    {
        (new CredentialRepository($this->pdo, $this->encryption))->save(ReportedIpService::ID, 'clef-de-test');
        (new OpinionSettings($this->settings))->setService(ReportedIpService::ID);
        $this->http->answer(200, (string) json_encode(['data' => ['abuseConfidencePercentage' => $score]]));
    }

    public function advance(string $by): void
    {
        $this->now = $this->now->modify($by);
    }

    /** A fresh one each time, as each request builds its own. */
    public function firewall(?\PDO $pdo = null): Firewall
    {
        return FirewallFactory::create(
            $pdo ?? $this->pdo,
            $this->settings,
            $this->encryption,
            new JournalService(new JournalRepository($this->pdo)),
            static function (): \Twig\Environment {
                $twig = TestTwig::create();
                $twig->addGlobal('site_name', 'Unité de test');
                $twig->addGlobal('short_name', 'TEST');

                return $twig;
            },
            $this->secondOpinion()->secondOpinion(),
            fn(): \DateTimeImmutable => $this->now
        );
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     */
    public function request(
        string $path,
        array $query = [],
        array $body = [],
        string $method = 'GET',
        string $address = self::VISITOR
    ): Request {
        $uri = $path . ($query === [] ? '' : '?' . http_build_query($query));
        // JournalService reads the superglobal, like every journal line.
        $_SERVER['REMOTE_ADDR'] = $address;

        return new Request($method, $path, $query, $body, [], [
            'REMOTE_ADDR' => $address,
            'SERVER_ADDR' => '192.0.2.1',
            'REQUEST_URI' => $uri,
        ] + $this->server);
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     */
    public function send(
        string $path,
        array $query = [],
        array $body = [],
        string $method = 'GET',
        string $address = self::VISITOR,
        bool $identified = false
    ): ?Response {
        return $this->firewall()->intercept($this->request($path, $query, $body, $method, $address), $identified);
    }

    /** One scan: enough probes for an offence. */
    public function scan(string $address = self::VISITOR): ?Response
    {
        $this->send('/wp-login.php', address: $address);

        return $this->send('/.env', address: $address);
    }

    public function source(string $address = self::VISITOR): ?FirewallSource
    {
        return $this->sources->find(Firewall::sourceHash($this->encryption, $address));
    }

    public function count(string $counter): int
    {
        $stmt = $this->pdo->prepare('SELECT COALESCE(SUM(total), 0) FROM firewall_daily_counts WHERE counter = ?');
        $stmt->execute([$counter]);

        return (int) $stmt->fetchColumn();
    }

    /** @return list<array<string, mixed>> */
    public function events(): array
    {
        return array_values($this->pdo->query(
            "SELECT * FROM event_log WHERE event_type LIKE 'waf_%' ORDER BY id"
        )->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * What the browser does with the check page: reads the form, solves the
     * puzzle.
     *
     * @return array<string, string>
     */
    public static function solve(Response $page): array
    {
        $dom = \Dom\HTMLDocument::createFromString($page->getBody(), LIBXML_NOERROR);
        $body = [];
        foreach ($dom->querySelectorAll('form input[name]') as $input) {
            $body[(string) $input->getAttribute('name')] = (string) $input->getAttribute('value');
        }
        $puzzle = json_decode(
            (string) $dom->querySelector('#firewall-check')?->getAttribute('data-puzzle'),
            true,
            flags: JSON_THROW_ON_ERROR
        );
        $body['proof'] = self::proof($puzzle);

        return $body;
    }

    /** @param array<string, mixed> $puzzle */
    public static function proof(array $puzzle): string
    {
        for ($number = 0; $number <= $puzzle['maxnumber']; $number++) {
            if (hash('sha256', $puzzle['salt'] . $number) === $puzzle['challenge']) {
                return base64_encode((string) json_encode(['number' => $number] + $puzzle));
            }
        }
        throw new \LogicException('The puzzle has no answer.');
    }
}
