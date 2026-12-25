-- registration module: public "inscriptions" workflow — a prospective
-- family submits a request (status 'pending'), staff review it (accepted/
-- refused/withdrawn), and an accepted one is automatically migrated into a
-- real member once Desk reconciliation (or a manual link by Desk tiers
-- number) finds it (status 'encoded') — see module docs and ARCHITECTURE.md.
--
-- registration_requests deliberately does NOT store a requester
-- user_account_id: linking a request to an identified visitor is always
-- recomputed from email_blind_index (primary) and
-- registration_secondary_emails (confirmed secondary addresses) against
-- Core\Security\AuthSession::getEmail()'s own blind index — the same
-- "never persist the link, always re-derive it" approach
-- Core\Member\MemberService::getLinkedMembers() already uses for members,
-- so a request never becomes unreachable just because an account's email
-- changed after submission.
CREATE TABLE registration_requests (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    -- The scout year this request targets — public year + 1 normally, or
    -- the current public year when a valid in-year code was supplied
    -- (Service\SlotService / registration_year_codes below).
    scout_year_id INT UNSIGNED NOT NULL,
    -- All identity data is a BLOB encrypted via Core\Security\
    -- EncryptionService, encrypted/decrypted only in Repository\
    -- RegistrationRequestRepository — never in a Service, Controller, or
    -- journal entry (SECURITY.md §5).
    parent_name_encrypted BLOB NOT NULL,
    child_last_name_encrypted BLOB NOT NULL,
    child_first_name_encrypted BLOB NOT NULL,
    -- Three values, matching Desk's own "Genre" column domain (F/H/X) —
    -- see Core\Import\DeskImportValidator (issue #871).
    gender_encrypted BLOB NOT NULL,
    birth_date_encrypted BLOB NOT NULL,
    street_encrypted BLOB NOT NULL,
    number_encrypted BLOB NOT NULL,
    postal_code_encrypted BLOB NOT NULL,
    city_encrypted BLOB NOT NULL,
    email_encrypted BLOB NOT NULL,
    -- Exact-match lookup: tracking-page linkage (by email) and the
    -- staff-facing possible-duplicate signal. Never used to block a
    -- submission (Service\RegistrationService never refuses on a
    -- blind-index match — see the class docblock).
    email_blind_index CHAR(64) NOT NULL,
    phone1_encrypted BLOB NOT NULL,
    phone2_encrypted BLOB,
    remarks_encrypted BLOB,
    -- Blind index of the normalized (last name, first name, birth date)
    -- triple, computed via Core\Service\TextNormalizerService::
    -- normalizeName() (module spec) — Service\ReconciliationService's
    -- exact-match key against freshly Desk-imported members. Comparison
    -- only, never displayed.
    name_dob_blind_index CHAR(64) NOT NULL,
    -- The same triple whatever its spelling (issue #2029): accents,
    -- hyphens, apostrophes and spaces do not count (Core\Member\
    -- NameDobKey::spelling(), a blind-index context of its own). What
    -- « refusée, puis redéposée » compares; never the reconciliation, which
    -- keeps the exact index above. NULL only on a row written before the
    -- column: Repository\RegistrationRequestRepository computes it the
    -- next time it compares. Comparison only, never displayed.
    name_dob_spelling_blind_index CHAR(64) NULL,
    -- The NameDobKey::SPELLING_VERSION the index above was computed with
    -- (issue #2076): an older or NULL one is computed again, by the same
    -- repository, before it is compared — so that a rule added later
    -- applies to the requests already stored, not only to new ones.
    name_dob_spelling_version SMALLINT NULL,
    -- NULL = "pas de préférence". Deliberately no ON DELETE behavior
    -- beyond the FK default (RESTRICT) — a section actually referenced by
    -- a pending request should not silently disappear from under it.
    desired_section_id INT UNSIGNED NULL,
    -- Iteration 5's full progression: pending -> accepted -> encoded
    -- (automatic at Desk reconciliation, or manual linking — same code
    -- path, see Service\ReconciliationService), plus two exits (refused,
    -- withdrawn), both manual. encoded/refused/withdrawn are the three
    -- FINAL states that start the retention clock (final_at below).
    status ENUM('pending', 'accepted', 'refused', 'withdrawn', 'encoded') NOT NULL DEFAULT 'pending',
    received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    -- Tracking-page token (see Service\TrackingService): 32 random bytes,
    -- generated ONCE, when the request is created (issue #932), and never
    -- renewed — the link of the receipt is the very link of the acceptance
    -- and the refusal e-mails, resends and retries included. Stored twice,
    -- for two different questions: hashed here (SHA-256, Core\Security\
    -- CapabilityToken::hash() — 256 random bits need no slow KDF, issue
    -- #1126), compared in constant time against the value presented in the
    -- link — "is this the token?"; and encrypted in tracking_token_encrypted
    -- below — "what is this request's link?", which every e-mail to the
    -- family has to answer. Never stored, logged or compared in clear.
    tracking_token_hash VARCHAR(255) NOT NULL,
    tracking_token_encrypted BLOB NULL,
    -- When the link stops working (issue #932): the moment the request was
    -- filed (received_at) plus `registration_tracking_link_validity_months`
    -- calendar months, computed once at creation by Service\
    -- TrackingLinkValidity and frozen — changing the setting later only
    -- affects the requests filed after it. Checked on every public request
    -- by token (Repository\RegistrationRequestRepository::
    -- verifyTrackingToken()), no task and no deletion involved; it changes
    -- neither the request's state nor its retention, and the identified
    -- access by e-mail address ignores it. NULL (a row from before this
    -- column) reads as already expired.
    tracking_expires_at DATETIME NULL,
    -- "Section prévue" (module spec, itération 5) — decided by staff,
    -- distinct from desired_section_id ("section souhaitée", the parent's
    -- own pick, read-only once submitted). Never communicated to parents,
    -- never on the tracking page, whichever access path is used. The same
    -- field the "Passage" page (a later iteration) also writes to — one
    -- piece of data, two surfaces, not duplicated here.
    intended_section_id INT UNSIGNED NULL,
    -- Staff-chosen/overridden fee category — Core\Member\
    -- FeeEstimationService only ever SUGGESTS one (household size on the
    -- fiche, never applied automatically); this column is where the
    -- staff's actual decision is recorded, independent of the suggestion.
    fee_category_id INT UNSIGNED NULL,
    -- Free-form staff notes — chiefs only, chiffré au repos, jamais
    -- exposé aux parents, jamais journalisé (module spec's own privacy
    -- rule for this field, stricter than the rest of the fiche).
    internal_notes_encrypted BLOB NULL,
    -- Set only once status reaches 'encoded' — the real member this
    -- request became, via Service\ReconciliationService::migrate()
    -- (automatic match or manual link by Desk tiers number, one single
    -- code path either way). A member can be the target of at most one
    -- request (idx_rr_linked_member below) — Desk identity data itself
    -- never migrates, Desk stays authoritative (module spec).
    linked_member_id INT UNSIGNED NULL,
    -- Whether the decision e-mail has left is NOT a column here any more:
    -- every planned, attempted, sent, failed or cancelled acceptance or
    -- refusal e-mail is a row of registration_decision_emails below, and
    -- the tracking page reads its answer from there (issue #843, IT-05).
    -- Why a refused request was refused (issue #843, D6): 'no_room'
    -- (« Pas de place ») or 'other' (« Autre »). It feeds the
    -- recommendation's « Ancienne demande restée sans place » criterion,
    -- read on the same child's (name_dob_blind_index) requests of an
    -- EARLIER scout year — Service\RecommendationService. Set only while
    -- status is 'refused', cleared by any other transition. NULL also for
    -- a refusal recorded without a reason: none is known, so it never
    -- counts as « Pas de place ».
    refusal_reason ENUM('no_room', 'other') NULL,
    -- The moment status entered a FINAL state (encoded/refused/withdrawn)
    -- — both retention settings (Espace membres disappearance, permanent
    -- deletion) count from here, never from received_at, and this is the
    -- one column Task\PurgeRegistrationRequestsHandler filters on. Reset
    -- to NULL if a chief reverts a final state back to pending (module
    -- spec's manual "revenir en attente" transition).
    final_at DATETIME NULL,
    -- « Cette personne fait-elle ou a-t-elle fait partie d'une autre unité
    -- Les Scouts ? », asked on the public form since the chief's encoding
    -- procedure in Desk differs for somebody the federation already knows
    -- (issue #331). Three states, and NULL is not 'no': NULL means the
    -- question was never put — every request submitted before this column
    -- existed — while 'no' is a family that answered it. A chief reading a
    -- fiche has to be able to tell those apart, or an unasked question
    -- reads as a denial.
    --
    -- In clear rather than an encrypted BLOB: this is a flag, which
    -- SECURITY.md § Personal data lists among the columns that stay
    -- readable, and the answer alone identifies nobody. The unit's NAME is
    -- the personal datum here and is encrypted below, next to the rest of
    -- the fiche.
    previous_unit_answer ENUM('no', 'yes') NULL,
    -- The unit named when the answer is 'yes', free text as the family
    -- typed it — never matched against anything, never indexed: no list of
    -- the federation's units exists here, and a blind index on it would
    -- only build an oracle over where a child used to go.
    previous_unit_name_encrypted BLOB NULL,
    -- Blind index of the comparison-normalized submitted address (Core\
    -- Member\AddressNormalizer, same technique as member_addresses) —
    -- feeds the module's Api\HouseholdRegistrationCountProvider
    -- implementation, itself injected nullable into Core\Member\
    -- FeeEstimationService so the household-size suggestion also counts
    -- accepted/encoded registration requests, not just existing members.
    address_normalized_blind_index CHAR(64) NULL,
    -- Who took the request's last decision, and when (issue #1456) — what
    -- the fiche shows under the status, so that « qui a refusé cette
    -- demande ? » has an answer without reading the journal. Written in
    -- the same statement as the status by every transition of Service\
    -- RequestStatusService (accept, refuse, withdraw, revert to pending),
    -- and by a manual Desk link that turns a request that was not
    -- accepted into an encoded one (Service\MigrationService). Encoding an
    -- ACCEPTED request — the automatic reconciliation, or a manual link —
    -- leaves both alone: it carries out the acceptance, it is not a new
    -- decision, and who accepted the child is what stays worth knowing.
    --
    -- decided_at set with no account is a decision the site took itself
    -- (the automatic acceptance of the « Oui » requests, IT-10), shown as
    -- « automatique ». Both NULL: no decision recorded — a pending request
    -- never decided, a request decided before these columns existed, or
    -- one imported from an old site (Service\RequestImportService), whose
    -- author nobody knows. Accounts are deactivated, never deleted
    -- (schema/core.sql, user_accounts.is_active), so ON DELETE SET NULL is
    -- the integrity net of every other *_by column, not a path that runs.
    decided_by_user_account_id INT UNSIGNED NULL,
    decided_at DATETIME NULL,
    CONSTRAINT fk_rr_year FOREIGN KEY (scout_year_id) REFERENCES scout_years(id),
    CONSTRAINT fk_rr_section FOREIGN KEY (desired_section_id) REFERENCES sections(id),
    CONSTRAINT fk_rr_intended_section FOREIGN KEY (intended_section_id) REFERENCES sections(id),
    CONSTRAINT fk_rr_fee_category FOREIGN KEY (fee_category_id) REFERENCES fee_categories(id),
    CONSTRAINT fk_rr_linked_member FOREIGN KEY (linked_member_id) REFERENCES members(id),
    CONSTRAINT fk_rr_decided_by FOREIGN KEY (decided_by_user_account_id)
        REFERENCES user_accounts(id) ON DELETE SET NULL,
    INDEX idx_rr_email_blind (email_blind_index),
    INDEX idx_rr_name_dob_blind (name_dob_blind_index),
    INDEX idx_rr_name_dob_spelling (name_dob_spelling_blind_index),
    INDEX idx_rr_year (scout_year_id),
    INDEX idx_rr_status (status),
    INDEX idx_rr_final_at (final_at),
    INDEX idx_rr_address_blind (address_normalized_blind_index),
    -- A member can only ever be the migration target of one request — the
    -- same constraint that makes "refuser un numéro déjà lié à une autre
    -- demande" (manual linking) enforceable at the database level, not
    -- just in application code. Multiple NULLs are allowed (MySQL unique
    -- index semantics), so every not-yet-encoded request is unaffected.
    UNIQUE INDEX idx_rr_linked_member (linked_member_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Declared siblings the submitting visitor selected — always a link to a
-- REAL member (an actual Desk-imported member_years row for the effective
-- year), never a bare account. "Priority" itself (what a sibling link is
-- FOR) is a later iteration's concern; this iteration only captures which
-- links were declared at submission time.
CREATE TABLE registration_request_siblings (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    registration_request_id INT UNSIGNED NOT NULL,
    member_id INT UNSIGNED NOT NULL,
    CONSTRAINT fk_rrs_request FOREIGN KEY (registration_request_id) REFERENCES registration_requests(id) ON DELETE CASCADE,
    CONSTRAINT fk_rrs_member FOREIGN KEY (member_id) REFERENCES members(id),
    UNIQUE INDEX idx_rrs_pair (registration_request_id, member_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Secondary emails on a registration request — module-local rather than a
-- generalization of Core\Member\MemberEmailService: nothing else in this
-- codebase uses a polymorphic (subject_type, subject_id) owner, every
-- table here is FK'd to one single concrete owner concept, and a
-- registration request is explicitly not a member (it may end up refused,
-- never becoming one). Mirrors member_emails' shape/states (states, a
-- 32-random-byte token, explicit expiry) so the mechanics stay familiar,
-- without the FK deciding what a "member" is — except that the token is
-- stored as a SHA-256 (Core\Security\CapabilityToken::hash(), issue #1126)
-- rather than a password_hash(). At most five rows per request, whatever
-- their status (Service\SecondaryEmailService::MAX_SECONDARY_EMAILS). See
-- ARCHITECTURE.md's module hook section for the documented decision.
CREATE TABLE registration_secondary_emails (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    registration_request_id INT UNSIGNED NOT NULL,
    email_encrypted BLOB NOT NULL,
    email_blind_index CHAR(64) NOT NULL,
    status ENUM('pending', 'valid', 'inactive') NOT NULL DEFAULT 'pending',
    confirmation_token_hash VARCHAR(255),
    confirmation_expires_at DATETIME,
    last_confirmation_sent_at DATETIME,
    confirmed_at DATETIME,
    deactivated_at DATETIME,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_rse_request FOREIGN KEY (registration_request_id) REFERENCES registration_requests(id) ON DELETE CASCADE,
    UNIQUE INDEX idx_rse_request_blind (registration_request_id, email_blind_index),
    INDEX idx_rse_blind (email_blind_index)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- registration_confirmation_sends: one row per confirmation e-mail sent to
-- a secondary address of a request — first send or re-send — kept only
-- long enough to count them. Service\ConfirmationSendLimiter refuses the
-- 21st within an hour (issue #1126): removing an address deletes its row in
-- registration_secondary_emails, so the five-address cap alone would let a
-- tracking link remove and re-add addresses for ever, an e-mail each time.
--
-- Same shape as gallery_zip_downloads (modules/gallery/schema.sql): both
-- ends of the window comparison computed on the application clock in PHP,
-- purged daily by Task\PurgeConfirmationSendsHandler. Keyed on the request
-- and nothing else — no address is stored — and the rows go with it.
CREATE TABLE registration_confirmation_sends (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    registration_request_id INT UNSIGNED NOT NULL,
    -- Written from PHP (Core\Config\AppClock), never left to the column:
    -- the window's lower bound is computed on that same clock.
    created_at DATETIME NOT NULL,
    INDEX idx_rcs_request (registration_request_id, created_at),
    INDEX idx_rcs_created (created_at),
    CONSTRAINT fk_rcs_request FOREIGN KEY (registration_request_id)
        REFERENCES registration_requests(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- registration_existing_member_refusals: one row per « enfant déjà membre »
-- refusal of the public form (issue #1518, #1575 review), kept only long
-- enough to count them. Service\ExistingMemberProbeLimiter caps them per
-- signed-in account and per address over a rolling hour, because the
-- refusal tells whoever typed a name and a birth date whether that child is
-- a member (SECURITY.md §16).
--
-- Same shape as registration_confirmation_sends and human_check_rate_limits:
-- both ends of the window computed on the application clock in PHP, purged
-- daily by Task\PurgeConfirmationSendsHandler. It holds an account id, the
-- blind index of the address (Core\Security\RateLimitAddress::key(), HMAC —
-- never the address itself, which is personal data) and an instant: never
-- the name or the birth date that was tried. No foreign key to
-- user_accounts: the row outlives nothing but its hour, and deleting an
-- account must not wipe the address's count with it.
CREATE TABLE registration_existing_member_refusals (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    -- NULL for an anonymous visitor: only the address is counted then.
    user_account_id INT UNSIGNED NULL,
    ip_hash CHAR(64) NOT NULL,
    -- Written from PHP (Core\Config\AppClock), never left to the column:
    -- the window's lower bound is computed on that same clock.
    created_at DATETIME NOT NULL,
    INDEX idx_remr_account (user_account_id, created_at),
    INDEX idx_remr_ip (ip_hash, created_at),
    INDEX idx_remr_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Per-branch age bracket (entry age + duration) no longer lives here as of
-- this module version — it's resolved directly from Core\Member\
-- MemberYearService::BRANCHES (Repository\AgeBracketRepository), the same
-- federation age ranges member_stats already uses, rather than a second,
-- independently admin-configurable copy of the same numbers. An earlier
-- version of this schema declared a registration_age_brackets table here;
-- any install that already created it keeps that table, orphaned and
-- unused (this codebase's migration system never auto-drops a table it
-- finds but doesn't declare — Core\Database\SchemaComparator's own
-- deliberate safety rule, and drops.sql only ever supports explicit
-- column/foreign-key drops, not table drops).

-- Capacity for one slot (branch × year-in-branch), all sections of that
-- branch combined — the module's own unit of measure (see module docs),
-- never a per-section or per-birth-year number.
--
-- `capacity` is NULLABLE on purpose, and NULL IS NOT ZERO. The two carry
-- opposite meanings and nothing may conflate them:
--   NULL — no limit recorded for this slot. It is never announced full:
--          its level is always « Oui » (« Disponible »).
--   0    — the slot is deliberately CLOSED to registrations, which is a
--          real thing a chief may want to say and the only way to say it:
--          its level is always « Non » (« Complet »).
-- An empty box on /config/inscriptions stores NULL, and a typed 0 stores 0.
-- The classic PHP trap is a NULL read as a number, silently becoming 0 and
-- flipping an unconfigured branch to "complet" — which is why every read
-- path stays `?int` all the way down to Service\SlotMath::
-- levelForOccupancy(), rather than casting on the way out of the database.
-- A slot with no row at all is seeded with the module's default capacity
-- the first time a chief opens the management page (Service\SlotService::
-- seedMissingCapacities()); rows written before this column became
-- nullable hold 0 and therefore now read as "fermé" until a chief clears
-- them, which is exactly the behaviour those installs already had.
CREATE TABLE registration_slot_capacities (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    age_branch_id INT UNSIGNED NOT NULL,
    year_in_branch TINYINT UNSIGNED NOT NULL,
    capacity INT UNSIGNED NULL,
    UNIQUE INDEX idx_rsc_slot (age_branch_id, year_in_branch),
    CONSTRAINT fk_rsc_branch FOREIGN KEY (age_branch_id) REFERENCES age_branches(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- In-year registration code: lets a family arriving mid-year target the
-- CURRENT scout year instead of next year's. One row per scout year,
-- code stored in clear (module spec: "ce n'est pas une barrière de
-- sécurité", permanently displayed to the chief) — is_active false (or no
-- row at all for that year) means "no active code", which is itself the
-- only "close in-year registration" mechanism needed. Regenerating
-- overwrites `code` in place so the previous value stops matching
-- immediately, rather than appending a new row.
CREATE TABLE registration_year_codes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    scout_year_id INT UNSIGNED NOT NULL,
    code VARCHAR(20) NOT NULL,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE INDEX idx_ryc_year (scout_year_id),
    CONSTRAINT fk_ryc_year FOREIGN KEY (scout_year_id) REFERENCES scout_years(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Iteration 6 — "Passage" page: the destination section a chief picks for
-- an existing member changing branch for the TARGET scout year (public
-- year + 1, never the effective year — see Service\PassageService's own
-- docblock for why). This is planning data, not a fact about the member:
-- it belongs to the module, keyed on the permanent member_id (survives a
-- scout year change) plus the target scout year, never written to
-- member_years — Desk stays the sole source of truth once that year is
-- actually activated and re-imported. A row simply stops being relevant
-- (never purged) once its target year is no longer in the future; it is
-- never read outside the Passage page itself.
CREATE TABLE registration_section_transfers (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    member_id INT UNSIGNED NOT NULL,
    target_scout_year_id INT UNSIGNED NOT NULL,
    destination_section_id INT UNSIGNED NOT NULL,
    -- PHP-computed on every write (never SQL's NOW() / ON UPDATE
    -- CURRENT_TIMESTAMP — same portability rule as the rest of this
    -- module, so the SQLite test database behaves identically).
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE INDEX idx_rst_member_year (member_id, target_scout_year_id),
    CONSTRAINT fk_rst_member FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE CASCADE,
    CONSTRAINT fk_rst_year FOREIGN KEY (target_scout_year_id) REFERENCES scout_years(id) ON DELETE CASCADE,
    CONSTRAINT fk_rst_section FOREIGN KEY (destination_section_id) REFERENCES sections(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Iteration 8 — "Réinscription": a family's own answer about next scout
-- year, and the friends the child would like to be with.
--
-- **The absence of a row IS "no answer yet".** There is deliberately no
-- third `decision` value: a campaign that has to tell "still silent" from
-- "answered" reads the same fact from the same place either way, and a
-- 'pending' row would be a second way to say nothing — one that a
-- reminder query could then disagree with.
--
-- Keyed on the permanent member_id plus the TARGET scout year, exactly
-- like registration_section_transfers above and for the same reason: this
-- is planning data belonging to the module, never a fact written onto the
-- member's Desk-sourced record. The family's answer sets the departure
-- flag; the staff may then correct it on the Départs page and their
-- decision is what counts, but the family's own answer here is never
-- modified or erased by that correction.
CREATE TABLE registration_reenrollments (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    member_id INT UNSIGNED NOT NULL,
    scout_year_id INT UNSIGNED NOT NULL,
    decision VARCHAR(20) NOT NULL,
    -- The section the family would like, when the child changes branch
    -- and the arrival branch has more than one visible, active section.
    -- NULL is ordinary: most answers do not get asked the question.
    preferred_section_id INT UNSIGNED NULL,
    -- Free text a family wrote about their own child — personal data, so
    -- a BLOB encrypted through Core\Security\EncryptionService, decrypted
    -- only in the Repository (SECURITY.md §5). No blind index: nobody
    -- ever searches a comment by its exact text.
    family_comment_encrypted BLOB NULL,
    -- PHP-computed on every write (never SQL's NOW() — same portability
    -- rule as the rest of this module, so the SQLite test database
    -- behaves identically).
    answered_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    -- Who submitted it, when a signed-in account did. NULL for an answer
    -- that came through a family's own tracking link, which carries no
    -- account.
    answered_by_user_account_id INT UNSIGNED NULL,
    -- What the automatic link with the « Départs » page last wrote into
    -- member_years.leaving for this child (roadmap IT-16). NULL means it
    -- has never written anything.
    --
    -- This column is what makes « the staff has the last word » decidable
    -- without a second history: the automation owns the box only while
    -- the box still holds what the automation left there. The moment
    -- member_years.leaving differs from this value, somebody on the staff
    -- moved it, and no later family answer overwrites it.
    applied_leaving TINYINT(1) NULL,
    UNIQUE INDEX idx_rre_member_year (member_id, scout_year_id),
    CONSTRAINT fk_rre_member FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE CASCADE,
    CONSTRAINT fk_rre_year FOREIGN KEY (scout_year_id) REFERENCES scout_years(id) ON DELETE CASCADE,
    CONSTRAINT fk_rre_section FOREIGN KEY (preferred_section_id) REFERENCES sections(id) ON DELETE SET NULL,
    CONSTRAINT fk_rre_account FOREIGN KEY (answered_by_user_account_id) REFERENCES user_accounts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The « avec qui » list: free text a parent typed, plus what the server
-- silently made of it.
--
-- **`raw_name_encrypted` names a THIRD PARTY** — another unit's child,
-- written by somebody else's parent. It is personal data of the plainest
-- kind, so it is a BLOB encrypted like the comment above, and again with
-- no blind index: a wish is never looked up by its exact text, only read
-- back to the family that wrote it and resolved once, server-side.
--
-- `matched_member_id` and `match_state` are that resolution, recorded so
-- the optimiser does not redo it and so nobody has to guess afterwards
-- why a wish was or was not honoured. 'ambiguous' (several members match)
-- and 'none' are ordinary outcomes, not errors: the family typed a name,
-- not an identifier, and the interface deliberately offers no
-- autocompletion and no feedback about who was found.
--
-- `position` is the order the family typed them in, kept because the
-- wish cap is applied to the FIRST N: lowering the cap later must stop
-- using the extra rows without deleting what a family entered.
CREATE TABLE registration_friend_wishes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    reenrollment_id INT UNSIGNED NOT NULL,
    position INT UNSIGNED NOT NULL,
    raw_name_encrypted BLOB NOT NULL,
    matched_member_id INT UNSIGNED NULL,
    match_state VARCHAR(20) NOT NULL,
    INDEX idx_rfw_reenrollment (reenrollment_id),
    CONSTRAINT fk_rfw_reenrollment FOREIGN KEY (reenrollment_id) REFERENCES registration_reenrollments(id) ON DELETE CASCADE,
    CONSTRAINT fk_rfw_member FOREIGN KEY (matched_member_id) REFERENCES members(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The same « avec qui » question, asked on the PUBLIC registration form.
--
-- A separate table rather than a nullable second foreign key on
-- registration_friend_wishes: a request is not a member and has no
-- member_id, and a column that is null for half the rows is a column
-- nobody can read without knowing which half they are looking at. The two
-- tables hold the same shape and the same encryption, and they are read at
-- two different moments of a child's life.
--
-- The name is a THIRD PARTY, exactly as in registration_friend_wishes:
-- encrypted at rest, no blind index, never shown to the family named, and
-- resolved once server-side by the same matcher.
CREATE TABLE registration_request_friend_wishes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    registration_request_id INT UNSIGNED NOT NULL,
    position INT UNSIGNED NOT NULL,
    raw_name_encrypted BLOB NOT NULL,
    matched_member_id INT UNSIGNED NULL,
    match_state VARCHAR(20) NOT NULL,
    INDEX idx_rrfw_request (registration_request_id),
    CONSTRAINT fk_rrfw_request FOREIGN KEY (registration_request_id) REFERENCES registration_requests(id) ON DELETE CASCADE,
    CONSTRAINT fk_rrfw_member FOREIGN KEY (matched_member_id) REFERENCES members(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The STAFF's own entry on the Passage page (roadmap IT-17): the section
-- a chief believes this child should go to, and an internal note about
-- them.
--
-- A table of its own rather than more columns on registration_reenrollments,
-- for the reason IT-16 already established one way round: the staff moving
-- something must never fabricate a family answer. Every reader of
-- registration_reenrollments treats a row as « this family has answered »
-- — the campaign's tracking, its reminder list, the family's own page — so
-- a chief typing a note for a child whose family never answered would take
-- them out of the reminder list by writing about them.
--
-- Keyed on the TARGET year, like the answers it sits beside: this is a
-- decision about next year, and it resets on its own when next year
-- becomes this year.
--
-- staff_note_encrypted is an internal note about a child, often about
-- exactly the things a departure comment is about — encrypted at rest,
-- decrypted only in the Repository (SECURITY.md §5), never in an export a
-- family receives and never in the journal.
CREATE TABLE registration_passage_notes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    member_id INT UNSIGNED NOT NULL,
    scout_year_id INT UNSIGNED NOT NULL,
    preferred_section_id INT UNSIGNED NULL,
    staff_note_encrypted BLOB NULL,
    -- The optional AI re-reading of the family's free comment (roadmap
    -- IT-17): what a model thinks the family asked for that the dedicated
    -- fields did not capture.
    --
    -- `ai_source_hash` is a hash of the comment the suggestion was drawn
    -- from, and it is what makes « one call per comment, never one per
    -- page view » decidable: a comment whose hash still matches has
    -- already been read, and a family who edits theirs gets exactly one
    -- new call. It is a hash of text nobody looks up by it — no blind
    -- index, no lookup, only an equality test against a value we hold.
    --
    -- `ai_confirmed` is the chief's mark that they read the suggestion
    -- and agree with it.
    --
    -- `ai_section_id` and `ai_friend_member_ids` are the same reading in a
    -- shape the optimiser can use (issue #733): the section and the
    -- friends the model found in the comment, ALREADY RESOLVED here — a
    -- section of the arrival branch, members matched by the module's own
    -- name matcher — and left empty when the text was ambiguous rather
    -- than guessed. Ids only: the comment itself and the names it carries
    -- never leave the encrypted columns. The optimiser ranks them after
    -- the staff's choice and the family's own fields.
    ai_source_hash VARCHAR(64) NULL,
    ai_suggestion_encrypted BLOB NULL,
    ai_confirmed TINYINT(1) NOT NULL DEFAULT 0,
    ai_section_id INT UNSIGNED NULL,
    ai_friend_member_ids TEXT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_by_user_account_id INT UNSIGNED NULL,
    UNIQUE INDEX idx_rpn_member_year (member_id, scout_year_id),
    CONSTRAINT fk_rpn_member FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE CASCADE,
    CONSTRAINT fk_rpn_year FOREIGN KEY (scout_year_id) REFERENCES scout_years(id) ON DELETE CASCADE,
    CONSTRAINT fk_rpn_section FOREIGN KEY (preferred_section_id) REFERENCES sections(id) ON DELETE SET NULL,
    CONSTRAINT fk_rpn_ai_section FOREIGN KEY (ai_section_id) REFERENCES sections(id) ON DELETE SET NULL,
    CONSTRAINT fk_rpn_account FOREIGN KEY (updated_by_user_account_id) REFERENCES user_accounts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The acceptance and refusal e-mails of a request (issue #843, D8 / IT-05):
-- one row per e-mail the module planned or tried to send — a first send, a
-- retry after a failure, a resend after a success — never one row per
-- request rewritten in place, so the history a chief reads on the fiche is
-- the history that happened (Repository\DecisionEmailRepository).
--
-- **A row belongs to one decision.** `superseded_at` is set, on every row of
-- the request still open to it, by the very write that changes the request's
-- status (RegistrationRequestRepository::updateStatus(), one transaction):
-- from then on the row describes an earlier decision. A row still
-- 'scheduled' at that moment never happened, so it is 'cancelled' with
-- cancel_reason 'decision_changed' (« Annulé suite à un changement de
-- décision ») and can no longer be claimed; a row already sent or failed
-- keeps its state, because that is what happened. The tracking page shows
-- an acceptance or a refusal only once a row of THAT decision, not
-- superseded, is 'sent' (Service\RequestStatusService::visibleStatus(),
-- R3): an earlier decision's e-mail never makes a later one visible, and a
-- resend is a row of its own, so the first send's date is never rewritten.
--
-- **The claim.** A row is sent by whoever moves it to 'sending' — one
-- conditional UPDATE from 'scheduled', or one INSERT already in 'sending' —
-- and `active_request_id` is what makes that atomic across two clicks or
-- two scheduler passes: it holds registration_request_id while the row is
-- 'scheduled' or 'sending', NULL otherwise, and its UNIQUE index (several
-- NULLs allowed on both engines) refuses a second e-mail in play for the
-- same request. The same claim the core's sent_email_claims gives
-- recomputed recipients, kept on the domain row because there is one here
-- (Core\Notification\NotificationRepository::claimForEmail() is the
-- precedent).
--
-- `failure_code` is the technical category of a failure ('body_not_written',
-- 'mail_transport', 'interrupted'); `failure_message` the French sentence a
-- chief may read, gated at the WRITE site (Core\Exception\
-- UserFacingMessage, AGENTS.md). The transport's own text is never stored:
-- an SMTP refusal routinely quotes the recipient's address, the reason the
-- core's deliverability probe keeps a category and never the server's text.
--
-- Deleted with its request (ON DELETE CASCADE, and explicitly by
-- RegistrationRequestRepository::deleteById(), which the retention purge
-- goes through): it is data about a request and lives exactly as long.
-- Dates are PHP-computed on every write, like the rest of this module.
CREATE TABLE registration_decision_emails (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    registration_request_id INT UNSIGNED NOT NULL,
    decision ENUM('accepted', 'refused') NOT NULL,
    -- 'communicated_elsewhere' (« Communiquée par l'ancien site », chantier
    -- #1142, D2) is not an e-mail at all: the decision of a request
    -- imported from another site, which that site had already told the
    -- family. Written once by the import (Service\RequestImportService),
    -- never claimed, never sent, never retried — every send path reads
    -- 'scheduled', 'sending' or 'failed' only — and, while not superseded,
    -- it makes the decision visible exactly as a 'sent' row does. Its
    -- sent_at stays NULL: nothing here pretends this site sent anything.
    state ENUM('scheduled', 'sending', 'sent', 'failed', 'cancelled', 'communicated_elsewhere') NOT NULL DEFAULT 'scheduled',
    -- When it is due — NULL for a send a chief started by hand, which has
    -- no due date of its own.
    due_at DATETIME NULL,
    -- 1 for the first try of this decision's e-mail, and one more for each
    -- earlier try of it that did not end cancelled.
    attempt SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    -- A send started after this decision's e-mail had already gone out once.
    is_resend TINYINT(1) NOT NULL DEFAULT 0,
    attempted_at DATETIME NULL,
    sent_at DATETIME NULL,
    failed_at DATETIME NULL,
    failure_code ENUM('body_not_written', 'mail_transport', 'interrupted', 'mail_temporary') NULL,
    failure_message VARCHAR(500) NULL,
    cancelled_at DATETIME NULL,
    cancel_reason ENUM('decision_changed') NULL,
    superseded_at DATETIME NULL,
    active_request_id INT UNSIGNED NULL,
    -- Only scheduler-claimed attempts participate in bounded recovery.
    automatic_attempt TINYINT(1) NOT NULL DEFAULT 0,
    automatic_retry_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    recovery_processed_at DATETIME NULL,
    -- A 'communicated_elsewhere' row only: when the old site decided, as
    -- the imported archive says; NULL when it does not say.
    communicated_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_rde_request FOREIGN KEY (registration_request_id) REFERENCES registration_requests(id) ON DELETE CASCADE,
    UNIQUE INDEX idx_rde_active_request (active_request_id),
    INDEX idx_rde_state_due (state, due_at),
    INDEX idx_rde_recovery (automatic_attempt, state, recovery_processed_at, superseded_at, id),
    INDEX idx_rde_request (registration_request_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
