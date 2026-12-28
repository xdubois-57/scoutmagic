<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Registration\Repository;

use Core\Database\AdvisoryLock;
use Core\Database\ConstraintViolation;
use Core\Database\TransactionScope;
use Core\Security\EncryptionService;
use Core\Service\DateInput;

/**
 * `registration_reenrollments` and `registration_friend_wishes` — the only
 * place their two encrypted columns are ever written or read in clear
 * (SECURITY.md §5, ARCHITECTURE.md §7.2).
 *
 * **No blind index on either.** A blind index exists so a value can be
 * looked up by its exact text; nothing here ever is. A family comment is
 * read back to the family that wrote it, and a friend's name is resolved
 * once, server-side, by a name search that is deliberately fuzzy — not by
 * an equality lookup. Adding one would be a searchable copy of a third
 * party's name for no reader.
 *
 * **The absence of a row is "no answer yet."** There is no third decision
 * value, so `findAnswer()` returning null and a campaign's "who is still
 * silent" query read the same fact from the same place.
 */
class ReenrollmentRepository
{
    /** Followed by the member id: one lock per child being answered for. */
    public const ANSWER_LOCK_PREFIX = 'registration_reenrollment_';

    /** How long a submission waits for another one about the same child. */
    private const ANSWER_LOCK_WAIT_SECONDS = 5;

    public function __construct(
        private \PDO $pdo,
        private EncryptionService $encryption
    ) {
    }

    /**
     * Store a family's answer, replacing any earlier one for the same
     * member and year (the table's own UNIQUE says there is at most one).
     *
     * The wishes are rewritten wholesale rather than merged: they are one
     * answer to one question, and a partial update would leave a family's
     * second thoughts sitting next to their first.
     *
     * **One transaction, answer and wishes together** (issue #592). Two
     * guardians answering for the same child at the same moment used to be
     * two unrelated statement sequences: the loser of the INSERT could
     * rewrite the winner's row between the winner's INSERT and its wishes,
     * and the child ended up with both families' wishes merged. In one
     * transaction the winner's row is locked until its wishes are written
     * and committed; the loser's INSERT waits on the unique index, is
     * refused only then, and replaces a complete answer with its own.
     * Checked before the transaction opens, the existing answer is read
     * again after the refusal — the first read of the transaction, so it
     * sees what the winner committed. A caller already inside a
     * transaction keeps it: this method joins it rather than nesting.
     *
     * @param array<int, array{raw_name: string, matched_member_id: ?int, match_state: string}> $friendWishes
     *        already resolved and already capped by the caller
     */
    public function saveAnswer(
        int $memberId,
        int $scoutYearId,
        string $decision,
        ?int $preferredSectionId,
        ?string $familyComment,
        ?int $answeredByUserAccountId,
        array $friendWishes
    ): int {
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $comment = $familyComment !== null && trim($familyComment) !== ''
            ? $this->encryption->encrypt(trim($familyComment), 'registration_reenrollments.family_comment')
            : null;

        $existingId = $this->findAnswerId($memberId, $scoutYearId);

        $ownTransaction = !$this->pdo->inTransaction();
        if ($ownTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            $id = $this->writeAnswer(
                $existingId,
                $memberId,
                $scoutYearId,
                [$decision, $preferredSectionId, $comment, $now, $answeredByUserAccountId],
                $friendWishes
            );
            if ($ownTransaction) {
                $this->pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTransaction) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return $id;
    }

    /**
     * Run `$work` while nobody else reads-then-writes the answers of these
     * children: two guardians sending at the same instant would otherwise
     * both check for a conflict before either had written (#2153).
     *
     * A bounded wait rather than an immediate refusal (Core\Database\
     * AdvisoryLock's rule asks for the argument): the two sends this exists
     * for arrive together, the section is a few queries, and only a signed-in
     * family reaches it, for its own children. Taken in id order, so two
     * households sharing children cannot block each other.
     *
     * @template T of object
     * @param list<int> $memberIds
     * @param callable(): T $work
     * @return T|null null when another submission still holds one of them
     */
    public function withAnswersLocked(array $memberIds, callable $work): ?object
    {
        sort($memberIds);
        $held = [];
        try {
            foreach ($memberIds as $memberId) {
                $name = self::ANSWER_LOCK_PREFIX . $memberId;
                if (!AdvisoryLock::acquire($this->pdo, $name, self::ANSWER_LOCK_WAIT_SECONDS)) {
                    return null;
                }
                $held[] = $name;
            }

            return $work();
        } finally {
            foreach (array_reverse($held) as $name) {
                AdvisoryLock::release($this->pdo, $name);
            }
        }
    }

    /**
     * One transaction around several writes, tried a second time when two
     * guardians answered for the same children at the same moment.
     *
     * Inside this transaction saveAnswer()'s own recovery cannot work: an
     * earlier read fixed what the transaction can see, so the row that
     * refused the INSERT stays invisible to it. Starting over sees it. A
     * deadlock between the two submissions is retried the same way.
     *
     * @param callable(): void $work
     */
    public function transactionally(callable $work): void
    {
        $joined = $this->pdo->inTransaction();
        try {
            TransactionScope::run($this->pdo, $work);
        } catch (\PDOException $e) {
            if ($joined || !(ConstraintViolation::isDuplicateKey($e) || $e->getCode() === '40001')) {
                throw $e;
            }
            TransactionScope::run($this->pdo, $work);
        }
    }

    /**
     * The body of saveAnswer(), inside its transaction.
     *
     * @param array{string, ?int, ?string, string, ?int} $answer decision, preferred section,
     *        encrypted comment, answered at, answered by
     * @param array<int, array{raw_name: string, matched_member_id: ?int, match_state: string}> $friendWishes
     */
    private function writeAnswer(
        ?int $existingId,
        int $memberId,
        int $scoutYearId,
        array $answer,
        array $friendWishes
    ): int {
        [$decision, $preferredSectionId, $comment, $now, $answeredByUserAccountId] = $answer;

        if ($existingId === null) {
            try {
                $stmt = $this->pdo->prepare(
                    'INSERT INTO registration_reenrollments
                        (member_id, scout_year_id, decision, preferred_section_id, family_comment_encrypted, '
                        . 'answered_at, answered_by_user_account_id)
                     VALUES (?, ?, ?, ?, ?, ?, ?)'
                );
                $stmt->execute([$memberId, $scoutYearId, $decision, $preferredSectionId, $comment, $now,
                    $answeredByUserAccountId]);
            } catch (\PDOException $e) {
                // Two answers for the same child crossed — both guardians,
                // or a double submit — and the unique index on (member,
                // year) refused this one. It is the later answer, so it
                // replaces the other below, exactly as a second answer
                // given a minute later would (issue #592).
                if (!ConstraintViolation::isDuplicateKey($e)) {
                    throw $e;
                }
                $existingId = $this->findAnswerId($memberId, $scoutYearId);
                if ($existingId === null) {
                    throw $e;
                }
            }
        }

        if ($existingId === null) {
            $id = (int) $this->pdo->lastInsertId();
        } else {
            $stmt = $this->pdo->prepare(
                'UPDATE registration_reenrollments
                    SET decision = ?, preferred_section_id = ?, family_comment_encrypted = ?,
                        answered_at = ?, answered_by_user_account_id = ?
                  WHERE id = ?'
            );
            $stmt->execute([$decision, $preferredSectionId, $comment, $now, $answeredByUserAccountId, $existingId]);
            $id = $existingId;

            $delete = $this->pdo->prepare('DELETE FROM registration_friend_wishes WHERE reenrollment_id = ?');
            $delete->execute([$id]);
        }

        $insert = $this->pdo->prepare(
            'INSERT INTO registration_friend_wishes (reenrollment_id, position, raw_name_encrypted, '
                . 'matched_member_id, match_state)
             VALUES (?, ?, ?, ?, ?)'
        );
        $position = 0;
        foreach ($friendWishes as $wish) {
            $insert->execute([
                $id,
                $position++,
                $this->encryption->encrypt($wish['raw_name'], 'registration_friend_wishes.raw_name'),
                $wish['matched_member_id'],
                $wish['match_state'],
            ]);
        }

        return $id;
    }

    /**
     * Record what the link with the « Départs » page just wrote into
     * member_years.leaving for this answer's child.
     *
     * A write of its own, never folded into saveAnswer(): the family
     * answering again does not by itself change what the automation last
     * put in the box, and an UPDATE that touched both would lose the
     * staff-has-the-last-word rule the moment a parent edited their
     * answer.
     */
    public function markAppliedLeaving(int $reenrollmentId, bool $applied): void
    {
        $stmt = $this->pdo->prepare('UPDATE registration_reenrollments SET applied_leaving = ? WHERE id = ?');
        $stmt->execute([$applied ? 1 : 0, $reenrollmentId]);
    }

    /**
     * Before a merge keeps one of two answers to the same campaign, give the
     * one that never touched a box the value of the one that did (#1574).
     *
     * `applied_leaving` is what the automation last put in the child's
     * `member_years.leaving` box for the PUBLIC year. Only an identity that
     * held a row for that year could ever write it: the other identity's
     * answer reads `NULL`, which `ReenrollmentDepartureService::apply()`
     * takes as « false ». Merged, the surviving box is the one the first
     * answer wrote to, so if the `NULL` answer is the one kept, a ticked box
     * (the automation's own, or the staff's) reads as a staff decision
     * against `false` and no later answer ever moves it again.
     *
     * Carrying the value over, rather than recomputing it from the box,
     * keeps a real staff decision a decision: it stays a difference between
     * the stored value and the box, exactly as before the merge.
     *
     * When both answers hold a value, or neither does, nothing is touched:
     * the rule of the answer kept stands, as it always did.
     *
     * Called before the merge deletes the loser of each pair.
     *
     * @return int how many answers received a value
     */
    public function shareAppliedLeaving(int $keptMemberId, int $duplicateMemberId): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT k.id AS kept_id, k.applied_leaving AS kept_applied,
                    d.id AS duplicate_id, d.applied_leaving AS duplicate_applied
             FROM registration_reenrollments k
             JOIN registration_reenrollments d ON d.scout_year_id = k.scout_year_id
             WHERE k.member_id = ? AND d.member_id = ?'
        );
        $stmt->execute([$keptMemberId, $duplicateMemberId]);

        $update = $this->pdo->prepare(
            'UPDATE registration_reenrollments SET applied_leaving = ? WHERE id = ? AND applied_leaving IS NULL'
        );
        $given = 0;
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $pair) {
            $keptValue = $pair['kept_applied'];
            $duplicateValue = $pair['duplicate_applied'];
            if ($keptValue === null && $duplicateValue !== null) {
                $update->execute([(int) $duplicateValue, (int) $pair['kept_id']]);
                $given += $update->rowCount();
            } elseif ($duplicateValue === null && $keptValue !== null) {
                $update->execute([(int) $keptValue, (int) $pair['duplicate_id']]);
                $given += $update->rowCount();
            }
        }

        return $given;
    }

    /**
     * A chief picking which of several candidates a typed name meant
     * (roadmap IT-17).
     *
     * The raw name is untouched: what the family wrote is what the family
     * wrote, and the resolution is a second fact beside it rather than a
     * correction of it. `MATCH_RESOLVED` rather than `MATCH_UNIQUE` so the
     * page can go on saying who decided.
     *
     * Returns false when the wish does not exist — the caller answers 404
     * rather than pretending it worked.
     */
    public function resolveWish(int $wishId, int $matchedMemberId): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE registration_friend_wishes SET matched_member_id = ?, match_state = ? WHERE id = ?'
        );
        $stmt->execute([$matchedMemberId, FriendWish::MATCH_RESOLVED, $wishId]);

        return $stmt->rowCount() > 0 || $this->wishExists($wishId);
    }

    /**
     * Which answer a wish belongs to, so a write can be checked against
     * the year and the member the page claims it is about rather than
     * against the id the request supplied.
     *
     * @return array{reenrollment_id: int, member_id: int, scout_year_id: int}|null
     */
    public function findWishOwner(int $wishId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT w.reenrollment_id, r.member_id, r.scout_year_id
             FROM registration_friend_wishes w
             JOIN registration_reenrollments r ON r.id = w.reenrollment_id
             WHERE w.id = ?'
        );
        $stmt->execute([$wishId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : [
            'reenrollment_id' => (int) $row['reenrollment_id'],
            'member_id' => (int) $row['member_id'],
            'scout_year_id' => (int) $row['scout_year_id'],
        ];
    }

    public function findWish(int $wishId): ?FriendWish
    {
        $stmt = $this->pdo->prepare('SELECT * FROM registration_friend_wishes WHERE id = ?');
        $stmt->execute([$wishId]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        return $this->hydrateWishes($rows)[0] ?? null;
    }

    private function wishExists(int $wishId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM registration_friend_wishes WHERE id = ?');
        $stmt->execute([$wishId]);

        return $stmt->fetchColumn() !== false;
    }

    public function findAnswer(int $memberId, int $scoutYearId): ?ReenrollmentAnswer
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM registration_reenrollments WHERE member_id = ? AND scout_year_id = ?'
        );
        $stmt->execute([$memberId, $scoutYearId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row !== false ? $this->hydrate($row) : null;
    }

    /**
     * Every answer for one target year, keyed by member id — what a
     * campaign's own screens read, so they never fire one query per child.
     *
     * @return array<int, ReenrollmentAnswer>
     */
    public function findAnswersForYear(int $scoutYearId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM registration_reenrollments WHERE scout_year_id = ?');
        $stmt->execute([$scoutYearId]);

        $answers = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $answers[(int) $row['member_id']] = $this->hydrate($row);
        }

        return $answers;
    }

    /**
     * The member ids that have answered for this year — the cheap half of
     * "who is still silent", without decrypting a single comment.
     *
     * @return array<int, int>
     */
    public function answeredMemberIds(int $scoutYearId): array
    {
        $stmt = $this->pdo->prepare('SELECT member_id FROM registration_reenrollments WHERE scout_year_id = ?');
        $stmt->execute([$scoutYearId]);

        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * The public form's own « avec qui » entries, for a request that has
     * no member id yet.
     *
     * Rewritten wholesale like the reenrollment ones, and for the same
     * reason: they are one answer to one question.
     *
     * @param array<int, array{raw_name: string, matched_member_id: ?int, match_state: string}> $friendWishes
     *        already resolved and already capped by the caller
     */
    public function saveRequestWishes(int $registrationRequestId, array $friendWishes): void
    {
        $delete = $this->pdo->prepare('DELETE FROM registration_request_friend_wishes WHERE registration_request_id = '
            . '?');
        $delete->execute([$registrationRequestId]);

        $insert = $this->pdo->prepare(
            'INSERT INTO registration_request_friend_wishes (registration_request_id, position, raw_name_encrypted, '
                . 'matched_member_id, match_state)
             VALUES (?, ?, ?, ?, ?)'
        );
        $position = 0;
        foreach ($friendWishes as $wish) {
            $insert->execute([
                $registrationRequestId,
                $position++,
                $this->encryption->encrypt($wish['raw_name'], 'registration_friend_wishes.raw_name'),
                $wish['matched_member_id'],
                $wish['match_state'],
            ]);
        }
    }

    /**
     * @return array<int, FriendWish>
     */
    public function findRequestWishes(int $registrationRequestId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM registration_request_friend_wishes WHERE registration_request_id = ? ORDER BY position ASC'
        );
        $stmt->execute([$registrationRequestId]);

        return $this->hydrateWishes($stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    private function findAnswerId(int $memberId, int $scoutYearId): ?int
    {
        $stmt = $this->pdo->prepare(
            'SELECT id FROM registration_reenrollments WHERE member_id = ? AND scout_year_id = ?'
        );
        $stmt->execute([$memberId, $scoutYearId]);
        $id = $stmt->fetchColumn();

        return $id !== false ? (int) $id : null;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): ReenrollmentAnswer
    {
        $id = (int) $row['id'];

        return new ReenrollmentAnswer(
            id: $id,
            memberId: (int) $row['member_id'],
            scoutYearId: (int) $row['scout_year_id'],
            decision: (string) $row['decision'],
            preferredSectionId: $row['preferred_section_id'] !== null ? (int) $row['preferred_section_id'] : null,
            familyComment: $row['family_comment_encrypted'] !== null
                ? $this->encryption->decrypt(
                    $row['family_comment_encrypted'],
                    'registration_reenrollments.family_comment'
                )
                : null,
            answeredAt: DateInput::requireFromStorage((string) $row['answered_at'], 'answered_at'),
            answeredByUserAccountId: $row['answered_by_user_account_id'] !== null
                ? (int) $row['answered_by_user_account_id']
                : null,
            friendWishes: $this->findWishes($id),
            appliedLeaving: $row['applied_leaving'] === null ? null : (bool) $row['applied_leaving'],
        );
    }

    /**
     * @return array<int, FriendWish>
     */
    private function findWishes(int $reenrollmentId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM registration_friend_wishes WHERE reenrollment_id = ? ORDER BY position ASC'
        );
        $stmt->execute([$reenrollmentId]);

        return $this->hydrateWishes($stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, FriendWish>
     */
    private function hydrateWishes(array $rows): array
    {
        $wishes = [];
        foreach ($rows as $row) {
            $wishes[] = new FriendWish(
                id: (int) $row['id'],
                position: (int) $row['position'],
                rawName: $this->encryption->decrypt($row['raw_name_encrypted'], 'registration_friend_wishes.raw_name'),
                matchedMemberId: $row['matched_member_id'] !== null ? (int) $row['matched_member_id'] : null,
                matchState: (string) $row['match_state'],
            );
        }

        return $wishes;
    }
}
