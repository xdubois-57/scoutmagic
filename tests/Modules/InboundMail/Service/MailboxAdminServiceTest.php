<?php

declare(strict_types=1);

namespace Tests\Modules\InboundMail\Service;

use Core\Security\EncryptionService;
use Modules\InboundMail\Api\MailboxPurpose;
use Modules\InboundMail\Client\FakeMailboxClient;
use Modules\InboundMail\Mailbox\ProviderType;
use Modules\InboundMail\Mailbox\SyncState;
use Modules\InboundMail\Repository\InboundMailboxRepository;
use Modules\InboundMail\Service\MailboxAdminService;
use Modules\InboundMail\Service\MailboxClientFactory;
use Modules\InboundMail\Service\MailboxErrorFormatter;
use Modules\InboundMail\Service\MailboxReservationRefusedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\InboundMail\InboundMailTestHelper;

/**
 * The superadmin configuration surface (§7.4).
 *
 * Two rules carry most of this file: **several boxes can be configured at
 * once**, and **no secret ever comes back out**. The second is easy to
 * break by kindness — a "show current password" affordance, a "keep it
 * simple" save that clears the field — so the behaviour around a blank
 * password field is pinned explicitly.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class MailboxAdminServiceTest extends TestCase
{
    private \PDO $pdo;
    private InboundMailboxRepository $repository;
    private MailboxAdminService $service;
    private FakeMailboxClient $client;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        InboundMailTestHelper::createTables($this->pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        $this->repository = new InboundMailboxRepository($this->pdo, $encryption);
        $this->client = new FakeMailboxClient();

        $factory = new MailboxClientFactory();
        $factory->register(ProviderType::IMAP, $this->client);
        $factory->register(ProviderType::FAKE, $this->client);

        $this->service = new MailboxAdminService($this->repository, $factory, new MailboxErrorFormatter());
    }

    private function createMailbox(string $name = 'Locations', string $password = 'un-mot-de-passe'): int
    {
        return $this->service->create(
            'imap.test',
            993,
            'ssl',
            strtolower($name) . '@unite.be',
            $password,
            ['INBOX'],
            true
        );
    }

    /**
     * A folder path is the server's own spelling and `requireFolder()`
     * matches it exactly, so a name the server pads with a space reads
     * back with that space: trimmed, it would be « introuvable » at every
     * sync. Blank lines still go.
     */
    public function testFolderPathsReadBackExactlyAsTheServerSpellsThem(): void
    {
        $id = $this->service->create(
            'imap.test',
            993,
            'ssl',
            'chef@unite.be',
            'un-mot-de-passe',
            ['INBOX', ' Archives ', '   '],
            true,
            'Envoyés '
        );

        $mailbox = $this->repository->findById($id);
        $this->assertNotNull($mailbox);
        $this->assertSame(['INBOX', ' Archives '], $mailbox->folders);
        $this->assertSame('Envoyés ', $mailbox->sentFolder);
    }

    public function testABlankSentFolderStillClearsIt(): void
    {
        $id = $this->createMailbox();
        $this->repository->setSentFolder($id, '  ');

        $this->assertNull($this->repository->findById($id)?->sentFolder);
    }

    // ── One reserved address per module (D5) ────────────────────────────

    public function testAModuleWithoutAnAddressOfItsOwnCanBeGivenOne(): void
    {
        $locations = $this->createMailbox('Locations');

        $this->assertNull($this->service->setPurpose($locations, MailboxPurpose::DEDICATED, 'rental'));
        $this->assertSame('rental', $this->repository->findById($locations)?->dedicatedTo);
    }

    /**
     * A second address reserved to the same module is refused in a sentence
     * that names the first, disabled or not — a box switched off still
     * holds its module's place.
     */
    public function testASecondAddressReservedToTheSameModuleIsRefused(): void
    {
        $locations = $this->createMailbox('Locations');
        $chalet = $this->createMailbox('Chalet');
        $this->service->setPurpose($locations, MailboxPurpose::DEDICATED, 'rental');
        $this->service->setEnabled($locations, false);

        $refusal = $this->service->setPurpose($chalet, MailboxPurpose::DEDICATED, 'rental');

        $this->assertNotNull($refusal);
        $this->assertStringContainsString('locations@unite.be', $refusal);
        $this->assertFalse($this->repository->findById($chalet)?->isDedicated());
    }

    /**
     * Only the unique index reads as « already reserved »: any other failure
     * of the write — here the table itself gone — is not hidden behind that
     * sentence, and goes on as the failure it is.
     */
    public function testAWriteFailureOtherThanTheUniqueIndexIsNotCalledAlreadyReserved(): void
    {
        $locations = $this->createMailbox('Locations');
        $this->pdo->exec('CREATE TABLE kept_mailboxes AS SELECT * FROM inbound_mailboxes');
        $this->pdo->exec('DROP TABLE inbound_mailboxes');
        $this->pdo->exec('CREATE VIEW inbound_mailboxes AS SELECT * FROM kept_mailboxes');

        $this->expectException(\PDOException::class);
        $this->service->setPurpose($locations, MailboxPurpose::DEDICATED, 'rental');
    }

    /**
     * The one exception to D5: the seed boxes may be several, in the
     * service and in the database alike — while any other module is still
     * refused a second box by the database on its own.
     */
    public function testSeveralBoxesMayBeReservedToTheSeedConsumer(): void
    {
        $gmail = $this->createMailbox('Gmail');
        $outlook = $this->createMailbox('Outlook');

        $this->assertNull($this->service->setPurpose($gmail, MailboxPurpose::DEDICATED, 'core_mail_seed'));
        $this->assertNull($this->service->setPurpose($outlook, MailboxPurpose::DEDICATED, 'core_mail_seed'));
        $this->assertSame('core_mail_seed', $this->repository->findById($outlook)?->dedicatedTo);
    }

    public function testTheDatabaseStillRefusesASecondBoxForAnyOtherModule(): void
    {
        $this->repository->setPurpose($this->createMailbox('Locations'), MailboxPurpose::DEDICATED, 'rental');

        $this->expectException(\PDOException::class);
        $this->repository->setPurpose($this->createMailbox('Chalet'), MailboxPurpose::DEDICATED, 'rental');
    }

    /**
     * A reserved box is created in one write. When the unique index refuses
     * it — a save that raced past the check — no row exists afterwards,
     * rather than an enabled general box every module reads.
     */
    public function testACreateTheIndexRefusesLeavesNoRow(): void
    {
        $this->repository->setPurpose($this->createMailbox('Locations'), MailboxPurpose::DEDICATED, 'rental');
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $blind = new class ($this->pdo, $encryption) extends InboundMailboxRepository {
            public function findOtherDedicatedTo(string $consumerId, int $exceptId): ?int
            {
                return null; // as if another save had not committed yet
            }
        };
        $service = new MailboxAdminService($blind, new MailboxClientFactory(), new MailboxErrorFormatter());

        try {
            $service->create(
                'imap.test', 993, 'ssl', 'chalet@unite.be', 'mdp', ['INBOX'], true, '',
                MailboxPurpose::DEDICATED, 'rental'
            );
            $this->fail('the second reservation must be refused');
        } catch (MailboxReservationRefusedException $refused) {
            $this->assertStringContainsString('déjà son adresse réservée', $refused->getMessage());
        }

        $this->assertCount(1, $this->repository->findAll());
    }

    public function testAReservedBoxIsCreatedWithItsPurpose(): void
    {
        $id = $this->service->create(
            'imap.test', 993, 'ssl', 'camps@unite.be', 'mdp', ['INBOX'], true, '',
            MailboxPurpose::DEDICATED, 'camps'
        );

        $this->assertSame('camps', $this->repository->findById($id)?->dedicatedTo);
    }

    public function testGivingTheModuleBackFreesItsPlace(): void
    {
        $locations = $this->createMailbox('Locations');
        $chalet = $this->createMailbox('Chalet');
        $this->service->setPurpose($locations, MailboxPurpose::DEDICATED, 'rental');

        $this->assertNull($this->service->setPurpose($locations, MailboxPurpose::SHARED, null));
        $this->assertNull($this->service->setPurpose($chalet, MailboxPurpose::DEDICATED, 'rental'));
    }

    public function testAReservedAddressNeedsAModule(): void
    {
        $locations = $this->createMailbox('Locations');

        $this->assertNotNull($this->service->setPurpose($locations, MailboxPurpose::DEDICATED, ''));
        $this->assertFalse($this->repository->findById($locations)?->isDedicated());
    }

    // ── Several boxes at once (§7.4) ────────────────────────────────────

    public function testSeveralMailboxesCanBeConfiguredAtOnce(): void
    {
        $this->createMailbox('Locations');
        $this->createMailbox('Secretariat');
        $this->createMailbox('Tresorerie');

        $this->assertCount(3, $this->service->listMailboxes());
    }

    public function testEachMailboxKeepsItsOwnCursor(): void
    {
        // One box feeding several modules and one module reading several
        // boxes both fall out of this: nothing ties a cursor to anything
        // but its own box and folder.
        $first = $this->createMailbox('Locations');
        $second = $this->createMailbox('Secretariat');

        $this->repository->saveCursor($this->repository->findCursor($first, 'INBOX')->forUidValidity(1)->advancedTo(40));
        $this->repository->saveCursor($this->repository->findCursor($second, 'INBOX')->forUidValidity(1)->advancedTo(7));

        $this->assertSame(40, $this->repository->findCursor($first, 'INBOX')->lastUid);
        $this->assertSame(7, $this->repository->findCursor($second, 'INBOX')->lastUid);
    }

    public function testANewMailboxHasNeverSyncedRatherThanLookingHealthy(): void
    {
        $id = $this->createMailbox();

        $mailbox = $this->repository->findById($id);
        $this->assertNotNull($mailbox);
        $this->assertSame(SyncState::NEVER, $mailbox->syncState);
        $this->assertNull($mailbox->lastSyncedAt);
    }

    // ── No secret ever comes back out (§7.4) ────────────────────────────

    public function testTheListingCarriesNoPassword(): void
    {
        $this->createMailbox(password: 'un-mot-de-passe');

        $rendered = print_r($this->service->listMailboxes(), true);

        $this->assertStringNotContainsString('un-mot-de-passe', $rendered);
    }

    public function testEvenAVarDumpOfTheCredentialsBlanksTheSecret(): void
    {
        // A stack trace rendered while a connection is failing prints
        // constructor arguments — which is exactly where a password would
        // otherwise surface first.
        $id = $this->createMailbox(password: 'un-mot-de-passe');
        $credentials = $this->repository->findCredentials($id);
        $this->assertNotNull($credentials);

        $this->assertStringNotContainsString('un-mot-de-passe', print_r($credentials, true));
        $this->assertSame('un-mot-de-passe', $credentials->password, 'It must still be usable.');
    }

    public function testABlankPasswordOnSaveKeepsTheStoredOne(): void
    {
        // The page cannot show the current password, so an operator editing
        // the port has no way to retype it. A save that cleared it would
        // break the box on the next run for a reason nothing on screen
        // would explain.
        $id = $this->createMailbox(password: 'un-mot-de-passe');

        $this->service->update($id, 'imap.test', 143, 'starttls', 'locations@unite.be', '', ['INBOX'], true);

        $credentials = $this->repository->findCredentials($id);
        $this->assertNotNull($credentials);
        $this->assertSame('un-mot-de-passe', $credentials->password);

        $mailbox = $this->repository->findById($id);
        $this->assertNotNull($mailbox);
        $this->assertSame(143, $mailbox->port, 'The rest of the edit must still have applied.');
    }

    public function testANonBlankPasswordOnSaveReplacesIt(): void
    {
        $id = $this->createMailbox(password: 'ancien');

        $this->service->update($id, 'imap.test', 993, 'ssl', 'locations@unite.be', 'nouveau', ['INBOX'], true);

        $credentials = $this->repository->findCredentials($id);
        $this->assertNotNull($credentials);
        $this->assertSame('nouveau', $credentials->password);
    }

    public function testWhatANonSuperadminMayKnowIsTheAddressAndTheStateOnly(): void
    {
        $this->createMailbox();

        $summaries = $this->service->listPublicSummaries();
        $summary = reset($summaries);

        $this->assertIsArray($summary);
        $this->assertSame(['name', 'state', 'is_enabled'], array_keys($summary));
        $this->assertSame('locations@unite.be', $summary['name'], 'the address is the box\'s only name (D7)');
    }

    // ── TLS is not negotiable (§7.5) ────────────────────────────────────

    public function testAnUnencryptedConnectionCannotBeConfigured(): void
    {
        // An allowlist decides, so a hand-crafted POST asking for a plain
        // session gets SSL rather than what it asked for.
        $id = $this->service->create('imap.test', 143, 'none', 'x@unite.be', 'mdp', [], true);

        $mailbox = $this->repository->findById($id);
        $this->assertNotNull($mailbox);
        $this->assertSame('ssl', $mailbox->encryption);
    }

    public function testStarttlsIsAcceptedBecauseItIsARealEncryptedMode(): void
    {
        $id = $this->service->create('imap.test', 143, 'STARTTLS', 'x@unite.be', 'mdp', [], true);

        $mailbox = $this->repository->findById($id);
        $this->assertNotNull($mailbox);
        $this->assertSame('starttls', $mailbox->encryption);
    }

    // ── Connection test ─────────────────────────────────────────────────

    /**
     * A test is not a relève (#1325): it logs in and lists the folders, and
     * dating « dernière relève » from it hid the failure of the real one.
     */
    public function testASuccessfulTestLeavesTheRelevesStateAndItsErrorAlone(): void
    {
        $id = $this->createMailbox();
        $this->client->addRawMessage('INBOX', 1, "From: a@b\r\n\r\nx");
        $failedAt = new \DateTimeImmutable('2027-07-12 09:00:00');
        $this->repository->recordFailure($id, 'La lecture des messages a échoué.', $failedAt);

        $result = $this->service->testConnection($id, new \DateTimeImmutable('2027-07-12 10:00:00'));

        $this->assertTrue($result['ok']);
        $this->assertSame(['INBOX'], $result['folders']);

        $mailbox = $this->repository->findById($id);
        $this->assertNotNull($mailbox);
        $this->assertSame(SyncState::ERROR, $mailbox->syncState, 'the failed relève still stands');
        $this->assertSame('La lecture des messages a échoué.', $mailbox->lastError);
        $this->assertNull($mailbox->lastSyncedAt, 'no relève happened, so none is dated');
    }

    public function testATestNamesTheSentFolderTheServerMarks(): void
    {
        // So the operator sees at once whether « Dossier des envoyés » needs
        // filling at all (#720).
        $id = $this->createMailbox();
        $this->client->addRawMessage('INBOX', 1, "From: a@b\r\n\r\nx");
        $this->client->markSent('Envoyés');

        $result = $this->service->testConnection($id, new \DateTimeImmutable('2027-07-12 10:00:00'));

        $this->assertSame(['INBOX', 'Envoyés'], $result['folders']);
        $this->assertSame('Envoyés', $result['sent_folder'] ?? null);
        $this->assertStringContainsString('Dossier des envoyés reconnu : « Envoyés ».', $result['message']);
    }

    public function testATestOnAServerThatMarksNoneSaysNothingOfIt(): void
    {
        $id = $this->createMailbox();
        $this->client->addRawMessage('INBOX', 1, "From: a@b\r\n\r\nx");

        $result = $this->service->testConnection($id, new \DateTimeImmutable('2027-07-12 10:00:00'));

        $this->assertNull($result['sent_folder'] ?? null);
        $this->assertStringNotContainsString('envoyés', $result['message']);
    }

    public function testTheSentFolderTheOperatorNamesIsKeptAndABlankOneClearsIt(): void
    {
        // Chosen from the server's own listing (#1343), so kept exactly as
        // the server spells it rather than trimmed.
        $id = $this->service->create('imap.test', 993, 'ssl', 'x@unite.be', 'mdp', [], true, 'INBOX.Sent');
        $this->assertSame('INBOX.Sent', $this->repository->findById($id)?->sentFolder);

        $this->service->update($id, 'imap.test', 993, 'ssl', 'x@unite.be', '', [], true, '');
        $this->assertNull($this->repository->findById($id)?->sentFolder);
    }

    /** A failed test answers on the screen and does not mark a working relève as broken. */
    public function testAFailedTestAnswersOnTheScreenAndLeavesTheBoxAlone(): void
    {
        $id = $this->createMailbox();
        $this->client->failNextConnect(new \RuntimeException('SSL certificate verify failed'));

        $result = $this->service->testConnection($id, new \DateTimeImmutable('2027-07-12 10:00:00'));

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('certificat', $result['message']);
        $mailbox = $this->repository->findById($id);
        $this->assertNotNull($mailbox);
        $this->assertSame(SyncState::NEVER, $mailbox->syncState);
        $this->assertNull($mailbox->lastError);
    }

    public function testAFailedTestNeverEchoesTheCredential(): void
    {
        $id = $this->createMailbox(password: 'un-mot-de-passe');
        $this->client->failNextConnect(new \RuntimeException('LOGIN rejected: un-mot-de-passe'));

        $result = $this->service->testConnection($id, new \DateTimeImmutable('2027-07-12 10:00:00'));

        $this->assertStringNotContainsString('un-mot-de-passe', $result['message']);
    }

    public function testTestingAnUnknownBoxSaysSoRatherThanFailing(): void
    {
        $result = $this->service->testConnection(999, new \DateTimeImmutable());

        $this->assertFalse($result['ok']);
        $this->assertSame('Boîte introuvable.', $result['message']);
    }

    // ── Lifecycle ───────────────────────────────────────────────────────

    public function testDisablingKeepsTheConfigurationAndTheCursor(): void
    {
        // Disabling is how an operator stops a misbehaving box without
        // losing where it got to.
        $id = $this->createMailbox();
        $this->repository->saveCursor($this->repository->findCursor($id, 'INBOX')->forUidValidity(1)->advancedTo(40));

        $this->service->setEnabled($id, false);

        $mailbox = $this->repository->findById($id);
        $this->assertNotNull($mailbox);
        $this->assertFalse($mailbox->isEnabled);
        $this->assertSame(40, $this->repository->findCursor($id, 'INBOX')->lastUid);
    }

    public function testADisabledBoxIsNotAmongTheOnesASyncWouldPoll(): void
    {
        $enabled = $this->createMailbox('Locations');
        $this->service->setEnabled($this->createMailbox('Secretariat'), false);

        $ids = array_map(static fn($m) => $m->id, $this->repository->findEnabled());

        $this->assertSame([$enabled], $ids);
    }

    public function testDeletingRemovesTheBox(): void
    {
        $id = $this->createMailbox();

        $this->service->delete($id);

        $this->assertNull($this->repository->findById($id));
    }

    // ── Folders read ────────────────────────────────────────────────────

    public function testAnEmptyFolderListMeansInboxRatherThanNothing(): void
    {
        // "None" would be a box that silently collects nothing.
        $id = $this->service->create('imap.test', 993, 'ssl', 'x@unite.be', 'mdp', [], true);

        $mailbox = $this->repository->findById($id);
        $this->assertNotNull($mailbox);
        $this->assertSame([], $mailbox->folders);
        $this->assertSame(['INBOX'], $mailbox->watchedFolders());
    }

    /**
     * A box saved before the inbox was always read can name only other
     * folders: its inbox is read all the same (#1343), and the others are
     * kept as configured — none invented, none dropped.
     */
    public function testAnOldListWithoutTheInboxStillReadsTheInbox(): void
    {
        $id = $this->service->create('imap.test', 993, 'ssl', 'x@unite.be', 'mdp', ['Locations', 'Archives'], true);

        $mailbox = $this->repository->findById($id);
        $this->assertNotNull($mailbox);
        $this->assertSame(['INBOX', 'Locations', 'Archives'], $mailbox->watchedFolders());
    }

    public function testAnInboxAlreadyListedIsNotReadTwice(): void
    {
        $id = $this->service->create('imap.test', 993, 'ssl', 'x@unite.be', 'mdp', ['Locations', 'inbox'], true);

        $mailbox = $this->repository->findById($id);
        $this->assertNotNull($mailbox);
        $this->assertSame(['Locations', 'inbox'], $mailbox->watchedFolders());
    }

    /** The choice posted is checked against the listing of the same save (#1343). */
    public function testTheFolderChoiceIsTheServersOwn(): void
    {
        $listing = ['offered_folders' => ['Factures', 'Devis'], 'sent_candidates' => ['Factures', 'Devis', 'Envoyés']];

        $this->assertSame(
            ['folders' => ['INBOX', 'Factures'], 'sent_folder' => 'Envoyés'],
            MailboxAdminService::folderChoice(['Factures', 'INBOX', 'Factures'], 'Envoyés', $listing)
        );
        $this->assertSame(
            ['folders' => [], 'sent_folder' => ''],
            MailboxAdminService::folderChoice([], '', $listing)
        );
        $this->assertIsString(MailboxAdminService::folderChoice(['Inventé'], '', $listing));
        $this->assertIsString(MailboxAdminService::folderChoice([], 'Inventé', $listing));
        $this->assertIsString(MailboxAdminService::folderChoice(['Devis'], 'Devis', $listing));
    }

    // ── Test from form parameters (pre-save) ────────────────────────────

    public function testFromParamsSucceedsWithoutSavingAnything(): void
    {
        $this->client->addRawMessage('INBOX', 1, "From: a@b\r\n\r\nx");
        $this->client->addRawMessage('Sent', 2, "From: a@b\r\n\r\ny");

        $result = $this->service->testConnectionFromParams(
            'imap.test', 993, 'ssl', 'user@test', 'secret', null, new \DateTimeImmutable()
        );

        $this->assertTrue($result['ok']);
        $this->assertSame(['INBOX', 'Sent'], $result['folders']);
        // Nothing was persisted — the mailbox table is empty.
        $this->assertCount(0, $this->service->listMailboxes());
    }

    public function testFromParamsReusesStoredPasswordWhenBlank(): void
    {
        $id = $this->createMailbox(password: 'stored-secret');
        $this->client->addRawMessage('INBOX', 1, "From: a@b\r\n\r\nx");

        $result = $this->service->testConnectionFromParams(
            'imap.test', 993, 'ssl', 'locations@unite.be', '', $id, new \DateTimeImmutable()
        );

        $this->assertTrue($result['ok']);
    }

    public function testFromParamsRecordsNoSuccessOnAnExistingBox(): void
    {
        $id = $this->createMailbox();
        $this->client->addRawMessage('INBOX', 1, "From: a@b\r\n\r\nx");

        $now = new \DateTimeImmutable('2027-08-01 12:00:00');
        $result = $this->service->testConnectionFromParams(
            'imap.test', 993, 'ssl', 'locations@unite.be', '', $id, $now
        );

        $this->assertTrue($result['ok']);
        $mailbox = $this->repository->findById($id);
        $this->assertNotNull($mailbox);
        $this->assertSame(SyncState::NEVER, $mailbox->syncState);
        $this->assertNull($mailbox->lastSyncedAt);
    }

    public function testFromParamsRecordsNoFailureOnAnExistingBox(): void
    {
        $id = $this->createMailbox();
        $this->client->failNextConnect(new \RuntimeException('timeout'));

        $now = new \DateTimeImmutable('2027-08-01 12:00:00');
        $result = $this->service->testConnectionFromParams(
            'imap.test', 993, 'ssl', 'locations@unite.be', '', $id, $now
        );

        $this->assertFalse($result['ok']);
        $mailbox = $this->repository->findById($id);
        $this->assertNotNull($mailbox);
        $this->assertSame(SyncState::NEVER, $mailbox->syncState);
        $this->assertNull($mailbox->lastError);
    }

    public function testFromParamsDoesNotRecordAnythingForANewBox(): void
    {
        $this->client->addRawMessage('INBOX', 1, "From: a@b\r\n\r\nx");

        $this->service->testConnectionFromParams(
            'imap.test', 993, 'ssl', 'user@test', 'secret', null, new \DateTimeImmutable()
        );

        // No rows created or updated.
        $this->assertCount(0, $this->service->listMailboxes());
    }

    public function testFromParamsRequiresPasswordForANewBox(): void
    {
        $result = $this->service->testConnectionFromParams(
            'imap.test', 993, 'ssl', 'user@test', '', null, new \DateTimeImmutable()
        );

        $this->assertFalse($result['ok']);
        $this->assertSame('Le mot de passe est obligatoire.', $result['message']);
    }

    public function testFromParamsReturnsNotFoundForBogusExistingId(): void
    {
        $result = $this->service->testConnectionFromParams(
            'imap.test', 993, 'ssl', 'user@test', '', 99999, new \DateTimeImmutable()
        );

        $this->assertFalse($result['ok']);
        $this->assertSame('Boîte introuvable.', $result['message']);
    }

    // ── The form's defaults (D6, D9) ────────────────────────────────────

    public function testTheFirstAddressIsProposedAsTheGeneralMail(): void
    {
        $this->assertSame(MailboxPurpose::SHARED, $this->service->suggestedPurpose(true));
    }

    public function testOnceAGeneralAddressExistsAReservedOneIsProposed(): void
    {
        $this->createMailbox('Contact');

        $this->assertSame(MailboxPurpose::DEDICATED, $this->service->suggestedPurpose(true));
        $this->assertSame(['contact@unite.be'], $this->service->generalAddresses());
    }

    public function testWithNoModuleToOfferTheGeneralMailIsProposedAnyway(): void
    {
        $this->createMailbox('Contact');

        $this->assertSame(MailboxPurpose::SHARED, $this->service->suggestedPurpose(false));
    }

    public function testAReservedBoxIsNoGeneralAddress(): void
    {
        $this->service->setPurpose($this->createMailbox('Locations'), MailboxPurpose::DEDICATED, 'rental');

        $this->assertSame([], $this->service->generalAddresses());
        $this->assertSame(MailboxPurpose::SHARED, $this->service->suggestedPurpose(true));
    }

    public function testOtherFoldersAreReadWithTheInbox(): void
    {
        $this->assertSame([], MailboxAdminService::foldersWithInbox([]));
        $this->assertSame([], MailboxAdminService::foldersWithInbox(['inbox']));
        $this->assertSame(['INBOX', 'Factures'], MailboxAdminService::foldersWithInbox(['Factures', 'INBOX']));
    }

    public function testFromParamsOffersTheFoldersWithoutTheSpecialOnes(): void
    {
        $this->client->markAttributes('INBOX');
        $this->client->markAttributes('Factures');
        $this->client->markAttributes('Corbeille', '\\Trash');
        $this->client->markAttributes('Spam', '\\Junk');
        $this->client->markSent('Envoyés');

        $now = new \DateTimeImmutable();
        $result = $this->service->testConnectionFromParams('imap.test', 993, 'ssl', 'user@test', 'secret', null, $now);
        $forSeed = $this->service->testConnectionFromParams('imap.test', 993, 'ssl', 'u@test', 'secret', null, $now, true);

        $this->assertSame(['Factures'], $result['offered_folders'] ?? null);
        $this->assertSame(['Factures', 'Spam'], $forSeed['offered_folders'] ?? null);
        $this->assertSame('Envoyés', $result['sent_folder'] ?? null);
    }

    /** The connection edit leaves the enabled state, and the failure date, as they stand. */
    public function testUpdatingTheConnectionLeavesTheEnabledStateAlone(): void
    {
        $id = $this->createMailbox();
        $this->service->setEnabled($id, false);

        $this->service->updateConnection(
            $id,
            'imap.autre.test',
            143,
            'starttls',
            'locations@unite.be',
            'nouveau-secret',
            ['INBOX']
        );

        $box = $this->repository->findById($id);
        $this->assertNotNull($box);
        $this->assertFalse($box->isEnabled);
        $this->assertSame('imap.autre.test', $box->host);
        $this->assertSame(143, $box->port);
        $this->assertSame('nouveau-secret', $this->repository->findCredentials($id)?->password);
    }

    /**
     * #1542 review: another save moves the box to a new server and types
     * its password between the check of a blank-password save and its
     * write. The stale save must not put its server beside that password.
     */
    public function testABlankPasswordSaveRacingAnotherSaveIsRefused(): void
    {
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $repository = new class ($this->pdo, $encryption) extends InboundMailboxRepository {
            /** @var (\Closure(): void)|null */
            public ?\Closure $afterRead = null;

            public function findWithPasswordCiphertext(int $id): ?array
            {
                $found = parent::findWithPasswordCiphertext($id);
                if ($this->afterRead !== null) {
                    ($this->afterRead)();
                }

                return $found;
            }
        };
        $factory = new MailboxClientFactory();
        $factory->register(ProviderType::IMAP, $this->client);
        $service = new MailboxAdminService($repository, $factory, new MailboxErrorFormatter());
        $id = $this->createMailbox();
        $repository->afterRead = function () use ($repository, $id): void {
            $repository->afterRead = null;
            $repository->updateConnection($id, 'imap.autre.test', 993, 'ssl', 'locations@unite.be', ['INBOX'], 'autre');
        };

        try {
            $service->updateConnection($id, 'imap.test', 993, 'ssl', 'locations@unite.be', '', ['INBOX', 'Devis']);
            $this->fail('The stale save went through.');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(MailboxAdminService::PASSWORD_REQUIRED_FOR_NEW_SERVER, $e->getMessage());
        }

        $this->assertSame('imap.autre.test', $this->repository->findById($id)?->host);
        $this->assertSame(['INBOX'], $this->repository->findById($id)?->folders);
        $this->assertSame('autre', $this->repository->findCredentials($id)?->password);
    }

    /** A blank password keeps the stored one while the form still points at the same server (#1542). */
    public function testABlankPasswordKeepsTheStoredOneForTheSameServer(): void
    {
        $id = $this->createMailbox();

        $this->service->updateConnection($id, ' IMAP.test ', 993, 'SSL', 'locations@unite.be', '', ['INBOX', 'Devis']);

        $this->assertSame('un-mot-de-passe', $this->repository->findCredentials($id)?->password);
        $this->assertSame(['INBOX', 'Devis'], $this->repository->findById($id)?->folders);
    }

    /**
     * The stored password goes only to the server it was typed for (#1542):
     * a test pointing anywhere else with the field blank is refused before
     * any connection, and so is the save.
     *
     * @return array<string, array{string, int, string, string}>
     */
    public static function anotherServer(): array
    {
        return [
            'another host' => ['imap.attaquant.test', 993, 'ssl', 'locations@unite.be'],
            'another port' => ['imap.test', 143, 'ssl', 'locations@unite.be'],
            'another encryption' => ['imap.test', 993, 'starttls', 'locations@unite.be'],
            'another account' => ['imap.test', 993, 'ssl', 'autre@unite.be'],
        ];
    }

    #[DataProvider('anotherServer')]
    public function testTheStoredPasswordIsNeverSentToAnotherServer(
        string $host,
        int $port,
        string $encryption,
        string $username
    ): void {
        $id = $this->createMailbox(password: 'stored-secret');
        $connected = false;
        $this->client->onConnect(static function () use (&$connected): void {
            $connected = true;
        });

        $result = $this->service->testConnectionFromParams(
            $host, $port, $encryption, $username, '', $id, new \DateTimeImmutable()
        );

        $this->assertFalse($result['ok']);
        $this->assertSame(MailboxAdminService::PASSWORD_REQUIRED_FOR_NEW_SERVER, $result['message']);
        $this->assertFalse($connected, 'no connection may be attempted with the stored password');

        try {
            $this->service->updateConnection($id, $host, $port, $encryption, $username, '', ['INBOX']);
            $this->fail('the save must refuse a blank password for another server');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(MailboxAdminService::PASSWORD_REQUIRED_FOR_NEW_SERVER, $e->getMessage());
        }
        $this->assertSame('imap.test', $this->repository->findById($id)?->host);
    }

    /** Typing the password again is all it takes to point the box elsewhere. */
    public function testATypedPasswordMayGoToAnotherServer(): void
    {
        $id = $this->createMailbox(password: 'stored-secret');
        $this->client->addRawMessage('INBOX', 1, "From: a@b\r\n\r\nx");

        $result = $this->service->testConnectionFromParams(
            'imap.autre.test', 993, 'ssl', 'locations@unite.be', 'typed-again', $id, new \DateTimeImmutable()
        );

        $this->assertTrue($result['ok']);
    }
}
