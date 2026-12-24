<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Registration\Repository;

use Core\Member\NameDobKey;
use Core\Security\EncryptionService;
use Modules\Registration\Repository\RegistrationRequest;
use Modules\Registration\Repository\RegistrationRequestRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Registration\RegistrationTestHelper;
use Tests\UsesProductionEngine;

/**
 * The refusal reason (issue #843, D6) and the two reads of the
 * recommendation queue, on the engine production runs and on the schema
 * the real migration builds — the SQLite fixture of the other tests is
 * written by hand, and a column missing from `schema.sql`, or an ENUM
 * spelled differently there, would pass every one of them.
 *
 * `refusal_reason` is an ENUM: the repository only ever writes one of its
 * two values or NULL, and the premise test checks the engine would not
 * keep anything else.
 *
 * The siblings still in the unit (« Fratrie déjà dans l'unité », after
 * IT-03) are a correlated EXISTS over core's `member_years`, reading the
 * request's own year from the outer row — judged here on the engine and
 * the schema an installed site has.
 */
#[Group('database')]
class RegistrationRequestRepositoryOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;
    private RegistrationRequestRepository $repository;
    private EncryptionService $encryption;
    private int $previousYearId;
    private int $yearId;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->repository = new RegistrationRequestRepository($this->pdo, $this->encryption);
        $this->previousYearId = RegistrationTestHelper::insertScoutYear(
            $this->pdo,
            '2025-2026',
            '2025-09-01',
            '2026-08-31'
        );
        $this->yearId = RegistrationTestHelper::insertScoutYear($this->pdo, '2026-2027', '2026-09-01', '2027-08-31');
    }

    /**
     * The premise: the column holds the two reasons and NULL, nothing else.
     */
    public function testTheColumnIsAnEnumOfTheTwoReasons(): void
    {
        $type = $this->pdo->query(
            "SELECT COLUMN_TYPE, IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'registration_requests'
               AND COLUMN_NAME = 'refusal_reason'"
        )->fetch(\PDO::FETCH_ASSOC);

        $this->assertIsArray($type, 'registration_requests.refusal_reason exists');
        $this->assertSame("enum('no_room','other')", strtolower((string) $type['COLUMN_TYPE']));
        $this->assertSame('YES', $type['IS_NULLABLE']);
    }

    public function testTheReasonIsWrittenWithTheRefusalAndClearedAfterIt(): void
    {
        $id = $this->create($this->yearId, 'Léa');

        $this->repository->updateStatus($id, 'refused', new \DateTimeImmutable(), RegistrationRequest::REFUSAL_NO_ROOM);
        $this->assertSame(RegistrationRequest::REFUSAL_NO_ROOM, $this->repository->findById($id)?->refusalReason);

        $this->repository->updateStatus($id, 'pending', null);
        $this->assertNull($this->repository->findById($id)?->refusalReason);
    }

    /**
     * Issue #1456, on the schema an installed site migrates to: the last
     * decision's account and date are written with the status — the
     * conditional write included — a later status written without an
     * author (an import from an old site) leaves them alone, and the
     * account is a real foreign key into user_accounts.
     */
    public function testTheLastDecisionIsWrittenWithTheStatusOnTheMigratedSchema(): void
    {
        $account = (new \Core\Security\UserAccountRepository($this->pdo, $this->encryption))->create('akela@example.be');
        $id = $this->create($this->yearId, 'Léa');
        $at = new \DateTimeImmutable('2026-11-29 14:05:00');

        $this->assertSame(0, $this->repository->updateStatusFrom(
            $id,
            'pending',
            'refused',
            $at,
            RegistrationRequest::REFUSAL_OTHER,
            new \Modules\Registration\Repository\DecisionAuthor($account->id, $at)
        ));
        $refused = $this->repository->findById($id);
        $this->assertSame($account->id, $refused?->decidedByUserAccountId);
        $this->assertEquals($at, $refused?->decidedAt);

        $this->repository->updateStatus($id, 'pending', null);
        $this->assertSame($account->id, $this->repository->findById($id)?->decidedByUserAccountId);

        $this->expectException(\PDOException::class);
        $this->repository->updateStatus(
            $id,
            'accepted',
            null,
            null,
            new \Modules\Registration\Repository\DecisionAuthor($account->id + 1000, $at)
        );
    }

    /**
     * The premise of the conditional write (#1235): a statement whose WHERE
     * names a status the row no longer has touches NOTHING, and the engine
     * says so — `rowCount()` is what the repository decides on. MySQL counts
     * rows CHANGED where SQLite counts rows FOUND; the two agree here only
     * because the old and the new status always differ.
     */
    public function testAnUpdateConditionedOnTheStatusCountsOneRowWhenItMatchesAndNoneWhenItDoesNot(): void
    {
        $id = $this->create($this->yearId, 'Alix');

        $stale = $this->pdo->prepare('UPDATE registration_requests SET status = ? WHERE id = ? AND status = ?');
        $stale->execute(['withdrawn', $id, 'accepted']);
        $this->assertSame(0, $stale->rowCount(), 'a status the row does not have matches nothing');

        $current = $this->pdo->prepare('UPDATE registration_requests SET status = ? WHERE id = ? AND status = ?');
        $current->execute(['withdrawn', $id, 'pending']);
        $this->assertSame(1, $current->rowCount(), 'the status the row has matches it, and it changed');
    }

    /**
     * The premise of the reset's count (#1499): on this engine an UPDATE
     * reports the rows it CHANGED, so one that writes NULL over a NULL
     * reports none — where SQLite would say it found the row. That is why
     * `clearIntendedSectionsForYear()` only touches the rows that HAD a
     * section: the count the reset journals is then the same on both.
     */
    public function testAnUpdateThatChangesNothingReportsNoRowOnThisEngine(): void
    {
        $id = $this->create($this->yearId, 'Alix');

        $statement = $this->pdo->prepare('UPDATE registration_requests SET intended_section_id = NULL WHERE id = ?');
        $statement->execute([$id]);

        $this->assertSame(0, $statement->rowCount(), 'this engine counts the rows it changed, not the rows it found');
    }

    /**
     * What the reset journals as « rows_cleared » (issue #1499): the accepted
     * requests of the year that HAD a section — not the ones without one,
     * not a request still pending, not another year's.
     */
    public function testClearingTheIntendedSectionsCountsOnlyTheAcceptedRequestsThatHadOne(): void
    {
        $sectionId = $this->insertSection();
        $withSection = $this->accepted($this->yearId, 'Alix', $sectionId);
        $withoutSection = $this->accepted($this->yearId, 'Bo', null);
        $pending = $this->create($this->yearId, 'Cléo');
        $this->repository->updateIntendedSection($pending, $sectionId);
        $otherYear = $this->accepted($this->previousYearId, 'Dan', $sectionId);

        $cleared = $this->repository->clearIntendedSectionsForYear($this->yearId);

        $this->assertSame(1, $cleared);
        $this->assertNull($this->repository->findById($withSection)?->intendedSectionId);
        $this->assertNull($this->repository->findById($withoutSection)?->intendedSectionId);
        $this->assertSame($sectionId, $this->repository->findById($pending)?->intendedSectionId);
        $this->assertSame($sectionId, $this->repository->findById($otherYear)?->intendedSectionId);
    }

    public function testClearingTheIntendedSectionsOfAYearWithNoneCountsNothing(): void
    {
        $this->accepted($this->yearId, 'Alix', null);

        $this->assertSame(0, $this->repository->clearIntendedSectionsForYear($this->yearId));
    }

    private function insertSection(): int
    {
        $branchId = RegistrationTestHelper::insertAgeBranch($this->pdo, 'ECLA', 'Éclaireurs', 30);
        $this->pdo->prepare('INSERT INTO sections (desk_code, age_branch_id, name) VALUES (?, ?, ?)')
            ->execute(['TROUPE-A', $branchId, 'Troupe A']);

        return (int) $this->pdo->lastInsertId();
    }

    private function accepted(int $yearId, string $firstName, ?int $intendedSectionId): int
    {
        $id = $this->create($yearId, $firstName);
        $this->repository->updateStatus($id, 'accepted', new \DateTimeImmutable('2026-10-01 10:00:00'));
        if ($intendedSectionId !== null) {
            $this->repository->updateIntendedSection($id, $intendedSectionId);
        }

        return $id;
    }

    public function testAStatusChangedFromAnotherStatusLeavesARequestThatMovedOnUntouched(): void
    {
        $id = $this->create($this->yearId, 'Alix');
        $member = RegistrationTestHelper::insertMember($this->pdo, 'DESK-ALIX');
        $this->repository->linkToMemberAndEncode($id, $member, new \DateTimeImmutable('2026-10-01 10:00:00'));
        $before = $this->repository->findById($id);

        // Judged on the status the caller READ — pending — while the row is encoded.
        $result = $this->repository->updateStatusFrom(
            $id,
            'pending',
            'refused',
            new \DateTimeImmutable('2026-10-02 10:00:00'),
            RegistrationRequest::REFUSAL_NO_ROOM
        );

        $this->assertNull($result, 'the request is no longer in the status the caller judged it by');
        $after = $this->repository->findById($id);
        $this->assertSame('encoded', $after?->status);
        $this->assertSame($member, $after?->linkedMemberId);
        $this->assertNull($after?->refusalReason);
        $this->assertEquals($before?->finalAt, $after?->finalAt);
    }

    public function testAStatusChangedFromTheStatusTheRequestReallyHasIsWritten(): void
    {
        $id = $this->create($this->yearId, 'Alix');

        $result = $this->repository->updateStatusFrom(
            $id,
            'pending',
            'refused',
            new \DateTimeImmutable('2026-10-02 10:00:00'),
            RegistrationRequest::REFUSAL_NO_ROOM
        );

        $this->assertSame(0, $result, 'no e-mail was waiting to be superseded');
        $after = $this->repository->findById($id);
        $this->assertSame('refused', $after?->status);
        $this->assertSame(RegistrationRequest::REFUSAL_NO_ROOM, $after?->refusalReason);
    }

    public function testTheQueueReadsBothQueriesOnTheRealSchema(): void
    {
        $refused = $this->create($this->previousYearId, 'Lucas');
        $this->repository->updateStatus(
            $refused,
            'refused',
            new \DateTimeImmutable(),
            RegistrationRequest::REFUSAL_NO_ROOM
        );
        $pending = $this->create($this->yearId, 'Lucas');

        $candidates = $this->repository->findQueueCandidatesForYear($this->yearId);
        $this->assertSame([$pending], array_map(static fn($c) => $c->id, $candidates));

        $this->assertSame(
            [$candidates[0]->nameDobBlindIndex => '2025-2026'],
            $this->repository->findNoRoomRefusalYearLabels([$candidates[0]->nameDobBlindIndex], '2026-09-01')
        );
    }

    /**
     * Issue #2029, on rows as the update leaves them — the new column
     * NULL: a request refused then filed again under another accent is
     * held, and both rows now carry their spelling index.
     */
    public function testRowsFromBeforeTheSpellingIndexAreComputedAndCompared(): void
    {
        $refused = $this->create($this->yearId, 'Léa');
        $this->repository->updateStatus($refused, 'refused', new \DateTimeImmutable());
        $again = $this->create($this->yearId, 'Lea');
        $this->pdo->exec('UPDATE registration_requests SET name_dob_spelling_blind_index = NULL');

        $candidates = $this->repository->findQueueCandidatesForYear($this->yearId);
        $this->assertSame([$again], array_map(static fn($c) => $c->id, $candidates));
        $this->assertNotNull($candidates[0]->earlierRefusalAt);
        $request = $this->repository->findById($again);
        $this->assertNotNull($request);
        $this->assertNotNull($this->repository->findEarlierRefusal($request));

        $indexes = $this->pdo->query(
            'SELECT name_dob_spelling_blind_index FROM registration_requests'
        )->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertCount(2, $indexes);
        $this->assertNotNull($indexes[0]);
        $this->assertSame($indexes[0], $indexes[1]);
    }

    /**
     * Issue #2076, on the production engine: an index an older
     * NameDobKey::SPELLING_VERSION computed is computed again before the
     * comparison, so « Michał » refused before the change holds « Michal ».
     */
    public function testIndexesOfAnOlderSpellingVersionAreComputedAgain(): void
    {
        $refused = $this->create($this->yearId, 'Michał');
        $this->repository->updateStatus($refused, 'refused', new \DateTimeImmutable());
        $again = $this->create($this->yearId, 'Michal');
        $this->pdo->exec(
            "UPDATE registration_requests SET name_dob_spelling_version = 1,
                    name_dob_spelling_blind_index = CONCAT('older-', id)"
        );

        $candidates = $this->repository->findQueueCandidatesForYear($this->yearId);
        $this->assertSame([$again], array_map(static fn($c) => $c->id, $candidates));
        $this->assertNotNull($candidates[0]->earlierRefusalAt);
        $this->assertSame(
            [(string) NameDobKey::SPELLING_VERSION],
            array_map('strval', array_unique($this->pdo->query(
                'SELECT name_dob_spelling_version FROM registration_requests'
            )->fetchAll(\PDO::FETCH_COLUMN)))
        );
    }

    /**
     * « E-mails de décision à envoyer » (issue #843, IT-01 then IT-05): a
     * correlated NOT EXISTS over registration_decision_emails, choosing the
     * decision with a CASE on the request's status — on the engine that
     * runs it. Sent for the current decision: not counted. Sent for an
     * earlier decision, planned, or never planned: counted.
     */
    public function testTheDecisionEmailCountReadsTheEmailTable(): void
    {
        $toldAccepted = $this->create($this->yearId, 'Ana');
        $this->repository->updateStatus($toldAccepted, 'accepted', null);
        RegistrationTestHelper::recordDecisionEmailSent($this->pdo, $toldAccepted, 'accepted');

        $toldThenRefused = $this->create($this->yearId, 'Eli');
        $this->repository->updateStatus($toldThenRefused, 'accepted', null);
        RegistrationTestHelper::recordDecisionEmailSent($this->pdo, $toldThenRefused, 'accepted');
        $this->repository->updateStatus($toldThenRefused, 'refused', new \DateTimeImmutable());

        $planned = $this->create($this->yearId, 'Noa');
        $this->repository->updateStatus($planned, 'refused', new \DateTimeImmutable());
        (new \Modules\Registration\Repository\DecisionEmailRepository($this->pdo))->insert(
            $planned,
            'refused',
            'scheduled',
            new \DateTimeImmutable('+1 day'),
            1,
            false,
            new \DateTimeImmutable()
        );

        $neverPlanned = $this->create($this->yearId, 'Tom');
        $this->repository->updateStatus($neverPlanned, 'encoded', new \DateTimeImmutable());
        $this->create($this->yearId, 'Zoé');

        $this->assertSame(3, $this->repository->countDecisionEmailsToSendForYears([$this->yearId]));
        $this->assertSame(0, $this->repository->countDecisionEmailsToSendForYears([$this->previousYearId]));

        RegistrationTestHelper::recordDecisionEmailSent($this->pdo, $toldThenRefused, 'refused');
        $this->assertSame(2, $this->repository->countDecisionEmailsToSendForYears([$this->yearId]));
    }

    /**
     * The premise of the siblings query: `member_years.is_active` is the
     * engine's boolean, an active enrolment reads back as 1 and is the
     * column's default — what `my.is_active = 1` compares against.
     */
    public function testAnActiveEnrolmentReadsBackAsOne(): void
    {
        $column = $this->pdo->query(
            "SELECT DATA_TYPE, COLUMN_DEFAULT FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'member_years' AND COLUMN_NAME = 'is_active'"
        )->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($column, 'member_years.is_active exists');
        $this->assertSame('tinyint', strtolower((string) $column['DATA_TYPE']));

        $memberId = RegistrationTestHelper::insertMember($this->pdo, 'PREMISE');
        $this->pdo->prepare('INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, '
            . 'last_name_encrypted) VALUES (?, ?, ?, ?)')->execute([$memberId, $this->yearId, 'x', 'x']);
        $this->assertSame(
            1,
            (int) $this->pdo->query("SELECT is_active FROM member_years WHERE member_id = {$memberId}")->fetchColumn()
        );
    }

    /**
     * Declared siblings still in the unit: an active enrolment in the
     * current year or in the request's own year — read per request from
     * the outer row — each sibling once, however many years they are
     * enrolled in, a merged one under the identity it was folded into.
     */
    public function testPresentSiblingsReadTheRequestsOwnYearOnTheRealSchema(): void
    {
        $targetYearId = RegistrationTestHelper::insertScoutYear($this->pdo, '2027-2028', '2027-09-01', '2028-08-31');

        $bothYears = $this->member('BOTH', [$this->yearId => true, $targetYearId => true]);
        $reEnrolled = $this->member('NEXT', [$this->yearId => false, $targetYearId => true]);
        $left = $this->member('LEFT', [$this->previousYearId => true, $this->yearId => false]);
        $merged = $this->member('MERGED', []);
        $kept = $this->member('KEPT', [$this->yearId => true]);
        $this->pdo->prepare('UPDATE members SET merged_into_member_id = ? WHERE id = ?')->execute([$kept, $merged]);

        $forTarget = $this->create($targetYearId, 'Léa', [$bothYears, $reEnrolled, $left, $merged]);
        $inYear = $this->create($this->yearId, 'Noa', [$reEnrolled, $left]);

        $this->assertSame(
            // The merged sibling is answered under the identity it was
            // folded into (issue #914), never under the merged row.
            [$forTarget => [$bothYears, $reEnrolled, $kept]],
            $this->repository->findPresentSiblingMemberIdsForRequests([$forTarget, $inYear], $this->yearId)
        );
        // The screens that show siblings still read all four.
        $this->assertSame([$forTarget => 4], $this->repository->countSiblingsForRequests([$forTarget]));
    }

    /**
     * @param array<int, bool> $enrolments scout year id => is_active
     */
    private function member(string $deskId, array $enrolments): int
    {
        $memberId = RegistrationTestHelper::insertMember($this->pdo, $deskId);
        $insert = $this->pdo->prepare('INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, '
            . 'last_name_encrypted, is_active) VALUES (?, ?, ?, ?, ?)');
        foreach ($enrolments as $yearId => $active) {
            $insert->execute([
                $memberId,
                $yearId,
                $this->encryption->encrypt('Jules', 'member_years.first_name'),
                $this->encryption->encrypt('Dupont', 'member_years.last_name'),
                $active ? 1 : 0,
            ]);
        }

        return $memberId;
    }

    /**
     * @param array<int> $siblingMemberIds
     */
    /**
     * The "Année scoute" workflow's three counts, one conditional SUM each,
     * on the production engine — and zeros, not NULLs, for an empty year.
     */
    public function testTheWaitingCountsReadOneYearOnTheRealSchema(): void
    {
        $this->assertSame(
            ['pending' => 0, 'accepted' => 0, 'accepted_without_intended_section' => 0],
            $this->repository->countWaitingForYear($this->yearId)
        );

        $branchId = RegistrationTestHelper::insertAgeBranch($this->pdo, 'LOUV', 'Louveteaux', 20);
        $this->pdo->prepare('INSERT INTO sections (desk_code, age_branch_id, name) VALUES (?, ?, ?)')
            ->execute(['LOUV1', $branchId, 'Meute']);
        $sectionId = (int) $this->pdo->lastInsertId();

        $this->create($this->yearId, 'Léa');
        $this->repository->updateStatus($this->create($this->yearId, 'Tom'), 'accepted', null);
        $placed = $this->create($this->yearId, 'Zoé');
        $this->repository->updateStatus($placed, 'accepted', null);
        $this->repository->updateIntendedSection($placed, $sectionId);
        $this->create($this->previousYearId, 'Eva');

        $this->assertSame(
            ['pending' => 1, 'accepted' => 2, 'accepted_without_intended_section' => 1],
            $this->repository->countWaitingForYear($this->yearId)
        );
    }

    private function create(int $yearId, string $firstName, array $siblingMemberIds = []): int
    {
        return $this->repository->create($yearId, [
            'parent_name' => 'Marie Dupont', 'child_last_name' => 'Dupont', 'child_first_name' => $firstName,
            'gender' => 'F', 'birth_date' => '2019-05-12', 'street' => 'Rue', 'number' => '1',
            'postal_code' => '1000', 'city' => 'Ville', 'email' => 'marie@example.com',
            'phone1' => '000', 'phone2' => null, 'remarks' => null,
        ], null, $siblingMemberIds)['id'];
    }
}
