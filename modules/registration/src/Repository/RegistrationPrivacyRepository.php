<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Registration\Repository;

use Core\Member\NameDobKey;
use Core\Privacy\PrivacyRows;
use Core\Security\EncryptionService;

/**
 * What the registration module holds on one person, for its RGPD provider.
 *
 * A request is the person's when it was linked to their member record,
 * when its child has their name and birth date, or when its address or one
 * of its secondary addresses has one of their e-mail indexes and its child
 * is no member. Found by the address while its child IS another member, it
 * is a sibling's on a family address, and is only listed to be checked. The
 * rest is keyed on the member: re-enrolments, passage notes, section
 * transfers, the sibling links a family's request makes to them, and the
 * friend wishes that name them.
 */
class RegistrationPrivacyRepository
{
    /** What a friend's name becomes once anonymised, encrypted like any other. */
    public const ANONYMISED_MARKER = '(anonymisé)';

    private const FAMILY_COMMENT_CONTEXT = 'registration_reenrollments.family_comment';
    private const FRIEND_NAME_CONTEXT = 'registration_friend_wishes.raw_name';

    private PrivacyRows $rows;

    public function __construct(\PDO $pdo, private EncryptionService $encryption)
    {
        $this->rows = new PrivacyRows($pdo, $encryption);
    }

    /**
     * The requests that are the person's own: linked to their member
     * record, carrying their name and birth date, or found by one of their
     * addresses while linked to NO member — a child the unit never took in,
     * whose request only the address holder can have made.
     *
     * A request found by the address alone and linked to ANOTHER member is
     * not here: the address is a family's, and the request is a brother's
     * or a sister's ({@see addressOnlyRequestIdsOf()}).
     *
     * @param list<int> $memberIds
     * @param list<string> $emailIndexes under the module's `registration_email` purpose
     * @param list<string> $nameDobKeys the subject's name + birth-date keys, indexed here
     * @return list<int>
     */
    public function requestIdsOf(array $memberIds, array $emailIndexes, array $nameDobKeys): array
    {
        $nameDobIndexes = array_map(
            fn(string $key): string => $this->encryption->blindIndex($key, NameDobKey::BLIND_INDEX_CONTEXT),
            $nameDobKeys
        );

        return array_values(array_unique([
            ...$this->rows->ids('SELECT id FROM registration_requests WHERE linked_member_id IN ({in})', $memberIds),
            ...$this->requestIdsByAddress($emailIndexes, true),
            ...$this->rows->ids(
                'SELECT id FROM registration_requests WHERE name_dob_blind_index IN ({in})',
                $nameDobIndexes
            ),
        ]));
    }

    /**
     * The requests found by one of the addresses only, whose child is
     * another member: a sibling's, on a family address. Never erased
     * automatically — the preview lists them to be checked by hand
     * (maintainer decision of 5 December 2026).
     *
     * @param list<int> $ownRequestIds what {@see requestIdsOf()} found
     * @param list<string> $emailIndexes
     * @return list<int>
     */
    public function addressOnlyRequestIdsOf(array $ownRequestIds, array $emailIndexes): array
    {
        return array_values(array_diff($this->requestIdsByAddress($emailIndexes, false), $ownRequestIds));
    }

    /**
     * @param list<string> $emailIndexes
     * @return list<int>
     */
    private function requestIdsByAddress(array $emailIndexes, bool $unlinked): array
    {
        $link = $unlinked ? 'r.linked_member_id IS NULL' : 'r.linked_member_id IS NOT NULL';

        return array_values(array_unique([
            ...$this->rows->ids(
                "SELECT r.id FROM registration_requests r WHERE {$link} AND r.email_blind_index IN ({in})",
                $emailIndexes
            ),
            ...$this->rows->ids(
                "SELECT r.id FROM registration_requests r JOIN registration_secondary_emails s
                 ON s.registration_request_id = r.id WHERE {$link} AND s.email_blind_index IN ({in})",
                $emailIndexes
            ),
        ]));
    }

    /** The family's comment on a re-enrolment, in clear; `PrivacyRows::UNREADABLE` when it no longer decrypts. */
    public function familyComment(mixed $encrypted): ?string
    {
        return $this->rows->decrypt($encrypted, self::FAMILY_COMMENT_CONTEXT);
    }

    /**
     * Everything the cascade takes with them goes too: secondary
     * addresses, confirmation and decision mails, sibling links, the
     * friend wishes the request carried.
     *
     * @param list<int> $requestIds
     */
    public function deleteRequests(array $requestIds): int
    {
        return $this->rows->execute('DELETE FROM registration_requests WHERE id IN ({in})', $requestIds);
    }

    /**
     * The sibling links ANOTHER family's request makes to this member
     * (`member_id` has no cascade). The request itself is theirs and stays.
     *
     * @param list<int> $memberIds
     * @param list<int> $ownRequestIds requests deleted anyway, not counted twice
     */
    public function countSiblingLinksOf(array $memberIds, array $ownRequestIds): int
    {
        return $this->rows->count(
            'SELECT COUNT(*) FROM registration_request_siblings WHERE member_id IN ({in})'
                . self::notIn('registration_request_id', $ownRequestIds),
            $memberIds,
            [],
        );
    }

    /** @param list<int> $memberIds */
    public function deleteSiblingLinksOf(array $memberIds): int
    {
        return $this->rows->execute('DELETE FROM registration_request_siblings WHERE member_id IN ({in})', $memberIds);
    }

    /**
     * @param list<int> $memberIds
     * @return list<array<string, mixed>>
     */
    public function reenrollmentsOf(array $memberIds): array
    {
        return $this->rows->fetchAll(
            'SELECT r.id, y.label AS year_label, r.decision, r.family_comment_encrypted, r.answered_at
             FROM registration_reenrollments r JOIN scout_years y ON y.id = r.scout_year_id
             WHERE r.member_id IN ({in}) ORDER BY y.start_date, r.id',
            $memberIds
        );
    }

    /**
     * @param list<int> $reenrollmentIds
     * @return list<string> the friends named, decrypted
     */
    public function friendNamesOf(array $reenrollmentIds): array
    {
        return array_map(
            fn(array $row): string
                => (string) $this->rows->decrypt($row['raw_name_encrypted'], self::FRIEND_NAME_CONTEXT),
            $this->rows->fetchAll(
                'SELECT raw_name_encrypted FROM registration_friend_wishes WHERE reenrollment_id IN ({in}) ORDER BY id',
                $reenrollmentIds
            )
        );
    }

    /**
     * The passage notes of these members — whether the staff wrote one,
     * never its text, which is not even read here.
     *
     * @param list<int> $memberIds
     * @return list<array<string, mixed>>
     */
    public function passageNotesOf(array $memberIds): array
    {
        return $this->rows->fetchAll(
            'SELECT y.label AS year_label, n.staff_note_encrypted IS NOT NULL AS has_staff_note, n.updated_at
             FROM registration_passage_notes n JOIN scout_years y ON y.id = n.scout_year_id
             WHERE n.member_id IN ({in}) ORDER BY y.start_date, n.id',
            $memberIds
        );
    }

    /**
     * @param list<int> $memberIds
     * @return array{reenrollments: int, passage_notes: int, section_transfers: int}
     */
    public function countMemberRowsOf(array $memberIds): array
    {
        return [
            'reenrollments' => $this->rows->count(
                'SELECT COUNT(*) FROM registration_reenrollments WHERE member_id IN ({in})',
                $memberIds
            ),
            'passage_notes' => $this->rows->count(
                'SELECT COUNT(*) FROM registration_passage_notes WHERE member_id IN ({in})',
                $memberIds
            ),
            'section_transfers' => $this->rows->count(
                'SELECT COUNT(*) FROM registration_section_transfers WHERE member_id IN ({in})',
                $memberIds
            ),
        ];
    }

    /** @param list<int> $memberIds */
    public function deleteMemberRowsOf(array $memberIds): int
    {
        return $this->rows->execute('DELETE FROM registration_reenrollments WHERE member_id IN ({in})', $memberIds)
            + $this->rows->execute('DELETE FROM registration_passage_notes WHERE member_id IN ({in})', $memberIds)
            + $this->rows->execute('DELETE FROM registration_section_transfers WHERE member_id IN ({in})', $memberIds);
    }

    /**
     * The wishes of OTHER children that name this member: their own
     * re-enrolments and requests are deleted anyway, and not counted here.
     *
     * @param list<int> $memberIds
     * @param list<int> $ownRequestIds
     * @return array{reenrollment: list<int>, request: list<int>}
     */
    public function friendWishesNaming(array $memberIds, array $ownRequestIds): array
    {
        return [
            'reenrollment' => $this->rows->ids(
                'SELECT w.id FROM registration_friend_wishes w
                 JOIN registration_reenrollments r ON r.id = w.reenrollment_id
                 WHERE w.matched_member_id IN ({in}) AND r.member_id NOT IN ({in})',
                $memberIds
            ),
            'request' => $this->rows->ids(
                'SELECT id FROM registration_request_friend_wishes WHERE matched_member_id IN ({in})'
                    . self::notIn('registration_request_id', $ownRequestIds),
                $memberIds
            ),
        ];
    }

    /**
     * The wish stays — the other child still asked to be with someone —
     * but no longer says with whom.
     *
     * @param array{reenrollment: list<int>, request: list<int>} $wishIds
     */
    public function anonymiseFriendWishes(array $wishIds): int
    {
        $marker = $this->encryption->encrypt(self::ANONYMISED_MARKER, self::FRIEND_NAME_CONTEXT);

        return $this->rows->execute(
            "UPDATE registration_friend_wishes
             SET matched_member_id = NULL, match_state = 'none', raw_name_encrypted = ?
             WHERE id IN ({in})",
            $wishIds['reenrollment'],
            [$marker]
        ) + $this->rows->execute(
            "UPDATE registration_request_friend_wishes
             SET matched_member_id = NULL, match_state = 'none', raw_name_encrypted = ?
             WHERE id IN ({in})",
            $wishIds['request'],
            [$marker]
        );
    }

    /**
     * A literal `NOT IN` on ids already read from the database: integers
     * only, so they are inlined rather than bound next to `{in}`.
     *
     * @param list<int> $ids
     */
    private static function notIn(string $column, array $ids): string
    {
        return $ids === [] ? '' : ' AND ' . $column . ' NOT IN (' . implode(',', array_map('intval', $ids)) . ')';
    }
}
