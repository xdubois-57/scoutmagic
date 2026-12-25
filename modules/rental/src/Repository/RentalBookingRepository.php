<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Repository;

use Core\Database\AdvisoryLock;
use Core\Security\CapabilityToken;
use Core\Security\EncryptionService;
use Core\Security\RateLimitAddress;
use Core\Service\DateInput;
use Modules\Rental\Booking\BookingStatus;
use Modules\Rental\Booking\HoldOrigin;
use Modules\Rental\Booking\OtherRenterEmail;
use Modules\Rental\Booking\RentalBooking;
use Modules\Rental\Pricing\PriceQuote;

/**
 * The only place a renter's identity is ever encrypted or decrypted
 * (SECURITY.md §5). No Service, Controller or journal entry sees either the
 * ciphertext or the plaintext by accident: they receive a hydrated
 * `Booking\RentalBooking` and are responsible for keeping its fields out of
 * logs.
 *
 * A booking is about a **non-member** — someone with no account, no Desk
 * record and no other trace in this installation — which is why every
 * identity column is a BLOB rather than a plain string.
 *
 * Every timestamp is computed in PHP and bound as a parameter, never MySQL's
 * `NOW()`, so this repository and its tests run unmodified against the
 * SQLite test database.
 */
class RentalBookingRepository
{
    private const CTX_NAME = 'rental_bookings.renter_name';
    private const CTX_EMAIL = 'rental_bookings.renter_email';
    private const CTX_PHONE = 'rental_bookings.renter_phone';
    private const CTX_ORGANISATION = 'rental_bookings.renter_organisation';
    private const CTX_PURPOSE = 'rental_bookings.purpose';
    private const CTX_COMMENT = 'rental_bookings.renter_comment';
    private const CTX_BILLING_NAME = 'rental_bookings.billing_name';
    private const CTX_BILLING_ADDRESS = 'rental_bookings.billing_address';
    private const CTX_BILLING_COUNTRY = 'rental_bookings.billing_country';
    private const CTX_BILLING_VAT = 'rental_bookings.billing_vat_number';
    private const CTX_BILLING_ENTERPRISE = 'rental_bookings.billing_enterprise_number';
    private const CTX_BILLING_EMAIL = 'rental_bookings.billing_email';
    private const CTX_BILLING_REFERENCE = 'rental_bookings.billing_reference';
    private const CTX_TRACKING_TOKEN = 'rental_bookings.tracking_token';
    private const CTX_ON_SITE_NAME = 'rental_bookings.on_site_contact_name';
    private const CTX_ON_SITE_PHONE = 'rental_bookings.on_site_contact_phone';

    /**
     * When the renter's signed copy of the contract in force arrived — the
     * earliest copy neither refused nor signed from a contract the booking
     * has outgrown — read with the booking (#927, chantier §2.1).
     *
     * **This is what a firm hold is**, and it is derived here, never
     * stored: one correlated subquery on the documents of this same
     * module, so a calendar of a hundred bookings stays one query and the
     * answer cannot drift from the copies (`RentalBooking::holdsFirmly()`).
     *
     * **Only copies of the contract in force** (chantier §2.3). A contract
     * replaced at the countersignature of a modification takes the copies
     * signed from it along (`superseded_at`, like a contract voided before
     * the first send — `RentalContractValidityService`), and a copy of a
     * replacement contract still waiting for its countersignature belongs
     * to its project, not yet to the booking: until then the booking's
     * dates are the old ones, and a copy agreeing to new ones cannot hold
     * them.
     */
    private const SIGNED_COPY_RECEIVED_AT = "SELECT MIN(d.created_at) FROM rental_documents d
         WHERE d.booking_id = b.id AND d.document_type = 'signed_copy'
           AND d.refused_at IS NULL AND d.superseded_at IS NULL
           AND NOT EXISTS (
               SELECT 1 FROM rental_booking_modifications m
               WHERE m.id = d.modification_id AND m.active_booking_id IS NOT NULL
           )";

    /** Every column of a booking, and its derived firm hold — the one way a booking is read. */
    private const SELECT_BOOKINGS = 'SELECT b.*, (' . self::SIGNED_COPY_RECEIVED_AT
        . ') AS signed_copy_received_at FROM rental_bookings b';

    /** A booking's rows in core's `entity_changes` (`Audit\BookingAudit::ENTITY_TYPE`). */
    private const HISTORY_ENTITY_TYPE = 'rental_booking';

    /** The retired « En cours d'examen » status — see storedValuesOf(). */
    private const RETIRED_REVIEWING = 'reviewing';

    /**
     * Whether adoptLegacyCountryColumn() has already run in this process.
     * Static for the same reason as its counterpart in
     * RentalAssetRepository: several instances of this repository are built
     * per request in the composition root, and the backfill is a property
     * of the database rather than of any one of them.
     */
    private static bool $legacyCountryAdopted = false;

    /**
     * Whether `rental_bookings.billing_country` is still there at all.
     *
     * null until a probe has answered. The two are not the same question:
     * $legacyCountryAdopted says « there is nothing left to carry over »,
     * which is true both when the column is gone AND when a pass has just
     * emptied it. Only this one says whether a statement may still NAME the
     * column — which saveBillingIdentity() has to know to empty it in the
     * same write.
     */
    private static ?bool $legacyCountryColumnPresent = null;

    /**
     * Blind-index purpose. Shared with nothing else: an index computed under
     * one purpose must never collide with the same address indexed for
     * another feature, or the two become linkable.
     */
    public const BLIND_INDEX_PURPOSE = 'rental_renter_email';

    /** The address without its « +tag », for the cap on holds only (#1263). */
    public const EMAIL_BASE_BLIND_INDEX_PURPOSE = 'rental_renter_email_base';

    /** The source of a public request, for the cap on holds only (#1263). */
    public const SOURCE_BLIND_INDEX_PURPOSE = 'rental_request_source';
    private const SOURCE_LOCK_PREFIX = 'rental_source_holds:';

    public function __construct(
        private \PDO $pdo,
        private EncryptionService $encryption
    ) {
    }

    /**
     * Normalised form the blind index is computed over. Lower-cased and
     * trimmed so "Jean@Example.ORG " and "jean@example.org" index alike —
     * otherwise a renter's own tracking page would not find their booking
     * because they capitalised their address differently when logging in.
     */
    public static function normalizeEmail(string $email): string
    {
        return EncryptionService::normalizeEmailForIndex($email);
    }

    /**
     * The address as the cap on automatic holds compares it (issue #1263):
     * lower-cased and without the « +tag » of its local part, so
     * `visiteur+1@` and `visiteur+2@` are one visitor. Only the tag goes —
     * another local part or another domain is another address, and the
     * provider-specific rules (the dots of a Gmail address) are left alone.
     * Never stored as an address, never used to match the booking to
     * anybody: it only feeds a blind index the cap counts on.
     */
    public static function normalizeEmailForHoldCap(string $email): string
    {
        $email = self::normalizeEmail($email);
        $at = strrpos($email, '@');
        if ($at === false) {
            return $email;
        }

        $local = substr($email, 0, $at);
        $plus = strpos($local, '+');
        if ($plus !== false && $plus > 0) {
            $local = substr($local, 0, $plus);
        }

        return $local . substr($email, $at);
    }

    /**
     * What a request's source is counted as: the blind index of
     * RateLimitAddress::key() — an IPv6 /64, not an address — or null when
     * no source is known, so unknown sources never merge into one bucket.
     */
    private function sourceIndex(?string $sourceAddress): ?string
    {
        $sourceAddress = trim((string) $sourceAddress);

        return $sourceAddress === ''
            ? null
            : $this->encryption->blindIndex(RateLimitAddress::key($sourceAddress), self::SOURCE_BLIND_INDEX_PURPOSE);
    }

    /**
     * Takes the named lock of one anonymous source, so that the count of its
     * running holds and the write of the next one are made by one request
     * at a time (issue #1399).
     *
     * The asset's lock cannot do it: it is the asset's own, and two
     * requests of one source for two different assets did not see each
     * other. This one is taken BEFORE the asset's and never waited for —
     * `AdvisoryLock` gives up at once — so no request ever holds a source's
     * lock while waiting for another request's, and the order of the two
     * locks cannot make a cycle. A request that does not get it is recorded
     * without a hold by the caller, as a request over a ceiling always is.
     *
     * The name is the source's blind index, never the address, and is
     * scoped to this database by `AdvisoryLock`. A source that is not known
     * has no ceiling to count and takes no lock: it must not become one
     * lock shared by every unknown source.
     *
     * True when the caller may go on: the lock is held, or there is none to
     * take. False when another request of the same source holds it.
     */
    public function lockSource(string $sourceAddress): bool
    {
        $source = $this->sourceIndex($sourceAddress);

        return $source === null || AdvisoryLock::acquire($this->pdo, self::SOURCE_LOCK_PREFIX . $source);
    }

    /** Lets go of {@see lockSource()}'s lock; the server also drops it when the connection closes. */
    public function unlockSource(string $sourceAddress): void
    {
        $source = $this->sourceIndex($sourceAddress);
        if ($source !== null) {
            AdvisoryLock::release($this->pdo, self::SOURCE_LOCK_PREFIX . $source);
        }
    }

    /**
     * Creates a booking and returns its id together with the **raw** tracking
     * token, which exists in memory for exactly this call: only its hash is
     * stored, so this is the one and only chance to put it in the email
     * (§13 of the conventions).
     *
     * @param array{
     *     name: string,
     *     email: string,
     *     phone: ?string,
     *     organisation: ?string,
     *     purpose: ?string,
     *     comment: ?string
     * } $renter
     * @return array{id: int, tracking_token: string}
     */
    public function create(
        int $assetId,
        string $reference,
        string $arrivalDate,
        string $departureDate,
        int $units,
        ?int $estimatedPersons,
        ?int $renterCategoryId,
        array $renter,
        ?PriceQuote $estimatedPrice,
        ?\DateTimeImmutable $holdUntil,
        ?HoldOrigin $holdOrigin,
        ?string $conditionsVersion,
        ?string $conditionsHash,
        ?string $privacyVersion,
        ?string $privacyHash,
        \DateTimeImmutable $now,
        ?int $requestedByAccountId = null,
        ?string $sourceAddress = null
    ): array {
        $trackingToken = CapabilityToken::generate();
        $timestamp = $now->format('Y-m-d H:i:s');
        $keepCapKeys = $holdOrigin === HoldOrigin::AUTOMATIC && $holdUntil !== null;

        $stmt = $this->pdo->prepare(
            'INSERT INTO rental_bookings (
                asset_id, reference, arrival_date, departure_date, units,
                estimated_persons, renter_category_id,
                renter_name_encrypted, renter_email_encrypted, renter_email_blind_index,
                renter_phone_encrypted, renter_organisation_encrypted,
                purpose_encrypted, renter_comment_encrypted,
                status, received_at, hold_until, hold_origin,
                estimated_price_snapshot, estimated_total_cents,
                conditions_version, conditions_hash, conditions_accepted_at,
                privacy_version, privacy_hash, privacy_acknowledged_at,
                tracking_token_encrypted, requested_by_account_id,
                renter_email_base_blind_index, request_source_blind_index, created_at, updated_at
             ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );

        $stmt->execute([
            $assetId,
            $reference,
            $arrivalDate,
            $departureDate,
            $units,
            $estimatedPersons,
            $renterCategoryId,
            $this->encryption->encrypt($renter['name'], self::CTX_NAME),
            $this->encryption->encrypt($renter['email'], self::CTX_EMAIL),
            $this->encryption->blindIndex(self::normalizeEmail($renter['email']), self::BLIND_INDEX_PURPOSE),
            $this->encryptOptional($renter['phone'] ?? null, self::CTX_PHONE),
            $this->encryptOptional($renter['organisation'] ?? null, self::CTX_ORGANISATION),
            $this->encryptOptional($renter['purpose'] ?? null, self::CTX_PURPOSE),
            $this->encryptOptional($renter['comment'] ?? null, self::CTX_COMMENT),
            BookingStatus::RECEIVED->value,
            $timestamp,
            $holdUntil?->format('Y-m-d H:i:s'),
            $holdOrigin?->value,
            $estimatedPrice !== null ? json_encode($estimatedPrice->toArray()) : null,
            $estimatedPrice?->totalCents,
            $conditionsVersion,
            $conditionsHash,
            $conditionsVersion !== null ? $timestamp : null,
            $privacyVersion,
            $privacyHash,
            $privacyVersion !== null ? $timestamp : null,
            $this->encryption->encrypt($trackingToken, self::CTX_TRACKING_TOKEN),
            $requestedByAccountId,
            // The keys the caps count by, only for a booking that carries an
            // automatic hold (issue #1263): they are read while that hold
            // runs and cleared when it ends, so a request that takes none
            // is given nothing that would outlive it by the years the
            // booking is kept.
            $keepCapKeys
                ? $this->encryption->blindIndex(
                    self::normalizeEmailForHoldCap($renter['email']),
                    self::EMAIL_BASE_BLIND_INDEX_PURPOSE
                )
                : null,
            // The source is only ever read for an anonymous request.
            $keepCapKeys && $requestedByAccountId === null ? $this->sourceIndex($sourceAddress) : null,
            $timestamp,
            $timestamp,
        ]);

        return ['id' => (int) $this->pdo->lastInsertId(), 'tracking_token' => $trackingToken];
    }

    public function findById(int $id): ?RentalBooking
    {
        $stmt = $this->pdo->prepare(self::SELECT_BOOKINGS . ' WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row !== false ? $this->hydrate($row) : null;
    }

    /**
     * How many real people would see this module's inbound mail if a
     * mailbox were opened to it: every active asset manager, plus the unit
     * staff who manage every asset.
     *
     * Counted on the scout year in effect, deliberately — the configuration
     * screen's warning shows this number, and it is the only guard-rail on
     * that choice (`Mail\RentalMessageConsumer::triageAudienceCount()`). A
     * figure frozen at some past moment would make it a lie.
     */
    public function countTriageAudience(): int
    {
        $stmt = $this->pdo->query(
            'SELECT COUNT(*) FROM (
                 SELECT DISTINCT m.member_id
                   FROM rental_asset_managers m
                  WHERE m.is_active = 1
                  UNION
                 SELECT DISTINCT my.member_id
                   FROM member_years my
                   JOIN member_functions mf ON mf.member_year_id = my.id
                   JOIN functions f ON mf.function_id = f.id
                   JOIN scout_years sy ON sy.id = my.scout_year_id
                  WHERE sy.is_current = 1 AND my.is_active = 1
                    AND f.role IN (\'chief\', \'admin\', \'superadmin\')
             ) AS audience'
        );

        return $stmt === false ? 0 : (int) $stmt->fetchColumn();
    }

    public function findByReference(string $reference): ?RentalBooking
    {
        $stmt = $this->pdo->prepare(self::SELECT_BOOKINGS . ' WHERE reference = ?');
        $stmt->execute([$reference]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row !== false ? $this->hydrate($row) : null;
    }

    /**
     * Verifies a presented tracking token against a booking's stored one.
     *
     * Constant-time against the decrypted token (Core\Security\
     * CapabilityToken), which is what stops the token being guessed one
     * character at a time. See the
     * note in schema.sql for why this is encrypted rather than hashed: a
     * hash can answer "is this the token?" and nothing else, and every
     * email a manager's decision sends needs the answer to "what is this
     * booking's link?".
     *
     * Returns false for an unknown id rather than distinguishing "no such
     * booking" from "wrong token" — the caller must not be able to probe
     * which references exist. A token that fails to decrypt (a key rotated
     * without re-encrypting, a corrupted row) is the same false: the renter
     * gets a fresh link from a manager, which is what regeneration is for.
     */
    public function verifyTrackingToken(int $id, string $token): bool
    {
        $stored = $this->trackingTokenOf($id);

        return CapabilityToken::equalsConstantTime($stored, $token);
    }

    /**
     * A booking's tracking token in the clear, or null if there is none to
     * read.
     *
     * The one call that hands a credential back out, and it exists for one
     * reason: an email to a renter is worth nothing without their link, and
     * the renter has no account to log into instead. Callers must treat
     * what comes back the way `RentalBookingMailService` does — into the
     * URL of a message addressed to the renter, never into a journal entry,
     * a flash message, a template variable a manager can see, or a log.
     */
    public function trackingTokenOf(int $id): ?string
    {
        $stmt = $this->pdo->prepare('SELECT tracking_token_encrypted FROM rental_bookings WHERE id = ?');
        $stmt->execute([$id]);
        $stored = $stmt->fetchColumn();

        if ($stored === false || $stored === null || $stored === '') {
            return null;
        }

        try {
            return $this->encryption->decrypt((string) $stored, self::CTX_TRACKING_TOKEN);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Mints a fresh tracking token, invalidating the previous one.
     *
     * Revocability is what makes a capability token acceptable at all: a
     * renter who forwarded their link to the wrong person can be given a
     * new one, and the old link stops working the moment this returns.
     */
    public function regenerateTrackingToken(int $id): string
    {
        $token = CapabilityToken::generate();
        $stmt = $this->pdo->prepare('UPDATE rental_bookings SET tracking_token_encrypted = ?, updated_at = ? WHERE id '
            . '= ?');
        $stmt->execute([
            $this->encryption->encrypt($token, self::CTX_TRACKING_TOKEN),
            (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            $id,
        ]);

        return $token;
    }

    /**
     * Replaces the renter's address (issue #2076): a visitor who typed it
     * wrong can no longer reach their file, the link going only by e-mail.
     *
     * **The old address stops attaching anything to the booking**: it may
     * be a stranger's. Its blind index is replaced, the hold cap's one too
     * when the booking still carries it, its entry among « Autres adresses
     * du locataire » is removed, and it is kept — as a blind index only —
     * among the booking's retired addresses, which the mail matching reads
     * so that a reply from it to a message the site sent there is filed
     * nowhere (`RentalMessageConsumer`). The new address leaves that list,
     * and leaves « Autres adresses » since it is now the renter's own.
     *
     * Runs inside the caller's transaction (the booking's lock): the new
     * tracking token is minted in the same one.
     */
    public function replaceRenterEmail(RentalBooking $booking, string $newEmail): void
    {
        $oldIndex = $this->encryption->blindIndex(
            self::normalizeEmail($booking->renterEmail),
            self::BLIND_INDEX_PURPOSE
        );
        $newIndex = $this->encryption->blindIndex(self::normalizeEmail($newEmail), self::BLIND_INDEX_PURPOSE);
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');

        $this->pdo->prepare(
            'UPDATE rental_bookings
                SET renter_email_encrypted = ?, renter_email_blind_index = ?,
                    renter_email_base_blind_index =
                        CASE WHEN renter_email_base_blind_index IS NULL THEN NULL ELSE ? END,
                    updated_at = ?
              WHERE id = ?'
        )->execute([
            $this->encryption->encrypt($newEmail, self::CTX_EMAIL),
            $newIndex,
            $this->encryption->blindIndex(
                self::normalizeEmailForHoldCap($newEmail),
                self::EMAIL_BASE_BLIND_INDEX_PURPOSE
            ),
            $now,
            $booking->id,
        ]);
        $this->pdo->prepare('DELETE FROM rental_booking_emails WHERE booking_id = ? AND email_blind_index IN (?, ?)')
            ->execute([$booking->id, $oldIndex, $newIndex]);
        // The old address and its form without a « +tag »: `a+x@` is the
        // same mailbox as `a@`, and anyone holding one can write from the
        // other. The new address, in either form, is the renter's.
        $newIndexes = array_unique([$newIndex, $this->untaggedIndex($newEmail)]);
        $retired = array_diff(array_unique([$oldIndex, $this->untaggedIndex($booking->renterEmail)]), $newIndexes);
        // A variant of the old mailbox the booking already knew — learned
        // from a filing, say `a+x@` — goes with it: kept, it would still
        // count as the booking's and file that mailbox's mail.
        foreach ($this->otherRenterEmails($booking->id) as $other) {
            if (in_array($this->untaggedIndex($other->email), $retired, true)) {
                $this->removeRenterEmail($booking->id, $other->id);
            }
        }
        $forget = $this->pdo->prepare(
            'DELETE FROM rental_booking_retired_emails WHERE booking_id = ? AND email_blind_index = ?'
        );
        foreach (array_unique([...$newIndexes, ...$retired]) as $index) {
            $forget->execute([$booking->id, $index]);
        }
        $retire = $this->pdo->prepare(
            'INSERT INTO rental_booking_retired_emails (booking_id, email_blind_index, retired_at) VALUES (?, ?, ?)'
        );
        foreach ($retired as $index) {
            $retire->execute([$booking->id, $index, $now]);
        }
    }

    /** The blind index of an address without the « +tag » of its local part (issue #2076). */
    private function untaggedIndex(string $email): string
    {
        return $this->encryption->blindIndex(self::normalizeEmailForHoldCap($email), self::BLIND_INDEX_PURPOSE);
    }

    /**
     * Whether $email is an address a manager replaced on this booking
     * (issue #2076) and that is not one of its addresses again since: mail
     * from it is filed on the booking by no rule at all.
     */
    public function isRetiredAddressOf(RentalBooking $booking, string $email): bool
    {
        $normalized = self::normalizeEmail($email);
        if ($normalized === '' || $this->isAddressOfBooking($booking, $normalized)) {
            return false;
        }
        // The address as written, or without its « +tag »: a variant of a
        // replaced address is still that mailbox.
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM rental_booking_retired_emails WHERE booking_id = ? AND email_blind_index IN (?, ?) LIMIT 1'
        );
        $stmt->execute([
            $booking->id,
            $this->encryption->blindIndex($normalized, self::BLIND_INDEX_PURPOSE),
            $this->untaggedIndex($normalized),
        ]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Bookings holding an asset over a window — the availability query.
     *
     * One bounded query for the whole window (see `OccupancyProvider`), and
     * it deliberately returns bookings whose status *occupies* the asset,
     * refused/cancelled/expired ones included in neither the result nor the
     * calendar.
     *
     * @return RentalBooking[]
     */
    public function findOccupyingBetween(int $assetId, string $from, string $to): array
    {
        $occupying = array_values(array_filter(
            BookingStatus::cases(),
            static fn(BookingStatus $status) => $status->occupiesTheAsset()
        ));
        $stored = self::storedValuesOf(...$occupying);
        $placeholders = implode(',', array_fill(0, count($stored), '?'));

        $stmt = $this->pdo->prepare(
            self::SELECT_BOOKINGS . "
             WHERE asset_id = ?
               AND status IN ({$placeholders})
               AND arrival_date <= ?
               AND departure_date >= ?
             ORDER BY arrival_date ASC"
        );
        $stmt->execute(array_merge(
            [$assetId],
            $stored,
            [$to, $from]
        ));

        return array_map(fn(array $row) => $this->hydrate($row), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Every booking of **several** assets overlapping a window, in ONE
     * query.
     *
     * The calendar provider's entry point (§6.31): a month view or an ICS
     * feed asks once for the whole range across every publishing asset.
     * One query per asset would turn a unit with six lettable things into
     * six queries per calendar render, and the ICS feed into far more.
     *
     * Cancelled, refused and expired bookings are **included on purpose**:
     * a subscriber who already has the event has to be told it is off
     * (§6.32), and the caller decides what to do with it. Filtering them
     * out here would make that impossible.
     *
     * @param int[] $assetIds
     * @return RentalBooking[]
     */
    public function findForAssetsBetween(array $assetIds, string $from, string $to): array
    {
        if ($assetIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($assetIds), '?'));
        $stmt = $this->pdo->prepare(
            self::SELECT_BOOKINGS . "
             WHERE asset_id IN ({$placeholders})
               AND arrival_date <= ?
               AND departure_date >= ?
             ORDER BY arrival_date ASC, id ASC"
        );
        $stmt->execute([...array_values($assetIds), $to, $from]);

        return array_map(fn(array $row) => $this->hydrate($row), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * @param int[] $assetIds
     * @return RentalBooking[]
     */
    public function findAllForAssets(array $assetIds, ?BookingStatus $status = null): array
    {
        $assetIds = array_values(array_unique(array_map('intval', $assetIds)));
        if ($assetIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($assetIds), '?'));
        $sql = self::SELECT_BOOKINGS . " WHERE asset_id IN ({$placeholders})";
        $params = $assetIds;

        if ($status !== null) {
            $stored = self::storedValuesOf($status);
            $sql .= ' AND status IN (' . implode(',', array_fill(0, count($stored), '?')) . ')';
            $params = [...$params, ...$stored];
        }

        $sql .= ' ORDER BY arrival_date DESC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return array_map(fn(array $row) => $this->hydrate($row), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * How many AUTOMATIC holds a requester has running at $now, across
     * every asset (issue #1114) — the cap RentalBookingService::
     * automaticHoldDaysFor() applies. Counted on the address's blind index
     * and, for a signed-in requester, on the account too: an account could
     * otherwise type a new address each time. A provisional request only;
     * a confirmed one holds by its status, not by this.
     */
    public function countRunningAutomaticHolds(string $email, ?int $accountId, \DateTimeImmutable $now): int
    {
        // Fixed SQL either way: an account id of 0 matches nobody, which is
        // what an anonymous requester's « account » should match.
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM rental_bookings
             WHERE hold_origin = ? AND hold_until > ?
               AND status IN (' . self::provisionalStatusPlaceholders() . ')
               AND (renter_email_blind_index = ? OR renter_email_base_blind_index = ?
                    OR requested_by_account_id = ?)'
        );
        $stmt->execute([
            HoldOrigin::AUTOMATIC->value,
            $now->format('Y-m-d H:i:s'),
            ...self::provisionalStatusValues(),
            $this->encryption->blindIndex(self::normalizeEmail($email), self::BLIND_INDEX_PURPOSE),
            // The same address without its « +tag » (issue #1263): a request
            // made before the column existed has none and is matched by the
            // full address above, as before.
            $this->encryption->blindIndex(
                self::normalizeEmailForHoldCap($email),
                self::EMAIL_BASE_BLIND_INDEX_PURPOSE
            ),
            $accountId ?? 0,
        ]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * How many AUTOMATIC holds ANONYMOUS requests from one source have
     * running at $now, every asset together (issue #1263). The source is an
     * IPv4 address or an IPv6 /64 (RateLimitAddress::key()), compared as a
     * blind index: a visitor who types a new address at every request is
     * still one source. A signed-in request is the account's to count and is
     * left out; a source that is not known counts for nothing.
     */
    public function countRunningAutomaticHoldsFromSource(string $sourceAddress, \DateTimeImmutable $now): int
    {
        $source = $this->sourceIndex($sourceAddress);
        if ($source === null) {
            return 0;
        }

        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM rental_bookings
             WHERE hold_origin = ? AND hold_until > ?
               AND status IN (' . self::provisionalStatusPlaceholders() . ')
               AND requested_by_account_id IS NULL
               AND request_source_blind_index = ?'
        );
        $stmt->execute([
            HoldOrigin::AUTOMATIC->value,
            $now->format('Y-m-d H:i:s'),
            ...self::provisionalStatusValues(),
            $source,
        ]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * How many AUTOMATIC holds ANONYMOUS requests have running on one asset
     * at $now (issue #1263): the ceiling that holds whatever the source and
     * whatever the address, since both are the visitor's to change.
     */
    public function countRunningAnonymousAutomaticHoldsOnAsset(int $assetId, \DateTimeImmutable $now): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM rental_bookings
             WHERE asset_id = ? AND hold_origin = ? AND hold_until > ?
               AND status IN (' . self::provisionalStatusPlaceholders() . ')
               AND requested_by_account_id IS NULL'
        );
        $stmt->execute([
            $assetId,
            HoldOrigin::AUTOMATIC->value,
            $now->format('Y-m-d H:i:s'),
            ...self::provisionalStatusValues(),
        ]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * The automatic holds running at $now on requests nobody has answered
     * yet, every asset, for the managers' attention point on long ones
     * (issue #1114). Reference, asset and dates only — nothing about the
     * renter. Answering a request keeps its hold's origin, so the status
     * is what says it was examined: once a manager has asked a question,
     * made a proposal or sent a contract, the dates are theirs to keep.
     *
     * @return list<array{id: int, asset_id: int, reference: string, arrival_date: string,
     *     departure_date: string, hold_until: string}>
     */
    public function findRunningAutomaticHolds(\DateTimeImmutable $now): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, asset_id, reference, arrival_date, departure_date, hold_until
             FROM rental_bookings
             WHERE hold_origin = ? AND hold_until > ? AND status = ?
             ORDER BY arrival_date ASC, id ASC'
        );
        $stmt->execute([HoldOrigin::AUTOMATIC->value, $now->format('Y-m-d H:i:s'), BookingStatus::RECEIVED->value]);

        return array_map(
            static fn(array $row): array => [
                'id' => (int) $row['id'],
                'asset_id' => (int) $row['asset_id'],
                'reference' => (string) $row['reference'],
                'arrival_date' => (string) $row['arrival_date'],
                'departure_date' => (string) $row['departure_date'],
                'hold_until' => (string) $row['hold_until'],
            ],
            $stmt->fetchAll(\PDO::FETCH_ASSOC)
        );
    }

    /**
     * The statuses in which a booking takes its dates only while a hold
     * runs, as they may be STORED: a row still written `reviewing` reads back
     * as RECEIVED (storedValuesOf()), so it is one of them too — a legacy
     * automatic hold must count against the caps like any other (#1263).
     *
     * @return list<string>
     */
    private static function provisionalStatusValues(): array
    {
        return self::storedValuesOf(
            BookingStatus::RECEIVED,
            // Kept for an old row (#1966, D2): until
            // `Service\InfoRequestedMigration` runs, it still holds dates.
            BookingStatus::INFO_REQUESTED,
            BookingStatus::PROPOSED,
            BookingStatus::CONTRACT_SENT
        );
    }

    /** `?, ?, ?, ?, ?` for provisionalStatusValues(): as many placeholders as values. */
    private static function provisionalStatusPlaceholders(): string
    {
        return implode(', ', array_fill(0, count(self::provisionalStatusValues()), '?'));
    }

    /**
     * Bookings whose temporary hold has lapsed — the expiry sweep's input.
     *
     * @return RentalBooking[]
     */
    public function findWithLapsedHold(\DateTimeImmutable $now, int $limit = 200): array
    {
        // A booking held firmly by a signed copy is never the sweep's to
        // touch (#927, chantier §2.1): its dates do not lapse, and its
        // deadline is kept as it was, for a refused copy to fall back on.
        // Filtered here rather than skipped in PHP, so that firm bookings
        // can never fill the batch and starve the others.
        $stmt = $this->pdo->prepare(
            self::SELECT_BOOKINGS . '
             WHERE hold_until IS NOT NULL AND hold_until <= ?
               AND (' . self::SIGNED_COPY_RECEIVED_AT . ') IS NULL
             ORDER BY hold_until ASC
             LIMIT ' . max(1, $limit)
        );
        $stmt->execute([$now->format('Y-m-d H:i:s')]);

        return array_map(fn(array $row) => $this->hydrate($row), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Clears the temporary hold without touching the status — what an
     * `automatic` hold lapsing means: the request simply goes back to
     * waiting, because nobody ever promised anything (specifications.md §22.5).
     */
    public function clearHold(int $id): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE rental_bookings SET hold_until = NULL, hold_origin = NULL, hold_lapsed_at = NULL,
                    request_source_blind_index = NULL, renter_email_base_blind_index = NULL, updated_at = ?
             WHERE id = ?'
        );
        $stmt->execute([(new \DateTimeImmutable())->format('Y-m-d H:i:s'), $id]);
    }

    /**
     * Clears the hold **only if it still has the deadline `$expected`** —
     * the one the caller read (#1966, N1, N14). False when it changed in
     * between, renewed or already cleared: the caller then writes nothing
     * more, rather than wiping an option somebody else just placed.
     */
    public function clearHoldIf(int $id, \DateTimeImmutable $expected): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE rental_bookings SET hold_until = NULL, hold_origin = NULL, hold_lapsed_at = NULL,
                    request_source_blind_index = NULL, renter_email_base_blind_index = NULL, updated_at = ?
             WHERE id = ? AND hold_until = ?'
        );
        $stmt->execute([
            (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            $id,
            $expected->format('Y-m-d H:i:s'),
        ]);

        return $stmt->rowCount() > 0;
    }

    /**
     * The expiry of a lapsed option, **compare-and-set** (#1966, N1): the
     * booking becomes expired and its hold goes, in one statement, only if
     * it still has the status and the deadline the sweep read, and no
     * signed copy holds its dates firmly. A confirmation, a contract sent,
     * a copy received or an option renewed in between matches no row, and
     * false says so.
     */
    public function expireLapsedOption(
        int $id,
        BookingStatus $expected,
        \DateTimeImmutable $lapsedHold,
        \DateTimeImmutable $now
    ): bool {
        $timestamp = $now->format('Y-m-d H:i:s');
        $stored = self::storedValuesOf($expected);
        $placeholders = implode(',', array_fill(0, count($stored), '?'));
        $stmt = $this->pdo->prepare(
            "UPDATE rental_bookings AS b
             SET status = ?, final_at = ?, updated_at = ?, hold_until = NULL, hold_origin = NULL,
                 hold_lapsed_at = NULL, request_source_blind_index = NULL, renter_email_base_blind_index = NULL
             WHERE b.id = ? AND b.hold_until = ? AND b.status IN ({$placeholders})
               AND (" . self::SIGNED_COPY_RECEIVED_AT . ') IS NULL'
        );
        $stmt->execute([
            BookingStatus::EXPIRED->value,
            $timestamp,
            $timestamp,
            $id,
            $lapsedHold->format('Y-m-d H:i:s'),
            ...$stored,
        ]);

        return $stmt->rowCount() > 0;
    }

    public function setStatus(int $id, BookingStatus $status, \DateTimeImmutable $now): void
    {
        $timestamp = $now->format('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            'UPDATE rental_bookings SET status = ?, final_at = ?, updated_at = ? WHERE id = ?'
        );
        // final_at is set only when entering a final state, and is one of
        // the facts the retention purge reads (#1533): a request that sat
        // open for a year is not purged the moment it closes.
        $stmt->execute([$status->value, $status->isFinal() ? $timestamp : null, $timestamp, $id]);
    }

    /**
     * An automatic hold ran out while the request still waits (#708,
     * IT-01): the dates are released like with `clearHold()`, and its
     * deadline is kept so the booking page can say since when.
     *
     * **Compare-and-set** (#1966, N1): only while the hold still has the
     * deadline `$lapsedHold` the sweep read and no signed copy holds the
     * dates firmly. A hold renewed in between is left as it is, and false
     * says so.
     */
    public function releaseLapsedHold(int $id, \DateTimeImmutable $lapsedHold): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE rental_bookings AS b
             SET hold_lapsed_at = hold_until, hold_until = NULL, hold_origin = NULL,
                 request_source_blind_index = NULL, renter_email_base_blind_index = NULL, updated_at = ?
             WHERE b.id = ? AND b.hold_until = ?
               AND (' . self::SIGNED_COPY_RECEIVED_AT . ') IS NULL'
        );
        $stmt->execute([
            (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            $id,
            $lapsedHold->format('Y-m-d H:i:s'),
        ]);

        return $stmt->rowCount() > 0;
    }

    public function setHold(int $id, ?\DateTimeImmutable $until, ?HoldOrigin $origin): void
    {
        // A new hold, or none: either way the old lapse is no longer news.
        // And unless the new hold is itself automatic, the automatic one the
        // two caps counted on is over: what it was counted by goes with it
        // (issue #1263), as in clearHold() and releaseLapsedHold().
        $forgetCapKeys = $origin === HoldOrigin::AUTOMATIC
            ? ''
            : ', request_source_blind_index = NULL, renter_email_base_blind_index = NULL';
        $stmt = $this->pdo->prepare(
            'UPDATE rental_bookings SET hold_until = ?, hold_origin = ?, hold_lapsed_at = NULL' . $forgetCapKeys
            . ', updated_at = ? WHERE id = ?'
        );
        $stmt->execute([
            $until?->format('Y-m-d H:i:s'),
            $origin?->value,
            (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            $id,
        ]);
    }

    /**
     * The ids of the bookings stored in this status, oldest first — what a
     * one-shot migration walks (`Service\InfoRequestedMigration`).
     *
     * @return list<int>
     */
    public function idsInStatus(BookingStatus $status): array
    {
        $stored = self::storedValuesOf($status);
        $placeholders = implode(',', array_fill(0, count($stored), '?'));
        $stmt = $this->pdo->prepare("SELECT id FROM rental_bookings WHERE status IN ({$placeholders}) ORDER BY id");
        $stmt->execute($stored);

        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Moves the status, but **only from an expected one**.
     *
     * The `status = ?` in the WHERE clause is the whole point: it is the
     * compare-and-set that stops two managers on two screens both
     * confirming the same booking, and stops a manager confirming one that
     * was cancelled while their page sat open. The second call matches no
     * row, returns false, and the caller says so — instead of the later
     * click silently winning.
     *
     * `setStatus()` remains for the cases with genuinely nothing to race
     * against. The expiry task is not one of them any more: it races a
     * confirmation, and writes through `expireLapsedOption()` (#1966, N1).
     */
    public function compareAndSetStatus(
        int $id,
        BookingStatus $expected,
        BookingStatus $status,
        \DateTimeImmutable $now
    ): bool {
        $timestamp = $now->format('Y-m-d H:i:s');
        $stored = self::storedValuesOf($expected);
        $placeholders = implode(',', array_fill(0, count($stored), '?'));
        $stmt = $this->pdo->prepare(
            "UPDATE rental_bookings SET status = ?, final_at = ?, updated_at = ?
             WHERE id = ? AND status IN ({$placeholders})"
        );
        $stmt->execute([
            $status->value,
            $status->isFinal() ? $timestamp : null,
            $timestamp,
            $id,
            ...$stored,
        ]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Replaces the agreed price — the manager's working copy of the quote.
     *
     * Never touches `estimated_price_snapshot`: that one is frozen as the
     * record of what the visitor was shown at submission, and the two
     * columns exist precisely so a negotiated price cannot rewrite history
     * (§6.11).
     */
    public function setAgreedPrice(int $id, ?PriceQuote $quote): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE rental_bookings SET agreed_price_snapshot = ?, agreed_total_cents = ?, updated_at = ? WHERE id = ?'
        );
        $stmt->execute([
            $quote !== null ? json_encode($quote->toArray(), JSON_UNESCAPED_UNICODE) : null,
            $quote?->totalCents,
            (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            $id,
        ]);
    }

    /**
     * Moves the stay: dates, stock units and head count.
     *
     * Availability is the caller's business, not this method's — a
     * repository that re-checked would be deciding, and the check has to
     * happen inside the same transaction as the write anyway.
     */
    public function setStay(
        int $id,
        string $arrivalDate,
        string $departureDate,
        int $units,
        ?int $estimatedPersons
    ): void {
        $stmt = $this->pdo->prepare(
            'UPDATE rental_bookings
             SET arrival_date = ?, departure_date = ?, units = ?, estimated_persons = ?, updated_at = ?
             WHERE id = ?'
        );
        $stmt->execute([
            $arrivalDate,
            $departureDate,
            max(1, $units),
            $estimatedPersons,
            (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            $id,
        ]);
    }

    /**
     * Every booking on $assetId that holds its dates over the window,
     * **excluding one** — the "is this range still free if I move THIS
     * booking into it?" question, which must not count the booking against
     * itself.
     *
     * @return RentalBooking[]
     */
    public function findOccupyingBetweenExcluding(int $assetId, string $from, string $to, int $excludedId): array
    {
        return array_values(array_filter(
            $this->findOccupyingBetween($assetId, $from, $to),
            static fn(RentalBooking $booking) => $booking->id !== $excludedId
        ));
    }

    /**
     * Runs $work holding `$assetId`'s row (`AssetLock`), so an availability
     * check and the write that depends on it cannot be interleaved with
     * any other writer of the asset's occupations (#927, chantier §2.1).
     *
     * It used to lock the asset's BOOKING rows, which locks nothing on an
     * asset that has none yet: the first two requests for a fresh hall
     * both read it free and both landed.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function withAssetLocked(int $assetId, callable $work): mixed
    {
        return AssetLock::run($this->pdo, $assetId, $work);
    }

    /**
     * Runs `$work` holding the booking's own row, as one transaction
     * (`BookingLock`): what one booking decides and writes in several
     * statements — a ceiling counted then reserved, a status moved with its
     * history — commits whole or not at all.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function withBookingLocked(int $bookingId, callable $work): mixed
    {
        return BookingLock::run($this->pdo, $bookingId, $work);
    }

    /**
     * The renter's billing identity (§6.27), decrypted.
     *
     * Its own read rather than part of `hydrate()`: these seven columns are
     * touched by the invoice screen alone, and decrypting them on every
     * booking load — including the availability path, which reads bookings
     * by the hundred — would cost the whole module for one screen's
     * benefit.
     *
     * @return array{
     *     name: ?string,
     *     address: ?string,
     *     country: ?string,
     *     vat_number: ?string,
     *     enterprise_number: ?string,
     *     email: ?string,
     *     reference: ?string
     * }
     */
    public function findBillingIdentity(int $bookingId): array
    {
        $this->adoptLegacyCountryColumn();

        $stmt = $this->pdo->prepare(
            'SELECT billing_name_encrypted, billing_address_encrypted, billing_country_encrypted,
                    billing_vat_number_encrypted, billing_enterprise_number_encrypted,
                    billing_email_encrypted, billing_reference_encrypted
             FROM rental_bookings WHERE id = ?'
        );
        $stmt->execute([$bookingId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if ($row === false) {
            return [
                'name' => null, 'address' => null, 'country' => null, 'vat_number' => null,
                'enterprise_number' => null, 'email' => null, 'reference' => null,
            ];
        }

        return [
            'name' => $this->decryptOptional($row['billing_name_encrypted'] ?? null, self::CTX_BILLING_NAME),
            'address' => $this->decryptOptional($row['billing_address_encrypted'] ?? null, self::CTX_BILLING_ADDRESS),
            'country' => $this->decryptOptional($row['billing_country_encrypted'] ?? null, self::CTX_BILLING_COUNTRY),
            'vat_number' => $this->decryptOptional($row['billing_vat_number_encrypted'] ?? null, self::CTX_BILLING_VAT),
            'enterprise_number' => $this->decryptOptional(
                $row['billing_enterprise_number_encrypted'] ?? null,
                self::CTX_BILLING_ENTERPRISE
            ),
            'email' => $this->decryptOptional($row['billing_email_encrypted'] ?? null, self::CTX_BILLING_EMAIL),
            'reference' => $this->decryptOptional(
                $row['billing_reference_encrypted'] ?? null,
                self::CTX_BILLING_REFERENCE
            ),
        ];
    }

    /**
     * The adult responsible for the group on site (issue #977), decrypted.
     *
     * Its own read and write, apart from the billing identity: the same
     * two forms carry both, but a contract names this person whatever the
     * invoice says, and the billing write already carries a column
     * carry-over of its own.
     *
     * @return array{name: ?string, phone: ?string}
     */
    public function findOnSiteContact(int $bookingId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT on_site_contact_name_encrypted, on_site_contact_phone_encrypted
             FROM rental_bookings WHERE id = ?'
        );
        $stmt->execute([$bookingId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return ['name' => null, 'phone' => null];
        }

        return [
            'name' => $this->decryptOptional($row['on_site_contact_name_encrypted'] ?? null, self::CTX_ON_SITE_NAME),
            'phone' => $this->decryptOptional(
                $row['on_site_contact_phone_encrypted'] ?? null,
                self::CTX_ON_SITE_PHONE
            ),
        ];
    }

    public function saveOnSiteContact(int $bookingId, ?string $name, ?string $phone): void
    {
        $this->pdo->prepare(
            'UPDATE rental_bookings SET on_site_contact_name_encrypted = ?, on_site_contact_phone_encrypted = ?,
                updated_at = ?
             WHERE id = ?'
        )->execute([
            $this->encryptOptional($name, self::CTX_ON_SITE_NAME),
            $this->encryptOptional($phone, self::CTX_ON_SITE_PHONE),
            (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            $bookingId,
        ]);
    }

    /**
     * @param array{
     *     name?: ?string,
     *     address?: ?string,
     *     country?: ?string,
     *     vat_number?: ?string,
     *     enterprise_number?: ?string,
     *     email?: ?string,
     *     reference?: ?string
     * } $identity
     */
    public function saveBillingIdentity(int $bookingId, array $identity): void
    {
        // Called here too, not only on the read: a process that saves a
        // billing identity without ever having read one would otherwise
        // leave every OTHER booking's country in clear.
        $this->adoptLegacyCountryColumn();

        $values = [
            $this->encryptOptional($identity['name'] ?? null, self::CTX_BILLING_NAME),
            $this->encryptOptional($identity['address'] ?? null, self::CTX_BILLING_ADDRESS),
            // Normalised BEFORE it is encrypted, and the normalisation now
            // matters more than it did: the column used to be a VARCHAR(2),
            // so the database itself refused anything longer. A BLOB
            // refuses nothing, and this is the only place left that can
            // keep "Belgique" in one row and "BE" in another out of what a
            // later e-invoice export will read.
            $this->encryptCountry($identity['country'] ?? null),
            $this->encryptOptional($identity['vat_number'] ?? null, self::CTX_BILLING_VAT),
            $this->encryptOptional($identity['enterprise_number'] ?? null, self::CTX_BILLING_ENTERPRISE),
            $this->encryptOptional($identity['email'] ?? null, self::CTX_BILLING_EMAIL),
            $this->encryptOptional($identity['reference'] ?? null, self::CTX_BILLING_REFERENCE),
            (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            $bookingId,
        ];

        if (self::$legacyCountryColumnPresent === false) {
            $this->writeBillingIdentity($values, false);

            return;
        }

        try {
            $this->writeBillingIdentity($values, true);
        } catch (\PDOException $e) {
            if (!self::saysTheColumnIsGone($e, 'billing_country')) {
                // A save IS what the caller asked for, so a failure that
                // says nothing about the schema is theirs to hear. This is
                // the one place in this carry-over that rethrows, and the
                // asymmetry is deliberate: adoptLegacyCountryColumn() is
                // incidental to every call it hangs off, this is not.
                throw $e;
            }

            // An installation already carried over and cleaned. That
            // answer never changes, so it is recorded and the same write
            // goes out again without naming the column.
            self::$legacyCountryColumnPresent = false;
            $this->writeBillingIdentity($values, false);
        }
    }

    /**
     * The billing identity write, with or without emptying the retired
     * plaintext country column in the same statement.
     *
     * **One statement rather than two, and that is the whole point.** This
     * used to be a plain UPDATE followed by a separate
     * `billing_country = NULL`, whose failure was swallowed — on the
     * premise that what it left behind was « a stale value the backfill
     * refuses to act on ». A reviewer found the case where the premise is
     * false: a manager who CLEARS the country makes encryptCountry() return
     * null, so `billing_country_encrypted` ends up NULL, which is exactly
     * what adoptLegacyCountryColumn()'s guard reads as « never carried
     * over ». The stale `'FR'` still matched, and the next pass restored
     * it — reverting a deliberate clearing, with nothing to show it. Two
     * statements always leave that window; one cannot.
     *
     * Which is why knowing whether the column exists had to become a
     * question this class answers. Naming a column that is gone fails the
     * write every save depends on, and that was the reason the clearing sat
     * in a statement of its own in the first place.
     *
     * @param list<string|int|null> $values
     */
    private function writeBillingIdentity(array $values, bool $emptyTheRetiredColumn): void
    {
        $this->pdo->prepare(
            'UPDATE rental_bookings SET
                billing_name_encrypted = ?, billing_address_encrypted = ?,
                billing_country_encrypted = ?,'
            . ($emptyTheRetiredColumn ? ' billing_country = NULL,' : '')
            . ' billing_vat_number_encrypted = ?, billing_enterprise_number_encrypted = ?,
                billing_email_encrypted = ?, billing_reference_encrypted = ?, updated_at = ?
             WHERE id = ?'
        )->execute($values);
    }

    /**
     * A two-letter ISO country code, encrypted — or null for anything else.
     *
     * Its own method rather than a line inside the UPDATE because
     * adoptLegacyCountryColumn() needs exactly the same two steps, and a
     * backfill that normalised differently from the writer would encrypt
     * values the writer would have refused.
     */
    private function encryptCountry(?string $country): ?string
    {
        $country = strtoupper(trim((string) $country));

        return preg_match('/^[A-Z]{2}$/', $country) === 1
            ? $this->encryption->encrypt($country, self::CTX_BILLING_COUNTRY)
            : null;
    }

    /**
     * Encrypts the retired plaintext `billing_country` column, once.
     *
     * The billing country was the one coordinate of the seven that stayed
     * in clear (#438). It no longer appears in schema.sql, so
     * MigrationRunner leaves the old column alone — its data-loss safety
     * net — and drops.sql deliberately does not drop it either, because
     * doing both in one release would race this backfill.
     *
     * **It empties each value as it carries it**, which is the difference
     * between this and RentalAssetRepository::adoptLegacyCalendarColumn():
     * that one moves a calendar id, where a leftover copy is harmless. Here
     * the whole point is that the clear value stops being on disk, so a
     * backfill that only copied would report success and change nothing
     * about the defect.
     *
     * Row by row rather than in one UPDATE, because the new value is a
     * ciphertext PHP has to produce — there is no SQL expression for it.
     * Bounded by the bookings that still have a country in clear, which is
     * a number that only goes down and reaches zero for good; a fresh
     * install never had the column at all, so the first probe fails and
     * nothing else is attempted.
     *
     * **Two races, and only one of them is harmless.** Two backfills
     * arriving together both encrypt the same country and the later UPDATE
     * wins, which is a different ciphertext of the same two letters —
     * nothing rides on the order. A backfill racing a real SAVE is another
     * matter, and a reviewer had to point it out: the snapshot is read
     * before the loop, each iteration costs an encryption and a round
     * trip, so a manager who saves « NL » on a booking this pass holds as
     * « FR » would have had their write reverted, silently, with no
     * `updated_at` to show it. Worse for a legacy value the writer
     * refuses: the concurrent save would have been overwritten with NULL.
     *
     * So each UPDATE names the clear value it was told to carry:
     * `WHERE id = ? AND billing_country = ?`. Once any other process has
     * carried that row over — emptying the column as it goes — this write
     * matches nothing and does nothing. No lock, no transaction, and the
     * order stops mattering.
     *
     * **That clause alone was not enough, and its premise was the flaw:**
     * it assumed every competitor EMPTIES the legacy column. A plain
     * `saveBillingIdentity()` does not — it writes the new column and,
     * until this fix, left the old one alone. So a save that landed while
     * a backfill had failed transiently left the row holding `enc('NL')`
     * AND the stale `'FR'`; the next successful pass then matched on
     * `'FR'`, still there, and reverted the manager's country. Silently,
     * with no `updated_at` to show it, and to NULL rather than to `'FR'`
     * where the writer refuses the legacy value.
     *
     * Hence `AND billing_country_encrypted IS NULL`, which says what this
     * backfill is actually for: filling a row that has none. A row a save
     * has already written is never its business, whatever the old column
     * still says.
     *
     * That clause closes the race for a country a save WROTE. It cannot
     * close it for one a manager CLEARED — encryptCountry() returns null
     * then, so the row reads exactly like one never carried over — and that
     * hole was open as long as the save emptied the old column in a
     * statement of its own that was allowed to fail. It does not any more:
     * writeBillingIdentity() empties it in the same write, so there is no
     * moment at which a cleared row still carries its old value.
     *
     * The rows are snapshotted BEFORE the write is prepared, which reads
     * in the order it happens and is also what lets
     * BillingCountryIsEncryptedTest slip a concurrent save between the two.
     */
    private function adoptLegacyCountryColumn(): void
    {
        if (self::$legacyCountryAdopted) {
            return;
        }

        try {
            $rows = $this->pdo->query(
                'SELECT id, billing_country FROM rental_bookings
                 WHERE billing_country IS NOT NULL AND billing_country <> \'\''
            );

            if ($rows === false) {
                // Nothing was learnt about this installation, so nothing
                // is written off — see the catch below.
                return;
            }

            $legacy = $rows->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            if (!self::saysTheColumnIsGone($e, 'billing_country')) {
                // A lock wait, a lost connection, a deadlock: none of them
                // says anything about whether this installation still has
                // the column, so nothing is recorded and the next request
                // tries again.
                //
                // **The flag used to be set before any of this ran**, so
                // one transient error disabled the carry-over for the rest
                // of the worker's life — and since findBillingIdentity()
                // reads only the new column, every booking still holding a
                // clear country then reported none at all.
                //
                // Swallowed rather than rethrown: carrying the column over
                // is incidental to what the caller asked for, and a 500 on
                // the invoice screen is a worse answer than a country that
                // appears on the next load. What it costs, stated rather
                // than hidden: for THIS request, a booking not yet carried
                // over reads its country as null.
                return;
            }

            // No such column: a fresh install, or one already carried over
            // and dropped. That answer never changes, so it is recorded —
            // both that there is nothing to carry, and that no statement
            // may name the column.
            self::$legacyCountryColumnPresent = false;
            self::$legacyCountryAdopted = true;

            return;
        }

        // The SELECT named the column and was answered, so it is there —
        // which is what lets saveBillingIdentity() empty it in the same
        // statement that writes the new one.
        self::$legacyCountryColumnPresent = true;

        try {
            // `updated_at = updated_at` is what actually keeps the
            // timestamp still, and leaving it out was a real defect rather
            // than a stylistic one. Nothing about the booking changed for
            // its manager, and moving the timestamp would put every
            // upgraded booking at the top of a list ordered by it — but
            // where rental_bookings.updated_at carries
            // `ON UPDATE CURRENT_TIMESTAMP` (no schema declares it since
            // issue #590, a database built by hand from an older
            // schema.sql may), MySQL bumps it on any
            // UPDATE that changes another column and does not assign it.
            // Simply not naming the column therefore achieved the exact
            // opposite of what the comment here used to claim, on the
            // production engine only: SQLite has no such clause, so every
            // test of this method was green over it. Assigning the column
            // its own value is the documented way to stop the engine, and
            // it keeps a literal — and a second round trip to read one —
            // out of the statement.
            $write = $this->pdo->prepare(
                'UPDATE rental_bookings
                    SET billing_country_encrypted = ?, billing_country = NULL,
                        updated_at = updated_at
                  WHERE id = ? AND billing_country = ?
                    AND billing_country_encrypted IS NULL'
            );

            foreach ($legacy as $row) {
                $clear = (string) $row['billing_country'];
                // A value the current writer would refuse is cleared
                // rather than carried: it cannot have come from this form,
                // nothing can read it as a country, and leaving it would
                // leave a clear string on disk for ever.
                $write->execute([$this->encryptCountry($clear), (int) $row['id'], $clear]);
            }
        } catch (\PDOException) {
            // **Nothing here is an answer about the legacy column**, and
            // that is why this catch records nothing at all — not even
            // « column gone ». The probe above already settled whether the
            // column exists; these statements name the NEW one too, so an
            // « unknown column » thrown here is about
            // `billing_country_encrypted`, on an installation whose schema
            // is half applied. Reading it as « the old column is gone »
            // would write off the carry-over for the life of the process
            // while clear countries are still on disk — which is the
            // defect a reviewer found, and the reason the probe and the
            // writes no longer share a try.
            //
            // A write that failed half way therefore leaves the flag down
            // and the next request starts over: the guarded WHERE makes
            // every row it already carried a no-op.
            return;
        }

        self::$legacyCountryAdopted = true;
    }

    /**
     * Does this failure mean **this** column is simply not there?
     *
     * MySQL says so with SQLSTATE 42S22 (« Unknown column »); SQLite
     * reports HY000 and says « no such column » in the message, so both
     * spellings are read. Anything else is a database that could not
     * answer, which is a different thing entirely — see the callers.
     *
     * **It used to ask only « is a column missing », never which**, and a
     * reviewer was right that the difference matters here: the statements
     * in this class name TWO columns, and the answer drives a decision
     * recorded for the life of the process. An error about
     * `billing_country_encrypted` read as « the legacy column is gone »
     * would write off the carry-over while the legacy column is still
     * there, holding clear countries.
     *
     * The word boundary is the whole trick, and it is the reason this has
     * a test of its own: **`billing_country` is a PREFIX of
     * `billing_country_encrypted`**, so `str_contains()` would confuse
     * exactly the two cases being told apart. `\b` does not match between
     * `country` and `_`, because an underscore is a word character.
     *
     * A message that names no column at all answers false, which is the
     * safe direction: the next request retries instead of recording
     * something permanent on evidence nobody read.
     */
    private static function saysTheColumnIsGone(\PDOException $failure, string $column): bool
    {
        $message = $failure->getMessage();

        $missing = $failure->getCode() === '42S22'
            || stripos($message, 'no such column') !== false
            || stripos($message, 'unknown column') !== false;

        return $missing && preg_match('/\b' . preg_quote($column, '/') . '\b/i', $message) === 1;
    }

    /**
     * Bookings whose renter used this email address — the "your bookings"
     * lookup for an identified visitor, resolved through the blind index so
     * nothing has to be decrypted in a loop.
     *
     * @return RentalBooking[]
     */
    public function findByRenterEmail(string $email): array
    {
        // The renter's own address, and every address a manager has since
        // taught the booking by filing a message from it by hand
        // (rental_booking_emails).
        $index = $this->encryption->blindIndex(self::normalizeEmail($email), self::BLIND_INDEX_PURPOSE);
        $stmt = $this->pdo->prepare(
            self::SELECT_BOOKINGS . '
              WHERE b.renter_email_blind_index = ?
                 OR EXISTS (SELECT 1 FROM rental_booking_emails e
                             WHERE e.booking_id = b.id AND e.email_blind_index = ?)
              ORDER BY b.arrival_date DESC'
        );
        $stmt->execute([$index, $index]);

        return array_map(fn(array $row) => $this->hydrate($row), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * The bookings $email reaches only because a manager TYPED it into
     * their « Autres adresses du locataire » (issue #1106) — not the
     * renter's own address, not one a filing taught.
     *
     * A typed address is the one nobody vouched for: neither the renter
     * nor a message a person or the model filed. The mail matching holds
     * it to the booking's window (`RentalMessageConsumer::addressMatch()`),
     * so a correspondent of the unit typed onto a booking does not bring
     * along every message they ever exchanged with it.
     *
     * @return array<int, true> keyed by booking id
     */
    public function bookingIdsReachedOnlyByTypedEmail(string $email): array
    {
        $index = $this->encryption->blindIndex(self::normalizeEmail($email), self::BLIND_INDEX_PURPOSE);
        $stmt = $this->pdo->prepare(
            'SELECT e.booking_id FROM rental_booking_emails e
               JOIN rental_bookings b ON b.id = e.booking_id
              WHERE e.email_blind_index = ? AND e.learned_from_message_id IS NULL
                AND b.renter_email_blind_index <> ?'
        );
        $stmt->execute([$index, $index]);

        $ids = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            $ids[(int) $id] = true;
        }

        return $ids;
    }

    /**
     * Teach a booking one more address its correspondence comes from —
     * typed by a manager, or learned from the message whose filing taught
     * it (`$learnedFromMessageId`), which « Détacher » then takes back.
     *
     * @return bool whether the address was new to this booking
     * @throws \PDOException when the database refuses the write for any reason
     *         other than the address already being there
     */
    public function addRenterEmail(int $bookingId, string $email, ?int $learnedFromMessageId = null): bool
    {
        $normalized = self::normalizeEmail($email);
        if ($normalized === '' || filter_var($normalized, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO rental_booking_emails (booking_id, email_encrypted, email_blind_index, learned_from_message_id)
             VALUES (?, ?, ?, ?)'
        );

        try {
            $stmt->execute([
                $bookingId,
                $this->encryption->encrypt($normalized, self::CTX_EMAIL),
                $this->encryption->blindIndex($normalized, self::BLIND_INDEX_PURPOSE),
                $learnedFromMessageId,
            ]);
        } catch (\PDOException $e) {
            // Only a unique-key violation means « already there ». Any other
            // refusal is a write that failed, and calling it a duplicate
            // made a filed message teach no address, silently (#1221). A
            // bare SQLSTATE 23000 is not enough: a foreign key (the booking
            // deleted meanwhile, error 1452) shares it.
            if (!\Core\Database\ConstraintViolation::isDuplicateKey($e)) {
                throw $e;
            }

            return false;
        }

        return true;
    }

    /**
     * The booking's other addresses, in the order they were added (#720,
     * step 5) — « Autres adresses du locataire ».
     *
     * @return list<OtherRenterEmail>
     */
    public function otherRenterEmails(int $bookingId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, email_encrypted, learned_from_message_id FROM rental_booking_emails
              WHERE booking_id = ? ORDER BY id'
        );
        $stmt->execute([$bookingId]);

        return array_map(
            fn(array $row): OtherRenterEmail => new OtherRenterEmail(
                (int) $row['id'],
                $this->encryption->decrypt((string) $row['email_encrypted'], self::CTX_EMAIL),
                $row['learned_from_message_id'] === null ? null : (int) $row['learned_from_message_id']
            ),
            $stmt->fetchAll(\PDO::FETCH_ASSOC)
        );
    }

    /** @return bool whether the address was this booking's to remove */
    public function removeRenterEmail(int $bookingId, int $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM rental_booking_emails WHERE id = ? AND booking_id = ?');
        $stmt->execute([$id, $bookingId]);

        return $stmt->rowCount() === 1;
    }

    /**
     * Hand a learned address over to another message that teaches it too,
     * so detaching the first one no longer takes it away (#720, step 5).
     */
    public function repointLearnedEmail(int $bookingId, int $id, int $messageId): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE rental_booking_emails SET learned_from_message_id = ? WHERE id = ? AND booking_id = ?'
        );
        $stmt->execute([$messageId, $id, $bookingId]);
    }

    /**
     * Whether this address is the renter's or one of the booking's other
     * addresses — compared as the mail layer hands addresses over.
     */
    public function isAddressOfBooking(RentalBooking $booking, string $email): bool
    {
        $normalized = self::normalizeEmail($email);
        if ($normalized === '') {
            return false;
        }
        if ($normalized === self::normalizeEmail($booking->renterEmail)) {
            return true;
        }

        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM rental_booking_emails WHERE booking_id = ? AND email_blind_index = ? LIMIT 1'
        );
        $stmt->execute([$booking->id, $this->encryption->blindIndex($normalized, self::BLIND_INDEX_PURPOSE)]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Every booking out of retention on $cutoff — the purge's question
     * (§6.35): the most recent of its stay's departure, its request's
     * receipt, its passage to a final state and the last entry of its
     * history falls on or before the cutoff (#1533).
     *
     * **Not the departure alone.** A manager can move a stay's dates; the
     * receipt, the final state and the history are facts nobody edits.
     * Reading the departure only let a booking received last week and
     * moved to 2010 vanish the next night — with the history that recorded
     * the move. The last payment imputed to its receivable is the other
     * fact, and lives in Finance: the caller checks it
     * (`RentalRetentionService`), and `last_payment_on` keeps the date once
     * Finance has purged the movement that carried it (#1828).
     *
     * Every status, deliberately: a refused request holds the same
     * enquirer's name and address as a completed stay, and there is no
     * reason to keep one longer than the other once the retention is up.
     *
     * @param string $cutoff `Y-m-d`: the last day still out of retention
     * @return RentalBooking[]
     */
    public function findOutOfRetention(string $cutoff): array
    {
        // A timestamp is out of retention when it falls before the day
        // after the cutoff, whatever its time of day.
        $dayAfter = DateInput::requireFromStorage($cutoff, 'the retention cutoff')
            ->modify('+1 day')->format('Y-m-d 00:00:00');
        $stmt = $this->pdo->prepare(
            self::SELECT_BOOKINGS
            . ' WHERE b.departure_date <= ? AND b.received_at < ?'
            . ' AND (b.final_at IS NULL OR b.final_at < ?)'
            . ' AND (b.last_payment_on IS NULL OR b.last_payment_on <= ?)'
            . ' AND NOT EXISTS (SELECT 1 FROM entity_changes c WHERE c.entity_type = ?'
            . ' AND c.entity_id = b.id AND c.created_at >= ?)'
            . ' ORDER BY b.id ASC'
        );
        $stmt->execute([$cutoff, $dayAfter, $dayAfter, $cutoff, self::HISTORY_ENTITY_TYPE, $dayAfter]);

        return array_map(fn(array $row) => $this->hydrate($row), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * The bookings that hold a receivable in Finance, id to receivable id —
     * what the nightly sweep of payment facts walks (#1828).
     *
     * @return array<int, int>
     */
    public function receivableIds(): array
    {
        $rows = $this->pdo->query(
            'SELECT id, rental_receivable_id FROM rental_bookings WHERE rental_receivable_id IS NOT NULL ORDER BY id'
        )->fetchAll(\PDO::FETCH_ASSOC);

        $ids = [];
        foreach ($rows as $row) {
            $ids[(int) $row['id']] = (int) $row['rental_receivable_id'];
        }

        return $ids;
    }

    /**
     * Keeps $date (`Y-m-d`) as the booking's latest payment fact (#1828).
     * Never moves backwards: a detached or corrected payment does not
     * shorten a retention that was already running.
     */
    public function recordLastPayment(int $bookingId, string $date): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE rental_bookings SET last_payment_on = ?'
            . ' WHERE id = ? AND (last_payment_on IS NULL OR last_payment_on < ?)'
        );
        $stmt->execute([$date, $bookingId, $date]);
    }

    public function deleteById(int $id): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM rental_bookings WHERE id = ?');
        $stmt->execute([$id]);
    }

    private function encryptOptional(?string $value, string $context): ?string
    {
        $value = $value !== null ? trim($value) : '';

        return $value !== '' ? $this->encryption->encrypt($value, $context) : null;
    }

    private function decryptOptional(mixed $value, string $context): ?string
    {
        return $value !== null && $value !== ''
            ? $this->encryption->decrypt((string) $value, $context)
            : null;
    }

    /**
     * A stored `PriceQuote` snapshot, or null.
     *
     * A snapshot that fails to decode comes back as null rather than
     * throwing: a booking whose price JSON was corrupted must still be
     * readable — losing the breakdown is recoverable, losing access to the
     * renter's dates and identity is not.
     */
    private static function decodeSnapshot(mixed $raw): ?PriceQuote
    {
        if (!is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? PriceQuote::fromArray($decoded) : null;
    }

    /**
     * The values a column may hold for $statuses — what every SQL filter on
     * `status` binds, never `->value` alone.
     *
     * `reviewing` is retired (#708, IT-11) and `hydrate()` reads a row still
     * carrying it as RECEIVED. The schema is declarative, so nothing rewrites
     * such a row: a filter on RECEIVED has to match it too, or the request
     * would stop holding its dates and every decision on it would be refused
     * as a race.
     *
     * @return list<string>
     */
    private static function storedValuesOf(BookingStatus ...$statuses): array
    {
        $values = [];
        foreach ($statuses as $status) {
            $values[] = $status->value;
            if ($status === BookingStatus::RECEIVED) {
                $values[] = self::RETIRED_REVIEWING;
            }
        }

        return $values;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): RentalBooking
    {
        $decodedSnapshot = self::decodeSnapshot($row['estimated_price_snapshot'] ?? null);
        $decodedAgreed = self::decodeSnapshot($row['agreed_price_snapshot'] ?? null);

        return new RentalBooking(
            id: (int) $row['id'],
            assetId: (int) $row['asset_id'],
            reference: (string) $row['reference'],
            arrivalDate: (string) $row['arrival_date'],
            departureDate: (string) $row['departure_date'],
            units: (int) $row['units'],
            estimatedPersons: $row['estimated_persons'] !== null ? (int) $row['estimated_persons'] : null,
            renterCategoryId: $row['renter_category_id'] !== null ? (int) $row['renter_category_id'] : null,
            renterName: $this->encryption->decrypt((string) $row['renter_name_encrypted'], self::CTX_NAME),
            renterEmail: $this->encryption->decrypt((string) $row['renter_email_encrypted'], self::CTX_EMAIL),
            renterPhone: $this->decryptOptional($row['renter_phone_encrypted'] ?? null, self::CTX_PHONE),
            renterOrganisation: $this->decryptOptional(
                $row['renter_organisation_encrypted'] ?? null,
                self::CTX_ORGANISATION
            ),
            purpose: $this->decryptOptional($row['purpose_encrypted'] ?? null, self::CTX_PURPOSE),
            renterComment: $this->decryptOptional($row['renter_comment_encrypted'] ?? null, self::CTX_COMMENT),
            status: BookingStatus::tryFrom((string) $row['status']) ?? BookingStatus::RECEIVED,
            receivedAt: DateInput::requireFromStorage((string) $row['received_at'], 'received_at'),
            finalAt: DateInput::fromStorage($row['final_at'] === null ? null : (string) $row['final_at']),
            holdUntil: DateInput::fromStorage($row['hold_until'] === null ? null : (string) $row['hold_until']),
            holdOrigin: $row['hold_origin'] !== null ? HoldOrigin::tryFrom((string) $row['hold_origin']) : null,
            estimatedPrice: $decodedSnapshot,
            estimatedTotalCents: $row['estimated_total_cents'] !== null ? (int) $row['estimated_total_cents'] : null,
            agreedPrice: $decodedAgreed,
            agreedTotalCents: isset($row['agreed_total_cents']) ? (int) $row['agreed_total_cents'] : null,
            conditionsVersion: $row['conditions_version'] !== null ? (string) $row['conditions_version'] : null,
            conditionsHash: $row['conditions_hash'] !== null ? (string) $row['conditions_hash'] : null,
            conditionsAcceptedAt: DateInput::fromStorage(
                $row['conditions_accepted_at'] === null ? null : (string) $row['conditions_accepted_at']
            ),
            privacyVersion: $row['privacy_version'] !== null ? (string) $row['privacy_version'] : null,
            privacyHash: $row['privacy_hash'] !== null ? (string) $row['privacy_hash'] : null,
            privacyAcknowledgedAt: DateInput::fromStorage(
                $row['privacy_acknowledged_at'] === null ? null : (string) $row['privacy_acknowledged_at']
            ),
            holdLapsedAt: DateInput::fromStorage(
                ($row['hold_lapsed_at'] ?? null) === null ? null : (string) $row['hold_lapsed_at']
            ),
            signedCopyReceivedAt: DateInput::fromStorage(
                ($row['signed_copy_received_at'] ?? null) === null ? null : (string) $row['signed_copy_received_at']
            )
        );
    }
}
