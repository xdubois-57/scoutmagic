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
        'SELECT COUNT(*) FROM rental_settlements'
            . ' WHERE validated_by_member_id IN ({in}) OR created_by_member_id IN ({in})',
        'SELECT COUNT(*) FROM rental_booking_sent_emails WHERE author_member_id IN ({in})',
        'SELECT COUNT(*) FROM rental_template_versions WHERE replaced_by_member_id IN ({in})',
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
        // « Écrire au locataire » (#1966): the message stays the booking's, without its author.
        'UPDATE rental_booking_sent_emails SET author_member_id = NULL WHERE author_member_id IN ({in})',
        'UPDATE rental_template_versions SET replaced_by_member_id = NULL WHERE replaced_by_member_id IN ({in})',
    ];

    private const COUNT_ACCOUNT_ACTIONS = [
        // The account twins of the member columns above (issue #1418): a
        // superadmin acts as their account, never as a member.
        'SELECT COUNT(*) FROM rental_blocks WHERE created_by_account_id IN ({in})',
        'SELECT COUNT(*) FROM rental_template_versions WHERE replaced_by_account_id IN ({in})',
        'SELECT COUNT(*) FROM rental_booking_comments WHERE author_account_id IN ({in})',
        'SELECT COUNT(*) FROM rental_booking_milestone_marks WHERE marked_by_account_id IN ({in})',
        'SELECT COUNT(*) FROM rental_booking_modifications WHERE created_by_account_id IN ({in})
            OR sent_by_account_id IN ({in}) OR closed_by_account_id IN ({in})',
        'SELECT COUNT(*) FROM rental_documents WHERE created_by_account_id IN ({in})',
        'SELECT COUNT(*) FROM rental_meter_readings WHERE recorded_by_account_id IN ({in})',
        'SELECT COUNT(*) FROM rental_incidents'
            . ' WHERE decided_by_account_id IN ({in}) OR created_by_account_id IN ({in})',
        'SELECT COUNT(*) FROM rental_incident_photos WHERE created_by_account_id IN ({in})',
        'SELECT COUNT(*) FROM rental_settlements'
            . ' WHERE validated_by_account_id IN ({in}) OR created_by_account_id IN ({in})',
        'SELECT COUNT(*) FROM rental_inventory_validations WHERE validated_by_account_id IN ({in})',
        'SELECT COUNT(*) FROM rental_conditions_versions WHERE created_by_user_account_id IN ({in})',
        'SELECT COUNT(*) FROM rental_booking_sent_emails WHERE author_account_id IN ({in})',
        // The kept bookings only (the condition of keptBookings()): the others are deleted.
        "SELECT COUNT(*) FROM rental_bookings b WHERE b.requested_by_account_id IN ({in})
            AND (b.status IN ('confirmed', 'closed') OR b.conditions_accepted_at IS NOT NULL
                OR b.rental_receivable_id IS NOT NULL OR b.security_deposit_status <> 'none')",
    ];

    private const CLEAR_ACCOUNT_ACTIONS = [
        'UPDATE rental_blocks SET created_by_account_id = NULL WHERE created_by_account_id IN ({in})',
        'UPDATE rental_template_versions SET replaced_by_account_id = NULL WHERE replaced_by_account_id IN ({in})',
        'UPDATE rental_booking_comments SET author_account_id = NULL WHERE author_account_id IN ({in})',
        'UPDATE rental_booking_milestone_marks SET marked_by_account_id = NULL WHERE marked_by_account_id IN ({in})',
        'UPDATE rental_booking_modifications SET created_by_account_id = NULL'
            . ' WHERE created_by_account_id IN ({in})',
        'UPDATE rental_booking_modifications SET sent_by_account_id = NULL WHERE sent_by_account_id IN ({in})',
        'UPDATE rental_booking_modifications SET closed_by_account_id = NULL WHERE closed_by_account_id IN ({in})',
        'UPDATE rental_documents SET created_by_account_id = NULL WHERE created_by_account_id IN ({in})',
        'UPDATE rental_meter_readings SET recorded_by_account_id = NULL WHERE recorded_by_account_id IN ({in})',
        'UPDATE rental_incidents SET decided_by_account_id = NULL WHERE decided_by_account_id IN ({in})',
        'UPDATE rental_incidents SET created_by_account_id = NULL WHERE created_by_account_id IN ({in})',
        'UPDATE rental_incident_photos SET created_by_account_id = NULL WHERE created_by_account_id IN ({in})',
        'UPDATE rental_settlements SET validated_by_account_id = NULL WHERE validated_by_account_id IN ({in})',
        'UPDATE rental_settlements SET created_by_account_id = NULL WHERE created_by_account_id IN ({in})',
        'UPDATE rental_inventory_validations SET validated_by_account_id = NULL'
            . ' WHERE validated_by_account_id IN ({in})',
        'UPDATE rental_conditions_versions SET created_by_user_account_id = NULL'
            . ' WHERE created_by_user_account_id IN ({in})',
        'UPDATE rental_booking_sent_emails SET author_account_id = NULL WHERE author_account_id IN ({in})',
        // Only a kept booking is still there to carry it: the others are deleted.
        'UPDATE rental_bookings SET requested_by_account_id = NULL WHERE requested_by_account_id IN ({in})',
    ];

    /**
     * A file still filed under a deleted booking but named by another
     * booking's row goes to that booking ({@see deleteBookings()}). Run in
     * order, after the deletion: once handed over, a file no longer
     * matches the next statement.
     */
    private const HAND_OVER_FILES = [
        "UPDATE files f SET f.owner_id = (SELECT MIN(d.booking_id) FROM rental_documents d
                                         WHERE d.file_id = f.id OR d.review_file_id = f.id)
         WHERE f.owner_type = 'rental_document' AND f.owner_id IN ({in})
           AND EXISTS (SELECT 1 FROM rental_documents d WHERE d.file_id = f.id OR d.review_file_id = f.id)",
        "UPDATE files f SET f.owner_id = (SELECT MIN(p.booking_id) FROM rental_incident_photos p WHERE p.file_id = f.id)
         WHERE f.owner_type = 'rental_document' AND f.owner_id IN ({in})
           AND EXISTS (SELECT 1 FROM rental_incident_photos p WHERE p.file_id = f.id)",
        "UPDATE files f SET f.owner_id = (SELECT MIN(r.booking_id) FROM rental_meter_readings r WHERE r.file_id = f.id)
         WHERE f.owner_type = 'rental_document' AND f.owner_id IN ({in})
           AND EXISTS (SELECT 1 FROM rental_meter_readings r WHERE r.file_id = f.id)",
    ];

    private PrivacyRows $rows;

    public function __construct(private readonly \PDO $pdo, EncryptionService $encryption)
    {
        $this->rows = new PrivacyRows($pdo, $encryption);
    }

    /**
     * The versions of the site's privacy policy the bookings cite — each
     * the version its renter took note of (chantier RGPD, IT-06).
     *
     * @return list<string>
     */
    public function citedPolicyVersions(): array
    {
        $statement = $this->pdo->query(
            'SELECT DISTINCT privacy_version FROM rental_bookings WHERE privacy_version IS NOT NULL'
        );

        return $statement === false
            ? []
            : array_values(array_map('strval', $statement->fetchAll(\PDO::FETCH_COLUMN)));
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
            ...$this->rows->ids(
                'SELECT id FROM rental_bookings WHERE renter_email_blind_index IN ({in})',
                $renterIndexes
            ),
            ...$this->rows->ids('SELECT id FROM rental_bookings WHERE requested_by_account_id IN ({in})', $accountIds),
        ]));
        sort($ids);

        return $ids;
    }

    /**
     * Of $bookingIds, those the unit keeps — with each one's last fact and
     * the end of the scout year it fell in (null when no year covers it).
     *
     * The last fact is what the retention purge reads (#1533): the most
     * recent of the departure, the request's receipt, its passage to a
     * final state, the last entry of its history and the last payment this
     * module kept (#1828). The payments Finance still holds are not read
     * here: the caller adds the latest through the receivable this
     * returns, and asks yearEndOf() again when it is the later date.
     *
     * @param list<int> $bookingIds
     * @return list<array{id: int, last_fact: string, year_end: ?string, receivable_id: ?int}>
     */
    public function keptBookings(array $bookingIds): array
    {
        $rows = $this->rows->fetchAll(
            "SELECT b.id, b.departure_date, b.received_at, b.final_at, b.last_payment_on, b.rental_receivable_id,
                (SELECT MAX(c.created_at) FROM entity_changes c
                 WHERE c.entity_type = 'rental_booking' AND c.entity_id = b.id) AS last_history
             FROM rental_bookings b
             WHERE b.id IN ({in}) AND (b.status IN ('confirmed', 'closed') OR b.conditions_accepted_at IS NOT NULL
                OR b.rental_receivable_id IS NOT NULL OR b.security_deposit_status <> 'none')
             ORDER BY b.id",
            $bookingIds
        );
        $kept = [];
        foreach ($rows as $row) {
            $lastFact = max(array_map(
                static fn(mixed $date): string => substr((string) $date, 0, 10),
                array_filter(
                    [
                        $row['departure_date'], $row['received_at'], $row['final_at'],
                        $row['last_payment_on'], $row['last_history'],
                    ],
                    static fn(mixed $date): bool => $date !== null && $date !== ''
                )
            ));
            $kept[] = [
                'id' => (int) $row['id'],
                'last_fact' => $lastFact,
                'year_end' => $this->yearEndOf($lastFact),
                'receivable_id' => $row['rental_receivable_id'] !== null ? (int) $row['rental_receivable_id'] : null,
            ];
        }

        return $kept;
    }

    /** The end of the scout year $date (`Y-m-d`) falls in; null when no year covers it. */
    public function yearEndOf(string $date): ?string
    {
        $stmt = $this->pdo->prepare('SELECT MAX(end_date) FROM scout_years WHERE start_date <= ? AND end_date >= ?');
        $stmt->execute([$date, $date]);
        $end = $stmt->fetchColumn();

        return $end !== false && $end !== null ? (string) $end : null;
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
            'organisation' => $this->rows->decrypt(
                $row['renter_organisation_encrypted'],
                'rental_bookings.renter_organisation'
            ),
            'purpose' => $this->rows->decrypt($row['purpose_encrypted'], 'rental_bookings.purpose'),
            'comment' => $this->rows->decrypt($row['renter_comment_encrypted'], 'rental_bookings.renter_comment'),
            'billing_name' => $this->rows->decrypt($row['billing_name_encrypted'], 'rental_bookings.billing_name'),
            'billing_address' => $this->rows->decrypt(
                $row['billing_address_encrypted'],
                'rental_bookings.billing_address'
            ),
            'billing_email' => $this->rows->decrypt($row['billing_email_encrypted'], 'rental_bookings.billing_email'),
            'on_site_name' => $this->rows->decrypt(
                $row['on_site_contact_name_encrypted'],
                'rental_bookings.on_site_contact_name'
            ),
            'on_site_phone' => $this->rows->decrypt(
                $row['on_site_contact_phone_encrypted'],
                'rental_bookings.on_site_contact_phone'
            ),
        ], $this->rows->fetchAll(
            'SELECT b.*, a.name AS asset_name FROM rental_bookings b JOIN rental_assets a ON a.id = b.asset_id
             WHERE b.id IN ({in}) ORDER BY b.arrival_date, b.id',
            $bookingIds
        ));
    }

    /**
     * What the renter wrote on their tracking page (#1966), oldest first.
     *
     * @param list<int> $bookingIds
     * @return list<array{reference: string, created_at: string, body: ?string}>
     */
    public function renterMessages(array $bookingIds): array
    {
        return array_map(fn(array $row): array => [
            'reference' => (string) $row['reference'],
            'created_at' => (string) $row['created_at'],
            'body' => $this->rows->decrypt($row['body_encrypted'], RentalRenterMessageRepository::CTX_BODY),
        ], $this->rows->fetchAll(
            'SELECT b.reference, m.created_at, m.body_encrypted FROM rental_booking_renter_messages m
             JOIN rental_bookings b ON b.id = m.booking_id
             WHERE m.booking_id IN ({in}) ORDER BY m.created_at, m.id',
            $bookingIds
        ));
    }

    /**
     * The files an erasure of $bookingIds releases: their documents (and
     * their review copies), the photos of their incidents and meter
     * readings, and whatever else is filed under one of them — those of
     * them nothing else points at once these bookings are gone.
     *
     * Two kinds of file stay, as the module's own deletion leaves them
     * (`RentalDocumentService::delete()`, `Core\File\AttachedFileRemover`):
     *
     * - a file another booking still names — the same file filed on two
     *   bookings, one of them kept. {@see deleteBookings()} hands it over
     *   to that booking, so its managers can still open it;
     * - a file the mail owns (`owner_type = 'inbound_message'`, written
     *   literally like the rest of the statement): a document that came by
     *   e-mail points at the message's own file, not at a copy (§8.59). It
     *   is the mail's to delete, with the message, by its own provider —
     *   in either order: before this one, it takes the file while the
     *   document row still names it, a row this erasure deletes anyway;
     *   after, it finds the file held by no document. Never by neither:
     *   the message filed under a deleted booking is deleted with it, and
     *   one that stays still serves the file.
     *
     * The preview and the erasure both read this, before any write: what
     * the preview lists is what the erasure deletes.
     *
     * @param list<int> $bookingIds
     * @return list<array{id: int, relative_path: string, encrypted: bool, mime_type: string}>
     */
    public function filesOf(array $bookingIds): array
    {
        return array_map(static fn(array $row): array => [
            'id' => (int) $row['id'],
            'relative_path' => (string) $row['relative_path'],
            'encrypted' => (bool) $row['encrypted'],
            'mime_type' => (string) $row['mime_type'],
        ], $this->rows->fetchAll(
            "SELECT f.id, f.relative_path, f.encrypted, f.mime_type FROM files f
             WHERE (f.id IN (SELECT d.file_id FROM rental_documents d WHERE d.booking_id IN ({in}))
                    OR f.id IN (SELECT d.review_file_id FROM rental_documents d WHERE d.booking_id IN ({in}))
                    OR f.id IN (SELECT p.file_id FROM rental_incident_photos p WHERE p.booking_id IN ({in}))
                    OR f.id IN (SELECT r.file_id FROM rental_meter_readings r WHERE r.booking_id IN ({in}))
                    OR (f.owner_type = 'rental_document' AND f.owner_id IN ({in})))
               AND (f.owner_type IS NULL OR f.owner_type <> 'inbound_message')
               AND NOT EXISTS (SELECT 1 FROM rental_documents o
                               WHERE (o.file_id = f.id OR o.review_file_id = f.id) AND o.booking_id NOT IN ({in}))
               AND NOT EXISTS (SELECT 1 FROM rental_incident_photos o
                               WHERE o.file_id = f.id AND o.booking_id NOT IN ({in}))
               AND NOT EXISTS (SELECT 1 FROM rental_meter_readings o
                               WHERE o.file_id = f.id AND o.booking_id NOT IN ({in}))
             ORDER BY f.id",
            $bookingIds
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
     * The files rows of $releasedFileIds ({@see filesOf()}, read before)
     * go last — nothing in this module points at `files` through a key.
     * A file of theirs another booking still names stays, and is handed
     * over to that booking: `RentalDocumentOwnershipChecker` resolves a
     * file through its owner booking, and refuses one whose booking is
     * gone.
     *
     * @param list<int> $bookingIds
     * @param list<int> $releasedFileIds
     */
    public function deleteBookings(array $bookingIds, array $releasedFileIds): int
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
        $this->rows->execute('DELETE FROM files WHERE id IN ({in})', $releasedFileIds);
        // What is left under a deleted booking is held by another one.
        foreach (self::HAND_OVER_FILES as $sql) {
            $this->rows->execute($sql, $bookingIds);
        }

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

    /**
     * The bookings of somebody else that keep the fingerprint of one of
     * $renterIndexes, an address a manager replaced on them (issue #2076):
     * what an erasure keeps, so that address files nothing there again.
     *
     * @param list<string> $renterIndexes
     * @param list<int> $ownBookingIds the subject's own, which go with their bookings
     */
    public function countRetiredAddressesOf(array $renterIndexes, array $ownBookingIds): int
    {
        $own = array_fill_keys($ownBookingIds, true);
        $bookings = [];
        foreach ($this->rows->fetchAll(
            'SELECT booking_id FROM rental_booking_retired_emails WHERE email_blind_index IN ({in})',
            $renterIndexes
        ) as $row) {
            if (!isset($own[(int) $row['booking_id']])) {
                $bookings[(int) $row['booking_id']] = true;
            }
        }

        return count($bookings);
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
