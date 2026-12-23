<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Registration\Repository;

use Core\Security\EncryptionService;
use Modules\Registration\Repository\ImportedMemberRepository;
use Modules\Registration\Repository\RegistrationRequestRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Registration\RegistrationTestHelper;

/**
 * The two reads issue #646 moved out of `Service\ReconciliationService`
 * and `Service\ExternalMailingListService`: active rows of one year only,
 * decrypted here and nowhere else.
 */
#[Group('database')]
class ImportedMemberRepositoryTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private ImportedMemberRepository $repository;
    private RegistrationRequestRepository $requestRepository;
    private int $yearId;
    private int $otherYearId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RegistrationTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->repository = new ImportedMemberRepository($this->pdo, $this->encryption);
        $this->requestRepository = new RegistrationRequestRepository($this->pdo, $this->encryption);

        $this->yearId = RegistrationTestHelper::insertScoutYear($this->pdo, '2026-2027', '2026-09-01', '2027-08-31');
        $this->otherYearId = RegistrationTestHelper::insertScoutYear($this->pdo, '2025-2026', '2025-09-01', '2026-08-31');
    }

    /**
     * The index is checked against the one a REQUEST stores, not against a
     * value computed in this test: comparing the two is the whole use of
     * it, and a purpose string or a normalisation that drifted on one side
     * only would still agree with a copy of itself.
     */
    public function testNameDobBlindIndexesMatchWhatAnAcceptedRequestForTheSameChildStores(): void
    {
        $requestId = $this->createAcceptedRequest('Dupont', 'Léa', '2019-01-01');
        $lea = $this->insertMemberYear($this->yearId, 'Dupont', 'Léa', '2019-01-01');
        $other = $this->insertMemberYear($this->yearId, 'Martin', 'Tom', '2018-02-03');

        $indexes = $this->repository->findNameDobBlindIndexesForYear($this->yearId);
        $byMember = array_column($indexes, 'name_dob_blind_index', 'member_id');
        ksort($byMember);

        $this->assertSame([$lea, $other], array_keys($byMember));
        $stored = $this->requestRepository->findAcceptedIdsAndBlindIndexForYear($this->yearId);
        $this->assertSame([['id' => $requestId, 'name_dob_blind_index' => $byMember[$lea]]], $stored);
        $this->assertNotSame($byMember[$lea], $byMember[$other]);
    }

    public function testNameDobBlindIndexesSkipMembersWithoutBirthDateInactiveRowsAndOtherYears(): void
    {
        $kept = $this->insertMemberYear($this->yearId, 'Dupont', 'Léa', '2019-01-01');
        $this->insertMemberYear($this->yearId, 'Sans', 'Date', null);
        $this->insertMemberYear($this->yearId, 'Parti', 'Inactif', '2019-01-01', active: false);
        $this->insertMemberYear($this->otherYearId, 'Autre', 'Année', '2019-01-01');

        $indexes = $this->repository->findNameDobBlindIndexesForYear($this->yearId);

        $this->assertSame([$kept], array_column($indexes, 'member_id'));
    }

    public function testEmailsForYearAreDecryptedAndAMissingOneStaysNull(): void
    {
        $withEmail = $this->insertMemberYear($this->yearId, 'Dupont', 'Léa', '2019-01-01', email: 'lea@example.com');
        $withoutEmail = $this->insertMemberYear($this->yearId, 'Martin', 'Tom', '2018-01-01');
        $inactive = $this->insertMemberYear($this->yearId, 'Parti', 'Inactif', '2018-01-01', 'x@example.com', active: false);
        $otherYear = $this->insertMemberYear($this->otherYearId, 'Autre', 'Année', '2018-01-01', email: 'y@example.com');
        $notAsked = $this->insertMemberYear($this->yearId, 'Pas', 'Demandé', '2018-01-01', email: 'z@example.com');

        $members = $this->repository->findEmailsForYear([$withEmail, $withoutEmail, $inactive, $otherYear], $this->yearId);
        usort($members, static fn (array $a, array $b): int => $a['member_id'] <=> $b['member_id']);

        $this->assertSame([
            ['member_id' => $withEmail, 'email' => 'lea@example.com'],
            ['member_id' => $withoutEmail, 'email' => null],
        ], $members);
        $this->assertNotContains($notAsked, array_column($members, 'member_id'));
    }

    public function testEmailsOfNobodyAreEmpty(): void
    {
        $this->insertMemberYear($this->yearId, 'Dupont', 'Léa', '2019-01-01', email: 'lea@example.com');

        $this->assertSame([], $this->repository->findEmailsForYear([], $this->yearId));
    }

    /**
     * Issue #1518 — the public form's question: name AND birth date, an
     * active row, one of the years asked about.
     */
    public function testHasActiveMemberNamedLooksAtActiveRowsOfTheYearsAskedOnly(): void
    {
        $this->insertMemberYear($this->otherYearId, 'Dupont', 'Léa', '2019-01-01');
        $this->insertMemberYear($this->yearId, 'Parti', 'Inactif', '2018-01-01', active: false);

        $other = [$this->otherYearId];
        $this->assertTrue($this->repository->hasActiveMemberNamed(' DUPONT ', 'léa', '2019-01-01', $other));
        $this->assertTrue(
            $this->repository->hasActiveMemberNamed('Dupont', 'Léa', '2019-01-01', [$this->yearId, $this->otherYearId])
        );
        $this->assertFalse($this->repository->hasActiveMemberNamed('Dupont', 'Léa', '2019-01-01', [$this->yearId]));
        $this->assertFalse($this->repository->hasActiveMemberNamed('Dupont', 'Léa', '2019-01-02', $other));
        $this->assertFalse($this->repository->hasActiveMemberNamed('Dupont', 'Léo', '2019-01-01', $other));
        $this->assertFalse($this->repository->hasActiveMemberNamed('Parti', 'Inactif', '2018-01-01', [$this->yearId]));
        $this->assertFalse($this->repository->hasActiveMemberNamed('Dupont', 'Léa', '2019-01-01', []));
    }

    /** A row without a birth date can match nobody: its unreadable name stops no comparison (#2029). */
    public function testAnUnreadableRowWithoutABirthDateStopsNothing(): void
    {
        $member = $this->insertMemberYear($this->yearId, 'Abîmé', 'Sans date', null);
        $this->pdo->prepare('UPDATE member_years SET last_name_encrypted = ? WHERE member_id = ?')
            ->execute([str_repeat('x', 60), $member]);
        $this->insertMemberYear($this->yearId, 'Dupont', 'Léa', '2019-01-01');

        $this->assertTrue($this->repository->hasActiveMemberNamed('Dupont', 'Lea', '2019-01-01', [$this->yearId]));
        $this->assertCount(1, $this->repository->findNameDobBlindIndexesForYear($this->yearId));
    }

    /**
     * Issue #1518 — « existed before the request »: created before it was
     * filed, or on the roster of a scout year that starts before the
     * request's. A row of the request's own year or of a later one, or a
     * record created after the filing, is a new member.
     */
    public function testExistedBeforeReadsTheCreationDateAndTheEarlierYears(): void
    {
        $filedAt = new \DateTimeImmutable('2026-03-15 10:00:00');
        $laterYearId = RegistrationTestHelper::insertScoutYear($this->pdo, '2027-2028', '2027-09-01', '2028-08-31');

        $old = RegistrationTestHelper::insertMember($this->pdo, 'OLD', new \DateTimeImmutable('2026-03-15 09:59:59'));
        $new = RegistrationTestHelper::insertMember($this->pdo, 'NEW', new \DateTimeImmutable('2026-03-15 10:00:01'));
        $tie = RegistrationTestHelper::insertMember($this->pdo, 'TIE', new \DateTimeImmutable('2026-03-15 10:00:00'));
        RegistrationTestHelper::insertMemberYearRow($this->pdo, $this->encryption, $new, $this->yearId, 'N', 'N', null);
        RegistrationTestHelper::insertMemberYearRow($this->pdo, $this->encryption, $new, $laterYearId, 'N', 'N', null);
        $returning = RegistrationTestHelper::insertMember($this->pdo, 'RET', new \DateTimeImmutable('2026-06-01'));
        RegistrationTestHelper::insertMemberYearRow(
            $this->pdo, $this->encryption, $returning, $this->otherYearId, 'R', 'R', null, active: false
        );

        $this->assertTrue($this->repository->existedBefore($old, $this->yearId, $filedAt));
        $this->assertFalse($this->repository->existedBefore($new, $this->yearId, $filedAt));
        $this->assertTrue($this->repository->existedBefore($tie, $this->yearId, $filedAt), 'A tie counts as before.');
        $this->assertTrue($this->repository->existedBefore($returning, $this->yearId, $filedAt));
        $this->assertFalse($this->repository->existedBefore($returning, $this->otherYearId, $filedAt));
        $this->assertFalse($this->repository->existedBefore(999999, $this->yearId, $filedAt));
    }

    private function createAcceptedRequest(string $lastName, string $firstName, string $birthDate): int
    {
        $created = $this->requestRepository->create($this->yearId, [
            'parent_name' => 'Parent', 'child_last_name' => $lastName, 'child_first_name' => $firstName,
            'gender' => 'F', 'birth_date' => $birthDate, 'street' => 'S', 'number' => '1',
            'postal_code' => '1000', 'city' => 'V', 'email' => 'parent@example.com',
            'phone1' => '000', 'phone2' => null, 'remarks' => null,
        ], null, []);
        $this->requestRepository->updateStatus($created['id'], 'accepted', null);

        return $created['id'];
    }

    /** @return int the member id */
    private function insertMemberYear(
        int $scoutYearId,
        string $lastName,
        string $firstName,
        ?string $birthDate,
        ?string $email = null,
        bool $active = true
    ): int {
        $memberId = RegistrationTestHelper::insertMember($this->pdo, 'DESK-' . bin2hex(random_bytes(4)));
        $stmt = $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted,
                birth_date_encrypted, email_encrypted, is_active)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $memberId,
            $scoutYearId,
            $this->encryption->encrypt($firstName, 'member_years.first_name'),
            $this->encryption->encrypt($lastName, 'member_years.last_name'),
            $birthDate !== null ? $this->encryption->encrypt($birthDate, 'member_years.birth_date') : null,
            $email !== null ? $this->encryption->encrypt($email, 'member_years.email') : null,
            $active ? 1 : 0,
        ]);

        return $memberId;
    }
}
