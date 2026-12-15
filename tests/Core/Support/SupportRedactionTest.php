<?php

declare(strict_types=1);

namespace Tests\Core\Support;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Support\SupportCollectorContext;
use Core\Support\SupportCollectorInterface;
use Core\Support\SupportPackageFactory;
use Core\Security\SecretManager;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * `collection-status.json` is the one file in the support package built
 * from free text nobody wrote for it — a PDO driver error, a scheduled
 * task's `last_error`, a collector's exception message — and the archive is
 * built to be emailed. Everything here is about what does and does not
 * survive Core\Support\SupportCollectorContext::redact()
 * (ARCHITECTURE.md §8.48, SECURITY.md §12).
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class SupportRedactionTest extends TestCase
{
    private \PDO $pdo;
    private string $storagePath;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->storagePath = sys_get_temp_dir() . '/sm-redaction-' . bin2hex(random_bytes(6));
        mkdir($this->storagePath . '/config', 0700, true);
        mkdir($this->storagePath . '/keys', 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (['/config/secrets.enc', '/keys/master.key'] as $file) {
            if (is_file($this->storagePath . $file)) {
                unlink($this->storagePath . $file);
            }
        }
        foreach (['/config', '/keys'] as $directory) {
            if (is_dir($this->storagePath . $directory)) {
                rmdir($this->storagePath . $directory);
            }
        }
        if (is_dir($this->storagePath)) {
            rmdir($this->storagePath);
        }
    }

    /**
     * @param array<int, string> $secrets
     */
    private function context(array $secrets = []): SupportCollectorContext
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getPdo')->willReturn($this->pdo);

        return new SupportCollectorContext(
            new \ZipArchive(),
            $connection,
            new SettingService(new SettingRepository($this->pdo)),
            dirname(__DIR__, 3),
            $this->storagePath,
            $secrets
        );
    }

    /**
     * The regression this file was written for.
     *
     * The secrets handed to a collector context are every value of
     * `secrets.enc` — the database and SMTP passwords included — and a
     * password may perfectly well contain a space. redact() used to collapse
     * whitespace *before* substituting, so "hunter  2" in a driver error
     * became "hunter 2", which no longer matched the needle, and the
     * credential rode into an archive destined for email.
     */
    public function testASecretContainingWhitespaceIsStillRedacted(): void
    {
        $secret = "hunter  2\ttab";
        $context = $this->context([$secret]);

        $message = 'SQLSTATE[HY000] [1045] Access denied using password ' . $secret . ' for user root';

        $redacted = $context->redact($message);

        $this->assertStringNotContainsString('hunter', $redacted);
        $this->assertStringContainsString('[REDACTED]', $redacted);
    }

    public function testAnOrdinarySecretIsRedactedCaseInsensitively(): void
    {
        $context = $this->context(['SuperSecret123']);

        $this->assertSame(
            'password [REDACTED] refused',
            $context->redact('password supersecret123 refused')
        );
    }

    /**
     * Short strings are not treated as secrets: "abc" as a needle would
     * blank out half of every error message in the archive and hide the
     * diagnostic the file exists for.
     */
    public function testTooShortAValueIsNeverUsedAsARedactionNeedle(): void
    {
        $context = $this->context(['abc']);

        $this->assertSame('abcdef failed', $context->redact('abcdef failed'));
    }

    /**
     * A short whole-word secret that sits inside a longer one ("scout" in
     * "scout-2026-xyz") must not be masked first: the longer value would be
     * split and its tail left readable.
     */
    public function testALongerSecretIsMaskedBeforeAShorterOneItContains(): void
    {
        foreach ([['scout', 'scout-2026-xyz'], ['scout-2026-xyz', 'scout']] as $needles) {
            $this->assertSame(
                'password=[REDACTED]',
                $this->context($needles)->redactSecrets('password=scout-2026-xyz'),
                'needles in the order ' . implode(', ', $needles)
            );
        }
    }

    /**
     * #1580: a secret of 4 to 7 characters was never masked at all. It is
     * now, but only as a whole word — masked inside a longer word it would
     * blank half of every message and show which letters the secret holds.
     */
    public function testAShortSecretIsMaskedAsAWholeWordOnly(): void
    {
        $context = $this->context(['k7Qz']);

        $this->assertSame(
            "pass=[REDACTED] user\n[REDACTED], but k7Qzard and xk7Qz stay",
            $context->redactSecrets("pass=k7Qz user\nK7QZ, but k7Qzard and xk7Qz stay")
        );
    }

    public function testASecretTooShortToBeAWordIsNeverANeedle(): void
    {
        $context = $this->context(['ab', 'abc']);

        $this->assertSame('ab abc stays', $context->redactSecrets('ab abc stays'));
    }

    /**
     * A file copied into the archive keeps its lines: redactSecrets() is
     * the substitution alone, unlike redact() which flattens the text.
     */
    public function testRedactSecretsKeepsTheLayoutOfTheText(): void
    {
        $context = $this->context(['SuperSecret123']);

        $this->assertSame(
            "SetEnv KEY [REDACTED]\n\n\tHeader x [REDACTED]\n",
            $context->redactSecrets("SetEnv KEY supersecret123\n\n\tHeader x SUPERSECRET123\n")
        );
    }

    public function testAShortSecretIsStillMaskedInTextThatIsNotValidUtf8(): void
    {
        $context = $this->context(['k7Qz']);

        $this->assertSame("\xFF [REDACTED] \xFE", $context->redactSecrets("\xFF k7Qz \xFE"));
    }

    /**
     * A driver error, a log line or a command banner is routinely not valid
     * UTF-8. `preg_replace()` with the `/u` flag returns null on such a
     * subject, and the old `(string)` cast turned that into an empty
     * string — silently discarding the one clue the archive existed to
     * carry, and reporting a failed collector with no reason at all.
     */
    public function testInvalidUtf8DoesNotSilentlyEraseTheWholeReason(): void
    {
        $context = $this->context();

        $redacted = $context->redact("dump_unavailable: \xC3\x28 broken byte sequence");

        $this->assertNotSame('', $redacted);
        $this->assertStringContainsString('dump_unavailable', $redacted);
        $this->assertStringContainsString('broken byte sequence', $redacted);
    }

    public function testInvalidUtf8StillGetsItsSecretsRedacted(): void
    {
        $context = $this->context(['p@ssw0rd-with-length']);

        $redacted = $context->redact("\xFF\xFE connexion refusée avec p@ssw0rd-with-length");

        $this->assertStringNotContainsString('p@ssw0rd-with-length', $redacted);
        $this->assertStringContainsString('[REDACTED]', $redacted);
    }

    public function testControlCharactersAreCollapsedAndTheLengthIsCapped(): void
    {
        $context = $this->context();

        $this->assertSame('a b', $context->redact("a\x00\x01\x1F\x7Fb"));
        $this->assertSame(10, mb_strlen($context->redact(str_repeat('x', 500), 10)));
    }

    /**
     * Notes travel into `collection-status.json` next to the status, and
     * used to be the one string in that file nobody scrubbed. Today's notes
     * are counts and paths a collector composed itself; "the next collector
     * will remember" is not a property worth relying on.
     */
    public function testNotesAreRedactedToo(): void
    {
        $context = $this->context(['a-database-password']);
        $context->addNote('échec avec a-database-password');

        $this->assertSame(['échec avec [REDACTED]'], $context->notes());
    }

    /**
     * The whole point of the outcome plumbing: a collector that throws
     * quoting a credential must not be able to write it into the archive.
     */
    public function testACollectorThrowingWithACredentialInItsMessageIsScrubbed(): void
    {
        $secret = 'db p@ss word';
        $context = $this->context([$secret]);

        $collector = new class ($secret) implements SupportCollectorInterface {
            public function __construct(private string $secret)
            {
            }

            public function name(): string
            {
                return 'exploding';
            }

            public function collect(SupportCollectorContext $context): void
            {
                throw new \RuntimeException('connexion échouée avec ' . $this->secret);
            }
        };

        try {
            $collector->collect($context);
            $this->fail('the collector was supposed to throw');
        } catch (\Throwable $e) {
            $reason = $context->redact($e->getMessage());
        }

        $this->assertStringNotContainsString('p@ss', $reason);
        $this->assertStringContainsString('[REDACTED]', $reason);
    }

    /**
     * SupportPackageFactory is the only place that reads `secrets.enc`, and
     * only to use the values as replacement needles.
     */
    public function testTheFactoryHandsEverySecretsEncValueOverAsANeedle(): void
    {
        $secretManager = new SecretManager(
            $this->storagePath . '/keys/master.key',
            $this->storagePath . '/config/secrets.enc'
        );
        $secretManager->generateMasterKey();
        $secretManager->writeSecrets([
            'db_password' => 'a database password',
            'smtp_password' => 'an smtp password',
        ]);

        $needles = SupportPackageFactory::secretsToRedact($secretManager);

        $this->assertContains('a database password', $needles);
        $this->assertContains('an smtp password', $needles);
    }

    /**
     * #1580: `secrets.enc` also holds plain configuration. A short one
     * (`local`, `3306`) is no credential and must not become a needle that
     * erases `/usr/local` from a log; a short value under a credential key
     * does, and a long one always does.
     */
    public function testAShortConfigurationValueIsNotANeedleButAShortCredentialIs(): void
    {
        $secretManager = new SecretManager(
            $this->storagePath . '/keys/master.key',
            $this->storagePath . '/config/secrets.enc'
        );
        $secretManager->generateMasterKey();
        $secretManager->writeSecrets([
            'mail_mode' => 'local',
            'db_port' => '3306',
            'db_user' => 'root',
            'smtp_password' => 'k7Qz',
            'encryption_key' => 'k3y-0f-a-long-fictional-length',
            'db_host' => 'database.example.test',
        ]);

        $needles = SupportPackageFactory::secretsToRedact($secretManager);

        $this->assertNotContains('local', $needles);
        $this->assertNotContains('3306', $needles);
        $this->assertNotContains('root', $needles);
        $this->assertContains('k7Qz', $needles);
        $this->assertContains('k3y-0f-a-long-fictional-length', $needles);
        $this->assertContains('database.example.test', $needles);

        $context = $this->context($needles);
        $this->assertSame(
            'cd /usr/local, SMTP on 3306, password [REDACTED]',
            $context->redactSecrets('cd /usr/local, SMTP on 3306, password k7Qz')
        );
    }

    /**
     * The file is there and cannot be decrypted: there is nothing to use
     * as a needle, and a package must still be producible, so the answer
     * is no needle rather than a failure.
     */
    public function testTheFactoryReturnsNoNeedlesFromAnUndecryptableSecretsFile(): void
    {
        $secretManager = new SecretManager(
            $this->storagePath . '/keys/master.key',
            $this->storagePath . '/config/secrets.enc'
        );
        $secretManager->generateMasterKey();
        $secretManager->writeSecrets(['db_password' => 'a database password']);
        $this->assertSame(['a database password'], SupportPackageFactory::secretsToRedact($secretManager));

        file_put_contents($this->storagePath . '/config/secrets.enc', base64_encode(random_bytes(64)));

        $this->assertTrue($secretManager->isInitialized());
        $this->assertSame([], SupportPackageFactory::secretsToRedact($secretManager));
    }

    public function testTheFactoryReturnsNoNeedlesBeforeTheSiteIsInitialized(): void
    {
        $secretManager = new SecretManager(
            $this->storagePath . '/keys/does-not-exist.key',
            $this->storagePath . '/config/does-not-exist.enc'
        );

        $this->assertSame([], SupportPackageFactory::secretsToRedact($secretManager));
    }
}
