-- retro module: anonymous retrospective boards.
--
-- Anonymity is the entire point of this feature (see the module's README-
-- level spec) — retro_comments and retro_votes deliberately carry NO
-- column of any kind (member_id, user_account_id, session id, ip_address,
-- cookie value) that could link an entry back to a person. retro_votes'
-- voter_hash is a one-way HMAC (Core\Security\EncryptionService's blind
-- index, same technique as the rest of the codebase's blind-indexed
-- lookups) of (voter identifier, board_id, comment_id) — it can answer
-- "has this person already voted on this comment?" and nothing else.

CREATE TABLE retro_boards (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(150) NOT NULL,
    board_date DATE NOT NULL,
    -- No FK to calendar_events: the calendar module is an optional
    -- dependency (ARCHITECTURE.md §7.5) and may be disabled after a board
    -- already links to one of its events — the reference simply becomes
    -- unresolvable rather than the column becoming orphaned/invalid.
    calendar_event_id INT UNSIGNED NULL,
    -- Opaque token for the /r/{token} fallback URL (always present,
    -- regenerable). short_code additionally registers the same target with
    -- Core\Url\ShortUrlService when available — see Service\BoardService.
    -- The token is a long-lived bearer credential the chief re-displays
    -- (share link, QR), so it is encrypted at rest with a blind index for
    -- lookup (same pattern as user_accounts.email), never plaintext.
    token_encrypted BLOB NOT NULL,
    token_blind_index CHAR(64) NOT NULL,
    short_code VARCHAR(20) NULL,
    status ENUM('open', 'closed', 'archived') NOT NULL DEFAULT 'open',
    -- Who may open the board and every one of its /r/{token} routes, who
    -- sees its link in the calendar and the personal ICS feed, and how a
    -- vote is deduplicated — one setting for the three, since each follows
    -- from the others (issue #833, Service\BoardAccess):
    --   animators   a session at intendant or above; votes keyed by account
    --   identified  any logged-in account, parents included; same keying
    --   public      anyone holding the link; votes keyed by the anonymous
    --               cookie, and the link is never published anywhere
    -- Frozen once a vote exists: a vote recorded under one keying must
    -- never be counted again under the other.
    access_mode ENUM('animators', 'identified', 'public') NOT NULL DEFAULT 'animators',
    vote_mode ENUM('unlimited', 'budget') NOT NULL DEFAULT 'unlimited',
    vote_budget INT UNSIGNED NOT NULL DEFAULT 5,
    votes_visible BOOLEAN NOT NULL DEFAULT TRUE,
    max_comment_length INT UNSIGNED NOT NULL DEFAULT 140,
    auto_close_delay ENUM('none', '2h', '24h', '3d', '7d') NOT NULL DEFAULT '7d',
    -- Precomputed at creation/whenever auto_close_delay changes — the
    -- run_at of the corresponding scheduled_actions row (Task\
    -- AutoCloseHandler), kept here too so the board list/edit page can
    -- display "closes in X" without re-deriving it from the scheduler.
    auto_close_at DATETIME NULL,
    -- Cached once at close time (Service\SummaryService) — never
    -- regenerated automatically, so it survives even if llm_connector is
    -- later disabled.
    --
    -- Free text drawn from the participants' comments, which name people
    -- as often as not, so a BLOB encrypted under the context
    -- `retro_boards.ai_summary` and decrypted only in Repository\
    -- BoardRepository. MEDIUMBLOB because the ciphertext is 28 bytes longer
    -- than the TEXT it replaces. It used to be a clear `ai_summary TEXT`;
    -- that column no longer appears here, so MigrationRunner leaves it on
    -- an upgraded database, and Repository\FreeTextCarryOver encrypts and
    -- empties it (see drops.sql for why it is not dropped in the same
    -- release).
    ai_summary_encrypted MEDIUMBLOB NULL,
    -- Keyed fingerprint of the comments the summary was made from: closing
    -- a reopened board whose comments have not changed keeps the summary
    -- instead of asking the AI again (issue #1934).
    ai_summary_source_key CHAR(64) NULL,
    -- The chief who created the board — board metadata, not a participant
    -- action, so this is explicitly allowed (unlike retro_comments/
    -- retro_votes below).
    created_by INT UNSIGNED NULL,
    -- When true (default) and a closing address is set, Service\
    -- BoardService::close() / Task\AutoCloseHandler emails the visible
    -- comments + AI summary to that address on closure. The address
    -- defaults to the creating chief's own address at creation time (form-
    -- layer default, not re-resolved later) but is editable per board and
    -- stays NULL for boards created before this feature existed — a NULL
    -- address never sends regardless of close_notify_enabled.
    --
    -- An e-mail address is personal data, so it is a BLOB encrypted under
    -- the context `retro_boards.close_notify_email` and decrypted only in
    -- Repository\BoardRepository, with a blind index (purpose
    -- `retro_board_close_notify_email`, normalised address) for the RGPD
    -- lookup of « the boards that notify this person ». It used to be a
    -- clear `close_notify_email VARCHAR(255)`; that column no longer
    -- appears here, so MigrationRunner leaves it on an upgraded database,
    -- and Repository\NotifyAddressCarryOver encrypts and empties it;
    -- drops.sql drops it once it is empty (issue #1736).
    close_notify_enabled BOOLEAN NOT NULL DEFAULT TRUE,
    close_notify_email_encrypted BLOB NULL,
    close_notify_email_blind_index CHAR(64) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    closed_at DATETIME NULL,
    UNIQUE INDEX idx_retro_boards_token (token_blind_index),
    UNIQUE INDEX idx_retro_boards_short_code (short_code),
    INDEX idx_retro_boards_status (status),
    INDEX idx_retro_boards_notify_email (close_notify_email_blind_index),
    CONSTRAINT fk_retro_boards_created_by FOREIGN KEY (created_by) REFERENCES user_accounts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE retro_comments (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    board_id INT UNSIGNED NOT NULL,
    column_key ENUM('good', 'improve', 'suggestion') NOT NULL,
    -- What the participant wrote, encrypted under the context
    -- `retro_comments.body` and decrypted only in Repository\
    -- CommentRepository: anonymous, but free text that names people as
    -- often as not. No blind index — nothing searches comments. The length
    -- limit is retro_boards.max_comment_length, enforced at write time.
    body_encrypted BLOB NULL,
    -- LEGACY, and nullable on purpose: the clear text, as it was stored
    -- before body_encrypted existed. Nothing writes it any more, and
    -- Repository\FreeTextCarryOver encrypts and empties what an upgraded
    -- installation still holds there. It stays DECLARED, unlike the other
    -- retired columns of this module, because it was NOT NULL without a
    -- default: left undeclared, an upgraded database would keep that
    -- constraint and refuse every new comment. Declared nullable, the
    -- migration relaxes it. drops.sql removes it once every installation
    -- has carried its values over (not in this release).
    body VARCHAR(200) NULL,
    -- Denormalized SUM(retro_votes.weight) for this comment, kept in sync
    -- transactionally by Service\VoteService — avoids a join/aggregate on
    -- every board render and poll.
    votes INT UNSIGNED NOT NULL DEFAULT 0,
    hidden BOOLEAN NOT NULL DEFAULT FALSE,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_retro_comments_board (board_id, column_key),
    CONSTRAINT fk_retro_comments_board FOREIGN KEY (board_id) REFERENCES retro_boards(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE retro_votes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    comment_id INT UNSIGNED NOT NULL,
    -- Denormalized: lets Service\VoteService sum a voter's total spend
    -- across an entire board (budget mode) without joining through
    -- retro_comments.
    board_id INT UNSIGNED NOT NULL,
    -- One-way HMAC of (voter identifier, board_id, comment_id) — the
    -- dedup key: "has this voter already voted on this exact comment?".
    voter_hash VARCHAR(64) NOT NULL,
    -- A SECOND one-way HMAC of (voter identifier, board_id) only — never
    -- comment-scoped. Budget mode needs to sum how many points a voter has
    -- allocated across an ENTIRE board, which voter_hash alone cannot
    -- answer (it differs per comment by design, so it carries no common
    -- value to SUM() across a voter's rows). This column intentionally
    -- links a voter's own rows together WITHIN one board — the minimum
    -- correlation a shared-budget feature requires — but never reveals who
    -- they are, and a different board yields an unrelated hash.
    voter_board_hash VARCHAR(64) NOT NULL,
    -- 1 for an unlimited-mode like; 1-N points currently allocated in
    -- budget mode (a row is deleted once its weight reaches 0, not kept at
    -- weight=0 — see Service\VoteService::removePoint()).
    weight INT UNSIGNED NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE INDEX idx_retro_votes_dedup (comment_id, voter_hash),
    INDEX idx_retro_votes_board_voter (board_id, voter_board_hash),
    CONSTRAINT fk_retro_votes_comment FOREIGN KEY (comment_id) REFERENCES retro_comments(id) ON DELETE CASCADE,
    CONSTRAINT fk_retro_votes_board FOREIGN KEY (board_id) REFERENCES retro_boards(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Short-lived rows only — Task\PurgeRateLimitHandler deletes anything past
-- the rate-limit window on a schedule. identifier_hash is the same kind of
-- one-way HMAC as retro_votes.voter_hash (never the raw cookie/session
-- value), since even a short-lived link between a raw identifier and a
-- timestamped action stream is exactly the correlation risk the module's
-- anonymity guarantee exists to avoid. 'board_ai_shorten' and
-- 'board_ai_moderation' rows count a public board's two daily AI budgets
-- (issue #1128): their identifier_hash is the board's, not a visitor's,
-- and they are kept a day rather than hours.
-- Every value Service\RateLimitService::ACTION_TYPES lists must be here —
-- 'shorten' was missing, and every « Raccourcir » failed on the INSERT.
CREATE TABLE retro_rate_limits (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    identifier_hash VARCHAR(64) NOT NULL,
    action_type ENUM('comment', 'vote', 'shorten', 'board_ai_shorten', 'board_ai_moderation') NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_retro_rate_limits_lookup (identifier_hash, action_type, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
