-- rental module: renting out the unit's own assets — premises, grounds,
-- tents, trailers, equipment.
--
-- ## No scout_year_id, on purpose
--
-- AGENTS.md § Database asks every member-related table to carry a
-- scout_year_id, "unless the data itself genuinely isn't scout-year-scoped
-- (e.g. calendar_events)". Nothing here is scout-year-scoped, and this is
-- the same exception, for the same reason: a rental is dated on a calendar,
-- not attached to a school year. A booking that runs from 28 August to 2
-- September straddles two scout years; forcing it into one would make the
-- other year's availability calculation wrong, and the year-transition
-- machinery would silently orphan live bookings every September. An asset
-- likewise outlives any single year. Retention is therefore driven by the
-- accounting exercise instead (see the roadmap's §6.35 and the retention
-- work in a later iteration), never by the scout year.
--
-- ## Personal data
--
-- The emergency phone number on an asset is personal data (it reaches a
-- named human), so it is a BLOB encrypted via Core\Security\
-- EncryptionService, encrypted/decrypted only in
-- Repository\RentalAssetRepository — never in a Service, Controller, or
-- journal entry (SECURITY.md §5). Everything else in this file is an id, a
-- flag, a timestamp, a money amount, or a label chosen by a chief.
--
-- Manager identity is NOT stored here as a name: rental_asset_managers
-- points at members.id and the person is resolved at render time through
-- Core\Member\MemberService, exactly as modules/groups does.

-- ---------------------------------------------------------------------
-- Assets
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS rental_assets (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    -- Free, configurable asset type (local, terrain, tente, remorque,
    -- matériel, autre). Deliberately a plain string rather than an ENUM:
    -- the roadmap calls the list "libre et configurable", and an ENUM would
    -- turn adding a type into a schema migration plus a version bump.
    -- Suggested values live in configuration, never hardcoded in PHP.
    asset_type VARCHAR(50) NOT NULL,
    name VARCHAR(150) NOT NULL,
    -- Stable public identifier, used in /locations/{slug}. Stable means it
    -- survives a rename: renaming an asset must not break a link a renter
    -- already has. Unique across assets, archived ones included, so an
    -- archived asset's slug is never silently reassigned to a new asset
    -- and made to serve someone else's content.
    slug VARCHAR(160) NOT NULL,
    -- How many people the asset can host. NULL = not applicable (a trailer
    -- has no capacity), 0 is never used to mean that.
    capacity INT UNSIGNED NULL,
    -- 1 = exclusive (one booking at a time), >1 = stock (e.g. eight tents,
    -- bookable independently). Availability treats the two identically
    -- apart from the remaining-quantity calculation.
    quantity INT UNSIGNED NOT NULL DEFAULT 1,
    -- Local time of day, as a string rather than a TIME column so "not
    -- set" is expressible without a sentinel; used by the calendar and the
    -- ICS feeds when known.
    arrival_time VARCHAR(5) NULL,
    departure_time VARCHAR(5) NULL,
    -- Personal data (SECURITY.md §5) — shown only to the renter on their
    -- own tracking page, never publicly.
    emergency_phone_encrypted BLOB NULL,
    -- Archived, never deleted, as soon as any booking references the asset:
    -- deleting it would destroy the history the accounting exercise and the
    -- retention aggregate both depend on.
    is_archived TINYINT(1) NOT NULL DEFAULT 0,
    -- Visible to the public at all. A public asset is reached from the
    -- /locations index page, which is the module's single entry in the
    -- "Notre unité" menu — there is deliberately no per-asset menu entry,
    -- so this flag alone decides public reachability.
    is_public TINYINT(1) NOT NULL DEFAULT 0,
    -- Whether the asset ever had a photo album in the gallery module (issue
    -- #1891) — set on its first photo, never reset. The album itself lives
    -- in the gallery's tables, which this module never reads; this flag is
    -- what lets a permanent deletion refuse to go ahead while the gallery is
    -- off, rather than leave photos behind that nothing points at any more.
    has_photo_album TINYINT(1) NOT NULL DEFAULT 0,

    -- ── Booking constraints (module spec, iteration 3) ───────────────
    -- What a visitor may ASK for, as opposed to whether the asset is free.
    -- The two are kept strictly apart: a day inside the notice window is
    -- free and merely too late to request, and specifications.md §22.2
    -- requires it to be shown like the past rather than like "occupé" — a
    -- visitor told a free day is taken concludes the asset is booked and
    -- gives up on it.
    -- 0 means "no limit" for each of the four numeric rules.
    -- The longest stay and the farthest arrival are NOT unlimited by
    -- default (issue #1114): with no ceiling, one anonymous request could
    -- take the whole calendar under its automatic hold. 30 nights and 548
    -- days (about eighteen months) — BookingConstraints::DEFAULT_MAX_NIGHTS
    -- and DEFAULT_MAX_HORIZON_DAYS. Both are on SchemaComparator's
    -- DEFAULT_FOLLOWING_COLUMNS, so the assets still on the old 0, which
    -- nobody chose, follow at the next migration; 0 stays a choice a
    -- manager makes by typing it.
    min_nights INT UNSIGNED NOT NULL DEFAULT 0,
    max_nights INT UNSIGNED NOT NULL DEFAULT 30,
    min_notice_days INT UNSIGNED NOT NULL DEFAULT 0,
    max_horizon_days INT UNSIGNED NOT NULL DEFAULT 548,
    -- Comma-separated ISO weekdays (1 = Monday … 7 = Sunday) a stay may
    -- start on. Empty means any day. A short, fixed-domain list of at most
    -- seven single digits — a normalised table would cost a join per
    -- calendar render for nothing.
    allowed_arrival_weekdays VARCHAR(20) NOT NULL DEFAULT '',
    -- Hard ceiling on a request, distinct from `capacity` above: capacity
    -- describes the asset, this caps what may be asked for.
    max_persons INT UNSIGNED NULL,
    -- Nights of breathing space after each stay — cleaning, a caretaker's
    -- round. Extends an occupancy AFTER its departure only; extending both
    -- ends would leave twice the configured gap between two rentals.
    buffer_nights INT UNSIGNED NOT NULL DEFAULT 0,
    -- ── Pricing (module spec §6.10) ──────────────────────────────────
    -- What the unit price is the price OF. Also decides, on its own, whether
    -- availability is counted in nights or in full days (§6.8) — the two are
    -- never configured separately, or the calendar ends up contradicting the
    -- invoice. See Pricing\BillingUnit.
    -- ── Payments (§6.19, §6.20) ──────────────────────────────────────
    -- Entirely optional, and OFF by default. The Finance module is a
    -- nullable dependency: with it disabled these columns are simply never
    -- read, and the whole module keeps working — a unit that settles its
    -- rentals by hand is a perfectly normal unit.
    payments_enabled TINYINT(1) NOT NULL DEFAULT 0,
    -- Finance's own account id, reached only through
    -- Modules\Finance\Api\FinanceAccountInterface — never by joining
    -- Finance's tables, which is why there is no foreign key here.
    finance_account_id INT UNSIGNED NULL,
    -- The Finance category its payments are booked under (issue #838),
    -- reached the same way and unconstrained for the same reason.
    finance_category_id INT UNSIGNED NULL,

    -- 'none' | 'fixed' | 'percentage'. The deposit is a THRESHOLD on the
    -- booking's single receivable, never a second receivable (§6.19): one
    -- communication for everything, and "deposit received" means
    -- amount_received >= deposit_amount.
    deposit_mode VARCHAR(20) NOT NULL DEFAULT 'none',
    deposit_amount_cents INT UNSIGNED NULL,
    deposit_percentage TINYINT UNSIGNED NULL,
    -- Days, not a fixed date: an asset's rule has to outlive any single
    -- booking. The deposit falls due this many days AFTER the first contract
    -- is sent; the balance — and the security deposit with it — this many
    -- days BEFORE the arrival (issue #927).
    deposit_due_days SMALLINT UNSIGNED NULL,
    balance_due_days SMALLINT UNSIGNED NULL,

    -- 'none' | 'fixed'. The security deposit is ADDED to the rental price
    -- in the booking's single receivable, under the same communication, and
    -- falls due with the balance (issue #927) — so it has no deadline of
    -- its own.
    security_deposit_mode VARCHAR(20) NOT NULL DEFAULT 'none',
    security_deposit_amount_cents INT UNSIGNED NULL,

    -- ── Calendar publication (§6.30) ─────────────────────────────────
    -- Occupancy is published as VIRTUAL events (§6.31): nothing is ever
    -- written to `calendar_events`, so the booking stays the single source
    -- of truth and the two can never disagree. With the `calendar` module
    -- disabled these columns are simply never read.
    calendar_publication_enabled TINYINT(1) NOT NULL DEFAULT 0,
    -- WHICH calendars is rental_asset_calendars, not a column here: a hall
    -- belongs on the unit's calendar AND on the section's that mostly uses
    -- it, and one column forced a choice nobody wanted to make.
    -- 'confirmation' | 'hold'. Publishing from the hold shows the unit its
    -- own pencilled-in dates; publishing from confirmation shows only what
    -- is actually let. Neither is right for everyone, which is why it is a
    -- choice rather than a rule.
    calendar_publish_from VARCHAR(20) NOT NULL DEFAULT 'confirmation',

    -- ── Invoicing (§6.27) ────────────────────────────────────────────
    -- **No VAT is ever computed.** Prices are what the renter pays, full
    -- stop. A unit letting a hall is not a VAT-registered business in the
    -- general case, and a module that computed VAT would be quietly wrong
    -- for almost every installation. What an invoice does carry is a
    -- configurable exemption sentence, because a Belgian invoice with no
    -- VAT on it needs to say why.
    vat_exemption_note VARCHAR(255) NULL,

    -- ── Landlord (issue #497) ────────────────────────────────────────
    -- Who lets THIS asset, when it is not the module's landlord: a hall
    -- owned by one ASBL and a meadow by another. All NULL = the module's
    -- landlord, and failing that the unit (Document\Landlord).
    landlord_name VARCHAR(255) NULL,
    landlord_address VARCHAR(500) NULL,
    landlord_enterprise_number VARCHAR(20) NULL,

    -- ── Contract (issue #977) ────────────────────────────────────────
    -- Where the asset is: annex 8.1 of the Walloon tourism code (point 4)
    -- requires a rental contract to state the address of the place let,
    -- which is not the landlord's — the hall and the ASBL owning it are
    -- often in different villages. A contract is not generated without
    -- it. Not personal data: the address of a building.
    address VARCHAR(500) NULL,
    -- How many days before the arrival the renter may still withdraw
    -- without owing anything (annex 8.1, point 8c). Days rather than a
    -- date, like the payment deadlines above: the rule outlives any single
    -- booking, and each contract prints the date it gives for its own stay.
    free_withdrawal_days SMALLINT UNSIGNED NOT NULL DEFAULT 90,

    billing_unit VARCHAR(30) NOT NULL DEFAULT 'flat_stay',
    -- Rate used when the period × category grid has no cell for the resolved
    -- pair. NULL means "not priced yet", which produces a visible warning
    -- rather than a silent zero.
    default_unit_price_cents INT UNSIGNED NULL,
    -- A floor on what renting the asset is worth. Mutually exclusive with
    -- minimum_persons — the spec says "un montant plancher OU un nombre de
    -- personnes plancher", and the service refuses to store both.
    minimum_amount_cents INT UNSIGNED NULL,
    minimum_persons INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_rental_assets_slug (slug),
    -- The public index page's own query: public, not archived, by name.
    KEY idx_rental_assets_public (is_public, is_archived, name)
    -- No index for the menu hook beyond the one above (issue #1517): its
    -- query is `findAllPublic()` — the public index page's own — and a
    -- table of a handful of rows per unit, read in full by the staff
    -- listing, gains nothing from a second one.
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Managers
-- ---------------------------------------------------------------------
-- Who may operate an asset day to day. Managers are Desk members, not
-- necessarily chiefs, and several may share one asset with identical
-- rights. "Staff d'U" is implicitly a manager of every asset and is
-- therefore NOT stored here — Service\RentalAuthorizationService resolves
-- that separately, so revoking a row can never accidentally lock the unit
-- staff out of their own assets.
--
-- ScoutMagic badges are never an ACL. This table is the only source of
-- per-asset authority besides Staff d'U membership.
-- ---------------------------------------------------------------------
-- Which calendars an asset publishes onto (§6.30)
-- ---------------------------------------------------------------------
-- A row per (asset, calendar) pair rather than a `calendar_id` column on
-- the asset: a hall is very often both the unit's business and one
-- section's, and asking a manager to pick a single calendar meant the
-- other group simply never saw it.
--
-- `calendar_id` points into the `calendar` module and is reached only
-- through its public API, so there is deliberately NO foreign key onto it
-- — a constraint would make `rental` unusable without `calendar`, which is
-- exactly the coupling §7.5 forbids. A calendar deleted on that side
-- leaves a row nothing resolves, and the provider skips it.
CREATE TABLE IF NOT EXISTS rental_asset_calendars (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    asset_id INT UNSIGNED NOT NULL,
    calendar_id INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uniq_rental_asset_calendar (asset_id, calendar_id),
    KEY idx_rental_asset_calendars_calendar (calendar_id),
    CONSTRAINT fk_rental_asset_calendars_asset
        FOREIGN KEY (asset_id) REFERENCES rental_assets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rental_asset_managers (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    asset_id INT UNSIGNED NOT NULL,
    -- members.id — the PERSISTENT identity, never member_years.id, for the
    -- same reason files.owner_member_id uses it: a manager must not lose
    -- their assets every September when a new member_years row is created.
    member_id INT UNSIGNED NOT NULL,
    -- Whether this manager's contact details are shown to the renter on
    -- their tracking page. This NEVER means "publicly visible" — no
    -- manager's name, phone or email is ever shown to the public
    -- (roadmap §6.6). It only widens the audience from "internal" to
    -- "internal + the renter of a CONFIRMED booking": anyone who fills in
    -- the public form gets a tracking page, so a mere request shows none
    -- (#1538, RentalBooking::showsRenterContacts()).
    is_renter_contact TINYINT(1) NOT NULL DEFAULT 0,
    -- Set to 0 by Service\RentalDeskImportListener when a Desk import no
    -- longer lists the member, and back to 1 if they reappear. Never
    -- deleted: the association is the record of who was responsible, and
    -- a member absent from one import (a data-entry slip, a late
    -- registration) must be able to come back without a chief having to
    -- re-grant anything. Same motive as
    -- Core\Import\MappingResolver::deactivateAllSections().
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    -- One row per (asset, member): granting twice is the same grant, and
    -- the unique key is what makes reactivation an UPDATE rather than a
    -- duplicate.
    UNIQUE KEY uniq_rental_asset_managers (asset_id, member_id),
    -- "Which assets does this member manage" — the authorization check on
    -- every managed-space request, and the "Mes locations" entry.
    KEY idx_rental_asset_managers_member (member_id, is_active),
    CONSTRAINT fk_rental_asset_managers_asset
        FOREIGN KEY (asset_id) REFERENCES rental_assets (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Pricing (module spec §6.10)
-- ---------------------------------------------------------------------
-- The engine is deliberately narrow: quantity × unit price, the quantity
-- raised to a floor if a minimum applies, plus fees. There is no rule
-- precedence, no resolution, and no rule that cancels another — which is
-- exactly why this schema has no "priority", "rank" or "condition" column
-- anywhere. Adding one would be the first step back towards a rules engine.
--
-- Money is stored in CENTS, as integers, everywhere. Never a DECIMAL and
-- never a float: a price that has to survive a snapshot, a contract and an
-- invoice unchanged cannot be subject to binary rounding.
--
-- Periods and categories are per ASSET rather than unit-wide. The spec
-- describes four configuration blocks "par bien", and a unit renting out a
-- hall and a set of tents genuinely prices them on unrelated seasons and
-- unrelated audiences. The cost is a little duplication between two assets
-- that happen to agree; the alternative couples every asset's pricing to a
-- shared list nobody can change safely.

-- First axis of the price grid.
CREATE TABLE IF NOT EXISTS rental_price_periods (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    asset_id INT UNSIGNED NOT NULL,
    label VARCHAR(100) NOT NULL,
    -- For a recurring period only the month and day matter, but a full date
    -- is stored anyway so the column type stays honest and a period can be
    -- switched between recurring and one-off without losing its dates.
    start_date DATE NOT NULL,
    end_date DATE NOT NULL,
    -- "1 July → 31 August, every year" is how a high season is really
    -- expressed; making an operator re-enter it annually is how it ends up
    -- wrong. A recurring range may wrap the new year (20 Dec → 5 Jan).
    recurs_yearly TINYINT(1) NOT NULL DEFAULT 0,
    sort_order INT NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_rental_price_periods_asset (asset_id, sort_order),
    CONSTRAINT fk_rental_price_periods_asset
        FOREIGN KEY (asset_id) REFERENCES rental_assets (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Second axis of the price grid.
CREATE TABLE IF NOT EXISTS rental_renter_categories (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    asset_id INT UNSIGNED NOT NULL,
    label VARCHAR(100) NOT NULL,
    -- Pre-selected on the public request form. A convenience, never a
    -- permission: the price is always recomputed server-side from the
    -- category actually recorded on the booking.
    is_default TINYINT(1) NOT NULL DEFAULT 0,
    sort_order INT NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_rental_renter_categories_asset (asset_id, sort_order),
    CONSTRAINT fk_rental_renter_categories_asset
        FOREIGN KEY (asset_id) REFERENCES rental_assets (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One cell of the two-axis grid. A sparse table rather than a dense matrix:
-- a missing cell falls back to the asset's default rate, so adding a
-- category does not silently price every period at zero until someone fills
-- the whole new column.
CREATE TABLE IF NOT EXISTS rental_price_grid (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    asset_id INT UNSIGNED NOT NULL,
    -- NULL means "whatever the period, this row applies" — the axis is
    -- simply not in use for this asset.
    period_id INT UNSIGNED NULL,
    category_id INT UNSIGNED NULL,
    unit_price_cents INT UNSIGNED NOT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_rental_price_grid_asset (asset_id),
    CONSTRAINT fk_rental_price_grid_asset
        FOREIGN KEY (asset_id) REFERENCES rental_assets (id) ON DELETE CASCADE,
    CONSTRAINT fk_rental_price_grid_period
        FOREIGN KEY (period_id) REFERENCES rental_price_periods (id) ON DELETE CASCADE,
    CONSTRAINT fk_rental_price_grid_category
        FOREIGN KEY (category_id) REFERENCES rental_renter_categories (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ordered list of fees. Three natures and three only (fixed / per person /
-- meter reading). The order is presentational: fees are summed, and none
-- ever modifies, caps or cancels another.
CREATE TABLE IF NOT EXISTS rental_fees (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    asset_id INT UNSIGNED NOT NULL,
    label VARCHAR(150) NOT NULL,
    -- 'fixed' | 'per_person' | 'meter'
    nature VARCHAR(20) NOT NULL,
    -- For 'meter', the price of ONE unit read (one kWh, one m³) — never an
    -- estimated total, which is why a meter fee never enters a quote.
    amount_cents INT UNSIGNED NOT NULL,
    meter_unit VARCHAR(20) NULL,
    sort_order INT NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_rental_fees_asset (asset_id, sort_order),
    CONSTRAINT fk_rental_fees_asset
        FOREIGN KEY (asset_id) REFERENCES rental_assets (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Bookings (module spec §6.13, §6.14, §6.15)
-- ---------------------------------------------------------------------
-- One aggregate covering the whole life of a rental, from a public request
-- to a closed stay. Later iterations add its lines, documents, meter
-- readings and communications, all hanging off this row.
--
-- ## Personal data
--
-- A booking is about a NON-MEMBER: someone with no account, no Desk record
-- and no other trace in this installation. Every identity column is
-- therefore a BLOB encrypted via Core\Security\EncryptionService, written
-- and read only in Repository\RentalBookingRepository — never in a Service,
-- a Controller, or a journal entry (SECURITY.md §5). The retention policy
-- that eventually deletes them lands in a later iteration; the encryption
-- is here from the first row.
--
-- ## No scout_year_id
--
-- Same exception as rental_assets, for the same reason (see the top of this
-- file): a rental is dated on a calendar, not attached to a school year.

CREATE TABLE IF NOT EXISTS rental_bookings (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    asset_id INT UNSIGNED NOT NULL,
    -- Stable, human-quotable reference in the form LOC-XXXXXX: six
    -- characters drawn at random from an alphabet without 0/O or 1/I/L, so
    -- it can be read out on the phone, a digit and a letter among them
    -- (Modules\Rental\Booking\BookingReference). Random rather than counted
    -- so that one reference does not point at its neighbours (#231) — it is
    -- harder to guess, not a secret. Drawn once at submission and never
    -- changed. It is what a renter quotes on the phone, what the contract
    -- carries, and what an inbound email's subject is matched on (§7.6) — so
    -- it must survive everything, including the booking being refused. A
    -- booking made earlier keeps its LOC-YYYY-NNNN or LOC-YYYY-XXXXXX.
    reference VARCHAR(20) NOT NULL,

    arrival_date DATE NOT NULL,
    departure_date DATE NOT NULL,
    -- How much of a countable stock this booking takes. 1 for an exclusive
    -- asset.
    units INT UNSIGNED NOT NULL DEFAULT 1,
    estimated_persons INT UNSIGNED NULL,
    renter_category_id INT UNSIGNED NULL,

    -- ── Renter identity: personal data, all encrypted ────────────────
    renter_name_encrypted BLOB NOT NULL,
    renter_email_encrypted BLOB NOT NULL,
    -- Exact-match lookup only: linking a booking to an identified visitor
    -- with the same address, and matching an inbound email's sender (§7.6).
    -- Never used to block or refuse a request.
    renter_email_blind_index CHAR(64) NOT NULL,
    renter_phone_encrypted BLOB NULL,
    renter_organisation_encrypted BLOB NULL,
    -- What the asset is wanted for, and anything else the renter wrote.
    purpose_encrypted BLOB NULL,
    renter_comment_encrypted BLOB NULL,

    -- ── Lifecycle (§6.15) ────────────────────────────────────────────
    -- 'received' | 'proposed' | 'contract_sent' | 'confirmed'
    -- | 'refused' | 'cancelled' | 'expired' | 'closed'. A row still carrying
    -- the retired 'reviewing' reads back as 'received' (#708, IT-11), and
    -- every repository filter on 'received' matches it too. Nothing writes
    -- 'info_requested' any more (#1966, D2): the rows that held it were
    -- moved back to 'received' once (Service\InfoRequestedMigration), and
    -- the value stays readable in the history.
    -- "In progress" is deliberately NOT a stored status: it is derived from
    -- the dates, so it can never disagree with the calendar.
    status VARCHAR(30) NOT NULL DEFAULT 'received',
    received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    -- When the booking reached a final state: one of the facts the
    -- retention purge reads, with the departure, `received_at`, the last
    -- history entry and the last payment — the most recent decides (#1533).
    final_at DATETIME NULL,
    -- The latest payment fact seen on the booking's receivable, written by
    -- the nightly purge before it decides (#1828): Finance purges a movement
    -- after its own, shorter retention and the purged entry carries no
    -- date, so the date has to be kept on this side or a payment would stop
    -- counting as the booking's last fact. Only ever moves forward.
    last_payment_on DATE NULL,

    -- ── Temporary hold (§6.14) ───────────────────────────────────────
    -- ONE mechanism, not two: a single deadline and a single origin
    -- ('automatic' — created by the request itself, short — or 'manager' —
    -- a deliberate option with a promised deadline). One expiry task, one
    -- availability calculation, one set of tests. Both make the period
    -- unavailable identically to the public.
    hold_until DATETIME NULL,
    hold_origin VARCHAR(20) NULL,
    -- The deadline of an AUTOMATIC hold that lapsed while the request was
    -- still waiting (#708, IT-01): the expiry task clears `hold_until`, and
    -- the booking page still has to say « les dates ne sont plus bloquées
    -- depuis le … ». Cleared as soon as a new hold is placed.
    hold_lapsed_at DATETIME NULL,
    -- The signed-in account that sent the request from the public form,
    -- null for an anonymous one (issue #1114): what the cap on automatic
    -- holds counts besides the renter's address, since an account may
    -- type a different address each time. Not a foreign key — the
    -- request outlives the account, and nothing reads it but that count.
    requested_by_account_id INT UNSIGNED NULL,
    -- What the same cap counts besides the typed address and the account
    -- (issue #1263), both written for a PUBLIC request only and both blind
    -- indexes — never an address, never an IP: the cap would otherwise never
    -- fill for a visitor who types a new address at every request.
    -- `renter_email_base_blind_index` is the address without its « +tag »
    -- (`x+1@` and `x+2@` are one), lower-cased; `request_source_blind_index`
    -- is the source of the request, an IPv6 /64 rather than an address
    -- (Core\Security\RateLimitAddress). Written only for a booking that takes
    -- an AUTOMATIC hold: null on a request that takes none (no hold
    -- configured, or no room left), on one made before this, one by a manager,
    -- or with no source known. Cleared as soon as
    -- the automatic hold ends — it lapses, is cleared, or a manager replaces
    -- it (RentalBookingRepository::clearHold(), releaseLapsedHold(),
    -- setHold()) — since the caps read them only while it runs; and in any
    -- case removed with the booking.
    renter_email_base_blind_index CHAR(64) NULL,
    request_source_blind_index CHAR(64) NULL,

    -- ── Price snapshot (§6.11) ───────────────────────────────────────
    -- The ESTIMATED price at submission, as a self-contained
    -- Pricing\PriceQuote snapshot. Never recomputed: it is the record of
    -- what the visitor was actually shown, and changing the asset's rates
    -- afterwards must not rewrite it. The AGREED price is a separate
    -- snapshot added when the manager and renter agree (later iteration) —
    -- the spec is explicit that the two must never be confused.
    estimated_price_snapshot MEDIUMTEXT NULL,
    estimated_total_cents INT UNSIGNED NULL,

    -- The AGREED price: the manager's working copy of the quote, and what
    -- the renter is actually asked to pay. Starts as a copy of the estimate
    -- the moment a manager first touches it, and from then on it is the
    -- only one that moves — the estimate above stays frozen as the record
    -- of what the visitor was shown at submission, which is the whole
    -- reason the two are separate columns rather than one.
    --
    -- Its lines are the tariff's, recomputed from the dates and the
    -- participants, plus one « Remise » line at most (#927, chantier
    -- §2.3): a manager changes the terms through a modification
    -- (rental_booking_modifications), never one line at a time.
    agreed_price_snapshot MEDIUMTEXT NULL,
    agreed_total_cents INT UNSIGNED NULL,

    -- ── Versioned acceptances (§6.13) ────────────────────────────────
    -- Two distinct tick-boxes, each recorded with the version and a hash of
    -- the exact text shown, so what was accepted can be proven later even
    -- after the text is reworded. The privacy one is NOT a consent: the
    -- processing is necessary to the booking, and calling it consent would
    -- misrepresent the legal basis.
    conditions_version VARCHAR(40) NULL,
    conditions_hash CHAR(64) NULL,
    conditions_accepted_at DATETIME NULL,
    privacy_version VARCHAR(40) NULL,
    privacy_hash CHAR(64) NULL,
    privacy_acknowledged_at DATETIME NULL,

    -- ── Payments (§6.19, §6.20) ──────────────────────────────────────
    -- ONE receivable per booking: the rental price plus the security
    -- deposit, under one structured communication (issue #927). Raised
    -- before the first contract is generated, so the contract prints it,
    -- and never deleted outside the retention purge: abandoned, it is
    -- brought to 0; settled, to the amount the final settlement keeps.
    --
    -- The id points into Finance and is reached only through its public
    -- API (Modules\Finance\Api\ExpectedReceivableInterface), so there is
    -- deliberately no foreign key: Finance may be disabled, may be enabled
    -- later, and a rental must survive either.
    rental_receivable_id INT UNSIGNED NULL,
    rental_communication VARCHAR(24) NULL,
    -- Snapshotted when the receivable is created, so the threshold cannot
    -- move under a renter who was told a figure. A percentage that changes
    -- on the asset afterwards does not rewrite what was asked.
    deposit_amount_cents INT UNSIGNED NULL,
    -- Set at the FIRST contract sent. A replacement contract moves it only
    -- when it raises the deposit beyond what came in (#2216): the deadline
    -- it states (rental_booking_modifications.deposit_due_date) applies at
    -- its countersignature, with the new amount. The balance's deadline is
    -- not stored — it is the arrival less the asset's `balance_due_days`,
    -- read when shown.
    deposit_due_date DATE NULL,

    -- The security deposit included in the receivable, snapshotted with it
    -- for the same reason as the deposit threshold.
    security_deposit_amount_cents INT UNSIGNED NULL,
    -- 'none' | 'to_receive' | 'received' | 'to_return' | 'returned'
    -- | 'partially_withheld' | 'fully_withheld'.
    security_deposit_status VARCHAR(30) NOT NULL DEFAULT 'none',
    -- The return as a manager recorded it by hand (§6.20).
    security_deposit_returned_cents INT UNSIGNED NULL,
    security_deposit_withheld_cents INT UNSIGNED NULL,
    security_deposit_returned_at DATE NULL,
    -- Why something was withheld. Written by a manager about a renter's
    -- group and their damage, so it is personal data in practice and is
    -- encrypted like every other such field.
    security_deposit_note_encrypted BLOB NULL,
    -- The amount the receivable was to be brought to — 0 after an
    -- abandon, the kept amount after a settlement — when Finance did not
    -- confirm it (#1966, D12 a), and since when. Set by
    -- RentalPaymentService::bringTo() on a failure, cleared once Finance
    -- reads that amount back; while set, the booking is on « À traiter »
    -- and its page offers « Réessayer ».
    receivable_pending_cents INT UNSIGNED NULL,
    receivable_pending_since DATETIME NULL,

    -- ── The stay (§6.21, §6.23) ──────────────────────────────────────
    -- The version counter for this booking's settlements. Forward-only,
    -- never MAX(version) over the surviving rows: a deleted v2 must not
    -- make the next settlement v2 again, since v2 may already have been
    -- sent. Same reasoning as document versions.
    settlement_last_version SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    -- Whether the inventory checklist has been copied in from the asset
    -- (§6.23). A flag rather than "are there rows?", because an asset with
    -- an empty checklist snapshots legitimately into zero rows, and
    -- re-snapshotting later would overwrite a completed inventory.
    inventory_snapshotted TINYINT(1) NOT NULL DEFAULT 0,

    -- ── Billing identity (§6.27) ─────────────────────────────────────
    -- Collected when it becomes relevant, not at the request form: an
    -- anonymous visitor asking about a weekend has no reason to type a VAT
    -- number, and asking for one up front loses requests. All of it is
    -- personal or commercially identifying data about the renter, so all of
    -- it is encrypted at rest like the rest of their identity.
    --
    -- Modelled with Peppol in mind without implementing it: the fields an
    -- e-invoice needs (legal name, address, country, enterprise and VAT
    -- numbers, a buyer reference) are all here, so adding it later is a new
    -- exporter rather than a migration.
    billing_name_encrypted BLOB NULL,
    billing_address_encrypted BLOB NULL,
    -- The country is a two-letter ISO code, so "all of it is encrypted"
    -- above was false about exactly one of the seven for a while: the
    -- column was a plain VARCHAR(2). It is not the leak the other six
    -- would be — alone it says a bill goes to Belgium and names nobody —
    -- but it describes the same place as the address beside it, and
    -- SECURITY.md §5 lists `country` among the encrypted fields of a
    -- member's address without an asterisk. A rule that tolerates one
    -- unwritten exception gets a second.
    --
    -- The old plaintext column is NOT dropped in the release that adds
    -- this one: see the note in drops.sql, and
    -- RentalBookingRepository::adoptLegacyCountryColumn(), which carries
    -- the values over and — unlike an ordinary column move — empties the
    -- source, since leaving it behind would leave the defect behind.
    billing_country_encrypted BLOB NULL,
    billing_vat_number_encrypted BLOB NULL,
    billing_enterprise_number_encrypted BLOB NULL,
    billing_email_encrypted BLOB NULL,
    billing_reference_encrypted BLOB NULL,

    -- ── The group's responsible person on site (issue #977) ──────────
    -- An adult present for the whole stay, whom the contract names with
    -- the renter (annex 8.1 of the Walloon tourism code, point 2: « le
    -- groupe local dont il est responsable »). Personal data, encrypted
    -- like the renter's own identity, entered by the renter on their
    -- tracking page or by a manager beside the billing coordinates.
    on_site_contact_name_encrypted BLOB NULL,
    on_site_contact_phone_encrypted BLOB NULL,

    -- ── Renter tracking token (§13 of the conventions) ───────────────
    -- A sensitive capability token: cryptographically random, never logged,
    -- revocable by regenerating it — and ENCRYPTED rather than hashed.
    --
    -- It was a password_hash() until the module started writing to the
    -- renter itself. A hash can only ever answer "is this the token?", and
    -- every email a manager's decision sends has to ASK a different
    -- question: "what is this booking's link?". A renter with no account
    -- has exactly one way back to their booking, and a confirmation that
    -- cannot carry it is a confirmation that tells them to go and find the
    -- acknowledgement from three weeks ago.
    --
    -- The cost is real and is the reason for this note: a hash survives a
    -- database copy, this does not — it survives a database copy taken
    -- WITHOUT the application key, which is the threat SECURITY.md §5 is
    -- written against and where every other identity column in this table
    -- already stands. Verification is a decrypt and a hash_equals(),
    -- constant-time, so nothing is guessable one character at a time.
    tracking_token_encrypted BLOB NOT NULL,

    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    UNIQUE KEY uniq_rental_bookings_reference (reference),
    -- The availability query: everything holding one asset over a window.
    KEY idx_rental_bookings_availability (asset_id, status, arrival_date, departure_date),
    -- The expiry sweep, and the "which holds are about to lapse" reminder.
    KEY idx_rental_bookings_hold (hold_until),
    -- Linking a booking to an identified visitor, and inbound-mail matching.
    KEY idx_rental_bookings_email (renter_email_blind_index),
    -- The caps on running automatic holds (#1114, #1263): by source, by
    -- address without its tag, and by asset for the anonymous.
    KEY idx_rental_bookings_hold_source (request_source_blind_index, hold_origin, hold_until),
    KEY idx_rental_bookings_hold_email_base (renter_email_base_blind_index, hold_origin, hold_until),
    CONSTRAINT fk_rental_bookings_asset
        FOREIGN KEY (asset_id) REFERENCES rental_assets (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─────────────────────────────────────────────────────────────────────
-- Manual blocks (§6.18)
-- ─────────────────────────────────────────────────────────────────────
--
-- A period a manager takes off the market: works, a unit camp, a caretaker
-- away. Deliberately its own table rather than a booking with a special
-- status — a block has no renter, no price, no lifecycle and no email, and
-- forcing it into `rental_bookings` would put a nullable renter on every
-- row and an "is this real?" check on every query that reads one.
--
-- **A block over an already-booked period must neither fail nor overwrite
-- the booking.** The two coexist: availability adds them up, and the
-- private calendar shows both. That is why nothing here references a
-- booking and why there is no exclusion constraint.
--
-- To the public it is indistinguishable from a booking, because
-- Availability\Occupancy has no discriminator to tell them apart by.
--
-- **A block always takes the whole asset**, however many units it has —
-- no quantity is stored (#708, IT-07). A stored count would leave two
-- tents bookable on a period meant to be closed the day the asset grew
-- from 10 to 12; a unit member who wants a few units makes a request like
-- any renter. Managers block and release days straight on the calendar,
-- and the days are turned back into periods (Availability\BlockDayPlanner).
CREATE TABLE IF NOT EXISTS rental_blocks (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    asset_id INT UNSIGNED NOT NULL,

    -- Same half-open/closed convention as a booking: which one applies is
    -- read off the asset's BillingUnit, never configured separately, or a
    -- block and a booking would disagree about the same two dates.
    start_date DATE NOT NULL,
    end_date DATE NOT NULL,

    -- Internal only, and never rendered publicly. Free text a manager
    -- writes for other managers ("chantier toiture"), so it is not
    -- personal data by design — but it is not encrypted either, which is
    -- exactly why the interface must keep it about the asset and never
    -- about a person.
    reason VARCHAR(255) NULL,

    created_by_member_id INT UNSIGNED NULL,
    -- The account when no member did it: a superadmin, who acts as no member (#1418).
    created_by_account_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    KEY idx_rental_blocks_window (asset_id, start_date, end_date),
    CONSTRAINT fk_rental_blocks_asset
        FOREIGN KEY (asset_id) REFERENCES rental_assets (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ─────────────────────────────────────────────────────────────────────
-- Internal comments on a booking (§6.4, §6.6)
-- ─────────────────────────────────────────────────────────────────────
--
-- What managers write to each other about a booking. **Never visible to
-- the renter**, on the tracking page or anywhere else — the tracking page
-- does not read this table at all, which is a stronger guarantee than a
-- template remembering to hide it.
--
-- Encrypted at rest even though it is staff-written: a comment about a
-- booking is, in practice, a comment about the people making it ("le
-- groupe de Mme Martin a laissé la cuisine sale"), so it carries the same
-- protection as the renter's own fields rather than a weaker one.
-- The other addresses a booking's correspondence turned out to come from.
--
-- A renter writes from work, their partner answers from home, the group's
-- secretary takes over: the booking knows one address and the sender rule
-- (§7.6, level 3) only that one. These are the « Autres adresses du
-- locataire » (#720, step 5): a manager adds or removes one on the
-- booking's Courrier page, and a filing a person or the AI decided teaches
-- the sender's address (the recipient's, for a sent message), marked as
-- learned from that message. Matched like the renter's own, for received
-- and sent mail alike. Encrypted like the renter's own
-- address, matched through the same blind index, and erased with the
-- booking.
CREATE TABLE IF NOT EXISTS rental_booking_emails (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    booking_id INT UNSIGNED NOT NULL,
    email_encrypted BLOB NOT NULL,
    email_blind_index VARCHAR(64) NOT NULL,
    -- The message whose filing taught this address (#720, step 5); NULL
    -- when a manager typed it in. « Détacher » that message forgets it.
    learned_from_message_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE INDEX idx_rental_booking_emails_unique (booking_id, email_blind_index),
    INDEX idx_rental_booking_emails_learned (booking_id, learned_from_message_id),
    INDEX idx_rental_booking_emails_blind (email_blind_index),
    CONSTRAINT fk_rental_booking_emails_booking FOREIGN KEY (booking_id) REFERENCES rental_bookings(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The renter's addresses a manager replaced (issue #2076), as a blind index
-- only: the address was perhaps a stranger's, who received the
-- acknowledgement and its signed reply address. A message from one of them
-- is filed on the booking by no rule — not by the reply address, not by the
-- thread headers — unless it has become one of the booking's addresses again.
-- Deleted with the booking.
CREATE TABLE IF NOT EXISTS rental_booking_retired_emails (
    booking_id INT UNSIGNED NOT NULL,
    email_blind_index VARCHAR(64) NOT NULL,
    retired_at DATETIME NOT NULL,
    PRIMARY KEY (booking_id, email_blind_index),
    CONSTRAINT fk_rental_booking_retired_emails_booking FOREIGN KEY (booking_id)
        REFERENCES rental_bookings(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- What a renter wrote from their tracking page (#1966, D4): « Envoyer un
-- message », plain text, 2 000 characters at most, while the tracking link
-- is valid — after a cancellation or a closure too.
--
-- The text is **encrypted** like the renter's own fields and the mail the
-- booking keeps (rental_booking_sent_emails): it is the renter writing
-- about their group. **No IP address**, no user agent: the tracking token
-- is the only thing that let it in, and the rate limit counts these rows
-- per booking (RentalThreadService::MAX_RENTER_MESSAGES_PER_HOUR), never a
-- source. Erased with the booking; no retention of its own.
CREATE TABLE IF NOT EXISTS rental_booking_renter_messages (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    booking_id INT UNSIGNED NOT NULL,
    body_encrypted BLOB NOT NULL,
    created_at DATETIME NOT NULL,
    KEY idx_rental_booking_renter_messages_booking (booking_id, created_at),
    CONSTRAINT fk_rental_booking_renter_messages_booking FOREIGN KEY (booking_id)
        REFERENCES rental_bookings (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The renter's messages nobody of the unit has read yet (#1966, D7): one
-- row per unread message, **for the whole team** — opening the booking's
-- messages reads them for everybody, « Marquer comme non lu » puts one
-- back.
--
-- Keyed by where the message lives and its id there: `page` for
-- rental_booking_renter_messages, `inbound` for a message inbound_mail
-- filed under the booking. inbound_mail's tables are never touched — its
-- Api\ contract stays as it is — so the state is stored here, on the
-- rentals' side. A row is written when the message arrives, which is why a
-- message filed before this table existed counts as read. Ids only.
CREATE TABLE IF NOT EXISTS rental_booking_unread_messages (
    booking_id INT UNSIGNED NOT NULL,
    source VARCHAR(10) NOT NULL,
    message_id INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (booking_id, source, message_id),
    CONSTRAINT fk_rental_booking_unread_messages_booking FOREIGN KEY (booking_id)
        REFERENCES rental_bookings (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- What a manager decided about one message of the thread on the renter's
-- page (#1998): 1 shown, 0 hidden, whatever the automatic rule says. No row
-- is « no decision », so every message filed before this table existed keeps
-- following the rule. For the whole team; ids only.
--
-- Keyed like the unread markers above, by booking first: a decision never
-- follows an e-mail to another booking. `source` is `page`, `inbound`, or
-- `sent` for rental_booking_sent_emails. An `inbound` row goes when the
-- message leaves the booking; `filed_at` is when the message had been filed
-- there, and the decision holds for that filing alone — one the clean-up
-- missed says nothing of a later filing. NULL for the two other sources.
CREATE TABLE IF NOT EXISTS rental_booking_message_visibility (
    booking_id INT UNSIGNED NOT NULL,
    source VARCHAR(10) NOT NULL,
    message_id INT UNSIGNED NOT NULL,
    visible TINYINT(1) NOT NULL,
    filed_at DATETIME NULL,
    decided_at DATETIME NOT NULL,
    PRIMARY KEY (booking_id, source, message_id),
    CONSTRAINT fk_rental_booking_message_visibility_booking FOREIGN KEY (booking_id)
        REFERENCES rental_bookings (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- What the site itself sent the renter about a booking (#720, step 2): the
-- other half of the « Courrier » page, which before this kept only a blind
-- fingerprint of each Message-ID (inbound_outbound_message_ids) — no
-- subject, no text, no date, and a failed send left nothing but a flash.
--
-- **One write point**: RentalBookingMailService::deliver(), which every
-- e-mail to the renter goes through, records it sent or failed.
--
-- The recipient, the subject and both bodies are **encrypted** like the
-- renter's own fields. The **tracking link is masked** before encryption:
-- it carries a credential to the renter's page, and a copy of it sitting
-- in this table would outlive a regeneration. « Renvoyer » puts the
-- booking's current link back in its place.
--
-- Attachments are **not copied**: they are documents of the booking
-- already (contract, invoice, état des lieux…), named here by id. The
-- Message-ID is kept in clear, the id the renter's reply will quote.
-- « Renvoyer » updates the row it retries rather than adding one: one
-- e-mail, that eventually went out or still did not.
-- « Écrire au locataire » (#1966, D3) is one of these e-mails, of kind
-- `rental.message`: its author is the member who wrote it (the account
-- when no member did, a superadmin's, #1418), and the words they wrote are
-- kept apart from the rendered e-mail, encrypted, for the thread of both
-- sides.
-- Erased with the booking; no retention of its own.
CREATE TABLE IF NOT EXISTS rental_booking_sent_emails (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    booking_id INT UNSIGNED NOT NULL,
    -- The e-mail template it was rendered from (`rental.acknowledgement`,
    -- `rental.decision`…): what « Renvoyer » sends again.
    kind VARCHAR(60) NOT NULL,
    recipient_encrypted BLOB NOT NULL,
    subject_encrypted BLOB NOT NULL,
    body_text_encrypted MEDIUMBLOB NOT NULL,
    body_html_encrypted MEDIUMBLOB NOT NULL,
    -- Comma-separated ids of rental_documents, empty when none.
    document_ids VARCHAR(255) NOT NULL DEFAULT '',
    message_id VARCHAR(255) NOT NULL,
    -- 'sent', 'failed', 'sending' while it is being sent (or one « Renvoyer »
    -- retries it), or 'pending' while the site's outgoing queue holds it
    -- (issue #2188): it then becomes 'sent' or 'failed' on its own.
    status VARCHAR(10) NOT NULL,
    -- The last attempt: « Renvoyer » writes it again, and so does the
    -- queue with the date a pending e-mail really left.
    sent_at DATETIME NOT NULL,
    -- Why the outgoing queue gave up on it (a DeferredMailAbandonment
    -- value: 'expired', 'suppressed'…), NULL otherwise (issue #2188).
    undelivered_reason VARCHAR(16) NULL,
    -- When the e-mail entered this log, never written again: what the hourly
    -- ceiling of « Régénérer le lien de suivi » counts (#2037). NULL for a row
    -- older than the column.
    recorded_at DATETIME NULL,
    -- « Écrire au locataire » only (#1966): who wrote it, and what.
    author_member_id INT UNSIGNED NULL,
    author_account_id INT UNSIGNED NULL,
    written_text_encrypted BLOB NULL,
    KEY idx_rental_booking_sent_emails_booking (booking_id, sent_at),
    KEY idx_rental_booking_sent_emails_message (message_id),
    CONSTRAINT fk_rental_booking_sent_emails_booking FOREIGN KEY (booking_id)
        REFERENCES rental_bookings (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rental_booking_comments (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    booking_id INT UNSIGNED NOT NULL,
    author_member_id INT UNSIGNED NULL,
    -- The account when no member did it: a superadmin, who acts as no member (#1418).
    author_account_id INT UNSIGNED NULL,
    body_encrypted BLOB NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    KEY idx_rental_booking_comments_booking (booking_id, created_at),
    CONSTRAINT fk_rental_booking_comments_booking
        FOREIGN KEY (booking_id) REFERENCES rental_bookings (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The steps of a booking a manager ticked by hand. Any step since #708
-- (IT-14), deliberately: things happen away from the site — a contract
-- accepted by e-mail, a deposit paid in cash — and the manager has to be
-- able to say so. A tick counts exactly like the site's own answer (next
-- action, « À traiter », reminders), and the site's answer wins the moment
-- it has one: a step the site verifies is no longer a hand tick. Who and
-- when, because a tick nobody can attribute is a claim nobody can check;
-- the history carries the same fact through Core\Audit.
CREATE TABLE IF NOT EXISTS rental_booking_milestone_marks (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    booking_id INT UNSIGNED NOT NULL,
    milestone_key VARCHAR(40) NOT NULL,
    marked_by_member_id INT UNSIGNED NULL,
    -- The account when no member did it: a superadmin, who acts as no member (#1418).
    marked_by_account_id INT UNSIGNED NULL,
    marked_at DATETIME NOT NULL,
    -- A payment step ticked by hand (« Acompte reçu », « Solde reçu »,
    -- « Caution reçue »): what the step still lacked when it was ticked,
    -- which everything the renter reads deducts from what is asked (#2216).
    -- NULL for any other step, and for a payment tick from before #2216,
    -- which counts the step's amount as it reads today.
    amount_cents INT NULL,

    UNIQUE KEY idx_rental_milestone_marks_unique (booking_id, milestone_key),
    CONSTRAINT fk_rental_milestone_marks_booking
        FOREIGN KEY (booking_id) REFERENCES rental_bookings (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ─────────────────────────────────────────────────────────────────────
-- Modifications of a booking (#927, chantier §2.3)
-- ─────────────────────────────────────────────────────────────────────
--
-- Every change a manager makes to a booking's dates, participants, units
-- or price, one row each — the « Historique des modifications » of the
-- booking's « Modifications » page. Two kinds, told apart by `status`:
--
-- - **before the first contract is sent**, a change is applied straight to
--   the booking and recorded here as 'applied_directly';
-- - **after it**, only through a *project*: a snapshot of the new terms
--   that changes nothing on the booking until its replacement contract is
--   countersigned — 'draft' (in preparation, editable), 'sent' (the
--   replacement contract went out, its terms frozen), then 'applied' or
--   'cancelled'.
--
-- The renter never writes here: they contact the unit, and the unit acts
-- (chantier §2.2).
--
-- **One active project per booking, guaranteed by the database.**
-- `active_booking_id` holds the booking's id while the row is 'draft' or
-- 'sent' and NULL otherwise, and carries a UNIQUE key: two managers
-- creating a project for the same booking at once cannot both succeed.
-- The chantier asks for a GENERATED column here; this schema's migration
-- tooling (Core\Database\SqlParser, SchemaComparator) has no notion of a
-- generation expression and would create it as a plain column on a fresh
-- install, silently. So it IS a plain column, written by every statement
-- that changes `status` (Repository\RentalModificationRepository) and by
-- nothing else.
--
-- **Its new dates occupy the asset while it is active**, without a
-- deadline (Availability\OccupancyProvider, carrying the booking's
-- reference), when they differ from the booking's.
CREATE TABLE IF NOT EXISTS rental_booking_modifications (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    booking_id INT UNSIGNED NOT NULL,

    -- 'draft' | 'sent' | 'applied' | 'applied_directly' | 'cancelled'.
    status VARCHAR(20) NOT NULL DEFAULT 'draft',
    -- The booking's id while the project is active, NULL otherwise (above).
    active_booking_id INT UNSIGNED NULL,

    -- ── The new terms, as a snapshot ─────────────────────────────────
    arrival_date DATE NOT NULL,
    departure_date DATE NOT NULL,
    units INT UNSIGNED NOT NULL DEFAULT 1,
    persons INT UNSIGNED NULL,
    -- The price: the tariff's lines for these dates and participants, read
    -- only, and one free « Remise » line at most — a self-contained
    -- Pricing\PriceQuote, like every other price snapshot of this module.
    price_snapshot MEDIUMTEXT NULL,
    total_cents INT UNSIGNED NULL,
    -- The discount line on its own, so the form shows what was typed.
    -- Negative or zero; a label without an amount is no discount.
    discount_label VARCHAR(100) NULL,
    discount_cents INT NULL,

    -- ── What the booking said when this was saved ────────────────────
    -- So the history reads « avant → après » long after the booking moved
    -- on. Plain values: dates, counts and amounts, nothing about a person.
    previous_arrival_date DATE NOT NULL,
    previous_departure_date DATE NOT NULL,
    previous_units INT UNSIGNED NOT NULL DEFAULT 1,
    previous_persons INT UNSIGNED NULL,
    previous_total_cents INT UNSIGNED NULL,

    -- The replacement contract generated from this snapshot, once sent.
    -- No foreign key: it points at a row of rental_documents of the same
    -- booking, which only the booking's purge removes, with this row.
    contract_document_id INT UNSIGNED NULL,
    -- The deposit's new deadline, when this contract raises the deposit
    -- beyond what came in (#2216): its send plus the asset's delay, never
    -- past the balance's date. Stated by the contract, applied to the
    -- booking at the countersignature; NULL leaves the first one standing.
    deposit_due_date DATE NULL,

    created_by_member_id INT UNSIGNED NULL,
    -- The account when no member did it: a superadmin, who acts as no member (#1418).
    created_by_account_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    sent_at DATETIME NULL,
    sent_by_member_id INT UNSIGNED NULL,
    -- The account when no member did it: a superadmin, who acts as no member (#1418).
    sent_by_account_id INT UNSIGNED NULL,
    -- Applied (countersigned, or applied directly) or cancelled: when, and
    -- by whom. NULL member on a cancellation the booking's own end caused.
    closed_at DATETIME NULL,
    closed_by_member_id INT UNSIGNED NULL,
    -- The account when no member did it: a superadmin, who acts as no member (#1418).
    closed_by_account_id INT UNSIGNED NULL,

    UNIQUE KEY uniq_rental_booking_modifications_active (active_booking_id),
    KEY idx_rental_booking_modifications_booking (booking_id, created_at),
    CONSTRAINT fk_rental_booking_modifications_booking
        FOREIGN KEY (booking_id) REFERENCES rental_bookings (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─────────────────────────────────────────────────────────────────────
-- Documents attached to a booking (§6.24, §6.25, §6.27)
-- ─────────────────────────────────────────────────────────────────────
--
-- The file itself lives in `files` and is served only through
-- `Core\File\FileAccessGuard` / `file_url()` — never from under `public/`.
-- This table is the rental-specific metadata around it: what kind of
-- document it is, which version, and the data it was generated from.
--
-- **`is_for_renter` is an EMAIL flag, not an access right** (§6.24, §6.26).
-- An external renter downloads nothing from this site: they have no
-- account, and the tracking token is not a file-access credential. The flag
-- says "this one gets attached to an email", and nothing anywhere turns it
-- into a download permission. That is why there is no new exception to
-- SECURITY.md §6 here.
--
-- **A generated document is never overwritten.** Regenerating a contract
-- produces v2 alongside v1, because v1 may already have been sent, printed
-- and signed — and a signature refers to a text, not to a file name.
CREATE TABLE IF NOT EXISTS rental_documents (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    booking_id INT UNSIGNED NOT NULL,
    file_id INT UNSIGNED NOT NULL,

    -- 'contract' | 'signed_copy' | 'signed_contract' | 'invoice'
    -- | 'supplementary_invoice' | 'inventory' | 'photo' | 'meter_reading'
    -- | 'certificate' | 'evidence' | 'unsorted' | 'other'.
    document_type VARCHAR(30) NOT NULL,
    -- 1 for the first generation of a type, 2 for the next… An uploaded
    -- document is always version 1: versioning is about regeneration.
    version SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    is_for_renter TINYINT(1) NOT NULL DEFAULT 0,

    -- Who owns the bytes behind `file_id`.
    --
    -- 'manual': this module put them there (an upload, a generated PDF),
    -- and deleting the document deletes the file with it. 'email': the row
    -- points at an inbound message's OWN attachment, by the very same
    -- `files` id the message serves it from (§8.59) — deleting the bytes
    -- here would blank the message too, so only this row goes. Same
    -- invariant, and the same wording, as camp_documents.source.
    source ENUM('manual', 'email') NOT NULL DEFAULT 'manual',

    -- The values the document was rendered from, frozen (§6.25). Without
    -- it, "why does v1 say 467,50 € when the booking says 400,00 €?" has no
    -- answer six months later. Never personal data beyond what the document
    -- itself already contains. Evidence, not state: the booking is never
    -- rebuilt from it, and the application reads back only the amounts the
    -- renter was told (what an old invoice billed, #980; what bounds a
    -- manager's search of a transfer, #2037).
    generated_snapshot MEDIUMTEXT NULL,

    -- When it was last emailed to the renter, so a manager can see whether
    -- a resend is a resend.
    sent_at DATETIME NULL,

    -- A renter's signed copy the unit refused (#708, IT-16): when, and the
    -- short reason the renter was sent, 300 characters at most. The copy
    -- stays on file — it is what the renter actually sent — but no longer
    -- counts as received, and the renter may send another.
    refused_at DATETIME NULL,
    refusal_reason VARCHAR(300) NULL,

    -- A signed copy as the manager reviews it and as it is countersigned
    -- (#1532): the renter's pages re-written with their annotations and
    -- form fields drawn in, made once — when a manager first opens it, or
    -- at the countersignature — and kept, so the bytes the manager opened
    -- are the bytes the contract signed by both parties is assembled
    -- from. `file_id` keeps the file the renter sent, untouched. The file
    -- is stored like any document of the booking (owner_type
    -- 'rental_document', the booking's managers only). NULL for a photo
    -- or scan, which is shown and assembled as it came.
    review_file_id INT UNSIGNED NULL,
    -- 1 when Ghostscript drew that review copy, annotations and fields
    -- included; 0 when this host has no Ghostscript and the pages were
    -- imported as they are, annotations and fields left out — then the
    -- manager confirms, before countersigning, the copy so shown.
    review_flattened TINYINT(1) NULL,
    -- Who drew that review copy (#1947): 'ghostscript' on the server,
    -- 'browser' when MuPDF.js flattened it in the manager's browser because
    -- Ghostscript was absent or failed, 'pages' when both failed and the
    -- manager chose to countersign the pages without their annotations
    -- (review_flattened 0, confirmed at the countersignature). NULL for a
    -- review copy made before #1947: unflattened, it is never reused — the
    -- copy is prepared again and reviewed anew. 'gs_timeout' is written no
    -- longer: rows carrying it mean review_gs_timed_out.
    review_source VARCHAR(16) NULL,
    -- 1 once Ghostscript ran out of time on this file (#1913): it is not run
    -- on it again, whoever drew the review copy since (#1995).
    review_gs_timed_out TINYINT(1) NOT NULL DEFAULT 0,

    -- A contract stops being valid the moment the booking no longer says
    -- what it says (#708, IT-20). `fingerprint` is the hash of the values a
    -- contract took — dates, people, price and its lines, the renter, the
    -- asset — taken at generation (Document\ContractFingerprint); when the
    -- booking's own hash no longer matches, the contract and every copy
    -- signed from it get `superseded_at`. They stay on file, marked, and
    -- count for nothing: a new contract must go out.
    fingerprint CHAR(64) NULL,
    superseded_at DATETIME NULL,

    -- The contract a signed copy, or a contract signed by both parties,
    -- answers (#927, chantier §2.3): copies, refusals and countersignatures
    -- belong to one contract, so a contract signed earlier never stops the
    -- copy of a replacement contract from being received.
    contract_document_id INT UNSIGNED NULL,
    -- The modification project a document belongs to — its replacement
    -- contract, the copies signed from it, the countersigned result. While
    -- the project is active, these count for nothing on the booking: the
    -- contract in force is still the one before (§2.3). No foreign key, for
    -- the same reason as rental_booking_modifications.contract_document_id.
    modification_id INT UNSIGNED NULL,

    -- What an invoice or a supplementary invoice bills (#980, chantier
    -- decision 2.8), written at its generation and never after: the validated
    -- settlement it was based on (NULL for an invoice generated before
    -- any) and the amount it brings the billing to — that settlement's
    -- kept amount, or else the agreed total. A supplementary invoice
    -- carries the difference from the last one sent, and names the
    -- invoice it completes in `supplements_document_id`. No foreign keys:
    -- the rows belong to the same booking, and only its purge removes them.
    settlement_id INT UNSIGNED NULL,
    billed_kept_cents INT NULL,
    supplements_document_id INT UNSIGNED NULL,

    created_by_member_id INT UNSIGNED NULL,
    -- The account when no member did it: a superadmin, who acts as no member (#1418).
    created_by_account_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    KEY idx_rental_documents_booking (booking_id, document_type, version),
    CONSTRAINT fk_rental_documents_booking
        FOREIGN KEY (booking_id) REFERENCES rental_bookings (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ─────────────────────────────────────────────────────────────────────
-- The previous wording of an asset's template (issue #1921)
-- ─────────────────────────────────────────────────────────────────────
--
-- ONE version per asset and document type: the text as it stood before the
-- last change. The template in force stays in `editable_contents`; this is
-- what lets the Staff d'U read what it said before.
CREATE TABLE IF NOT EXISTS rental_template_versions (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    asset_id INT UNSIGNED NOT NULL,
    document_type VARCHAR(30) NOT NULL,
    body_html MEDIUMTEXT NOT NULL,
    replaced_at DATETIME NOT NULL,
    replaced_by_member_id INT UNSIGNED NULL,
    replaced_by_account_id INT UNSIGNED NULL,

    UNIQUE KEY uniq_rental_template_versions (asset_id, document_type),
    CONSTRAINT fk_rental_template_versions_asset
        FOREIGN KEY (asset_id) REFERENCES rental_assets (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─────────────────────────────────────────────────────────────────────
-- The booking's own copy of a document template (§6.25, level 2)
-- ─────────────────────────────────────────────────────────────────────
--
-- Three levels, each frozen the moment the next is born: the ASSET's
-- template (in `editable_contents`), the BOOKING's copy (here), and the
-- PDF (a `rental_documents` row).
--
-- The copy is taken at the first generation and is editable on its own
-- afterwards. Editing the asset's template later touches **no existing
-- booking** — which is the whole reason this level exists: a template
-- reworded in March must not silently change what a renter agreed to in
-- February.
--
-- Holds the template text WITH its keywords still in place, not the
-- substituted result: the values are re-resolved at every generation, so a
-- corrected head count reaches v2 without anybody re-editing prose.
CREATE TABLE IF NOT EXISTS rental_booking_document_texts (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    booking_id INT UNSIGNED NOT NULL,
    document_type VARCHAR(30) NOT NULL,
    body_html MEDIUMTEXT NOT NULL,

    -- The highest version ever handed out for this booking and type — a
    -- forward-only counter, never `MAX(version)` over the surviving
    -- documents. Deleting v2 must not make the next generation v2 again:
    -- v2 may already have been emailed, and two different PDFs under one
    -- version number is exactly the confusion versioning exists to
    -- prevent.
    last_version SMALLINT UNSIGNED NOT NULL DEFAULT 0,

    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    UNIQUE KEY uniq_rental_booking_document_text (booking_id, document_type),
    CONSTRAINT fk_rental_booking_document_texts_booking
        FOREIGN KEY (booking_id) REFERENCES rental_bookings (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─────────────────────────────────────────────────────────────────────
-- Meters (§6.22)
-- ─────────────────────────────────────────────────────────────────────
--
-- What can be read on an asset — electricity, gas, water, anything else.
-- Each one points at the `meter`-nature fee that prices it, which is the
-- fee iteration 2 already refused to put in a quote because its amount is
-- not merely unknown before the stay, it is unknowable.
CREATE TABLE IF NOT EXISTS rental_meters (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    asset_id INT UNSIGNED NOT NULL,
    label VARCHAR(120) NOT NULL,
    -- 'electricity' | 'gas' | 'water' | 'other'. Presentation only: the
    -- arithmetic is identical for all of them, and inventing a kind-specific
    -- calculation is how a module ends up unable to meter something nobody
    -- thought of.
    meter_kind VARCHAR(20) NOT NULL DEFAULT 'other',
    -- "kWh", "m³". Shown beside every reading so a number is never naked.
    unit VARCHAR(20) NOT NULL DEFAULT '',
    -- The `meter` fee that prices a unit read. Null means "read it, but do
    -- not bill it" — a legitimate choice for a meter kept for evidence.
    fee_id INT UNSIGNED NULL,
    sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    KEY idx_rental_meters_asset (asset_id, sort_order),
    CONSTRAINT fk_rental_meters_asset
        FOREIGN KEY (asset_id) REFERENCES rental_assets (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ─────────────────────────────────────────────────────────────────────
-- Meter readings (§6.22)
-- ─────────────────────────────────────────────────────────────────────
--
-- **Stored in thousandths of a unit, as an integer.** A meter index is not
-- money, but it has money's problem: 1234.567 kWh in a float, differenced
-- against another float and multiplied by a unit price, is how a bill ends
-- up a cent off in a way nobody can reproduce. Integers make the
-- subtraction exact, and the one rounding that does happen is the final
-- multiplication into cents, where it belongs.
CREATE TABLE IF NOT EXISTS rental_meter_readings (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    booking_id INT UNSIGNED NOT NULL,
    meter_id INT UNSIGNED NOT NULL,
    -- 'arrival' | 'departure'. One of each per meter and booking: a second
    -- arrival reading is a correction, and corrections replace rather than
    -- accumulate, or consumption becomes a guess about which pair to use.
    phase VARCHAR(20) NOT NULL,
    value_milli BIGINT NOT NULL,
    read_at DATETIME NOT NULL,
    -- Optional photo of the dial, one per reading: normalised by
    -- Core\Image\PhotoNormalizer (no EXIF, no GPS), stored through
    -- UploadHandler and served only through FileAccessGuard, like every
    -- other rental file. Replacing or removing it deletes the old file;
    -- the retention purge deletes it with the booking (#989).
    file_id INT UNSIGNED NULL,
    -- Free text about the READING — "compteur difficile à lire", "cadran
    -- remplacé". Same rule as `rental_blocks.reason`: it is about a device,
    -- never about a person, which is why it is not encrypted and why the
    -- interface must keep it that way.
    comment VARCHAR(255) NULL,
    recorded_by_member_id INT UNSIGNED NULL,
    -- The account when no member did it: a superadmin, who acts as no member (#1418).
    recorded_by_account_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    UNIQUE KEY uniq_rental_meter_reading (booking_id, meter_id, phase),
    CONSTRAINT fk_rental_meter_readings_booking
        FOREIGN KEY (booking_id) REFERENCES rental_bookings (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ─────────────────────────────────────────────────────────────────────
-- Inventory checklist: the asset's template (§6.23)
-- ─────────────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS rental_inventory_items (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    asset_id INT UNSIGNED NOT NULL,
    label VARCHAR(160) NOT NULL,
    -- 'quantity' (counted, with `expected_count` ≥ 1) | 'yes_no' (observed,
    -- the label written as what must be true, no count) — #708, IT-10.
    kind VARCHAR(20) NOT NULL DEFAULT 'quantity',
    expected_count SMALLINT UNSIGNED NULL DEFAULT 1,
    sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    KEY idx_rental_inventory_items_asset (asset_id, sort_order),
    CONSTRAINT fk_rental_inventory_items_asset
        FOREIGN KEY (asset_id) REFERENCES rental_assets (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ─────────────────────────────────────────────────────────────────────
-- Inventory checklist: the booking's snapshot (§6.23)
-- ─────────────────────────────────────────────────────────────────────
--
-- **Copied into the booking at confirmation**, label and all. Editing the
-- asset's checklist afterwards must not change an inventory somebody
-- already signed off: an item renamed from "chaises" to "chaises (x40)" in
-- June would otherwise silently rewrite what was checked in March, and an
-- item deleted would erase a finding.
--
-- One row per item and booking, carrying BOTH phases: an arrival and a
-- departure state are two observations of the same thing, and splitting
-- them across rows makes "what changed during the stay?" a join.
CREATE TABLE IF NOT EXISTS rental_booking_inventory (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    booking_id INT UNSIGNED NOT NULL,
    -- The label AS IT WAS at confirmation, not a reference to the template.
    label VARCHAR(160) NOT NULL,
    -- The sort and the expected count, copied with the label (#708,
    -- IT-10). Rows frozen before they existed read as a quantity with no
    -- count, and say nothing about what was expected.
    kind VARCHAR(20) NOT NULL DEFAULT 'quantity',
    expected_count SMALLINT UNSIGNED NULL,
    sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,

    -- What was found, at arrival and at departure (#708, IT-17): a number
    -- for a quantity, 'yes' or 'no' for a yes/no item. The value IS the
    -- check: NULL is "nobody looked", never "fine" — which is why nothing
    -- is ever pre-filled. A shortage reads in the number, a « non » in the
    -- answer, a problem in the note beside it.
    arrival_value VARCHAR(20) NULL,
    departure_value VARCHAR(20) NULL,
    arrival_note VARCHAR(255) NULL,
    departure_note VARCHAR(255) NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    KEY idx_rental_booking_inventory (booking_id, sort_order),
    CONSTRAINT fk_rental_booking_inventory_booking
        FOREIGN KEY (booking_id) REFERENCES rental_bookings (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- rental_inventory_validations: an inventory validated, phase by phase
-- (#708, IT-17). Validating produces the PDF the renter is sent, and from
-- that moment the phase is frozen — it is what they hold. One row per
-- phase, which the unique key enforces: two managers pressing « Valider »
-- at once produce one PDF, not two. Since #989 (lot E) it is signed on the
-- spot: by the manager's account, and by the renter unless they were
-- absent or refused — which is all this row says about them.
CREATE TABLE IF NOT EXISTS rental_inventory_validations (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    booking_id INT UNSIGNED NOT NULL,
    -- 'arrival' | 'departure'
    phase VARCHAR(20) NOT NULL,
    validated_at DATETIME NOT NULL,
    validated_by_member_id INT UNSIGNED NULL,
    -- The account that signed it, the session's (#989, lot E): whose
    -- signature is on the PDF, never a value the form carried.
    validated_by_account_id INT UNSIGNED NULL,
    -- What the renter did (#989, lot E, Stay\RenterSigning): 'on_site'
    -- (signed on the manager's phone), 'absent', 'refused' or 'paper'
    -- (both signed the printed sheet by hand, lot F). Nothing of
    -- their signature is kept here — neither the name they typed nor the
    -- drawing: the PDF is the only place either exists.
    renter_signing VARCHAR(20) NOT NULL,
    -- The PDF filed in rental_documents (DocumentType::INVENTORY).
    document_id INT UNSIGNED NULL,
    -- SHA-256 of that PDF as filed and sent (hash_file), 64 lowercase hex:
    -- what proves later which bytes the two parties signed. Not
    -- rental_documents.fingerprint, which is a contract's terms.
    document_sha256 CHAR(64) NULL,
    -- Signed on paper (#989, lot F, renter_signing 'paper'): the photo of
    -- the printed sheet both parties signed by hand, filed in
    -- rental_documents (DocumentType::PHOTO, not for the renter — it is
    -- printed in the PDF). NULL for any other signing.
    paper_sheet_document_id INT UNSIGNED NULL,
    -- How much was walked (#989, lot G, Stay\InventoryScope): 'full' (the
    -- booking's checklist and meters) or 'minimal' (an asset keeping
    -- neither: one statement and, at the departure, the incidents).
    scope VARCHAR(20) NOT NULL DEFAULT 'full',
    -- A minimal inventory's free remark (#989, lot G), encrypted under its
    -- own context: written by a manager about the renter's stay, it gets
    -- the incidents' protection. NULL when the fixed sentence was used.
    remark_encrypted BLOB NULL,
    UNIQUE KEY uq_rental_inventory_validations (booking_id, phase),
    CONSTRAINT fk_rental_inventory_validations_booking
        FOREIGN KEY (booking_id) REFERENCES rental_bookings (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ─────────────────────────────────────────────────────────────────────
-- Incidents and damage (§6.23)
-- ─────────────────────────────────────────────────────────────────────
--
-- **The financial decision stays human.** Nothing in this module ever
-- turns a damage into a charge on its own: a manager proposes an amount,
-- and a manager decides whether it is billed or waived, or keeps it under
-- assessment. An automatic scale would be wrong about the one case that
-- matters — the group that broke something and immediately said so.
CREATE TABLE IF NOT EXISTS rental_incidents (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    booking_id INT UNSIGNED NOT NULL,

    -- Written by a manager about what a renter's group did, so it is
    -- personal data in practice and carries the same protection as the
    -- renter's own fields (SECURITY.md §5).
    description_encrypted BLOB NOT NULL,
    proposed_amount_cents INT UNSIGNED NULL,

    -- 'pending' | 'charge' | 'waive' (#980). `pending` is a real state,
    -- not a placeholder: an assessment in progress must never leak to the
    -- renter's page (§6.26), and it is the flag that keeps it off. The
    -- retired 'withhold' kept the same money as 'charge', capped at the
    -- deposit; Service\IncidentDecisionMigration converts it once.
    decision VARCHAR(20) NOT NULL DEFAULT 'pending',
    decided_amount_cents INT UNSIGNED NULL,
    decided_at DATETIME NULL,
    decided_by_member_id INT UNSIGNED NULL,
    -- The account when no member did it: a superadmin, who acts as no member (#1418).
    decided_by_account_id INT UNSIGNED NULL,

    -- What an assessment waits for (« En attente de… » : a quote, an
    -- expert, the renter's insurer), its reference (an insurer's file
    -- number), and why a damage is not billed. Written about a renter's
    -- group like the description, so encrypted like it. The last one is
    -- internal and never reaches the renter's page.
    awaiting_encrypted BLOB NULL,
    reference_encrypted BLOB NULL,
    waive_reason_encrypted BLOB NULL,

    -- The photos are rows of rental_incident_photos (#989), up to five.
    created_by_member_id INT UNSIGNED NULL,
    -- The account when no member did it: a superadmin, who acts as no member (#1418).
    created_by_account_id INT UNSIGNED NULL,
    -- When the damage was observed: the date the departure PDF prints.
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    KEY idx_rental_incidents_booking (booking_id, created_at),
    CONSTRAINT fk_rental_incidents_booking
        FOREIGN KEY (booking_id) REFERENCES rental_bookings (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The photos of an incident (#989): an overall view, then a close-up —
-- up to five (`RentalStayService::MAX_INCIDENT_PHOTOS`), added and removed
-- until the departure inventory is validated, and frozen with it.
--
-- Each `file_id` is a JPEG `Core\Image\PhotoNormalizer` produced — 2 400 px
-- at most, no EXIF and no GPS position — stored through UploadHandler with
-- `owner_type = 'rental_document'` and the booking as owner, so it is
-- served only through FileAccessGuard to the asset's managers. Its
-- thumbnail is the `thumb` derivative beside it. Neither cascades from
-- here: removing a photo and the retention purge delete the file
-- themselves (`files` is outside this module).
--
-- `booking_id` is redundant with the incident's on purpose: a write is
-- refused by the departure validation of THIS booking, read in the same
-- statement, and the purge finds the files without a join.
--
-- `position` orders the photos as they were added; the unique key makes
-- two simultaneous additions collide rather than both pass the limit.
CREATE TABLE IF NOT EXISTS rental_incident_photos (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    incident_id INT UNSIGNED NOT NULL,
    booking_id INT UNSIGNED NOT NULL,
    file_id INT UNSIGNED NOT NULL,
    position SMALLINT UNSIGNED NOT NULL,
    created_by_member_id INT UNSIGNED NULL,
    -- The account when no member did it: a superadmin, who acts as no member (#1418).
    created_by_account_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    UNIQUE KEY uq_rental_incident_photos_position (incident_id, position),
    KEY idx_rental_incident_photos_booking (booking_id),
    CONSTRAINT fk_rental_incident_photos_incident
        FOREIGN KEY (incident_id) REFERENCES rental_incidents (id) ON DELETE CASCADE,
    CONSTRAINT fk_rental_incident_photos_booking
        FOREIGN KEY (booking_id) REFERENCES rental_bookings (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ─────────────────────────────────────────────────────────────────────
-- The final settlement (§6.21)
-- ─────────────────────────────────────────────────────────────────────
--
-- **Its own lines and its own snapshot**, deliberately separate from the
-- agreed price. The spec is explicit: a settlement must never silently
-- modify the agreed price. The two answer different questions — "what did
-- we agree?" and "what does it come to now that the stay has happened?" —
-- and a module that let the second overwrite the first would lose the
-- evidence for every dispute it exists to settle.
--
-- **Versioned, and a validated version is immutable.** Changing a
-- settlement after validation produces a new version beside it, exactly
-- like a contract: v1 may already have been sent, and "modification après
-- validation est historisée" is the requirement.
CREATE TABLE IF NOT EXISTS rental_settlements (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    booking_id INT UNSIGNED NOT NULL,
    version SMALLINT UNSIGNED NOT NULL DEFAULT 1,

    -- The head count that ACTUALLY turned up, which is what per-person
    -- charges are recomputed on. Distinct from the booking's estimate,
    -- which stays as the record of what was announced.
    final_persons INT UNSIGNED NULL,

    -- The settlement's own lines, self-contained like every other snapshot
    -- in this module: base, meters read, extra fees, damage. Never a
    -- reference to live configuration.
    lines_snapshot MEDIUMTEXT NULL,
    total_cents INT NOT NULL DEFAULT 0,
    already_paid_cents INT NOT NULL DEFAULT 0,
    -- May be NEGATIVE: an overpayment is a real outcome and hiding it
    -- behind a floor of zero is how a refund nobody knows about happens.
    balance_cents INT NOT NULL DEFAULT 0,

    -- What the deposit covers of the kept amount, and what of it goes back
    -- (#980): derived from the money at validation, the refund owed coming
    -- first out of the deposit (SettlementCalculator::
    -- securityDepositAtSettlement()).
    security_deposit_withheld_cents INT UNSIGNED NULL,
    security_deposit_return_cents INT UNSIGNED NULL,
    -- What the unit keeps: the total. NULL on a version recorded before
    -- #980, whose kept amount is the total plus its withholding — a
    -- validated version never changes meaning (Stay\Settlement::keptCents()).
    kept_cents INT NULL,
    -- The SHA-256 of the incidents this version was computed from: each
    -- one's id, state and charged amount (Stay\IncidentBasis). A version
    -- validates only while it still matches them (#980); NULL on a version
    -- recorded before, which has nothing to compare.
    incident_basis_hash CHAR(64) NULL,
    -- A version written by « Clôturer avec un solde non recouvré » (#980):
    -- what the unit gave up recovering (its « Montant non recouvré » line,
    -- positive here), when, and why. The reason is written by a manager
    -- about a renter's debt, so it is encrypted, and never shown to them.
    unrecovered_cents INT UNSIGNED NULL,
    unrecovered_reason_encrypted BLOB NULL,
    unrecovered_at DATETIME NULL,

    is_validated TINYINT(1) NOT NULL DEFAULT 0,
    validated_at DATETIME NULL,
    validated_by_member_id INT UNSIGNED NULL,
    -- The account when no member did it: a superadmin, who acts as no member (#1418).
    validated_by_account_id INT UNSIGNED NULL,
    created_by_member_id INT UNSIGNED NULL,
    -- The account when no member did it: a superadmin, who acts as no member (#1418).
    created_by_account_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    KEY idx_rental_settlements_booking (booking_id, version),
    CONSTRAINT fk_rental_settlements_booking
        FOREIGN KEY (booking_id) REFERENCES rental_bookings (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- rental_compliance_items: the asset's paperwork register (§6.33).
--
-- **A neutral register, not a compliance check.** The module knows no
-- regulation, computes no compliance state and passes no judgement — it
-- remembers what expires and says so in time. Every entry is a free-text
-- label the unit chose, because the rules differ by commune, by federation
-- and by year, and hardcoding any of them would be wrong somewhere and
-- stale everywhere else.
--
-- The suggested labels shown at creation live in a module setting, never in
-- this schema and never in the code: a label that changes must not require a
-- software update.
CREATE TABLE IF NOT EXISTS rental_compliance_items (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    asset_id INT UNSIGNED NOT NULL,
    -- Free text, chosen by the unit. Not an enum, deliberately.
    label VARCHAR(200) NOT NULL,
    -- The document itself, when there is one. Optional: a register entry
    -- that only records "the commune's authorisation runs out in March" is
    -- worth having before anybody scans anything.
    file_id INT UNSIGNED NULL,
    -- Optional too: some paperwork simply does not expire.
    expires_on DATE NULL,
    -- About the asset and its paperwork, never about a person — so plain
    -- text, like rental_blocks.reason, and the same responsibility on the
    -- interface to keep it that way.
    remark TEXT NULL,
    -- The last date a reminder went out for this entry, so a daily task
    -- does not send the same warning every morning for a month.
    reminded_on DATE NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_rental_compliance_asset (asset_id),
    KEY idx_rental_compliance_expiry (expires_on),
    CONSTRAINT fk_rental_compliance_asset FOREIGN KEY (asset_id) REFERENCES rental_assets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- rental_reminders_sent: what has already been said, and when (§6.29).
--
-- A reminder task runs daily and asks the same questions every morning
-- ("is the deposit still unpaid?"). Without this table the answer would be
-- yes every morning for a month, and the unit would learn to ignore the
-- whole channel — which is worse than not reminding at all.
--
-- Keyed by the thing reminded about plus the reminder's own key, so the
-- same booking can carry an unpaid-deposit reminder and a missing-contract
-- one without either suppressing the other.
CREATE TABLE IF NOT EXISTS rental_reminders_sent (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    -- 'booking' | 'compliance'. Not a foreign key: a reminder about a
    -- booking that was later deleted is history, and losing it would let
    -- the same reminder fire again if the id were reused.
    subject_type VARCHAR(20) NOT NULL,
    subject_id INT UNSIGNED NOT NULL,
    reminder_key VARCHAR(50) NOT NULL,
    sent_on DATE NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY idx_rental_reminder_once (subject_type, subject_id, reminder_key),
    KEY idx_rental_reminder_sent_on (sent_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- rental_asset_reminders: what one asset changed about its reminders (§6.29).
--
-- **Only the differences.** Twelve reminders times every asset would be a
-- table a unit never edits and a migration has to keep in step with the
-- enum; a row exists here because somebody changed something, and its
-- absence is "whatever the unit's default says". `Reminder\ReminderSchedule`
-- is the one place that resolution lives.
--
-- `delay_days` is nullable for the same reason the form leaves the field
-- empty: NULL is "take the unit's default", never "never". Switching a
-- reminder off is `is_active`, because a remorque has neither an inventory
-- nor a security deposit and those reminders on it are guaranteed noise —
-- and because folding "off" into an empty number field is how 0 and never
-- end up one typo apart.
--
-- `reminder_key` is a Reminder\ReminderKind value, kept as text rather than
-- an ENUM so adding a reminder is a code change and not a migration.
CREATE TABLE IF NOT EXISTS rental_asset_reminders (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    asset_id INT UNSIGNED NOT NULL,
    reminder_key VARCHAR(50) NOT NULL,
    delay_days SMALLINT UNSIGNED NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY idx_rental_asset_reminder (asset_id, reminder_key),
    CONSTRAINT fk_rental_asset_reminder_asset FOREIGN KEY (asset_id)
        REFERENCES rental_assets (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- rental_booking_aggregates: what survives a purge (§6.35).
--
-- **One anonymous row per booking, and nothing that can be tied back to a
-- person.** No booking id, no reference, no token, no file, no name — the
-- asset, the month, the number of days and the amount, which is exactly
-- what the overview's three figures need and nothing more.
--
-- It exists because the alternative is worse in both directions: keeping
-- the booking forever to keep the statistics, or letting the year's revenue
-- drop to zero on the morning the purge runs. The aggregate is written when
-- the booking is purged, not before, so a live booking is never counted
-- twice (§6.34 reads both sources).
--
-- Deliberately carries no foreign key to rental_bookings: the row it
-- describes is gone by the time this one matters.
CREATE TABLE IF NOT EXISTS rental_booking_aggregates (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    asset_id INT UNSIGNED NOT NULL,
    -- 'YYYY-MM' of the arrival. A month rather than a date: a date plus an
    -- asset plus an amount is close enough to a fingerprint of one letting
    -- to be worth blunting, and no statistic here needs the day.
    stay_month CHAR(7) NOT NULL,
    -- Days occupied, so §6.34's "days let this year" survives the purge.
    occupied_days SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    -- The agreed price in cents, security deposit excluded — a deposit is
    -- not revenue, it is somebody else's money held briefly.
    amount_cents INT UNSIGNED NOT NULL DEFAULT 0,
    -- Which accounting year this fell in, so a purge and a statistic agree
    -- on what "this year" means.
    scout_year_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_rental_aggregate_asset_month (asset_id, stay_month),
    KEY idx_rental_aggregate_year (scout_year_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- rental_conditions_versions: every wording of an asset's conditions that
-- was ever in force, kept unchanged (issue #494).
--
-- The text itself lives in ONE editable entry (`rental_asset_{id}_conditions`,
-- Modules\Rental\Document\AssetConditions) that a manager rewrites — so a
-- booking's `conditions_hash` used to prove nothing the first time somebody
-- edited it: the text it hashed was gone. Each version here is written once
-- and never updated, and a booking points at one through `conditions_version`
-- (the first twelve characters of the hash, exactly as it always has been, so
-- bookings older than this table reach the right version without their own
-- rows being migrated).
--
-- Unique on (asset, hash): the same text saved twice is one version, however
-- many managers press « Enregistrer » and however many visitors open the page
-- at once — the loser of that race reads the winner's row back.
CREATE TABLE IF NOT EXISTS rental_conditions_versions (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    asset_id INT UNSIGNED NOT NULL,
    version CHAR(12) NOT NULL,
    text_hash CHAR(64) NOT NULL,
    body_html MEDIUMTEXT NOT NULL,
    -- From PHP's clock, like every date the module shows: the page says
    -- « en vigueur depuis le … » from this column.
    created_at DATETIME NOT NULL,
    -- Null for the shipped standard text and for a version archived on
    -- first read rather than on a save.
    created_by_user_account_id INT UNSIGNED NULL,
    UNIQUE KEY uq_rental_conditions_versions_hash (asset_id, text_hash),
    KEY idx_rental_conditions_versions_version (asset_id, version),
    CONSTRAINT fk_rental_conditions_versions_asset
        FOREIGN KEY (asset_id) REFERENCES rental_assets (id) ON DELETE CASCADE,
    CONSTRAINT fk_rental_conditions_versions_author
        FOREIGN KEY (created_by_user_account_id) REFERENCES user_accounts (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

