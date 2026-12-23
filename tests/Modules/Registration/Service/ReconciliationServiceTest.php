<?php

declare(strict_types=1);

namespace Tests\Modules\Registration\Service;

use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Member\MemberEmailRepository;
use Core\Security\EncryptionService;
use Modules\Registration\Repository\ImportedMemberRepository;
use Modules\Registration\Repository\RegistrationRequestRepository;
use Modules\Registration\Repository\RegistrationSecondaryEmailRepository;
use Modules\Registration\Service\MigrationService;
use Modules\Registration\Service\ReconciliationService;
use Modules\Registration\Service\RegistrationException;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Registration\RegistrationTestHelper;

/**
 * Desk-import reconciliation (module spec): single match migrates
 * automatically, no match leaves the request untouched, and an ambiguous
 * match on either side is refused outright — with never a name in the
 * journal, only counts/ids (real case cited by the spec: homonym twins).
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class ReconciliationServiceTest extends TestCase
{
    private \PDO $pdo;
    private RegistrationRequestRepository $requestRepository;
    private EncryptionService $encryption;
    private ReconciliationService $service;
    private JournalRepository $journalRepository;
    private int $scoutYearId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RegistrationTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        $this->requestRepository = new RegistrationRequestRepository($this->pdo, $this->encryption);
        $secondaryEmailRepository = new RegistrationSecondaryEmailRepository($this->pdo, $this->encryption);
        $memberEmailRepository = new MemberEmailRepository($this->pdo, $this->encryption);
        $this->journalRepository = new JournalRepository($this->pdo);
        $journalService = new JournalService($this->journalRepository);
        $migrationService = new MigrationService($this->pdo, $this->requestRepository, $secondaryEmailRepository, $memberEmailRepository, $journalService);

        $this->service = new ReconciliationService(
            new ImportedMemberRepository($this->pdo, $this->encryption),
            $this->requestRepository,
            $migrationService,
            $journalService,
            static fn(): bool => true
        );

        $this->scoutYearId = RegistrationTestHelper::insertScoutYear($this->pdo, '2026-2027', '2026-09-01', '2027-08-31');
    }

    private function createAcceptedRequest(string $lastName, string $firstName, string $birthDate): int
    {
        $created = $this->requestRepository->create($this->scoutYearId, [
            'parent_name' => 'Parent', 'child_last_name' => $lastName, 'child_first_name' => $firstName,
            'gender' => 'F', 'birth_date' => $birthDate, 'street' => 'S', 'number' => '1',
            'postal_code' => '1000', 'city' => 'V', 'email' => strtolower($firstName) . '@example.com',
            'phone1' => '000', 'phone2' => null, 'remarks' => null,
        ], null, []);
        $this->requestRepository->updateStatus($created['id'], 'accepted', null);

        return $created['id'];
    }

    private function insertImportedMember(
        string $deskId,
        string $lastName,
        string $firstName,
        string $birthDate,
        ?\DateTimeImmutable $createdAt = null
    ): int {
        // By default the record is created by an import that follows the
        // request, as in production — a minute later, never in the second
        // the request was filed, which counts as « existed before » (#1575).
        $createdAt ??= new \DateTimeImmutable('+1 minute');
        $memberId = RegistrationTestHelper::insertMember($this->pdo, $deskId, $createdAt);
        $stmt = $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, birth_date_encrypted, is_active)
             VALUES (?, ?, ?, ?, ?, 1)'
        );
        $stmt->execute([
            $memberId, $this->scoutYearId,
            $this->encryption->encrypt($firstName, 'member_years.first_name'), $this->encryption->encrypt($lastName, 'member_years.last_name'), $this->encryption->encrypt($birthDate, 'member_years.birth_date'),
        ]);

        return $memberId;
    }

    public function testSingleMatchMigratesAutomatically(): void
    {
        $requestId = $this->createAcceptedRequest('Dupont', 'Léa', '2019-01-01');
        $memberId = $this->insertImportedMember('D1', 'Dupont', 'Léa', '2019-01-01');

        $this->service->reconcileForYear($this->scoutYearId);

        $updated = $this->requestRepository->findById($requestId);
        $this->assertSame('encoded', $updated->status);
        $this->assertSame($memberId, $updated->linkedMemberId);
    }

    /**
     * A request of a past scout year is consultation only (issue #1936): the
     * automatic match leaves it accepted, as it does for a decision.
     */
    public function testARequestOfAPastYearIsNeverLinkedAutomatically(): void
    {
        $requestId = $this->createAcceptedRequest('Dupont', 'Léa', '2019-01-01');
        $this->insertImportedMember('D1', 'Dupont', 'Léa', '2019-01-01');
        $service = new ReconciliationService(
            new ImportedMemberRepository($this->pdo, $this->encryption),
            $this->requestRepository,
            new MigrationService(
                $this->pdo,
                $this->requestRepository,
                new RegistrationSecondaryEmailRepository($this->pdo, $this->encryption),
                new MemberEmailRepository($this->pdo, $this->encryption),
                new JournalService($this->journalRepository)
            ),
            new JournalService($this->journalRepository),
            static fn(): bool => false
        );

        $service->reconcileForYear($this->scoutYearId);

        $this->assertSame('accepted', $this->requestRepository->findById($requestId)->status);
    }

    /**
     * Issue #1456: the automatic match is nobody's act — its migration
     * line carries no account — and it carries out an acceptance rather
     * than taking a decision: who accepted the child stays the request's
     * last decision.
     */
    public function testTheAutomaticMigrationCarriesNoAccountAndKeepsTheAcceptancesAuthor(): void
    {
        $requestId = $this->createAcceptedRequest('Dupont', 'Léa', '2019-01-01');
        $acceptedAt = new \DateTimeImmutable('2026-10-01 09:15:00');
        $this->requestRepository->updateStatus(
            $requestId,
            'accepted',
            null,
            null,
            new \Modules\Registration\Repository\DecisionAuthor(42, $acceptedAt)
        );
        $this->insertImportedMember('D1', 'Dupont', 'Léa', '2019-01-01');

        $this->service->reconcileForYear($this->scoutYearId);

        $this->assertSame(
            [null],
            $this->pdo->query(
                "SELECT user_account_id FROM event_log WHERE event_type = 'registration_request_migrated'"
            )->fetchAll(\PDO::FETCH_COLUMN)
        );
        $updated = $this->requestRepository->findById($requestId);
        $this->assertSame('encoded', $updated->status);
        $this->assertSame(42, $updated->decidedByUserAccountId);
        $this->assertEquals($acceptedAt, $updated->decidedAt);
    }

    public function testNoMatchLeavesRequestAccepted(): void
    {
        $requestId = $this->createAcceptedRequest('Dupont', 'Léa', '2019-01-01');
        $this->insertImportedMember('D2', 'Autre', 'Enfant', '2018-01-01');

        $this->service->reconcileForYear($this->scoutYearId);

        $this->assertSame('accepted', $this->requestRepository->findById($requestId)->status);
    }

    public function testAmbiguousOnMemberSideIsNeverMigrated(): void
    {
        // Twins imported from Desk, sharing the same name+DOB.
        $requestId = $this->createAcceptedRequest('Dupont', 'Léa', '2019-01-01');
        $this->insertImportedMember('D3', 'Dupont', 'Léa', '2019-01-01');
        $this->insertImportedMember('D4', 'Dupont', 'Léa', '2019-01-01');

        $this->service->reconcileForYear($this->scoutYearId);

        $this->assertSame('accepted', $this->requestRepository->findById($requestId)->status);
    }

    public function testAmbiguousOnRequestSideIsNeverMigrated(): void
    {
        $requestId1 = $this->createAcceptedRequest('Dupont', 'Léa', '2019-01-01');
        $requestId2 = $this->createAcceptedRequest('Dupont', 'Léa', '2019-01-01');
        $this->insertImportedMember('D5', 'Dupont', 'Léa', '2019-01-01');

        $this->service->reconcileForYear($this->scoutYearId);

        $this->assertSame('accepted', $this->requestRepository->findById($requestId1)->status);
        $this->assertSame('accepted', $this->requestRepository->findById($requestId2)->status);
    }

    public function testAmbiguousCaseIsJournaledWithoutAnyName(): void
    {
        $this->createAcceptedRequest('Dupont', 'Léa', '2019-01-01');
        $this->insertImportedMember('D6', 'Dupont', 'Léa', '2019-01-01');
        $this->insertImportedMember('D7', 'Dupont', 'Léa', '2019-01-01');

        $this->service->reconcileForYear($this->scoutYearId);

        $stmt = $this->pdo->query("SELECT description, context FROM event_log WHERE event_type = 'registration_reconciliation_ambiguous'");
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $rows);
        $this->assertStringNotContainsString('Dupont', $rows[0]['description']);
        $this->assertStringNotContainsString('Léa', $rows[0]['description']);
        $this->assertStringNotContainsString('Dupont', $rows[0]['context']);
        $this->assertStringNotContainsString('Léa', $rows[0]['context']);
        $this->assertStringContainsString('member_ids', $rows[0]['context']);
    }

    /**
     * Issue #1434: the child's older request is encoded and linked to the
     * member; the family filled the public form again and a chief accepted
     * the new one. The new request stays 'accepted', the case is journaled
     * with ids only, and the next request of the loop is still reconciled.
     */
    public function testAMemberAlreadyLinkedToAnotherRequestIsJournaledAndTheLoopGoesOn(): void
    {
        $olderId = $this->createAcceptedRequest('Dupont', 'Léa', '2019-01-01');
        $memberId = $this->insertImportedMember('D8', 'Dupont', 'Léa', '2019-01-01');
        $this->service->reconcileForYear($this->scoutYearId);
        $this->assertSame($memberId, $this->requestRepository->findById($olderId)->linkedMemberId);

        $againId = $this->createAcceptedRequest('Dupont', 'Léa', '2019-01-01');
        $otherId = $this->createAcceptedRequest('Martin', 'Noé', '2018-05-05');
        $otherMemberId = $this->insertImportedMember('D9', 'Martin', 'Noé', '2018-05-05');

        $this->service->reconcileForYear($this->scoutYearId);

        $again = $this->requestRepository->findById($againId);
        $this->assertSame('accepted', $again->status);
        $this->assertNull($again->linkedMemberId);
        $this->assertSame($memberId, $this->requestRepository->findById($olderId)->linkedMemberId);

        $other = $this->requestRepository->findById($otherId);
        $this->assertSame('encoded', $other->status);
        $this->assertSame($otherMemberId, $other->linkedMemberId);

        $rows = $this->pdo->query(
            "SELECT level, description, context FROM event_log WHERE event_type = 'registration_reconciliation_already_linked'"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $rows);
        $this->assertSame('warning', $rows[0]['level']);
        $this->assertSame(
            ['request_id' => $againId, 'linked_request_id' => $olderId, 'member_id' => $memberId],
            json_decode((string) $rows[0]['context'], true)
        );
        foreach (['Dupont', 'Léa'] as $name) {
            $this->assertStringNotContainsString($name, $rows[0]['description']);
            $this->assertStringNotContainsString($name, (string) $rows[0]['context']);
        }

        // And again at the next import: still no exception, still one line per run.
        $this->service->reconcileForYear($this->scoutYearId);
        $this->assertSame('accepted', $this->requestRepository->findById($againId)->status);
    }

    /**
     * The race inside migrate() (review of #1552): another request links the
     * member between migrate()'s own check and its UPDATE, which the UNIQUE
     * index refuses with a duplicate key. Same treatment: journaled, and the
     * next request is still reconciled.
     */
    public function testALinkWonByAConcurrentRequestInsideTheMigrationIsJournaledAndTheLoopGoesOn(): void
    {
        $competingId = $this->createAcceptedRequest('Autre', 'Demande', '2017-03-03');
        $requestId = $this->createAcceptedRequest('Dupont', 'Léa', '2019-01-01');
        $memberId = $this->insertImportedMember('D10', 'Dupont', 'Léa', '2019-01-01');
        $otherId = $this->createAcceptedRequest('Martin', 'Noé', '2018-05-05');
        $otherMemberId = $this->insertImportedMember('D11', 'Martin', 'Noé', '2018-05-05');

        $journalService = new JournalService($this->journalRepository);
        $requests = $this->requestRepository;
        $racing = new class (
            $this->pdo,
            $requests,
            new RegistrationSecondaryEmailRepository($this->pdo, $this->encryption),
            new MemberEmailRepository($this->pdo, $this->encryption),
            $journalService,
            $memberId,
            $competingId
        ) extends MigrationService {
            public function __construct(
                \PDO $pdo,
                private RegistrationRequestRepository $requests,
                RegistrationSecondaryEmailRepository $secondary,
                MemberEmailRepository $memberEmails,
                JournalService $journal,
                private int $contestedMemberId,
                private int $competingRequestId
            ) {
                parent::__construct($pdo, $requests, $secondary, $memberEmails, $journal);
            }

            public function migrate(
                int $requestId,
                int $memberId,
                ?int $actorUserAccountId,
                ?array $takeOverSecondaryEmailIds = null
            ): bool {
                if ($memberId !== $this->contestedMemberId) {
                    return parent::migrate($requestId, $memberId, $actorUserAccountId);
                }
                // The competing request commits its link first; this write
                // then meets the unique index.
                $this->requests->linkToMemberAndEncode($this->competingRequestId, $memberId, new \DateTimeImmutable());
                $e = new \PDOException('SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry');
                $e->errorInfo = ['23000', 1062, "Duplicate entry for key 'idx_rr_linked_member'"];
                throw $e;
            }
        };
        $service = new ReconciliationService(
            new ImportedMemberRepository($this->pdo, $this->encryption),
            $this->requestRepository,
            $racing,
            $journalService,
            static fn(): bool => true
        );

        $service->reconcileForYear($this->scoutYearId);

        $this->assertSame('accepted', $this->requestRepository->findById($requestId)->status);
        $this->assertSame($otherMemberId, $this->requestRepository->findById($otherId)->linkedMemberId);
        $context = $this->pdo->query(
            "SELECT context FROM event_log WHERE event_type = 'registration_reconciliation_already_linked'"
        )->fetchColumn();
        $this->assertSame(
            ['request_id' => $requestId, 'linked_request_id' => $competingId, 'member_id' => $memberId],
            json_decode((string) $context, true)
        );
    }

    /**
     * The other window (review of #1552): the competing request links the
     * member after this loop's check but before migrate()'s own, which then
     * refuses with its RegistrationException. Same treatment.
     */
    public function testALinkWonBeforeTheMigrationsOwnCheckIsJournaledToo(): void
    {
        $competingId = $this->createAcceptedRequest('Autre', 'Demande', '2017-03-03');
        $requestId = $this->createAcceptedRequest('Dupont', 'Léa', '2019-01-01');
        $memberId = $this->insertImportedMember('D12', 'Dupont', 'Léa', '2019-01-01');

        $this->serviceWhoseMigration(function (int $requestIdArg, int $memberIdArg) use ($competingId): never {
            $this->requestRepository->linkToMemberAndEncode($competingId, $memberIdArg, new \DateTimeImmutable());
            throw new RegistrationException('Ce membre est déjà lié à une autre demande d\'inscription.');
        })->reconcileForYear($this->scoutYearId);

        $this->assertSame('accepted', $this->requestRepository->findById($requestId)->status);
        $this->assertSame(1, (int) $this->pdo->query(
            "SELECT COUNT(*) FROM event_log WHERE event_type = 'registration_reconciliation_already_linked'"
        )->fetchColumn());
    }

    /**
     * Issue #2029: an admin links the very request to somebody else after
     * the loop read it. Their link stands, and the next one is reconciled.
     */
    public function testARequestLinkedByHandInTheMeantimeKeepsItsLinkAndTheLoopGoesOn(): void
    {
        $requestId = $this->createAcceptedRequest('Dupont', 'Léa', '2019-01-01');
        $this->insertImportedMember('D14', 'Dupont', 'Léa', '2019-01-01');
        $this->createAcceptedRequest('Martin', 'Noé', '2018-05-05');
        $this->insertImportedMember('D15', 'Martin', 'Noé', '2018-05-05');
        $chosen = RegistrationTestHelper::insertMember($this->pdo, 'D16');
        $seen = [];

        $this->serviceWhoseMigration(function (int $id) use ($requestId, $chosen, &$seen): void {
            $seen[] = $id;
            if ($id === $requestId) {
                $this->requestRepository->linkToMemberAndEncode($id, $chosen, new \DateTimeImmutable());
                throw new RegistrationException(MigrationService::ALREADY_ENCODED);
            }
        })->reconcileForYear($this->scoutYearId);

        $this->assertCount(2, $seen);
        $this->assertSame($chosen, $this->requestRepository->findById($requestId)?->linkedMemberId);
    }

    /**
     * Anything that is not a lost race goes up: a refusal with no competing
     * link, or a database error other than the duplicate key.
     *
     * @return iterable<string, array{\Throwable}>
     */
    public static function failuresThatAreNotARace(): iterable
    {
        yield 'a refusal with nobody else linked' => [new RegistrationException('Demande introuvable.')];
        $other = new \PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
        $other->errorInfo = ['HY000', 2006, 'MySQL server has gone away'];
        yield 'another database error' => [$other];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('failuresThatAreNotARace')]
    public function testAFailureThatIsNotARaceGoesUp(\Throwable $failure): void
    {
        $this->createAcceptedRequest('Dupont', 'Léa', '2019-01-01');
        $this->insertImportedMember('D13', 'Dupont', 'Léa', '2019-01-01');

        $this->expectExceptionObject($failure);
        $this->serviceWhoseMigration(static function () use ($failure): never {
            throw $failure;
        })->reconcileForYear($this->scoutYearId);
    }

    /** @param callable(int, int): void $migrate */
    private function serviceWhoseMigration(callable $migrate): ReconciliationService
    {
        $journalService = new JournalService($this->journalRepository);
        $migration = new class (
            $this->pdo,
            $this->requestRepository,
            new RegistrationSecondaryEmailRepository($this->pdo, $this->encryption),
            new MemberEmailRepository($this->pdo, $this->encryption),
            $journalService,
            $migrate
        ) extends MigrationService {
            /** @var callable(int, int): void */
            private $migrate;

            public function __construct(
                \PDO $pdo,
                RegistrationRequestRepository $requests,
                RegistrationSecondaryEmailRepository $secondary,
                MemberEmailRepository $memberEmails,
                JournalService $journal,
                callable $migrate
            ) {
                parent::__construct($pdo, $requests, $secondary, $memberEmails, $journal);
                $this->migrate = $migrate;
            }

            public function migrate(
                int $requestId,
                int $memberId,
                ?int $actorUserAccountId,
                ?array $takeOverSecondaryEmailIds = null
            ): bool {
                ($this->migrate)($requestId, $memberId);

                return true;
            }
        };

        return new ReconciliationService(
            new ImportedMemberRepository($this->pdo, $this->encryption),
            $this->requestRepository,
            $migration,
            $journalService,
            static fn(): bool => true
        );
    }

    /**
     * Issue #1518 — a request accepted in the name of a child whose member
     * record existed before the request was filed is never linked
     * automatically: its confirmed secondary address would otherwise
     * become a login identity on that child (member_emails). Journaled
     * with ids only, left to a person, and the loop goes on.
     */
    public function testAMemberCreatedBeforeTheRequestIsNotLinkedAndGetsNoAddress(): void
    {
        $requestId = $this->createAcceptedRequest('Dupont', 'Léa', '2019-01-01');
        $this->confirmSecondaryEmail($requestId, 'attacker+2@example.com');
        $memberId = $this->insertImportedMember(
            'D30', 'Dupont', 'Léa', '2019-01-01', new \DateTimeImmutable('-1 year')
        );
        $otherRequestId = $this->createAcceptedRequest('Martin', 'Tom', '2018-03-04');
        $otherMemberId = $this->insertImportedMember('D31', 'Martin', 'Tom', '2018-03-04');

        $this->service->reconcileForYear($this->scoutYearId);

        $request = $this->requestRepository->findById($requestId);
        $this->assertSame('accepted', $request?->status);
        $this->assertNull($request?->linkedMemberId);
        $this->assertSame(0, $this->memberEmailCount($memberId));
        $this->assertSame($otherMemberId, $this->requestRepository->findById($otherRequestId)?->linkedMemberId);

        $rows = $this->pdo->query(
            'SELECT level, context FROM event_log'
                . " WHERE event_type = 'registration_reconciliation_member_predates_request'"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $rows);
        $this->assertSame('warning', $rows[0]['level']);
        $this->assertSame(
            ['request_id' => $requestId, 'member_id' => $memberId],
            json_decode((string) $rows[0]['context'], true)
        );
        $this->assertStringNotContainsString('Dupont', (string) $rows[0]['context']);
        $this->assertStringNotContainsString('attacker', (string) $rows[0]['context']);
    }

    /**
     * A member created after the request but already on an EARLIER scout
     * year's roster existed before it too — a child who joined this year,
     * after somebody filed next year's request in their name.
     */
    public function testAMemberOfAnEarlierYearIsNotLinked(): void
    {
        $earlierYearId = RegistrationTestHelper::insertScoutYear($this->pdo, '2025-2026', '2025-09-01', '2026-08-31');
        $requestId = $this->createAcceptedRequest('Dupont', 'Léa', '2019-01-01');
        $this->confirmSecondaryEmail($requestId, 'attacker+2@example.com');
        $memberId = $this->insertImportedMember('D32', 'Dupont', 'Léa', '2019-01-01');
        RegistrationTestHelper::insertMemberYearRow(
            $this->pdo, $this->encryption, $memberId, $earlierYearId, 'Dupont', 'Léa', '2019-01-01', active: false
        );

        $this->service->reconcileForYear($this->scoutYearId);

        $this->assertSame('accepted', $this->requestRepository->findById($requestId)?->status);
        $this->assertSame(0, $this->memberEmailCount($memberId));
    }

    /**
     * The normal path is untouched: a new child, imported after the
     * request, is linked and the family's confirmed secondary address
     * follows — the pending one does not.
     */
    public function testANewMemberIsLinkedAndTheConfirmedAddressFollows(): void
    {
        $requestId = $this->createAcceptedRequest('Dupont', 'Léa', '2019-01-01');
        $this->confirmSecondaryEmail($requestId, 'grand-mere@example.com');
        (new RegistrationSecondaryEmailRepository($this->pdo, $this->encryption))
            ->createImported($requestId, 'pas-confirmee@example.com', 'pending');
        $memberId = $this->insertImportedMember('D33', 'Dupont', 'Léa', '2019-01-01');

        $this->service->reconcileForYear($this->scoutYearId);

        $this->assertSame($memberId, $this->requestRepository->findById($requestId)?->linkedMemberId);
        $this->assertSame(1, $this->memberEmailCount($memberId));
        $memberEmails = new MemberEmailRepository($this->pdo, $this->encryption);
        $this->assertNotNull($memberEmails->findByMemberAndEmail($memberId, 'grand-mere@example.com'));
    }

    private function confirmSecondaryEmail(int $requestId, string $email): void
    {
        (new RegistrationSecondaryEmailRepository($this->pdo, $this->encryption))
            ->createImported($requestId, $email, 'valid');
    }

    private function memberEmailCount(int $memberId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM member_emails WHERE member_id = ?');
        $stmt->execute([$memberId]);

        return (int) $stmt->fetchColumn();
    }

    public function testEmptyYearIsANoOp(): void
    {
        $this->service->reconcileForYear($this->scoutYearId);
        $this->expectNotToPerformAssertions();
    }
}
