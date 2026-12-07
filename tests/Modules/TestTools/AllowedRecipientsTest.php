<?php

declare(strict_types=1);

namespace Tests\Modules\TestTools;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\File\EncryptedFileStorageService;
use Core\File\FileRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Modules\TestTools\Repository\AllowedRecipientRepository;
use Modules\TestTools\Repository\CapturedEmailRepository;
use Modules\TestTools\Service\MailSandboxService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * The allowed-recipient list (issue #1702): what it accepts, what it
 * refuses, and that a save is one decision for the whole list.
 */
#[Group('database')]
final class AllowedRecipientsTest extends TestCase
{
    private \PDO $pdo;
    private AllowedRecipientRepository $repository;
    private MailSandboxService $service;

    protected function setUp(): void
    {
        TestToolsTestHelper::ensureAutoloadable();

        $this->pdo = DatabaseTestHelper::createTestDatabase();
        TestToolsTestHelper::createTables($this->pdo);

        $encryption = TestToolsTestHelper::encryption();
        $this->repository = new AllowedRecipientRepository($this->pdo, $encryption);
        $this->service = new MailSandboxService(
            new CapturedEmailRepository($this->pdo, $encryption),
            new SettingService(new SettingRepository($this->pdo)),
            new EncryptedFileStorageService(new FileRepository($this->pdo), $encryption, sys_get_temp_dir()),
            new JournalService(new JournalRepository($this->pdo)),
            $this->repository
        );
    }

    public function testTheListIsEmptyByDefault(): void
    {
        $this->assertSame([], $this->service->allowedRecipients());
        $this->assertSame(0, $this->service->allowedRecipientCount());
    }

    public function testASavedListIsNormalisedSortedAndCounted(): void
    {
        $errors = $this->service->saveAllowedRecipients(['  Zoe@Example.NET ', 'adam@example.org', ''], 7);

        $this->assertSame([], $errors);
        $this->assertSame(['adam@example.org', 'zoe@example.net'], $this->service->allowedRecipients());
        $this->assertSame(2, $this->service->allowedRecipientCount());
    }

    public function testSavingReplacesTheWholeList(): void
    {
        $this->service->saveAllowedRecipients(['a@example.org', 'b@example.org']);
        $this->service->saveAllowedRecipients(['b@example.org', 'c@example.org']);

        $this->assertSame(['b@example.org', 'c@example.org'], $this->service->allowedRecipients());
    }

    public function testAnEmptySubmissionEmptiesTheList(): void
    {
        $this->service->saveAllowedRecipients(['a@example.org']);

        $this->assertSame([], $this->service->saveAllowedRecipients([]));
        $this->assertSame([], $this->service->allowedRecipients());
    }

    /**
     * @return array<string, array{0: list<mixed>, 1: string}>
     */
    public static function refusedLists(): array
    {
        return [
            'not an address' => [['a@example.org', 'pas-une-adresse'], 'n\'est pas une adresse e-mail valide'],
            'a bare domain' => [['example.org'], 'n\'est pas une adresse e-mail valide'],
            'a wildcard' => [['*@example.org'], 'n\'est pas une adresse e-mail valide'],
            'a domain pattern' => [['@example.org'], 'n\'est pas une adresse e-mail valide'],
            'a non-ASCII domain' => [['jean@exémple.be'], 'n\'est pas une adresse e-mail valide'],
            'two addresses on one line' => [['a@example.org, b@example.org'], 'n\'est pas une adresse e-mail valide'],
            'a duplicate in another case' => [['a@example.org', ' A@EXAMPLE.ORG'], 'figure deux fois'],
            'a nested array' => [[['a@example.org']], 'mal formée'],
        ];
    }

    /**
     * @param list<mixed> $submitted
     */
    #[DataProvider('refusedLists')]
    public function testAnInvalidListIsRefusedAndTheSavedOneKept(array $submitted, string $expected): void
    {
        $this->service->saveAllowedRecipients(['kept@example.org']);

        $errors = $this->service->saveAllowedRecipients($submitted);

        $this->assertNotSame([], $errors);
        $this->assertStringContainsString($expected, implode(' ', $errors));
        $this->assertSame(['kept@example.org'], $this->service->allowedRecipients(), 'nothing is half-saved');
    }

    public function testTheListIsBounded(): void
    {
        $tooMany = array_map(
            static fn(int $i): string => 'tester' . $i . '@example.org',
            range(1, MailSandboxService::MAX_ALLOWED_RECIPIENTS + 1)
        );

        $errors = $this->service->saveAllowedRecipients($tooMany);

        $this->assertStringContainsString('ne peut pas dépasser', implode(' ', $errors));
        $this->assertSame(0, $this->service->allowedRecipientCount());
        $this->assertSame([], $this->service->saveAllowedRecipients(array_slice($tooMany, 1)));
    }

    public function testASaveIsJournaledWithCountsAndNeverAnAddress(): void
    {
        $this->service->saveAllowedRecipients(['a@example.org', 'b@example.org'], 7);
        $this->service->saveAllowedRecipients(['b@example.org', 'c@example.org', 'd@example.org'], 7);

        $rows = $this->pdo->query(
            "SELECT * FROM event_log WHERE event_type = 'mail_capture_allowed_recipients_saved' ORDER BY id"
        )->fetchAll(\PDO::FETCH_ASSOC);

        $this->assertCount(2, $rows);
        $last = $rows[1];
        $this->assertSame('security', $last['level']);
        $this->assertSame(7, (int) $last['user_account_id']);
        $this->assertSame(['added' => 2, 'removed' => 1, 'total' => 3], json_decode((string) $last['context'], true));
        foreach ($rows as $row) {
            $this->assertStringNotContainsString('@', implode(' ', array_map('strval', $row)));
        }
    }

    public function testARefusedSaveIsNotJournaled(): void
    {
        $this->service->saveAllowedRecipients(['pas-une-adresse'], 7);

        $this->assertSame(0, (int) $this->pdo->query(
            "SELECT COUNT(*) FROM event_log WHERE event_type = 'mail_capture_allowed_recipients_saved'"
        )->fetchColumn());
    }

    public function testAllowsAllNeedsEveryAddressAndAtLeastOne(): void
    {
        $this->repository->replaceAll(['a@example.org', 'b@example.org']);

        $this->assertTrue($this->repository->allowsAll(['a@example.org']));
        $this->assertTrue($this->repository->allowsAll(['A@Example.org', 'b@example.org', 'a@example.org']));
        $this->assertFalse($this->repository->allowsAll(['a@example.org', 'parent@example.org']));
        $this->assertFalse($this->repository->allowsAll([]));
        $this->assertFalse($this->repository->allowsAll(['']));
    }

    public function testTheAddressIsEncryptedAtRest(): void
    {
        $this->repository->replaceAll(['secret@example.org']);

        $row = $this->pdo->query('SELECT * FROM mail_capture_allowed_recipients')->fetch(\PDO::FETCH_ASSOC);

        $this->assertStringNotContainsString('secret@example.org', implode(' ', array_map('strval', $row)));
        $this->assertNotSame(
            TestToolsTestHelper::encryption()->blindIndex('secret@example.org', 'email'),
            $row['address_blind_index'],
            'the list has a blind-index purpose of its own'
        );
    }

    public function testSavingWithoutTheRepositoryIsRefused(): void
    {
        $encryption = TestToolsTestHelper::encryption();
        $service = new MailSandboxService(
            new CapturedEmailRepository($this->pdo, $encryption),
            new SettingService(new SettingRepository($this->pdo)),
            new EncryptedFileStorageService(new FileRepository($this->pdo), $encryption, sys_get_temp_dir()),
            new JournalService(new JournalRepository($this->pdo))
        );

        $this->assertSame([], $service->allowedRecipients());
        $this->expectException(\LogicException::class);
        $service->saveAllowedRecipients(['a@example.org']);
    }

    /**
     * A save that cannot take the save lock changes nothing, writes no
     * journal entry, and tells the operator to try again — the dialog
     * reopens on their list.
     */
    public function testASaveThatCannotTakeTheLockIsRefusedWithAReason(): void
    {
        $encryption = TestToolsTestHelper::encryption();
        $busy = new class ($this->pdo, $encryption) extends AllowedRecipientRepository {
            public function replaceAll(array $addresses): ?array
            {
                return null;
            }
        };
        $service = new MailSandboxService(
            new CapturedEmailRepository($this->pdo, $encryption),
            new SettingService(new SettingRepository($this->pdo)),
            new EncryptedFileStorageService(new FileRepository($this->pdo), $encryption, sys_get_temp_dir()),
            new JournalService(new JournalRepository($this->pdo)),
            $busy
        );

        $this->assertSame(
            ['La liste est en cours de modification par ailleurs. Réessayez dans un instant.'],
            $service->saveAllowedRecipients(['a@example.org'], 1)
        );
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM event_log')->fetchColumn());
    }

    public function testAnUnreadableListReadsAsNullForThePage(): void
    {
        $this->pdo->exec(
            "INSERT INTO mail_capture_allowed_recipients (address, address_blind_index) VALUES ('abîmé', 'index')"
        );

        $this->assertNull($this->service->readableAllowedRecipients());
    }

    /**
     * The page tells the operator to save the list again when an address
     * no longer decrypts; saving the same address must therefore repair the
     * row, not keep it as it was because its index already matched.
     */
    public function testSavingTheSameAddressRepairsADamagedRow(): void
    {
        $this->service->saveAllowedRecipients(['chef@example.org'], 1);
        $this->pdo->exec("UPDATE mail_capture_allowed_recipients SET address = 'abîmé'");
        $this->assertNull($this->service->readableAllowedRecipients());

        $this->assertSame([], $this->service->saveAllowedRecipients(['chef@example.org'], 1));

        $this->assertSame(['chef@example.org'], $this->service->readableAllowedRecipients());
    }
}
