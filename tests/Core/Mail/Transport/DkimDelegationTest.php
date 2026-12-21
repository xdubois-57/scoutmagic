<?php

declare(strict_types=1);

namespace Tests\Core\Mail\Transport;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailPurpose;
use Core\Mail\MailTransportInterface;
use Core\Mail\Probe\PinnedProviderTransport;
use Core\Mail\Transport\LaneChainRepository;
use Core\Mail\Transport\MailLane;
use Core\Mail\Transport\MailProvider;
use Core\Mail\Transport\MailProviderDirectory;
use Core\Mail\Transport\MailProviderRepository;
use Core\Mail\Transport\MailTransportChain;
use Core\Mail\Transport\ProviderConnections;
use Core\Mail\Transport\SendCounterRepository;
use Core\Mail\Transport\TransportConfigurator;
use PHPMailer\PHPMailer\PHPMailer;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * A relay that signs for the site gets no signature of the site's
 * (issue #1962).
 *
 * The observable is the assembled message itself — `preSend()` is what a
 * real delivery and the sandbox capture both run — so each case reads
 * whether THAT attempt carried a `DKIM-Signature:` header, not whether a
 * property was set.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class DkimDelegationTest extends TestCase
{
    private static string $keyPath = '';

    private \PDO $pdo;
    private MailProviderRepository $providers;
    private LaneChainRepository $chains;

    /** @var array<string, string> */
    private array $secrets = [];

    public static function setUpBeforeClass(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 1024, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        openssl_pkey_export($key, $pem);
        $path = tempnam(sys_get_temp_dir(), 'dkim');
        self::assertIsString($path);
        file_put_contents($path, $pem);
        self::$keyPath = $path;
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$keyPath !== '' && is_file(self::$keyPath)) {
            unlink(self::$keyPath);
        }
    }

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->providers = new MailProviderRepository($this->pdo);
        $this->chains = new LaneChainRepository($this->pdo);
    }

    public function testARelayStoredWithoutTheChoiceStillGetsTheSiteSignature(): void
    {
        $relay = $this->addRelay('Relais', 'smtp.relais.test');
        $this->enable(MailLane::Transactional, [$relay]);

        $this->assertFalse($this->directory()->find($relay)?->delegatesDkim, 'Off unless somebody ticks it.');

        $delivery = $this->assemblingTransport();
        $this->chain($delivery)->deliver($this->signedMessage(), MailPurpose::Ordinary);

        $this->assertSame(['smtp.relais.test' => true], $delivery->signed);
    }

    public function testADelegatingRelayGetsNoSignatureOfTheSite(): void
    {
        $relay = $this->addRelay('Brevo', 'smtp.brevo.test', delegates: true);
        $this->enable(MailLane::Bulk, [$relay]);

        $delivery = $this->assemblingTransport();
        $this->chain($delivery)->deliver($this->signedMessage(), MailPurpose::Bulk);

        $this->assertSame(['smtp.brevo.test' => false], $delivery->signed);
    }

    public function testTurningTheDelegationOffSignsAgain(): void
    {
        $relay = $this->addRelay('Brevo', 'smtp.brevo.test', delegates: true);
        $this->enable(MailLane::Bulk, [$relay]);
        $this->providers->update($relay, 'Brevo', null, 50, 10, false);

        $delivery = $this->assemblingTransport();
        $this->chain($delivery)->deliver($this->signedMessage(), MailPurpose::Bulk);

        $this->assertSame(['smtp.brevo.test' => true], $delivery->signed);
    }

    /**
     * From a delegating relay to one that is not: the fallback must get the
     * signature the first attempt was spared — on the same PHPMailer, whose
     * DKIM settings the first attempt cleared.
     */
    public function testAFallbackFromADelegatingRelaySignsAgain(): void
    {
        $brevo = $this->addRelay('Brevo', 'smtp.brevo.test', delegates: true);
        $other = $this->addRelay('Autre', 'smtp.autre.test');
        $this->enable(MailLane::Transactional, [$brevo, $other]);

        $delivery = $this->assemblingTransport(refuseHosts: ['smtp.brevo.test']);
        $this->chain($delivery)->deliver($this->signedMessage(), MailPurpose::Ordinary);

        $this->assertSame(['smtp.brevo.test' => false, 'smtp.autre.test' => true], $delivery->signed);
    }

    /** And the other way round: no signature computed for the first relay survives into the second. */
    public function testAFallbackToADelegatingRelayLeavesNoSignatureBehind(): void
    {
        $other = $this->addRelay('Autre', 'smtp.autre.test');
        $brevo = $this->addRelay('Brevo', 'smtp.brevo.test', delegates: true);
        $this->enable(MailLane::Transactional, [$other, $brevo]);

        $delivery = $this->assemblingTransport(refuseHosts: ['smtp.autre.test']);
        $this->chain($delivery)->deliver($this->signedMessage(), MailPurpose::Ordinary);

        $this->assertSame(['smtp.autre.test' => true, 'smtp.brevo.test' => false], $delivery->signed);
    }

    public function testTheLocalSendAfterADelegatingRelayStillSigns(): void
    {
        $brevo = $this->addRelay('Brevo', 'smtp.brevo.test', delegates: true);
        $this->enable(MailLane::Bulk, [$brevo, MailProvider::LOCAL_ID]);

        $delivery = $this->assemblingTransport(refuseHosts: ['smtp.brevo.test']);
        $this->chain($delivery)->deliver($this->signedMessage(), MailPurpose::Bulk);

        $this->assertSame(['smtp.brevo.test' => false, '' => true], $delivery->signed);
    }

    /** Nobody can delegate for the local send, even an object that says so. */
    public function testTheLocalSendIgnoresADelegationItCannotHave(): void
    {
        $local = new MailProvider(MailProvider::LOCAL_ID, 'Envoi local', '', 0, '', null, 50, 10, '', true);
        $mail = $this->signedMessage();

        (new TransportConfigurator(new ProviderConnections([])))->apply($mail, $local);

        $this->assertSame('exemple.test', $mail->DKIM_domain);
    }

    /** A site with no key signs nothing, through any relay — the decision never invents a signature. */
    public function testAMessageTheSiteDidNotSignStaysUnsigned(): void
    {
        $relay = $this->addRelay('Relais', 'smtp.relais.test');
        $this->enable(MailLane::Transactional, [$relay]);

        $delivery = $this->assemblingTransport();
        $this->chain($delivery)->deliver($this->message(), MailPurpose::Ordinary);

        $this->assertSame(['smtp.relais.test' => false], $delivery->signed);
    }

    /** A deliverability probe is pinned to one relay and follows that relay's choice. */
    public function testAProbeFollowsThePinnedRelaysChoice(): void
    {
        $brevo = $this->addRelay('Brevo', 'smtp.brevo.test', delegates: true);
        $other = $this->addRelay('Autre', 'smtp.autre.test');
        $configurator = new TransportConfigurator(new ProviderConnections($this->secrets));

        foreach ([$brevo => false, $other => true] as $id => $signs) {
            $provider = $this->directory()->find($id);
            $this->assertNotNull($provider);
            $delivery = $this->assemblingTransport();

            (new PinnedProviderTransport($provider, MailLane::Bulk, $configurator, $delivery))
                ->deliver($this->signedMessage(), MailPurpose::Bulk);

            $this->assertSame([$provider->host => $signs], $delivery->signed);
        }
    }

    private function addRelay(string $name, string $host, bool $delegates = false): int
    {
        $id = $this->providers->create($name, null, 50, 10, dkimDelegated: $delegates);
        $prefix = ProviderConnections::prefixFor($id);
        $this->secrets[$prefix . '_host'] = $host;
        $this->secrets[$prefix . '_port'] = '587';
        $this->secrets[$prefix . '_user'] = 'user@' . $host;
        $this->secrets[$prefix . '_password'] = 'secret';

        return $id;
    }

    /** @param array<int, int> $providerIds */
    private function enable(MailLane $lane, array $providerIds): void
    {
        foreach ($providerIds as $providerId) {
            $this->chains->append($lane, $providerId, true);
        }
    }

    private function directory(): MailProviderDirectory
    {
        return new MailProviderDirectory(
            $this->providers,
            new ProviderConnections($this->secrets),
            new SettingService(new SettingRepository($this->pdo))
        );
    }

    private function chain(MailTransportInterface $delivery): MailTransportChain
    {
        $connections = new ProviderConnections($this->secrets);

        return new MailTransportChain(
            $this->directory(),
            $this->chains,
            new SendCounterRepository($this->pdo),
            new TransportConfigurator($connections),
            $delivery,
            new JournalService(new JournalRepository($this->pdo))
        );
    }

    private function message(): PHPMailer
    {
        $mail = new PHPMailer(true);
        $mail->CharSet = 'UTF-8';
        $mail->setFrom('site@exemple.test', 'Site');
        $mail->addAddress('famille@exemple.test');
        $mail->Subject = 'Sujet';
        $mail->Body = 'Bonjour';

        return $mail;
    }

    /** What `MailService::send()` sets when the site has a key. */
    private function signedMessage(): PHPMailer
    {
        $mail = $this->message();
        $mail->DKIM_domain = 'exemple.test';
        $mail->DKIM_selector = 'mail';
        $mail->DKIM_private = self::$keyPath;
        $mail->DKIM_identity = 'site@exemple.test';

        return $mail;
    }

    /**
     * Assembles each attempt as a real delivery would, and records per
     * host whether that attempt carried the site's signature.
     *
     * @param array<int, string> $refuseHosts
     */
    private function assemblingTransport(array $refuseHosts = []): MailTransportInterface
    {
        return new class ($refuseHosts) implements MailTransportInterface {
            /** @var array<string, bool> */
            public array $signed = [];

            /** @param array<int, string> $refuseHosts */
            public function __construct(private array $refuseHosts)
            {
            }

            public function deliver(PHPMailer $mail, MailPurpose $purpose): void
            {
                $mail->preSend();
                $this->signed[$mail->Host] = stripos($mail->getSentMIMEMessage(), 'DKIM-Signature:') !== false;

                if (in_array($mail->Host, $this->refuseHosts, true)) {
                    throw new \RuntimeException('SMTP connect() failed.');
                }
            }
        };
    }
}
