-- inbound_mail module
--
-- A read-only gateway onto one or more remote mailboxes (§7.1). Nothing in
-- this schema describes a folder, a flag or a draft: this is not a mail
-- client, and it never writes to the remote box (§7.5).

-- inbound_mailboxes: one configured remote mailbox.
--
-- The password is the only secret, is stored encrypted via
-- EncryptionService (BLOB), and is read exactly once — when a client is
-- about to connect. Nothing renders it, not even partially (§7.4).
CREATE TABLE IF NOT EXISTS inbound_mailboxes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    -- No name column: the account address is the box's name everywhere
    -- (D7 of the « courrier entrant simplifié » roadmap). It is encrypted,
    -- so every screen that shows it decrypts it.
    -- 'imap' | 'fake'. The abstraction exists so a native connector could
    -- be added later (§7.2); no such connector is implemented, and Gmail
    -- deliberately connects over IMAP with an app password.
    provider_type VARCHAR(20) NOT NULL DEFAULT 'imap',
    host VARCHAR(255) NOT NULL DEFAULT '',
    port SMALLINT UNSIGNED NOT NULL DEFAULT 993,
    -- 'ssl' | 'tls' | 'starttls'. Never a "no encryption" option and never
    -- a "skip certificate check" one: an invalid certificate is a failed
    -- connection, not a warning to click through (§7.5).
    encryption VARCHAR(20) NOT NULL DEFAULT 'ssl',
    -- The account name. Not a secret in the sense the password is, but it
    -- is an email address, so it is encrypted like every other one.
    username_encrypted BLOB NOT NULL,
    password_encrypted BLOB NOT NULL,
    -- Newline-separated folder paths, in the server's own naming. Empty
    -- means INBOX.
    folders TEXT NULL,
    -- The box's « Envoyés » folder, when the operator had to name it (#720):
    -- read for the consumers that handle sent mail (Api\HandlesOutboundMail).
    -- Empty means the folder the server marks \Sent (RFC 6154), found on
    -- its own; this is only the correction for a server that marks none.
    sent_folder VARCHAR(255) NULL,
    is_enabled TINYINT(1) NOT NULL DEFAULT 1,
    -- 'shared' | 'dedicated' (Api\MailboxPurpose), and the only setting
    -- that decides who analyses the box and who reads it.
    --
    -- A shared box is the unit's general mail: every active module analyses
    -- it, and a module's users see only the messages attached to something
    -- they manage — its propositions stay with the Staff d'U in « Courrier
    -- reçu ». A dedicated box is an address created for one module: that
    -- module alone analyses it, and its users read all of it.
    purpose VARCHAR(20) NOT NULL DEFAULT 'shared',
    -- The consumer a dedicated box belongs to. NULL on a shared box, and
    -- meaningless there.
    dedicated_to VARCHAR(50) NULL,
    -- What makes « a module has at most one reserved box » (D5) hold in
    -- the database: `dedicated_to`, except NULL for the consumers allowed
    -- several boxes (Api\MailboxPurpose::RESERVED_ONLY_CONSUMERS, the seed
    -- boxes) and on a shared box. NULLs never collide in a unique index, so
    -- the index constrains exactly the others. A partial index would say it
    -- directly, and MySQL has none; a GENERATED column would too, and the
    -- migration tooling (Core\Database\SqlParser, SchemaComparator) has no
    -- notion of one — it would create a plain NULL column on a fresh
    -- install, the index then holding nothing. So it is a plain column,
    -- written by InboundMailboxRepository::setPurpose() and nothing else,
    -- the same answer as mass_mail_notified_accounts.audience_row_key.
    dedication_key VARCHAR(50) NULL,
    -- 'never' | 'ok' | 'error'. 'never' is a real state, distinct from
    -- 'ok': a box that has not once connected must not look healthy.
    sync_state VARCHAR(20) NOT NULL DEFAULT 'never',
    last_synced_at DATETIME NULL,
    -- A sentence written for a superadmin by Service\MailboxErrorFormatter,
    -- never a library's own exception text — that routinely carries the
    -- account name and the server's verbatim rejection of a credential.
    last_error VARCHAR(500) NULL,
    last_error_at DATETIME NULL,
    -- When the current run of failed passes began: set by the first failure
    -- after a success, kept by the next ones, cleared by a success — and by
    -- switching the box back on, so a pause is never counted as an outage.
    -- `last_error_at` cannot stand in for it: every failed pass rewrites it,
    -- and the configuration page shows it as the time of the last error.
    -- What the attention point measures its grace from (#718 § C point 8);
    -- `last_synced_at` would count the time a box spent switched off.
    failing_since DATETIME NULL,
    -- Last failure accepted by the journal, for retry-safe deduplication; no server text.
    last_failure_signature VARCHAR(64) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE INDEX idx_mailbox_dedication_key (dedication_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- inbound_mailbox_cursors: how far each watched folder has been read.
--
-- An IMAP UID means nothing without its folder's UIDVALIDITY: a server that
-- renumbers a folder (restore, migration) announces it by changing that
-- value, and a cursor remembering only "last UID 4212" would then skip
-- every message below the new 4212 (§7.5). Storing the pair is what makes a
-- renumbering a re-read rather than a silent loss.
--
-- first_read_pending_uids: the messages a first read retained and has not
-- read yet (D11), as comma-separated UIDs, all at or below last_uid. A first
-- read takes the last twelve months by reception date, at most 5 000 — not
-- a UID range, so the list is named. NULL once it is read. MEDIUMTEXT:
-- 5 000 UIDs of up to ten digits do not fit in a TEXT.
--
-- read_attempt_uid / read_attempts: the message a pass started to read and
-- did not finish, and how many passes did (#1542). Written before the
-- message is fetched, cleared once it is done: only a pass that died —
-- out of memory, out of time — leaves it behind. At 3 the next pass steps
-- over that UID and journals it, rather than dying on it forever.
CREATE TABLE IF NOT EXISTS inbound_mailbox_cursors (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    mailbox_id INT UNSIGNED NOT NULL,
    folder VARCHAR(255) NOT NULL,
    uid_validity BIGINT UNSIGNED NOT NULL DEFAULT 0,
    last_uid BIGINT UNSIGNED NOT NULL DEFAULT 0,
    first_read_pending_uids MEDIUMTEXT NULL,
    read_attempt_uid BIGINT UNSIGNED NOT NULL DEFAULT 0,
    read_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE INDEX idx_cursor_mailbox_folder (mailbox_id, folder),
    CONSTRAINT fk_cursor_mailbox FOREIGN KEY (mailbox_id) REFERENCES inbound_mailboxes(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- inbound_messages: a message, and nothing about who it belongs to.
--
-- **A message is an entity of its own**, associable with zero, one or
-- several business objects through `inbound_message_links`. It used to
-- carry the consumer and the business reference in its own columns, which
-- made "one message, two owners" unrepresentable: a renter's email that is
-- also an invoice had to be stored twice or belong to one module only.
--
-- Everything a sender wrote is encrypted at rest: subject, addresses,
-- both bodies and — when a consumer asked for them — the raw headers. message_id_blind_index is the searchable form of the
-- Message-ID, used for deduplication and for threading a reply onto the
-- message it answers, since an encrypted column cannot be compared.
CREATE TABLE IF NOT EXISTS inbound_messages (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    mailbox_id INT UNSIGNED NOT NULL,
    folder VARCHAR(255) NOT NULL,
    uid_validity BIGINT UNSIGNED NOT NULL DEFAULT 0,
    imap_uid BIGINT UNSIGNED NOT NULL DEFAULT 0,

    -- LEGACY, and nullable on purpose. These three moved to
    -- inbound_message_links; nothing writes them any more, and the only
    -- reader left is the one-time backfill that turns each of them into a
    -- link (Repository\InboundMessageRepository::backfillLinks()).
    --
    -- They are still DECLARED rather than dropped because the backfill runs
    -- from the composition root, which is reached long after the schema
    -- migration on the very request that would have dropped them — a drop
    -- shipped here would delete the values before anything could read them.
    -- drops.sql says the same thing, and carries the statements that remove
    -- them once every installation has run the backfill at least once. The
    -- same expand-then-contract that rental_assets.calendar_id uses.
    consumer_id VARCHAR(50) NULL,
    business_reference VARCHAR(100) NULL,
    link_origin VARCHAR(20) NULL,

    message_id_blind_index VARCHAR(64) NOT NULL,
    -- What the message said, as a keyed fingerprint (issue #1912): sender,
    -- subject, bodies and attachments. A Message-ID is written by the
    -- sender, so a second message under it is this one only if this
    -- matches. NULL for a message stored before the column existed.
    content_blind_index VARCHAR(64) NULL,
    in_reply_to_blind_index VARCHAR(64) NULL,
    from_email_blind_index VARCHAR(64) NOT NULL,

    subject_encrypted BLOB NOT NULL,
    from_email_encrypted BLOB NOT NULL,
    from_name_encrypted BLOB NULL,
    message_id_encrypted BLOB NOT NULL,
    in_reply_to_encrypted BLOB NULL,
    -- Every address the message named, newline-separated and encrypted like
    -- the rest. A consumer's timeline shows them so a manager can tell a
    -- private reply from one copied to the whole staff.
    to_emails_encrypted BLOB NULL,
    -- MEDIUMBLOB, not BLOB (#1433). A plain BLOB caps at 65 535 bytes, and
    -- MessageContentSanitizer lets through 256 KiB of text and 512 KiB of
    -- HTML — an ordinary newsletter or a long quoted thread. Under a strict
    -- SQL mode the INSERT was refused, and that one message stopped its
    -- box: read again and refused again on every pass. The SQLite harness
    -- does not bound a BLOB, so no local run showed it.
    body_text_encrypted MEDIUMBLOB NOT NULL,
    -- Already sanitised through HtmlSanitizer and stripped of remote images
    -- before it was written (§7.9). The raw HTML is never stored: keeping it
    -- would mean every future reader has to remember to sanitise.
    body_html_encrypted MEDIUMBLOB NOT NULL,

    -- The message's raw header block, kept ONLY when a consumer that
    -- claimed the message asked for it (Api\MessageRetentionPreference,
    -- roadmap IT-22). NULL — the ordinary case — means nobody asked.
    --
    -- This is where a mail diagnosis lives: Authentication-Results,
    -- Received-SPF, DKIM-Signature and the chain of Received lines say
    -- whether a message was authenticated and what path it took. It is
    -- also where the IP addresses and server names are, which is why it
    -- is encrypted like everything else here and why it is opt-in rather
    -- than kept for every message that arrives. Truncated on write
    -- (Repository\InboundMessageRepository::MAX_RAW_HEADERS_BYTES) with
    -- the truncation declared inside the stored value, the way the
    -- support-package collectors declare theirs.
    raw_headers_encrypted BLOB NULL,

    -- The sender's own `Date:` header: shown as « envoyé le », and never
    -- used to decide anything (issue #1534). Anybody can write 2090 there.
    sent_at DATETIME NOT NULL,
    -- When the mail server received the message: IMAP `INTERNALDATE`,
    -- never later than the synchronisation that read it, or that
    -- synchronisation's clock when the server gave none (issue #1534).
    -- Retention, the quota's emergency purge, the intake budget and every
    -- listing go by this date, because the sender does not write it.
    --
    -- Nullable only for the rows stored before it existed: the reprise in
    -- `public/index.php` (`InboundMessageRepository::backfillReceivedAt()`)
    -- fills them from `created_at`, and the nightly purge runs it again
    -- before it reads, so no row is ever judged on a NULL.
    received_at DATETIME NULL,
    -- Why the site shows this message without having read it (issue #2102):
    -- too large, too complex, of unknown size, or fatal to every pass that
    -- tried (Api\UnreadReason). NULL for a message that was read. Such a row
    -- holds what the header said and nothing else, and no module is asked
    -- about it.
    unread_reason VARCHAR(20) NULL,
    -- The size the mail server gave it, for an unread message only.
    size_bytes BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    -- Automatic mail: a newsletter, a bounce, an acknowledgement, spam.
    -- Computed ONCE from the headers on arrival and never recomputed, never
    -- editable by hand: it is a technical observation about `Precedence`,
    -- `Auto-Submitted`, `List-Unsubscribe`, `X-Spam-Flag` and the sender,
    -- not a judgement somebody made.
    --
    -- **It changes nothing about storage or analysis.** A flagged message is
    -- offered to the consumers exactly like any other, which is
    -- indispensable: plenty of booking platforms send with
    -- `Precedence: bulk`. All it does is hide the message from the general
    -- mailbox by default, behind a filter that shows it again — and a
    -- message wrongly flagged becomes visible again the moment it carries
    -- an association or a proposition.
    is_bulk TINYINT(1) NOT NULL DEFAULT 0,
    -- 'received' | 'sent' (#720): sent means read in the box's « Envoyés »
    -- folder, and stored only because a consumer handling sent mail filed it
    -- (Api\HandlesOutboundMail).
    direction VARCHAR(10) NOT NULL DEFAULT 'received',
    -- Whether the receiving server vouched for the `From:` address (issue
    -- #1121, Core\Mail\MailAuthenticationResults::senderVerified()).
    -- Computed ONCE on arrival, from the header block the message came
    -- with — which is usually not kept, so it could not be recomputed
    -- later. 0 is the safe default and what every message stored before
    -- the check existed carries: nobody checked, so nobody vouched.
    sender_verified TINYINT(1) NOT NULL DEFAULT 0,
    -- WHY the sender is or is not verified (issue #1964,
    -- Core\Mail\SenderAuthentication): 'verified', 'unreported' (the
    -- server gave no usable SPF/DKIM/DMARC verdict), 'inconclusive'
    -- (results that prove nothing) or 'failed' (an explicit failure). It
    -- only labels the badge: `sender_verified` stays the one flag every
    -- decision reads. NULL for every message stored before the reading
    -- existed — the headers it came from are gone, so the cause is not
    -- deduced from the old flag, and the badge says « non vérifié » alone.
    sender_auth VARCHAR(16) NULL,

    -- When this message last stopped being associated with anything.
    --
    -- The retention floor of A4: a message becomes purgeable again at the
    -- LATER of `sent_at + retention` and this plus 30 days. Without it,
    -- detaching a 2024 message by mistake makes it disappear on the next
    -- purge, with no window to notice and undo.
    last_unlinked_at DATETIME NULL,
    -- When the deferred, content-level pass last ran over this message
    -- (Task\AnalyzeStoredMessagesHandler). NULL means never.
    --
    -- Analysis happens ONCE, on arrival, plus this one pass afterwards.
    -- Nothing re-analyses a stored message on its own, ever: propositions
    -- appearing and disappearing as modules are updated, with nobody able
    -- to say why, is worse than none. A superadmin who enables a module on
    -- a box that has been collecting for months asks for it explicitly.
    stored_analysis_at DATETIME NULL,
    -- How many times the deferred pass has read this message.
    --
    -- The exception to the sentence above, and only that: a pass whose
    -- reading FAILED for a reason that may not hold next time — an OCR
    -- provider that answered with an error, a scan that could not be
    -- rasterised — has not produced a proposition, so re-reading cannot
    -- make one appear and disappear. It read nothing, and marking that
    -- « rien à lire, définitivement » is what turned one bad minute at a
    -- provider into a contract nobody would ever look at again (#172).
    --
    -- Bounded by this counter, which is why it exists rather than a plain
    -- retry flag: a document that is genuinely unreadable must stop
    -- costing calls, and « on réessaie » with nothing counting the tries
    -- is a loop. The manual « Réanalyser » resets it — a superadmin asking
    -- deliberately is a new question, not a continuation of this one.
    stored_analysis_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    -- « Pas maintenant » (issue #1519): a consumer read the message and
    -- declined to act yet — the camps' daily ceiling on stays created from
    -- mail — and asked for it again from this time. Not a failed reading,
    -- so it has a budget of its own (`stored_analysis_deferrals`, bounded
    -- by Task\AnalyzeStoredMessagesHandler::MAX_DEFERRALS); the manual
    -- « Réanalyser » clears both.
    stored_analysis_not_before DATETIME NULL,
    stored_analysis_deferrals TINYINT UNSIGNED NOT NULL DEFAULT 0,
    -- Its attachments are still to be written (issue #1466). Set when the
    -- message row is created and cleared once every attachment is stored
    -- or recorded as omitted. A pass that stops in between (time or
    -- memory limit, a database error) used to leave the message for good
    -- without its files and without a word: the next pass found it by
    -- Message-ID and took it for complete. While the flag is set, the pass
    -- that reads the message again resumes the attachments not yet
    -- recorded. 0 by default, so every row from before the column reads as
    -- complete, which it was as far as anybody can tell.
    attachments_pending TINYINT(1) NOT NULL DEFAULT 0,

    -- When a pass took on writing this message's attachments (issue
    -- #1466): the pass that created the row, or one resuming it. The
    -- scheduled relève and « Relever le courrier maintenant » can read the
    -- same box at once; without a claim, the second would see the flag
    -- above while the first is still writing and write the same files
    -- again. A pass resumes only a claim older than
    -- MailboxSyncService::ATTACHMENT_CLAIM_TTL_SECONDS, which is a pass
    -- that died. NULL once the attachments are all recorded.
    attachments_claimed_at DATETIME NULL,

    -- How many passes have taken that claim over to resume them. Bounded
    -- (MailboxSyncService::MAX_ATTACHMENT_RESUMES): a message whose
    -- attachments kill the process every time would otherwise be resumed
    -- forever and hold its folder behind it; past the bound they are given
    -- up and the message is linked on what it has.
    attachments_resume_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,

    -- A message exists **once per mailbox**, whatever UID it now carries
    -- after a renumbering and however many objects it ends up associated
    -- with. Under a new name because SchemaComparator matches an index by
    -- name only: redefining the old idx_message_dedup in place would have
    -- been a silent no-op on every installed site (§10).
    UNIQUE INDEX idx_message_box_dedup (mailbox_id, message_id_blind_index),
    -- The general mailbox pages by cursor (A13) — never OFFSET, on a
    -- table that grows indefinitely. It listed by sent_at until issue
    -- #1534; it lists by received_at now (the indexes below).
    INDEX idx_message_sent (sent_at),
    INDEX idx_message_box_sent (mailbox_id, sent_at),
    -- The same two on the reception date, which is what the listing,
    -- retention and the quota read since issue #1534. The two above stay
    -- until a release drops them: an index removed here is not removed
    -- from an installed site (§10).
    INDEX idx_message_received (received_at),
    INDEX idx_message_box_received (mailbox_id, received_at),
    -- The intake budget (issue #1534): bytes one sender had stored in one
    -- box over the last day.
    INDEX idx_message_box_sender_received (mailbox_id, from_email_blind_index, received_at),
    INDEX idx_message_thread (mailbox_id, message_id_blind_index),
    CONSTRAINT fk_message_mailbox FOREIGN KEY (mailbox_id) REFERENCES inbound_mailboxes(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- inbound_message_links: which business objects a message is associated
-- with. Zero, one, or several.
--
-- This is the table that makes a message transversal. `rental` linking a
-- message to a booking does not stop `finance` linking the same message to
-- an invoice: two rows, two consumers, one message, and each module reads
-- only its own.
CREATE TABLE IF NOT EXISTS inbound_message_links (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    message_id INT UNSIGNED NOT NULL,
    -- Deliberately opaque on this side: `inbound_mail` has no idea what a
    -- booking reference looks like and must not acquire one.
    consumer_id VARCHAR(50) NOT NULL,
    business_reference VARCHAR(100) NOT NULL,
    -- **0 means the whole message**, and it is never NULL. MySQL considers
    -- two NULLs distinct inside a unique index, so a nullable column here
    -- would make idx_link_unique inoperative and let the same association
    -- be created twice.
    attachment_id INT UNSIGNED NOT NULL DEFAULT 0,
    -- 'reference' | 'thread' | 'sender' | 'period' | 'iban' | 'ai' |
    -- 'attachment' | 'manual'. Shown to the
    -- reader: an association made on a sender address is a weaker claim
    -- than one made on an explicit reference, and saying so is the honest
    -- interface.
    link_origin VARCHAR(20) NOT NULL,
    -- NULL means the association was made automatically. A human one names
    -- its author, because an interface that says "manual association"
    -- without being able to say by whom helps nobody settle a disputed
    -- filing.
    created_by_user_account_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE INDEX idx_link_unique (message_id, consumer_id, business_reference, attachment_id),
    INDEX idx_link_reference (consumer_id, business_reference),
    CONSTRAINT fk_link_message FOREIGN KEY (message_id) REFERENCES inbound_messages(id) ON DELETE CASCADE,
    CONSTRAINT fk_link_author FOREIGN KEY (created_by_user_account_id) REFERENCES user_accounts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- inbound_message_candidates: what a consumer suspects but will not act on.
--
-- A **proposition** — « proposition » at the screen, never « candidat ».
-- The difference from a link is who decides: a link is a certainty the
-- consumer creates unattended, a proposition is a guess it hands to
-- somebody. That is why the label and the explanation are stored at all,
-- and why they are French sentences rather than internal codes.
--
-- Both may quote the message, so both are encrypted like everything else a
-- sender wrote.
--
-- **dismissed_at is final.** A proposition somebody set aside never comes
-- back, not on the next synchronisation and not on a manual re-analysis:
-- setting one aside is a human decision, and contradicting it with a
-- technical job is the surest way to make people stop using the screen.
CREATE TABLE IF NOT EXISTS inbound_message_candidates (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    message_id INT UNSIGNED NOT NULL,
    -- 0 = the whole message, never NULL. Same convention, same reason, as
    -- inbound_message_links.
    attachment_id INT UNSIGNED NOT NULL DEFAULT 0,
    consumer_id VARCHAR(50) NOT NULL,
    business_reference VARCHAR(100) NOT NULL,
    -- The kind of signal ('sender_window', 'amount_and_date', …), stable
    -- and machine-readable so a screen can group by it. Never shown raw.
    evidence_type VARCHAR(50) NOT NULL,
    evidence_label_encrypted BLOB NOT NULL,
    evidence_explanation_encrypted BLOB NOT NULL,
    dismissed_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE INDEX idx_candidate_unique (message_id, consumer_id, business_reference, attachment_id),
    INDEX idx_candidate_reference (consumer_id, business_reference),
    CONSTRAINT fk_candidate_message FOREIGN KEY (message_id) REFERENCES inbound_messages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- inbound_message_dismissals: « ce message ne me concerne pas ».
--
-- One consumer setting one MESSAGE aside, which is a different sentence
-- from inbound_message_candidates.dismissed_at — that one rejects a
-- proposition about an object, this one says the message itself is not
-- this module's business. A camps mailbox collects newsletters, bounces
-- and acknowledgements alongside its booking contracts, and until #174 a
-- chief could only wait ninety days for the retention to take them: the
-- ones that need a decision were buried under the ones that never will.
--
-- **Per consumer, never global.** A message a chief writes off for camps
-- may be a receipt finance is waiting for, and one module's tidying must
-- not decide for another. The unit's general mail screen shows it either
-- way — this hides a row from ONE module's triage list, it does not
-- delete anything.
--
-- **It protects nothing** (A3), exactly as dismissing a proposition does
-- not: no join anywhere reads this table to keep a message alive, so the
-- unassociated-mail retention removes a set-aside message on the same day
-- it would have removed it otherwise. « Écarter » must not quietly mean
-- « conserver ».
--
-- Reversible, and that is why the row is a row rather than a deletion:
-- the screen lists what was set aside and puts it back.
CREATE TABLE IF NOT EXISTS inbound_message_dismissals (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    message_id INT UNSIGNED NOT NULL,
    consumer_id VARCHAR(50) NOT NULL,
    -- Who decided. Null when the row outlived the account: the decision
    -- stands, only the name of who made it is gone.
    dismissed_by_user_account_id INT UNSIGNED NULL,
    dismissed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE INDEX idx_dismissal_unique (message_id, consumer_id),
    INDEX idx_dismissal_consumer (consumer_id),
    CONSTRAINT fk_dismissal_message FOREIGN KEY (message_id) REFERENCES inbound_messages(id) ON DELETE CASCADE,
    CONSTRAINT fk_dismissal_author FOREIGN KEY (dismissed_by_user_account_id)
        REFERENCES user_accounts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- inbound_message_exclusions: « ce message ne concerne pas cet objet ».
--
-- Written when a consumer detaches a message for good (`detach()` with
-- `$excludeFromAnalysis`, #720): the association goes, and no automatic
-- path may write it back — the arrival pass, the deferred content pass and
-- a re-analysis all go through Service\AnalysisResultApplier, which reads
-- this table before writing a link or a proposition. Without it a detached
-- message is an unlinked message, and the next re-analysis files it under
-- the very booking a manager just took it off.
--
-- **Per (message, consumer, object), never wider.** Unlike
-- inbound_message_dismissals, which says the message is not the module's
-- business at all, this says it is not THIS object's: the same message may
-- still be filed under another booking, by the rules or by a person.
--
-- Only automatic paths read it. A person attaching the message by hand
-- (the unit's general mail screen) decides past it, as a person may.
CREATE TABLE IF NOT EXISTS inbound_message_exclusions (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    message_id INT UNSIGNED NOT NULL,
    consumer_id VARCHAR(50) NOT NULL,
    business_reference VARCHAR(100) NOT NULL,
    -- Who decided. Null when the row outlived the account, or when no
    -- account was at hand.
    excluded_by_user_account_id INT UNSIGNED NULL,
    excluded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE INDEX idx_exclusion_unique (message_id, consumer_id, business_reference),
    CONSTRAINT fk_exclusion_message FOREIGN KEY (message_id) REFERENCES inbound_messages(id) ON DELETE CASCADE,
    CONSTRAINT fk_exclusion_author FOREIGN KEY (excluded_by_user_account_id)
        REFERENCES user_accounts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- inbound_message_attachments: metadata only.
--
-- The bytes live in the core file store behind FileAccessGuard, under a
-- generated name, outside public/ (§7.9). content_hash is what makes the
-- same signature logo arriving on ten messages one stored file rather than
-- ten.
CREATE TABLE IF NOT EXISTS inbound_message_attachments (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    message_id INT UNSIGNED NOT NULL,
    -- NULL when the file was NOT kept — see omission_reason. The row still
    -- exists so a screen can say « le message est bien arrivé, ce fichier
    -- n'a pas été conservé, il reste dans la boîte d'origine » rather than
    -- silently showing one attachment fewer than the sender sent.
    file_id INT UNSIGNED NULL,
    -- What the sender called it — a label, never the stored name.
    filename_encrypted BLOB NOT NULL,
    mime_type VARCHAR(100) NOT NULL,
    size_bytes INT UNSIGNED NOT NULL DEFAULT 0,
    -- The SHA-256 of the **original** bytes, never of the stored derivative.
    -- Hashing what was written would make deduplication depend on the GD
    -- version that resized it: the same photo arriving twice would hash
    -- differently after a library upgrade and be stored twice.
    content_hash CHAR(64) NOT NULL,
    -- 'too_large' | 'mime_rejected' | 'quota_exceeded' | 'storage_error'
    -- | 'reclassified'. NULL means the file was kept, and then file_id is
    -- set. The last value is the odd one — the file WAS kept and then a
    -- consumer took it over as a document of its own, so the message stops
    -- naming it and the retention purge cannot delete a booking's signed
    -- contract along with the email it arrived in.
    omission_reason VARCHAR(20) NULL,
    -- When this row's bytes were charged to the intake budget (issue
    -- #1534): the moment of the synchronisation that wrote the file, for a
    -- new arrival only. NULL for everything the budget does not count — a
    -- copy deduplicated onto a file already held, mail the box sent, a
    -- first read's history, an omitted file. Counted by its own clock
    -- rather than the message's reception date, so a pass running a day
    -- behind still charges what it writes today.
    intake_charged_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_attachment_message (message_id),
    INDEX idx_attachment_hash (content_hash),
    -- Who else holds a file (issue #1534): the emergency purge takes only
    -- what frees bytes, and the intake budget charges a file to the
    -- message that first wrote it.
    INDEX idx_attachment_file (file_id),
    INDEX idx_attachment_intake (intake_charged_at),
    CONSTRAINT fk_attachment_message FOREIGN KEY (message_id) REFERENCES inbound_messages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The Message-IDs the site itself sent, per business object, so a reply
-- to one of them threads onto the object with certainty (§7.6, level 2).
--
-- A consumer that writes to a renter mints a Message-ID and records it
-- here; when the renter answers with « Re: votre réservation » and no
-- reference in the subject, In-Reply-To names this id and the message
-- lands on the booking. Until this table existed the thread rule could
-- only recognise a reply to a reply, because only INBOUND ids were known.
--
-- The id is stored as its blind index only: a hash cannot be turned
-- back into the id, and the lookup is an equality anyway. Never the
-- recipient, never the subject.
CREATE TABLE IF NOT EXISTS inbound_outbound_message_ids (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    consumer_id VARCHAR(50) NOT NULL,
    business_reference VARCHAR(100) NOT NULL,
    message_id_blind_index VARCHAR(64) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE INDEX idx_outbound_consumer_message (consumer_id, message_id_blind_index),
    INDEX idx_outbound_reference (consumer_id, business_reference)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
