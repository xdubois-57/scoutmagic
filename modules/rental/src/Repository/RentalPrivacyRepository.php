<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Repository;

use Core\Privacy\PrivacyRows;
use Core\Security\EncryptionService;

/**
 * What the rental module holds on one person, for its RGPD provider
 * (docs/privacy/inventory.md, « rental »):
 *
 * - as a **renter** — the bookings made under one of their addresses
 *   (`renter_email_blind_index`, purpose `rental_renter_email`) or from
 *   their account, and the extra addresses learned for somebody else's
 *   booking;
 * - as a **manager** — the assets they manage, and every action recorded
 *   under their member id or account id. Those `*_member_id` columns carry
 *   no foreign key (the rental schema predates the rule), so nothing
 *   cascades: they are let go of here.
 *
 * A booking « gave rise to a contract or a payment » when it was confirmed
 * or closed, when the renter accepted the conditions, when a receivable
 * was raised for it, or when a security deposit was handled: those are
 * kept until the module's own purge; the others are deleted. Every query
 * is a full literal statement — no table name is ever assembled.
 */
class RentalPrivacyRepository
{
    private const COUNT_MEMBER_ACTIONS = [
        'SELECT COUNT(*) FROM rental_blocks WHERE created_by_member_id IN ({in})',
        'SELECT COUNT(*) FROM rental_booking_comments WHERE author_member_id IN ({in})',
        'SELECT COUNT(*) FROM rental_booking_milestone_marks WHERE marked_by_member_id IN ({in})',
        'SELECT COUNT(*) FROM rental_booking_modifications WHERE created_by_member_id IN ({in})
            OR sent_by_member_id IN ({in}) OR closed_by_member_id IN ({in})',
        'SELECT COUNT(*) FROM rental_documents WHERE created_by_member_id IN ({in})',
        'SELECT COUNT(*) FROM rental_meter_readings WHERE recorded_by_member_id IN ({in})',
        'SELECT COUNT(*) FROM rental_inventory_validations WHERE validated_by_member_id IN ({in})',
        'SELECT COUNT(*) FROM rental_incidents WHERE decided_by_member_id IN ({in}) OR created_by_member_id IN ({in})',
        'SELECT COUNT(*) FROM rental_incident_photos WHERE created_by_member_id IN ({in})',
        'SELECT COUNT(*) FROM rental_settlements WHERE validated_by_member_id IN ({in}) OR created_by_member_id IN ({in})',
    ];

    private const CLEAR_MEMBER_ACTIONS = [
        'UPDATE rental_blocks SET created_by_member_id = NULL WHERE created_by_member_id IN ({in})',
        'UPDATE rental_booking_comments SET author_member_id = NULL WHERE author_member_id IN ({in})',
        'UPDATE rental_booking_milestone_marks SET marked_by_member_id = NULL WHERE marked_by_member_id IN ({in})',
        'UPDATE rental_booking_modifications SET created_by_member_id = NULL WHERE created_by_member_id IN ({in})',
        'UPDATE rental_booking_modifications SET sent_by_member_id = NULL WHERE sent_by_member_id IN ({in})',
        'UPDATE rental_booking_modifications SET closed_by_member_id = NULL WHERE closed_by_member_id IN ({in})',
        'UPDATE rental_documents SET created_by_member_id = NULL WHERE created_by_member_id IN ({in})',
        'UPDATE rental_meter_readings SET recorded_by_member_id = NULL WHERE recorded_by_member_id IN ({in})',
        'UPDATE rental_inventory_validations SET validated_by_member_id = NULL WHERE validated_by_member_id IN ({in})',
        'UPDATE rental_incidents SET decided_by_member_id = NULL WHERE decided_by_member_id IN ({in})',
        'UPDATE rental_incidents SET created_by_member_id = NULL WHERE created_by_member_id IN ({in})',
        'UPDATE rental_incident_photos SET created_by_member_id = NULL WHERE created_by_member_id IN ({in})',
        'UPDATE rental_settlements SET validated_by_member_id = NULL WHERE validated_by_member_id IN ({in})',
        'UPDATE rental_settlements SET created_by_member_id = NULL WHERE created_by_member_id IN ({in})',
    ];

    private const COUNT_ACCOUNT_ACTIONS = [
        'SELECT COUNT(*) FROM rental_inventory_validations WHERE validated_by_account_id IN ({in})',
        'SELECT COUNT(*) FROM rental_conditions_versions WHERE created_by_user_account_id IN ({in})',
        // The kept bookings only (the condition of keptBookings()): the others are deleted.
        "SELECT COUNT(*) FROM rental_bookings b WHERE b.requested_by_account_id IN ({in})
            AND (b.status IN ('confirmed', 'closed') OR b.conditions_accepted_at IS NOT NULL
                OR b.rental_receivable_id IS NOT NULL OR b.security_deposit_status <> 'none')",
    ];

    private const CLEAR_ACCOUNT_ACTIONS = [
        'UPDATE rental_inventory_validations SET validated_by_account_id = NULL WHERE validated_by_account_id IN ({in})',
        'UPDATE rental_conditions_versions SET created_by_user_account_id = NULL WHERE created_by_user_account_id IN ({in})',
        // Only a kept booking is still there to carry it: the others are deleted.
        'UPDATE rental_bookings SET requested_by_account_id = NULL WHERE requested_by_account_id IN ({in})',
    ];

    private PrivacyRows $rows;

    public function __construct(\PDO $pdo, EncryptionService $encryption)
    {
        $this->rows = new PrivacyRows($pdo, $encryption);
    }

    /**
     * The bookings the person made: under one of their addresses, or from
     * their account.
     *
     * @param list<string> $renterIndexes under `rental_renter_email`
     * @param list<int> $accountIds
     * @return list<int>
     */
    public function bookingIdsOf(array $renterIndexes, array $accountIds): array
    {
        $ids = array_values(array_unique([
            ...$this->rows->ids('SELECT id FROM rental_bookings WHERE renter_email_blind_index IN ({in})', $renterIndexes),
            ...$this->rows->ids('SELECT id FROM rental_bookings WHERE requested_by_account_id IN ({in})', $accountIds),
        ]));
        sort($ids);

        return $ids;
    }

    /**
     * Of $bookingIds, those the unit keeps — with the date each one's stay ended
     * and the end of the scout year it fell in (null when no year covers it).
     *
     * @param list<int> $bookingIds
     * @return list<array{id: int, departure_date: string, year_end: ?string}>
     */
    public function keptBookings(array $bookingIds): array
    {
        return array_map(static fn(array $row): array => [
            'id' => (int) $row['id'],
            'departure_date' => (string) $row['departure_date'],
            'year_end' => $row['year_end'] !== null ? (string) $row['year_end'] : null,
        ], $this->rows->fetchAll(
            "SELECT b.id, b.departure_date,
                (SELECT MAX(y.end_date) FROM scout_years y
                 WHERE y.start_date <= b.departure_date AND y.end_date >= b.departure_date) AS year_end
             FROM rental_bookings b
             WHERE b.id IN ({in}) AND (b.status IN ('confirmed', 'closed') OR b.conditions_accepted_at IS NOT NULL
                OR b.rental_receivable_id IS NOT NULL OR b.security_deposit_status <> 'none')
             ORDER BY b.id",
            $bookingIds
        ));
    }

    /**
     * The references of $bookingIds — how inbound mail files a message under
     * a booking.
     *
     * @param list<int> $bookingIds
     * @return list<string>
     */
    public function referencesOf(array $bookingIds): array
    {
        return array_map(
            static fn(array $row): string => (string) $row['reference'],
            $this->rows->fetchAll('SELECT reference FROM rental_bookings WHERE id IN ({in}) ORDER BY id', $bookingIds)
        );
    }

    /**
     * @param list<int> $bookingIds
     * @return list<array<string, mixed>>
     */
    public function bookings(array $bookingIds): array
    {
        return array_map(fn(array $row): array => [
            'reference' => (string) $row['reference'],
            'asset' => (string) $row['asset_name'],
            'arrival_date' => (string) $row['arrival_date'],
            'departure_date' => (string) $row['departure_date'],
            'status' => (string) $row['status'],
            'name' => $this->rows->decrypt($row['renter_name_encrypted'], 'rental_bookings.renter_name'),
            'email' => $this->rows->decrypt($row['renter_email_encrypted'], 'rental_bookings.renter_email'),
            'phone' => $this->rows->decrypt($row['renter_phone_encrypted'], 'rental_bookings.renter_phone'),
            'organisation' => $this->rows->decrypt($row['renter_organisation_encrypted'], 'rental_bookings.renter_organisation'),
            'purpose' => $this->rows->decrypt($row['purpose_encrypted'], 'rental_bookings.purpose'),
            'comment' => $this->rows->decrypt($row['renter_comment_encrypted'], 'rental_bookings.renter_comment'),
            'billing_name' => $this->rows->decrypt($row['billing_name_encrypted'], 'rental_bookings.billing_name'),
            'billing_address' => $this->rows->decrypt($row['billing_address_encrypted'], 'rental_bookings.billing_address'),
            'billing_email' => $this->rows->decrypt($row['billing_email_encrypted'], 'rental_bookings.billing_email'),
            'on_site_name' => $this->rows->decrypt($row['on_site_contact_name_encrypted'], 'rental_bookings.on_site_contact_name'),
            'on_site_phone' => $this->rows->decrypt($row['on_site_contact_phone_encrypted'], 'rental_bookings.on_site_contact_phone'),
        ], $this->rows->fetchAll(
            'SELECT b.*, a.name AS asset_name FROM rental_bookings b JOIN rental_assets a ON a.id = b.asset_id
             WHERE b.id IN ({in}) ORDER BY b.arrival_date, b.id',
            $bookingIds
        ));
    }

    /**
     * Every file a booking owns: its documents (and their review copies),
     * the photos of its incidents and meter readings, and whatever else is
     * filed under one of its documents.
     *
     * @param list<int> $bookingIds
     * @return list<array{id: int, relative_path: string, encrypted: bool, mime_type: string}>
     */
    public function filesOf(array $bookingIds): array
    {
        $fileIds = array_values(array_unique([
            ...$this->rows->ids('SELECT file_id FROM rental_documents WHERE booking_id IN ({in})', $bookingIds),
            ...$this->rows->ids(
                'SELECT review_file_id FROM rental_documents WHERE booking_id IN ({in}) AND review_file_id IS NOT NULL',
                $bookingIds
            ),
            ...$this->rows->ids('SELECT file_id FROM rental_incident_photos WHERE booking_id IN ({in})', $bookingIds),
            ...$this->rows->ids(
                'SELECT file_id FROM rental_meter_readings WHERE booking_id IN ({in}) AND file_id IS NOT NULL',
                $bookingIds
            ),
            ...$this->rows->ids(
                "SELECT id FROM files WHERE owner_type = 'rental_document' AND owner_id IN ({in})",
                $bookingIds
            ),
        ]));
        sort($fileIds);

        return array_map(static fn(array $row): array => [
            'id' => (int) $row['id'],
            'relative_path' => (string) $row['relative_path'],
            'encrypted' => (bool) $row['encrypted'],
            'mime_type' => (string) $row['mime_type'],
        ], $this->rows->fetchAll(
            'SELECT id, relative_path, encrypted, mime_type FROM files WHERE id IN ({in}) ORDER BY id',
            $fileIds
        ));
    }

    /**
     * The files of $bookingIds the renter is given in a copy of their data:
     * the documents meant for them (`is_for_renter`: contracts, invoices,
     * inventories sent to them) and the signed copies they sent back —
     * what they already hold. The managers' own material stays out: review
     * copies, incident and meter photos, evidence, unsorted uploads, the
     * photo of a sheet signed on paper. Those are the unit's working
     * documents, some carry a manager's signature, and they are deleted
     * with the booking all the same ({@see filesOf()}).
     *
     * @param list<int> $bookingIds
     * @return list<array{id: int, relative_path: string, encrypted: bool, mime_type: string}>
     */
    public function renterFilesOf(array $bookingIds): array
    {
        return array_map(static fn(array $row): array => [
            'id' => (int) $row['id'],
            'relative_path' => (string) $row['relative_path'],
            'encrypted' => (bool) $row['encrypted'],
            'mime_type' => (string) $row['mime_type'],
        ], $this->rows->fetchAll(
            "SELECT DISTINCT f.id, f.relative_path, f.encrypted, f.mime_type
             FROM rental_documents d JOIN files f ON f.id = d.file_id
             WHERE d.booking_id IN ({in}) AND (d.is_for_renter = 1 OR d.document_type = 'signed_copy')
             ORDER BY f.id",
            $bookingIds
        ));
    }

    /**
     * Delete $bookingIds and everything keyed on them: their rows cascade,
     * their change history and reminder traces do not and go explicitly.
     * The files rows go last — nothing in this module points at `files`
     * through a key.
     *
     * @param list<int> $bookingIds
     * @param list<int> $fileIds
     */
    public function deleteBookings(array $bookingIds, array $fileIds): int
    {
        $this->rows->execute(
            "DELETE FROM entity_changes WHERE entity_type = 'rental_booking' AND entity_id IN ({in})",
            $bookingIds
        );
        $this->rows->execute(
            "DELETE FROM rental_reminders_sent WHERE subject_type = 'booking' AND subject_id IN ({in})",
            $bookingIds
        );
        $this->rows->execute('DELETE FROM rental_documents WHERE booking_id IN ({in})', $bookingIds);
        $deleted = $this->rows->execute('DELETE FROM rental_bookings WHERE id IN ({in})', $bookingIds);
        $this->rows->execute('DELETE FROM files WHERE id IN ({in})', $fileIds);

        return $deleted;
    }

    /**
     * The person's addresses learned for somebody else's booking — the rows
     * only, never that booking.
     *
     * @param list<string> $renterIndexes
     * @param list<int> $ownBookingIds
     * @return list<array{id: int, reference: string}>
     */
    public function learnedAddressesOf(array $renterIndexes, array $ownBookingIds): array
    {
        $own = array_fill_keys($ownBookingIds, true);
        $found = [];
        foreach ($this->rows->fetchAll(
            'SELECT e.id, e.booking_id, b.reference FROM rental_booking_emails e
             JOIN rental_bookings b ON b.id = e.booking_id
             WHERE e.email_blind_index IN ({in}) ORDER BY e.id',
            $renterIndexes
        ) as $row) {
            if (!isset($own[(int) $row['booking_id']])) {
                $found[] = ['id' => (int) $row['id'], 'reference' => (string) $row['reference']];
            }
        }

        return $found;
    }

    /** @param list<int> $ids */
    public function deleteLearnedAddresses(array $ids): int
    {
        return $this->rows->execute('DELETE FROM rental_booking_emails WHERE id IN ({in})', $ids);
    }

    /**
     * @param list<int> $memberIds
     * @return list<array{asset: string, active: bool, renter_contact: bool}>
     */
    public function managedAssetsOf(array $memberIds): array
    {
        return array_map(static fn(array $row): array => [
            'asset' => (string) $row['name'],
            'active' => (bool) $row['is_active'],
            'renter_contact' => (bool) $row['is_renter_contact'],
        ], $this->rows->fetchAll(
            'SELECT a.name, m.is_active, m.is_renter_contact FROM rental_asset_managers m
             JOIN rental_assets a ON a.id = m.asset_id WHERE m.member_id IN ({in}) ORDER BY a.name, m.id',
            $memberIds
        ));
    }

    /** @param list<int> $memberIds */
    public function countManagersOf(array $memberIds): int
    {
        return $this->rows->count('SELECT COUNT(*) FROM rental_asset_managers WHERE member_id IN ({in})', $memberIds);
    }

    /** @param list<int> $memberIds */
    public function deleteManagersOf(array $memberIds): int
    {
        return $this->rows->execute('DELETE FROM rental_asset_managers WHERE member_id IN ({in})', $memberIds);
    }

    /** @param list<int> $accountIds */
    public function countMailReadsOf(array $accountIds): int
    {
        return $this->rows->count('SELECT COUNT(*) FROM rental_booking_mail_reads WHERE user_account_id IN ({in})', $accountIds);
    }

    /** @param list<int> $accountIds */
    public function deleteMailReadsOf(array $accountIds): int
    {
        return $this->rows->execute('DELETE FROM rental_booking_mail_reads WHERE user_account_id IN ({in})', $accountIds);
    }

    /**
     * @param list<int> $memberIds
     * @param list<int> $accountIds
     */
    public function countActionsOf(array $memberIds, array $accountIds): int
    {
        $count = 0;
        foreach (self::COUNT_MEMBER_ACTIONS as $sql) {
            $count += $this->rows->count($sql, $memberIds);
        }
        foreach (self::COUNT_ACCOUNT_ACTIONS as $sql) {
            $count += $this->rows->count($sql, $accountIds);
        }

        return $count;
    }

    /**
     * @param list<int> $memberIds
     * @param list<int> $accountIds
     */
    public function clearActionsOf(array $memberIds, array $accountIds): int
    {
        // Counted first: a modification row sent and closed by the same
        // person is one row, as the preview counted it, however many of
        // its columns are cleared.
        $count = $this->countActionsOf($memberIds, $accountIds);
        foreach (self::CLEAR_MEMBER_ACTIONS as $sql) {
            $this->rows->execute($sql, $memberIds);
        }
        foreach (self::CLEAR_ACCOUNT_ACTIONS as $sql) {
            $this->rows->execute($sql, $accountIds);
        }

        return $count;
    }
}
