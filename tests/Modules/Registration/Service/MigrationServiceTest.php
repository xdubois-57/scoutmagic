<?php

declare(strict_types=1);

namespace Tests\Modules\Registration\Service;

use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Member\MemberEmail;
use Core\Member\MemberEmailRepository;
use Core\Security\EncryptionService;
use Modules\Registration\Repository\RegistrationRequestRepository;
use Modules\Registration\Repository\RegistrationSecondaryEmailRepository;
use Modules\Registration\Service\MigrationService;
use Modules\Registration\Service\RegistrationException;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Registration\RegistrationTestHelper;

/**
 * The single migration path both automatic reconciliation and manual
 * linking share (module spec: "un seul chemin de code, pas deux"):
 * confirmed secondary emails move to the real member, the write is
 * transactional, and it's idempotent-safe to retry.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class MigrationServiceTest extends TestCase
{
    private \PDO $pdo;
    private RegistrationRequestRepository $requestRepository;
    private RegistrationSecondaryEmailRepository $secondaryEmailRepository;
    private MemberEmailRepository $memberEmailRepository;
    private MigrationService $service;
    private int $scoutYearId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RegistrationTestHelper::createTables($this->pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        $this->requestRepository = new RegistrationRequestRepository($this->pdo, $encryption);
        $this->secondaryEmailRepository = new RegistrationSecondaryEmailRepository($this->pdo, $encryption);
        $this->memberEmailRepository = new MemberEmailRepository($this->pdo, $encryption);
        $journalService = new JournalService(new JournalRepository($this->pdo));
        $this->service = new MigrationService(
            $this->pdo, $this->requestRepository, $this->secondaryEmailRepository, $this->memberEmailRepository, $journalService
        );

        $this->scoutYearId = RegistrationTestHelper::insertScoutYear($this->pdo, '2026-2027', '2026-09-01', '2027-08-31');
    }

    private function createAcceptedRequest(): int
    {
        $created = $this->requestRepository->create($this->scoutYearId, [
            'parent_name' => 'Marie Dupont', 'child_last_name' => 'Dupont', 'child_first_name' => 'Léa',
            'gender' => 'F', 'birth_date' => '2019-01-01', 'street' => 'S', 'number' => '1',
            'postal_code' => '1000', 'city' => 'V', 'email' => 'marie@example.com',
            'phone1' => '000', 'phone2' => null, 'remarks' => null,
        ], null, []);
        $this->requestRepository->updateStatus($created['id'], 'accepted', null);

        return $created['id'];
    }

    public function testMigrateEncodesTheRequestAndLinksTheMember(): void
    {
        $requestId = $this->createAcceptedRequest();
        $memberId = RegistrationTestHelper::insertMember($this->pdo, 'M1');

        $this->service->migrate($requestId, $memberId, null);

        $updated = $this->requestRepository->findById($requestId);
        $this->assertSame('encoded', $updated->status);
        $this->assertSame($memberId, $updated->linkedMemberId);
        $this->assertNotNull($updated->finalAt);
    }

    private function createConfirmedSecondaryEmail(int $requestId, string $email): void
    {
        $id = $this->secondaryEmailRepository->create($requestId, $email, 'hash', new \DateTimeImmutable('+1 day'));
        $this->secondaryEmailRepository->markValid($id);
    }

    public function testConfirmedSecondaryEmailMigratesToTheMember(): void
    {
        $requestId = $this->createAcceptedRequest();
        $this->createConfirmedSecondaryEmail($requestId, 'secondary@example.com');
        $memberId = RegistrationTestHelper::insertMember($this->pdo, 'M2');

        $this->service->migrate($requestId, $memberId, null);

        $memberEmail = $this->memberEmailRepository->findByMemberAndEmail($memberId, 'secondary@example.com');
        $this->assertNotNull($memberEmail);
        $this->assertSame(MemberEmail::STATUS_VALID, $memberEmail->status);
    }

    /** Issue #1915: the member's current addresses hear of the address that arrives. */
    public function testMigratingAConfirmedAddressReportsItToTheMember(): void
    {
        $memberEmails = $this->createMock(\Core\Member\MemberEmailService::class);
        $memberId = RegistrationTestHelper::insertMember($this->pdo, 'M7');
        $memberEmails->expects($this->once())->method('reportAddressAdded')
            ->with($memberId, 'secondary@example.com');
        $service = new MigrationService(
            $this->pdo,
            $this->requestRepository,
            $this->secondaryEmailRepository,
            $this->memberEmailRepository,
            new JournalService(new JournalRepository($this->pdo)),
            $memberEmails
        );
        $requestId = $this->createAcceptedRequest();
        $this->createConfirmedSecondaryEmail($requestId, 'secondary@example.com');

        $service->migrate($requestId, $memberId, null);
    }

    public function testUnconfirmedSecondaryEmailDoesNotMigrate(): void
    {
        $requestId = $this->createAcceptedRequest();
        $this->secondaryEmailRepository->create($requestId, 'pending@example.com', 'hash', new \DateTimeImmutable('+1 day'));
        $memberId = RegistrationTestHelper::insertMember($this->pdo, 'M3');

        $this->service->migrate($requestId, $memberId, null);

        $this->assertNull($this->memberEmailRepository->findByMemberAndEmail($memberId, 'pending@example.com'));
    }

    public function testMigratingAgainToTheSameMemberIsANoOp(): void
    {
        $requestId = $this->createAcceptedRequest();
        $memberId = RegistrationTestHelper::insertMember($this->pdo, 'M4');
        $this->service->migrate($requestId, $memberId, null);
        $firstFinalAt = $this->requestRepository->findById($requestId)->finalAt;

        $this->service->migrate($requestId, $memberId, null);

        $updated = $this->requestRepository->findById($requestId);
        $this->assertSame('encoded', $updated->status);
        $this->assertEquals($firstFinalAt, $updated->finalAt);
    }

    public function testMigratingToAMemberAlreadyLinkedToAnotherRequestIsRefused(): void
    {
        $requestId1 = $this->createAcceptedRequest();
        $memberId = RegistrationTestHelper::insertMember($this->pdo, 'M5');
        $this->service->migrate($requestId1, $memberId, null);

        $requestId2 = $this->createAcceptedRequest();

        $this->expectException(RegistrationException::class);
        $this->service->migrate($requestId2, $memberId, null);
    }

    /**
     * The encoding refused by the database AFTER the secondary e-mail was
     * copied to the member: the whole migration is undone — no address on
     * the member, the request still accepted and unlinked, nothing
     * journaled — and the error reaches the caller.
     *
     * The refusal is a trigger on the request's UPDATE, so the failure
     * happens inside the transaction rather than at the « already linked »
     * check before it, which the test above covers.
     */
    public function testFailedMigrationDoesNotPartiallyApply(): void
    {
        $requestId = $this->createAcceptedRequest();
        $this->createConfirmedSecondaryEmail($requestId, 'blocked@example.com');
        $memberId = RegistrationTestHelper::insertMember($this->pdo, 'M6');
        $this->pdo->exec(
            "CREATE TRIGGER refuse_encoding BEFORE UPDATE OF status ON registration_requests
             WHEN NEW.status = 'encoded' BEGIN SELECT RAISE(ABORT, 'encoding refused'); END"
        );

        try {
            $this->service->migrate($requestId, $memberId, null);
            $this->fail('the refused encoding did not reach the caller');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('encoding refused', $e->getMessage());
        }

        $this->assertFalse($this->pdo->inTransaction(), 'the transaction was left open');
        $request = $this->requestRepository->findById($requestId);
        $this->assertSame('accepted', $request->status);
        $this->assertNull($request->linkedMemberId);
        $this->assertNull($this->memberEmailRepository->findByMemberAndEmail($memberId, 'blocked@example.com'));
        $this->assertSame(
            0,
            (int) $this->pdo->query(
                "SELECT COUNT(*) FROM event_log WHERE event_type = 'registration_request_migrated'"
            )->fetchColumn()
        );
    }

    /** Issue #2029: no login is granted without its journal line. */
    public function testAJournalThatCannotBeWrittenUndoesTheLink(): void
    {
        $journal = $this->createStub(JournalService::class);
        $journal->method('log')->willThrowException(new \RuntimeException('journal down'));
        $service = new MigrationService(
            $this->pdo,
            $this->requestRepository,
            $this->secondaryEmailRepository,
            $this->memberEmailRepository,
            $journal
        );
        $requestId = $this->createAcceptedRequest();
        $this->createConfirmedSecondaryEmail($requestId, 'secondary@example.com');
        $memberId = RegistrationTestHelper::insertMember($this->pdo, 'M12');

        try {
            $service->migrate($requestId, $memberId, null);
            $this->fail('The failure was swallowed.');
        } catch (\RuntimeException $e) {
            $this->assertSame('journal down', $e->getMessage());
        }

        $this->assertSame('accepted', $this->requestRepository->findById($requestId)?->status);
        $this->assertNull($this->memberEmailRepository->findByMemberAndEmail($memberId, 'secondary@example.com'));
    }

    /** Issue #2029: a request keeps the member it was linked to, and the second one gets no login. */
    public function testALinkedRequestIsNeverMovedToAnotherMember(): void
    {
        $requestId = $this->createAcceptedRequest();
        $this->createConfirmedSecondaryEmail($requestId, 'secondary@example.com');
        $first = RegistrationTestHelper::insertMember($this->pdo, 'M10');
        $second = RegistrationTestHelper::insertMember($this->pdo, 'M11');
        $this->service->migrate($requestId, $first, null);

        try {
            $this->service->migrate($requestId, $second, null);
            $this->fail('The request was moved.');
        } catch (\Modules\Registration\Service\RegistrationException $e) {
            $this->assertSame(MigrationService::ALREADY_ENCODED, $e->getMessage());
        }

        $this->assertFalse($this->pdo->inTransaction());
        $this->assertSame($first, $this->requestRepository->findById($requestId)?->linkedMemberId);
        $this->assertNull($this->memberEmailRepository->findByMemberAndEmail($second, 'secondary@example.com'));
    }

    /**
     * Issue #2029: a link by hand takes over the addresses it names and
     * no other — an unconfirmed one never, named or not — and the journal
     * counts them at `security` level.
     */
    public function testOnlyTheNamedAddressesAreTakenOverAndCounted(): void
    {
        $requestId = $this->createAcceptedRequest();
        $this->createConfirmedSecondaryEmail($requestId, 'choisie@example.com');
        $this->createConfirmedSecondaryEmail($requestId, 'laissee@example.com');
        $pending = $this->secondaryEmailRepository->create(
            $requestId,
            'attente@example.com',
            'hash',
            new \DateTimeImmutable('+1 day')
        );
        $chosen = $this->secondaryEmailRepository->findByRequestAndEmail($requestId, 'choisie@example.com');
        $this->assertNotNull($chosen);
        $memberId = RegistrationTestHelper::insertMember($this->pdo, 'M8');

        $this->service->migrate($requestId, $memberId, null, [$chosen->id, $pending]);

        $this->assertNotNull($this->memberEmailRepository->findByMemberAndEmail($memberId, 'choisie@example.com'));
        $this->assertNull($this->memberEmailRepository->findByMemberAndEmail($memberId, 'laissee@example.com'));
        $this->assertNull($this->memberEmailRepository->findByMemberAndEmail($memberId, 'attente@example.com'));
        $row = $this->pdo->query(
            "SELECT level, context FROM event_log WHERE event_type = 'registration_request_migrated'"
        )->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('security', $row['level']);
        $this->assertSame(
            ['request_id' => $requestId, 'member_id' => $memberId, 'addresses_taken_over' => 1],
            json_decode((string) $row['context'], true)
        );
    }

    public function testMigrationJournalNeverContainsPersonalData(): void
    {
        $requestId = $this->createAcceptedRequest();
        $memberId = RegistrationTestHelper::insertMember($this->pdo, 'M7');

        $this->service->migrate($requestId, $memberId, null);

        $stmt = $this->pdo->query('SELECT description, context FROM event_log');
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $this->assertStringNotContainsString('Léa', (string) $row['description']);
            $this->assertStringNotContainsString('Dupont', (string) $row['description']);
            $this->assertStringNotContainsString('Léa', (string) $row['context']);
            $this->assertStringNotContainsString('Dupont', (string) $row['context']);
        }
    }
}
