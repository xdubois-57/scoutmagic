-- presences module
--
-- One row per (calendar event, animé). NOTHING IS CREATED IN ADVANCE: a
-- sheet does not exist until somebody opens it and taps a state, and an
-- animé with no row is « non renseigné ». That is what keeps the table
-- proportional to what was actually recorded rather than to
-- animés × évènements, and what makes « nobody took attendance that
-- evening » and « everybody was absent » two different, readable facts.
--
-- WHY THERE IS NO scout_year_id HERE. AGENTS.md § Database asks for one on
-- every member-related table, and names the exception this row falls under:
-- data that carries its own date and is not scoped to a school year the way
-- a member's function is. A presence hangs off a `calendar_events` row,
-- which has no scout_year_id either for exactly the same reason — and every
-- reader here starts from the events of one section over one year window
-- (Modules\Calendar\Api\SectionEventLookupInterface), then reads the rows
-- for those event ids. A denormalised year column would be a second,
-- derived answer to a question the event already answers, free to drift the
-- day an evening is moved across 1 September.
--
-- WHY member_id AND NOT member_year_id. The link points at the persistent
-- identity, same rule and same reason as `files.owner_member_id`
-- (ARCHITECTURE.md §4): losing an animé's attendance history every
-- September would be a bug, not a reset. The list of animés a sheet OFFERS
-- still comes from the section's composition at the effective scout year —
-- that is a live read, never a snapshot frozen when the event was created.
--
-- WHY calendar_event_id CARRIES NO FOREIGN KEY. It points into another
-- module's table, which AGENTS.md § Database forbids outright: the whole
-- schema is migrated in one pass, core first then modules alphabetically,
-- so `calendar` sorting before `presences` is a coincidence of the two
-- names rather than a guarantee, and on a fresh install neither table
-- exists yet. A row pointing at an event that resolves to nothing degrades
-- to « no such sheet », which is also what a deleted event should look
-- like.
CREATE TABLE IF NOT EXISTS presences_records (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    calendar_event_id INT UNSIGNED NOT NULL,
    member_id INT UNSIGNED NOT NULL,
    -- The fourth state, « non renseigné », is normally the ABSENCE of a
    -- row. It is spelled here too because a row can outlive the state that
    -- created it: an animateur who taps « Non renseigné » to undo a
    -- mistake, or who writes a comment about somebody they have not
    -- pointed yet, both need a row that says « rien de décidé ». A row
    -- that ends up carrying neither a state nor a comment is deleted
    -- rather than kept as 'unset' (Repository\PresenceRepository::save()).
    status ENUM('present', 'excused', 'absent', 'unset') NOT NULL DEFAULT 'unset',
    -- « Malade », « chez son père ce week-end », « parents en instance » —
    -- free text about a minor, written by the staff. Encrypted at rest and
    -- decrypted in the Repository only (SECURITY.md §5), never journaled,
    -- never in an error message, and never shown to the family.
    comment_encrypted BLOB NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    -- No "ON UPDATE CURRENT_TIMESTAMP": the migration system's
    -- ColumnDefinition does not model that clause and would silently drop
    -- it from the generated DDL. Written explicitly by the repository,
    -- same precedent as calendar_events.updated_at.
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_by INT UNSIGNED NULL,
    -- One row per (event, animé): the sheet is a set of decisions, not a
    -- log of taps. Every write is an upsert against this pair.
    UNIQUE INDEX idx_presences_event_member (calendar_event_id, member_id),
    -- The animé's own page and the export read by member across a whole
    -- year's events; without this index that is a table scan per animé.
    INDEX idx_presences_member (member_id),
    CONSTRAINT fk_presences_member FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE CASCADE,
    CONSTRAINT fk_presences_updated_by FOREIGN KEY (updated_by) REFERENCES user_accounts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The short codes an evening is reached by from somebody's own agenda.
-- One row per (event, kind), created the first time a feed needs it and
-- REUSED for ever after: an agenda refreshes every few hours, so minting
-- a code per read would fill `short_urls` with thousands of rows and
-- change the link in somebody's calendar on every sync.
--
-- `kind` says where the code leads: 'sheet' is the attendance sheet, in
-- an animateur's agenda (IT-05); 'family' is the page where a family
-- says a child will be absent, in a parent's agenda (#1713, D13). The
-- column arrived after the table: an installed site's rows were all
-- sheet links, and the DEFAULT is what makes them read as such.
--
-- The code itself lives in core's `short_urls` (which owns the resolution
-- of /s/{code}); this table only ties one of those codes to one event.
-- No foreign key either way: `calendar_event_id` points into another
-- module's table, which AGENTS.md § Database forbids, and the code is a
-- string that resolves or does not.
--
-- **The short link is not a protection.** `/s/{code}` is a public route:
-- it abbreviates, it defends nothing. What refuses a visitor who does not
-- staff the section is the page behind it — a check that is needed anyway,
-- since a link can be forwarded. Two independent barriers, neither of
-- which rests on the code staying secret.
CREATE TABLE IF NOT EXISTS presences_event_links (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    calendar_event_id INT UNSIGNED NOT NULL,
    short_code VARCHAR(16) NOT NULL,
    kind ENUM('sheet', 'family') NOT NULL DEFAULT 'sheet',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    -- One code per (event, kind), and the arbiter of the race between two
    -- agendas refreshing in the same second. It replaced a UNIQUE index
    -- on the event alone, `idx_presences_link_event`, under a new name
    -- because indexes are matched by name only; the old one is dropped
    -- by `drops.sql`, since left in place it would refuse an evening's
    -- second code.
    UNIQUE INDEX idx_presences_link_event_kind (calendar_event_id, kind),
    UNIQUE INDEX idx_presences_link_code (short_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- What a FAMILY said about one meeting (issue #1713): « absent, excusé »,
-- and a short word for the staff. One row per (event, animé), created the
-- first time a parent touches either and deleted again when both are
-- taken back — the same « no row means nothing said » rule as above.
--
-- WHY A SEPARATE TABLE AND NOT TWO MORE COLUMNS ON presences_records. The
-- two rows are written by different people, under different rights, and
-- read by different people: what the staff pointed and wrote stays the
-- staff's and is never shown to the family, while everything here is the
-- family's own word. Keeping them apart is what makes « the family never
-- sees the staff's comment » a property of the schema rather than of every
-- query that would otherwise have to leave a column out. The sheet shows
-- an EFFECTIVE state computed from both (the staff's pointing wins).
--
-- The excuse and the word each keep their own author and date: two
-- parents can each change either, and the screen says who did it last.
-- `excused_by` / `comment_by` point at the account, set to NULL when the
-- account goes — the excuse stays, its author becomes unknown.
--
-- No foreign key on calendar_event_id, for the reason given above
-- presences_records; the event's cleanup and the member's cascade are
-- the two ways a row disappears with what it is about.
CREATE TABLE IF NOT EXISTS presences_family_notes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    calendar_event_id INT UNSIGNED NOT NULL,
    member_id INT UNSIGNED NOT NULL,
    excused TINYINT(1) NOT NULL DEFAULT 0,
    excused_by INT UNSIGNED NULL,
    excused_at DATETIME NULL,
    -- Free text about a minor, written by a parent for the staff:
    -- encrypted at rest, decrypted in the Repository only, never
    -- journaled, never in an error message or a notification.
    comment_encrypted BLOB NULL,
    comment_by INT UNSIGNED NULL,
    comment_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE INDEX idx_presences_family_event_member (calendar_event_id, member_id),
    INDEX idx_presences_family_member (member_id),
    CONSTRAINT fk_presences_family_member FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE CASCADE,
    CONSTRAINT fk_presences_family_excused_by FOREIGN KEY (excused_by)
        REFERENCES user_accounts(id) ON DELETE SET NULL,
    CONSTRAINT fk_presences_family_comment_by FOREIGN KEY (comment_by)
        REFERENCES user_accounts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
