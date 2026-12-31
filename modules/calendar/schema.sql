-- calendar module
--
-- calendar_calendars: a calendar is either a "section calendar"
-- (section_id set — one per active section, automatic, never deletable) or
-- a "supplementary calendar" (section_id NULL — the default "Animateurs"
-- calendar plus any admin-created custom ones). The ICS token is only ever
-- set on supplementary calendars: section calendars are not individually
-- subscribable, only via the "unité complète" feed or a personal feed.
-- Feed tokens are long-lived bearer credentials the user re-displays (the
-- URL lives in their calendar app), so they are encrypted at rest with a
-- blind index for lookup — same pattern as user_accounts.email — never
-- hashed-only (which would make the URL undisplayable) or plaintext
-- (which would turn any DB read into working credentials).
CREATE TABLE IF NOT EXISTS calendar_calendars (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    section_id INT UNSIGNED NULL,
    name VARCHAR(100) NULL,
    color VARCHAR(7) NULL,
    is_default BOOLEAN NOT NULL DEFAULT FALSE,
    visibility ENUM('public', 'chief', 'admin') NOT NULL DEFAULT 'public',
    -- Who may WRITE, as opposed to visibility's who may SEE. The two used
    -- to be the same column, so "visible by the animateurs, editable by the
    -- chefs d'unité" was inexpressible: the only way to keep animateurs out
    -- of the "Animateurs" calendar was to set its visibility to the admin
    -- level, which also made it vanish from their screen.
    --
    -- The default below reproduces the previous behaviour exactly, so an
    -- existing installation sees no change until somebody chooses one. It
    -- is deliberately NOT migrated to the admin level for the default
    -- calendar: that is the chef d'unité's decision, not the migration's.
    --
    -- (Role names are spelled without quotes in this prose on purpose: the
    -- static analyser counts a quoted literal inside a comment as a real
    -- one — see the phantom findings in commit 164b71ab.)
    --
    -- Never more permissive than visibility (a role that cannot see a
    -- calendar must not write in it) — enforced in Service\CalendarService,
    -- not only in the form.
    edit_role_min ENUM('chief', 'admin') NOT NULL DEFAULT 'chief',
    ics_token_encrypted BLOB NULL,
    ics_token_blind_index CHAR(64) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE INDEX idx_calendar_section (section_id),
    UNIQUE INDEX idx_calendar_ics_token (ics_token_blind_index),
    CONSTRAINT fk_calendar_section FOREIGN KEY (section_id) REFERENCES sections(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS calendar_events (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    calendar_id INT UNSIGNED NOT NULL,
    title VARCHAR(200) NOT NULL,
    start_date DATE NOT NULL,
    end_date DATE NULL,
    start_time TIME NULL,
    end_time TIME NULL,
    location VARCHAR(255) NULL,
    -- The location's point on a map (#1894), optional: placed in the event
    -- dialog or found from the location text by Task\GeocodeEventsHandler.
    -- Core\Geo's four columns, written only through Core\Geo\GeoPointStore
    -- (the manual lock). An event without a point keeps working exactly as
    -- before: its maps link and its ICS LOCATION carry the text alone.
    latitude DECIMAL(9, 6) NULL,
    longitude DECIMAL(9, 6) NULL,
    coordinates_are_manual BOOLEAN NOT NULL DEFAULT FALSE,
    geocoded_at DATETIME NULL,
    -- Moved by every Core\Geo\GeoPointStore write that changes what the row
    -- means; the geocoding task hands back the value it read (issue #1911).
    geocoding_revision INT UNSIGNED NOT NULL DEFAULT 0,
    description TEXT NULL,
    -- Incremented on every edit, feeds the ICS SEQUENCE property so clients
    -- know a re-fetched event supersedes the one they already cached.
    sequence INT UNSIGNED NOT NULL DEFAULT 0,
    -- When true and no retro board is linked yet, Task\AutoCreateRetroHandler
    -- creates one automatically at the event's start time (Service\
    -- CalendarRetroAutoCreateService::syncAutoCreateForEvent(), same
    -- schedule/cancel-on-save pattern as CalendarNotificationService's
    -- multi-day reminder). Meaningless once a board is already linked.
    auto_create_retro BOOLEAN NOT NULL DEFAULT FALSE,
    created_by INT UNSIGNED NULL,
    -- No "ON UPDATE CURRENT_TIMESTAMP" — the migration system's
    -- ColumnDefinition doesn't model that clause, so it would silently be
    -- dropped from generated DDL. updated_at is set explicitly by
    -- CalendarEventRepository::update() instead.
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    -- (calendar_id, start_date): every month-grid view, ICS feed and
    -- "upcoming events" widget filters by calendar and date range —
    -- start_date was in no index at all before this.
    INDEX idx_ce_calendar_start (calendar_id, start_date),
    -- The geocoding task's queue (CalendarEventRepository::findNextToGeocode()).
    INDEX idx_ce_geocoding (coordinates_are_manual, geocoded_at),
    CONSTRAINT fk_event_calendar FOREIGN KEY (calendar_id) REFERENCES calendar_calendars(id) ON DELETE CASCADE,
    CONSTRAINT fk_event_created_by FOREIGN KEY (created_by) REFERENCES user_accounts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per user_account. Regeneration replaces the token in place — the
-- old link stops matching immediately (real revocation, no history kept).
-- Encrypted at rest + blind-indexed, same rationale as calendar_calendars.
CREATE TABLE IF NOT EXISTS calendar_personal_tokens (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_account_id INT UNSIGNED NOT NULL,
    token_encrypted BLOB NOT NULL,
    token_blind_index CHAR(64) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    -- The first and the last fetch of THIS token's feed that the site
    -- recorded (#1867): two fetches at least PresumedSubscription's span
    -- apart presume an agenda subscribed to it, and the home page's
    -- « Bien démarrer » card stops offering the subscription. Emptied
    -- whenever the token is replaced — they describe a link, not an
    -- account. Nothing else is kept about a fetch: no address, no client.
    -- Both hold UTC, so the autumn clock change cannot blur a span.
    first_fetched_at DATETIME NULL DEFAULT NULL,
    last_fetched_at DATETIME NULL DEFAULT NULL,
    UNIQUE INDEX idx_personal_user (user_account_id),
    UNIQUE INDEX idx_personal_token (token_blind_index),
    CONSTRAINT fk_personal_token_user FOREIGN KEY (user_account_id) REFERENCES user_accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Single global row for the "unité complète" aggregate feed token.
-- Encrypted at rest + blind-indexed, same rationale as calendar_calendars.
CREATE TABLE IF NOT EXISTS calendar_unit_feed_token (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    token_encrypted BLOB NOT NULL,
    token_blind_index CHAR(64) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE INDEX idx_unit_token (token_blind_index)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Single row (id 1): the calendar names the last ICS feed wrote in front of
-- its events' titles (#2264), as a JSON object of calendar id => name, and
-- how many times one of them changed. The revision is added to every
-- event's SEQUENCE and changed_at raises LAST-MODIFIED, so that renaming a
-- section — which touches no event row — reaches the agendas already
-- subscribed. Names of sections and calendars only, nothing personal.
CREATE TABLE IF NOT EXISTS calendar_feed_labels (
    id TINYINT UNSIGNED PRIMARY KEY,
    labels MEDIUMTEXT NOT NULL,
    revision INT UNSIGNED NOT NULL DEFAULT 1,
    changed_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
