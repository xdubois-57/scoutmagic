<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy;

use Core\Member\NameDobKey;
use Core\Security\DecryptionException;
use Core\Security\EncryptionService;

/**
 * The core's reads behind {@see PrivacySubjectResolver}: who a member really
 * is across merges, what account an address opens, what a member's name
 * and birth date key is. Core tables only.
 */
class PrivacySubjectRepository
{
    /**
     * More hops than any merge chain can have: a merge always points at a
     * row that is not itself merged (Core\Member\Duplicate\MemberMergeService),
     * so a chain is one hop long in practice. The bound only keeps a
     * corrupted cycle from looping.
     */
    private const MAX_HOPS = 32;

    public function __construct(
        private readonly \PDO $pdo,
        private readonly EncryptionService $encryption
    ) {
    }

    /** The persistent record $memberId was merged into, or itself; null when it does not exist. */
    public function persistentMemberId(int $memberId): ?int
    {
        $statement = $this->pdo->prepare('SELECT merged_into_member_id FROM members WHERE id = ?');
        $current = $memberId;
        for ($hop = 0; $hop < self::MAX_HOPS; $hop++) {
            $statement->execute([$current]);
            $row = $statement->fetch(\PDO::FETCH_ASSOC);
            $statement->closeCursor();
            if ($row === false) {
                return $hop === 0 ? null : $current;
            }
            $next = $row['merged_into_member_id'] ?? null;
            if ($next === null) {
                return $current;
            }
            $current = (int) $next;
        }

        return $current;
    }

    /**
     * $rootId and every record merged into it, directly or through another
     * absorbed record.
     *
     * @return list<int>
     */
    public function memberWithAbsorbed(int $rootId): array
    {
        $all = [$rootId => true];
        $frontier = [$rootId];
        for ($hop = 0; $hop < self::MAX_HOPS && $frontier !== []; $hop++) {
            $placeholders = implode(',', array_fill(0, count($frontier), '?'));
            $statement = $this->pdo->prepare(
                "SELECT id FROM members WHERE merged_into_member_id IN ({$placeholders})"
            );
            $statement->execute($frontier);
            $frontier = [];
            foreach ($statement->fetchAll(\PDO::FETCH_COLUMN) as $id) {
                $id = (int) $id;
                if (!isset($all[$id])) {
                    $all[$id] = true;
                    $frontier[] = $id;
                }
            }
        }

        return array_keys($all);
    }

    /**
     * The normalised name + birth date key ({@see NameDobKey}) of every
     * year of these members that has a birth date.
     *
     * A row that does not decrypt yields no key, and `complete` is then
     * false: a module matching people by that key could miss what it holds
     * under the lost one, and the report must say so rather than look whole
     * ({@see PrivacySubject::isComplete()}).
     *
     * @param list<int> $memberIds
     * @return array{keys: list<string>, complete: bool}
     */
    public function nameDobKeys(array $memberIds): array
    {
        if ($memberIds === []) {
            return ['keys' => [], 'complete' => true];
        }
        $placeholders = implode(',', array_fill(0, count($memberIds), '?'));
        $statement = $this->pdo->prepare(
            "SELECT last_name_encrypted, first_name_encrypted, birth_date_encrypted FROM member_years
             WHERE member_id IN ({$placeholders}) AND birth_date_encrypted IS NOT NULL"
        );
        $statement->execute($memberIds);

        $keys = [];
        $complete = true;
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            try {
                $birthDate = $this->encryption->decrypt(
                    (string) $row['birth_date_encrypted'],
                    'member_years.birth_date'
                );
                if (trim($birthDate) === '') {
                    continue;
                }
                $key = NameDobKey::normalize(
                    $this->encryption->decrypt((string) $row['last_name_encrypted'], 'member_years.last_name'),
                    $this->encryption->decrypt((string) $row['first_name_encrypted'], 'member_years.first_name'),
                    $birthDate
                );
            } catch (DecryptionException) {
                $complete = false;
                continue;
            }
            $keys[$key] = true;
        }

        return ['keys' => array_map('strval', array_keys($keys)), 'complete' => $complete];
    }

    /**
     * The address an account signs in with, normalised; null when there is
     * no such account.
     *
     * An address that does not decrypt is no address, and `complete` is then
     * false — the account still exists and is still the subject; what a
     * module holds under the lost address may be missed, and the report
     * must say so ({@see PrivacySubject::isComplete()}).
     *
     * @return array{email: string|null, complete: bool}|null
     */
    public function accountEmail(int $userAccountId): ?array
    {
        $statement = $this->pdo->prepare('SELECT email_encrypted FROM user_accounts WHERE id = ?');
        $statement->execute([$userAccountId]);
        $encrypted = $statement->fetchColumn();
        if ($encrypted === false || $encrypted === null) {
            return null;
        }

        try {
            $email = $this->encryption->decrypt((string) $encrypted, 'user_accounts.email');
        } catch (DecryptionException) {
            return ['email' => null, 'complete' => false];
        }

        return ['email' => EncryptionService::normalizeEmailForIndex($email), 'complete' => true];
    }

    /**
     * The accounts that sign in with $normalizedEmail.
     *
     * @return list<int>
     */
    public function accountIdsForEmail(string $normalizedEmail): array
    {
        $statement = $this->pdo->prepare('SELECT id FROM user_accounts WHERE email_blind_index = ? ORDER BY id');
        $statement->execute([$this->encryption->blindIndex($normalizedEmail, 'email')]);

        return array_map('intval', $statement->fetchAll(\PDO::FETCH_COLUMN));
    }
}
