-- Core schema
-- This file describes the complete desired state of the core database tables.
-- The migration runner compares this to the actual database and generates DDL accordingly.
-- NEVER create incremental migration files — edit this file directly.

CREATE TABLE scout_years (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    label VARCHAR(20) NOT NULL,
    start_date DATE NOT NULL,
    end_date DATE NOT NULL,
    is_current BOOLEAN NOT NULL DEFAULT FALSE,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    -- ensureYear() creates the current year on demand, from whichever request
    -- or cron pass needs it first: without this, two of them at the stroke of
    -- midnight on 1 September insert the same label twice (#1509).
    -- Core\Database\ScoutYearLabelDuplicates clears an existing duplicate
    -- before the migration adds the key.
    UNIQUE INDEX uq_scout_years_label (label)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE members (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    desk_id VARCHAR(50) NOT NULL,
    -- Set when this row was merged INTO another identity: somebody was
    -- re-created in Desk instead of having their old record reopened, and
    -- a chef d'unité decided the two were the same person
    -- (Core\Member\Duplicate\MemberMergeService). The row is kept, never
    -- deleted — nothing in this codebase deletes a member — and everything
    -- that hung off it now hangs off the id below. A merge is not
    -- reversible, which is why the screen shows exactly what will move
    -- before it happens.
    merged_into_member_id INT UNSIGNED NULL,
    merged_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE INDEX idx_desk_id (desk_id),
    INDEX idx_merged_into (merged_into_member_id),
    CONSTRAINT fk_members_merged_into FOREIGN KEY (merged_into_member_id) REFERENCES members(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_accounts (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email_encrypted BLOB NOT NULL,
    email_blind_index CHAR(64) NOT NULL,
    first_name_encrypted BLOB,
    last_name_encrypted BLOB,
    password_hash VARCHAR(255),
    -- When password_hash was last set (initial set, account-page change, or
    -- password-reset link) — shown on the account page, never used for
    -- expiry/rotation logic.
    password_changed_at DATETIME,
    -- Every session issued for this account BEFORE this instant is treated
    -- as revoked on its next request (Core\Security\SessionRevalidator).
    -- Bumped whenever the credentials behind existing sessions change —
    -- today a password set/change/reset (UserAccountRepository::
    -- updatePasswordHash()). PHP's file-based sessions have no per-user
    -- registry to walk and expire, so revocation has to be a stamp the
    -- session re-checks itself against on every request. NULL (the value
    -- for every pre-existing row) revokes nothing, so adding this column
    -- never logs the whole unit out on deploy.
    sessions_valid_from DATETIME,
    is_super_admin BOOLEAN NOT NULL DEFAULT FALSE,
    -- Whether this account may still log in at all. FALSE refuses every
    -- authentication path at once (Core\Security\RoleResolver::
    -- isEmailAuthorizedToLogin(), which magic link, password, passkey and
    -- SessionRevalidator all go through), and the deactivation that sets it
    -- also bumps sessions_valid_from so a session already open falls on its
    -- next request rather than lingering for the cookie's 30 days. It is a
    -- withdrawal of access, never a deletion: the row keeps the password,
    -- the passkeys and the notification preferences, and every table
    -- referencing it (event_log, scheduled_actions, files.created_by, …)
    -- keeps pointing at something. DEFAULT TRUE, so existing rows are
    -- unaffected when this column is added on deploy.
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    -- Since when no member carries this account's address, NULL while one
    -- does: after a grace period the daily task takes back the password,
    -- the passkeys and the device credentials (Core\Security\
    -- DetachedCredentialsService, issue #2043). Written only for an
    -- account that holds one of them.
    unreferenced_since DATETIME,
    -- Per-account overrides for Core\Notification\NotificationService's
    -- push dispatch (Configuration > Notifications preferences, "Mon
    -- compte"). NULL on both means "follow the global
    -- notifications_quiet_hours_start/end SettingService keys" — only a
    -- member who explicitly wants a different window sets these, and both
    -- are always set together (never one without the other). Discretion
    -- mode (off by default): when on, every push notification's title/body
    -- is substituted for a generic placeholder at composition time — the
    -- lock screen shows nothing identifying — while the in-app centre
    -- still shows the real text once the member is on the site.
    quiet_hours_start TIME,
    quiet_hours_end TIME,
    notification_discretion BOOLEAN NOT NULL DEFAULT FALSE,
    -- Before this instant, no discovery tip is offered to this account
    -- (« Le saviez-vous ? », ARCHITECTURE.md §8.95). Set when the dialog
    -- is closed (+ help_discovery_interval_hours) or explicitly put off
    -- (+ help_discovery_snooze_days) — the same question asked with two
    -- delays, which is why it is one column and not two. NULL holds
    -- nothing back, which is the value of every row predating this
    -- column, so adding it never hides the tips from anybody.
    help_discovery_snoozed_until DATETIME,
    -- When this account answered « Plus tard » to the invitation the
    -- installed application offers once (ARCHITECTURE.md §8.111). Set by
    -- that refusal and by nothing else: accepting does not write here,
    -- because a Web Push subscription belongs to ONE device and a second
    -- installed device still has to be asked. NULL means never answered,
    -- which is the value of every row predating this column, so adding it
    -- offers the invitation to everybody rather than to nobody.
    push_invitation_dismissed_at DATETIME,
    -- When this account answered « Plus tard » to the « Connexion
    -- simplifiée » proposal of the installed application's welcome dialog
    -- (ARCHITECTURE.md §8.111, #1810): adding a digital key. The mirror of
    -- the column above, and set by that refusal only — registering a key
    -- writes webauthn_credentials, which is what stops the proposal, since
    -- the dialog only ever offers the account's FIRST key. NULL means
    -- never answered, which is every row predating this column.
    passkey_invitation_dismissed_at DATETIME,
    -- When this account chose « Ne plus afficher » on the home page's
    -- « Bien démarrer dans votre unité » card (ARCHITECTURE.md §8.131,
    -- #1812). The whole card, for the account, on every device: the card
    -- is a set of shortcuts, not a task list, and once its owner has said
    -- so there is nothing left for it to do. NULL means the card may show,
    -- which is every row predating this column.
    getting_started_hidden_at DATETIME,
    -- When the holder turned the « connexion renforcée » on for themselves
    -- from « Mon compte › Sécurité » (issue #2261, decision D6), NULL when
    -- they did not. Only the holder's own choice: the unit's requirement by
    -- role is computed from the current role and the setting
    -- `strong_auth_required_roles` (Core\Security\StrongAuthPolicy), so that
    -- unticking a role gives the magic link back to whoever had not chosen
    -- it themselves (decision D9) without writing a single row. NULL is the
    -- value of every row predating this column: nothing changes on deploy.
    strong_auth_chosen_at DATETIME,
    -- The account's WebAuthn user handle (`user.id` of every passkey it
    -- registers, issue #1131): 32 random bytes minted by
    -- Core\Security\WebAuthnService the first time the account asks to
    -- register a passkey, then reused for each later one. Opaque on
    -- purpose — it used to be the sequential id, zero-padded, which every
    -- authenticator and passkey export then carried. NULL until then,
    -- which is every row predating this column; passkeys registered under
    -- the old handle keep working, since a login finds its key by
    -- credential id and never reads the handle.
    webauthn_user_handle BINARY(32),
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_login_at DATETIME,
    UNIQUE INDEX idx_email_blind (email_blind_index),
    UNIQUE INDEX idx_webauthn_user_handle (webauthn_user_handle)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE magic_links (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email_blind_index CHAR(64) NOT NULL,
    token_hash VARCHAR(255) NOT NULL,
    expires_at DATETIME NOT NULL,
    used BOOLEAN NOT NULL DEFAULT FALSE,
    confirmed_at DATETIME,
    -- The code the window that asked for the link shows, hashed like the
    -- token (issue #1099): confirming from any other browser requires it,
    -- so a link opened by somebody who did not ask — or by a mail
    -- scanner — logs nobody in. NULL on rows from before it existed.
    match_code_hash VARCHAR(255),
    -- Wrong codes typed so far; the link is spent at
    -- AuthService::MAX_MATCH_ATTEMPTS.
    match_attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    -- When a session was opened with this confirmed link (issue #1530):
    -- taken once, by one conditional UPDATE, so a confirmed link opens one
    -- session and never a second. Set in the very statement that confirms
    -- the link when the confirming browser is the session that asked — it
    -- is signed in there and then, and no poll may open another — and by
    -- the poll that collects it otherwise. NULL on rows from before it
    -- existed: they expire on their own within fifteen minutes.
    collected_at DATETIME,
    -- The version of the privacy policy whose box was ticked when the link
    -- was asked for (chantier RGPD #1672, IT-06): it travels here until
    -- the session opens, which is when the acknowledgement is recorded
    -- (privacy_policy_acknowledgements). NULL on rows from before it
    -- existed, and when the form carried no version this site knows.
    policy_version CHAR(12) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_token_hash (token_hash),
    INDEX idx_email_blind (email_blind_index),
    INDEX idx_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- password_reset_tokens: same generation/hashing/single-use conventions as
-- magic_links (bin2hex(random_bytes(32)) hashed with password_hash() before
-- storage, consumed via the "used" flag) but a deliberately separate table —
-- a magic link logs the user straight in, this only ever lets them set a
-- new password, and the two have different validity windows (see
-- Core\Security\PasswordResetService).
CREATE TABLE password_reset_tokens (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email_blind_index CHAR(64) NOT NULL,
    token_hash VARCHAR(255) NOT NULL,
    expires_at DATETIME NOT NULL,
    used BOOLEAN NOT NULL DEFAULT FALSE,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_token_hash (token_hash),
    INDEX idx_email_blind (email_blind_index),
    INDEX idx_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- login_request_throttle_notices: when the hourly per-address limit of a
-- sign-in e-mail (a magic link, a password reset) last wrote its
-- `login_request_throttled` journal line for an address (issue #1458). The
-- limit refuses every request past the fifth in an hour; the journal says so
-- once per address and per hour, not once per attempt, and keeps the address
-- out of the line — so what is aggregated on is the address's blind index,
-- kept here and never in the journal. Same HMAC as magic_links and
-- password_reset_tokens, which already hold it for the same hour. Purged with
-- the expired magic links once the hour is over
-- (Core\Security\Task\PurgeExpiredMagicLinksHandler).
CREATE TABLE login_request_throttle_notices (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    mechanism VARCHAR(20) NOT NULL,
    email_blind_index CHAR(64) NOT NULL,
    noticed_at DATETIME NOT NULL,
    -- One row per address and mechanism: the second of two concurrent
    -- first refusals fails here and writes no second line.
    UNIQUE INDEX uq_login_request_throttle_address (mechanism, email_blind_index),
    INDEX idx_login_request_throttle_noticed_at (noticed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per free-text page a superadmin has added to a menu (issue #368,
-- ARCHITECTURE.md §8.116). A page is a menu name, a title and a place in a
-- menu; its TEXT is not here. The text lives in `editable_contents` under
-- the key `page_content_{id}` and is written through the site's ordinary
-- configuration-mode editing, exactly like the home page's intro — which
-- is why this table has no content column and why the key is built from
-- `id` rather than from `slug`: renaming a page must never orphan its
-- text.
--
-- **This is the one table in the schema a route is born from.** At boot,
-- the active rows are read once and each registers its own route with the
-- role floor of its menu (Core\Page\TextPageRouteRegistrar), so the RBAC
-- guard stays the primary protection and the controller checks nothing —
-- SECURITY.md §3, ARCHITECTURE.md §2. A row that is not active registers
-- nothing at all, which is what makes a hidden page answer 404 rather
-- than 403: it does not exist, it is not forbidden.
CREATE TABLE text_pages (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    -- Derived from the title at creation and FROZEN afterwards: the
    -- address is shared the moment the page is published, and fixing a
    -- typo in a title must not break a link somebody has already sent.
    -- Unique, with a numeric suffix on collision.
    slug VARCHAR(160) NOT NULL,
    -- Two names on purpose, both required: the short one the menu shows,
    -- and the explicit one the page is headed with — « Réglages » in the
    -- menu, « Réglages du bien » on the page.
    menu_label VARCHAR(100) NOT NULL,
    title VARCHAR(200) NOT NULL,
    -- Core\View\MenuBuilder's menu id, and one of the named columns that
    -- menu declares (Core\View\MenuBuilder::MENU_GROUPS) — NULL for the
    -- one ungrouped menu, « Notre unité ». The pair is validated server
    -- side before it is written: MenuBuilder::addPage() throws on a group
    -- its menu does not declare, and an unchecked value here would take
    -- down the whole site's menu on the next request rather than just
    -- this page.
    --
    -- There is deliberately NO role column. The menu carries the floor
    -- already (MenuBuilder::roleMinFor()); a second one here would be a
    -- second truth, and the one that drifts.
    menu_id VARCHAR(32) NOT NULL,
    menu_group VARCHAR(32) NULL,
    sort_order INT NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL,
    UNIQUE INDEX idx_text_pages_slug (slug),
    -- The boot-time read is `WHERE is_active = 1 ORDER BY menu_id,
    -- sort_order`, once per request: it is on the critical path of every
    -- page of the site, so it gets its own covering-ish index rather than
    -- a table scan that grows with the unit's page count.
    INDEX idx_text_pages_active (is_active, menu_id, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE editable_contents (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    content_key VARCHAR(100) NOT NULL,
    content_type ENUM('rich_text', 'image') NOT NULL,
    content_value MEDIUMTEXT,
    module_id VARCHAR(50),
    -- **Which resource owns this text, when a resource does.**
    --
    -- Almost every row here is page-anchored: `home.intro` belongs to the
    -- home page and nothing can delete it or restrict it. A free-text
    -- page's body is different — it belongs to a row in `text_pages`,
    -- which carries its own audience and can be deleted (issue #368,
    -- ARCHITECTURE.md §8.116).
    --
    -- **The column exists so that ownership is a fact rather than a
    -- spelling.** The alternative — reading the owner back out of
    -- `content_key` — cannot be made safe: `content_key` is compared with
    -- this table's own `utf8mb4_unicode_ci`, which equates spellings that
    -- differ in case, accents, trailing spaces, fullwidth forms and every
    -- primary-ignorable character, so any code that re-parses the key has
    -- to reproduce that equivalence exactly or leave a gap. Four attempts
    -- to do so each left one. Asking the row instead means the
    -- authorization check and the write use the SAME comparison, by
    -- construction.
    --
    -- ON DELETE CASCADE is the second half of the same idea: deleting a
    -- page deletes the text that belonged to it, because the database
    -- knows it belonged to it. Rich text left behind with no page to name
    -- it is data nobody can find, read or erase.
    text_page_id INT UNSIGNED NULL,
    modified_at DATETIME,
    modified_by INT UNSIGNED,
    UNIQUE INDEX idx_content_key (content_key),
    INDEX idx_module (module_id),
    INDEX idx_editable_text_page (text_page_id),
    CONSTRAINT fk_editable_modified_by FOREIGN KEY (modified_by) REFERENCES user_accounts(id) ON DELETE SET NULL,
    CONSTRAINT fk_editable_text_page FOREIGN KEY (text_page_id) REFERENCES text_pages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE files (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    relative_path VARCHAR(500) NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    mime_type VARCHAR(100) NOT NULL,
    size_bytes INT UNSIGNED NOT NULL,
    module_id VARCHAR(50),
    role_min VARCHAR(20) NOT NULL DEFAULT 'public',
    custom_resolver VARCHAR(100),
    encrypted BOOLEAN NOT NULL DEFAULT FALSE,
    -- Nullable owner scoping (Core\File\FileAccessGuard): when set, a
    -- request may only read this file if the session's linked members
    -- (members.id, not member_years.id — ownership outlives a single
    -- scout year) include this member, on top of the usual role_min
    -- check — never a replacement for it. Generic: any future
    -- member-scoped file (not just member_documents) gets this for free.
    owner_member_id INT UNSIGNED,
    -- Generic polymorphic ownership, alongside (not replacing) the
    -- owner_member_id special case above: Core\File\FileAccessGuard
    -- consults a registry of Core\File\FileOwnershipCheckerInterface
    -- implementations, keyed by owner_type, after its usual role_min
    -- check — so a brand-new feature (first consumer: section documents,
    -- owner_type = 'section_document', owner_id = section_documents.id)
    -- gets fine-grained access control without FileController or
    -- FileAccessGuard ever hardcoding anything feature-specific. No FK
    -- here — the referenced table varies by owner_type.
    owner_type VARCHAR(50) NULL,
    owner_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by INT UNSIGNED,
    -- The opaque identifier the file is served under, /files/{public_id}
    -- (Core\File\FilePublicIds, issue #1109): 128 random bits, never
    -- derived from id, so an address can no longer be guessed by counting.
    -- Nullable only for rows that predate it, until the backfill in
    -- public/index.php reaches them. The column takes the table's collation,
    -- which folds case — the schema comparator carries no per-column
    -- collation — so the lookup compares exactly in PHP
    -- (FileRepository::findByPublicId()), and the unique index is
    -- case-insensitive: a collision would need two 128-bit draws equal but
    -- for case, which is not worth guarding against.
    public_id CHAR(22) NULL,
    UNIQUE INDEX idx_path (relative_path),
    UNIQUE INDEX idx_file_public_id (public_id),
    INDEX idx_file_owner (owner_type, owner_id),
    CONSTRAINT fk_file_created_by FOREIGN KEY (created_by) REFERENCES user_accounts(id) ON DELETE SET NULL,
    CONSTRAINT fk_file_owner_member FOREIGN KEY (owner_member_id) REFERENCES members(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE functions (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    desk_code VARCHAR(100) NOT NULL,
    label VARCHAR(100) NOT NULL,
    role VARCHAR(20) NOT NULL DEFAULT 'identified',
    confirmed BOOLEAN NOT NULL DEFAULT FALSE,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE INDEX idx_desk_code (desk_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE fee_categories (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    desk_code VARCHAR(100) NOT NULL,
    label VARCHAR(100) NOT NULL,
    UNIQUE INDEX idx_desk_code (desk_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE age_branches (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    desk_code VARCHAR(50) NOT NULL,
    label VARCHAR(100) NOT NULL,
    sort_order INT NOT NULL DEFAULT 0,
    -- Member page "branch card" (Core\Http\Controller\MemberController):
    -- federation logo (uploaded via the generic /upload flow, context
    -- "age_branch_logo") and the link to the federation's explanation
    -- page for that branch — both configurable per branch from
    -- Configuration > Correspondances Desk (superadmin). logo_file_id is null
    -- until an admin uploads one; the page falls back to a shipped
    -- default asset (matched by canonicalSortOrder(), never by comparing
    -- the branch's free-text label), then to nothing.
    -- explanation_url's default is the federation page registered in
    -- Core\ExternalSource\ExternalSources, and the column is in
    -- SchemaComparator::DEFAULT_FOLLOWING_COLUMNS: when this default
    -- changes, the migration moves the rows still on the old one (never a
    -- URL a unit typed) before altering the column (ARCHITECTURE.md §10).
    logo_file_id INT UNSIGNED,
    explanation_url VARCHAR(500) NOT NULL DEFAULT 'https://lesscouts.be/fr/site-parents/le-parcours-scout',
    UNIQUE INDEX idx_desk_code (desk_code),
    CONSTRAINT fk_age_branch_logo FOREIGN KEY (logo_file_id) REFERENCES files(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE sections (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    age_branch_id INT UNSIGNED NOT NULL,
    desk_code VARCHAR(50) NOT NULL,
    name VARCHAR(100),
    email VARCHAR(255),
    -- Controls whether the section appears in any section picker across the
    -- site (Staffs, Trombinoscope, the public Sections page). Configurable
    -- from Configuration > Correspondances Desk. Defaults to visible.
    is_visible BOOLEAN NOT NULL DEFAULT TRUE,
    -- Automatically recomputed on every Desk import: true when the section
    -- has at least one member this year, false otherwise. A section with no
    -- members is kept (never deleted) but excluded from every section picker
    -- until a later import gives it members again.
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    -- Explicit color override (hex, e.g. "#378ADD"), configurable from
    -- Configuration > Correspondances Desk. Null means "no override" — the section
    -- falls back to its branch's canonical color (or the dedicated Staff
    -- d'U color) via Core\Member\SectionService::colorForSection(), the
    -- single source of truth every section picker/list across the site
    -- (Staffs, Trombinoscope, the calendar module, statistics) calls.
    color VARCHAR(7) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE INDEX idx_desk_code (desk_code),
    CONSTRAINT fk_section_branch FOREIGN KEY (age_branch_id) REFERENCES age_branches(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE member_years (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    member_id INT UNSIGNED NOT NULL,
    scout_year_id INT UNSIGNED NOT NULL,
    first_name_encrypted BLOB NOT NULL,
    last_name_encrypted BLOB NOT NULL,
    gender_encrypted BLOB,
    birth_date_encrypted BLOB,
    phone_encrypted BLOB,
    mobile_encrypted BLOB,
    email_encrypted BLOB,
    email_blind_index CHAR(64),
    totem_encrypted BLOB,
    quali_encrypted BLOB,
    patrol_encrypted BLOB,
    formation_level VARCHAR(100),
    federation_mail_consent BOOLEAN NOT NULL DEFAULT FALSE,
    unit_mail_consent BOOLEAN NOT NULL DEFAULT FALSE,
    fee_category_id INT UNSIGNED,
    unit_code VARCHAR(50),
    -- Chief-adjustable shift applied on top of the birth-year-derived age when
    -- computing branch/year (see MemberYearService::getEffectiveAge). Operational
    -- flag, not personal data — stored in clear.
    scout_year_offset TINYINT NOT NULL DEFAULT 0,
    -- Handicap is health data (GDPR special category) → encrypted at rest.
    handicap_encrypted BLOB,
    -- Assurance complémentaire is administrative → stored in clear like formation_level.
    supplementary_insurance VARCHAR(255),
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    -- Departure marking (Core\Member\DepartureService, ARCHITECTURE.md §8) —
    -- a chief/animateur flags a member as not returning next scout year,
    -- while Desk still lists them as active this year. Scoped to THIS row's
    -- scout year on purpose: it resets naturally every new import/year, no
    -- purge task needed. leaving_comment_encrypted is a free-text reason —
    -- often a sensitive one (conflict, family situation, health) — so it is
    -- BLOB + encrypted like handicap_encrypted above, decrypted only in
    -- Core\Member\DepartureRepository.
    leaving BOOLEAN NOT NULL DEFAULT FALSE,
    leaving_marked_at DATETIME,
    leaving_comment_encrypted BLOB,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE INDEX idx_member_year (member_id, scout_year_id),
    -- (scout_year_id, is_active): the roster filter used across core and
    -- six modules. The scout_year_id prefix also serves fk_my_year, which
    -- the plain idx_scout_year used to do; SchemaComparator never drops
    -- an index, so installs that predate this composite simply keep both.
    INDEX idx_my_year_active (scout_year_id, is_active),
    -- The roster filter plus the departure flag, for the attention point
    -- that counts members marked as leaving while still active
    -- (Core\Attention\CoreAttentionRepository) — index-only instead of a
    -- scan of the year's rows.
    INDEX idx_my_year_active_leaving (scout_year_id, is_active, leaving),
    INDEX idx_email_blind (email_blind_index),
    CONSTRAINT fk_my_member FOREIGN KEY (member_id) REFERENCES members(id),
    CONSTRAINT fk_my_year FOREIGN KEY (scout_year_id) REFERENCES scout_years(id),
    CONSTRAINT fk_my_fee FOREIGN KEY (fee_category_id) REFERENCES fee_categories(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE member_addresses (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    member_year_id INT UNSIGNED NOT NULL,
    address_type VARCHAR(50) NOT NULL,
    street_encrypted BLOB,
    number_encrypted BLOB,
    box_encrypted BLOB,
    complement_encrypted BLOB,
    postal_code_encrypted BLOB,
    city_encrypted BLOB,
    country_encrypted BLOB,
    -- Blind index (HMAC) of Core\Member\AddressNormalizer::normalize()'s
    -- comparison form of street+number+box+postal_code — never a readable
    -- value, exact-match only (Core\Member\FeeEstimationService, §8), same
    -- technique as every other blind-indexed field. Populated at import
    -- time (Core\Import\DeskImportService) going forward; existing rows
    -- were retroactively filled once by the temporary Core\Member\
    -- AddressBlindIndexBackfill (removed at iteration 3).
    address_normalized_blind_index CHAR(64),
    CONSTRAINT fk_ma_member_year FOREIGN KEY (member_year_id) REFERENCES member_years(id) ON DELETE CASCADE,
    INDEX idx_ma_address_blind (address_normalized_blind_index)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE member_functions (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    member_year_id INT UNSIGNED NOT NULL,
    function_id INT UNSIGNED NOT NULL,
    section_id INT UNSIGNED,
    age_branch_id INT UNSIGNED,
    start_date DATE,
    end_date DATE,
    mandate_end DATE,
    is_main_function BOOLEAN NOT NULL DEFAULT FALSE,
    -- The most-joined table of the roster path had no declared index and
    -- relied on the implicit foreign-key ones; every hot read filters on a
    -- section or a member year and sorts on (is_main_function DESC, id),
    -- which these two serve without a filesort. Additive: SchemaComparator
    -- matches indexes by name and never drops one, so an install that
    -- predates them simply gains them on its next migration.
    INDEX idx_mf_section_main (section_id, is_main_function, id),
    INDEX idx_mf_member_year_main (member_year_id, is_main_function, id),
    CONSTRAINT fk_mf_member_year FOREIGN KEY (member_year_id) REFERENCES member_years(id) ON DELETE CASCADE,
    CONSTRAINT fk_mf_function FOREIGN KEY (function_id) REFERENCES functions(id),
    CONSTRAINT fk_mf_section FOREIGN KEY (section_id) REFERENCES sections(id),
    CONSTRAINT fk_mf_branch FOREIGN KEY (age_branch_id) REFERENCES age_branches(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Section membership as periods, tied to the persistent members entity
-- (not member_years — a period can span a scout-year boundary while a
-- member stays in the same section). member_functions is an annual
-- snapshot overwritten wholesale on every Desk import
-- (MemberYearRepository::replaceFunctions()), so a mid-year section
-- change within the same scout year was previously lost — this table is
-- the history member_functions never kept. A NULL end_date means the
-- period is still open. Written by Core\Member\SectionMembershipService,
-- called from Core\Import\DeskImportService right after each member's
-- functions are replaced: any section no longer in the member's function
-- set is closed (end_date = the import date), any new section gets a
-- freshly opened period (start_date = the import date) — sections
-- unchanged since the last import are left untouched, so re-running the
-- same CSV creates nothing new. A period from an earlier scout year (one
-- that starts before the imported year — never the next one, which the
-- import policy lets be imported first, #1461) that is still open when a
-- later year's import runs (i.e. scout-year rollover was never explicitly
-- triggered) is closed at that earlier year's own end_date, never at
-- today's import date; a period closed on its own year's end_date still
-- counts as that year's current period — "active in
-- section S for scout year Y" (Core\Member\SectionDocumentOwnershipChecker,
-- the Staffs/member-page section documents feature) means Y's configured
-- reference date falls within a period for (member, S, Y).
CREATE TABLE member_section_periods (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    member_id INT UNSIGNED NOT NULL,
    section_id INT UNSIGNED NOT NULL,
    scout_year_id INT UNSIGNED NOT NULL,
    start_date DATE NOT NULL,
    end_date DATE NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_msp_member (member_id),
    INDEX idx_msp_member_section_year (member_id, section_id, scout_year_id),
    INDEX idx_msp_open (member_id, end_date),
    CONSTRAINT fk_msp_member FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE CASCADE,
    CONSTRAINT fk_msp_section FOREIGN KEY (section_id) REFERENCES sections(id) ON DELETE CASCADE,
    CONSTRAINT fk_msp_year FOREIGN KEY (scout_year_id) REFERENCES scout_years(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Section documents (camp booklets, activity sheets, material lists) —
-- managed by staff from the Staffs page, shown read-only on the member
-- page for every section/year a member was active in (per
-- member_section_periods above). No personal data column on this table
-- itself — the file's content is what may hold personal data, which is
-- why it is encrypted at rest (Core\File\EncryptedFileStorageService)
-- and access-gated via Core\File\FileAccessGuard's generic ownership
-- registry (files.owner_type = 'section_document', owner_id = this row's
-- id — see Core\Member\SectionDocumentOwnershipChecker), never by the
-- file's role_min alone.
CREATE TABLE section_documents (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    section_id INT UNSIGNED NOT NULL,
    scout_year_id INT UNSIGNED NOT NULL,
    file_id INT UNSIGNED NOT NULL,
    title VARCHAR(255) NOT NULL,
    description VARCHAR(1000) NULL,
    sort_order INT NOT NULL DEFAULT 0,
    -- Core\Pdf\PdfCompressor background pass (core/compress_section_document
    -- scheduled task) — 'pending' until the task runs, then 'compressed' or
    -- 'skipped' (no backend available, output not smaller, or not a PDF at
    -- all). The original stays downloadable throughout; the file is only
    -- ever swapped for a smaller one that still starts with the PDF magic
    -- bytes.
    compression_status ENUM('pending', 'compressed', 'skipped') NOT NULL DEFAULT 'pending',
    size_before_bytes INT UNSIGNED NULL,
    size_after_bytes INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by INT UNSIGNED,
    INDEX idx_sd_section_year (section_id, scout_year_id),
    CONSTRAINT fk_sd_section FOREIGN KEY (section_id) REFERENCES sections(id) ON DELETE CASCADE,
    CONSTRAINT fk_sd_year FOREIGN KEY (scout_year_id) REFERENCES scout_years(id),
    CONSTRAINT fk_sd_file FOREIGN KEY (file_id) REFERENCES files(id),
    CONSTRAINT fk_sd_created_by FOREIGN KEY (created_by) REFERENCES user_accounts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per Desk import, and the parent row of everything that import
-- produced: the CSV it consumed, the roster snapshot it froze, and (from
-- the diff onwards) the report it computed. One object, one lifecycle, one
-- purge — a kept file whose snapshot has been purged, or the reverse, is
-- half a dossier and answers nothing.
-- One row per Desk import, and the parent row of everything that import
-- produced: the CSV it consumed, the roster snapshot it froze, and the
-- diff it computed. One object, one lifecycle, one purge — a kept file
-- whose snapshot has been purged, or the reverse, is half a dossier and
-- answers nothing.
CREATE TABLE import_journal (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    scout_year_id INT UNSIGNED NOT NULL,
    user_account_id INT UNSIGNED,
    line_count INT UNSIGNED NOT NULL,
    member_count INT UNSIGNED NOT NULL,
    new_functions_count INT UNSIGNED NOT NULL DEFAULT 0,
    -- The Desk CSV this import consumed, kept so a doubtful import can be
    -- investigated by replaying its report against the exact file that
    -- produced it. Encrypted at rest through Core\File\
    -- EncryptedFileStorageService, role_min 'admin', served only by
    -- /files/{id} under FileAccessGuard, and every successful download
    -- journaled (SECURITY.md §13). NULL for an import taken before the
    -- file was kept, and for one whose retention window has passed.
    file_id INT UNSIGNED NULL,
    -- What this import changed, compared with the one before it in the
    -- same scout year: Core\Import\ImportDiff, computed once at the end of
    -- the import and never recomputed. A dated, frozen fact — "12 members
    -- added, 7 gone on 3 September" will never become anything else —
    -- which is exactly what lets the report page stay honest months
    -- later. Foreign keys and codes only, never a name.
    --
    -- NULL only for an import that predates diffs. An import that HAD
    -- nothing to compare against (the season's first, or a predecessor
    -- the retention purge has taken) stores an explicitly unavailable
    -- diff instead, so the report can say "no point of comparison"
    -- rather than presenting 260 arrivals as a movement.
    diff_json JSON NULL,
    imported_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ij_year_imported (scout_year_id, imported_at),
    CONSTRAINT fk_ij_year FOREIGN KEY (scout_year_id) REFERENCES scout_years(id),
    CONSTRAINT fk_ij_user FOREIGN KEY (user_account_id) REFERENCES user_accounts(id) ON DELETE SET NULL,
    CONSTRAINT fk_ij_file FOREIGN KEY (file_id) REFERENCES files(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- What the Desk roster CONTAINED at a given moment — one row per import.
--
-- Nothing else in the site keeps it. `member_years` is overwritten
-- wholesale at every import (`MemberYearRepository::upsert()`,
-- `deactivateAllForYear()`), so without a snapshot the only roster the
-- site can ever describe is today's. An invoice from the federation
-- reflects Desk on the day it was issued, and checking February's invoice
-- against March's roster manufactures differences that were never real —
-- the kind of false alarm that gets a verification tool abandoned.
--
-- **These two tables carry a `fees_` prefix and are not the `fees`
-- module's.** That module was the first thing that needed them, so they
-- were born in `modules/fees/schema.sql`; a core that needs an optional
-- module in order to describe its own import is the inversion
-- `ARCHITECTURE.md` §7.4 forbids, so they moved here and
-- `Core\Import\DeskImportService` now takes the snapshot itself — present
-- whatever the module configuration. Same history as
-- `EncryptedFileStorageService`, born of finance receipts, and
-- `list_editor`, born of the banners. The names kept their prefix
-- deliberately: renaming them would strand `fees_invoices`' foreign key on
-- any installation that already has one, and this schema's migration
-- runner never drops a table or a constraint (see `SchemaComparator`).
--
-- Operational identifiers, codes, dates and flags stay in clear, without
-- copying identity fields. Names and birth dates stay where they are, in
-- `member_years`, which persists for the whole scout year even for a
-- member gone inactive — so a snapshot row joins back to a readable person
-- through (member_id, the snapshot's scout_year_id) whenever a screen
-- genuinely needs one. Nothing here is a BLOB, nothing here is encrypted.

CREATE TABLE fees_roster_snapshots (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    scout_year_id INT UNSIGNED NOT NULL,
    -- The import that froze this composition. The direction of the link
    -- is deliberate: `import_journal` is the parent row, and a snapshot
    -- goes when its import goes. NULL only for a snapshot taken before
    -- imports became that parent row.
    import_journal_id INT UNSIGNED NULL,
    -- When the import that produced this snapshot ran. Compared against an
    -- invoice's own date, and the gap between the two is shown rather than
    -- hidden: one day of drift is enough to produce differences that are
    -- not differences.
    taken_at DATETIME NOT NULL,
    -- Denormalised on purpose: the count is read on a list of snapshots,
    -- one row per import, and counting the members of each would be one
    -- query per line.
    member_count INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_frs_year_taken (scout_year_id, taken_at),
    INDEX idx_frs_import (import_journal_id),
    CONSTRAINT fk_frs_year FOREIGN KEY (scout_year_id) REFERENCES scout_years(id) ON DELETE CASCADE,
    CONSTRAINT fk_frs_import FOREIGN KEY (import_journal_id) REFERENCES import_journal(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE fees_roster_snapshot_members (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    snapshot_id INT UNSIGNED NOT NULL,
    -- The persistent identity, not member_years.id: the snapshot's own
    -- scout_year_id already says which year, and members.id is what an
    -- invoice line is eventually matched back to.
    member_id INT UNSIGNED NOT NULL,
    -- The fee category encoded in Desk at that moment — the thing an
    -- invoice line is checked against. NULL when Desk had none.
    fee_category_id INT UNSIGNED NULL,
    -- The section of the member's main function (or, when Desk flagged
    -- none, their first function). NULL for someone with no function at
    -- all, and for the fee lines that legitimately carry no section.
    section_id INT UNSIGNED NULL,
    -- The site role that function resolves to (identified/intendant/
    -- chief/admin…), which is what separates an animé from a staff member
    -- on an invoice line. A code, never a label.
    function_role VARCHAR(20) NULL,
    -- That same function's own id. The role above answers "what access
    -- does this person have"; this answers "what do they DO", and the two
    -- move independently — a member can change function without changing
    -- role. Added for the import diff (Core\Import\ImportDiffCalculator),
    -- which reports both. NULL for a snapshot taken before it existed.
    function_id INT UNSIGNED NULL,
    -- Desk's own formation wording, verbatim, in clear exactly as it is on
    -- member_years — this is what the "réduction animateur breveté" line of
    -- an invoice is cross-checked against.
    formation_level VARCHAR(100) NULL,
    -- Recorded as it stood, NEVER used as a filter here. Desk still holds a
    -- member marked leaving, and the federation still bills them; deciding
    -- what to do with the flag belongs to whoever reads the snapshot. A
    -- snapshot that filtered could not answer "what did Desk contain".
    leaving BOOLEAN NOT NULL DEFAULT FALSE,
    -- Generic membership facts frozen at capture. No backfill from today's roster:
    -- older snapshots keep NULL. The minimum covers ALL functions, and absence
    -- in the previous season needs a dated import of that season.
    first_function_start DATE NULL,
    function_starts_complete BOOLEAN NULL,
    present_previous_year BOOLEAN NULL,
    UNIQUE INDEX idx_frsm_snapshot_member (snapshot_id, member_id),
    INDEX idx_frsm_snapshot_section (snapshot_id, section_id),
    CONSTRAINT fk_frsm_snapshot FOREIGN KEY (snapshot_id) REFERENCES fees_roster_snapshots(id) ON DELETE CASCADE,
    -- No ON DELETE on the four below, deliberately: nothing in this
    -- codebase deletes a member, a section, a function or a fee category,
    -- and a snapshot that quietly lost rows when something did would be a
    -- history that lies. A refused DELETE is the better failure.
    CONSTRAINT fk_frsm_member FOREIGN KEY (member_id) REFERENCES members(id),
    CONSTRAINT fk_frsm_fee FOREIGN KEY (fee_category_id) REFERENCES fee_categories(id),
    CONSTRAINT fk_frsm_section FOREIGN KEY (section_id) REFERENCES sections(id),
    CONSTRAINT fk_frsm_function FOREIGN KEY (function_id) REFERENCES functions(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The Desk identifiers an identity has answered to, beyond its current
-- one.
--
-- Indispensable rather than convenient: without it, the abandoned code
-- reappearing in a later CSV would create a brand-new `members` row again
-- and re-open the split a merge had just repaired — silently, and for the
-- same reason as the first time. `MemberRepository::findByDeskId()`
-- consults this table, so a row here is what makes the repair stick.
CREATE TABLE member_desk_id_aliases (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    member_id INT UNSIGNED NOT NULL,
    desk_id VARCHAR(50) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by INT UNSIGNED,
    -- Unique across the table AND distinct from every members.desk_id in
    -- practice: an alias only ever comes from a row that has just been
    -- merged away, and that row keeps its own desk_id.
    UNIQUE INDEX idx_mdia_desk_id (desk_id),
    INDEX idx_mdia_member (member_id),
    CONSTRAINT fk_mdia_member FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE CASCADE,
    CONSTRAINT fk_mdia_created_by FOREIGN KEY (created_by) REFERENCES user_accounts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pairs of `members` rows that look like the same person split in two.
--
-- The mistake is banal and its damage is silent: somebody leaves, comes
-- back a year later, and is created as a NEW person in Desk instead of
-- having their old record reopened. New desk_id, new `members` row — and
-- photos, badges, private documents, section periods, totem and
-- owner-scoped files all stay attached to the abandoned identity, so the
-- returning member's page is empty and nothing says why.
--
-- Detected after an import commits (never inside it: the comparison
-- decrypts names and birth dates in bulk, `Core\Member\Duplicate\
-- DuplicateMemberDetector`), on the members that import CREATED, against
-- the member_years of EARLIER scout years. Desk guarantees desk_id
-- uniqueness, so the problem is strictly inter-year and there is nothing
-- to look for within one season.
--
-- **A candidate is a proposal, never a decision.** Two people can share a
-- name and a birth date, so a human decides — which is also why the row
-- has a `distinct` outcome and not only a `merged` one: "these are two
-- different people" is a decision too, and one the site must remember,
-- or every import would re-propose the same pair for ever.
--
-- No personal data: two member ids, a flag, and what somebody decided.
CREATE TABLE member_duplicate_candidates (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    -- The identity that existed first, and the one a merge keeps.
    kept_member_id INT UNSIGNED NOT NULL,
    -- The one the import just created.
    duplicate_member_id INT UNSIGNED NOT NULL,
    -- Secondary signal for telling a real duplicate from two namesakes:
    -- the two identities share a normalised address blind index
    -- (member_addresses, §8). Never decisive on its own — siblings share
    -- an address too — and never the reason a pair is proposed.
    same_address BOOLEAN NOT NULL DEFAULT FALSE,
    status ENUM('pending', 'merged', 'distinct') NOT NULL DEFAULT 'pending',
    detected_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    decided_at DATETIME NULL,
    decided_by INT UNSIGNED NULL,
    UNIQUE INDEX idx_mdc_pair (kept_member_id, duplicate_member_id),
    INDEX idx_mdc_status (status),
    CONSTRAINT fk_mdc_kept FOREIGN KEY (kept_member_id) REFERENCES members(id) ON DELETE CASCADE,
    CONSTRAINT fk_mdc_duplicate FOREIGN KEY (duplicate_member_id) REFERENCES members(id) ON DELETE CASCADE,
    CONSTRAINT fk_mdc_decided_by FOREIGN KEY (decided_by) REFERENCES user_accounts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE webauthn_credentials (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_account_id INT UNSIGNED NOT NULL,
    credential_id VARBINARY(255) NOT NULL,
    public_key BLOB NOT NULL,
    sign_count INT UNSIGNED NOT NULL DEFAULT 0,
    device_label VARCHAR(100),
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_used_at DATETIME,
    UNIQUE INDEX idx_credential_id (credential_id),
    INDEX idx_user_account (user_account_id),
    CONSTRAINT fk_wc_user FOREIGN KEY (user_account_id) REFERENCES user_accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- account_totp_secrets: the authenticator app of an account (issue #2261,
-- Core\Security\AuthenticatorAppService, SECURITY.md § 2). One per account,
-- hence the primary key: « Changer de téléphone » replaces the row, in one
-- statement, only once a code from the new app is right.
--
-- `secret_encrypted` is the 160-bit TOTP secret, encrypted with
-- EncryptionService under the context `account_totp_secrets.secret`. Unlike
-- a password it cannot be hashed — the server computes the codes from it —
-- so it is the one way into this factor that a database copy must not give
-- away. It is never shown again once saved, never journaled, never e-mailed.
--
-- `last_accepted_period` is the anti-replay: the 30-second period of the
-- last code accepted. A code is accepted only for a later period, by one
-- conditional UPDATE, so the same code cannot open two sessions.
--
-- No scout_year_id: the app belongs to the account, not to a season, like
-- webauthn_credentials above.
CREATE TABLE account_totp_secrets (
    user_account_id INT UNSIGNED NOT NULL PRIMARY KEY,
    secret_encrypted BLOB NOT NULL,
    created_at DATETIME NOT NULL,
    last_used_at DATETIME NULL,
    last_accepted_period BIGINT UNSIGNED NULL,
    CONSTRAINT fk_ats_account FOREIGN KEY (user_account_id) REFERENCES user_accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- device_credentials: the dedicated credentials a CardDAV client
-- authenticates with (ARCHITECTURE.md §8.116, SECURITY.md § 2).
--
-- They exist because none of the site's three ways in fits a client that
-- synchronises in the background with no interface: a magic link needs a
-- mailbox and a browser, a password belongs to a person and not to a
-- device, and a passkey needs the device to be asked. A CardDAV client
-- knows HTTP Basic and nothing else.
--
-- The secret is 32 random bytes, shown to its owner exactly ONCE at
-- creation and stored only as a SHA-256 — never in clear, in any column,
-- in the journal, or in a response. A fast hash rather than bcrypt, for
-- the reason SECURITY.md already states for the triage token and the
-- one-click unsubscribe token: at 256 bits of entropy a fast hash is as
-- safe, and this is an anonymous route polled every few minutes where a
-- wrong guess must cost a comparison and not a bcrypt.
--
-- Deliberately NOT a row in `settings`: a setting is readable on the
-- Paramètres page, which is the whole thing a credential must not be
-- (same rule as the GitHub webhook secret, ARCHITECTURE.md §8.17).
--
-- `label` is a device name its own owner types (« iPhone de Jean ») and
-- is stored in clear, exactly like webauthn_credentials.device_label
-- above, which is the same datum for the same purpose.
--
-- No scout_year_id, and the reason is the one AGENTS.md § Database asks
-- for: a credential belongs to an ACCOUNT, not to a season. It must
-- survive the year boundary — a client that stopped synchronising every
-- 1 September would be a bug — and what the year decides is the role,
-- which is re-resolved on every single request and never stored here.
--
-- `revoked_at` rather than a delete: a revoked credential is evidence
-- that the device existed, and the copy it already pulled down is still
-- on it. `last_sync_at` is what lets the screen point at a credential
-- declared and never used — a valid credential lying around.
CREATE TABLE IF NOT EXISTS device_credentials (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_account_id INT UNSIGNED NOT NULL,
    label VARCHAR(100) NOT NULL,
    secret_hash CHAR(64) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_sync_at DATETIME NULL,
    revoked_at DATETIME NULL,
    -- The authentication lookup: every live credential of one account.
    INDEX idx_dc_account_live (user_account_id, revoked_at),
    CONSTRAINT fk_dc_account FOREIGN KEY (user_account_id) REFERENCES user_accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE login_attempts (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email_blind_index CHAR(64) NOT NULL,
    -- Blind index (never the raw address) of the client IP the attempt came
    -- from, so Core\Security\LoginThrottler can also slow a spray across
    -- MANY accounts from one source — which per-email counting alone never
    -- sees. Same HMAC treatment as every other searchable personal datum
    -- (SECURITY.md §5); NULL when no IP was available.
    ip_blind_index CHAR(64),
    attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_email_time (email_blind_index, attempted_at),
    INDEX idx_ip_time (ip_blind_index, attempted_at),
    -- LoginThrottler::purgeStale() deletes by age alone; without this the
    -- minute-ly purge would scan the whole table.
    INDEX idx_attempted_at (attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE settings (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    module_id VARCHAR(50),
    setting_key VARCHAR(100) NOT NULL,
    -- A core setting's own key, NULL on every module's row (issue #1808).
    -- `(module_id, setting_key)` below cannot keep a CORE setting
    -- (`module_id IS NULL`) single: NULL is never equal to NULL in a unique
    -- index, so two first registrations of the same core key both landed.
    -- This column is what makes the database refuse the second — a plain
    -- column SettingRepository::insert() writes (`setting_key` for a core
    -- row, NULL for a module's), because this schema's migration tooling has
    -- no generated column, and MySQL no partial or functional index that
    -- MariaDB shares. Rows older than it are filled, and the duplicates
    -- they may hold removed, by Core\Database\CoreSettingKeys on the
    -- migration that adds it.
    core_setting_key VARCHAR(100) NULL,
    setting_value TEXT,
    -- The value SettingRepository::upsert() was called with (i.e. the
    -- declared default from the register() call site) — kept in sync on
    -- every boot, even for rows that already existed, so
    -- Core\Maintenance\Task\ResetSettingsHandler can restore it later
    -- without needing to know what any given module's default "should" be.
    default_value TEXT,
    setting_type VARCHAR(20) NOT NULL DEFAULT 'text',
    label VARCHAR(200) NOT NULL,
    description TEXT NOT NULL,
    validation_regex VARCHAR(255),
    select_options JSON,
    editable BOOLEAN NOT NULL DEFAULT TRUE,
    sort_order INT NOT NULL DEFAULT 0,
    UNIQUE INDEX idx_module_key (module_id, setting_key),
    UNIQUE INDEX uq_settings_core_key (core_setting_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE event_log (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    logged_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    user_account_id INT UNSIGNED,
    ip_address VARCHAR(45),
    category VARCHAR(50) NOT NULL,
    event_type VARCHAR(100) NOT NULL,
    -- 'error' is written by Core\Http\ErrorHandler for an uncaught
    -- throwable, so a crash is consultable from /admin/journal and not
    -- only from whatever file error_log() happens to write to on a
    -- shared host (ARCHITECTURE.md §8.6).
    --
    -- 'warning' was added later, and not as a nicety: fourteen call sites
    -- across core and five modules were already writing it — a rejected
    -- statistics report, a booking mail that would not send, a mailbox
    -- over quota — and MySQL under STRICT_TRANS_TABLES refuses a value
    -- outside an ENUM, so every one of those paths threw a PDOException
    -- on a real installation while passing in tests, where SQLite's
    -- `level` is a plain TEXT. The endpoint that made it visible is the
    -- worst of them: the statistics intake is `role_min: public`, so its
    -- rejection path turned a bad request into a 500.
    level ENUM('info', 'warning', 'security', 'error') NOT NULL DEFAULT 'info',
    description VARCHAR(500) NOT NULL,
    context JSON,
    INDEX idx_logged_at (logged_at),
    INDEX idx_category (category),
    -- /admin/journal lists the distinct keys for its « Type » filter and
    -- filters on one (issue #1450), as it does for the category above.
    INDEX idx_event_type (event_type),
    INDEX idx_level (level),
    INDEX idx_user (user_account_id),
    INDEX idx_ip (ip_address),
    CONSTRAINT fk_el_user FOREIGN KEY (user_account_id) REFERENCES user_accounts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The photo of an identified LOGIN — what "Mon compte" sets, and what the
-- shared avatar draws wherever the site shows the person who is connected
-- (Core\Photo\AccountPhotoService, person_avatar() in Core\View\TwigFactory).
--
-- Its own table rather than a column on user_accounts, and deliberately
-- NOT scout-year-scoped, unlike member_photos below: a login is a person,
-- not a membership, and a face does not become wrong in September. One row
-- per account, replaced in place — the previous photo is a `files` row that
-- goes when it is replaced (Core\Photo\AccountPhotoService::setPhoto()).
--
-- No personal data of its own: an account id and a file id. The picture
-- itself is a `files` row like every other upload, served through
-- /files/{id} with role_min 'identified' (Core\File\FileAccessGuard), never
-- from under public/.
CREATE TABLE user_account_photos (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_account_id INT UNSIGNED NOT NULL,
    file_id INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE INDEX idx_uap_account (user_account_id),
    CONSTRAINT fk_uap_account FOREIGN KEY (user_account_id) REFERENCES user_accounts(id) ON DELETE CASCADE,
    CONSTRAINT fk_uap_file FOREIGN KEY (file_id) REFERENCES files(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The personal signature of an identified LOGIN (issue #926,
-- Core\Signature\PersonalSignatureService, ARCHITECTURE.md §8.125): the
-- image its owner chose to keep for signing documents in any module.
--
-- Keyed by the account and never by a member: one login may stand for
-- several members (a parent, their children, a leader's own record), and
-- none of them decides whose signature this is. One row per account,
-- replaced whole.
--
-- It would let anyone forge a signed document, so it is the most sensitive
-- thing an account keeps: a PNG re-encoded on the way in (no metadata of
-- the original survives, and never the dynamics of the stroke — speed,
-- pressure, order — which would make it biometric data), encrypted at rest
-- under its own context, never under a public address, read only by its
-- owner. Erased when they delete it, when the account is deactivated
-- (Core\Security\SuperAdminService::deactivate()) and, by the cascade,
-- with the account. A document already signed carries its own copy and is
-- never touched by any of these.
--
-- updated_at has no default: the repository always writes it, from PHP.
CREATE TABLE user_account_signatures (
    user_account_id INT UNSIGNED NOT NULL PRIMARY KEY,
    image_encrypted MEDIUMBLOB NOT NULL,
    updated_at DATETIME NOT NULL,
    CONSTRAINT fk_user_account_signatures_account
        FOREIGN KEY (user_account_id) REFERENCES user_accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Generic "photo per person per year" core component (ARCHITECTURE.md §8):
-- one row per (member, scout_year). Reused anywhere a person's photo needs to
-- track the site's current scout year — not specific to any one module.
CREATE TABLE member_photos (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    member_id INT UNSIGNED NOT NULL,
    scout_year_id INT UNSIGNED NOT NULL,
    file_id INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by INT UNSIGNED,
    UNIQUE INDEX idx_member_year (member_id, scout_year_id),
    CONSTRAINT fk_mp_member FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE CASCADE,
    CONSTRAINT fk_mp_year FOREIGN KEY (scout_year_id) REFERENCES scout_years(id),
    CONSTRAINT fk_mp_file FOREIGN KEY (file_id) REFERENCES files(id),
    CONSTRAINT fk_mp_created_by FOREIGN KEY (created_by) REFERENCES user_accounts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- "Photo of the staff" (all chiefs of a section, together) shown on the
-- Staffs page — same "one per person per year, fall back to the most
-- recent earlier one" precedent as member_photos above, just keyed by
-- section instead of member. See Core\Photo\SectionPhotoService.
CREATE TABLE section_staff_photos (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    section_id INT UNSIGNED NOT NULL,
    scout_year_id INT UNSIGNED NOT NULL,
    file_id INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by INT UNSIGNED,
    UNIQUE INDEX idx_section_year (section_id, scout_year_id),
    CONSTRAINT fk_ssp_section FOREIGN KEY (section_id) REFERENCES sections(id) ON DELETE CASCADE,
    CONSTRAINT fk_ssp_year FOREIGN KEY (scout_year_id) REFERENCES scout_years(id),
    CONSTRAINT fk_ssp_file FOREIGN KEY (file_id) REFERENCES files(id),
    CONSTRAINT fk_ssp_created_by FOREIGN KEY (created_by) REFERENCES user_accounts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Manual check-off state for the "Année scoute" transition workflow
-- (Core\ScoutYear\ScoutYearTransitionService). Most of that workflow's
-- steps are derived from a real signal the site can observe — members
-- imported, staff year set, every section photographed — and store
-- nothing here. This table exists for the steps whose work happens
-- somewhere the site cannot see at all (encoding into Desk, updating the
-- fees) or whose completion is a human judgement call (badges assigned,
-- trombinoscope reviewed): the only way those can ever read as done is
-- for someone to say so.
--
-- A row's presence *is* the "done" state; un-ticking deletes it. Keyed by
-- scout year, so next year's workflow starts blank on its own without any
-- reset step, exactly like the Départs marks the registration module
-- clears at each import.
--
-- step_key is a stable string (never a step number) so reordering or
-- inserting a step in the workflow never silently re-points an existing
-- row at a different step.
CREATE TABLE scout_year_transition_steps (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    scout_year_id INT UNSIGNED NOT NULL,
    step_key VARCHAR(50) NOT NULL,
    done_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    done_by INT UNSIGNED,
    UNIQUE INDEX idx_year_step (scout_year_id, step_key),
    CONSTRAINT fk_syts_year FOREIGN KEY (scout_year_id) REFERENCES scout_years(id) ON DELETE CASCADE,
    CONSTRAINT fk_syts_done_by FOREIGN KEY (done_by) REFERENCES user_accounts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Private per-member documents (member page "Documents privés" —
-- Core\Member\MemberDocumentService), e.g. a future fiscal attestation.
-- The file itself is stored encrypted-at-rest (Core\File\
-- EncryptedFileStorageService) with files.owner_member_id set to
-- member_id, which is what Core\File\FileAccessGuard actually enforces
-- download access on — this table is metadata only (title, which member/
-- year it belongs to), never a second access-control path. Storage +
-- listing only in this iteration; no generation or admin upload UI yet.
CREATE TABLE member_documents (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    member_id INT UNSIGNED NOT NULL,
    scout_year_id INT UNSIGNED NOT NULL,
    title VARCHAR(255) NOT NULL,
    file_id INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by INT UNSIGNED,
    INDEX idx_md_member (member_id),
    CONSTRAINT fk_md_member FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE CASCADE,
    CONSTRAINT fk_md_year FOREIGN KEY (scout_year_id) REFERENCES scout_years(id),
    CONSTRAINT fk_md_file FOREIGN KEY (file_id) REFERENCES files(id),
    CONSTRAINT fk_md_created_by FOREIGN KEY (created_by) REFERENCES user_accounts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- member_emails: additional email addresses for a member, beyond the one
-- imported from Desk (member_years.email_encrypted) — tied to the
-- persistent members entity, not member_years, so the list survives a
-- scout year change exactly like desk_id. Two sources:
-- - 'manual': added by the member themselves from their own member page.
--   Starts 'pending' until the emailed confirmation link is clicked (same
--   token scheme as magic_links: bin2hex(random_bytes(32)), hashed with
--   password_hash() before storage, 48h expiry — see Core\Member\
--   MemberEmailService::addEmail()/confirmEmail()).
-- - 'desk': a status override for the CURRENT Desk-imported address.
--   The Desk address lives in member_years and is never editable/deletable
--   by the member. This row is created lazily when resolving mail addresses
--   or recording an explicit status override, never at Desk import. It is
--   NOT an address of its own: no login or access lookup reads it (issue
--   #1100), and each Desk import deletes the row of an address the member
--   no longer has (Core\Member\StaleDeskEmailCleanup).
-- status: 'pending' (manual only, awaiting confirmation), 'valid' (usable
-- for login and personal messages — a 'manual' row; a 'desk' one only
-- leaves its member_years address usable), 'inactive' (explicitly disabled).
-- Group-mail consent is independent: mass_mail_suppressed_addresses is the
-- optional module's source of truth for every address. An unsubscribe never
-- changes this status or revokes login. Restoring group-mail consent leaves
-- pending, inactive and bounce states unchanged; restoring an inactive
-- login address does not change its group-mail consent.
CREATE TABLE member_emails (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    member_id INT UNSIGNED NOT NULL,
    email_encrypted BLOB NOT NULL,
    email_blind_index CHAR(64) NOT NULL,
    source ENUM('manual', 'desk') NOT NULL DEFAULT 'manual',
    status ENUM('pending', 'valid', 'inactive') NOT NULL DEFAULT 'pending',
    confirmation_token_hash VARCHAR(255),
    confirmation_expires_at DATETIME,
    -- Resend cooldown (module addendum: once every 5 minutes per address) —
    -- read from this column, never from session, so it holds across
    -- devices/tabs.
    last_confirmation_sent_at DATETIME,
    confirmed_at DATETIME,
    deactivated_at DATETIME,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    -- Duplicate email within the same member (any status) must reuse the
    -- existing row rather than create a second one — enforced here, not
    -- only in Service\MemberEmailService.
    UNIQUE INDEX idx_me_member_blind (member_id, email_blind_index),
    INDEX idx_me_blind (email_blind_index),
    CONSTRAINT fk_me_member FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- member_email_alert_log: one row per security alert sent about a secondary
-- address of a member — added, confirmed or reactivated (Core\Member\
-- MemberEmailService, issue #1531). Each alert e-mails every current
-- address of the member, and removing an address is silent, so an add,
-- remove, add loop would mail a co-parent without bound: past Core\Member\
-- MemberEmailService::SECONDARY_EMAIL_ALERTS_PER_WINDOW alerts in a rolling
-- day, the change still happens and is journaled, the e-mail is withheld.
-- Counted per MEMBER, not per account, because a confirmation is made by a
-- link and carries no session. The journal cannot count it: the member is
-- only in its JSON context. An id and an instant, never an address, and no
-- foreign key — a stale row of a deleted or merged member only ever counts
-- for nobody. Purged opportunistically on every write.
CREATE TABLE member_email_alert_log (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    member_id INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_member_email_alert_log_lookup (member_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Transversal roles assignable to chiefs/chief-d'unité (e.g. Infirmier,
-- Trésorier), configured once in Configuration générale and displayed on the
-- trombinoscope. See Core\Badge.
CREATE TABLE badges (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    -- Default badges (Infirmier, Trésorier) are seeded automatically and can
    -- never be deleted — only deactivated. Also true for the auto-generated
    -- "Référent {section}" badges below, for the same read-only-name/
    -- non-deletable behavior.
    is_default BOOLEAN NOT NULL DEFAULT FALSE,
    -- A deactivated badge is invisible everywhere and no longer assignable,
    -- but existing member_badges assignments are preserved.
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    -- Non-null exactly for an auto-generated "Référent {section}" badge —
    -- one per visible, non-Staff-d'U section (Core\Badge\BadgeService::
    -- syncSectionReferentBadges()), kept in sync with that section's name/
    -- visibility, and assignable only to Staff d'U members.
    referent_section_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE INDEX idx_name (name),
    UNIQUE INDEX idx_referent_section (referent_section_id),
    CONSTRAINT fk_badges_referent_section FOREIGN KEY (referent_section_id) REFERENCES sections(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Badge assignment: per member_year, so it's naturally scoped to a scout
-- year (see member_years) — the same member holds independent badge
-- assignments across different years, and history is preserved even after
-- a member_year is deactivated by a later import.
CREATE TABLE member_badges (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    member_year_id INT UNSIGNED NOT NULL,
    badge_id INT UNSIGNED NOT NULL,
    assigned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    assigned_by INT UNSIGNED,
    UNIQUE INDEX idx_member_badge (member_year_id, badge_id),
    CONSTRAINT fk_mb_member_year FOREIGN KEY (member_year_id) REFERENCES member_years(id) ON DELETE CASCADE,
    CONSTRAINT fk_mb_badge FOREIGN KEY (badge_id) REFERENCES badges(id),
    CONSTRAINT fk_mb_assigned_by FOREIGN KEY (assigned_by) REFERENCES user_accounts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A totem a staff member carries in ONE section for ONE scout year — the
-- Louveteaux' « Akela » (issue #722). Stored apart from the Desk totem
-- (`member_years.totem_encrypted`) so the import, which rewrites that one,
-- never touches it; keyed on the member-year, so a new year starts with
-- none and nothing is carried over. Encrypted at rest like the Desk totem:
-- it names a person as their section knows them.
CREATE TABLE member_section_totems (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    member_year_id INT UNSIGNED NOT NULL,
    section_id INT UNSIGNED NOT NULL,
    totem_encrypted BLOB NOT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_by INT UNSIGNED NULL,
    UNIQUE INDEX idx_mst_member_section (member_year_id, section_id),
    CONSTRAINT fk_mst_member_year FOREIGN KEY (member_year_id) REFERENCES member_years(id) ON DELETE CASCADE,
    CONSTRAINT fk_mst_section FOREIGN KEY (section_id) REFERENCES sections(id) ON DELETE CASCADE,
    CONSTRAINT fk_mst_updated_by FOREIGN KEY (updated_by) REFERENCES user_accounts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE module_registry (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    module_id VARCHAR(100) NOT NULL UNIQUE,
    enabled BOOLEAN NOT NULL DEFAULT FALSE,
    installed_version VARCHAR(20) NOT NULL,
    enabled_at DATETIME,
    enabled_by INT UNSIGNED,
    FOREIGN KEY (enabled_by) REFERENCES user_accounts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE scheduled_actions (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    module_id VARCHAR(50) NOT NULL,
    task_key VARCHAR(100) NOT NULL,
    reference VARCHAR(200),
    payload JSON,
    run_at DATETIME NOT NULL,
    status ENUM('pending', 'processing', 'done', 'failed', 'canceled') NOT NULL DEFAULT 'pending',
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    last_error TEXT,
    -- The account that triggered this task, if any (a human clicking
    -- "generate now") — NULL for tasks scheduled automatically (daily
    -- cron, no human requester to notify). SchedulerRunner::processOverdue()
    -- copies this into the payload passed to TaskHandlerInterface::handle()
    -- under the reserved 'requested_by_user_account_id' key, so any handler
    -- can call $context->notifications->notify() without every caller of
    -- SchedulerService::schedule()/scheduleAfter() having to remember to
    -- thread it through their own payload.
    requested_by_user_account_id INT UNSIGNED,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    executed_at DATETIME,
    -- When claimOverdue() flipped this row to 'processing'. Written on
    -- the claim, cleared on every way out of it (release, done, failed).
    --
    -- It exists so a row can be told "running" from "abandoned". Nothing
    -- ever re-claims a 'processing' row, so a handler killed outright —
    -- OOM, a shared host's max_execution_time, a power cut — used to
    -- leave its row processing forever; SchedulerService::seed() then
    -- read that row as a live chain and never re-armed, and the chain was
    -- dead in silence. SchedulerRepository::reclaimAbandoned() is what
    -- brings such a row back, and this column is how it knows the row has
    -- been sitting there rather than working (run_at answers "when was it
    -- due", which is not the same question and can be days earlier).
    --
    -- NULL on a 'processing' row means it was claimed before this column
    -- existed: the reaper falls back to run_at for those, which is the
    -- only thing it can read on an installation that has just migrated.
    claimed_at DATETIME,
    -- When SchedulerRunner actually STARTED this row's handler, as opposed
    -- to when claimOverdue() reserved it. A pass claims every due row at
    -- once and then runs them one by one, so a pass killed in the middle
    -- of its list (memory exhausted, process killed by the host) leaves
    -- two kinds of 'processing' row behind: the one that was running, and
    -- the ones it never reached. Only this column tells them apart.
    --
    -- Under the single-flight lock (CronPassLock) a pass that finds a row
    -- claimed (claimed_at set) but never started (this column NULL) knows
    -- no other pass can be about to start it, and hands it straight back
    -- to 'pending' (SchedulerRepository::releaseNeverStarted()). The row
    -- that WAS running keeps the RECLAIM_AFTER_HOURS delay of
    -- reclaimAbandoned(), and that reclaim counts an attempt.
    --
    -- Cleared whenever the row goes back to 'pending'; kept on a row that
    -- ended 'done' or 'failed', where it says when the run began.
    started_at DATETIME,
    INDEX idx_status_run (status, run_at),
    INDEX idx_status_claimed (status, claimed_at),
    INDEX idx_module_task (module_id, task_key),
    INDEX idx_module_ref (module_id, task_key, reference),
    CONSTRAINT fk_sa_requested_by FOREIGN KEY (requested_by_user_account_id) REFERENCES user_accounts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Web Push (Core\Notification, RFC 8030) — one row per subscribed device.
-- A user can have several (phone, laptop, ...); each is registered/dropped
-- independently by the browser's own PushManager. endpoint is a stable
-- identifier tied to a natural person's device, so — unlike Iteration 1,
-- which stored it as plaintext TEXT — it is encrypted like any other
-- personal-data field, with endpoint_blind_index alongside for the exact-
-- match lookups a WHERE on the encrypted column could never do (see
-- SECURITY.md §5, "never write WHERE on an encrypted field"). auth_key/
-- p256dh_key are per-device cryptographic secrets the browser generates
-- for message encryption (RFC 8291) — not personal data themselves, but
-- still encrypted at rest since they grant the ability to push to that
-- device. device_label (e.g. "Chrome sur Android", best-effort parsed
-- from the subscribing request's User-Agent) lets a member tell their
-- devices apart in "Mes appareils" without needing to decrypt anything for
-- display. last_success_at/failure_count/first_failure_at back the Web Push
-- sender's dead-subscription cleanup: a subscription goes on 404/410
-- immediately, and on other failures only once the streak counts at least
-- 10 of them AND its first one (first_failure_at) is at least 7 days old
-- (issue #2187, PushSubscriptionRepository::recordFailure()) — a success
-- resets the count to 0 and clears the date. Tied to user_accounts, never to
-- members — a push subscription belongs to a browser session, not a
-- scout profile. At most Core\Notification\NotificationService::
-- MAX_DEVICES_PER_ACCOUNT rows per account: a new registration past it
-- removes the oldest (issue #1529).
CREATE TABLE push_subscriptions (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_account_id INT UNSIGNED NOT NULL,
    endpoint BLOB NOT NULL,
    endpoint_blind_index CHAR(64) NOT NULL,
    auth_key BLOB NOT NULL,
    p256dh_key BLOB NOT NULL,
    device_label VARCHAR(200),
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_success_at DATETIME,
    failure_count INT UNSIGNED NOT NULL DEFAULT 0,
    first_failure_at DATETIME,
    INDEX idx_ps_user (user_account_id),
    INDEX idx_ps_endpoint (endpoint_blind_index),
    CONSTRAINT fk_ps_user FOREIGN KEY (user_account_id) REFERENCES user_accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- push_subscription_request_log: one row per request to register a device
-- for push (POST /api/push-subscription), for Core\Notification\
-- PushSubscriptionThrottle's per-account budget (issue #1529, SECURITY.md
-- §17). Each request makes the server resolve an address the member chose
-- and, if it is kept, POST to it on every notification. Same shape as
-- link_label_fetch_log: an id and an instant, never the address, purged
-- opportunistically on every request — a table read only within the hour
-- needs no scheduled task to stay small.
CREATE TABLE push_subscription_request_log (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_account_id INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_push_subscription_request_log_lookup (user_account_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- account_action_log: how often an account recently made a gesture that
-- writes to somebody else (issue #1934, Core\Security\AccountActionLog):
-- a mailing's test send, a seat request taken back, a family's change to a
-- meeting. An id, the caller's own key and an instant — never an address
-- nor what was written. Rows of more than a day go with the next one
-- written, whoever's it is.
CREATE TABLE account_action_log (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_account_id INT UNSIGNED NOT NULL,
    scope VARCHAR(100) NOT NULL,
    created_at DATETIME NOT NULL,
    INDEX idx_account_action_log_lookup (user_account_id, scope, created_at),
    INDEX idx_account_action_log_purge (created_at),
    CONSTRAINT fk_account_action_log_user FOREIGN KEY (user_account_id) REFERENCES user_accounts(id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- security_alert_slots: security-alert budgets as a fixed number of slots
-- per account and kind (issue #1531, Core\Security\
-- SecurityAlertSlotRepository): the « nouvel appareil de notification »
-- alerts of an account (AccountSecurityAlertService::
-- PUSH_DEVICE_ALERTS_PER_WINDOW) and the alerts every super admin receives
-- when one account is reactivated (SuperAdminService::
-- REACTIVATION_ALERTS_PER_WINDOW). An alert is sent only by the request
-- that claims a slot — an INSERT the primary key refuses to a second
-- claimant, or an UPDATE of a slot whose last claim left the 24-hour window
-- — so requests racing each other can never send more alerts than there are
-- slots. A slot whose alert reached nobody is given back. An id, a kind, a
-- number and an instant, never an address; a few rows per account at most.
CREATE TABLE security_alert_slots (
    user_account_id INT UNSIGNED NOT NULL,
    kind VARCHAR(40) NOT NULL,
    slot TINYINT UNSIGNED NOT NULL,
    claimed_at DATETIME NOT NULL,
    PRIMARY KEY (user_account_id, kind, slot)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- History of notifications dispatched via Core\Notification\
-- NotificationService::dispatch() (one row per recipient/member pair,
-- regardless of how many devices — or zero — actually received a push for
-- it; see notification_preferences below for per-recipient channel
-- resolution). type_id is the declared notification type this row was
-- sent for (Core\Notification\NotificationRegistry or a module's
-- module.json "notifications" section — see their own comments) — sending
-- an undeclared type is rejected at dispatch time, never silently
-- accepted. member_id is nullable and names the member this notification
-- is ABOUT, not who receives it (that's user_account_id) — a parent linked
-- to three children each getting a notification about their own activity
-- gets three separate rows, one per child. title/body are frozen text
-- composed once at send time (never re-rendered from live data later) and
-- almost always name a totem or a member — encrypted at rest per
-- SECURITY.md §5 even though the columns aren't in its nominative list,
-- since their CONTENT routinely is personal data even if the column
-- itself isn't. url is a same-origin path only ("/gallery/42"), never
-- personal data, so it stays plain. No scout_year_id — a notification is
-- a dated event, not an annual state, same reasoning as calendar_events/
-- sos_oncall_assignments (AGENTS.md "Database" section).
-- email_sent_at stamps the moment the email copy of this notification left,
-- for the recipients whose `email` channel resolved on at dispatch time
-- (Core\Notification\NotificationService). It is the idempotency guard, not
-- a delivery receipt: the scheduled sender claims a row by stamping it
-- BEFORE handing it to the mail transport, so a handler that is rescheduled
-- mid-batch, or run twice, can never send the same notification to somebody
-- a second time. NULL therefore means "no email copy was sent" for both
-- reasons — the channel was off, or the send has not happened yet — which is
-- all any caller needs to know. The push channel needs no equivalent: a
-- duplicate push replaces its predecessor in the device's tray, a duplicate
-- email does not.
-- shown_in_centre is 0 for a row that exists only to carry a push or an
-- e-mail: a type that must reach its reader outside the site
-- (NotificationType::$mustLeaveSite, issue #1579) still goes out by those
-- channels when the recipient has switched « Site » off, and the row they
-- are sent from must not then appear in the bell or the list. Such a row is
-- written already read, so the retention purge of read rows removes it.
CREATE TABLE notifications (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_account_id INT UNSIGNED NOT NULL,
    member_id INT UNSIGNED,
    type_id VARCHAR(100) NOT NULL,
    title BLOB NOT NULL,
    body BLOB NOT NULL,
    url VARCHAR(500),
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    read_at DATETIME,
    email_sent_at DATETIME,
    shown_in_centre TINYINT(1) NOT NULL DEFAULT 1,
    -- Who caused it, for whom and of which type, as one keyed fingerprint
    -- (issue #1934): what NotificationService counts to stop one person
    -- flooding another. A fingerprint and not the sender's id, so the row
    -- does not name them — some of these are reports. NULL when the site
    -- itself sends.
    sender_key CHAR(64) NULL,
    INDEX idx_notif_sender (sender_key, created_at),
    INDEX idx_notif_user (user_account_id),
    INDEX idx_notif_user_unread (user_account_id, read_at),
    INDEX idx_notif_type (type_id),
    CONSTRAINT fk_notif_user FOREIGN KEY (user_account_id) REFERENCES user_accounts(id) ON DELETE CASCADE,
    CONSTRAINT fk_notif_member FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Per-account, per-type channel overrides (Configuration > Notifications
-- preferences page). Absence of a row for a given (user_account_id,
-- type_id) means "use the type's declared default for every channel" —
-- rows are never pre-populated for every member/type combination, only
-- created the first time a member actually changes a channel away from
-- its default. Each channel column is independently nullable: NULL means
-- "not customized, still follows the type default" even when the row
-- exists because another channel of the SAME type was customized — a
-- member toggling only "push" for a type must not silently pin "in_app"/
-- "email" to whatever their current default happened to be. A channel the
-- type declares locked (`"on"`/`"off"` in module.json, forced) is never
-- writable here regardless of what a request sends — enforced in
-- Core\Notification\NotificationPreferenceService, not by a DB constraint.
CREATE TABLE notification_preferences (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_account_id INT UNSIGNED NOT NULL,
    type_id VARCHAR(100) NOT NULL,
    in_app TINYINT(1),
    push TINYINT(1),
    email TINYINT(1),
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE INDEX idx_np_user_type (user_account_id, type_id),
    CONSTRAINT fk_np_user FOREIGN KEY (user_account_id) REFERENCES user_accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- On-demand backups (Core\Maintenance\BackupService), Configuration >
-- Maintenance. file_id/db_dump_file_id reference the generic files table
-- (served via FileAccessGuard, /files/{id}, role_min admin) rather than
-- owning file storage directly — a backup IS a file like any other, just
-- one this app generated instead of a user uploading it. db_dump_file_id
-- is only ever set for a 'full_*'/'auto_*' backup (the standalone
-- database-only export, kept separate so a full backup's DB portion can
-- be restored on its own without touching the file archive) — a
-- 'database'-type backup instead uses file_id directly for its one dump
-- file. requested_by is NULL for backups the app creates on its own
-- (auto_update/auto_reset, iterations 3/4) — no admin to notify.
CREATE TABLE backups (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    -- 'portable' is the one type whose archive carries
    -- storage/keys/master.key and storage/config/secrets.enc, each under
    -- its own AES-256-GCM envelope (Core\Maintenance\Portable\
    -- SecretEnvelope). Every other archive deliberately excludes them, and
    -- is therefore restorable onto this installation and nowhere else.
    type ENUM('database', 'full_config', 'full_no_gallery', 'full_with_gallery', 'auto_update', 'auto_reset', 'auto_restore', 'auto_backup', 'portable') NOT NULL,
    file_id INT UNSIGNED,
    db_dump_file_id INT UNSIGNED,
    status ENUM('pending', 'in_progress', 'completed', 'failed') NOT NULL DEFAULT 'pending',
    requested_by INT UNSIGNED,
    error_message VARCHAR(500),
    -- SHA-256 of each of the two files, written once when the backup
    -- completes and never again (Core\Maintenance\BackupIntegrity). Nothing
    -- verifies that a backup ALREADY ON DISK is still readable otherwise:
    -- an upload is validated as it arrives, but a stored archive is only
    -- ever opened on the day somebody needs it, which is the worst day to
    -- discover it was truncated — and truncation is exactly what a full
    -- quota produces.
    --
    -- NULL means "taken before this existed", which is not the same as
    -- "corrupt" and must never be reported as one: an installation
    -- upgrading with five older backups would light the alert on day one,
    -- which is how an alert stops being read.
    archive_sha256 CHAR(64),
    db_dump_sha256 CHAR(64),
    -- What the last verification pass found. 'missing' and 'corrupt' are
    -- deliberately distinct: a file that vanished and a file that changed
    -- under us are different accidents with different causes, and telling
    -- an operator "illisible" for both would hide which one happened.
    integrity_status ENUM('unknown', 'intact', 'missing', 'corrupt', 'unverifiable') NOT NULL DEFAULT 'unknown',
    integrity_checked_at DATETIME,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at DATETIME,
    INDEX idx_backups_created (created_at),
    -- The verification pass takes the least recently checked first, so that
    -- an installation with more backups than one pass can hash still gets
    -- round to all of them.
    INDEX idx_backups_integrity (integrity_checked_at),
    CONSTRAINT fk_backups_file FOREIGN KEY (file_id) REFERENCES files(id) ON DELETE SET NULL,
    CONSTRAINT fk_backups_db_dump_file FOREIGN KEY (db_dump_file_id) REFERENCES files(id) ON DELETE SET NULL,
    CONSTRAINT fk_backups_requested_by FOREIGN KEY (requested_by) REFERENCES user_accounts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per "Installer la mise à jour" run (Core\Maintenance\Task\
-- InstallUpdateHandler). backup_id points at the automatic safety backup
-- (type 'auto_update' in the `backups` table above) taken before the
-- install starts — used to roll back if any step from downloading through
-- the VERSION file write fails. requested_by is who clicked "Installer"
-- (always a human here, unlike backups.requested_by).
CREATE TABLE update_history (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    version_from VARCHAR(20) NOT NULL,
    version_to VARCHAR(20) NOT NULL,
    status ENUM('pending', 'backing_up', 'downloading', 'installing', 'migrating', 'completed', 'failed', 'rolled_back', 'skipped') NOT NULL DEFAULT 'pending',
    dependencies_changed BOOLEAN NOT NULL DEFAULT FALSE,
    error_message VARCHAR(500),
    backup_id INT UNSIGNED,
    requested_by INT UNSIGNED,
    started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    -- Last sign of life, not last status change: every step of an install
    -- stamps it, and so does every migration slice run for it. The
    -- abandoned-update watchdog (Core\Maintenance\UpdateHistoryRepository
    -- ::STALE_AFTER_MINUTES) measures from here rather than from
    -- started_at, so an update that is genuinely still working is never
    -- declared abandoned purely for having taken a while. NULL on rows
    -- that predate the column; the watchdog falls back to started_at.
    progress_at DATETIME,
    completed_at DATETIME,
    INDEX idx_update_history_started (started_at),
    CONSTRAINT fk_update_history_backup FOREIGN KEY (backup_id) REFERENCES backups(id) ON DELETE SET NULL,
    CONSTRAINT fk_update_history_requested_by FOREIGN KEY (requested_by) REFERENCES user_accounts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Generic short-URL redirector (Core\Url\ShortUrlService) — not tied to any
-- module. target_url is always an internal path (e.g. /news/12), resolved
-- and 302-redirected by GET /s/{code}. Introduced for the news module's
-- poster QR codes and confirmation-email edit links, but reusable by any
-- future module that needs a short, typeable/scannable link.
-- target_url is encrypted at rest: several callers shorten URLs that
-- embed bearer tokens (a retro board's /r/{token}, a news response's
-- edit link), so a plaintext column would hand working credentials to
-- any DB read even after the tokens themselves are protected. Lookup is
-- always by code, so no blind index is needed.
CREATE TABLE short_urls (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(10) NOT NULL UNIQUE,
    target_url_encrypted BLOB NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by INT UNSIGNED,
    CONSTRAINT fk_su_created_by FOREIGN KEY (created_by) REFERENCES user_accounts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Configuration > Redirections d'URL (Core\Url\Redirect): an old address
-- of this site, and the page of this site it leads to. Consulted only when
-- no route answers.
--
-- `source_hash` is the SHA-256 of `source_path`: an exact, short index
-- whatever this table's collation thinks of case and accents.
-- `required_params` is a JSON object of the parameters the old address must
-- carry, sorted by name; with its own hash it makes the same rule twice
-- impossible. Two rules that merely overlap are refused by
-- RedirectRuleService, and answer nothing if they exist anyway.
--
-- `use_count` and `last_used_on` say when an old link is no longer
-- followed. The day, never the time, and nothing about the visitor. The
-- addresses and parameters are typed by a superadmin and may name somebody
-- (docs/privacy/inventory.md).
CREATE TABLE url_redirects (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    source_path VARCHAR(500) NOT NULL,
    source_hash CHAR(64) NOT NULL,
    required_params TEXT NOT NULL,
    params_hash CHAR(64) NOT NULL,
    destination VARCHAR(1000) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    use_count INT UNSIGNED NOT NULL DEFAULT 0,
    last_used_on DATE NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL,
    UNIQUE INDEX uq_url_redirects_rule (source_hash, params_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Core\Security\HumanCheck: generic anti-bot protection for a public form
-- submitted by a non-identified session (ARCHITECTURE.md §8) — the third
-- barrier's per-IP sliding-window counter. Short-lived rows only, purged
-- by Task\PurgeHumanCheckRateLimitsHandler once past the configured
-- window. ip_hash is a one-way HMAC (Core\Security\EncryptionService::
-- blindIndex(), same technique as every other blind-indexed lookup in
-- this codebase, e.g. modules/retro's retro_rate_limits) — the real IP
-- address, personal data, is never stored.
CREATE TABLE human_check_rate_limits (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ip_hash CHAR(64) NOT NULL,
    form_key VARCHAR(60) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_human_check_rate_limits_lookup (ip_hash, form_key, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- firewall_sources: what the application firewall knows of one source
-- (#2108, Core\Security\Firewall). `source_hash` is the blind index of an
-- IPv4 address or an IPv6 /64, never the address: that one is read from
-- event_log, which already holds it. No path, no parameter — `reason` is the
-- name of a rule and `reason_detail` a label of ProbePaths' own list.
--
-- The primary key is the hash itself: it is the one thing every request
-- without a signed-in account looks up, and the only read it costs.
-- `expires_at` is when Core\Security\Firewall\Task\PurgeFirewallHandler may
-- delete the row: an hour after a few 404, seven days after a suspicious
-- request, thirty after an offence. `is_listed` and `reputation_*` are the
-- second opinion (Core\Security\Firewall\SecondOpinion): the score is
-- cleared after a day. `confirmed_by` is who confirmed the offence, a name
-- without a score, cleared once the source is no longer held back.
CREATE TABLE firewall_sources (
    source_hash CHAR(64) NOT NULL PRIMARY KEY,
    score INT UNSIGNED NOT NULL DEFAULT 0,
    score_since DATETIME NULL,
    not_found_count INT UNSIGNED NOT NULL DEFAULT 0,
    csrf_count INT UNSIGNED NOT NULL DEFAULT 0,
    burst_since DATETIME NULL,
    tier TINYINT UNSIGNED NOT NULL DEFAULT 0,
    tier_until DATETIME NULL,
    offence_count INT UNSIGNED NOT NULL DEFAULT 0,
    last_offence_at DATETIME NULL,
    last_hit_at DATETIME NULL,
    reason VARCHAR(40) NULL,
    reason_detail VARCHAR(60) NULL,
    is_listed TINYINT(1) NULL,
    reputation_service VARCHAR(20) NULL,
    reputation_score TINYINT UNSIGNED NULL,
    reputation_at DATETIME NULL,
    confirmed_by VARCHAR(20) NULL,
    journaled_at DATETIME NULL,
    expires_at DATETIME NOT NULL,
    INDEX idx_firewall_sources_tier_until (tier_until),
    INDEX idx_firewall_sources_last_hit_at (last_hit_at),
    INDEX idx_firewall_sources_expires_at (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- firewall_used_puzzles: the proofs of work already handed in, kept until the
-- puzzle would have expired anyway (five minutes). The primary key is what
-- refuses the second use, even when both arrive at once.
CREATE TABLE firewall_used_puzzles (
    challenge CHAR(64) NOT NULL PRIMARY KEY,
    expires_at DATETIME NOT NULL,
    INDEX idx_firewall_used_puzzles_expires_at (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- firewall_credentials: the CrowdSec integration's access and the key of each
-- reputation service, one row each, encrypted like every other secret.
CREATE TABLE firewall_credentials (
    service VARCHAR(20) NOT NULL PRIMARY KEY,
    secret_encrypted BLOB NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- firewall_daily_counts: how many requests each detector recognised on a day,
-- how many were set aside, and how many lookups each reputation service was
-- sent (that day in UTC).
-- A date, a name and a number: no source, nothing personal.
CREATE TABLE firewall_daily_counts (
    count_date DATE NOT NULL,
    counter VARCHAR(40) NOT NULL,
    total INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (count_date, counter)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- gallery_link_preview_cache: what a page said about itself (Open Graph
-- title, description and raw og:image URL, and its own <title>) for a URL,
-- keyed by a plain SHA-256 of the URL — a URL is not personal data
-- (SECURITY.md §5), so unlike files.owner_member_id-style lookups this
-- needs no HMAC blind index, just a fixed-length dedup key. Consulted by
-- Core\Http\LinkPreviewService (the sole implementation of
-- Core\Http\LinkPreviewFetcher) so that two posts linking the same page —
-- in the same group or different ones — and the link dialog's « baguette
-- magique » asked twice about one address don't each re-scrape it.
-- Deliberately caches metadata only, never a downloaded image: the served
-- preview image is a `files` row the CALLING module stores itself, scoped
-- to its own access-control domain (e.g. groups' owner_type
-- 'discussion_group' — Modules\Groups\File\GroupFileOwnershipChecker) — a
-- shared, ungated image cached here once and reused across groups would
-- leak a private group's link preview to a viewer with no membership in
-- it. Re-downloading the (SSRF-protected, size-capped) image on every
-- cache hit costs one bounded outbound fetch; it is the price of keeping
-- each group's copy properly gated.
--
-- **A core table with the gallery's prefix, on purpose.** It was born in
-- modules/gallery/schema.sql and moved here with the scraper (issue #840:
-- the rich-text editors need it, and they cannot depend on a module a unit
-- may switch off). It kept its name on the way, as fees_roster_snapshots
-- did (ARCHITECTURE.md §8.74): Core\Database\SchemaComparator never drops
-- a table, so a renamed one would leave the old one behind, full, on
-- every installation that already has it.
--
-- No scheduled purge task: Core\Http\LinkPreviewCacheRepository deletes
-- rows past TTL_HOURS as a side effect of every write instead (same
-- "purge opportunistically" choice as Service\StorageLocationService's own
-- health-check caching), which is enough to bound this table's size given
-- how infrequently links are fetched.
CREATE TABLE gallery_link_preview_cache (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    url_hash CHAR(64) NOT NULL,
    title VARCHAR(255) NULL,
    html_title VARCHAR(255) NULL,
    description TEXT NULL,
    image_url VARCHAR(500) NULL,
    fetched_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE INDEX idx_glpc_url_hash (url_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- link_label_fetch_log: one row per request to the link dialog's
-- « baguette magique » (POST /api/lien/libelle, issue #840), which reads
-- the page at an address the visitor typed. Every such request is an
-- outbound fetch made on somebody's behalf, and SECURITY.md §17 throttles
-- them per person, so an account cannot turn the button into a way to make
-- the server hammer a third party or probe its network.
--
-- Per account, like help_assistant_rate_limits: the route is role_min
-- identified, so there is always an account to count against. The row
-- holds an id and an instant and never the address — what somebody linked
-- to is nobody's business here. Purged opportunistically by
-- Core\Http\LinkLabelResolver on every request, as the groups module's
-- discussion_group_link_fetch_log is: a table read only within the hour
-- needs no scheduled task to stay small.
CREATE TABLE link_label_fetch_log (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_account_id INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_link_label_fetch_log_lookup (user_account_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- help_assistant_rate_limits: how many questions one account has put to
-- the help assistant, one row each (ARCHITECTURE.md §8.87). Same shape
-- and same purpose as human_check_rate_limits above — an LLM call costs
-- the unit money at its provider, so the number one account can start in
-- an hour is bounded.
--
-- Per account rather than per IP: the assistant is role_min chief, so
-- there is always a signed-in account to charge, and an IP hash would
-- bill a whole staff sharing one connection as one person.
--
-- The row holds an id and an instant and nothing else. It never holds the
-- question: that is free text a human typed and can carry a name, an
-- address or an amount (SECURITY.md §11). The quota counts, it does not
-- remember. Core\Help\Assistant\Task\PurgeHelpAssistantHandler drops
-- rows past the window daily.
CREATE TABLE help_assistant_rate_limits (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_account_id INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_help_assistant_rate_limits_lookup (user_account_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- help_assistant_cache: answers already produced, so the same question
-- asked twice costs one LLM call instead of two.
--
-- The key is a FINGERPRINT, never the question: a SHA-256 of the
-- normalised question + the role + the application version. The row can
-- answer "have I seen this exact question" and nothing else, which is what
-- SECURITY.md §11 requires of free text; a stored question would be a
-- table of what the unit's chiefs worry about.
--
-- The role is in the key because two roles asking the same words are two
-- different questions — the catalogue they were answered from differs, so
-- the answers are not interchangeable. The application version is in it
-- because the corpus only changes at a release, which makes invalidation
-- free: a release changes every key at once, with no version column and
-- no cache-busting call anywhere (the help index cache is keyed the same
-- way, ARCHITECTURE.md §8.64).
CREATE TABLE help_assistant_cache (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    fingerprint CHAR(64) NOT NULL UNIQUE,
    answer TEXT NOT NULL,
    topic_ids TEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_help_assistant_cache_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- geocoding_cache: addresses already looked up while a form was being
-- filled in (Core\Geo\AddressLocator, issue #642), so the same place asked
-- twice costs Nominatim one request instead of two.
--
-- The key is a FINGERPRINT — a SHA-256 of the lower-cased address — never the
-- address itself: the cache recognises a line, it does not remember it.
-- A NULL point is an answer too (« nothing found »), kept for hours rather
-- than months. Core\Geo\Task\PurgeGeocodingHandler drops old rows daily.
CREATE TABLE geocoding_cache (
    fingerprint CHAR(64) NOT NULL PRIMARY KEY,
    latitude DECIMAL(9, 6) NULL,
    longitude DECIMAL(9, 6) NULL,
    looked_up_at DATETIME NOT NULL,
    INDEX idx_geocoding_cache_looked_up (looked_up_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- geocoding_lookups: one row per address lookup Core\Geo\AddressLocator
-- queued for Nominatim, so that only an account's latest one is sent — a
-- waiting lookup gives up once a newer row of the same account exists
-- (issue #692; it used to feed a per-account quota, since dropped). An
-- answer served from geocoding_cache creates none. An id and an instant,
-- never the address.
CREATE TABLE geocoding_lookups (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_account_id INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_geocoding_lookups_lookup (user_account_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- getting_started_settled_steps: the steps of the home page's « Bien
-- démarrer dans votre unité » card (ARCHITECTURE.md §8.131, #1812) that
-- this account marked « C'est fait » or « Pas utile ».
--
-- Only the steps whose state the site cannot know are ever written here —
-- subscribing an agenda to the personal feed, adding a family address —
-- and both answers settle a step the same way, so neither is stored: the
-- row says « do not show this step again » and nothing about what the
-- person did. The steps the site CAN read (the app installed, a key, the
-- notifications) are deduced every time and never written.
--
-- step is a code (Core\GettingStarted\GettingStartedStep), never a foreign
-- key; one row per account and step, deleted with the account.
CREATE TABLE getting_started_settled_steps (
    user_account_id INT UNSIGNED NOT NULL,
    step VARCHAR(32) NOT NULL,
    settled_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_account_id, step),
    CONSTRAINT fk_gsss_user FOREIGN KEY (user_account_id)
        REFERENCES user_accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- help_topics_seen: which discovery tips an account has already been
-- shown (« Le saviez-vous ? », ARCHITECTURE.md §8.95).
--
-- A preference, not a reading trace. §8.64 locks "no journaling of help
-- consultation" and discovery does not get an exception: nothing here is
-- ever displayed to anybody but the account it belongs to, there is no
-- counter, no per-topic audience figure and no event_log row. What it
-- exists for is the single question the dialog asks — is there still a
-- topic this account has never been offered? — and « Ne plus me proposer
-- d'astuces » is expressed by filling it rather than by a second mute
-- flag, so a promotion or a newly enabled module brings the dialog back
-- on its own.
CREATE TABLE help_topics_seen (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_account_id INT UNSIGNED NOT NULL,
    -- The help topic's id, and never a foreign key: a topic is a file
    -- shipped in the release, not a row. An id left orphaned by a removed
    -- module or a renamed topic is inert — it matches nothing in the
    -- corpus, costs one row, and is deliberately never purged.
    topic_id VARCHAR(100) NOT NULL,
    seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE INDEX idx_hts_user_topic (user_account_id, topic_id),
    CONSTRAINT fk_hts_user FOREIGN KEY (user_account_id)
        REFERENCES user_accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- entity_changes: the per-entity change history any module can render on
-- an entity's own page (ARCHITECTURE.md §8.65). Deliberately NOT the
-- journal: `event_log` is a global administrative log that forbids
-- personal data and has no entity anchor, so it can answer "what happened
-- on this installation" but never "what happened to THIS camp". Both
-- coexist; a sensitive action typically writes to each, one line for the
-- administrator and one for the entity's own timeline.
--
-- entity_type/entity_id mirror the files.owner_type/owner_id pair: a
-- loose reference with no FK, because the referenced table varies by
-- entity_type and a module's tables come and go with the module.
CREATE TABLE entity_changes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    entity_type VARCHAR(50) NOT NULL,
    entity_id INT UNSIGNED NOT NULL,

    -- Machine name of what changed ('price', 'status', 'dates'), never the
    -- label shown to a reader: the module owns the wording and can change
    -- it without rewriting its history.
    field_key VARCHAR(60) NOT NULL,

    -- Encrypted unconditionally, including values that are not personal
    -- data in themselves (a price, a status). One uniform rule beats a
    -- per-field classification nobody maintains — and a history is exactly
    -- where an innocuous-looking field ends up carrying a name someone
    -- typed into it. The accepted cost is that this table is NOT
    -- searchable or filterable on its values; it is read one entity at a
    -- time, newest first, which needs no index on them.
    from_value BLOB NULL,
    to_value BLOB NULL,

    -- An optional human sentence ("Contact ajouté"), shown under the
    -- from → to line when the change needs words the two values can't
    -- carry on their own.
    summary BLOB NULL,

    -- Who or what produced the change. 'human' is someone acting in the
    -- interface; 'email' an inbound message; 'ai' a model's suggestion a
    -- human accepted; 'system' the application on its own.
    source ENUM('human', 'email', 'ai', 'system') NOT NULL DEFAULT 'human',

    -- Opaque to this table: whatever lets the recording module point back
    -- at the origin (an inbound message id, a task run). Never rendered
    -- raw — the module turns it into a link if it wants one.
    source_reference VARCHAR(190) NULL,

    -- Null means nobody did it: an automatic entry, which the timeline
    -- renders differently. Kept distinct from "the account was deleted"
    -- only by the source column, which is why source is NOT NULL.
    actor_user_account_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    INDEX idx_entity_changes_entity (entity_type, entity_id, created_at),
    CONSTRAINT fk_entity_changes_actor
        FOREIGN KEY (actor_user_account_id) REFERENCES user_accounts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- member_notes: dated, free-text staff notes about one PERSON — the
-- « Notes internes » block of the admin member page (/admin/members/{id},
-- Core\Member\MemberNoteService). Nothing on the site covered this
-- before: registration_requests.internal_notes_encrypted covers a
-- registration request, and nothing covered the person once they became
-- a member.
--
-- Keyed on members.id, the PERSISTENT identity, never member_years.id —
-- a note about a person survives the scout year that saw it written,
-- same reason as files.owner_member_id. That makes it the exception the
-- "every member-related table carries a scout_year_id" rule allows for
-- (AGENTS.md § Database): the entry's own date is already the temporal
-- marker, and a note tied to a year would vanish from the person it was
-- written about every September.
--
-- Dated ENTRIES, not one field. A registration request lives a few
-- weeks; a member stays ten years and passes through several staffs. A
-- single field overwrites: the 2026 Baladins chief would silently
-- replace what the Louveteaux chief wrote in 2023, and nobody would know
-- anything had gone. Each entry carries its author and its date, which
-- is what gives the history its meaning.
--
-- **This is probably the most sensitive free text on the site** —
-- "allergie signalée par la maman", "parents séparés", "à ne pas laisser
-- seul avec X". BLOB + encrypted via Core\Security\EncryptionService,
-- encrypted and decrypted ONLY in Repository\MemberNoteRepository. It
-- never reaches the journal (the member id and the note id are enough),
-- never an error message, never a trace, never an export, and never the
-- member or their parents.
--
-- No blind index: these are never searched, only listed for one member.
CREATE TABLE IF NOT EXISTS member_notes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    member_id INT UNSIGNED NOT NULL,
    body BLOB NOT NULL,
    -- The account that wrote it. ON DELETE SET NULL rather than CASCADE:
    -- losing the author must never lose the note, which is a fact about
    -- the member and not about the person who typed it. The page then
    -- renders an unnamed author rather than dropping the entry.
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    -- Set explicitly by the Repository on edit — no "ON UPDATE
    -- CURRENT_TIMESTAMP", which the migration system's ColumnDefinition
    -- does not model (same note as news_articles.updated_at).
    updated_at DATETIME NULL,
    INDEX idx_member_notes_member (member_id, created_at),
    CONSTRAINT fk_member_notes_member FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE CASCADE,
    CONSTRAINT fk_member_notes_author FOREIGN KEY (created_by) REFERENCES user_accounts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Customised automatic e-mails (Core\Mail\Template, ARCHITECTURE.md
-- §8.7bis).
--
-- **No row means no customisation**, and that is the whole design: the
-- e-mail is then rendered from the Twig template shipped with the
-- application, so it keeps benefiting from every update. A row exists
-- only once an administrator has changed something, and from then on it
-- wins, definitively and silently — « Revenir au gabarit par défaut »
-- deletes it and puts the e-mail back on the update path. Nothing is
-- versioned, nothing is diffed, and there is no third state.
--
-- `template_id` is the registry's own id — `magic_link`,
-- `rental.acknowledgement` — and is UNIQUE because one e-mail has one
-- customisation. It carries no foreign key on purpose: a module's
-- e-mails are declared in its manifest, not in a table, and disabling
-- the module must leave its customisation alone rather than destroy it.
--
-- Not personal data and not encrypted: these are template texts an
-- administrator typed, the same kind of content as an editable page
-- block. `body_html` is sanitised (Core\Security\HtmlSanitizer) BEFORE
-- it is written, like every other rich text (SECURITY.md §7), and is
-- never evaluated as Twig on the way out — it is substituted as a
-- string, which is the only thing standing between an administration
-- page and code execution.
CREATE TABLE IF NOT EXISTS email_template_overrides (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    template_id VARCHAR(120) NOT NULL,
    subject VARCHAR(255) NOT NULL,
    body_html MEDIUMTEXT NOT NULL,
    -- Set explicitly by the Repository on edit — no "ON UPDATE
    -- CURRENT_TIMESTAMP", which the migration system's ColumnDefinition
    -- does not model (same note as member_notes.updated_at).
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    -- ON DELETE SET NULL rather than CASCADE: losing the account that
    -- last edited an e-mail must never delete the wording the unit is
    -- sending.
    updated_by INT UNSIGNED NULL,
    UNIQUE KEY uniq_email_template_overrides_template (template_id),
    CONSTRAINT fk_email_template_overrides_author FOREIGN KEY (updated_by) REFERENCES user_accounts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- sent_email_claims: one row per (kind of e-mail, recipient) that a
-- background handler has already written to, so a REPLAY does not write
-- again (issue #246).
--
-- Why it exists. Core\Scheduler\SchedulerRunner marks a task done only
-- AFTER handle() returns, so an abrupt stop between an effect and that
-- mark — a time limit, an OOM, a deploy, a fatal — replays the whole
-- handler. For a handler that computes a total that is harmless; for a
-- handler that sends e-mails it means the unit's families receive the
-- same message twice, which is the one failure mode a scout unit's
-- parents actually notice.
--
-- Core\Notification\NotificationRepository::claimForEmail() already
-- solved this for notifications, with a conditional UPDATE on the
-- notification's own row. The three handlers this table serves have no
-- such row: their recipients are RECOMPUTED on every run (the families
-- who have not answered, the staff of a section, a batch of form
-- responses). This is that same claim, kept beside the send rather than
-- inside a domain table none of them share.
--
-- What a row holds. `scope` names the e-mail AND its occurrence
-- (`registration.reenrollment.opening:2026-09-30`), `recipient_key` an
-- identifier of the person within it — a member id, a member_year id, a
-- form response id. Never an address: an e-mail address is personal data
-- (SECURITY.md §11) and an id says everything the claim needs.
--
-- The claim is taken BEFORE the transport is called, for the reason
-- claimForEmail() gives: a send that then fails is one message somebody
-- misses, which is recoverable; a mark written afterwards sends twice
-- every time the process dies mid-flush, which is not. A send never
-- attempted at all (no address, no transport) releases its claim.
--
-- Core\Mail\Task\PurgeSentEmailClaimsHandler drops rows past the
-- retention window daily: a claim outlives its own occurrence by months
-- and is dead weight after that.
CREATE TABLE sent_email_claims (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    scope VARCHAR(190) NOT NULL,
    recipient_key VARCHAR(190) NOT NULL,
    claimed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_sent_email_claims_recipient (scope, recipient_key),
    INDEX idx_sent_email_claims_claimed_at (claimed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Operational alerts: one row per check, holding whether it is currently
-- ARMED or TRIGGERED (Core\Alert, ARCHITECTURE.md §8.97).
--
-- The state is the whole point. A check that merely notified « disque à
-- 92 % » on every scheduler pass would be switched off within three days,
-- and the alert would then not exist on the day it mattered. So a
-- notification goes out on the armed → triggered transition and at that
-- moment only, and the row re-arms only once the value has come back under
-- a threshold STRICTLY LOWER than the one that triggered it
-- (docs/exigences-non-fonctionnelles.md §4). Without that gap a value
-- oscillating around a single threshold notifies in a loop, which is the
-- same failure arrived at from the other side.
--
-- `alert_key` is the primary key, and it is a natural one — 'disk_usage',
-- 'cron_silent'. Every other table here carries a surrogate id; this one
-- has nothing to say that the key does not, there is exactly one row per
-- check for the life of the installation, and an auto-increment column
-- would only add a second way to name the same thing. Note that
-- Core\Database\SchemaComparator skips primary-key changes entirely
-- (AGENTS.md § Database), so this choice is not revisable in place: a
-- later change of key would need a new table.
--
-- `last_reading` is the reading as the screen would print it (« 92 % »,
-- « 14 jours »), not a number — it is displayed and journaled, never
-- compared. Comparing is the check's job, against thresholds it holds.
--
-- It was `last_value` first, and MySQL 8 refused the table: `LAST_VALUE`
-- is a reserved word there (the window function, reserved since 8.0.2)
-- and is NOT reserved in MariaDB. So the statement parsed on the
-- production engine and on this container, and failed only in CI's
-- `test` job — nineteen errors in one class, all « syntax error near
-- 'last_value' ». Renamed rather than back-quoted: a quoted reserved
-- word works until the next person writes the column name in a query
-- without the quotes, and there is no reason to keep the landmine for a
-- table nobody had shipped yet.
CREATE TABLE IF NOT EXISTS operational_alerts (
    alert_key VARCHAR(64) PRIMARY KEY,
    state ENUM('armed', 'triggered') NOT NULL DEFAULT 'armed',
    triggered_at DATETIME,
    last_notified_at DATETIME,
    last_reading VARCHAR(255),
    -- The subjects already announced while the alert has been triggered,
    -- a JSON list (issue #1358): the advisory identifiers of a host
    -- security check, so a NEW advisory on a component already in alert
    -- is announced once, and the same set never twice. NULL for every
    -- other check.
    notified_subjects TEXT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Outbound mail transport (Core\Mail\Transport, ARCHITECTURE.md §8.106).
--
-- The site used to know exactly one SMTP relay. When it stopped
-- answering — or when a 400-recipient mailing had spent its daily quota
-- — the magic links stopped with it, and nobody could sign in any more,
-- including the super-admin who would have come to repair it. Three
-- ordered chains of providers, one per delivery lane, are what removes
-- that single point of failure.
-- ---------------------------------------------------------------------

-- One relay the site may send through.
--
-- **No connection detail is stored here.** Host, port, user and password
-- all live in `secrets.enc` under this row's `secret_prefix`, read
-- through Core\Mail\Transport\ProviderConnections: a credential in
-- `settings` would render on Configuration > Réglages, greyed or not,
-- and a credential in a table is one `SELECT` away from a support
-- archive. The first provider of an installation carries the prefix
-- `smtp`, which is to say the historic `smtp_host`/`smtp_port`/
-- `smtp_user`/`smtp_password` keys the setup wizard has always written —
-- so the wizard and the Fournisseurs page edit ONE storage and can never
-- drift apart. Every later provider gets `mail_provider_<id>`.
--
-- The LOCAL send is deliberately NOT a row here. It is a permanent entry
-- of all three chains (id 0 everywhere below), which is what makes
-- « jamais supprimable » structural rather than a check somebody can
-- forget: there is no row to delete. Its cadence is the two core
-- settings `mail_local_batch_size`/`mail_local_batch_interval_minutes`,
-- and it has no quota at all — nobody knows what a shared host accepts
-- per day, and inventing a number would be a number nobody can set.
CREATE TABLE IF NOT EXISTS mail_providers (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    secret_prefix VARCHAR(64) NOT NULL,
    -- NULL means "no known daily ceiling", never "unlimited": the chain
    -- simply never steps past this provider for a quota reason.
    daily_quota INT UNSIGNED NULL,
    -- The cadence, and it applies to the BULK lane only. Authentication
    -- and transactional mail leaves immediately, under the quota alone —
    -- a magic link waiting for the next slot of a mailing is not a magic
    -- link, the token lives fifteen minutes.
    batch_size INT UNSIGNED NOT NULL DEFAULT 50,
    batch_interval_minutes INT UNSIGNED NOT NULL DEFAULT 10,
    -- 1 when this relay signs the message itself and the site adds no
    -- DKIM signature of its own to what it hands it (issue #1962). 0 by
    -- default, so a relay stored before the column keeps the site's
    -- signature. Read per attempt by TransportConfigurator.
    dkim_delegated TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_mail_providers_secret_prefix (secret_prefix)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One provider's position in one lane's fallback chain.
--
-- `provider_id` = 0 is the local send (see above). There is deliberately
-- NO foreign key: 0 references nothing, and the same reasoning as
-- §7.5's cross-module columns applies — a row pointing at a provider
-- that no longer exists degrades to "skipped", never to a delete that
-- fails.
--
-- Order is what the chain means: the first ENABLED entry is tried, then
-- the next when it fails or has spent its quota. A lane may never be
-- left with zero enabled entries — Core\Mail\Transport\TransportService
-- refuses the toggle that would do it, because an empty authentication
-- lane locks everybody out of the site.
CREATE TABLE IF NOT EXISTS mail_lane_entries (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    lane VARCHAR(20) NOT NULL,
    provider_id INT UNSIGNED NOT NULL DEFAULT 0,
    position INT UNSIGNED NOT NULL DEFAULT 0,
    is_enabled TINYINT(1) NOT NULL DEFAULT 1,
    UNIQUE KEY uniq_mail_lane_entries_lane_provider (lane, provider_id),
    INDEX idx_mail_lane_entries_lane_position (lane, position)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- How many messages each provider has sent today, per lane.
--
-- Per LANE and not only per provider, because two questions are asked of
-- this table and only one of them is the quota. The quota is the sum over
-- the lanes of one provider for one day; the reserve (IT-02) is the
-- highest daily NON-BULK total of the last thirty days, which cannot be
-- derived from a single figure per provider.
--
-- Counters are operational data with a short life: rows older than the
-- history the reserve reads are dropped by
-- Core\Mail\Transport\Task\PurgeSendCountersHandler.
CREATE TABLE IF NOT EXISTS mail_send_counters (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    provider_id INT UNSIGNED NOT NULL DEFAULT 0,
    count_date DATE NOT NULL,
    lane VARCHAR(20) NOT NULL,
    sent_count INT UNSIGNED NOT NULL DEFAULT 0,
    UNIQUE KEY uniq_mail_send_counters_day (provider_id, count_date, lane),
    INDEX idx_mail_send_counters_date (count_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The circuit breaker's memory, one row per provider (D15,
-- ARCHITECTURE.md §8.106).
--
-- `provider_id` is the primary key rather than an autoincrement of its
-- own: a provider has exactly one health, and 0 is the local send —
-- which can be shut out like any other, because a server whose `mail()`
-- keeps failing is a provider that keeps failing.
--
-- `opened_until` NULL means closed, which is the ordinary state. It is
-- nullable rather than sentinel-dated because nothing indexes it as
-- unique, and a date in 1970 standing for « never opened » would be read
-- as an open circuit that expired long ago — the opposite of true.
CREATE TABLE IF NOT EXISTS mail_provider_health (
    provider_id INT UNSIGNED NOT NULL PRIMARY KEY,
    consecutive_failures INT UNSIGNED NOT NULL DEFAULT 0,
    opened_at DATETIME NULL,
    opened_until DATETIME NULL,
    open_count INT UNSIGNED NOT NULL DEFAULT 0,
    last_reason VARCHAR(255) NOT NULL DEFAULT '',
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_mail_provider_health_open (opened_until)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Messages a lane could not deliver and will try again (D9, D16), with
-- the message itself encrypted at rest (D18).
--
-- `payload_encrypted` holds the ARGUMENTS of MailService::send(), not an
-- assembled MIME message. Draining the queue is then replaying that call,
-- so a deferred message is signed, routed, counted and — on an
-- installation whose sandbox is armed — captured exactly like one that
-- left the first time. Storing the rendered message instead would have
-- meant a second way of sending, bypassing all four.
--
-- It carries a recipient address and a body, which is why it is a BLOB
-- through EncryptionService and read in one repository (AGENTS.md
-- checklist, point 3).
--
-- `expires_at` is the message's own deadline, fixed when it is queued:
-- a reminder that arrives three days late is noise, so past it the row
-- becomes `abandoned` rather than sent (D9). `abandoned` rows are kept
-- for their own retention so the Relance screen can offer them, then
-- purged with their body (D17).
CREATE TABLE IF NOT EXISTS mail_deferred_messages (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    lane VARCHAR(20) NOT NULL,
    purpose VARCHAR(20) NOT NULL,
    -- MEDIUMBLOB, not BLOB. A plain BLOB caps at 65 535 bytes, and
    -- DeferredMailQueue::MAX_ATTACHMENT_BYTES deliberately allows 2 MiB of
    -- attachments — which base64 then carries as about 2.7 MiB. Under a
    -- strict SQL mode the INSERT would fail and the message would be lost
    -- by the very mechanism meant to keep it; under a lenient one the row
    -- would be truncated, its AEAD tag would never verify again, and the
    -- drain would break on it. The SQLite harness declares this column
    -- TEXT, so neither shows up in a local run.
    payload_encrypted MEDIUMBLOB NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'pending',
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    last_reason VARCHAR(255) NOT NULL DEFAULT '',
    next_attempt_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    settled_at DATETIME NULL,
    -- The sender's own reference for the message (Core\Mail\SendTracking,
    -- issue #1454) — `mass_mail.delivery:42` — so the drain can tell it
    -- what became of the message once it leaves or is abandoned. NULL for
    -- every sender that does not ask. Plain text on purpose, and never
    -- personal data: SendTracking accepts [a-z0-9_.:-] only.
    origin VARCHAR(64) NULL,
    -- 1 when the message was abandoned without ever leaving (its deadline
    -- passed, or it could not be read back) and no module shows that
    -- failure to the person who sent it (issue #2188): what the « E-mails
    -- jamais partis » alert counts (Core\Alert\Check\UnsentMailCheck).
    -- Cleared by a relaunch, which puts the message back in the queue.
    unseen TINYINT(1) NOT NULL DEFAULT 0,
    INDEX idx_mail_deferred_due (status, next_attempt_at),
    INDEX idx_mail_deferred_lane (lane, status),
    INDEX idx_mail_deferred_settled (status, settled_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- mail_return_probes: whether mail addressed to one of this site's own
-- addresses actually comes back to a mailbox somebody reads (roadmap
-- IT-03).
--
-- **A real round trip, never a string comparison.** The configured return
-- address is very often an alias delivering into a box named something
-- else entirely, so comparing the configured address with the mailbox
-- addresses `inbound_mail` synchronises would raise a false alarm on a
-- perfectly healthy installation. The site therefore writes to the
-- address and waits to see the message arrive, which is the only question
-- that matters: does what comes back reach a human.
--
-- **One row per address, replaced on each run.** The state being answered
-- is « does THIS address work today », not « how many times have we
-- asked » — a history nobody would read, holding one of the site's own
-- addresses, for a question whose answer is only ever the latest one.
--
-- The address is organisational rather than personal (design.md §2.6) and
-- is stored encrypted anyway, for the same reason
-- `support_mail_probes.mailbox_address_encrypted` is: a database copy has
-- no reason to be the plainest form of it anywhere. The blind index is
-- what makes « the operator changed the address » reset the state without
-- any reset code to forget to call — a different address simply has no
-- row.
--
-- The box the message landed in is kept as an id, not a name: a box
-- renamed in the inbound-mail configuration must not leave this screen
-- quoting the old name back.
CREATE TABLE IF NOT EXISTS mail_return_probes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    address_blind_index VARCHAR(64) NOT NULL,
    address_encrypted BLOB NOT NULL,
    -- Chosen by this site, which is the side that has to recognise the
    -- message when it comes back.
    correlation_key VARCHAR(32) NOT NULL,
    sent_at DATETIME NOT NULL,
    -- Past this instant the consumer stops recognising the key and the
    -- state reads « jamais arrivé » rather than « en attente » for ever.
    expires_at DATETIME NOT NULL,
    received_at DATETIME NULL,
    mailbox_id INT UNSIGNED NULL,
    -- The relay that accepted the message, 0 being the local send (issue
    -- #2016). When the message comes back, it says which of the unit's roads
    -- the address the receiving server recorded belongs to. **No foreign
    -- key**, like mail_seed_copies.relay_id.
    relay_id INT UNSIGNED NULL,
    UNIQUE KEY uq_mail_return_probes_address (address_blind_index),
    INDEX idx_mail_return_probes_key (correlation_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- mail_probes: one row per manually sent deliverability probe, and what
-- the operator found when they went and looked (roadmap IT-04).
--
-- **A history, and that is the difference from mail_return_probes.**
-- That table keeps one row per address because the only useful answer
-- there is today's. Here the rows ARE the answer: two lines saying « même
-- destinataire, réception via l'un, indésirables via l'autre » settle a
-- question no amount of explaining settles, and without them the same
-- test gets re-run three months later by somebody who no longer
-- remembers what it gave.
--
-- **The provider is kept by name as well as by id**, and the name is a
-- snapshot taken when the message left. A relay deleted six months later
-- would otherwise take its own evidence with it, and the line would read
-- « indésirables via … » with a blank where the answer was. The foreign
-- key is deliberately absent for the same reason: deleting a provider
-- must not delete the history of what it did, nor be refused because of
-- it.
--
-- The destination is encrypted and has NO blind index. Nothing looks a
-- probe up by address — the screen lists the latest runs and the verdict
-- is recorded by id — and a blind index added « in case » is a
-- deterministic fingerprint of an address kept for a question nobody
-- asks.
--
-- The verdict is null while nobody has answered. That is a third state
-- and not a missing value: « envoyée, en attente d'un œil humain » and
-- « jamais reçu » are different things, and only a person can tell the
-- inbox from the spam folder of a mailbox this site does not own.
CREATE TABLE IF NOT EXISTS mail_probes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    -- Short, upper case, unambiguous: it is typed into a mailbox search
    -- box, spam folder included, where searching is the only way through.
    code VARCHAR(16) NOT NULL,
    destination_encrypted BLOB NOT NULL,
    -- Null once the relay it named has been deleted; provider_name still
    -- says which one it was.
    provider_id INT UNSIGNED NULL,
    provider_name VARCHAR(100) NOT NULL,
    lane VARCHAR(20) NOT NULL,
    sent_at DATETIME NOT NULL,
    -- 'inbox', 'spam' or 'never' — entered by hand, because no site can
    -- observe another provider's spam folder.
    verdict VARCHAR(10) NULL,
    verdict_at DATETIME NULL,
    -- What the far end said, when a bounce could be traced back to this
    -- probe by the code in its subject (roadmap IT-04, issue #419). The
    -- CATEGORY and the enhanced status code, and deliberately NOT the
    -- diagnostic text: Core\Mail\Feedback\Bounce\DeliveryStatusReport reads
    -- that text and drops it, because it quotes the address back. This table
    -- encrypts its destination for exactly that reason, so a diagnostic kept
    -- three columns away would hand back in clear what destination_encrypted
    -- protects.
    --
    -- All three are null together, and that is a NORMAL state rather than a
    -- gap: a server that rejects before quoting the message it rejected sends
    -- no code, so nothing can be traced. « Jamais reçu » and « rejeté pour ce
    -- motif » are two answers, and the first stays true when the second is
    -- not available.
    bounce_category VARCHAR(20) NULL,
    bounce_status_code VARCHAR(16) NULL,
    bounce_at DATETIME NULL,
    INDEX idx_mail_probes_sent (sent_at),
    -- Unused until issue #419, and declared from the start for it: the
    -- lookup a bounce does, by the code it quoted back.
    INDEX idx_mail_probes_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- mail_bounce_states: one row per ADDRESS that has bounced, and that noun
-- is the whole design (roadmap IT-05).
--
-- **A bounce is a fact about a mailbox, not about the row that happened to
-- reference it.** A parent's address sits on every one of their children's
-- profiles, so one mailbox is several `member_emails` rows; it may also be
-- a `mass_mail_block_contacts` row of a custom list. Recording the bounce
-- once, here, is what makes « cette adresse ne reçoit plus rien » mean the
-- same thing on all of them. Group-mail consent is likewise address-wide,
-- but stored separately from login validity and bounce status.
--
-- `email_blind_index` uses the SHARED 'email' purpose, deliberately and by
-- the rule in Core\Security\EncryptionService::blindIndex(): indexes
-- compared across tables must share one purpose, and this one is compared
-- against member_emails to find who owns a bounced address.
-- mass_mail_block_contacts keeps its own domain-separated purpose, so the
-- module never matches indexes across the boundary — it asks the core with
-- the plaintext address it already holds at send time (module → core, the
-- allowed direction).
--
-- The state is kept BESIDE member_emails.status, never inside it (D19):
-- 'pending' / 'valid' / 'inactive' each record a decision the MEMBER made,
-- and folding an automatic block into them would lose the why — and with
-- it the rule that a super-admin may lift a block the site placed but may
-- never reactivate an address a parent switched off.
CREATE TABLE IF NOT EXISTS mail_bounce_states (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email_encrypted BLOB NOT NULL,
    email_blind_index CHAR(64) NOT NULL,
    -- 'mailbox_full', 'no_such_address', 'refused' or 'unreachable' — the
    -- four a parent can act on. Never the remote server's own sentence,
    -- which quotes the address back and is written by a stranger's
    -- software (SECURITY.md §11).
    category VARCHAR(20) NOT NULL,
    -- 'transient' or 'permanent'. Only a permanent failure counts toward
    -- the block; a transient one is the mail system working as designed.
    severity VARCHAR(10) NOT NULL,
    -- The RFC 3463 code as sent, e.g. '5.1.1'. Kept because it is the key
    -- « first time for THIS error » is indexed on: a full mailbox emptied
    -- and full again six months later has to notify a second time.
    status_code VARCHAR(16) NOT NULL,
    -- Consecutive PERMANENT failures. Cleared by a send that has since
    -- had the time to bounce and did not (see `settling_since`), which is
    -- the only reliable signal the problem is over — never by a timer
    -- alone, and never by the mere fact that a message was accepted.
    failures INT UNSIGNED NOT NULL DEFAULT 0,
    first_seen_at DATETIME NOT NULL,
    last_seen_at DATETIME NOT NULL,
    -- Set when the address stops being written to. A date and not a flag:
    -- « depuis quand » is the first thing anybody asks, and a boolean
    -- cannot answer it.
    blocked_at DATETIME NULL,
    -- The code the member was last told about, so a mailbox that bounces
    -- at every mailing notifies once rather than once per send.
    notified_code VARCHAR(16) NULL,
    -- When the address was last written to with nothing recorded against
    -- it since — the moment the clock on « this may be working again »
    -- started, and NOT simply the last send.
    --
    -- A bounce is not refused at the door: the far end answers, and that
    -- answer then waits for the mailbox poll, up to a full day. So a send
    -- only proves anything once it has had that long to come back, and
    -- the question is « how long has THIS send been quiet », which the
    -- gap between two consecutive sends does not answer. An address
    -- mailed every day would then never settle at all, and one stale
    -- failure would sit there for ever, making the next unrelated bounce
    -- a second strike instead of a first.
    --
    -- Set by the first send after the last bounce, left alone by the ones
    -- that follow, and cleared by any new bounce — which is what restarts
    -- the clock.
    settling_since DATETIME NULL,
    UNIQUE INDEX idx_mbs_blind (email_blind_index),
    INDEX idx_mbs_blocked (blocked_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- mail_send_receipts: proof that this site has written to an address, and
-- when it last did (roadmap IT-05).
--
-- **Two jobs, and the first is a security boundary.** A bounce report is
-- written by whoever sent it, and a watched mailbox is a mailbox anyone
-- can write to — so a report on its own proves nothing. Without a receipt
-- here, somebody able to deliver mail to the unit could forge two
-- permanent failures naming any address they liked and have it suspended
-- site-wide, with a notification to the member. A bounce is therefore only
-- recorded for an address this site can show it wrote to, which is what
-- `BounceConsumer::describeEvidence()` has always claimed and what this
-- table helps make true. The other half needs no table: the report must
-- also quote the marker the site signed into that very message
-- (`Core\Mail\Feedback\Bounce\SendMarker`, issue #1920). The sibling `ReturnPathConsumer` gets the same
-- guarantee from a key it issued itself.
--
-- **And it is what settles a send.** A send cannot clear a bounce counter
-- when it happens — the relay accepting a message says nothing, and the
-- bounce for that very send lands seconds later. So each send judges the
-- one before it: if the PREVIOUS receipt is more recent than the last
-- bounce, that send produced none and the address works.
--
-- No address, encrypted or otherwise: the row is only ever looked up by an
-- index computed from an address the caller already holds, so storing one
-- would add a copy of everybody the unit writes to for no read that needs
-- it.
CREATE TABLE IF NOT EXISTS mail_send_receipts (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email_blind_index CHAR(64) NOT NULL,
    last_send_at DATETIME NOT NULL,
    UNIQUE INDEX idx_msr_blind (email_blind_index)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- mail_dmarc_reports: one row per aggregate report a provider sent us
-- (RFC 7489, roadmap IT-06).
--
-- **No recipient, no subject, no body, and that is the whole RGPD
-- answer.** An aggregate report carries counters and the addresses of the
-- servers that SENT in this unit's name — infrastructure, not members. It
-- is the forensic report that would carry a person's mail, and this site
-- neither asks for one (`ruf=` is never published) nor accepts one (D12).
--
-- The identity is the reporter's own: a provider reuses no report id, and
-- the same report reaching us twice is routine rather than exceptional —
-- a UIDVALIDITY reset has the folder re-read, and a message can sit in two
-- watched folders at once. The unique index is what makes the second
-- arrival cost nothing, exactly as `mail_bounce_states` does for a bounce
-- read twice.
CREATE TABLE IF NOT EXISTS mail_dmarc_reports (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    -- Who reported — « google.com », « Enterprise Outlook ». Shown.
    organisation VARCHAR(190) NOT NULL,
    -- Their id for this report, unique per reporter and never reused.
    report_id VARCHAR(190) NOT NULL,
    -- The domain the report is about: a unit that changed domain keeps
    -- both histories legible instead of one merged and meaningless one.
    domain VARCHAR(190) NOT NULL,
    period_begin DATETIME NOT NULL,
    period_end DATETIME NOT NULL,
    -- The policy the reporter SAW published (none|quarantine|reject),
    -- which is not necessarily the one in DNS right now — that gap is the
    -- interesting part when somebody has just changed it.
    policy VARCHAR(16) NOT NULL,
    received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    -- The domain the receiving server proved the report came from, '' when
    -- it proved none (issue #1920): anybody can post one naming this domain
    -- and call themselves google.com. Shown, never a condition, and what the
    -- day's ceiling is counted by. NULL for a report received before this.
    sender_domain VARCHAR(255) NULL,
    UNIQUE INDEX idx_mdr_identity (organisation, report_id),
    -- The day's ceiling is counted on arrival (DmarcConsumer).
    INDEX idx_mdr_received (received_at),
    -- Retention purges on the period's end, not on arrival: a report can
    -- turn up days after the window it describes.
    INDEX idx_mdr_period (period_end)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- mail_dmarc_sources: one line of a report — a sending address and what
-- its messages did.
--
-- Kept per report rather than summed on arrival, so the screen can group
-- them any way it needs and a wrong grouping can be corrected without the
-- data having already been thrown away. The purge removes them with their
-- report.
CREATE TABLE IF NOT EXISTS mail_dmarc_sources (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    dmarc_report_id INT UNSIGNED NOT NULL,
    -- Text rather than packed bytes: it is displayed far more often than
    -- it is compared, and 45 characters covers IPv6 with room to spare.
    source_ip VARCHAR(45) NOT NULL,
    message_count INT UNSIGNED NOT NULL,
    -- How many of those authenticated — SPF *or* DKIM, which is DMARC's
    -- own rule (RFC 7489 §6.6.2) and not both.
    authenticated_count INT UNSIGNED NOT NULL,
    -- What the receiver did: none|quarantine|reject.
    disposition VARCHAR(16) NOT NULL,
    INDEX idx_mds_report (dmarc_report_id),
    INDEX idx_mds_source (source_ip),
    CONSTRAINT fk_mds_report FOREIGN KEY (dmarc_report_id)
        REFERENCES mail_dmarc_reports(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- mail_seed_copies: one row per (mailing run × seed mailbox), and that
-- pair is the whole design (roadmap IT-07).
--
-- A SEED MAILBOX is an ordinary inbound mailbox of the unit's (D10). There
-- is no new kind of box and no new configuration concept: the operator
-- declares the box under « Courrier entrant » as they would any other, and
-- grants the seed consumer a scope on it. « Which boxes are seed boxes »
-- is then answered by the scope mechanism that already answers « who reads
-- what », and the addresses come back from
-- Modules\InboundMail\Api\InboundMailInterface::probeAddressesFor() —
-- the method the manual probe already uses for the same question.
--
-- **The copy carries the campaign's real subject and real body**, and that
-- is the measurement. A seed copy whose subject were decorated with a
-- tracking code — the way the manual probe's `SM-XXXXXX` decorates its own
-- — would be measuring the code's effect on filtering rather than the
-- campaign's. The correlation therefore rides in a header, never in
-- anything a filter weighs.
--
-- `run_reference` is what the SENDER calls its run. The transport cannot
-- see a campaign: it is handed one message per recipient, so without this
-- a mailing of five hundred would emit five hundred sets of seed copies.
-- The sender passes the reference it already has; it knows nothing about
-- seed boxes, and any future bulk sender gets the same behaviour by
-- passing its own.
--
-- The address is encrypted like every other address on this site, even
-- though a seed box is organisational rather than a person's
-- (design.md §2.6): the screens show the PROVIDER — « gmail.com » — which
-- is the column the results are read by, and the address itself never
-- reaches a screen, a log or the support archive (SECURITY.md §11).
CREATE TABLE IF NOT EXISTS mail_seed_copies (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    -- What the sender called this run. Opaque here on purpose: the
    -- transport neither parses it nor assumes a shape, so a future sender
    -- of another kind needs no column of its own.
    run_reference VARCHAR(64) NOT NULL,
    seed_address_encrypted BLOB NOT NULL,
    -- Its own purpose, NOT the shared 'email' one: these indexes are never
    -- compared against member_emails or user_accounts, and a seed box is
    -- not a member. Domain separation costs nothing here and keeps the one
    -- shared purpose meaning exactly what EncryptionService says it means.
    seed_address_blind_index CHAR(64) NOT NULL,
    -- The mailbox provider, in clear: 'gmail.com', 'outlook.com'. This is
    -- the column the results table is read by, and it names a company
    -- rather than a person.
    provider VARCHAR(255) NOT NULL,
    sent_at DATETIME NOT NULL,
    -- 'pending' until the copy is found, then 'inbox', 'spam' or
    -- 'elsewhere'; 'missing' is set by the sweep, never by an arrival.
    -- 'missing' is a third state rather than a failure: a copy nobody has
    -- seen YET and a copy that never came are different answers, and only
    -- time tells them apart.
    -- 'elsewhere' is a copy that DID arrive, in a folder the site cannot
    -- name — 'Quarantaine', 'Bulk', something the unit created. It exists
    -- because leaving those at 'pending' had the sweep declare an arrival
    -- « jamais arrivé » two days later, beside the very folder it was
    -- found in.
    verdict VARCHAR(12) NOT NULL DEFAULT 'pending',
    -- The folder the copy actually landed in, as the provider names it.
    -- Kept beside the verdict rather than instead of it: 'Junk',
    -- 'Indésirables' and 'Spam' are one verdict and three names, and the
    -- name is what an operator recognises when they go and look.
    landed_folder VARCHAR(255) NULL,
    recorded_at DATETIME NULL,
    -- The relay that accepted the copy (issue #1831, C4), written once the
    -- chain has said which: 0 is the local send, NULL a copy sent before
    -- the column existed, deferred, or sent without a chain. Once routing
    -- rules split a mailing between relays, a provider's figures can blend
    -- two, and this is what lets the page say so. **No foreign key** to
    -- mail_providers: a deleted relay must leave its measurements readable
    -- (« relais supprimé »), not take them with it or refuse the delete.
    relay_id INT UNSIGNED NULL,
    -- One copy per box per run, and it is the guarantee rather than an
    -- economy: it is what stops a re-read, a retry or a second batch of the
    -- same mailing from emitting a second copy to the same box.
    UNIQUE KEY uq_msc_run_box (run_reference, seed_address_blind_index),
    INDEX idx_msc_sent (sent_at),
    INDEX idx_msc_verdict (verdict)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- mail_domain_providers: which mailbox provider really hosts a recipient
-- domain, read from its MX records (roadmap IT-07, issue #422).
--
-- « famille.be » served by Google is a Gmail mailbox for every purpose the
-- seed boxes and the routing care about, and nothing in the address says
-- so. The MX records do — but reading them costs a DNS query, and the send
-- path must never pay one: a resolver that hangs would hold a mailing.
-- So this is a CACHE, written two ways and read one:
--
--   * the send path NOTES a domain it has not seen (a row with no
--     provider), and reads the provider already known — never a lookup;
--   * Core\Mail\Feedback\Seed\Task\ResolveMailboxProvidersHandler, once
--     a day, resolves a bounded batch of the unknown and the stale.
--
-- **A domain, never an address** (SECURITY.md §11): the attribution is an
-- aggregate — one row covers every family on that domain — and nothing
-- here can tell how many there are or who. A domain nobody has been
-- written to for RETENTION_DAYS is dropped by the same task.
CREATE TABLE IF NOT EXISTS mail_domain_providers (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    -- The right-hand side of an address, lower-cased, ENCRYPTED
    -- (SECURITY.md §5): a personal domain can name a family, so it is
    -- stored like any other field that identifies one. Context
    -- 'mail_domain_providers.domain'.
    domain_encrypted BLOB NOT NULL,
    -- HMAC-SHA256 of the lower-cased domain, purpose 'mail_domain': what
    -- every exact-match lookup and the uniqueness read, never the domain.
    domain_blind_index CHAR(64) NOT NULL,
    -- The provider key the seed results are read by ('gmail.com',
    -- 'outlook.com'), or NULL: not resolved yet, or resolved to MX hosts no
    -- known provider runs. NULL always falls back to the domain itself,
    -- which is exactly what the site did before this table existed.
    provider VARCHAR(64) NULL,
    -- When the send path last noted the domain, refreshed at most monthly:
    -- what the retention is measured from.
    noted_at DATETIME NOT NULL,
    -- When the MX records were last read successfully. NULL is « never ».
    resolved_at DATETIME NULL,
    -- Consecutive failed lookups, and the code of the last one — a word
    -- this site chose ('no_answer'), never the resolver's own text.
    failures INT UNSIGNED NOT NULL DEFAULT 0,
    last_error VARCHAR(32) NULL,
    -- The back-off: not asked again before this moment.
    retry_after DATETIME NULL,
    UNIQUE INDEX idx_mdp_domain_blind_index (domain_blind_index),
    INDEX idx_mdp_resolved (resolved_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- mail_routing_rules: which relay a recipient should try first, per lane
-- (issue #1831). Read by Core\Mail\Transport\DomainPreferences, the one
-- resolver of the send path, and written by two hands that never touch each
-- other's rows: the superadmin (origin 'manual', page « Acheminement ») and
-- the seed boxes (origin 'seed', mailing lane only — Core\Mail\Feedback\
-- Seed\DomainRouting).
--
-- **One row per target and per origin, the three lanes as columns.** A
-- manual exception exists as such even when every lane follows its usual
-- order: its mere presence stops the family rule and the seed proposals for
-- that recipient (decision D2). A NULL lane column is « the lane's usual
-- order », never « inherit ».
--
-- **A preference only reorders.** It is applied after the lane has filtered
-- its candidates (enabled, configured, quota, reserve, breaker), so a rule
-- naming a relay that is missing from them changes nothing — which is also
-- why there is no foreign key to mail_providers: a rule on a deleted relay
-- stays readable and is shown as inapplicable (D6), never dropped silently.
CREATE TABLE IF NOT EXISTS mail_routing_rules (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    -- 'family:microsoft', or 'domain:' followed by the domain's blind index.
    -- NOT NULL so the unique key below really holds (an index over a
    -- nullable column lets duplicates through on MySQL and MariaDB).
    target_key VARCHAR(80) NOT NULL,
    -- 'family' or 'domain' — redundant with target_key, for reading.
    target_kind VARCHAR(10) NOT NULL,
    -- 'microsoft', 'google', 'apple', 'yahoo', 'proton' (Core\Mail\
    -- Transport\MailFamily); NULL for an exact domain.
    family VARCHAR(20) NULL,
    -- The exact domain, lower-cased and in ASCII form, ENCRYPTED with its
    -- own context 'mail_routing_rules.domain' (SECURITY.md §5): a personal
    -- domain can name a family. NULL for a family.
    domain_encrypted BLOB NULL,
    -- HMAC-SHA256 of the domain, purpose 'mail_domain' — the same purpose as
    -- mail_domain_providers, so the two can be matched in PHP.
    domain_blind_index CHAR(64) NULL,
    -- The relay tried first on each lane; NULL is the lane's usual order.
    authentication_provider_id INT UNSIGNED NULL,
    transactional_provider_id INT UNSIGNED NULL,
    bulk_provider_id INT UNSIGNED NULL,
    -- 'manual' (the superadmin) or 'seed' (the seed boxes, bulk lane only).
    origin VARCHAR(10) NOT NULL,
    updated_at DATETIME NOT NULL,
    -- The account that wrote the row; NULL for the daily task.
    updated_by INT UNSIGNED NULL,
    UNIQUE INDEX idx_mrr_target_origin (target_key, origin),
    INDEX idx_mrr_origin (origin)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- storage_locations: one row per declared destination for bytes — a
-- directory on this server, an S3-compatible bucket, and the kinds the
-- following iterations add. In the core and not in a module, for the same
-- reason Core\Mail is: the backups are core and cannot depend on a module,
-- and the gallery was only the first consumer to need this, never its
-- owner.
--
-- Several coexist by design (a local folder and several buckets at once),
-- so that adding or changing the destination for NEW content never breaks
-- reading the old, which stays pinned to whichever location it was written
-- in.
--
-- No table maps a location to what uses it, deliberately. A consumer keeps
-- the identifier of the location it chose in its own setting — the gallery
-- in a gallery setting, the off-site backup in a backup one — because an
-- assignment belongs to whoever made it. The question that shape leaves
-- open, « is anybody still using this one? », is asked the other way round
-- at runtime through Core\Storage\Location\StorageLocationConsumer, which
-- is also what makes a refusal name « Galeries photo » instead of
-- reporting a foreign-key violation.
CREATE TABLE IF NOT EXISTS storage_locations (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    -- VARCHAR and not an ENUM: a new kind of storage then costs a case in
    -- Core\Storage\Location\StorageLocationType and nothing at all in the
    -- database, where widening an ENUM is a MODIFY COLUMN on every
    -- installed site. The validation an ENUM would have given did not
    -- disappear — it moved into StorageLocationType::tryFrom(), the only
    -- door into that type, which refuses a value it does not know rather
    -- than silently treating it as a local folder.
    type VARCHAR(32) NOT NULL,
    label VARCHAR(255) NOT NULL,
    -- Exactly one location is default at a time, enforced in
    -- StorageLocationRepository::setDefault() inside a transaction and NOT
    -- here: "at most one TRUE row" has no clean, portable expression in
    -- this schema style, and what actually matters is that no read ever
    -- observes zero or two, which a transaction gives and a CHECK would
    -- not.
    is_default BOOLEAN NOT NULL DEFAULT FALSE,
    -- The per-type configuration, serialised. One column rather than one
    -- per field: what a location is configured with varies BY TYPE by
    -- definition, and the shape this replaces carried six s3_* columns
    -- that WebDAV and Drive would have grown by five or six each, every
    -- one of them NULL for every row of another type. The secret is the
    -- one thing NOT in here — see below.
    config JSON,
    -- The location's own credential, encrypted with EncryptionService.
    -- In this row rather than in secrets.enc, which is made for singleton
    -- secrets: there are N locations, they are created and deleted by an
    -- administrator at runtime, and a secret whose lifetime is a row's is
    -- stored with the row. Read by exactly one method
    -- (StorageLocationRepository::getSecret()); the DTO that everything
    -- else handles carries only whether one exists.
    secret_encrypted BLOB NULL,
    -- Cached health-check result (StorageLocationService::checkNow()).
    -- Checking a location means writing to it, reading it back and
    -- removing the witness — three round trips over the internet for a
    -- bucket — so it is never done synchronously while rendering a page
    -- that shows a photo. Refreshed on an explicit « Tester » and lazily
    -- once the recorded result has aged past the service's TTL.
    last_checked_at DATETIME NULL,
    last_check_ok BOOLEAN NULL,
    last_check_error TEXT NULL,
    -- What a restore did to this row, in French, for the administrator
    -- (#832; Core\Storage\Location\Restore\StorageBindingReconciler):
    -- the binding of before the restore kept over the backup's, a
    -- credential to enter again, or a target that came from the backup and
    -- that nobody has checked. NULL once an administrator has saved the
    -- location — the act of looking at it is what the note asks for.
    reconciliation_note TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_storage_locations_label (label)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One storage location's safety copy on another (IT-04 of the storage
-- chantier). Since D10 no backup archive carries a declared location, so
-- the remedy lives at the same level as the lack: the copy of a location
-- is another location.
CREATE TABLE IF NOT EXISTS storage_protections (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    -- **A destination may protect several sources; a source has exactly
    -- one destination.** That asymmetry is the UNIQUE below and it is a
    -- decision rather than a simplification: two destinations for one
    -- source would double every pass, every byte of egress and every
    -- inventory, to defend against a failure — both copies lost at once —
    -- that a unit keeping its photographs on one server does not face.
    source_location_id INT UNSIGNED NOT NULL,
    destination_location_id INT UNSIGNED NOT NULL,
    enabled BOOLEAN NOT NULL DEFAULT TRUE,
    -- How long a file absent from the source is kept at the destination
    -- before it is removed. Counted from `absent_from_source_since` in
    -- the destination's own inventory file (D13), never from anything in
    -- this table: a database restored to last month must not make a
    -- countdown start again.
    grace_period_days SMALLINT UNSIGNED NOT NULL DEFAULT 30,
    -- Hours between passes. 24 — nightly — for the same reason the
    -- off-site send is daily: a pass reads every key of the source, which
    -- is cheap on a folder and a real request count on a bucket.
    cadence_hours SMALLINT UNSIGNED NOT NULL DEFAULT 24,
    -- ——— Working state, and it is explicitly disposable (D12) ———
    --
    -- Nothing here is authoritative. Losing this whole block makes the
    -- next pass start its inventory again; it never makes it decide
    -- anything differently, because what a pass DECIDES on is the
    -- inventory file that lives in the destination beside the files it
    -- describes. That is what makes the mechanism insensitive to a
    -- database restore, and what lets a copy found on a disk in three
    -- years describe itself.
    pass_phase VARCHAR(16) NULL,
    pass_started_at DATETIME NULL,
    -- **Whatever the BACKEND handed back for the next page, never a key
    -- this code chose.** `StorageBackendInterface::list()` says the
    -- cursor is opaque to the caller, and the two implementations mean
    -- genuinely different things by it: a local listing resumes from the
    -- last key it returned, while a bucket resumes from S3's own
    -- `NextContinuationToken`. An object key put in here reads as a
    -- continuation token on the bucket, which it is not — the next run's
    -- listing throws, the failure clears the working state, and the pass
    -- restarts from zero every night without ever completing. On a source
    -- big enough to need more than one run that also means phase 2 never
    -- runs at all (D15), so nothing is ever let go of either.
    pass_cursor TEXT NULL,
    -- The last key of THAT page this pass finished with, so a run that
    -- stopped in the middle of a page resumes in the middle of it.
    -- Re-listing the page is cheap; re-copying what it already carried
    -- across is not. Matched by name rather than by position, so a page
    -- whose contents shifted between two runs costs a few keys looked at
    -- twice — which is free — instead of skipping one.
    pass_page_last_key TEXT NULL,
    -- How many source keys this pass has listed so far. Read by nothing
    -- but the guard of D15: a disappearance is only ever acted on after
    -- an inventory phase that finished, and this is what the phase counts
    -- towards saying so.
    pass_seen_count INT UNSIGNED NOT NULL DEFAULT 0,
    -- What this pass has done so far, summed over the slices it took —
    -- copied, failed, marked, deleted, slices, failures by reason code
    -- (JSON, counts only: never a key). Without it the line the journal
    -- writes at the end reports the last twenty-second slice as if it
    -- were the pass (issue #1457). Disposable, like the rest of the
    -- working state.
    pass_totals TEXT NULL,
    last_completed_pass_at DATETIME NULL,
    -- How many files the last COMPLETED pass could not copy. NULL until a
    -- pass has completed. Not working state: the location's page shows it.
    last_pass_failed_count INT UNSIGNED NULL,
    last_error TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_storage_protections_source (source_location_id),
    KEY idx_storage_protections_destination (destination_location_id),
    -- **ON DELETE differs by side, and each side is the honest answer.**
    -- Deleting the SOURCE makes the relation meaningless, so it goes with
    -- it; the copy already written stays where it is, exactly as deleting
    -- a location has never deleted its files. Deleting the DESTINATION is
    -- refused before it reaches the database — Protection\
    -- StorageProtectionConsumer declares every destination as in use, so
    -- the administrator is told which source depends on it instead of
    -- meeting a foreign-key error. RESTRICT is what makes that refusal
    -- true even for a caller that never asked the registry.
    CONSTRAINT fk_storage_protections_source FOREIGN KEY (source_location_id)
        REFERENCES storage_locations(id) ON DELETE CASCADE,
    CONSTRAINT fk_storage_protections_destination FOREIGN KEY (destination_location_id)
        REFERENCES storage_locations(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- held_documents: a file the installed application asked for by
-- navigating to it, kept aside instead of being sent to the window
-- (Core\File\Held\InstalledAppFileInterceptor, issue #502). In the
-- installed app (`display: standalone`) a navigation that ends on a file
-- leaves the window on it with no way back — on iOS the only way out is
-- to kill the app. So the file goes to storage, encrypted
-- (Core\File\EncryptedFileStorageService: `files` row with owner_type
-- 'held_document', which no ownership checker supports, so /files/{id}
-- refuses it to everyone), and the window gets a viewer page instead.
--
-- Two keys, each stored only as its SHA-256 — the table alone opens
-- nothing:
--   * the BROWSER key, for « Ouvrir dans le navigateur »: the phone's
--     browser does not share the app's session, so GET /document/{token}
--     serves the file once, without a session, for five minutes;
--   * the APPLICATION key, for « Télécharger » and the image preview:
--     GET /document/telecharger/{token}, only to the session that caused
--     the hold (session_hash), so that it never consumes the browser key.
-- An hourly task (PurgeHeldDocumentsHandler) deletes the file and the row
-- once expires_at has passed, opened or not. SECURITY.md § 6 describes
-- this as a deliberate exception to « every download goes through
-- /files/{id} ».
CREATE TABLE IF NOT EXISTS held_documents (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    file_id INT UNSIGNED NOT NULL,
    browser_token_hash CHAR(64) NOT NULL,
    app_token_hash CHAR(64) NOT NULL,
    session_hash CHAR(64) NOT NULL,
    created_at DATETIME NOT NULL,
    browser_expires_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    browser_opened_at DATETIME NULL,
    UNIQUE KEY uq_held_documents_browser (browser_token_hash),
    UNIQUE KEY uq_held_documents_app (app_token_hash),
    KEY idx_held_documents_expiry (expires_at),
    -- HeldDocumentService::canHold(): how many one session has aside.
    KEY idx_held_documents_session (session_hash, expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── RGPD: erasures (chantier #1672, IT-04, docs/privacy/inventory.md) ──
--
-- The list of what was erased (decision D7): internal ids, the date, the
-- origin — never a name, an address or anything Desk sent. A restore
-- carries it across (Core\Maintenance\Restore\RestoreStateSnapshot, as it
-- carries the journal) and the retention task REPLAYS it: a record the
-- restored database brought back is erased again. `subject_created_at` is
-- the erased row's own creation stamp, compared at replay so an id a later
-- import happened to reuse never designates somebody else: an erasure whose
-- record is already gone is refused rather than written without it, and a
-- row without one matches nothing (Core\Privacy\Erasure\ErasureLog).
-- Kept without a deadline: a manual backup has none either (D7).
CREATE TABLE IF NOT EXISTS privacy_erasures (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    subject_kind VARCHAR(20) NOT NULL,
    subject_id INT UNSIGNED NOT NULL,
    subject_created_at DATETIME NULL,
    origin VARCHAR(20) NOT NULL,
    erased_at DATETIME NOT NULL,
    KEY idx_privacy_erasures_subject (subject_kind, subject_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- What survives an erasure for the statistics (decision D3): counts, never
-- a row per person. Written in the erasure's transaction as a raw cell
-- (`settled` = 0), then folded at the end of the pass
-- (Core\Privacy\Statistics\AggregateSettler): a cell under 5 people goes up
-- into its parent level — a NULL dimension is « merged at that level » —,
-- a merged remainder under 5 takes the smallest kept cell of its level
-- with it, and a year whose total stays under 5 is discarded: no row is
-- kept for it, settled or not. So no row left after a pass counts fewer
-- than 5 people. Only settled rows are ever read. `measure` names the
-- dimensions:
--   headcount  dim1 role (anime|animateur|autre), dim2 section id
--   pyramid    dim1 branch key, dim2 gender (male|female|other),
--              dim3 year in the branch
--   tenure     dim1 band (1|2-3|4-6|7+), dim2 role — one count per person,
--              in the scout year of their departure
CREATE TABLE IF NOT EXISTS privacy_statistics (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    scout_year_id INT UNSIGNED NOT NULL,
    measure VARCHAR(20) NOT NULL,
    dim1 VARCHAR(40) NULL,
    dim2 VARCHAR(40) NULL,
    dim3 VARCHAR(40) NULL,
    people INT UNSIGNED NOT NULL,
    settled BOOLEAN NOT NULL DEFAULT TRUE,
    KEY idx_privacy_statistics_year (scout_year_id, measure),
    KEY idx_privacy_statistics_settled (settled),
    CONSTRAINT fk_privacy_statistics_year FOREIGN KEY (scout_year_id) REFERENCES scout_years(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Files an erasure handed back, with a photo's derivatives: queued here
-- INSIDE the erasure's transaction, deleted after its commit, each row
-- going with its file (Core\Privacy\Erasure\ErasedFileDeleter). A row left
-- is a file still on the disk — one that resisted, or a process stopped
-- between the commit and the unlink — and every pass of the retention task
-- retries it, journaling each failure (roadmap IT-04, « Pièges »). The path
-- is relative to the storage root, as `files.relative_path` stores it;
-- `attempts` is 0 until a deletion was tried and failed.
CREATE TABLE IF NOT EXISTS privacy_pending_file_deletions (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    relative_path VARCHAR(500) NOT NULL,
    attempts INT UNSIGNED NOT NULL DEFAULT 1,
    noted_at DATETIME NOT NULL,
    last_attempt_at DATETIME NOT NULL,
    -- ErasedFileDeleter looks a path up before queueing it, inside the
    -- erasure's SERIALIZABLE transaction: without this index that read
    -- would lock the whole table. Not unique on purpose: a path queued
    -- twice by two overlapping passes is harmless (the second attempt finds
    -- the file gone and drops its row), whereas a duplicate-key error would
    -- roll a whole erasure back.
    INDEX idx_privacy_pending_file_deletions_path (relative_path)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── RGPD: versions of the privacy policy, and who took note of which ──
-- (chantier #1672, IT-06)
--
-- Every text the /rgpd page has published, archived the first time it is
-- READ (Core\Privacy\PrivacyPolicyService::current()): the text reaches
-- the page by several doors — the live notice, which changes when a module
-- is enabled; a text the unit saved; the AI's — and only one of them goes
-- through a controller. Insert only, never updated. `version` is the first
-- twelve characters of `text_hash`, the SHA-256 of the text BEFORE the date
-- is put into it (the date shown is this row's `created_at`). Two requests
-- archiving the same text at once both insert: the unique index refuses the
-- second, which reads the winner's row back. Kept while an acknowledgement
-- or a rental booking cites it (Core\Privacy\Task\
-- PurgePolicyAcknowledgementsHandler). `created_by_user_account_id` is the
-- administrator who saved a text of the unit's; NULL for the live notice.
CREATE TABLE IF NOT EXISTS privacy_policy_versions (
    version CHAR(12) NOT NULL PRIMARY KEY,
    text_hash CHAR(64) NOT NULL,
    body_html MEDIUMTEXT NOT NULL,
    created_at DATETIME NOT NULL,
    created_by_user_account_id INT UNSIGNED NULL,
    UNIQUE KEY uq_privacy_policy_versions_hash (text_hash),
    KEY idx_privacy_policy_versions_created (created_at),
    CONSTRAINT fk_privacy_policy_versions_author FOREIGN KEY (created_by_user_account_id)
        REFERENCES user_accounts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per sign-in: the version of the policy whose box the person
-- ticked, written when the session opens, whichever the method (for the
-- magic link the version travels in `magic_links.policy_version`). A
-- version that has since been replaced is still recorded as it was shown —
-- it never blocks a sign-in. No journal line per row: this table is the
-- record. The address is kept encrypted, with the core's `email` blind
-- index, because an account may go while the record of what its address
-- was told must not be read under somebody else's. Retention (IT-06): the
-- latest row of an address is kept while a member of the current scout
-- year is attached to it; the history older than three years is purged
-- daily. No list, no reminder, no « late » state is built on it.
CREATE TABLE IF NOT EXISTS privacy_policy_acknowledgements (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_account_id INT UNSIGNED NULL,
    email_encrypted BLOB NOT NULL,
    email_blind_index CHAR(64) NOT NULL,
    policy_version CHAR(12) NOT NULL,
    acknowledged_at DATETIME NOT NULL,
    KEY idx_privacy_policy_ack_email (email_blind_index, acknowledged_at),
    KEY idx_privacy_policy_ack_account (user_account_id),
    KEY idx_privacy_policy_ack_at (acknowledged_at),
    CONSTRAINT fk_privacy_policy_ack_account FOREIGN KEY (user_account_id)
        REFERENCES user_accounts(id) ON DELETE SET NULL,
    CONSTRAINT fk_privacy_policy_ack_version FOREIGN KEY (policy_version)
        REFERENCES privacy_policy_versions(version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── RGPD: the register of processing activities (chantier #1672, IT-08) ──
--
-- What the site declares about itself (Core\Privacy\ProcessingDeclaration,
-- the core's and each enabled module's) is read from the code and is never
-- stored nor edited here: the unit ADDS, it does not correct a declaration.
-- These two tables hold what only the unit knows. Every text is typed by a
-- superadmin and may name somebody (« le classeur de Jean au local »), so
-- each one is encrypted (context `<table>.<column>`) and none ever reaches
-- the journal, which names the row and the fields that changed, never what
-- they say. No author column on purpose: who changed what is in the journal
-- with the account id, and a row keyed on an account would be one more
-- thing an account erasure has to rewrite. Kept until the unit deletes it:
-- the register is the unit's own record (article 30), not data about a
-- person. Not public: every route reading them is `superadmin`
-- (Core\Http\Controller\PrivacyRegisterController).

-- The unit's complement to ONE declared processing, named by the module id
-- and the declaration's stable key (`core` / `member_records`). One row per
-- processing; a complement emptied of every field is deleted. A row whose
-- module was disabled or whose key disappeared stays, unread, and comes
-- back with them. Empty fields are NULL.
CREATE TABLE IF NOT EXISTS privacy_register_complements (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    module_id VARCHAR(64) NOT NULL,
    processing_key VARCHAR(64) NOT NULL,
    data_categories_encrypted BLOB NULL,
    recipients_encrypted BLOB NULL,
    transfers_encrypted BLOB NULL,
    retention_encrypted BLOB NULL,
    notes_encrypted BLOB NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_privacy_register_complements_processing (module_id, processing_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A processing the unit performs outside the site: a shared drive, a paper
-- file, an external service. `legal_basis` is a Core\Privacy\LegalBasis
-- value — a closed vocabulary, not a text anybody typed, hence in clear.
-- The name and the purpose are required; the other fields are NULL when
-- empty.
CREATE TABLE IF NOT EXISTS privacy_register_processings (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name_encrypted BLOB NOT NULL,
    purpose_encrypted BLOB NOT NULL,
    legal_basis VARCHAR(30) NOT NULL,
    data_subjects_encrypted BLOB NULL,
    data_categories_encrypted BLOB NULL,
    medium_encrypted BLOB NULL,
    recipients_encrypted BLOB NULL,
    transfers_encrypted BLOB NULL,
    retention_encrypted BLOB NULL,
    security_encrypted BLOB NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Data-subject requests (chantier RGPD #1672, IT-10)
-- ============================================================
-- A request a person made by another channel — a letter, an e-mail, a word
-- at the local — to exercise a right (access, erasure, rectification,
-- objection, restriction, portability), filed and followed by a superadmin
-- on Configuration › RGPD › Demandes (Core\Http\Controller\
-- PrivacyRequestController). Tracked only: the copy and the erasure are
-- IT-11's, a rectification is made in the existing screens and Desk.
--
-- In clear, what the deadline, the attention point, the journal and the
-- purge read: the type, the status (closed vocabularies, Core\Privacy\
-- Request\PrivacyRequestType and PrivacyRequestStatus), the dates, the
-- record ids, and the core's `email` blind index of an address. Encrypted
-- (context `<table>.<column>`): the person as noted at reception, the
-- requester, the content and every note — all of which name somebody, and
-- none of which ever reaches the journal.
--
-- The person is pointed at (a member, an account) AND named in words
-- (`subject_label_encrypted`): the pointer goes when that record is erased
-- (ON DELETE SET NULL), the words stay, because a closed request is kept
-- three years after its closing to prove the unit answered (decision D5,
-- docs/privacy/inventory.md), then deleted by the retention purge with its
-- notes (Core\Privacy\Retention\RetentionPurge). A merge repoints
-- `subject_member_id` (Core\Member\Duplicate\MemberMergeRepository).
-- `closed_at` is set exactly while the status is a closed one: an open
-- request is never purged. `revision` grows at every change; a follow-up
-- form posts the one its page showed, and a stale one is refused. No author
-- column: the journal carries the account.
CREATE TABLE IF NOT EXISTS privacy_requests (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    request_type VARCHAR(20) NOT NULL,
    status VARCHAR(20) NOT NULL,
    subject_kind VARCHAR(10) NOT NULL,
    subject_member_id INT UNSIGNED NULL,
    subject_user_account_id INT UNSIGNED NULL,
    subject_email_blind_index CHAR(64) NULL,
    subject_label_encrypted BLOB NOT NULL,
    requester_encrypted BLOB NULL,
    details_encrypted BLOB NULL,
    received_on DATE NOT NULL,
    extension_notified_on DATE NULL,
    closed_at DATETIME NULL,
    revision INT UNSIGNED NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    KEY idx_privacy_requests_closed (closed_at),
    KEY idx_privacy_requests_email (subject_email_blind_index),
    CONSTRAINT fk_privacy_requests_member FOREIGN KEY (subject_member_id)
        REFERENCES members(id) ON DELETE SET NULL,
    CONSTRAINT fk_privacy_requests_account FOREIGN KEY (subject_user_account_id)
        REFERENCES user_accounts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The follow-up notes of one request: added, never rewritten, so that two
-- superadmins writing at once each keep theirs. Deleted with the request.
CREATE TABLE IF NOT EXISTS privacy_request_notes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    request_id INT UNSIGNED NOT NULL,
    note_encrypted BLOB NOT NULL,
    created_at DATETIME NOT NULL,
    KEY idx_privacy_request_notes_request (request_id, id),
    CONSTRAINT fk_privacy_request_notes_request FOREIGN KEY (request_id)
        REFERENCES privacy_requests(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The copy of a person's data prepared from an access or portability
-- request (chantier RGPD #1672, IT-11): one at a time per request, built by
-- the background task `core`/`privacy_export_build`
-- (Core\Privacy\Request\Copy\Task\BuildPrivacyExportHandler) into an
-- AES-256 encrypted ZIP under `storage/temp/privacy-exports/` — never under
-- `public/`, never in a backup (`temp` is not archived) — and served once,
-- through PHP, to the superadmin who asked for it.
--
-- No personal data in clear. `copy_encrypted` holds the copy as the
-- superadmin reviewed it — the data the page showed, with what they left
-- out removed and the passages they masked replaced — so the archive holds
-- exactly that, whatever arrived since (a notification, a login);
-- `password_encrypted` the archive's password, shown once on the page that
-- asked for it. Both are encrypted (contexts `privacy_exports.copy` and
-- `privacy_exports.password`) and emptied the moment the archive is built or
-- fails. `content_fingerprint` is the SHA-256 of the data the review page
-- showed, checked when the review is posted: a review is never applied to
-- data it was not made on. The archive's file name is random and never
-- derived from the request.
--
-- A row lives `expires_at` at most (Core\Privacy\Request\Copy\PrivacyExport::
-- LIFETIME_HOURS after its creation): the task `core`/`privacy_export_purge`
-- deletes it with its archive then, the retention purge does it again every
-- day, closing the request deletes it, and so does erasing the request
-- (cascade). A download marks it `downloaded` and deletes the archive.
CREATE TABLE IF NOT EXISTS privacy_exports (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    request_id INT UNSIGNED NOT NULL,
    status VARCHAR(12) NOT NULL,
    requested_by_user_account_id INT UNSIGNED NULL,
    content_fingerprint CHAR(64) NOT NULL,
    copy_encrypted MEDIUMBLOB NULL,
    password_encrypted BLOB NULL,
    archive_name VARCHAR(64) NULL,
    failure VARCHAR(32) NULL,
    created_at DATETIME NOT NULL,
    finished_at DATETIME NULL,
    downloaded_at DATETIME NULL,
    expires_at DATETIME NOT NULL,
    UNIQUE KEY uq_privacy_exports_request (request_id),
    KEY idx_privacy_exports_expires (expires_at),
    CONSTRAINT fk_privacy_exports_request FOREIGN KEY (request_id)
        REFERENCES privacy_requests(id) ON DELETE CASCADE,
    CONSTRAINT fk_privacy_exports_account FOREIGN KEY (requested_by_user_account_id)
        REFERENCES user_accounts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- creation_claims: one row per single-use token of a creation form
-- (Core\Creation\CreationGuard, issue #2144). The UNIQUE key is the whole
-- mechanism: of two requests carrying the same token, the one that inserts
-- the row creates the object, the other is led to it.
--
-- `owner_key` is `account:<id>`, or `session:<sha-256>` for a form open to
-- everybody; `action` names what is created (`finance.campaign`);
-- `object_id` is what was created, NULL while the first request is still at
-- it. A row without an object is deleted when that request refuses or
-- fails. No foreign key: the object may live in any table, and the row is
-- gone within a day (Core\Creation\Task\PurgeCreationClaimsHandler).
CREATE TABLE creation_claims (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    owner_key VARCHAR(80) NOT NULL,
    action VARCHAR(64) NOT NULL,
    token CHAR(36) NOT NULL,
    object_id INT UNSIGNED NULL,
    claimed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_creation_claims_token (owner_key, action, token),
    INDEX idx_creation_claims_claimed_at (claimed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
