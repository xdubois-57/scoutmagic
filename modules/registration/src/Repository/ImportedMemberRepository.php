<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Registration\Repository;

use Core\Member\NameDobKey;
use Core\Security\DecryptionException;
use Core\Security\EncryptionService;

/**
 * The members a Desk import produced for a scout year, as the registration
 * module links its requests to them: whom an accepted request is the same
 * child as (`Service\ReconciliationService`), whether that member was there
 * before the request (issue #1518), whether a new request names a child who
 * is already a member (`Service\ExistingMemberGuard`), and where an encoded
 * one is written to (`Service\ExternalMailingListService`).
 *
 * Every member of the year counts here — active rows only, any role — and
 * not just the animés `PassageRosterRepository` is about: a request is
 * reconciled against whatever Desk sent, not against a filtered roster.
 *
 * These statements used to live in the two services (issue #646).
 * ARCHITECTURE.md §13 keeps PDO in the Repository layer and SECURITY.md §5
 * keeps decryption there, so what the services receive is already the
 * plain value — or, for reconciliation, the blind index that value hashes
 * to — never a ciphertext.
 */
class ImportedMemberRepository
{
    public function __construct(
        private \PDO $pdo,
        private EncryptionService $encryption
    ) {
    }

    /**
     * The `registration_name_dob` blind index of every active member of
     * $scoutYearId — the same index `RegistrationRequestRepository::create()`
     * stores on a request, so the two compare with a plain equality. A
     * member with no birth date has no such index and is absent.
     *
     * The rows are decrypted here because they have to be: a freshly
     * imported member_year has no stored index of this kind to read. The
     * set is bounded by one year, never every historical one.
     *
     * @return array<int, array{member_id: int, name_dob_blind_index: string}> in the order the database reads them
     */
    public function findNameDobBlindIndexesForYear(int $scoutYearId): array
    {
        $indexes = [];
        foreach ($this->findActiveForYear($scoutYearId) as $member) {
            if ($member->birthDate === null) {
                continue;
            }
            $normalized = RegistrationRequestRepository::normalizeForNameDobBlindIndex(
                $member->lastName,
                $member->firstName,
                $member->birthDate
            );
            $indexes[] = [
                'member_id' => $member->memberId,
                'name_dob_blind_index' => $this->encryption->blindIndex($normalized, 'registration_name_dob'),
            ];
        }

        return $indexes;
    }

    /**
     * Every active member of $scoutYearId Desk gives a birth date for, with
     * their name and birth date of that year, decrypted. A row without one
     * can match nobody, so it is left out before anything of it is
     * decrypted: an unreadable name there must stop no comparison. Bounded by one year, never every historical
     * one, and never handed to a public page (issue #2029).
     *
     * @return list<ImportedMember> in the order the database reads them
     */
    public function findActiveForYear(int $scoutYearId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, member_id, first_name_encrypted, last_name_encrypted, birth_date_encrypted
             FROM member_years
             WHERE scout_year_id = ? AND is_active = 1 AND birth_date_encrypted IS NOT NULL'
        );
        $stmt->execute([$scoutYearId]);

        return array_map($this->hydrateMember(...), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * findActiveForYear(), with a member whose record no longer decrypts
     * left out and counted instead of stopping the whole read (issue
     * #2076): what a comparison that must go on for everybody else reads.
     *
     * @return array{members: list<ImportedMember>, unreadable: int}
     */
    public function findReadableActiveForYear(int $scoutYearId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, member_id, first_name_encrypted, last_name_encrypted, birth_date_encrypted
             FROM member_years
             WHERE scout_year_id = ? AND is_active = 1 AND birth_date_encrypted IS NOT NULL'
        );
        $stmt->execute([$scoutYearId]);
        $members = [];
        $unreadable = 0;
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            try {
                $members[] = $this->hydrateMember($row);
            } catch (DecryptionException) {
                $unreadable++;
            }
        }

        return ['members' => $members, 'unreadable' => $unreadable];
    }

    /**
     * Who $memberId is, on the most recent scout year that holds them —
     * active there or not — and since when: the label of the first one.
     * Null for a member no scout year holds.
     *
     * @return array{member: ImportedMember, since: string}|null
     */
    public function findIdentity(int $memberId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT my.id, my.member_id, my.first_name_encrypted, my.last_name_encrypted, my.birth_date_encrypted,
                    sy.label
             FROM member_years my JOIN scout_years sy ON sy.id = my.scout_year_id
             WHERE my.member_id = ?
             ORDER BY sy.start_date DESC'
        );
        $stmt->execute([$memberId]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        if ($rows === []) {
            return null;
        }

        return [
            'member' => $this->hydrateMember($rows[0]),
            'since' => (string) $rows[array_key_last($rows)]['label'],
        ];
    }

    /**
     * Whether the child these three values name is an ACTIVE member of any
     * of $scoutYearIds (issue #1518): surname AND first name AND date of
     * birth, never fewer — whatever the spelling (issue #2029): accents,
     * hyphens, apostrophes and spaces do not count
     * (`Core\Member\NameDobKey::spelling()`). The reconciliation does NOT
     * link on this comparison; it keeps the exact index above.
     *
     * No index of this kind is stored on a member: the active rows of at
     * most the years given — the public form passes two — are decrypted,
     * and the read stops at the first year that holds the child.
     *
     * @param array<int, int> $scoutYearIds
     */
    public function hasActiveMemberNamed(
        string $lastName,
        string $firstName,
        string $birthDate,
        array $scoutYearIds
    ): bool {
        $wanted = NameDobKey::spelling($lastName, $firstName, $birthDate);

        foreach (array_unique($scoutYearIds) as $scoutYearId) {
            foreach ($this->findActiveForYear($scoutYearId) as $member) {
                if ($member->birthDate !== null
                    && NameDobKey::spelling($member->lastName, $member->firstName, $member->birthDate) === $wanted
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param array<string, mixed> $row */
    private function hydrateMember(array $row): ImportedMember
    {
        return new ImportedMember(
            memberId: (int) $row['member_id'],
            memberYearId: (int) $row['id'],
            lastName: $this->encryption->decrypt((string) $row['last_name_encrypted'], 'member_years.last_name'),
            firstName: $this->encryption->decrypt((string) $row['first_name_encrypted'], 'member_years.first_name'),
            birthDate: $row['birth_date_encrypted'] !== null
                ? $this->encryption->decrypt((string) $row['birth_date_encrypted'], 'member_years.birth_date')
                : null
        );
    }

    /**
     * Whether $memberId already existed before a request of $scoutYearId
     * filed at $receivedAt (issue #1518): its record was created before
     * that instant or within the same second — both columns hold whole
     * seconds, and a tie is counted as before, so that the boundary never
     * opens the link #1518 closes (#1575 review) — or it holds a member_years row — active or not — in a
     * scout year that starts before the request's own.
     *
     * Both clocks are the application's: `members.created_at` is written
     * by `Core\Import\MemberRepository::upsertByDeskId()` from PHP, as
     * `received_at` is by `RegistrationRequestRepository::create()`, never
     * from a column default. An unknown member answers false; the caller
     * has nothing to link then anyway.
     */
    public function existedBefore(int $memberId, int $scoutYearId, \DateTimeImmutable $receivedAt): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM members m
             WHERE m.id = ?
               AND (m.created_at <= ?
                    OR EXISTS (
                        SELECT 1 FROM member_years my
                        JOIN scout_years sy ON sy.id = my.scout_year_id
                        WHERE my.member_id = m.id
                          AND sy.start_date < (SELECT start_date FROM scout_years WHERE id = ?)
                    ))'
        );
        $stmt->execute([$memberId, $receivedAt->format('Y-m-d H:i:s'), $scoutYearId]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * The Desk address of each of $memberIds on their active $scoutYearId
     * row, decrypted as stored — null when Desk has none, never trimmed or
     * dropped: what to do with a member nobody can write to is the
     * caller's decision. A member with no active row that year is absent.
     *
     * @param array<int, int> $memberIds
     * @return array<int, array{member_id: int, email: ?string}>
     */
    public function findEmailsForYear(array $memberIds, int $scoutYearId): array
    {
        $memberIds = array_values($memberIds);
        if ($memberIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($memberIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT member_id, email_encrypted FROM member_years
             WHERE member_id IN ({$placeholders}) AND scout_year_id = ? AND is_active = 1"
        );
        $stmt->execute([...$memberIds, $scoutYearId]);

        $members = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $members[] = [
                'member_id' => (int) $row['member_id'],
                'email' => $row['email_encrypted'] !== null
                    ? $this->encryption->decrypt($row['email_encrypted'], 'member_years.email')
                    : null,
            ];
        }

        return $members;
    }
}
