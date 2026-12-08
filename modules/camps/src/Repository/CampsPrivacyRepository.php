<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Camps\Repository;

use Core\Privacy\PrivacyRows;
use Core\Security\EncryptionService;

/**
 * What the camps module holds on one person, for its RGPD provider: the
 * stays they booked, the reviews they wrote, and the contact rows that
 * carry one of their e-mail addresses (a parent who owns a place, a
 * caretaker who is also a member's relative).
 *
 * Contacts are found by `camp_contacts.email_blind_index` only — the one
 * searchable thing about them, and it exists for this.
 */
class CampsPrivacyRepository
{
    private const CONTACT_CONTEXT = 'camp_contacts.value';
    private const BOOKED_BY_CONTEXT = 'camp_camps.booked_by_name';

    private PrivacyRows $rows;

    public function __construct(\PDO $pdo, private EncryptionService $encryption)
    {
        $this->rows = new PrivacyRows($pdo, $encryption);
    }

    /**
     * The place's name of a row selected with `p.name_encrypted AS
     * place_encrypted, p.name AS place`: encrypted, or still in the
     * retired clear column — PlaceRepository::nameFrom(), except that a
     * name that no longer decrypts reads {@see PrivacyRows::UNREADABLE}, as
     * every other encrypted field of the copy does, instead of failing the
     * whole RGPD answer.
     *
     * @param array<string, mixed> $row
     */
    private function placeOf(array $row): string
    {
        $encrypted = $row['place_encrypted'] ?? null;
        if ($encrypted !== null && $encrypted !== '') {
            return (string) $this->rows->decrypt($encrypted, PlaceRepository::NAME_CONTEXT);
        }

        return PlaceRepository::nameFrom($this->encryption, null, $row['place'] ?? null);
    }

    /**
     * @param list<int> $memberIds
     * @return list<array{
     *     camp_id: int, place: string, start_date: ?string, end_date: ?string, year_only: ?int,
     *     status: string, booked_by_name: ?string
     * }>
     */
    public function bookingsOf(array $memberIds): array
    {
        return array_map(fn(array $row): array => [
            'camp_id' => (int) $row['id'],
            'place' => $this->placeOf($row),
            'start_date' => $row['start_date'] === null ? null : (string) $row['start_date'],
            'end_date' => $row['end_date'] === null ? null : (string) $row['end_date'],
            'year_only' => $row['year_only'] === null ? null : (int) $row['year_only'],
            'status' => (string) $row['status'],
            'booked_by_name' => $row['booked_by_name'] === null
                ? null
                : $this->rows->decrypt($row['booked_by_name'], self::BOOKED_BY_CONTEXT),
        ], $this->rows->fetchAll(
            'SELECT c.id, p.name_encrypted AS place_encrypted, p.name AS place, c.start_date, c.end_date, c.year_only, '
                . 'c.status, c.booked_by_name
             FROM camp_camps c JOIN camp_places p ON p.id = c.place_id
             WHERE c.booked_by_member_id IN ({in}) ORDER BY c.id',
            $memberIds
        ));
    }

    /** @param list<int> $memberIds */
    public function countBookingsOf(array $memberIds): int
    {
        return $this->rows->count('SELECT COUNT(*) FROM camp_camps WHERE booked_by_member_id IN ({in})', $memberIds);
    }

    /**
     * Detaches the person from the stays they booked: the member link and
     * the name kept as its fallback both go, the stay stays.
     *
     * @param list<int> $campIds
     */
    public function unlinkBookings(array $campIds): int
    {
        return $this->rows->execute(
            'UPDATE camp_camps SET booked_by_member_id = NULL, booked_by_name = NULL WHERE id IN ({in})',
            $campIds
        );
    }

    /**
     * @param list<int> $memberIds
     * @return list<array<string, mixed>>
     */
    public function reviewsOf(array $memberIds): array
    {
        return array_map(function (array $row): array {
            $row['place'] = $this->placeOf($row);
            unset($row['place_encrypted']);

            return $row;
        }, $this->rows->fetchAll(
            'SELECT r.camp_id, p.name_encrypted AS place_encrypted, p.name AS place, r.rating, r.comment, r.created_at
             FROM camp_reviews r JOIN camp_camps c ON c.id = r.camp_id JOIN camp_places p ON p.id = c.place_id
             WHERE r.author_member_id IN ({in}) ORDER BY r.id',
            $memberIds
        ));
    }

    /** @param list<int> $memberIds */
    public function countReviewsOf(array $memberIds): int
    {
        return $this->rows->count('SELECT COUNT(*) FROM camp_reviews WHERE author_member_id IN ({in})', $memberIds);
    }

    /** @param list<int> $memberIds */
    public function unlinkReviewsOf(array $memberIds): int
    {
        return $this->rows->execute(
            'UPDATE camp_reviews SET author_member_id = NULL WHERE author_member_id IN ({in})',
            $memberIds
        );
    }

    /**
     * @param list<string> $blindIndexes
     * @return list<array{
     *     id: int, camp_id: int, place: string, role: ?string, name: ?string, email: ?string,
     *     phone: ?string, other_details: ?string
     * }>
     */
    public function contactsOf(array $blindIndexes): array
    {
        return array_map(fn(array $row): array => [
            'id' => (int) $row['id'],
            'camp_id' => (int) $row['camp_id'],
            'place' => $this->placeOf($row),
            'role' => $row['role_label'] === null ? null : (string) $row['role_label'],
            'name' => $this->nullableDecrypt($row['name']),
            'email' => $this->nullableDecrypt($row['email']),
            'phone' => $this->nullableDecrypt($row['phone']),
            'other_details' => $this->nullableDecrypt($row['other_details']),
        ], $this->rows->fetchAll(
            'SELECT k.id, k.camp_id, p.name_encrypted AS place_encrypted, p.name AS place, k.role_label, k.name, '
                . 'k.email, k.phone, k.other_details
             FROM camp_contacts k JOIN camp_camps c ON c.id = k.camp_id JOIN camp_places p ON p.id = c.place_id
             WHERE k.email_blind_index IN ({in}) ORDER BY k.id',
            $blindIndexes
        ));
    }

    /** @param list<string> $blindIndexes */
    public function countContactsOf(array $blindIndexes): int
    {
        return $this->rows->count(
            'SELECT COUNT(*) FROM camp_contacts WHERE email_blind_index IN ({in})',
            $blindIndexes
        );
    }

    private function nullableDecrypt(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : $this->rows->decrypt($value, self::CONTACT_CONTEXT);
    }
}
