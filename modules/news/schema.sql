-- news_articles: the article itself. Rich-text body is NOT stored here —
-- it lives in the core editable_contents table under key
-- "news_body_{id}" (same pattern as the banner module's
-- banner_content_{id} — see ARCHITECTURE.md §8.13), reusing
-- Core\View\EditableContentService/HtmlSanitizer instead of a second
-- rich-text storage mechanism. has_form is denormalized (kept in sync by
-- Service\ArticleService whenever a news_forms row is created/deleted)
-- purely so the news list can badge "Formulaire" without a join per row.
-- short_url_code is generated once, lazily, on an article's first save
-- (Core\Url\ShortUrlService) and cached here so the poster/QR/edit-link
-- flows never need a reverse lookup into short_urls.
CREATE TABLE IF NOT EXISTS news_articles (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(255) NOT NULL,
    -- One-sentence summary — mandatory at the Service\ArticleService
    -- layer (module addendum), not NOT NULL here: existing rows created
    -- before this column existed must remain migratable without a
    -- backfill. Used as the single-line list excerpt, the poster body,
    -- and the og:description/social-share summary — replaces the old
    -- stripped-body excerpt so those surfaces never show raw formatting.
    summary VARCHAR(300) NULL,
    -- Featured image — mandatory at the service layer alongside summary.
    -- Not encrypted (SECURITY.md: public content files aren't personal
    -- data) — a plain Core\File\UploadHandler upload whose role_min
    -- follows the article's own visibility, EXCEPT for a visibility that
    -- accepts a link preview (public, direct_link, identified), where it
    -- is `public` so the crawler fetching og:image gets the picture
    -- rather than a 403. Service\ArticleService::coverImageRoleMin() is
    -- the mapping, and the service re-applies it on every create and
    -- update, since changing an article's visibility changes the floor
    -- its existing cover must carry.
    --
    -- So the cover of a « Membres connectés » article is readable by
    -- anyone holding its /files/{id} URL, deliberately (issue #211):
    -- that image, the title and the summary ARE the preview, and an
    -- article nobody can post to a group of animateurs with a picture
    -- was the complaint. The body does not follow: a caller who may not
    -- read the article is served the preview alone
    -- (Controller\NewsController::renderSocialPreview()).
    image_file_id INT UNSIGNED NULL,
    -- 'identified' is a rung of the role ladder (Core\Security\Role):
    -- animés, their parents and the staff, once signed in. 'direct_link'
    -- is NOT — it means "unlisted", and grants anyone holding the URL.
    visibility ENUM('public', 'identified', 'chief', 'admin', 'direct_link') NOT NULL DEFAULT 'public',
    has_form BOOLEAN NOT NULL DEFAULT FALSE,
    -- direct_link AND identified visibility both force is_indexed =
    -- false (Service\ArticleService, enforced server-side, not just
    -- hidden in the UI). Indexing is not the preview question above and
    -- did not move with it: a preview renders a link somebody chose to
    -- post, while an indexed page is offered to every search, forever,
    -- and sends anonymous visitors to a 403.
    is_indexed BOOLEAN NOT NULL DEFAULT FALSE,
    -- Whether the article is out (issue #845). Two stored states only;
    -- « programmée » is read, never stored: `published` with a
    -- published_at still in the future. Service\ArticleService::isLive()
    -- is the one place that answers « is it online? » in PHP, and
    -- Repository\ArticleRepository::liveCondition() the one place that
    -- answers it in SQL.
    --
    -- The defaults stand in for a backfill: an article that existed
    -- before this column is `published`, dated the day the schema is
    -- applied. The editor never relies on them — it writes `draft` and a
    -- NULL date itself.
    status ENUM('draft', 'published') NOT NULL DEFAULT 'published',
    -- Set once, at the FIRST publication — the click, or the scheduled
    -- time — and never moved after, not even by a return to draft and a
    -- republication. Only an article scheduled and not yet online may
    -- have it changed. NULL for a draft that was never published. It is
    -- the date the site shows and sorts on.
    published_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    -- Whether the author is still owed « Votre actualité est en ligne »
    -- (issue #845, part 2): raised by a scheduling, lowered by whoever
    -- claims it first — Task\PublishScheduledArticlesHandler at the time,
    -- or a manual « Publier maintenant » / return to draft, which owe
    -- nothing. Claiming it is what makes a replayed or doubled run
    -- notify once.
    publication_notice_pending BOOLEAN NOT NULL DEFAULT FALSE,
    seo_keywords TEXT NULL,
    seo_stop_date DATE NULL,
    short_url_code VARCHAR(10) NULL,
    -- The author's account. Always set when an article is written; NULL
    -- for one reason only: the author's account was erased under the RGPD
    -- (chantier #1672, IT-03, Privacy\NewsPersonalDataProvider), and the
    -- unit's article outlives it with no author shown. There is no
    -- foreign-key cascade on purpose — the provider lets go of the account
    -- before the core deletes it, and a delete that skipped it fails
    -- loudly rather than taking the unit's articles with it.
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    -- No "ON UPDATE CURRENT_TIMESTAMP" — the migration system's
    -- ColumnDefinition doesn't model that clause (see modules/calendar/
    -- schema.sql's calendar_events for the same note); updated_at is set
    -- explicitly by Repository\ArticleRepository::update() instead.
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    -- The « Importé » lock (chantier « Migration de données », D11): set
    -- once, when the data migration module wrote this article from an
    -- archive of the unit's previous site (Api\NewsImportWriterInterface),
    -- and never cleared. An article carrying it is history, read-only for
    -- everybody: Service\ArticleService, Service\FormService and
    -- Service\ResponseService refuse every change to it, to its form and to
    -- its responses, whoever asks and by whichever route. The lock lives
    -- HERE, in this module's own table, so it holds with data_migration
    -- disabled or uninstalled. import_source says where the article came
    -- from (`<format>:<installation id of the old site>`), never a person.
    imported_at DATETIME NULL,
    import_source VARCHAR(255) NULL,
    INDEX idx_news_visibility (visibility),
    INDEX idx_news_status_published (status, published_at),
    CONSTRAINT fk_news_article_created_by FOREIGN KEY (created_by) REFERENCES user_accounts(id),
    CONSTRAINT fk_news_article_image FOREIGN KEY (image_file_id) REFERENCES files(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- news_forms: one-to-one with an article — lives and dies with it
-- (ON DELETE CASCADE). finance_account_id is a plain, unconstrained
-- reference (no FK) to modules/finance's finance_accounts table: the
-- finance module is an OPTIONAL dependency (ARCHITECTURE.md §7.5) and
-- may be disabled/not installed, so a hard FK to a table that might not
-- exist would break schema migration. Resolved only through
-- Modules\Finance\Api\FinanceAccountInterface when available.
CREATE TABLE IF NOT EXISTS news_forms (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    news_article_id INT UNSIGNED NOT NULL UNIQUE,
    access ENUM('public', 'identified') NOT NULL DEFAULT 'identified',
    -- Forced to 'unlimited' whenever access = 'public' (Service\
    -- FormService), since an anonymous submission can't be tied to an
    -- account/member to enforce a per-person limit against.
    response_limit ENUM('unlimited', 'one_per_account', 'one_per_member') NOT NULL DEFAULT 'unlimited',
    opens_at DATE NULL,
    closes_at DATE NULL,
    is_force_closed BOOLEAN NOT NULL DEFAULT FALSE,
    response_role_min ENUM('intendant', 'chief', 'admin') NOT NULL DEFAULT 'chief',
    -- Where the daily summary of new responses goes, and whether it goes
    -- at all: an address means « send it there », NULL or empty means « do
    -- not send » (issue #738). It replaced a `daily_digest_enabled`
    -- boolean, which recorded that somebody wanted the digest and never
    -- where to send it — the article's author got it, and could not be
    -- changed without changing the author.
    --
    -- Not a foreign key to a member or an account, deliberately: the
    -- address that should receive the registrations of an event is often
    -- a function rather than a person (`locations@…`, the camp's own
    -- mailbox), and it must not move when the article changes hands.
    digest_email VARCHAR(255) NULL,
    -- The form delivers a ticket: every response gets a reference, the
    -- confirmation e-mail carries it, and the door screen accepts it.
    -- Deliberately INDEPENDENT of price — an event can be ticketed and
    -- free (an open day, a celebration, an activity where the unit only
    -- wants to count who came), in which case no price_per_unit is
    -- declared, no receivable is created, and every payment surface
    -- disappears rather than showing a « payé/impayé » about a
    -- receivable that does not exist.
    issues_ticket BOOLEAN NOT NULL DEFAULT FALSE,
    -- The EVENT's own date and place, both optional, and neither of them
    -- closes_at: that one closes the REGISTRATIONS. A dinner on 14 March
    -- closes its bookings on the 10th, so filtering the door screen by
    -- closes_at would hide the event on precisely the evening it is
    -- being controlled. news_articles carries no event date at all — it
    -- lives in the article's prose, where no code can reach it.
    -- Filled in, they appear on the ticket, in the e-mail and at the
    -- door, and the confirmation carries an ICS file. Left empty, the
    -- ticket names the article and nothing more, and there is no ICS.
    event_date DATE NULL,
    event_location VARCHAR(255) NULL,
    -- Bookkeeping for Task\SendResponseDigestHandler: only responses
    -- submitted after this timestamp are "new" for the next digest.
    last_digest_sent_at DATETIME NULL,
    finance_account_id INT UNSIGNED NULL,
    -- The Finance category this form's payments are booked under (issue
    -- #838): every receivable names one. Unconstrained for the same
    -- reason as finance_account_id — finance can be switched off.
    finance_category_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_news_form_article FOREIGN KEY (news_article_id) REFERENCES news_articles(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- news_form_fields: one row per question, ordered by sort_order
-- (drag-and-drop reordering, partials/list_editor.html.twig — see
-- ARCHITECTURE.md §8.13). options_manual is newline-separated plain
-- text (not personal data — these are the form BUILDER's own choices,
-- e.g. "Lundi\nMardi\nMercredi", never a respondent's answer).
CREATE TABLE IF NOT EXISTS news_form_fields (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    form_id INT UNSIGNED NOT NULL,
    sort_order INT NOT NULL DEFAULT 0,
    field_type ENUM('short_text', 'long_text', 'number', 'date', 'phone', 'email', 'dropdown', 'radio', 'checkbox', 'switch', 'confirmation', 'text') NOT NULL,
    label VARCHAR(255) NULL,
    is_required BOOLEAN NOT NULL DEFAULT FALSE,
    options_source ENUM('manual', 'members') NULL,
    options_manual TEXT NULL,
    capacity_max INT UNSIGNED NULL,
    -- The running total of what capacity_max caps, kept BY THE WRITES.
    -- It used to be recomputed on every read — Repository\FormResponseRepository
    -- ::sumFieldValues() reads the whole column of answers for this field
    -- and DECRYPTS each one — on a path as ordinary as displaying the
    -- form, so a form open to the public paid one decryption per response
    -- already received, per visitor. The submissions already computed
    -- that sum under a row lock; they now keep it.
    capacity_used DECIMAL(12,2) NOT NULL DEFAULT 0,
    -- The highest capacity_max this field has ever had (#1546 review):
    -- an answer above 999 was only ever taken under a cap at least as
    -- high, so it stays valid once the cap is lowered below it. NULL on
    -- a field never capped, and on the rows written before the column.
    capacity_peak INT UNSIGNED NULL,
    price_per_unit DECIMAL(10, 2) NULL,
    -- Also holds the 'text' field type's content (module usability
    -- review: a static, multi-line rich-formatted block usable anywhere
    -- in the field order, e.g. section headers/instructions — distinct
    -- from 'confirmation', which is always plain text shown right before
    -- the submit button). Sanitized via Core\Security\HtmlSanitizer at
    -- save time for 'text' (rendered with |raw); 'confirmation' stays
    -- plain text, auto-escaped by Twig as before.
    confirmation_text TEXT NULL,
    CONSTRAINT fk_news_field_form FOREIGN KEY (form_id) REFERENCES news_forms(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- news_form_responses: one row per submission. contact_email is always
-- collected (mandatory, structural — not a configurable field, see
-- module spec) and always encrypted (SECURITY.md §5); the blind index
-- allows the "one_per_account"/"one_per_member" limit check plus a
-- chief's own lookup, without ever decrypting on a WHERE clause.
-- structured_communication/receivable_id are NOT personal data (a
-- payment reference and an integer) so stay unencrypted; receivable_id
-- has no FK for the same optional-dependency reason as news_forms.
-- finance_account_id above.
CREATE TABLE IF NOT EXISTS news_form_responses (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    form_id INT UNSIGNED NOT NULL,
    user_account_id INT UNSIGNED NULL,
    member_year_id INT UNSIGNED NULL,
    contact_email BLOB NOT NULL,
    contact_email_blind_index VARCHAR(64) NOT NULL,
    structured_communication VARCHAR(24) NULL,
    receivable_id INT UNSIGNED NULL,
    -- THE TICKET IS THE RESPONSE. There is no ticket table and no second
    -- numbering to keep in step — a response gains a reference and a
    -- used-at stamp, exactly as the previous site added two columns to
    -- FORM_DATA rather than a dedicated table.
    --
    -- The reference is stored CANONICAL: ten characters, uppercase
    -- letters and digits, no dash. The dashes of « X7K2-9QMF-A3 » are
    -- put back for display and for the QR (Service\TicketService), and
    -- stripped again on the way in, so a reference typed by hand at the
    -- door matches whether or not somebody typed the groups.
    -- Not personal data (a random token naming nobody) and not a
    -- credential either: no public route reads it, the door screen is
    -- behind a session. So it is neither encrypted nor blind-indexed —
    -- it has to be looked up by exact match, thousands of times an
    -- evening, on a phone.
    --
    -- UNIQUE across the whole table rather than per form, on purpose: a
    -- scan carries a bare reference and nothing else, so it must resolve
    -- to one response site-wide — which is also what lets the door
    -- screen answer « ce billet est pour le Marché de Noël » instead of
    -- « introuvable ». NULL is the ordinary state of a response to a
    -- form that issues no ticket, and MySQL allows any number of NULLs
    -- in a unique index.
    ticket_reference VARCHAR(16) NULL,
    -- The state is GLOBAL — used or not — even when the response holds
    -- four seats. The quantity is shown to the staff so they let the
    -- right number of people in; the system counts nothing. Unmarking is
    -- possible (a scan by mistake, a validation made too early), which
    -- is why this is a nullable timestamp rather than a one-way flag.
    ticket_used_at DATETIME NULL,
    -- Set once, by the reprise of issue #1525, on a response stored before
    -- the server refused a negative or fractional quantity: it is what the
    -- Staff d'U's attention point counts (Service\NewsAttentionProvider),
    -- without decrypting a single answer. Cleared by the next save of the
    -- response, which the current validation guarantees is clean. A date
    -- rather than a flag only so a reader can tell when it was found.
    invalid_quantity_flagged_at DATETIME NULL,
    -- The single-use token of the dialog a superadmin added this response
    -- from (issue #2201), NULL for a response sent through the form. It is
    -- both what marks it « Ajoutée à la main » and, being unique, what
    -- makes a double click or a retry find the response already recorded.
    -- Whoever added it is in the journal.
    manual_token CHAR(32) NULL,
    -- The amount (in cents) the last confirmation e-mail announced, and
    -- when it left (issue #1914): an edit that moves the amount due sends
    -- a new one, and without these an account could make the site mail an
    -- address of its choosing for as long as it kept alternating a
    -- quantity. NULL before the first one, and for responses stored before.
    confirmation_amount_cents INT NULL,
    confirmation_sent_at DATETIME NULL,
    submitted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    -- No "ON UPDATE CURRENT_TIMESTAMP" — see news_articles.updated_at's
    -- doc comment; set explicitly by Repository\FormResponseRepository.
    updated_at DATETIME NULL,
    INDEX idx_news_response_form (form_id),
    INDEX idx_news_response_blind (form_id, contact_email_blind_index),
    UNIQUE INDEX idx_news_response_ticket (ticket_reference),
    UNIQUE INDEX idx_news_response_manual_token (manual_token),
    -- The sister lookup of the one above, and it had no index at all:
    -- Repository\FormResponseRepository::findByStructuredCommunication()
    -- filters on this column when a scan turns out to be an EPC transfer
    -- QR rather than a ticket reference (Service\ScanService::
    -- findByScannedPayload()). This table is GLOBAL — every response of
    -- every form and every year accumulates in it — so the scan cost the
    -- whole table, growing with the unit's whole ticketing history.
    INDEX idx_news_response_structured (structured_communication),
    CONSTRAINT fk_news_response_form FOREIGN KEY (form_id) REFERENCES news_forms(id) ON DELETE CASCADE,
    CONSTRAINT fk_news_response_account FOREIGN KEY (user_account_id) REFERENCES user_accounts(id) ON DELETE SET NULL,
    CONSTRAINT fk_news_response_member_year FOREIGN KEY (member_year_id) REFERENCES member_years(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- news_form_response_values: every answer, uniformly encrypted (module
-- spec: "no per-field judgment") — including numbers/dates/booleans,
-- stored as their string representation before encryption. One row per
-- (response, field); a checkbox field's multiple selections are joined
-- into a single encrypted value (comma-separated) rather than one row
-- per option, since they always belong to the same response+field pair.
CREATE TABLE IF NOT EXISTS news_form_response_values (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    response_id INT UNSIGNED NOT NULL,
    field_id INT UNSIGNED NOT NULL,
    value BLOB NULL,
    CONSTRAINT fk_news_value_response FOREIGN KEY (response_id) REFERENCES news_form_responses(id) ON DELETE CASCADE,
    CONSTRAINT fk_news_value_field FOREIGN KEY (field_id) REFERENCES news_form_fields(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
