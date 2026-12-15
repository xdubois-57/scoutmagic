<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Mail\Transport;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailPurpose;
use Core\Mail\MailTransportInterface;
use Core\Mail\Transport\DomainPreferences;
use Core\Mail\Transport\LaneChainRepository;
use Core\Mail\Transport\MailboxProviderRepository;
use Core\Mail\Transport\MailFamily;
use Core\Mail\Transport\MailLane;
use Core\Mail\Transport\MailProvider;
use Core\Mail\Transport\MailProviderDirectory;
use Core\Mail\Transport\MailProviderRepository;
use Core\Mail\Transport\MailRoutingRuleRepository;
use Core\Mail\Transport\MailRoutingTarget;
use Core\Mail\Transport\MailTransportChain;
use Core\Mail\Transport\ProviderConnections;
use Core\Mail\Transport\ProviderHealth;
use Core\Mail\Transport\ProviderHealthRepository;
use Core\Mail\Transport\RoutingDiagnostic;
use Core\Mail\Transport\SendCounterRepository;
use Core\Mail\Transport\TransportConfigurator;
use Core\Security\EncryptionService;
use PHPMailer\PHPMailer\PHPMailer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * « Tester une adresse » (issue #1831, analysis §3.5) — what each lane
 * would do for one recipient, right now, without sending.
 *
 * **The diagnosis is only worth anything if it is the send path's answer**,
 * so the relays here are filtered by the real chain (enabled, configured,
 * quota, breaker) and the rule comes from the real resolver over the real
 * tables. And it must leave no trace: the domain typed is never noted in
 * the MX cache, and nothing about it reaches the journal.
 */
#[Group('database')]
class RoutingDiagnosticTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private MailProviderRepository $providers;
    private LaneChainRepository $chains;
    private SendCounterRepository $counters;
    private SettingService $settings;
    private MailRoutingRuleRepository $rules;
    private ProviderHealthRepository $health;
    /** @var array<string, string> */
    private array $secrets = [];
    private int $brevo;
    private int $mailjet;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->providers = new MailProviderRepository($this->pdo);
        $this->chains = new LaneChainRepository($this->pdo);
        $this->counters = new SendCounterRepository($this->pdo);
        $this->settings = new SettingService(new SettingRepository($this->pdo));
        $this->rules = new MailRoutingRuleRepository($this->pdo, $this->encryption);
        $this->health = new ProviderHealthRepository($this->pdo);

        $this->brevo = $this->addRelay('Brevo', 'smtp.brevo.test', dailyQuota: 300);
        $this->mailjet = $this->addRelay('Mailjet', 'smtp.mailjet.test', dailyQuota: 200);
        foreach (MailLane::ordered() as $lane) {
            $this->chains->append($lane, $this->brevo, true);
            $this->chains->append($lane, $this->mailjet, true);
        }
    }

    // ── what was typed ───────────────────────────────────────────────────

    /** @return array<string, array{string, ?string}> */
    public static function inputs(): array
    {
        return [
            'an address' => ['prenom@hotmail.be', 'hotmail.be'],
            'a bare domain' => ['domaine-exemple.be', 'domaine-exemple.be'],
            'case and spaces' => ['  Prenom@Domaine-Exemple.BE. ', 'domaine-exemple.be'],
            'empty' => ['   ', null],
            'no dot' => ['localhost', null],
            'an address without a domain' => ['prenom@', null],
            'a space inside' => ['prenom @hotmail.be', null],
            'markup in the domain' => ['prenom@<b>exemple.be', null],
            'only the domain is kept' => ['<b>prenom</b>@exemple.be', 'exemple.be'],
            'far too long' => [str_repeat('a', 400) . '@exemple.be', null],
        ];
    }

    #[DataProvider('inputs')]
    public function testTheInputIsReducedToADomainOrRefused(string $input, ?string $expected): void
    {
        $this->assertSame($expected, RoutingDiagnostic::domainOf($input));
    }

    public function testAnInternationalisedDomainIsMatchedInItsAsciiForm(): void
    {
        if (!function_exists('idn_to_ascii')) {
            $this->markTestSkipped('intl is not installed: the screen asks for the xn-- form instead.');
        }

        $this->assertSame('xn--socit-esab.be', RoutingDiagnostic::domainOf('prenom@société.be'));
    }

    // ── the rule each lane retains ───────────────────────────────────────

    public function testWithoutAnyExceptionEveryLaneKeepsItsUsualOrder(): void
    {
        $result = $this->diagnostic()->diagnose('domaine-exemple.be');

        $this->assertSame('domaine-exemple.be', $result['domain']);
        $this->assertNull($result['family']);
        $this->assertSame(['authentication', 'transactional', 'bulk'], array_column($result['lanes'], 'key'));
        foreach ($result['lanes'] as $lane) {
            $this->assertSame('Aucune exception', $lane['rule']);
            $this->assertSame(['Brevo', 'Mailjet'], $lane['order']);
            $this->assertNull($lane['note']);
        }
    }

    public function testAnExactDomainExceptionWinsAndLeavesItsEmptyLanesOnTheUsualOrder(): void
    {
        $this->manual(MailRoutingTarget::family(MailFamily::Microsoft), $this->everywhere($this->mailjet));
        $this->manual(MailRoutingTarget::domain('hotmail.be'), ['transactional' => $this->mailjet]);

        $lanes = $this->byLane($this->diagnostic()->diagnose('hotmail.be'));

        $this->assertSame('Exception manuelle : domaine exact — ordre habituel', $lanes['authentication']['rule']);
        $this->assertSame(['Brevo', 'Mailjet'], $lanes['authentication']['order']);
        $this->assertSame('Exception manuelle : domaine exact', $lanes['transactional']['rule']);
        $this->assertSame(['Mailjet', 'Brevo'], $lanes['transactional']['order']);
        $this->assertSame(
            ['Brevo', 'Mailjet'],
            $lanes['bulk']['order'],
            'The family rule is not consulted under an exact exception, even where it leaves a lane empty (D2).'
        );
    }

    public function testAFamilyIsRecognisedByItsPublicAlias(): void
    {
        $this->manual(MailRoutingTarget::family(MailFamily::Microsoft), $this->everywhere($this->mailjet));

        $result = $this->diagnostic()->diagnose('hotmail.be');

        $this->assertSame('Microsoft', $result['family']);
        $this->assertSame('domaine public connu', $result['origin']);
        foreach ($result['lanes'] as $lane) {
            $this->assertSame('Exception manuelle : famille Microsoft', $lane['rule']);
            $this->assertSame(['Mailjet', 'Brevo'], $lane['order']);
        }
    }

    public function testAFamilyRecognisedByTheMxCacheSaysWhenItWasChecked(): void
    {
        $cache = new MailboxProviderRepository($this->pdo, $this->encryption);
        $cache->note('entreprise-exemple.be', new \DateTimeImmutable('2026-12-01 08:00:00'));
        $cache->recordResolved('entreprise-exemple.be', 'outlook.com', new \DateTimeImmutable('2026-12-13 04:10:00'));
        $this->manual(MailRoutingTarget::family(MailFamily::Microsoft), ['bulk' => $this->mailjet]);

        $result = $this->diagnostic()->diagnose('entreprise-exemple.be');
        $lanes = $this->byLane($result);

        $this->assertSame('Microsoft', $result['family']);
        $this->assertSame('reconnu par ses serveurs de messagerie (MX, vérifié le 13/12)', $result['origin']);
        $this->assertSame('Exception manuelle : famille Microsoft — ordre habituel', $lanes['authentication']['rule']);
        $this->assertSame(['Mailjet', 'Brevo'], $lanes['bulk']['order']);
    }

    public function testADomainTheMxTaskCouldNotAttributeIsUnrecognised(): void
    {
        $cache = new MailboxProviderRepository($this->pdo, $this->encryption);
        $cache->note('fai-exemple.be', new \DateTimeImmutable('2026-12-01 08:00:00'));
        $cache->recordResolved('fai-exemple.be', null, new \DateTimeImmutable('2026-12-13 04:10:00'));

        $result = $this->diagnostic()->diagnose('fai-exemple.be');

        $this->assertNull($result['family']);
        $this->assertSame('fournisseur non reconnu', $result['origin']);
    }

    public function testADomainNotYetCheckedSaysSo(): void
    {
        $cache = new MailboxProviderRepository($this->pdo, $this->encryption);
        $cache->note('noted-exemple.be', new \DateTimeImmutable('2026-12-01 08:00:00'));

        $this->assertSame(
            'pas encore identifié — vérification prévue',
            $this->diagnostic()->diagnose('noted-exemple.be')['origin']
        );
        $this->assertSame(
            'pas encore identifié — vérification prévue',
            $this->diagnostic()->diagnose('never-seen-exemple.be')['origin']
        );
    }

    public function testTheSeedBoxesOnlySpeakForTheMailingLane(): void
    {
        $this->rules->putSeed(MailRoutingTarget::family(MailFamily::Google), $this->mailjet, new \DateTimeImmutable());

        $lanes = $this->byLane($this->diagnostic()->diagnose('gmail.com'));

        $this->assertSame('Boîtes témoins : famille Google', $lanes['bulk']['rule']);
        $this->assertSame(['Mailjet', 'Brevo'], $lanes['bulk']['order']);
        $this->assertSame('Aucune exception', $lanes['authentication']['rule']);
        $this->assertSame(['Brevo', 'Mailjet'], $lanes['authentication']['order']);
        $this->assertSame('Aucune exception', $lanes['transactional']['rule']);
    }

    // ── availability right now ───────────────────────────────────────────

    public function testARelayWhoseQuotaIsSpentIsLeftOutWithItsReason(): void
    {
        $this->manual(MailRoutingTarget::family(MailFamily::Microsoft), $this->everywhere($this->mailjet));
        for ($i = 0; $i < 200; $i++) {
            $this->counters->increment($this->mailjet, MailLane::Transactional);
        }

        foreach ($this->diagnostic()->diagnose('outlook.com')['lanes'] as $lane) {
            $this->assertSame(['Brevo'], $lane['order'], $lane['key']);
            $this->assertSame('Mailjet indisponible (quota du jour épuisé) : ordre habituel.', $lane['note']);
        }
    }

    public function testARelayDisabledInTheLaneIsNamedAsSuch(): void
    {
        $this->manual(MailRoutingTarget::family(MailFamily::Yahoo), ['bulk' => $this->mailjet]);
        $this->chains->setEnabled(MailLane::Bulk, $this->mailjet, false);

        $lanes = $this->byLane($this->diagnostic()->diagnose('yahoo.fr'));

        $this->assertSame(['Brevo'], $lanes['bulk']['order']);
        $this->assertSame('Mailjet indisponible (désactivé dans cette voie) : ordre habituel.', $lanes['bulk']['note']);
        $this->assertNull($lanes['transactional']['note'], 'Nothing is designated there.');
    }

    public function testARelayHeldOutByTheBreakerIsNamedAsSuch(): void
    {
        $this->manual(MailRoutingTarget::family(MailFamily::Apple), ['authentication' => $this->mailjet]);
        for ($i = 0; $i < ProviderHealth::FAILURES_BEFORE_OPEN; $i++) {
            $this->health->recordFailure($this->mailjet, 'SMTP connect() failed.');
        }

        $lanes = $this->byLane($this->diagnostic()->diagnose('icloud.com'));

        $this->assertSame(['Brevo'], $lanes['authentication']['order']);
        $this->assertSame(
            'Mailjet indisponible (mis à l’écart après des échecs) : ordre habituel.',
            $lanes['authentication']['note']
        );
    }

    public function testADeletedRelayIsSaidToBeGone(): void
    {
        $this->manual(MailRoutingTarget::family(MailFamily::Proton), ['bulk' => 999]);

        $lanes = $this->byLane($this->diagnostic()->diagnose('proton.me'));

        $this->assertSame(['Brevo', 'Mailjet'], $lanes['bulk']['order']);
        $this->assertSame('Relais supprimé : ordre habituel.', $lanes['bulk']['note']);
    }

    public function testALaneWithNothingUsableSaysSoInsteadOfAnOrder(): void
    {
        $this->chains->setEnabled(MailLane::Transactional, $this->mailjet, false);
        for ($i = 0; $i < 300; $i++) {
            $this->counters->increment($this->brevo, MailLane::Transactional);
        }

        $lanes = $this->byLane($this->diagnostic()->diagnose('domaine-exemple.be'));

        $this->assertSame([], $lanes['transactional']['order']);
        $this->assertSame('Aucun relais disponible maintenant dans cette voie.', $lanes['transactional']['note']);
    }

    /**
     * The diagnosis and the send path agree, case by case: the first relay
     * the diagnosis announces is the one a real message is handed to.
     */
    public function testTheFirstRelayAnnouncedIsTheOneTheChainTries(): void
    {
        $this->manual(MailRoutingTarget::family(MailFamily::Microsoft), ['transactional' => $this->mailjet]);

        $announced = $this->byLane($this->diagnostic()->diagnose('live.be'))['transactional']['order'][0];

        $delivery = $this->recordingTransport();
        $mail = new PHPMailer(true);
        $mail->addAddress('prenom@live.be');
        $this->chain($delivery)->deliver($mail, MailPurpose::Ordinary);

        $this->assertSame('Mailjet', $announced);
        $this->assertSame(['smtp.mailjet.test'], $delivery->attemptedHosts);
    }

    // ── no trace ─────────────────────────────────────────────────────────

    public function testTheDomainTestedIsNeitherNotedNorJournalled(): void
    {
        $this->diagnostic()->diagnose('dupont-famille-exemple.be');

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM mail_domain_providers')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM event_log')->fetchColumn());
    }

    public function testUnreadableRulesAreSaidAndJournalledWithoutTheDomain(): void
    {
        $this->pdo->exec('DROP TABLE mail_routing_rules');

        $result = $this->diagnostic()->diagnose('dupont-famille-exemple.be');

        foreach ($result['lanes'] as $lane) {
            $this->assertStringStartsWith('Exceptions illisibles', $lane['rule']);
            $this->assertSame(['Brevo', 'Mailjet'], $lane['order']);
        }
        $rows = $this->pdo->query('SELECT * FROM event_log')->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $rows, 'One line, not one per lane.');
        $this->assertStringNotContainsString('dupont', (string) json_encode($rows));
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private function diagnostic(): RoutingDiagnostic
    {
        $preferences = new DomainPreferences(
            $this->rules,
            new MailboxProviderRepository($this->pdo, $this->encryption)
        );

        return new RoutingDiagnostic(
            $preferences,
            $this->chain($this->recordingTransport(), $preferences),
            $this->directory(),
            new JournalService(new JournalRepository($this->pdo))
        );
    }

    private function directory(): MailProviderDirectory
    {
        return new MailProviderDirectory($this->providers, new ProviderConnections($this->secrets), $this->settings);
    }

    private function chain(MailTransportInterface $delivery, ?DomainPreferences $preferences = null): MailTransportChain
    {
        $connections = new ProviderConnections($this->secrets);

        return new MailTransportChain(
            $this->directory(),
            $this->chains,
            $this->counters,
            new TransportConfigurator($connections),
            $delivery,
            null,
            $this->health,
            null,
            $preferences ?? new DomainPreferences($this->rules)
        );
    }

    private function addRelay(string $name, string $host, ?int $dailyQuota = null): int
    {
        $id = $this->providers->create($name, $dailyQuota, 50, 10);
        $prefix = ProviderConnections::prefixFor($id);
        $this->secrets[$prefix . '_host'] = $host;
        $this->secrets[$prefix . '_port'] = '587';
        $this->secrets[$prefix . '_user'] = 'user@' . $host;
        $this->secrets[$prefix . '_password'] = 'secret';

        return $id;
    }

    /** @param array<string, ?int> $providers */
    private function manual(MailRoutingTarget $target, array $providers): void
    {
        $this->rules->createManual($target, $providers, 7, new \DateTimeImmutable());
    }

    /** @return array<string, int> */
    private function everywhere(int $providerId): array
    {
        return ['authentication' => $providerId, 'transactional' => $providerId, 'bulk' => $providerId];
    }

    /**
     * @param array{lanes: list<array{key: string, label: string, rule: string, order: list<string>,
     *     note: ?string}>} $result
     * @return array<string, array{key: string, label: string, rule: string, order: list<string>, note: ?string}>
     */
    private function byLane(array $result): array
    {
        return array_column($result['lanes'], null, 'key');
    }

    private function recordingTransport(): MailTransportInterface
    {
        return new class implements MailTransportInterface {
            /** @var list<string> */
            public array $attemptedHosts = [];

            public function deliver(PHPMailer $mail, MailPurpose $purpose): void
            {
                $this->attemptedHosts[] = $mail->Host;
            }
        };
    }
}
