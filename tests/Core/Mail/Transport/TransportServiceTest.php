<?php

declare(strict_types=1);

namespace Tests\Core\Mail\Transport;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\Transport\LaneChainRepository;
use Core\Mail\Transport\MailLane;
use Core\Mail\Transport\MailProvider;
use Core\Mail\Transport\MailProviderDirectory;
use Core\Mail\Transport\MailProviderRepository;
use Core\Mail\Transport\ProviderConnections;
use Core\Mail\Transport\ProviderHealthRepository;
use Core\Mail\Transport\SendCounterRepository;
use Core\Mail\Transport\TransportException;
use Core\Mail\Transport\TransportService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * The two refusals the configuration screen owes an explanation for
 * (ARCHITECTURE.md §8.106).
 *
 * Both of them are the same failure seen from the configuration side
 * rather than from a relay going down: a lane with nothing enabled in it
 * sends nothing, and on the authentication lane that means nobody can
 * sign in — including whoever emptied it.
 *
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class TransportServiceTest extends TestCase
{
    private \PDO $pdo;
    private MailProviderRepository $providers;
    private LaneChainRepository $chains;
    private TransportService $service;
    private JournalRepository $journalRepository;
    private ProviderHealthRepository $health;
    private ProviderConnections $connections;
    private string $secretsDirectory = '';

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->providers = new MailProviderRepository($this->pdo);
        $this->chains = new LaneChainRepository($this->pdo);
        $settings = new SettingService(new SettingRepository($this->pdo));
        // A real SecretManager over a scratch directory: deleting a
        // provider forgets its connection, and a null manager would make
        // that path untestable rather than merely unexercised.
        $secretsDirectory = sys_get_temp_dir() . '/scoutmagic-transport-' . bin2hex(random_bytes(6));
        mkdir($secretsDirectory, 0700, true);
        $this->secretsDirectory = $secretsDirectory;
        $secretManager = new \Core\Security\SecretManager(
            $secretsDirectory . '/master.key',
            $secretsDirectory . '/secrets.enc'
        );
        $secretManager->generateMasterKey();
        $secretManager->writeSecrets([]);
        $connections = $this->connections = new ProviderConnections([], $secretManager);
        $this->journalRepository = new JournalRepository($this->pdo);

        $this->health = new ProviderHealthRepository($this->pdo);
        $this->service = new TransportService(
            $this->providers,
            $this->chains,
            new SendCounterRepository($this->pdo),
            $connections,
            new MailProviderDirectory($this->providers, $connections, $settings),
            new JournalService($this->journalRepository),
            $this->health
        );
    }

    protected function tearDown(): void
    {
        if ($this->secretsDirectory === '') {
            return;
        }

        foreach (glob($this->secretsDirectory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->secretsDirectory);
    }

    // ── a lane is never emptied ───────────────────────────────────────

    public function testTheLastEnabledEntryOfALaneCannotBeDisabled(): void
    {
        $this->chains->append(MailLane::Authentication, MailProvider::LOCAL_ID, true);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessageMatches('/Authentification/');

        $this->service->setEntryEnabled(MailLane::Authentication, MailProvider::LOCAL_ID, false);
    }

    public function testAnEntryCanBeDisabledWhileAnotherStaysEnabled(): void
    {
        $relay = $this->providers->create('Relais', null, 50, 10);
        $this->chains->append(MailLane::Bulk, $relay, true);
        $this->chains->append(MailLane::Bulk, MailProvider::LOCAL_ID, true);

        $this->service->setEntryEnabled(MailLane::Bulk, MailProvider::LOCAL_ID, false);

        $this->assertSame(1, $this->chains->countEnabled(MailLane::Bulk));
    }

    /**
     * The refusal is per lane, and it has to be: a relay may be the only
     * one enabled on the mailing lane while three others carry the
     * authentication one.
     */
    public function testDisablingIsRefusedOnlyOnTheLaneThatWouldBeEmptied(): void
    {
        $relay = $this->providers->create('Relais', null, 50, 10);
        $this->chains->append(MailLane::Bulk, $relay, true);
        $this->chains->append(MailLane::Transactional, $relay, true);
        $this->chains->append(MailLane::Transactional, MailProvider::LOCAL_ID, true);

        $this->service->setEntryEnabled(MailLane::Transactional, $relay, false);
        $this->assertSame(1, $this->chains->countEnabled(MailLane::Transactional));

        $this->expectException(TransportException::class);
        $this->service->setEntryEnabled(MailLane::Bulk, $relay, false);
    }

    // ── the local send is permanent ───────────────────────────────────

    public function testTheLocalSendCannotBeDeleted(): void
    {
        $this->expectException(TransportException::class);
        $this->expectExceptionMessageMatches('/envoi local/i');

        $this->service->deleteProvider(MailProvider::LOCAL_ID);
    }

    public function testARelayThatIsALaneSoleActiveEntryCannotBeDeleted(): void
    {
        $relay = $this->providers->create('Relais', null, 50, 10);
        $this->chains->append(MailLane::Authentication, $relay, true);

        try {
            $this->service->deleteProvider($relay);
            $this->fail('A lane may never be left with no enabled entry.');
        } catch (TransportException) {
            // Asserted HERE rather than after the call: `expectException()`
            // ends the test at the throw, so the check below never ran and
            // an implementation that deleted the row and then complained
            // would have passed.
            $this->assertNotNull($this->providers->findById($relay));
        }
    }

    public function testDeletingARelayRemovesItsEntriesEverywhere(): void
    {
        $relay = $this->providers->create('Relais', null, 50, 10);
        foreach (MailLane::ordered() as $lane) {
            $this->chains->append($lane, MailProvider::LOCAL_ID, true);
            $this->chains->append($lane, $relay, true);
        }

        $this->service->deleteProvider($relay);

        $this->assertNull($this->providers->findById($relay));
        foreach (MailLane::ordered() as $lane) {
            $this->assertFalse($this->chains->exists($lane, $relay));
        }
    }

    /**
     * A provider whose credentials cannot be written is not half-created.
     *
     * The row has to exist before `prefixFor($id)` can name the secret, so
     * this failure cannot be ordered away — it is compensated. Without
     * that, a failed write left a fournisseur in no lane, with no host,
     * that the page would show as unusable and that every retry would
     * duplicate. And the bare `RuntimeException` would have reached a
     * superadmin as a 500, `TransportException` being final.
     */
    public function testAProviderWhoseCredentialsCannotBeWrittenIsNotCreated(): void
    {
        $service = $this->serviceThatCannotWriteSecrets();

        try {
            $service->addProvider('Brevo', 'smtp-relay.brevo.com', 587, 'u', 'p', 300, 50, 10);
            $this->fail('A provider whose credentials cannot be stored must not be created.');
        } catch (TransportException $e) {
            $this->assertStringNotContainsString($this->secretsDirectory, $e->getMessage());
        }

        $this->assertSame([], $this->providers->findAll(), 'No orphan row is left for the retry to duplicate.');
        foreach (MailLane::ordered() as $lane) {
            $this->assertSame([], $this->chains->forLane($lane));
        }
    }

    /**
     * **A rollback that itself fails half-way never replaces the failure
     * being reported**, and its first half still runs.
     *
     * The lane table is gone, so the credentials are written, the lane
     * append fails, and the rollback's own `removeProvider()` fails on
     * the same missing table. That second exception is swallowed: the
     * caller gets the `TransportException` the controller turns into a
     * sentence, carrying the append's failure — not a bare `PDOException`
     * from the clean-up, which would reach the superadmin as a 500.
     *
     * And `forget()` ran first, as the docblock of `rollBack()` orders:
     * the relay's password is not left in the secrets file beside a row
     * the failed clean-up could not take back.
     */
    public function testARollBackThatFailsHalfWayStillReportsTheOriginalFailure(): void
    {
        $this->pdo->exec('DROP TABLE mail_lane_entries');

        try {
            $this->service->addProvider('Brevo', 'smtp-relay.brevo.com', 587, 'u', 'mot-de-passe', 300, 50, 10);
            $this->fail('A provider that could not be placed in the lanes must not be reported as created.');
        } catch (TransportException $e) {
            $this->assertStringNotContainsString($this->secretsDirectory, $e->getMessage());
            $this->assertInstanceOf(\PDOException::class, $e->getPrevious(), 'The cause is the append\'s failure.');
            $this->assertStringContainsString('mail_lane_entries', $e->getPrevious()->getMessage());
        }

        $secrets = (new \Core\Security\SecretManager(
            $this->secretsDirectory . '/master.key',
            $this->secretsDirectory . '/secrets.enc'
        ))->readSecrets();
        $this->assertSame([], $secrets, 'The credentials written before the failure were erased.');
    }

    /**
     * @return list<array{string, string, string}> level, event type, context of what the journal holds
     */
    private function journaledFailures(): array
    {
        return array_map(
            static fn (array $row): array => [$row['level'], $row['event_type'], (string) $row['context']],
            $this->pdo->query(
                "SELECT level, event_type, context FROM event_log WHERE event_type = 'mail_provider_save_failed'"
            )->fetchAll(\PDO::FETCH_ASSOC)
        );
    }

    /**
     * The two failures of a save are told apart (#1209). A secrets file that
     * cannot be written is the one the sentence about the file is true for…
     */
    public function testAProviderWhoseCredentialsCannotBeWrittenBlamesTheSecretsFileAndIsNotCreated(): void
    {
        $service = $this->serviceThatCannotWriteSecrets();

        try {
            $service->addProvider('Brevo', 'smtp-relay.brevo.com', 587, 'u', 'mot-de-passe', 300, 50, 10);
            $this->fail('A provider whose credentials cannot be written must not be created.');
        } catch (TransportException $e) {
            $this->assertStringContainsString('fichier des secrets', $e->getMessage());
            $this->assertStringContainsString('donc il n’a pas été créé', $e->getMessage());
        }

        $this->assertSame([], $this->providers->findAll(), 'the row was taken back');
    }

    /**
     * …and a database that refuses the lane entries is not. The credentials
     * were written, then erased by the rollback; sending a superadmin to
     * check the file's permissions, which are fine, hid the real cause.
     */
    public function testAProviderThatCannotBePlacedInTheLanesDoesNotBlameTheSecretsFile(): void
    {
        $this->pdo->exec('DROP TABLE mail_lane_entries');

        try {
            $this->service->addProvider('Brevo', 'smtp-relay.brevo.com', 587, 'u', 'mot-de-passe', 300, 50, 10);
            $this->fail('A provider that could not be placed in the lanes must not be reported as created.');
        } catch (TransportException $e) {
            $this->assertStringNotContainsString('fichier des secrets', $e->getMessage());
            $this->assertStringContainsString('journal', $e->getMessage());
            $this->assertStringContainsString('n’a pas été créé', $e->getMessage());
            $this->assertStringNotContainsString($this->secretsDirectory, $e->getMessage());
            $this->assertStringNotContainsString('mail_lane_entries', $e->getMessage(), 'never the exception\'s own words');
            $this->assertInstanceOf(\PDOException::class, $e->getPrevious());
        }

        // The cause is where the journal gives it, at the level that gets noticed.
        $entries = $this->journaledFailures();
        $this->assertCount(1, $entries);
        $this->assertSame('error', $entries[0][0]);
        $context = json_decode($entries[0][2], true);
        $this->assertSame('add', $context['operation']);
        $this->assertSame(\PDOException::class, $context['cause']);
        $this->assertStringContainsString('mail_lane_entries', (string) $context['detail']);
    }

    public function testAnEditWhoseCredentialsCannotBeWrittenBlamesTheSecretsFile(): void
    {
        $relay = $this->providers->create('Ancien nom', null, 50, 10, 'mail_provider_7');

        try {
            $this->serviceThatCannotWriteSecrets()
                ->updateProvider($relay, 'Nouveau nom', 'smtp.exemple.test', 587, 'u', 'p', 900, 99, 33);
            $this->fail('An edit whose credentials cannot be stored must be refused.');
        } catch (TransportException $e) {
            $this->assertStringContainsString('fichier des secrets', $e->getMessage());
        }
    }

    /**
     * The credentials were stored; it is the row's update the database
     * refused, and the file is not to blame.
     */
    // ── a stored password stays with its relay (#1542) ────────────────

    public function testABlankPasswordKeepsTheStoredOneForTheSameRelay(): void
    {
        $relay = $this->relayWithPassword();

        $this->service->updateProvider($relay, 'Renommé', ' SMTP.Exemple.test ', 587, 'u', null, null, 50, 10);

        $this->assertSame('secret-du-relais', $this->connections->password('mail_provider_7'));
        $this->assertSame('Renommé', $this->providers->findById($relay)['name'] ?? null);
    }

    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function anotherRelay(): iterable
    {
        yield 'another host' => ['smtp.ailleurs.test', 587, 'u'];
        yield 'another port' => ['smtp.exemple.test', 465, 'u'];
        yield 'another account' => ['smtp.exemple.test', 587, 'autre'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('anotherRelay')]
    public function testABlankPasswordIsNeverKeptForAnotherRelay(string $host, int $port, string $user): void
    {
        $relay = $this->relayWithPassword();

        try {
            $this->service->updateProvider($relay, 'Renommé', $host, $port, $user, null, null, 50, 10);
            $this->fail('The stored password must not follow the relay to another server.');
        } catch (TransportException $e) {
            $this->assertStringContainsString('saisissez de nouveau le mot de passe', $e->getMessage());
        }

        $this->assertSame('smtp.exemple.test', $this->connections->host('mail_provider_7'));
        $this->assertSame('Ancien nom', $this->providers->findById($relay)['name'] ?? null);
    }

    public function testATypedPasswordMayGoToAnotherRelay(): void
    {
        $relay = $this->relayWithPassword();

        $this->service->updateProvider($relay, 'Renommé', 'smtp.ailleurs.test', 465, 'autre', 'neuf', null, 50, 10);

        $this->assertSame('smtp.ailleurs.test', $this->connections->host('mail_provider_7'));
        $this->assertSame('neuf', $this->connections->password('mail_provider_7'));
    }

    private function relayWithPassword(): int
    {
        $relay = $this->providers->create('Ancien nom', null, 50, 10, 'mail_provider_7');
        $this->connections->store('mail_provider_7', 'smtp.exemple.test', 587, 'u', 'secret-du-relais');

        return $relay;
    }

    public function testAnEditThatTheDatabaseRefusesDoesNotBlameTheSecretsFile(): void
    {
        $relay = $this->providers->create('Ancien nom', null, 50, 10, 'mail_provider_7');
        $this->pdo->exec(
            "CREATE TRIGGER refuse_provider_update BEFORE UPDATE ON mail_providers
             BEGIN SELECT RAISE(ABORT, 'refused by the test'); END"
        );

        try {
            $this->service->updateProvider($relay, 'Nouveau nom', 'smtp.exemple.test', 587, 'u', 'p', 900, 99, 33);
            $this->fail('An edit the database refuses must be refused.');
        } catch (TransportException $e) {
            $this->assertStringNotContainsString('fichier des secrets', $e->getMessage());
            $this->assertStringContainsString('journal', $e->getMessage());
            $this->assertStringContainsString('n’a pas pu être enregistré', $e->getMessage());
            $this->assertStringNotContainsString('refused by the test', $e->getMessage());
            $this->assertInstanceOf(\PDOException::class, $e->getPrevious());
        }

        $entries = $this->journaledFailures();
        $this->assertCount(1, $entries);
        $this->assertSame('error', $entries[0][0]);
        $context = json_decode($entries[0][2], true);
        $this->assertSame('update', $context['operation']);
        $this->assertSame($relay, $context['provider_id']);
    }

    /**
     * The journal is a database table too, and the failure being journaled
     * may be the database itself being gone. A write that fails there must
     * not replace the sentence the superadmin is about to get with a second
     * exception — it would escape past the controller, which only expects a
     * TransportException, as a bare 500.
     */
    public function testAJournalThatCannotBeWrittenDoesNotReplaceTheFailureBeingReported(): void
    {
        $relay = $this->providers->create('Ancien nom', null, 50, 10, 'mail_provider_7');
        $this->pdo->exec(
            "CREATE TRIGGER refuse_provider_update BEFORE UPDATE ON mail_providers
             BEGIN SELECT RAISE(ABORT, 'refused by the test'); END"
        );
        $unjournaled = new TransportService(
            $this->providers,
            $this->chains,
            new SendCounterRepository($this->pdo),
            $this->connections,
            new MailProviderDirectory(
                $this->providers,
                $this->connections,
                new SettingService(new SettingRepository($this->pdo))
            ),
            new JournalService(new class ($this->pdo) extends JournalRepository {
                public function insert(
                    string $category,
                    string $type,
                    string $level,
                    string $description,
                    ?string $contextJson,
                    ?int $userId,
                    ?string $ipAddress = null
                ): void {
                    throw new \PDOException('server has gone away');
                }
            })
        );

        $this->expectException(TransportException::class);
        $this->expectExceptionMessageMatches('/n’a pas pu être enregistré/u');

        $unjournaled->updateProvider($relay, 'Nouveau nom', 'smtp.exemple.test', 587, 'u', 'p', 900, 99, 33);
    }

    public function testAFailedSecretsWriteIsNotJournaledAsADatabaseFailure(): void
    {
        $service = $this->serviceThatCannotWriteSecrets();

        try {
            $service->addProvider('Brevo', 'smtp-relay.brevo.com', 587, 'u', 'p', null, 50, 10);
        } catch (TransportException) {
            // asserted below
        }

        $this->assertSame([], $this->journaledFailures(), 'the secrets file has its own sentence and needs no second report');
    }

    /**
     * And an edit that cannot store its credentials changes nothing.
     *
     * Here the order CAN be chosen, so it is: credentials first. Written
     * the other way round, the new name and cadence were saved beside the
     * OLD host and password — one fournisseur's state split across two
     * stores, with nothing on the screen saying so.
     */
    public function testAnEditThatCannotStoreItsCredentialsLeavesTheProviderAlone(): void
    {
        $relay = $this->providers->create('Ancien nom', null, 50, 10, 'mail_provider_7');
        $service = $this->serviceThatCannotWriteSecrets();

        try {
            $service->updateProvider($relay, 'Nouveau nom', 'smtp.exemple.test', 587, 'u', 'p', 900, 99, 33);
            $this->fail('An edit whose credentials cannot be stored must be refused.');
        } catch (TransportException) {
            // Asserted inside the path that actually runs.
            $row = $this->providers->findById($relay);
            $this->assertNotNull($row);
            $this->assertSame('Ancien nom', $row['name'], 'The metadata is untouched, so the retry is clean.');
        }
    }

    /**
     * A service whose `ProviderConnections` has no `SecretManager`, which
     * is exactly the shape of a secrets file that cannot be written.
     */
    private function serviceThatCannotWriteSecrets(): TransportService
    {
        $unwritable = new ProviderConnections([]);

        return new TransportService(
            $this->providers,
            $this->chains,
            new SendCounterRepository($this->pdo),
            $unwritable,
            new MailProviderDirectory($this->providers, $unwritable, new SettingService(new SettingRepository($this->pdo))),
            new JournalService($this->journalRepository)
        );
    }

    /**
     * **Deleting a relay takes the breaker's memory of it with it.**
     *
     * `mail_provider_health` has no foreign key — deliberately, since the
     * local send is provider 0 and has no row in `mail_providers` — so
     * nothing removes that row on its own. Left behind it would keep the
     * relay's last SMTP reason in the database and in every later support
     * archive, for a fournisseur nobody can see any more; and whoever
     * next took that id would inherit its `open_count`, and with it a
     * longer first lockout than they had earned.
     */
    public function testDeletingAProviderForgetsWhatTheBreakerKnewAboutIt(): void
    {
        $id = $this->service->addProvider('Relais', 'smtp.relais.test', 587, 'user', 'secret', null, 50, 10);
        $this->chains->setEnabled(MailLane::Authentication, MailProvider::LOCAL_ID, true);
        $this->chains->setEnabled(MailLane::Transactional, MailProvider::LOCAL_ID, true);
        $this->chains->setEnabled(MailLane::Bulk, MailProvider::LOCAL_ID, true);
        $this->health->recordFailure($id, 'SMTP connect() failed.');

        $this->service->deleteProvider($id);

        $this->assertSame(
            '0',
            (string) $this->pdo->query('SELECT COUNT(*) FROM mail_provider_health')->fetchColumn()
        );
    }

    /**
     * The credentials are erased BEFORE the row, so a failure to erase
     * them leaves something to retry.
     *
     * `ProviderConnections::forget()` is file I/O on `secrets.enc`. Done
     * after the row was deleted, a failure there stranded that relay's
     * host, user and password in the file for good: the retry finds no
     * row and returns having done nothing, and nothing else in the site
     * knows the prefix. A third party's password would have outlived the
     * fournisseur that justified keeping it, with the screen reporting
     * « Fournisseur supprimé. » every time.
     *
     * A service whose `ProviderConnections` has no `SecretManager` is
     * exactly the shape of that failure — `mutate()` refuses — and it
     * checks the second half too: the refusal arrives as a
     * `TransportException`, which the controller catches, rather than the
     * bare `RuntimeException` that would have reached a visitor as a 500.
     */
    public function testARelayWhoseCredentialsCannotBeErasedIsNotDeleted(): void
    {
        $service = $this->serviceThatCannotWriteSecrets();

        $relay = $this->providers->create('Relais', null, 50, 10, 'mail_provider_9');
        foreach (MailLane::ordered() as $lane) {
            $this->chains->append($lane, MailProvider::LOCAL_ID, true);
            $this->chains->append($lane, $relay, true);
        }

        try {
            $service->deleteProvider($relay);
            $this->fail('Deleting a provider whose credentials cannot be erased must be refused.');
        } catch (TransportException $e) {
            $this->assertStringNotContainsString(
                $this->secretsDirectory,
                $e->getMessage(),
                'The message reaches a screen, so it never names a path on the server.'
            );
        }

        $this->assertNotNull(
            $this->providers->findById($relay),
            'The row is still there, so the administrator can try again.'
        );
        foreach (MailLane::ordered() as $lane) {
            $this->assertTrue($this->chains->exists($lane, $relay), 'And its lane entries are untouched.');
        }
    }

    // ── what the journal keeps ────────────────────────────────────────

    /**
     * Changing a chain is journaled at `security` deliberately: it
     * changes where the site's sign-in links leave from, which is a
     * security decision even when it is taken in good faith.
     */
    public function testEveryChainChangeIsJournalledAtSecurityLevel(): void
    {
        $relay = $this->providers->create('Relais', null, 50, 10);
        $this->chains->append(MailLane::Bulk, $relay, true);
        $this->chains->append(MailLane::Bulk, MailProvider::LOCAL_ID, true);

        $this->service->setEntryEnabled(MailLane::Bulk, MailProvider::LOCAL_ID, false);
        $this->service->reorderLane(MailLane::Bulk, [MailProvider::LOCAL_ID, $relay]);

        $types = array_column($this->journalRepository->search(limit: 50), 'event_type');
        $this->assertContains('mail_lane_entry_disabled', $types);
        $this->assertContains('mail_lane_reordered', $types);

        foreach ($this->journalRepository->search(limit: 50) as $entry) {
            if (str_starts_with((string) $entry['event_type'], 'mail_lane')) {
                $this->assertSame('security', $entry['level']);
            }
        }
    }

    // ── DKIM delegation (issue #1962) ─────────────────────────────────

    public function testANewRelaySignsUnlessTheDelegationIsAskedFor(): void
    {
        $plain = $this->service->addProvider('Relais', 'smtp.relais.test', 587, 'u', 'p', null, 50, 10);
        $brevo = $this->service->addProvider(
            'Brevo',
            'smtp.brevo.test',
            587,
            'u',
            'p',
            null,
            50,
            10,
            dkimDelegated: true
        );

        $this->assertFalse($this->providers->findById($plain)['dkim_delegated'] ?? null);
        $this->assertTrue($this->providers->findById($brevo)['dkim_delegated'] ?? null);
    }

    public function testTheDelegationIsSavedBothWaysAndJournalled(): void
    {
        $relay = $this->service->addProvider('Brevo', 'smtp.brevo.test', 587, 'u', 'p', null, 50, 10);

        $this->service->updateProvider($relay, 'Brevo', 'smtp.brevo.test', 587, 'u', null, null, 50, 10, null, true);
        $this->assertTrue($this->providers->findById($relay)['dkim_delegated'] ?? null);
        $this->assertSame(true, $this->lastContext('mail_provider_updated')['dkim_delegated'] ?? null);

        $this->service->updateProvider($relay, 'Brevo', 'smtp.brevo.test', 587, 'u', null, null, 50, 10, null, false);
        $this->assertFalse($this->providers->findById($relay)['dkim_delegated'] ?? null);
        $this->assertSame(false, $this->lastContext('mail_provider_updated')['dkim_delegated'] ?? null);
    }

    /**
     * Taking the delegation away is written first (#1965): a save that then
     * fails must not leave the new server beside a relay still left to sign.
     */
    public function testARemovedDelegationStaysRemovedWhenTheRestOfTheSaveFails(): void
    {
        $relay = $this->service->addProvider('Brevo', 'smtp.brevo.test', 587, 'u', 'p', null, 50, 10, null, true);
        $this->pdo->exec(
            "CREATE TRIGGER refuse_provider_rename BEFORE UPDATE OF name ON mail_providers
             BEGIN SELECT RAISE(ABORT, 'refused by the test'); END"
        );

        try {
            $this->service->updateProvider($relay, 'B', 'smtp.autre.test', 587, 'u', 'n', null, 50, 10, null, false);
            $this->fail('The save should have been refused.');
        } catch (TransportException) {
            // Expected: only the signature was saved.
        }

        $this->assertFalse($this->providers->findById($relay)['dkim_delegated'] ?? null);
        $removal = $this->lastContext('mail_provider_dkim_delegation_removed');
        $this->assertSame($relay, $removal['provider_id'] ?? null);
        $this->assertSame('Brevo', $removal['provider'] ?? null);
    }

    public function testADelegationThatCannotBeRemovedStopsTheSaveAndSaysWhy(): void
    {
        $relay = $this->service->addProvider('Brevo', 'smtp.brevo.test', 587, 'u', 'p', null, 50, 10, null, true);
        $this->pdo->exec(
            "CREATE TRIGGER refuse_provider_update BEFORE UPDATE ON mail_providers
             BEGIN SELECT RAISE(ABORT, 'refused by the test'); END"
        );

        try {
            $this->service->updateProvider($relay, 'B', 'smtp.brevo.test', 587, 'u', null, null, 50, 10, null, false);
            $this->fail('The removal should have been refused.');
        } catch (TransportException $e) {
            $this->assertStringContainsString('n’a pas pu être enregistré', $e->getMessage());
        }

        $this->assertTrue($this->providers->findById($relay)['dkim_delegated'] ?? null);
        $this->assertSame($relay, $this->lastContext('mail_provider_save_failed')['provider_id'] ?? null);
    }

    public function testARemovalTheJournalCannotRecordStopsTheRestOfTheSave(): void
    {
        $relay = $this->service->addProvider('Brevo', 'smtp.brevo.test', 587, 'u', 'p', null, 50, 10, null, true);
        $this->pdo->exec(
            "CREATE TRIGGER refuse_journal BEFORE INSERT ON event_log
             BEGIN SELECT RAISE(ABORT, 'refused by the test'); END"
        );

        try {
            $this->service->updateProvider($relay, 'B', 'smtp.brevo.test', 587, 'u', null, null, 50, 10, null, false);
            $this->fail('An unrecorded removal should stop the save.');
        } catch (TransportException $e) {
            $this->assertStringContainsString('journal est indisponible', $e->getMessage());
        }

        $stored = $this->providers->findById($relay);
        $this->assertFalse($stored['dkim_delegated'] ?? null);
        $this->assertSame('Brevo', $stored['name'] ?? null);
    }

    /** A delegation was granted to one server, not to whichever replaces it (#1965). */
    public function testAServerChangeThatDoesNotChooseGivesTheSiteItsSignatureBack(): void
    {
        $relay = $this->service->addProvider('Brevo', 'smtp.brevo.test', 587, 'u', 'p', null, 50, 10, null, true);

        $this->service->updateProvider($relay, 'Brevo', 'smtp.autre.test', 587, 'u', 'n', null, 50, 10);

        $this->assertFalse($this->providers->findById($relay)['dkim_delegated'] ?? null);
        $this->assertSame(false, $this->lastContext('mail_provider_updated')['dkim_delegated'] ?? null);
    }

    /** A caller that does not ask about the signature leaves the stored choice alone. */
    public function testAnUpdateThatDoesNotMentionTheDelegationKeepsIt(): void
    {
        $relay = $this->service->addProvider(
            'Brevo',
            'smtp.brevo.test',
            587,
            'u',
            'p',
            null,
            50,
            10,
            dkimDelegated: true
        );

        $this->service->updateProvider($relay, 'Renommé', 'smtp.brevo.test', 587, 'u', null, null, 50, 10);

        $this->assertTrue($this->providers->findById($relay)['dkim_delegated'] ?? null);
    }

    /** @return array<string, mixed> */
    private function lastContext(string $type): array
    {
        foreach ($this->journalRepository->search(limit: 50) as $entry) {
            if ($entry['event_type'] === $type) {
                $context = json_decode((string) ($entry['context'] ?? '{}'), true);

                return is_array($context) ? $context : [];
            }
        }

        return [];
    }

    // ── reordering ────────────────────────────────────────────────────

    public function testReorderingIgnoresAnIdThatIsNotInThatLane(): void
    {
        $relay = $this->providers->create('Relais', null, 50, 10);
        $this->chains->append(MailLane::Bulk, MailProvider::LOCAL_ID, true);
        $this->chains->append(MailLane::Bulk, $relay, true);

        // 4242 is in no lane at all: a reordering must never create an
        // entry out of an id a browser happened to send.
        $this->service->reorderLane(MailLane::Bulk, [$relay, 4242, MailProvider::LOCAL_ID]);

        $order = array_map(
            static fn($entry): int => $entry->providerId,
            $this->chains->forLane(MailLane::Bulk)
        );
        $this->assertSame([$relay, MailProvider::LOCAL_ID], $order);
    }
}
