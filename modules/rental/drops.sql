-- Reviewed, explicit column drops for the rental module.
--
-- Core\Database\MigrationRunner never drops a column it finds in the
-- database but no longer finds in schema.sql — that is the data-loss safety
-- net. This file is the narrow, reviewed exception (ARCHITECTURE.md §10):
-- each statement runs only while the column still exists, so it is
-- idempotent and safe on every request.
--
-- Once every installation has migrated past it, delete the line.

-- The per-asset "afficher dans le menu" flag. The module now contributes
-- exactly one entry to "Notre unité" — the /locations index — because a
-- unit with six assets pushed everything else in that menu off the screen,
-- and the index page already lists them with the type, capacity and photo a
-- bare menu label cannot carry. The column has no reader left.
ALTER TABLE rental_assets DROP COLUMN show_in_menu;

-- NOT here, deliberately: `rental_assets.calendar_id`. An asset now
-- publishes onto as many calendars as it belongs on
-- (rental_asset_calendars), and the old single column no longer appears in
-- schema.sql — which means MigrationRunner leaves it alone, exactly as its
-- data-loss safety net is meant to. It stays until every installation has
-- carried its value over, which
-- RentalAssetRepository::adoptLegacyCalendarColumn() does the first time an
-- asset's calendars are read. Adding the DROP here in the same release
-- would race that backfill and silently lose whichever calendar a unit had
-- already chosen.

-- The renter tracking token's old password_hash() column. It was replaced
-- by `tracking_token_encrypted` when the module started emailing the renter
-- its decisions: a hash answers "is this the token?" and nothing else, and
-- an email has to carry the link itself (see the note in schema.sql).
--
-- Nothing carries the old values over, deliberately. A hash cannot be
-- turned back into a token by anyone, this installation included — that
-- was its whole merit. Bookings that predate the change therefore keep a
-- link that no longer opens, and the fix for one is a manager pressing
-- « Régénérer le lien de suivi », which mints a fresh token and emails it.
ALTER TABLE rental_bookings DROP COLUMN tracking_token_hash;

-- The per-booking history table (§6.15). It was the first of its kind on
-- the site; core later generalised it as `Core\Audit` (§8.66) for Camps,
-- and two implementations of one idea is one too many — with the worse of
-- the two here: values in clear, and a rule ("no personal data in a
-- summary") that only held for as long as everybody remembered it. A
-- history is precisely where a name ends up in a field nobody thought to
-- classify, so the module now records into `entity_changes`, where every
-- value is encrypted unconditionally.
--
-- Nothing carries the old rows over, deliberately: the instance this ships
-- to is a test one, and a backfill would mean decrypting nothing into
-- something and guessing which account each `actor_member_id` belonged to.
-- A booking that predates this release starts its history here.
DROP TABLE IF EXISTS rental_booking_events;

-- NOT here either, deliberately: `rental_bookings.billing_country`. The
-- billing country is now `billing_country_encrypted`, like the six other
-- billing coordinates beside it, and the old plaintext column no longer
-- appears in schema.sql — so MigrationRunner leaves it alone, which is its
-- data-loss safety net doing its job.
-- RentalBookingRepository::adoptLegacyCountryColumn() carries the values
-- over the first time a billing identity is read or written, and empties
-- each one as it goes: this is a column being ENCRYPTED, not moved, so a
-- copy that left the clear value behind would leave the defect behind too.
-- Dropping it in the same release would race that backfill and lose the
-- country of every booking that had one.

-- A manual block's quantity. A period the unit blocks now always takes the
-- whole asset, whatever its number of units (#708, IT-07): a stored count
-- would leave units bookable on a closed period the day the asset grew.
-- The site is in test: partial blocks are not carried over.
ALTER TABLE rental_blocks DROP COLUMN units;

-- The inventory states (#708, IT-17): « Non vérifié / Conforme / Problème /
-- Manquant ». The value found is the check now — a number for what is
-- counted, « oui » or « non » for what is observed — so the state said
-- twice what the value says once, and could disagree with it. Nothing is
-- carried over: a state was never a value, and the instance this ships to
-- is a test one.
ALTER TABLE rental_booking_inventory DROP COLUMN arrival_state;
ALTER TABLE rental_booking_inventory DROP COLUMN departure_state;

-- The booking reference counter. A reference is now drawn at random
-- (LOC-XXXXXX, issue #720) instead of counted, so a counter has
-- nothing left to count. A booking that already carries a sequential
-- reference keeps it; nothing is renumbered.
DROP TABLE IF EXISTS rental_reference_sequences;

-- The security deposit's own receivable, communication and deadline, and
-- the stored balance deadline (issue #927). A booking has ONE receivable
-- now — the rental price plus the security deposit, under one
-- communication — the security deposit falls due with the balance, and the
-- balance's deadline is the arrival less `balance_due_days`, read when
-- shown. The site is in test: nothing is carried over, and the reference
-- dataset is rebuilt with the single receivable.
ALTER TABLE rental_assets DROP COLUMN security_deposit_due_days;
ALTER TABLE rental_bookings DROP COLUMN security_deposit_receivable_id;
ALTER TABLE rental_bookings DROP COLUMN security_deposit_communication;
ALTER TABLE rental_bookings DROP COLUMN security_deposit_due_date;
ALTER TABLE rental_bookings DROP COLUMN balance_due_date;

-- The renter's change requests and the unit's proposals (issue #927,
-- chantier §2.2). The renter changes nothing any more: they contact the
-- unit, and a manager changes the booking — directly before the first
-- contract is sent, through a modification project and its replacement
-- contract after it (rental_booking_modifications). The site is in test:
-- nothing is carried over.
DROP TABLE IF EXISTS rental_change_requests;

-- The signature each manager countersigned contracts with (#708, IT-16).
-- A signature belongs to the ACCOUNT now, in the core
-- (`user_account_signatures`, Core\Signature, issue #926): kept from
-- « Mon compte », or given in the signature dialog for one contract alone.
-- Nothing is carried over, deliberately: the site is in test, and the
-- ticket refuses a transfer of these images — a manager who wants one
-- records it again in Mon compte. Contracts already countersigned keep the
-- page they carry.
DROP TABLE IF EXISTS rental_manager_signatures;

-- An incident's single photo (#989). An incident keeps up to five, as
-- rows of `rental_incident_photos`. The site is in test: nothing is
-- carried over, and a photo stored for the old column stays a `files`
-- row nothing points at.
ALTER TABLE rental_incidents DROP COLUMN file_id;

-- The per-person « non lus » positions of a booking's mail (#720). Unread
-- is the whole team's since #1966 (D7): rental_booking_unread_messages
-- holds one row per message nobody has read, and nothing reads or writes
-- this table any more. Ids only — nothing personal is lost with it.
DROP TABLE rental_booking_mail_reads;
