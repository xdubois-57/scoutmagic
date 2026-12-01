<?php

declare(strict_types=1);

namespace Tests\Core\Security;

use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Security\EncryptionService;
use Core\Security\SuperAdminService;
use Core\Security\UserAccountRepository;
use Core\Signature\PersonalSignatureRepository;
use Core\Signature\PersonalSignatureService;
use Core\Signature\SignaturePng;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class SuperAdminServiceTest extends TestCase
{
    private \PDO $pdo;
    private UserAccountRepository $userRepo;
    private SuperAdminService $service;
    private PersonalSignatureService $signatures;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->userRepo = new UserAccountRepository($this->pdo, $encryption);
        $journal = new JournalService(new JournalRepository($this->pdo));
        $this->signatures = new PersonalSignatureService(new PersonalSignatureRepository($this->pdo, $encryption), $journal);
        $this->service = new SuperAdminService($this->userRepo, $journal, $this->signatures);
    }

    public function testDeactivateWithdrawsAccessAndJournalsIt(): void
    {
        $account = $this->userRepo->create('admin@test.com', true);
        $actor = $this->userRepo->create('actor@test.com', true);

        $this->service->deactivate($account->id, $actor->id);

        $this->assertFalse($this->userRepo->findById($account->id)?->isActive);

        $entry = $this->lastJournalEntry();
        $this->assertSame('super_admin_deactivated', $entry['event_type']);
        $this->assertSame('security', $entry['level']);
        $this->assertSame($actor->id, (int) $entry['user_account_id']);
    }

    /**
     * The phones of a deactivated operator stop receiving the unit's
     * alerts (issue #1537): the account's push subscriptions go with its
     * access, and nobody else's.
     */
    public function testDeactivatingAnAccountRemovesItsPushSubscriptionsAndOnlyItsOwn(): void
    {
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $push = new \Core\Notification\PushSubscriptionRepository($this->pdo, $encryption);
        $journal = new JournalService(new JournalRepository($this->pdo));
        $service = new SuperAdminService($this->userRepo, $journal, $this->signatures, null, $push);
        $account = $this->userRepo->create('admin@test.com', true);
        $other = $this->userRepo->create('other@test.com', true);
        $actor = $this->userRepo->create('actor@test.com', true);
        $push->create($account->id, 'https://93.184.216.34/send/a', 'auth', 'p256dh', 'Téléphone');
        $push->create($account->id, 'https://93.184.216.34/send/b', 'auth', 'p256dh', 'Tablette');
        $push->create($other->id, 'https://93.184.216.34/send/c', 'auth', 'p256dh', 'Téléphone');

        $service->deactivate($account->id, $actor->id);

        $this->assertSame([$other->id], array_keys($push->findUserAccountIdsWithSubscription()));
    }

    /** A push cleanup that fails stops the deactivation: never an account off without its journal entry. */
    public function testAFailedPushCleanupLeavesTheAccountActive(): void
    {
        $push = $this->createStub(\Core\Notification\PushSubscriptionRepository::class);
        $push->method('deleteAllForUser')->willThrowException(new \RuntimeException('base indisponible'));
        $journal = new JournalService(new JournalRepository($this->pdo));
        $service = new SuperAdminService($this->userRepo, $journal, $this->signatures, null, $push);
        $account = $this->userRepo->create('admin@test.com', true);
        $actor = $this->userRepo->create('actor@test.com', true);

        try {
            $service->deactivate($account->id, $actor->id);
            $this->fail('the failure is not swallowed');
        } catch (\RuntimeException) {
        }

        $this->assertTrue($this->userRepo->findById($account->id)?->isActive);
    }

    /**
     * The signature is erased before the access is withdrawn (#926): an
     * erasure that fails stops the deactivation, so no step failing in
     * between leaves a deactivated account still holding a signature.
     */
    public function testAnErasureThatFailsLeavesTheAccountActive(): void
    {
        $account = $this->userRepo->create('admin@test.com', true);
        $actor = $this->userRepo->create('actor@test.com', true);
        $failing = $this->createStub(PersonalSignatureService::class);
        $failing->method('eraseOnDeactivation')->willThrowException(new \PDOException('disk full'));
        $journal = new JournalService(new JournalRepository($this->pdo));
        $service = new SuperAdminService($this->userRepo, $journal, $failing);

        try {
            $service->deactivate($account->id, $actor->id);
            $this->fail('the deactivation went through');
        } catch (\PDOException) {
        }

        $this->assertTrue($this->userRepo->findById($account->id)?->isActive);
    }

    /**
     * Issue #926, decision Q4: an account is never deleted, only
     * deactivated, so the foreign key's cascade never runs — the signature
     * it kept goes with its access, here, and does not come back with a
     * reactivation. The other account's signature is untouched.
     */
    public function testDeactivatingAnAccountErasesItsPersonalSignatureAndOnlyItsOwn(): void
    {
        $account = $this->userRepo->create('admin@test.com', true);
        $actor = $this->userRepo->create('actor@test.com', true);
        $png = new SignaturePng(self::png());
        $this->signatures->save($account->id, $png, new \DateTimeImmutable());
        $this->signatures->save($actor->id, $png, new \DateTimeImmutable());

        $this->service->deactivate($account->id, $actor->id);

        $this->assertFalse($this->signatures->has($account->id));
        $this->assertTrue($this->signatures->has($actor->id));

        $erased = $this->pdo->query(
            "SELECT user_account_id, context FROM event_log WHERE event_type = 'personal_signature_erased'"
        )->fetchAll();
        $this->assertCount(1, $erased);
        $this->assertSame($actor->id, (int) $erased[0]['user_account_id']);
        $this->assertSame(['user_account_id' => $account->id], json_decode((string) $erased[0]['context'], true));

        $this->service->reactivate($account->id, $actor->id);
        $this->assertFalse($this->signatures->has($account->id));
    }

    /** A deactivation of an account with no signature erases nothing and journals no erasure. */
    public function testDeactivatingAnAccountWithoutASignatureJournalsNoErasure(): void
    {
        $account = $this->userRepo->create('admin@test.com', true);
        $this->userRepo->create('other-admin@test.com', true);

        $this->service->deactivate($account->id, null);

        $this->assertSame(
            0,
            (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'personal_signature_erased'")
                ->fetchColumn()
        );
    }

    private static function png(): string
    {
        $image = imagecreatetruecolor(4, 2);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    public function testReactivateRestoresAccessAndJournalsIt(): void
    {
        $account = $this->userRepo->create('admin@test.com', true);
        $this->userRepo->create('other-admin@test.com', true);
        $this->service->deactivate($account->id, null);

        $this->service->reactivate($account->id, null);

        $this->assertTrue($this->userRepo->findById($account->id)?->isActive);

        $entry = $this->lastJournalEntry();
        $this->assertSame('super_admin_reactivated', $entry['event_type']);
        $this->assertSame('security', $entry['level']);
    }

    /**
     * An email address is personal data, and the journal is not where it
     * belongs (AGENTS.md § Security checklist #4). The account id is what
     * makes the entry traceable without storing the address.
     */
    public function testTheJournalEntryNamesTheAccountIdAndNeverTheAddress(): void
    {
        $account = $this->userRepo->create('admin@test.com', true);
        $this->userRepo->create('other-admin@test.com', true);

        $this->service->deactivate($account->id, null);
        $entry = $this->lastJournalEntry();

        $this->assertSame(
            ['user_account_id' => $account->id],
            json_decode((string) $entry['context'], true)
        );

        $wholeRow = implode(' ', array_map(static fn($v): string => (string) $v, $entry));
        $this->assertStringNotContainsString('admin@test.com', $wholeRow);
        $this->assertStringNotContainsString('@', $wholeRow);
    }

    /**
     * @return array<string, mixed>
     */
    private function lastJournalEntry(): array
    {
        $stmt = $this->pdo->query('SELECT * FROM event_log ORDER BY id DESC LIMIT 1');
        $row = $stmt !== false ? $stmt->fetch(\PDO::FETCH_ASSOC) : false;
        $this->assertIsArray($row, 'no journal entry was written');

        return $row;
    }
}
