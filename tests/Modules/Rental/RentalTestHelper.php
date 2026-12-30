<?php

declare(strict_types=1);

namespace Tests\Modules\Rental;

use Core\Audit\AuditRepository;
use Core\Audit\AuditService;
use Core\Config\SettingService;
use Core\Config\UnitAddresses;
use Core\Module\ModuleManifest;
use Core\Security\EncryptionService;
use Modules\Rental\Audit\BookingAudit;
use Modules\Rental\Support;

/**
 * SQLite mirrors of modules/rental/schema.sql, for the in-memory test
 * database — same approach as Tests\Modules\Registration\
 * RegistrationTestHelper. The column set must stay in step with the real
 * schema by hand: a column added there and forgotten here shows up as a
 * repository test failing on "no such column", which is the intended
 * failure mode.
 */
class RentalTestHelper
{
    public static function createTables(\PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE rental_assets (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            asset_type TEXT NOT NULL,
            name TEXT NOT NULL,
            slug TEXT NOT NULL UNIQUE,
            capacity INTEGER,
            quantity INTEGER NOT NULL DEFAULT 1,
            arrival_time TEXT,
            departure_time TEXT,
            emergency_phone_encrypted BLOB,
            is_archived INTEGER NOT NULL DEFAULT 0,
            is_public INTEGER NOT NULL DEFAULT 0,
            has_photo_album INTEGER NOT NULL DEFAULT 0,
            min_nights INTEGER NOT NULL DEFAULT 0,
            max_nights INTEGER NOT NULL DEFAULT 0,
            min_notice_days INTEGER NOT NULL DEFAULT 0,
            max_horizon_days INTEGER NOT NULL DEFAULT 0,
            allowed_arrival_weekdays TEXT NOT NULL DEFAULT "",
            max_persons INTEGER,
            buffer_nights INTEGER NOT NULL DEFAULT 0,
            payments_enabled INTEGER NOT NULL DEFAULT 0,
            finance_account_id INTEGER,
            finance_category_id INTEGER,
            deposit_mode TEXT NOT NULL DEFAULT "none",
            deposit_amount_cents INTEGER,
            deposit_percentage INTEGER,
            deposit_due_days INTEGER,
            balance_due_days INTEGER,
            vat_exemption_note TEXT,
            landlord_name TEXT,
            landlord_address TEXT,
            landlord_enterprise_number TEXT,
            address TEXT,
            free_withdrawal_days INTEGER NOT NULL DEFAULT 90,
            calendar_publication_enabled INTEGER NOT NULL DEFAULT 0,
            calendar_publish_from TEXT NOT NULL DEFAULT "confirmation",
            security_deposit_mode TEXT NOT NULL DEFAULT "none",
            security_deposit_amount_cents INTEGER,
            billing_unit TEXT NOT NULL DEFAULT "flat_stay",
            default_unit_price_cents INTEGER,
            minimum_amount_cents INTEGER,
            minimum_persons INTEGER,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )');

        $pdo->exec('CREATE TABLE rental_template_versions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            asset_id INTEGER NOT NULL,
            document_type TEXT NOT NULL,
            body_html TEXT NOT NULL,
            replaced_at TEXT NOT NULL,
            replaced_by_member_id INTEGER NULL,
            replaced_by_account_id INTEGER NULL,
            UNIQUE (asset_id, document_type),
            FOREIGN KEY (asset_id) REFERENCES rental_assets(id) ON DELETE CASCADE
        )');

        $pdo->exec('CREATE TABLE rental_price_periods (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            asset_id INTEGER NOT NULL,
            label TEXT NOT NULL,
            start_date TEXT NOT NULL,
            end_date TEXT NOT NULL,
            recurs_yearly INTEGER NOT NULL DEFAULT 0,
            sort_order INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (asset_id) REFERENCES rental_assets(id) ON DELETE CASCADE
        )');

        $pdo->exec('CREATE TABLE rental_renter_categories (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            asset_id INTEGER NOT NULL,
            label TEXT NOT NULL,
            is_default INTEGER NOT NULL DEFAULT 0,
            sort_order INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (asset_id) REFERENCES rental_assets(id) ON DELETE CASCADE
        )');

        $pdo->exec('CREATE TABLE rental_price_grid (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            asset_id INTEGER NOT NULL,
            period_id INTEGER,
            category_id INTEGER,
            unit_price_cents INTEGER NOT NULL,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (asset_id) REFERENCES rental_assets(id) ON DELETE CASCADE,
            FOREIGN KEY (period_id) REFERENCES rental_price_periods(id) ON DELETE CASCADE,
            FOREIGN KEY (category_id) REFERENCES rental_renter_categories(id) ON DELETE CASCADE
        )');

        $pdo->exec('CREATE TABLE rental_fees (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            asset_id INTEGER NOT NULL,
            label TEXT NOT NULL,
            nature TEXT NOT NULL,
            amount_cents INTEGER NOT NULL,
            meter_unit TEXT,
            sort_order INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (asset_id) REFERENCES rental_assets(id) ON DELETE CASCADE
        )');

        $pdo->exec('CREATE TABLE rental_asset_calendars (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            asset_id INTEGER NOT NULL,
            calendar_id INTEGER NOT NULL,
            created_at TEXT NOT NULL,
            UNIQUE (asset_id, calendar_id)
        )');

        $pdo->exec('CREATE TABLE rental_asset_managers (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            asset_id INTEGER NOT NULL,
            member_id INTEGER NOT NULL,
            is_renter_contact INTEGER NOT NULL DEFAULT 0,
            is_active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE (asset_id, member_id),
            FOREIGN KEY (asset_id) REFERENCES rental_assets(id) ON DELETE CASCADE
        )');

        $pdo->exec('CREATE TABLE rental_bookings (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            asset_id INTEGER NOT NULL,
            reference TEXT NOT NULL UNIQUE,
            arrival_date TEXT NOT NULL,
            departure_date TEXT NOT NULL,
            units INTEGER NOT NULL DEFAULT 1,
            estimated_persons INTEGER,
            renter_category_id INTEGER,
            renter_name_encrypted BLOB NOT NULL,
            renter_email_encrypted BLOB NOT NULL,
            renter_email_blind_index TEXT NOT NULL,
            renter_phone_encrypted BLOB,
            renter_organisation_encrypted BLOB,
            purpose_encrypted BLOB,
            renter_comment_encrypted BLOB,
            status TEXT NOT NULL DEFAULT "received",
            received_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            final_at TEXT,
            last_payment_on TEXT,
            hold_until TEXT,
            hold_origin TEXT,
            hold_lapsed_at TEXT,
            requested_by_account_id INTEGER,
            renter_email_base_blind_index TEXT,
            request_source_blind_index TEXT,
            estimated_price_snapshot TEXT,
            estimated_total_cents INTEGER,
            agreed_price_snapshot TEXT,
            agreed_total_cents INTEGER,
            rental_receivable_id INTEGER,
            rental_communication TEXT,
            deposit_amount_cents INTEGER,
            deposit_due_date TEXT,
            security_deposit_amount_cents INTEGER,
            security_deposit_status TEXT NOT NULL DEFAULT "none",
            security_deposit_returned_cents INTEGER,
            security_deposit_withheld_cents INTEGER,
            security_deposit_returned_at TEXT,
            security_deposit_note_encrypted BLOB,
            receivable_pending_cents INTEGER,
            receivable_pending_since TEXT,
            settlement_last_version INTEGER NOT NULL DEFAULT 0,
            inventory_snapshotted INTEGER NOT NULL DEFAULT 0,
            billing_name_encrypted BLOB,
            billing_address_encrypted BLOB,
            billing_country_encrypted BLOB,
            billing_vat_number_encrypted BLOB,
            billing_enterprise_number_encrypted BLOB,
            billing_email_encrypted BLOB,
            billing_reference_encrypted BLOB,
            on_site_contact_name_encrypted BLOB,
            on_site_contact_phone_encrypted BLOB,
            conditions_version TEXT,
            conditions_hash TEXT,
            conditions_accepted_at TEXT,
            privacy_version TEXT,
            privacy_hash TEXT,
            privacy_acknowledged_at TEXT,
            tracking_token_encrypted BLOB NOT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (asset_id) REFERENCES rental_assets(id) ON DELETE CASCADE
        )');
        $pdo->exec('CREATE TABLE rental_blocks (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            asset_id INTEGER NOT NULL,
            start_date TEXT NOT NULL,
            end_date TEXT NOT NULL,
            reason TEXT,
            created_by_member_id INTEGER,
            created_by_account_id INTEGER,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (asset_id) REFERENCES rental_assets(id) ON DELETE CASCADE
        )');

        $pdo->exec('CREATE TABLE rental_booking_comments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            booking_id INTEGER NOT NULL,
            author_member_id INTEGER,
            author_account_id INTEGER,
            body_encrypted BLOB NOT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (booking_id) REFERENCES rental_bookings(id) ON DELETE CASCADE
        )');

        $pdo->exec('CREATE TABLE rental_booking_milestone_marks (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            booking_id INTEGER NOT NULL,
            milestone_key TEXT NOT NULL,
            marked_by_member_id INTEGER,
            marked_by_account_id INTEGER,
            marked_at TEXT NOT NULL,
            amount_cents INTEGER,
            UNIQUE (booking_id, milestone_key),
            FOREIGN KEY (booking_id) REFERENCES rental_bookings(id) ON DELETE CASCADE
        )');

        // No rental_booking_events: a booking's history lives in core's
        // `entity_changes` (§8.66). Tests\DatabaseTestHelper creates it and
        // runs first where both are used, so this is IF NOT EXISTS — it is
        // here for the handful of rental tests that build a bare in-memory
        // PDO and only call this helper.
        $pdo->exec('CREATE TABLE IF NOT EXISTS entity_changes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            entity_type TEXT NOT NULL,
            entity_id INTEGER NOT NULL,
            field_key TEXT NOT NULL,
            from_value BLOB,
            to_value BLOB,
            summary BLOB,
            source TEXT NOT NULL,
            source_reference TEXT,
            actor_user_account_id INTEGER,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )');

        // AuditRepository LEFT JOINs user_accounts to put a name on an
        // entry. Same IF NOT EXISTS reasoning as above, and only the three
        // columns that join reads.
        $pdo->exec('CREATE TABLE IF NOT EXISTS user_accounts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            email_encrypted BLOB,
            email_blind_index TEXT,
            first_name_encrypted BLOB,
            last_name_encrypted BLOB
        )');

        $pdo->exec('CREATE TABLE rental_documents (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            booking_id INTEGER NOT NULL,
            file_id INTEGER NOT NULL,
            document_type TEXT NOT NULL,
            version INTEGER NOT NULL DEFAULT 1,
            is_for_renter INTEGER NOT NULL DEFAULT 0,
            generated_snapshot TEXT,
            sent_at TEXT,
            created_by_member_id INTEGER,
            created_by_account_id INTEGER,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            source TEXT NOT NULL DEFAULT \'manual\',
            refused_at TEXT,
            refusal_reason TEXT,
            review_file_id INTEGER,
            review_flattened INTEGER,
            review_source TEXT,
            review_gs_timed_out INTEGER NOT NULL DEFAULT 0,
            fingerprint TEXT,
            superseded_at TEXT,
            contract_document_id INTEGER,
            modification_id INTEGER,
            settlement_id INTEGER,
            billed_kept_cents INTEGER,
            supplements_document_id INTEGER,
            FOREIGN KEY (booking_id) REFERENCES rental_bookings(id) ON DELETE CASCADE
        )');

        $pdo->exec('CREATE TABLE rental_booking_document_texts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            booking_id INTEGER NOT NULL,
            document_type TEXT NOT NULL,
            body_html TEXT NOT NULL,
            last_version INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE (booking_id, document_type),
            FOREIGN KEY (booking_id) REFERENCES rental_bookings(id) ON DELETE CASCADE
        )');

        $pdo->exec('CREATE TABLE rental_meters (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            asset_id INTEGER NOT NULL,
            label TEXT NOT NULL,
            meter_kind TEXT NOT NULL DEFAULT "other",
            unit TEXT NOT NULL DEFAULT "",
            fee_id INTEGER,
            sort_order INTEGER NOT NULL DEFAULT 0,
            is_active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (asset_id) REFERENCES rental_assets(id) ON DELETE CASCADE
        )');

        $pdo->exec('CREATE TABLE rental_meter_readings (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            booking_id INTEGER NOT NULL,
            meter_id INTEGER NOT NULL,
            phase TEXT NOT NULL,
            value_milli INTEGER NOT NULL,
            read_at TEXT NOT NULL,
            file_id INTEGER,
            comment TEXT,
            recorded_by_member_id INTEGER,
            recorded_by_account_id INTEGER,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE (booking_id, meter_id, phase),
            FOREIGN KEY (booking_id) REFERENCES rental_bookings(id) ON DELETE CASCADE
        )');

        $pdo->exec('CREATE TABLE rental_inventory_items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            asset_id INTEGER NOT NULL,
            label TEXT NOT NULL,
            kind TEXT NOT NULL DEFAULT "quantity",
            expected_count INTEGER DEFAULT 1,
            sort_order INTEGER NOT NULL DEFAULT 0,
            is_active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (asset_id) REFERENCES rental_assets(id) ON DELETE CASCADE
        )');

        $pdo->exec('CREATE TABLE rental_booking_inventory (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            booking_id INTEGER NOT NULL,
            label TEXT NOT NULL,
            kind TEXT NOT NULL DEFAULT "quantity",
            expected_count INTEGER,
            sort_order INTEGER NOT NULL DEFAULT 0,
            arrival_value TEXT,
            departure_value TEXT,
            arrival_note TEXT,
            departure_note TEXT,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (booking_id) REFERENCES rental_bookings(id) ON DELETE CASCADE
        )');

        $pdo->exec('CREATE TABLE rental_inventory_validations (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            booking_id INTEGER NOT NULL,
            phase TEXT NOT NULL,
            validated_at TEXT NOT NULL,
            validated_by_member_id INTEGER,
            validated_by_account_id INTEGER,
            renter_signing TEXT NOT NULL,
            document_id INTEGER,
            document_sha256 TEXT,
            paper_sheet_document_id INTEGER,
            scope TEXT NOT NULL DEFAULT \'full\',
            remark_encrypted BLOB,
            UNIQUE (booking_id, phase),
            FOREIGN KEY (booking_id) REFERENCES rental_bookings(id) ON DELETE CASCADE
        )');

        $pdo->exec('CREATE TABLE rental_incidents (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            booking_id INTEGER NOT NULL,
            description_encrypted BLOB NOT NULL,
            proposed_amount_cents INTEGER,
            decision TEXT NOT NULL DEFAULT "pending",
            decided_amount_cents INTEGER,
            decided_at TEXT,
            decided_by_member_id INTEGER,
            decided_by_account_id INTEGER,
            awaiting_encrypted BLOB,
            reference_encrypted BLOB,
            waive_reason_encrypted BLOB,
            created_by_member_id INTEGER,
            created_by_account_id INTEGER,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (booking_id) REFERENCES rental_bookings(id) ON DELETE CASCADE
        )');

        $pdo->exec('CREATE TABLE rental_incident_photos (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            incident_id INTEGER NOT NULL,
            booking_id INTEGER NOT NULL,
            file_id INTEGER NOT NULL,
            position INTEGER NOT NULL,
            created_by_member_id INTEGER,
            created_by_account_id INTEGER,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE (incident_id, position),
            FOREIGN KEY (incident_id) REFERENCES rental_incidents(id) ON DELETE CASCADE,
            FOREIGN KEY (booking_id) REFERENCES rental_bookings(id) ON DELETE CASCADE
        )');

        $pdo->exec('CREATE TABLE rental_settlements (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            booking_id INTEGER NOT NULL,
            version INTEGER NOT NULL DEFAULT 1,
            final_persons INTEGER,
            lines_snapshot TEXT,
            total_cents INTEGER NOT NULL DEFAULT 0,
            already_paid_cents INTEGER NOT NULL DEFAULT 0,
            balance_cents INTEGER NOT NULL DEFAULT 0,
            security_deposit_withheld_cents INTEGER,
            security_deposit_return_cents INTEGER,
            kept_cents INTEGER,
            incident_basis_hash TEXT,
            unrecovered_cents INTEGER,
            unrecovered_reason_encrypted BLOB,
            unrecovered_at TEXT,
            is_validated INTEGER NOT NULL DEFAULT 0,
            validated_at TEXT,
            validated_by_member_id INTEGER,
            validated_by_account_id INTEGER,
            created_by_member_id INTEGER,
            created_by_account_id INTEGER,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (booking_id) REFERENCES rental_bookings(id) ON DELETE CASCADE
        )');

        $pdo->exec('CREATE TABLE rental_booking_modifications (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            booking_id INTEGER NOT NULL,
            status TEXT NOT NULL DEFAULT "draft",
            active_booking_id INTEGER UNIQUE,
            arrival_date TEXT NOT NULL,
            departure_date TEXT NOT NULL,
            units INTEGER NOT NULL DEFAULT 1,
            persons INTEGER,
            price_snapshot TEXT,
            total_cents INTEGER,
            discount_label TEXT,
            discount_cents INTEGER,
            previous_arrival_date TEXT NOT NULL,
            previous_departure_date TEXT NOT NULL,
            previous_units INTEGER NOT NULL DEFAULT 1,
            previous_persons INTEGER,
            previous_total_cents INTEGER,
            contract_document_id INTEGER,
            deposit_due_date TEXT,
            created_by_member_id INTEGER,
            created_by_account_id INTEGER,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            sent_at TEXT,
            sent_by_member_id INTEGER,
            sent_by_account_id INTEGER,
            closed_at TEXT,
            closed_by_member_id INTEGER,
            closed_by_account_id INTEGER,
            FOREIGN KEY (booking_id) REFERENCES rental_bookings(id) ON DELETE CASCADE
        )');

        self::createComplianceTables($pdo);

        $pdo->exec('CREATE TABLE rental_booking_sent_emails (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            booking_id INTEGER NOT NULL,
            kind TEXT NOT NULL,
            recipient_encrypted BLOB NOT NULL,
            subject_encrypted BLOB NOT NULL,
            body_text_encrypted BLOB NOT NULL,
            body_html_encrypted BLOB NOT NULL,
            document_ids TEXT NOT NULL DEFAULT \'\',
            message_id TEXT NOT NULL,
            status TEXT NOT NULL,
            sent_at TEXT NOT NULL,
            recorded_at TEXT NULL,
            author_member_id INTEGER NULL,
            author_account_id INTEGER NULL,
            written_text_encrypted BLOB NULL,
            undelivered_reason TEXT NULL,
            FOREIGN KEY (booking_id) REFERENCES rental_bookings(id) ON DELETE CASCADE
        )');

        $pdo->exec('CREATE TABLE rental_booking_renter_messages (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            booking_id INTEGER NOT NULL,
            body_encrypted BLOB NOT NULL,
            created_at TEXT NOT NULL,
            FOREIGN KEY (booking_id) REFERENCES rental_bookings(id) ON DELETE CASCADE
        )');

        $pdo->exec('CREATE TABLE rental_booking_unread_messages (
            booking_id INTEGER NOT NULL,
            source TEXT NOT NULL,
            message_id INTEGER NOT NULL,
            created_at TEXT NOT NULL,
            PRIMARY KEY (booking_id, source, message_id),
            FOREIGN KEY (booking_id) REFERENCES rental_bookings(id) ON DELETE CASCADE
        )');

        $pdo->exec('CREATE TABLE rental_booking_message_visibility (
            booking_id INTEGER NOT NULL,
            source TEXT NOT NULL,
            message_id INTEGER NOT NULL,
            visible INTEGER NOT NULL,
            filed_at TEXT NULL,
            decided_at TEXT NOT NULL,
            PRIMARY KEY (booking_id, source, message_id),
            FOREIGN KEY (booking_id) REFERENCES rental_bookings(id) ON DELETE CASCADE
        )');

        $pdo->exec('CREATE TABLE rental_booking_emails (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            booking_id INTEGER NOT NULL,
            email_encrypted BLOB NOT NULL,
            email_blind_index TEXT NOT NULL,
            learned_from_message_id INTEGER NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE (booking_id, email_blind_index),
            FOREIGN KEY (booking_id) REFERENCES rental_bookings(id) ON DELETE CASCADE
        )');

        $pdo->exec('CREATE TABLE rental_booking_retired_emails (
            booking_id INTEGER NOT NULL,
            email_blind_index TEXT NOT NULL,
            retired_at TEXT NOT NULL,
            PRIMARY KEY (booking_id, email_blind_index),
            FOREIGN KEY (booking_id) REFERENCES rental_bookings(id) ON DELETE CASCADE
        )');

        $pdo->exec('CREATE TABLE rental_conditions_versions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            asset_id INTEGER NOT NULL,
            version TEXT NOT NULL,
            text_hash TEXT NOT NULL,
            body_html TEXT NOT NULL,
            created_at TEXT NOT NULL,
            created_by_user_account_id INTEGER NULL,
            UNIQUE (asset_id, text_hash),
            FOREIGN KEY (asset_id) REFERENCES rental_assets(id) ON DELETE CASCADE
        )');
    }

    /**
     * The compliance register and the sent-reminders ledger (§6.33, §6.29).
     */
    public static function createComplianceTables(\PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE rental_compliance_items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            asset_id INTEGER NOT NULL,
            label TEXT NOT NULL,
            file_id INTEGER,
            expires_on TEXT,
            remark TEXT,
            reminded_on TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )');

        $pdo->exec('CREATE TABLE rental_booking_aggregates (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            asset_id INTEGER NOT NULL,
            stay_month TEXT NOT NULL,
            occupied_days INTEGER NOT NULL DEFAULT 0,
            amount_cents INTEGER NOT NULL DEFAULT 0,
            scout_year_id INTEGER,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )');

        $pdo->exec('CREATE TABLE rental_reminders_sent (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            subject_type TEXT NOT NULL,
            subject_id INTEGER NOT NULL,
            reminder_key TEXT NOT NULL,
            sent_on TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE (subject_type, subject_id, reminder_key)
        )');

        $pdo->exec('CREATE TABLE rental_asset_reminders (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            asset_id INTEGER NOT NULL,
            reminder_key TEXT NOT NULL,
            delay_days INTEGER,
            is_active INTEGER NOT NULL DEFAULT 1,
            updated_at TEXT NOT NULL,
            UNIQUE (asset_id, reminder_key)
        )');
    }

    public static function insertMember(\PDO $pdo, string $deskId): int
    {
        $stmt = $pdo->prepare('INSERT INTO members (desk_id) VALUES (?)');
        $stmt->execute([$deskId]);

        return (int) $pdo->lastInsertId();
    }

    /**
     * An active member_years row for $memberId, reachable by $email.
     *
     * The blind index has to be computed with the SAME EncryptionService the
     * code under test uses, since that is what
     * MemberService::getLinkedMembers() looks the address up by — passing
     * the service in rather than rebuilding one here is what keeps the two
     * keyed identically.
     */
    public static function insertMemberYear(
        \PDO $pdo,
        \Core\Security\EncryptionService $encryption,
        int $memberId,
        int $scoutYearId,
        string $email,
        string $firstName = 'Prénom',
        /**
         * `null` is a real, common case rather than a test convenience: a
         * Desk record with no birth date encoded is exactly what the
         * manager picker's age filter has to decide about.
         */
        ?string $birthDate = null,
        string $lastName = 'Nom',
        ?string $totem = null
    ): int {
        $stmt = $pdo->prepare(
            'INSERT INTO member_years (
                member_id, scout_year_id, first_name_encrypted, last_name_encrypted,
                totem_encrypted, birth_date_encrypted,
                email_encrypted, email_blind_index, is_active
             ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)'
        );
        $stmt->execute([
            $memberId,
            $scoutYearId,
            $encryption->encrypt($firstName, 'member_years.first_name'),
            $encryption->encrypt($lastName, 'member_years.last_name'),
            $totem !== null ? $encryption->encrypt($totem, 'member_years.totem') : null,
            $birthDate !== null ? $encryption->encrypt($birthDate, 'member_years.birth_date') : null,
            $encryption->encrypt($email, 'member_years.email'),
            $encryption->blindIndex(strtolower(trim($email)), 'email'),
        ]);

        return (int) $pdo->lastInsertId();
    }

    /**
     * The recorder the module's services take, over the same in-memory
     * database. No ActorAccountResolver: a test that wants the
     * member-to-account mapping exercised builds one itself
     * (Tests\Modules\Rental\Audit\ActorAccountResolverTest), and every
     * other test would otherwise need a member roster to record a status
     * change.
     */
    /**
     * The settings a rental test reads, declared the way production
     * declares them: the rental module's from its own `module.json`, the
     * way `ModuleManager` registers them, and the unit's addresses through
     * `UnitAddresses::register()`, which `public/index.php` calls.
     *
     * A fixture that registered its own `unit_address` is how the rental
     * contract printed an empty landlord address on every real site for
     * its whole life while its test stayed green (issue #497): the key the
     * test declared was declared nowhere else. Going through the real
     * declarations, a renamed or dropped key fails here — `set()` refuses
     * a setting nobody registered.
     */
    public static function registerSettings(SettingService $settingService): void
    {
        $manifest = ModuleManifest::fromFile(dirname(__DIR__, 3) . '/modules/rental/module.json');
        foreach ($manifest->settings as $setting) {
            $settingService->register(
                $setting['key'],
                $setting['default_value'],
                $setting['type'],
                $setting['label'],
                $setting['description'],
                $manifest->id,
                $setting['validation_regex'],
                null,
                $setting['editable']
            );
        }
        UnitAddresses::register($settingService);
    }

    public static function bookingAudit(\PDO $pdo, EncryptionService $encryption): BookingAudit
    {
        return new BookingAudit(new AuditService(new AuditRepository($pdo, $encryption)));
    }

    /**
     * A booking's recorded history, OLDEST FIRST — the order the module's
     * own tests read it in, and the reverse of what the timeline shows.
     *
     * @return \Core\Audit\AuditEntry[]
     */
    public static function bookingHistory(\PDO $pdo, EncryptionService $encryption, int $bookingId): array
    {
        $page = (new AuditService(new AuditRepository($pdo, $encryption)))
            ->page(BookingAudit::ENTITY_TYPE, $bookingId, 1, 200);

        return array_reverse($page->entries);
    }

    /**
     * A contract, or an invoice, of $priceCents and its security deposit that
     * the renter was sent: what bounds a manager's « Rapprocher un virement »
     * (issue #2037). Returns the document's id.
     */
    public static function sendToTheRenter(
        \PDO $pdo,
        int $bookingId,
        int $priceCents,
        ?int $securityDepositCents = null,
        string $sentAt = '2027-01-10 12:00:00',
        string $type = 'contract'
    ): int {
        $pdo->prepare(
            'INSERT INTO rental_documents (booking_id, file_id, document_type, generated_snapshot, sent_at)
             VALUES (?, 1, ?, ?, ?)'
        )->execute([
            $bookingId,
            $type,
            json_encode([
                'prix_total' => Support::euros($priceCents),
                'caution' => $securityDepositCents !== null ? Support::euros($securityDepositCents) : null,
            ], JSON_UNESCAPED_UNICODE),
            $sentAt,
        ]);

        return (int) $pdo->lastInsertId();
    }
}
