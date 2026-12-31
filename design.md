# Design

This document covers UI/UX decisions, data model, and technical design choices.

## 1. UI/UX principles

### 1.1 Mobile-first
Primary device is mobile. Base CSS for mobile, `min-width` breakpoints for larger. Bootstrap 5 compiled files. 44px touch targets. HTML5 input types.

### 1.2 Navigation

**Mobile**: hamburger left, unit name right. Offcanvas from left: user card (initials, display name, role, member count), accordion sub-menus (one open), login/logout at bottom.

**Desktop**: horizontal bar (unit name left, menus center, user right). No permanent sub-menu row: a menu opens a **mega-menu panel** floating under the bar — titled columns of text rows, one column per declared group (`MenuBuilder::MENU_GROUPS`), at most four. Opens on click, never on hover; closes on a second click, on Escape (focus returns to the tab), or on a press outside the bar. The tab of the menu the current page belongs to keeps its underline whatever is open. An ungrouped menu ("Notre unité") draws one untitled column.

The row this replaced wrapped to three lines at Configuration's nineteen entries, changed height with the active menu, and gave "Maintenance" and "Galerie" exactly the same weight.

**Espace membres panel**: three columns — « Mes membres » (dynamic member entries — avatar, totem/prénom, section — and Notifications), « Activités » (Photos, Covoiturage) and « L'unité » (Les animateurs, Discussions, Gérer mes locations). A column with nothing the reader may see draws no title.

**Breadcrumb**: visible at every width, desktop included — with the sub-menu row gone, it is the only thing on screen naming the current page's ancestry (§7.3).

### 1.3 Configuration mode
Banner when active. Text: click → rich text editor. Images: click → upload page (drag-drop, file picker, camera).

### 1.4 Selection components

Two components, for two genuinely different needs. They share no markup and
no JS, and the choice between them is not a preference:

- **Select bar** (`partials/select_bar.html.twig`) — picking a piece of
  **data**: a section, a calendar, an account, a rentable asset, badges. The
  list is open-ended, comes from the database, and its labels are long. One
  full-width row (field name, current value, chevron) opening a disclosure
  panel anchored under the bar. The panel is a native `<details>`, never an
  offcanvas: that is what keeps every item operable with JS off, which the
  offline pages depend on. `mode: 'multi'` adds toggling and a
  `select-bar:change` event; the component never persists anything.
- **Nav rail** (`partials/nav_rail.html.twig`) — moving between the fixed
  sub-pages or views of **one page**: finance pages, rental management pages,
  groups tabs, a status filter declared in code. The set is small, fixed and
  short-labelled. One horizontally-scrollable row of Bootstrap
  `nav-underline` tabs, never wrapped and never folded, selected tab
  auto-centred.

**The rule when a new call site appears**: *fixed set, declared in code,
short labels → nav rail. Open-ended set, coming from the database → select
bar.* A call site that seems to need a use-case-specific parameter on either
component is using the wrong one.

Neither hides anything: no `+N` overflow, no client-side fold, no
post-render DOM measurement. Both render every item server-side.

**SectionPicker** (`partials/section_picker.html.twig`) is a thin mapping
layer over the select bar: sections with branch subtitle, unconfigured
sections show a badge, pre-selects the highest-role member's section.

### 1.5 Login page
Three-tab segmented control: "Lien magique" (default), "Mot de passe", "Clé numérique".
- Magic link: email → send → waiting spinner → success.
- Password: email + password.
- Passkey: fingerprint icon + button (no email field).

### 1.6 Account page ("Mon compte")
Six sub-pages under the one title « Mon compte », on the shared `partials/page_picker.html.twig` rail (`account/_header.html.twig`, issue #2261, ARCHITECTURE.md §8.138): « Profil » (`/account`: photo, name/surname), « Sécurité » (`/account/security`: password section — status + set/change —, passkey section — list + add —, « Déconnecter partout »), « Notifications » (`/account/notifications`: a « Ce que vous recevez » card leading to `/notifications/preferences` with `bi-sliders`, then the push switch and the devices), « Signature » (only for an account that keeps one), « Carnet d'adresses » (`/account/devices`, `admin` and `superadmin` only) and « Préférences » (`/account/preferences`: tips, cookie preferences link). « Signature » leads to `/account/signature` (preview and delete on the page; drawing or importing in the shared signature dialog a button opens, `partials/signature_dialog.html.twig` with its own « Enregistrer la signature » label, opened by itself only on arrival from a document to sign — #1356) — never the image itself, since `/account` is cached for offline reading (ARCHITECTURE.md §8.125).

### 1.7 Cookie consent banner
Fixed at the bottom of the screen while no consent has been given — except on the /cookies page itself, where the server never includes it (it would cover the very preferences it links to). Actions, in this exact order: "Tout refuser" then "Tout accepter", two identical primary (`btn-primary`) buttons — refusing is exactly as prominent as accepting — then "Personnaliser", a discreet link (`btn-link`) to /cookies. Does not block content: the page body is padded by the banner's height so everything below stays reachable. Disappears after choice.

### 1.8 Cookie preferences page
Each category as a card: name, description, toggle (except strictly necessary: always on, explained). List of individual cookies per category with name, purpose, duration. Accessible from banner, RGPD page, Mon compte.

### 1.9 Settings page
Grouped by module. Rows: label, description, value, chevron (editable) or lock (read-only). Click → edit dialog.

### 1.10 Module registry
Cards: icon, name, badge, version, description, toggle.

### 1.11 Staffs page
SectionPicker → section header (name/code, branch badge, count) → section staff group photo (editable in configuration mode, one per scout year with fallback to the most recent earlier year) → staff cards. Section name/email are edited from Configuration > Correspondances Desk, not from this page.

## 2. Data model (conceptual)

### 2.1 Core entities

**members**: persistent identity. Key: `desk_id`.

**scout_years**: `label`, `start_date`, `end_date`.

**member_years**: annual snapshot linked to member + scout year. Personal data encrypted.

**member_addresses**: per member_year. Address fields encrypted.

**member_functions**: per member_year. Links to functions, sections, age_branches. `main_function` flag.

**functions**: `desk_code` → `label`, `role`. Defaults to lowest role.

**age_branches**: `desk_code` → `label`, `sort_order`.

**sections**: `desk_code` → `name` (nullable), `email` (nullable), `age_branch_id`.

**fee_categories**: `desk_code` → `label`.

### 2.2 Authentication entities

**user_accounts**: `email`, `first_name`, `last_name`, `password_hash` (nullable).

**magic_links**: `email`, `token_hash`, `expires_at`, `used`.

**webauthn_credentials**: `user_account_id`, `credential_id`, `public_key`, `sign_count`, `device_label`.

### 2.3 Content entities

**editable_contents**: `key`, `type`, `value`, `module_id`, `modified_at`, `modified_by`.

**files**: `relative_path`, `original_name`, `mime_type`, `role_min`, `custom_resolver`, `encrypted`.

### 2.4 Configuration entities

**settings**: `module_id`, `key`, `value`, `type`, `label`, `description` (NOT NULL), `validation_regex`, `editable`, `sort_order`.

**module_registry**: `module_id`, `enabled`, `installed_version`.

### 2.5 Operational entities

**event_log**: `timestamp`, `member_id`, `category`, `type`, `level`, `description`, `context` (JSON).

**scheduled_actions**: `module_id`, `task_key`, `reference`, `payload` (JSON), `run_at`, `status`, `attempts`, `last_error`.

**import_journal**: `scout_year_id`, `user_account_id`, `line_count`, `new_functions_count`, `imported_at`.

**firewall_sources**: `source_hash` (blind index of the address), `score`, `score_since`, `not_found_count`, `csrf_count`, `burst_since`, `tier`, `tier_until`, `offence_count`, `last_offence_at`, `last_hit_at`, `reason`, `reason_detail`, `is_listed`, `reputation_service`, `reputation_score`, `reputation_at`, `confirmed_by`, `journaled_at`, `expires_at`. With **firewall_used_puzzles**, **firewall_credentials** (`service`, `secret_encrypted`) and **firewall_daily_counts**: the application firewall (ARCHITECTURE.md §8.133).

### 2.5.1 Usage-statistics entities

Present on every installation, as `settings` keys rather than tables (ARCHITECTURE.md §8.47): `statistics_enabled`, `statistics_destination`, `statistics_installation_id`, `support_email`, `installed_at`, plus the three send-state keys `statistics_last_success_at`, `statistics_last_failure_at`, `statistics_last_failure_reason`. The authentication secret is **not** among them — it lives only in `secrets.enc`.

Present only on the installation acting as receiver (`modules/support_dashboard`, §8.49):

**support_installations**: `installation_id` (unique), `instance_url`, `secret_hash`, `payload` (JSON, the exact document received), `statistics_schema_version`, `first_seen_at`, `last_received_at`, plus denormalised copies of the payload fields the dashboard filters and sorts on (`scoutmagic_version`, `is_dev_build`, `active_members`, `active_sections`, `installation_method`, `auto_update_enabled`, `auto_update_level`, `scout_year_label`, `installed_at`, `last_upgraded_at`). **Every denormalised column is nullable, and NULL always means "not reported" — never 0 and never false.** One row per installation; each accepted report overwrites the previous one.

**support_report_rate_limits**: `ip_hash`, `created_at`. Same shape and same rule as `human_check_rate_limits` — the raw address is never stored, only its blind index.

**support_monthly_contributions**: `month`, `installation_id`, unique on the pair. A **working** table only: its rows for a month are deleted when that month is finalised.

**support_monthly_aggregates**: `month` (unique), `installation_count`, `finalized_at`. Immutable once written, kept indefinitely, and holding **no individual identifier** — no installation id, no URL (§8.51).

### 2.6 Encryption strategy

| Category | Storage | Search |
|---|---|---|
| Personal identity | AES-256-GCM → BLOB | Decrypt after SELECT |
| Email (needs match) | BLOB + HMAC blind index | WHERE on blind index |
| Section email (organizational) | Clear VARCHAR | Normal WHERE |
| IDs, FKs, flags, timestamps | Clear | Normal WHERE |
| Secrets (DB, SMTP, statistics) | `secrets.enc` file | N/A |
| Reporting installation URL / id | Clear VARCHAR | Normal WHERE |
| Reporting installation's secret | `password_hash()` only | `password_verify()` |

## 3. Deployment

### 3.1 First install: bootstrap.php
FTP is used only once, to upload the standalone `bootstrap/bootstrap.php` to an empty web folder. It downloads the latest GitHub release, installs into whichever of two layouts fits the host (Layout A: writable parent directory, public/'s contents merge into the document root; Layout B: single tree in the document root, protected by one root `.htaccess`), runs a full acceptance gate (server-side checks + browser-fetched probes proving `storage/`, `core/`, `vendor/`, etc. aren't web-reachable), writes `token.php` only once every check passes, then deletes itself and redirects to the token-gated setup wizard. See ARCHITECTURE.md §9 for the full mechanism.

Every subsequent update goes through §8.17/§8.18 (GitHub release polling + webhook), never FTP again.

### 3.2 Database migration
Backup → introspect → compare to `schema.sql` files → generate DDL → execute.

### 3.3 Release
`release.sh`: default patch increment. `--minor`/`--major` flags. Tag, changelog, GitHub Release with zip.

## 4. Email design

### 4.1 Deliverability
DKIM (RSA 2048), SPF aligned, DMARC, Return-Path, multipart, subject prefix, List-Unsubscribe where applicable.

### 4.2 DNS verification
Per record: type, host, expected value (computed), live status via `dns_get_record()`, copyable value. Adapts to SMTP/local mode.

### 4.3 What a message looks like
One frame for every automatic e-mail, `email/base.html.twig`, and it is code: a light card on a grey ground, the unit's name as the closing signature (« Bien à vous », then the name) and one footer line. **No template signs itself** — the frame does, so a message a unit reworded is signed exactly like one it did not.

Inside that frame, every e-mail says its things in the same order: a title (`<h2>`), a greeting, what happened in one or two sentences, at most one call to action as a centred blue button, then one small grey note saying why the message arrived. French, vouvoyé, no exclamation marks. The `.text.twig` twin says the same in the same order and ends with `{% include 'email/signature.text.twig' %}`.

Everything dynamic in a template comes from a variable its declaration declares (`docs/module-development.md` § E-mails): the shipped template, rendered with those variables standing for themselves, IS the default wording Configuration > E-mails offers an administrator, so anything else is a hole in the text they are handed.

### 4.4 Courrier sortant: the screen

One page, `/config/courrier-sortant`, on the sub-page rail every module
page already uses (`partials/page_picker.html.twig`, §7.6). Five sub-pages
today — **Tableau de bord**, **Authentification**, **Fournisseurs**,
**Acheminement** and **Sonde** — and the rail grows as the iterations
that own the others land: an onglet pointing at a page that does not
exist yet is a 404 one click away.

**Tableau de bord took the section's own URL** and Fournisseurs moved
under it, which is why the menu entry did not have to change: the first
page of the section is now the one that answers « est-ce que les e-mails
partent ? ».

**Fournisseurs** is one card per relay: its name, its host, how much of
its daily quota today has spent, and the lanes it is currently active in.
Everything a volunteer does not need in order to answer « ça marche ? »
— the cadence, the quota — sits behind a dépliant « Avancé » on the
relay's own form, never on the card. The local send has a card like any
other and says what it is: no relay, no quota, deliberately slow.

**Acheminement** shows three ordered lists, one per lane, each with its
own sentence saying what travels on it. The order IS the meaning, and
the rank of an enabled entry is printed in front of its name, because
« premier » and « désactivé » are the two facts a reader came for. The
two refusals the page can make — emptying a lane, deleting the local
send — are explained in a sentence naming the lane, never a disabled
control with no reason attached. Since #1831 the three lists are the
last row of one table and are edited in a dialog (see « What #1831
adds » below); until then they were three `partials/list_editor.html.twig`
editors on the page itself.

**What IT-02 adds to those two pages, and where.** The reserve appears
twice, deliberately and differently. On **Acheminement**, with the
Authentification lane (since #1831: under the table, and under that lane
in the default-order dialog) — the lane whose failure is the one nobody
recovers from, though the capacity it holds back serves every non-mailing
lane — it appears with its provenance — « 74 messages,
votre pointe hors publipostage des 30 derniers jours (54), plus une marge
de 20 » — because that is the lane it exists FOR and the question it
answers (« will people still be able to log in during the newsletter »)
is asked there. On **Fournisseurs** it is one small line on the card,
answering the narrower question the quota figures just above it raise:
why a mailing stopped at 930 out of 1000. A number without its provenance
is unfalsifiable, so the short form links to the long one rather than
restating it.

The breaker shows on the card only when it has something to say: an
alert while a provider is held out, naming the hour it will be tried
again, and otherwise a quiet line counting how often it has been held out
before — a provider closed right now that has been held out eleven times
in its life is the thing no screenshot between two outages shows. The
count is a lifetime total and never resets: that is what makes each
lockout longer than the last, and it is the honest reading of « how often
has this relay come back broken ». A card that
said « actif, configuré » while nothing goes through it is a card that
makes somebody start changing a correct configuration.

The **deferral queue** gets its own card under the providers: a depth per
lane, the authentication lane included with a permanent zero and the
sentence saying why it can never be anything else. The Relance form lives
in that card rather than in a modal, because what it needs — the age
distribution and the two choices — is three lines, and a dialog that has
to be opened to find out whether it is worth opening is a dialog nobody
opens. **Its window defaults to the shortest**, which is the whole safety
of the feature.

**What IT-03 adds, and where.**

**Tableau de bord** is three lines and a sentence. The three —
authentification du domaine, un fournisseur d'envoi, retours relevés —
are the whole of what has to work; the sentence says the rest is
optional. That separation is the screen, and it is the reason the
advanced options sit **underneath with their state rather than behind a
toggle**: hiding them makes them unfindable, and giving them the same
weight as the three drowns the message. Each line carries an icon, a
sentence in French saying what is actually wrong, and one button going
where it is fixed — never a bare red badge, which tells somebody they
have a problem and nothing about what to do with it.

Its domain line reports a **remembered** reading with its date rather
than a live one. A `dns_get_record()` on every load would put a resolver
on the critical path of the page people open when mail is already broken,
and a stale answer that says how stale it is beats a fresh answer that
sometimes takes ten seconds to arrive.

**Authentification** carries the addresses and, next to them, the table
saying what one address does four times over: expéditeur affiché,
réponses, retour des rebonds, rapports DMARC. The table is the sub-page's
reason to exist. Almost every unit has one address in all four rows, so
the table looks redundant right up to the moment it is the only thing on
the site that says **SPF is checked on the third row's domain, not the
first's** — and the one moment somebody asks that question is the moment
they are reading this screen. Each row therefore carries its provenance
(« Reprend l'adresse d'expédition », « Toujours l'adresse d'expédition »)
rather than repeating the address with nothing to distinguish the copies.

The DNS lookup is **a button, not a page load**, for the reason above,
and the panel says so in one line so that nobody reads the absence of
results as a failure. What comes back stays on the page afterwards, with
the date it was taken: the suggested records are what somebody is copying
into their registrar's form one field at a time, and a panel that empties
itself on the next page load empties itself in the middle of that. The round trip is a second button, and its table
has a row per address with a badge, a date, and the box the message
actually landed in — « vérifié » with nothing behind it is a claim, and
« vérifié le 12/09 dans "Boîte de l'unité" » is an observation somebody
can check. Where the verification cannot run at all, the sentence says
which of the two reasons it is: the module is off (nothing to do here),
or no mailbox is open to it (something to do, with a link).

**The one sentence the screen must keep**, on every sub-page that shows a
figure: a message classed as junk appears nowhere here, because it was
accepted. Three green numbers otherwise read as « tout va bien » while a
provider silently bins everything. On the dashboard it is not a footnote
but its own block under the three lines, because that is the exact spot
where somebody is about to conclude that everything is fine.

**What IT-04 adds: the one screen whose instrument is a person.**

**Sonde** is the only page in this section that cannot observe what it
reports. Nobody can see inside another provider's spam folder from the
outside, so the page sends a message and asks whoever opened the mailbox
what they found. Everything about its layout follows from that: the
verdict buttons sit at the TOP of the page when a probe is waiting,
because the operator arrives having just looked; the form to send another
is underneath, because sending is the thing they already did.

Three choices and no more — destination, fournisseur, voie — and each
carries the one sentence that makes the choice meanable. « Masse » is
selected by default with the reason attached: it is the lane that has
trouble, and testing the authentication lane would measure what never
fails.

**The message is built like a real one**, and the page says so, because a
volunteer who assumed a test message is a stripped-down one would draw
the wrong conclusion from a good result. Same frame, same visible sender,
same DKIM signature.

**« Ne le sortez pas des indésirables » is on the screen, not in the help
topic.** It is the single instruction that can invalidate every future
measurement, and the second somebody is about to disobey it is the second
they are reading the verdict buttons. A rule that only lives in
documentation is a rule read after the mistake.

The **historique** shows the destination, which no other outbound-mail
surface does. It is the address the operator typed one minute ago, and
the comparison the table exists for — same recipient, two relays, two
verdicts — cannot be made without it. **The destination** is what stays
out of the journal and out of the support package: the archive does carry
the probe history, road and verdict per line, because « par quels chemins
cette unité a-t-elle testé » is a question support has to answer — it
carries no address, because those two files are read elsewhere and kept
far longer.

And the page carries its own **absence of a feature**, in a card: there
is no automatic repeat, because a test message that lands in the spam
folder week after week teaches the receiver that this sender belongs
there. An unexplained missing feature reads as an oversight somebody will
helpfully add.

**What #1831 adds: one table, « Ordre des relais »** (mock-up
`docs/chantiers/maquettes/acheminement-exceptions.html`, decisions D6–D8
of `docs/chantiers/ANALYSE-1831-acheminement-par-destinataire.md`).
Acheminement stopped being three lists and became **one table**: a column
« Destinataires », one column per lane, and a row per per-recipient
exception, then « Tous les autres » — the default order — last. The rows
are grouped under sub-headings in the resolver's own fixed order (Domaines
exacts, Familles, Proposé par les boîtes témoins, Ordre par défaut), which
is what lets the sentence above the table say « la première ligne qui
correspond s'applique, de haut en bas » and be true. The order is not
editable, because it is not a preference: it is how the send path reads.

**Every cell shows the complete order** (« 1. Mailjet → 2. Brevo →
3. Envoi local »), never the one relay an exception names: an exception
only promotes a relay, and the reader has to see what still stands
behind it. A cell the exception changes is bold; one it leaves alone is
muted, so a row reads at a glance as « changes Masse only ». A row whose
relay is switched off in its lane, or deleted, keeps the usual order in
its cell with a ⚠ carrying the reason in its accessible name (D6), and
a warning above the table counts such rows; the same warning, with a link,
sits on Tableau de bord, the page somebody opens when mail misbehaves.
Author, date and what a family covers (« Outlook, Hotmail, Live, MSN et
domaines hébergés reconnus ») are in the dialog, never in the table — the
table answers « par où part ce message », nothing else.

**One pencil per row, one dialog per pencil.** The default row's dialog
holds the three chains with arrows ↑ ↓ and an « Actif » switch per relay —
no drag-and-drop any more: the dialog is narrow on a phone and arrows
work everywhere. It saves through the same endpoints as before, and its
last sentence is the one rule an exception cannot break: « Les exceptions
par destinataire ne changent que l'ordre : elles ne réactivent jamais un
relais désactivé ici. » An exception's dialog has one select per lane,
« Ordre habituel (Brevo, Mailjet, …) » or « Mailjet d'abord », with the
hint « Prioritaire, pas exclusif » saying what a relay that refuses does;
a relay that is still in the lane but switched off there, or left without
an SMTP server, stays selected with its reason (« — désactivé dans cette
voie », « — sans serveur SMTP »), so re-saving does not silently drop it;
a relay that is deleted or gone from the lane is not offered back — the
select falls back to the usual order, the cell keeps its ⚠, and saving
clears the dead choice instead of being refused. « Supprimer
l'exception » asks first (« L'acheminement suivra les règles restantes,
sinon l'ordre habituel des relais »): removing an exact domain can hand
it back to its family's exception or to the boxes' proposal, not
necessarily to the usual order. « Ajouter une
exception » opens the same dialog with a choice between a family (the
five, each with its brands, those already configured disabled) and an
exact domain, whose field warns as you type when the domain is already
a public alias of a family. A seed-box row's dialog shows what the boxes
propose; saving it turns it into a person's exception, and removing the
proposal is left to the seed-box page, which stays the one place the
boxes are configured. Below `md` the table becomes one card per row, in
the same order, with the same pencils.

**« Tester une adresse » sits under the table**, with « Rien n'est
envoyé ni enregistré » beside its title. It answers per lane: the rule
that applies, how the family was recognised (domaine public connu,
reconnu par ses serveurs de messagerie, pas encore identifié), the order
the relays would be tried in right now — quota, reserve and breaker
included — and, when the designated relay is not first, why. Its last
line is fixed: accepted is not delivered. The form posts, so a typed
address never lands in a URL.

**The seed-box page links here rather than configuring anything.** Its
« Relais » column says « Choix manuel en place » with a link when a
person's exception on the same target outranks the boxes (an exact
domain's exception under a family's proposal is not flagged there: the
table of Acheminement shows it above), and each provider line says which
relays carried the copies it measured (« mesuré via … »), because an
exception can split one provider's figures across two relays.

### 4.5 Stockage: the screen

One page, `/config/stockage`, on the same sub-page rail (§7.6). Two
sub-pages — **Tableau de bord** and **Emplacements** — and deliberately
not three: « qui utilise quoi » is read at the top of the dashboard and
again on each location's « Sert : … » line, each at the moment it is the
question being asked. A page of its own for it would be a third copy to
keep in agreement with the other two.

**Tableau de bord is ordered by urgency, not by category.** What is
broken, then who uses what, then how full each volume is, then the
destinations that are not on this server. A location in error is stated
with its **consequence** — « Galeries photo : plus rien ne peut être
écrit ici » — rather than as a red badge somebody has to interpret:
« en erreur » says something is wrong, and only the second sentence gets
acted on this week.

**Space is shown per volume and each volume says which measurement it
used.** Two folders on one disk share one free-space figure, and printing
it twice would let a reader believe in twice the room. « 62 % » of a
declared quota and « 62 % » of a host's volume are different facts, so
the sentence naming which one produced the figure is part of the card
rather than a footnote under the page. A volume carrying a directory
outside `storage/` says so, because a full reset does not reach it and no
archive carries it.

**Emplacements is one card per destination, and the card shows
consequences.** Photos, Vidéos, Sauvegardes, Place restante — produced
from the declared capabilities and never printed as capabilities:
« lecture par plage d'octets » is the right vocabulary for code and the
wrong one for somebody choosing where their camp photographs go. An
occupation nobody can measure shows nothing at all rather than an empty
bar: a bar drawn on a guess is read as a measurement.

**A warning belongs where the decision is made.** The note saying a
folder outside `storage/` survives a full reset and is in no archive
appears on the location form, from the first character of an absolute
path — not afterwards on the dashboard, where it would be a fact about a
choice already made.

## 5. Scheduler design

Poor man's cron: check every page visit (>1 min since last), process after response. Atomic claim via UPDATE. No auto-retry. Failures journaled and visible in config page.

## 6. Cookie consent design

### 6.1 Architecture
`CookieConsentService` aggregates cookie declarations from `core/Cookie/CookieRegistry.php` and all active modules' `module.json`. Single source of truth used by the banner and the preferences page; the RGPD page only links to the preferences page rather than consuming this data itself.

### 6.2 Storage
Consent stored in strictly-necessary cookie `cookie_consent` (JSON: `{"functional": true, "analytics": false}`). 13-month expiry.

### 6.3 Enforcement
`CookieConsentService::isAllowed($category)` checked before any `setcookie()` for non-essential cookies. Middleware or helper — never left to individual controllers.

## 7. UI conventions

Rules the whole site follows. Several are enforced mechanically by
`tests/Core/View/UxConventionsTest.php` — a convention no test defends
drifts back into divergence within months (it already happened once).

### 7.1 Lexicon

One word per person, everywhere on screen:

- **animé** — a child, member of a section.
- **animateur** — a section leader (canonical on-screen word; « chef » is
  never used alone). A section's animateurs form its **staff de section**.
- **chef d'unité** — a unit leader; together they form the **Staff
  d'Unité**, hierarchically above the animateurs. « Staff d'U » is the
  accepted short form where space is tight.
- Menus: « Espace membres » (identified visitors), « Espace animateurs »,
  « Espace chefs d'U », « Configuration ».
- Configuration pages are named by task, never by layer: « Édition du
  site » (/config/general), « Installation & serveur » (/setup),
  « Réglages » (/config/settings).

URLs (`/chefs/...`, `espace_chefs`, role `chief`) are code identifiers and
deliberately keep their historical names — renaming them breaks bookmarks
and integrations for zero user benefit.

### 7.2 Touch targets

44px is a comfort **goal** for small controls (icon-only buttons, `.btn-sm`,
checkboxes via their `<label>`), not a universal floor: WCAG 2.2 AA requires
24×24 (2.5.8); 44px is the AAA criterion. Bootstrap's default 38px controls
pass comfortably. Concretely:

- The `pointer: coarse` block in `app.css` is the only place touch sizing
  lives. Never `style="min-height:44px"` in a template — an inline style
  overrides every stylesheet rule, including the desktop restore.
- Never inflate standard inputs/selects to 44px — it lengthens forms for
  zero gain (this exact recommendation was made and retracted once).
- A checkbox grows its tappable zone through its `<label>`, never by
  resizing the box.

### 7.3 Going back

The breadcrumb bar is the site's **only** back affordance, and it shows at
every width — mobile, desktop browser, installed PWA alike. (It used to be
hidden on a desktop browser, where the permanent sub-menu row stated the
current section; that row is gone.) No « Retour » buttons — a destination
that matters belongs in the breadcrumb trail. Documented exceptions live in
`UxConventionsTest::BACK_BUTTON_EXCEPTIONS`.

**An intermediate step is one of two natures, and they are not
interchangeable.**

- A **menu label** (`parents`) opens that menu on click and never links to
  a page. Most menu categories have no landing page at all, and the ones
  that do would send everyone to an arbitrarily chosen member of the set.
  A `parents` entry must exactly match a `MenuBuilder` label, or it renders
  as dead text.
- An **ancestor page** is a real link, because it is a real page. « Espace
  admin » is not a page; « Membres » is one, it is unique, and it is
  exactly where the visitor came from. Without it a detail page offers no
  way back up to its list, since the site has no back button.

Two sources feed the ancestor steps, rendered outermost-first, static
before dynamic:

- **`breadcrumb.ancestors`** on the route itself — `{label, path}` pairs in
  `addRoute()`'s 6th argument for a core route, `module.json`'s
  `routes[].breadcrumb` for a module one. **One fixed ancestor per page,
  declared statically**: a page reachable from several lists (an article
  opened from the public list, the homepage column or the management
  screen) shows the one chosen once and for all — no referrer sniffing, no
  session state. `Core\Http\Router::ancestorTrailFor()` **drops a step
  whose route the visitor's role cannot reach** rather than rendering a
  link to a 403, exactly as a menu entry behaves: visibility is a
  convenience, never a boundary (`SECURITY.md` §3). The link points at the
  **bare list**, with no filters or search copied onto it — the browser's
  back button already restores that state, since it lives in the URL, and
  the two do different jobs. `tests/Core/Http/BreadcrumbAncestorRoutesTest`
  fails on an ancestor naming no route, or one stricter than the page under
  it.
- **`breadcrumb_trail`**, a controller context variable, for an ancestor
  that is genuinely dynamic and therefore cannot be declared: a booking
  under *its* asset, a form's responses under *their* article. The
  controller resolves both label and url itself, which is exactly what a
  JSON manifest cannot do. Reach for it only when the ancestor really does
  depend on the row being shown.

### 7.4 Buttons

Four variants, nothing else:

- **Primary action** — `btn-primary`, at most one per screen. Creation
  actions (« Nouvel article », « Créer le bien »...) are always primary,
  never `btn-success`.
- **Neutral / secondary** — `btn-outline-secondary`. « Annuler » is always
  exactly `btn btn-outline-secondary`, same size as the action it sits
  next to.
- **Destructive trigger** — `btn-outline-danger` (opens the confirmation).
- **Destructive confirmation** — `btn-danger`, only inside a confirmation
  surface (modal footer, danger zone).

A full-width mobile button is `w-100-below-sm` (full width below 576 px, natural
width from `sm` up), never `w-100` alone.
Icon vocabulary is fixed: `bi-trash` delete, `bi-pencil` edit, `bi-plus-lg`
add, `bi-three-dots-vertical` overflow menus, `bi-magic` "let the AI do
this field for me". Only icons present in the **vendored** Bootstrap Icons
release exist: a class from a newer upstream version renders nothing at
all, silently (`bi-tent` shipped that way in the Camps menu), and
`UxConventionsTest::testEveryIconClassExistsInTheVendoredStylesheet()`
now catches it.

An AI helper attached to a field or a result is icon-only, through
`partials/ai_button.html.twig`: the wand, with the French wording moved to
`title` and `aria-label`. « Générer avec l'IA » beside an input is wider
than a phone can spare — on the article editor it squeezed the summary
field, the one that needed the room, down to a few characters. This is for
helpers; a page-level primary action that happens to call an AI
(« Générer le contenu » on the RGPD page) keeps its label.

### 7.5 Feedback

- Flash messages: types `success` | `error` | `warning` only
  (`Core\Http\FlashMessage`); `danger` is not a type.
- Destructive POSTs carry `data-confirm` **on the `<form>` element** — the
  global handler (`public/assets/js/confirm.js`) listens on `submit` and
  looks at `e.target.closest('form[data-confirm]')`. **One exception**: a
  form whose buttons do different things, only one of them irreversible
  (« Publier » beside « Enregistrer » on a communication), carries it on
  that **submit button** — the handler reads the pressed button
  (`e.submitter`) when the form has none. Anywhere else the attribute is
  silently inert. Messages state the consequence: « {Verbe} {objet} ?
  {Conséquence concrète}. »
  - **What carries one**: every POST that **deletes, removes, refuses,
    revokes, archives**, or **sends an e-mail to somebody else**. The last
    two joined the rule with #485: archiving takes a thing out of every
    list, and a message that has left cannot be recalled — neither is
    undone by clicking again.
  - **What does not**, and these are exceptions worth naming rather than
    leaving to taste: an action that UNDOES another (restore, unarchive,
    reactivate, put back in service, unblock a bounce, put a request back
    in the pending list), leaving a preview or a mode, removing one's own
    temporary access, and a **test send to oneself**. Nothing there is
    lost, and a dialog on each of them teaches the reader to dismiss
    dialogs.
  - An action driven from JavaScript cannot use the attribute — the
    handler delegates from a `<form>` — so it asks with
    `window.ScoutMagicConfirm.ask()` instead. Same rule, same wording.
  - One deliberate exception to « leaving a preview or a mode » above:
    the step buttons of « Année scoute » that act at once — preview,
    leave the preview, activate or deactivate the target year for the
    staffs — ask with `window.ScoutMagicConfirm.ask()`, saying the
    consequence and that no e-mail is sent
    (`docs/chantiers/CHANTIER-annee-scoute.md` §2.8). The step's disc
    keeps the no-dialog rule (§7.15).
  - **Restoring group mail (#1032/#1049)**: the maintainer requires
    confirmation for `/members/{id}/emails/{email_id}/restore-group-mail` and
    `/admin/listes-de-diffusion/adresses/reactivate`. These actions restore
    consent for every profile and contact group sharing the address without
    changing login validity or bounce blocks. The generic dialog states this
    scope and offers « Annuler » and « Rétablir les e-mails groupés » on the
    profile, « Réactiver » in administration. Neither action sends mail. Each
    submission requires its own confirmation. Reactivating an address actually
    inactive for login (`/members/{id}/emails/{email_id}/reactivate`) remains
    an immediate restoration without changing group-mail consent.
  - Held by `UxConventionsTest::testEveryDestructivePostFormAsksFirst()`
    for the first list and `testNoUndoAsksForConfirmation()` for the
    second. Its allowlist is NOT the exceptions above — those never match
    the destructive pattern in the first place, so they need no entry. It
    holds addresses the pattern reports WRONGLY: « archive » used as a
    noun, « ignorer » already behind a panel and a typed reason, and one
    genuine exception that does match. Reading the absence of an entry as
    evidence a rule is followed is therefore a mistake. Both readers read
    the URL of a form's action, so an action whose address does not say
    what it does escapes them; the list is to be re-read whenever one is
    added.
  - **It reads French AND English verbs, and the first version did not**:
    the destructive half was bilingual while the « sends an e-mail » half
    knew only `send…email` and `resend`. Two routes escaped it —
    `/config/reinscription/relance`, which mails every family that has not
    answered, and `/finance/campaigns/{id}/notify`, which notifies every
    account with a balance left to pay. Both ask now. The lesson is worth
    keeping: route addresses here are French, so a pattern written in
    English is a pattern that reads the minority of them.

    **And the family is « reaches somebody else, irrevocably », of which
    an e-mail is only the commonest case.** The first draft of this bullet
    said `/finance/campaigns/{id}/notify` « mails every family of a
    campaign », and the confirmation it wrote said so too. Both were wrong
    twice: that route dispatches through `NotificationService`, and
    `finance.payment_due` declares `email: default_off`, so by default
    nothing is e-mailed at all — and it reaches the accounts that still owe
    something, not every family. Which is precisely the trap the next
    bullet names, walked into while writing it.

    **Widened once more, on the same reviewer's second pass**, and this
    time for the plainest verbs there are: `envoyer` and `renvoyer`. Two
    live routes use exactly them — `/mes-locations/document-envoyer` and
    `/admin/members/{id}/documents/{id}/renvoyer` — so a pattern claiming to
    be bilingual was missing the words a French speaker would try first.
  - **An attribute inside a `{% if %}` is not an attribute.** The guard
    reads template SOURCE, not rendered markup, so a `data-confirm` printed
    on one branch only looked exactly like one printed always.
    `modules/rental/views/management/_documents.html.twig` asked on a first
    send of a generated document and on nothing else — so **re-sending**
    mailed the renter with no question, the very case this rule adds. It
    asks on every send now; the sentence about the text being locked (§22.6)
    stays conditional, because that consequence really is. A conditional
    sentence inside the MESSAGE is fine; a conditional attribute is not.
  - And a verb in an address is **not proof** of what the action does:
    `/finance/campaigns/{id}/reminder` says « rappel » and only prepares a
    draft — « il n'a pas été envoyé ». That is why the exceptions are a
    named list and not a longer pattern.
- **Signing a document is a dialog of its own, not a `data-confirm`.**
  `partials/signature_dialog.html.twig` (issue #926, ARCHITECTURE.md
  §8.125) is opened by the module's button and holds its own form: with
  the account's stored signature, the sentence « Ce document sera signé
  avec la signature enregistrée dans votre compte. Vérifiez son contenu
  avant de confirmer. », the module's consequence (written like a
  `data-confirm` message: what happens, to whom), a preview loaded when
  it opens and « Gérer ma signature »; without one, the pad, the import
  and « Mémoriser ma signature dans mon compte pour une utilisation
  future », never pre-ticked; for a signer without an account (witness
  mode, ticket §6a), « Nom de la personne qui signe », the pad alone and
  one line saying the signature goes on this document only. The buttons
  are always « Annuler »
  (`btn btn-outline-secondary`) and « Signer le document »
  (`btn-primary`: nothing is destroyed). **The dialog is the
  confirmation**: never a `data-confirm` on its form, which would ask the
  same question twice; « Annuler » posts nothing and empties the pad.
  The trigger button names the act (« Contresigner »), the dialog's
  title says it in full.
  A statement the signer must make first — Locations without
  Ghostscript: « J'ai ouvert la copie reçue et je la contresigne telle
  qu'elle s'affiche… » (#1532) — is a required box inside the dialog
  (`confirmation`), above the signature, checked again on the server;
  still never a second question.
  **Two people signing one document** (the renter and the manager, on
  an inventory — issue #989) sign in one form of the page rather than a
  dialog: one block per signer, the same fields as the dialog's
  (`partials/signature_fields.html.twig`, each signer under its own
  prefix), and the page's own submit button, which names the act.
- Never `on*=` attributes in templates — the CSP (`script-src 'self'
  'nonce-…'`) makes inline handlers dead code, silently.
- **Behaviour lives in `public/assets/js/`, never in a template's own
  `<script>` block.** A template is the one place JavaScript cannot be
  tested — Vitest imports files, not Twig output — and every duplicated
  behaviour this codebase has found was living in one. Server data goes
  in a `<script type="application/json" id="…">` island, read with
  `window.ScoutMagicApi.pageData(id)`: data to the parser, so a value
  containing `</script` cannot end the block mid-statement, and no nonce
  is needed. Pinned by
  `UxConventionsTest::testBehaviourLivesInFilesNotInTemplates`; the two
  exceptions (the anti-FOUC theme bootstrap and the service-worker
  registration, both in `base.html.twig`) are listed there with reasons.
- Never `alert()`/`confirm()`/`prompt()`, in a template or in
  `public/assets/js/`. The site has one of each:
  - **`window.ScoutMagicToast.show(message, {variant})`** for a result —
    variants `success` | `error` | `warning` | `info`, matching the flash
    vocabulary. It announces itself to screen readers; a native box does
    not. **Every toast disappears after exactly 3 seconds
    (`ScoutMagicToast.DURATION_MS`), whatever its variant and whoever
    calls it, and its close cross is the only thing in it a reader can
    act on** (#1657): no « Annuler », no « Réessayer », no link, and no
    option to lengthen it — `show()` reads none. A toast says what
    happened; it never holds the only way to act on it. What must stay
    readable, or must be acted on, lives on the page or in the dialog
    concerned: the SOS line's warning in `[data-sos-routing-notice]`, a
    discovery choice that failed in its reopened dialog (ARCHITECTURE.md
    §8.95), a calendar date released by touching it again.
  - **`window.ScoutMagicConfirm.ask(message)`** → `Promise<boolean>` for a
    question. Options: `{message, title, confirmLabel, cancelLabel,
    variant}`; `variant` is `danger` (default) or `primary` for a
    confirmation that destroys nothing. Always name the action on the
    button (« Supprimer », « Délier », « Appliquer ») rather than leaving
    « Confirmer » — the label is where the visitor reads what they are
    agreeing to. Focus lands on « Annuler », never on the destructive
    button.
  - **`window.ScoutMagicConfirm.inform({title, message, content,
    confirmLabel})`** → `Promise<void>` for why something cannot be done
    (#1783): one button (« Compris » by default, or what it leads to —
    « Compléter »), no « Annuler », since there is nothing to decline.
    It is the answer to an action the page refuses — an option greyed out
    by another choice, a save the browser's validation stopped — and
    never a notice shown on load. A control unavailable for a reason the
    author can change stays greyed out but **reachable**: `aria-disabled`
    and a class, never `disabled`, which swallows the tap that should get
    the explanation, and never a `title`, which no phone shows.

  A native dialog renders the origin above the message
  (« 127.0.0.1:8000 dit : »), labels its buttons in the browser's language
  rather than the page's, and gives a permanent deletion exactly the same
  two buttons as a harmless question.
- Session-expiry text is a single constant: « Votre session a expiré.
  Rechargez la page et réessayez. » — never « Jeton CSRF invalide. ».

### 7.6 Page structure

- `base.html.twig` already renders `<main class="container py-3">`. A view
  never opens another `.container`. Page width is one of the two shared
  width classes — `page-medium` for form, detail and configuration pages,
  `page-wide` for dense management screens — or the full container, never
  an inline `max-width`. There is no narrower tier: a 560px column made
  a page look different from its neighbours for no reason a visitor could
  see, and the unit asked for none (issue #471).
- Exactly one `<h1>` per page, one size site-wide (the `page_header`
  partial's). The `<h1>` matches the page's `<title>` — eight pages all
  titled « Finances » is a bug, not a convention.
- A page whose figures belong to one scout year says which, in the
  header: `page_header`'s `badge`, beside the title and never inside it
  (so « Statistiques » stays « Statistiques » in the tab, the breadcrumb
  and the menu). A subtitle sentence is not a substitute — on the three
  pages that pushed for this the year was already there, mid-paragraph in
  grey small text, and read by nobody before the numbers.
- Every `<table>` sits in a `.table-responsive` wrapper (or a documented
  overflow container).
- A page's **sub-navigation** — the fixed set of views or sub-pages it is
  made of — is `partials/page_picker.html.twig`, which renders a nav rail
  (§1.4): Bootstrap `nav nav-underline` + `flex-nowrap` + `overflow-auto`.
  This is a deliberate, approved **partial reversal of UX-convergence
  decision #4** ("nav-pills → chips"), not an oversight to correct.
  Decision #4 was right that pills were wrong for sub-navigation and right
  to converge the six copies of that boilerplate onto one partial; it was
  wrong about the destination. A chip reads as a filter you toggle on and
  off, and the chip picker's wrapping-plus-`+N`-sheet behaviour hid whole
  pages behind an overflow control — on `/finance` the page row and the
  account row together could reach four lines of chips before the first
  line of content. Underlined tabs are the shape the web already uses for
  "which view of this page am I on", and a rail folds nothing away.
  Chips remain wrong for sub-navigation; so were pills.

**Une page qui interrompt ne dessine pas la navigation.** L'écran « Avant
de continuer » (`/account/complete-profile`, specifications.md §2.4) est
la seule page du site à vider le bloc `nav` de `base.html.twig`, et c'est
une décision plutôt qu'un oubli : toutes les autres routes y renvoient,
donc un menu dont chaque entrée ramène ici se lit comme un site cassé
plutôt que comme un site qui attend quelque chose. La sortie — « Se
déconnecter » — est alors **sur la page**, puisqu'elle n'est plus dans le
menu, et elle n'est pas négociable. Ce n'est pas un gabarit parallèle
pour autant : la page étend `base.html.twig` comme toutes les autres et
n'ouvre aucun `.container` à elle.

### 7.7 Empty states

Rendered through the `empty_state` partial, never hand-rolled. Canonical
copy: « Aucun(e) {objet}. » followed, whenever the visitor has the right
to create the missing thing, by the creation action (« Créez le premier
album ! »). The variant without an action is only for visitors who
genuinely cannot act.

### 7.8 Colour scheme

Three states, one control: the ◐ toggle in the navigation cycles
`light` → `dark` → `auto`, where `auto` follows the operating system live.
`data-bs-theme` on `<html>` carries the resolved choice,
`public/assets/js/theme.js` owns it (`window.ScoutMagicTheme`), and an
inline script in `base.html.twig`'s `<head>` applies the stored value
before first paint — without it the page flashes white on every load.

The preference is stored in `localStorage` under `theme_preference`, which
makes it a functional cookie in the RGPD sense: it is declared in
`core/Cookie/CookieRegistry.php` and written only when
`CookieConsentService::isAllowed('functional')` says so. Without consent
the toggle still works for the session; it simply does not persist.

Write colours as Bootstrap semantic utilities (`text-body-secondary`,
`bg-body-tertiary`, `border`) — never `bg-white`/`text-dark`, which are
the same colour in both themes and produce black-on-black.

### 7.9 Form fields

Rendered through the `form_field` partial (`password_field` for passwords,
`rich_text_form_field` for rich text). It renders label, control, help text
and the required marker as one unit, with `aria-describedby` wired from the
control to its help text — which of 136 hand-written help texts, exactly
one did.

Two sizes and no more: the default, and `size: 'sm'` for a dense table or
a repeated row, which shrinks the label and the control together. The
fourteen label-class combinations this replaced were the disease; a third
size would be the relapse.

A field's `id` is what JavaScript and tests grip. Renaming one is a
breaking change — grep `public/assets/js/` and `tests/` before touching it.

Four escape hatches, each for a real shape and none for a preference:
`field_name` is optional (a JS-driven panel reads its fields by id and
posts them itself — a stray `name` only invites a future GET to carry
it); `data: {…}` puts `data-*` on the control, and on an `<option>`,
because half the site's fields are gripped by a script through one;
`wrapper_class` replaces the default `mb-3` for a field inside a grid
column that supplies its own spacing; `label_visually_hidden` renders the
label and hides it, for a repeated row the row itself names — the label
is hidden, never dropped, and still says WHICH row it belongs to.
`control_class_extra` takes layout classes the caller owns (`w-auto`, a
script's hook) and never a size: that is `size`'s job.

Genuinely out of reach, and why: `setup/index.html.twig` (the installer
renders before the theme exists), a label carrying markup (« Tapez
**EFFACER** pour confirmer »), and a `<select>` with `<optgroup>`.

**In a horizontal form, nothing goes below a control.** A `row g-2
align-items-end` — the shape every inline form on this site uses — aligns
the BOTTOMS of its columns, not the controls inside them. So a help text
under one field makes that column taller and lifts its input out of line
with the field beside it, which is exactly how « Rapprochement > Non
imputés » came to show its Créance and Montant inputs on two different
lines; a submit button beside a field with a help text sits too low for
the same reason. The explanation goes **under the form**, in a
`<p class="form-text col-12">`, where it describes the whole gesture
rather than one of its fields — and a control that needs to show
something (an autocomplete's suggestions) shows it in an
absolutely-positioned overlay, never in the flow.
`Tests\Core\View\UxConventionsTest::testAnInlineFormPutsNoHelpTextUnderOneOfItsFields()`
keeps it that way, because nothing about a `help:` inside a row looks
wrong at the call site.

### 7.10 Files and lists

`partials/drop_zone.html.twig` is the one « déposez un fichier ici » zone
— dashed border, centred icon, one padding scale of two (`md`, `lg`), and
`border-primary` while a file hovers. Its behaviour is
`window.ScoutMagicDropZone.bind(zone, onFiles, {input, pickOnClick})`
(`public/assets/js/drop-zone.js`). Three screens used to draw and wire it
separately, and only one of the three remembered that `dragover` must
call `preventDefault()` — without it the browser refuses the drop and
opens the file in a new tab, so the zone looks alive and does nothing.

**Picking a file says which one, and sending it says so too** (issue
#756). Both halves are opt-in on the shared zone, because most of these
zones take a document rather than a photograph and a change neither asked
for is a change that surprises them.

`data-drop-zone-preview="image"` on the zone adds a **thumbnail** of each
picked image above its name (`public/assets/js/upload-drop-zone.js`). The
name stays — the picture says which photo, the name says which file, and
a screen reader gets the second one. It is deliberately not derived from
`accept`: a rental document and a receipt take a PDF or a photograph of
one indifferently, and a zone that guessed would draw a broken frame for
every PDF. The File is **decoded in the browser** — `createImageBitmap`
with `imageOrientation: 'from-image'`, so a phone photo is not drawn on
its side — and its pixels drawn into a `<canvas>`, which stays hidden
until it has them. A declared image whose bytes are not one, or an engine
without `createImageBitmap`, leaves the name standing rather than a broken
frame. Picking a file uploads nothing.

Deliberately **not** `img.src = URL.createObjectURL(file)`, which is what
the generic uploader does and what this zone was written with first: here
the File is reached through an element looked up from a DOM attribute
(`data-drop-zone-for` names the input), so the object URL derived from it
is DOM-derived text and CodeQL rates the `src` assignment a HIGH « DOM
text reinterpreted as HTML ». Validating the string at the sink does not
change that — decoded pixels leave no string to assign, none to give back,
and no sink to guard.

`data-submit-lock` on the **form** says « Envoi en cours… » on the first
submit and disables its submit buttons one turn later (`data-submit-lock-label` for
another wording) beside a spinner, sets `aria-busy`, and locks the file
inputs — `public/assets/js/form-submit-lock.js`. A 4 MB photo on a phone
takes several seconds to leave, during which the page used to look exactly
as it did before, so the visitor pressed the button again and the unit got
the photo twice. The words carry the state, never the spinner alone: a
spinner is invisible to a screen reader and reads as decoration to anybody
who did not see it start. **The disabling is deferred by a turn, and that
is load-bearing**: the browser builds the form's entry list after the
`submit` event finishes dispatching and skips every control disabled at
that moment, so disabling anything inline drops it from the very request
the lock protects — the file input loses its file, and a NAMED submit
button (`name="action"`, the multi-action shape used elsewhere here)
loses its own field, leaving the server with no action to read. Both
measured in Chromium. The second tap is still refused in between, by the
marker attribute the lock sets synchronously; the button's `disabled` is
the visible half of that guard, never the whole of it. `submit-once.js`
defers the same thing for the same reason. There is no timeout that
unlocks it, because
these forms post and navigate — success and server refusal both replace
the page. The one case that needs undoing is the back button restoring a
locked page from the history cache, which `pageshow` handles; without it,
going back shows a button nobody can ever press again.

**A submit has a third ending, and the page says so rather than guessing.**
The visitor can abort the navigation while it is still in flight —
Escape, the browser's stop button. The document is never left, so
`pageshow` never fires and nothing releases the form: the button reads
« Envoi en cours… » and the file input is disabled too, so the file
cannot even be picked again. Only a reload recovers. So after a minute of
a lock that is still standing, the form reveals one line — « L'envoi est
plus long que prévu. S'il ne se termine pas, rechargez la page pour
réessayer. » — as a `role="status"`, taken away again by any release.
**It deliberately does not unlock**, and a timer that did would hand the
bug back: nothing distinguishes « aborted » from « still uploading » for
a form that posts and navigates, there being no event for an abort and no
reply to await, so an unlock on a timer would fire in the middle of
exactly the slow uploads this mechanism was written for and let the unit
receive the photo twice. A state a reload fixes is better than a
duplicate nobody can undo. The delay is long so the sentence never
appears over a merely slow upload, and it is true in both cases: it
reports the wait and offers the reload, it does not claim a failure.

**A submit refused after the lock engaged releases it, and reading that
one turn later is load-bearing too.** A form may carry both
`data-submit-lock` and `data-confirm`, and `confirm.js` refuses on
`document` without capture — the bubble phase, strictly after a listener
bound to the form itself, which fires at the target. So
`event.defaultPrevented` is always false when the lock reads it
synchronously, however plainly the confirmation is about to intercept.
Measured in Chromium on a form carrying both, when the lock only read it
synchronously: « Annuler » left the button stuck on « Envoi en cours… »
for the life of the page — `pageshow` is the only release and the page
never left — and « Publier » **posted nothing at all**, because
`confirm.js` replays the submit with `requestSubmit()` and the lock's own
marker cancelled the replay. A confirmed form could not be sent. Read
once the dispatch is over, the answer is knowable: the event keeps
`defaultPrevented`, so a refusal from any phase undoes the lock, while
the synchronous marker still refuses the second tap in between. The
synchronous check stays as well, for a canceller that ran before the lock
(the capture phase).

**That same reading is why a form sent with `fetch` never opts in.**
`defaultPrevented` means « the browser was stopped from sending this »,
which covers a refusal and a request somebody else has already started
alike; from inside the lock the two are indistinguishable. Reading it as
a refusal there would release the button in the middle of an upload,
which is the double submit this whole mechanism exists to close. Every
form under `[data-rental-booking]` is intercepted by `rental-booking.js`
and sent with `fetch`, so none of them carries the attribute: they are
guarded by `api.withDisabled`, which holds the submit button for exactly
as long as the request lasts.
`UxConventionsTest::testNoAsyncFormOptsIntoTheSubmitLock` keeps the two
kinds of form apart, because the mistake is invisible on the page — the
button looks right, and only a second tap during the upload shows it.

**A form that creates something carries `{{ creation_field()|raw }}` as
well.** The locked button is a comfort; the token is what makes the server
create one object when both requests leave (ARCHITECTURE.md §8.134).

`window.ScoutMagicSortable.bind(container, {itemSelector, axis,
draggingClass, onReorder})` (`public/assets/js/sortable.js`) is the one
drag-and-drop reordering. It saves on `dragend`, never on the item's own
`drop`: `drop` only fires when the pointer is released ON a sibling, so a
release just outside the list left two of the three previous
implementations visually reordered and the server none the wiser. Every
sortable list also offers up/down buttons — dragging is not available to
a finger or a keyboard (§7.2).

Lists are independent unless they opt in: lists bound with the same
`group` (`partials/list_editor.html.twig`: `sortable_group` and
`group_key`) accept each other's items, are all marked as drop zones while
one is dragged — an empty one included — and the receiving list posts its
whole content with its key as `group`. Only Configuration › Pages de texte
does this (issue #752), because there the list a page sits in IS its menu
section, and so who may read it: the server validates the section, gives
the page that menu's default column, and journals the move. The touch and
keyboard path for that move is the page's own form, whose section picker
does the same.

**Dans l'application installée, une navigation n'aboutit jamais à un
fichier : le serveur la transforme en visionneuse. Rien à faire dans les
gabarits.** The installed window has no address bar and no back button,
and on iOS a file it lands on can only be left by killing the app (issue
#502). So `Core\File\Held\InstalledAppFileInterceptor` answers any such
navigation — a link, a form's POST, an export route, an address built in
JavaScript, a route added tomorrow — with one viewer page
(`document_viewer.html.twig`): the file's name, type and size, a preview
for an image only, « Ouvrir dans le navigateur » (the phone's browser,
through a one-use address), « Télécharger » (the iOS share sheet on an
iPhone, a real download elsewhere) and « Retour ». It is the one viewer
of the installed app: `file-viewer.js`'s overlay is for a browser tab
only, and in the app its triggers navigate to the server's viewer
instead. A link to another site, written content included, opens in the
phone's browser (`installed-app-links.js`). The `/files/…` link rule
(`partials/file_link.html.twig`, `UxConventionsTest`) stays: it is what
still serves a browser tab, where nothing is intercepted.

**Un document à lire depuis un formulaire s'ouvre par-dessus ce formulaire
dans l'application installée** (issue #1431). A link to one of this site's
own pages stays inside the installed window whatever `target="_blank"`
says, and replaces the form with no way back. A link marked
`data-document-reader="<titre du dialogue>"` — a real anchor, its
canonical address, `target="_blank" rel="noopener"` — is opened by
`document-reader.js` in the one shared dialog of `base.html.twig`
(`#document-reader`, `partials/modal.html.twig`, full-screen on a phone,
« Fermer et revenir », clear of the safe areas), only when the window is
the installed app (`display-mode: standalone` or `navigator.standalone`),
never by screen size. A browser tab is untouched: the new tab does the
job. The dialog shows the canonical page's own content — the element its
template marks `data-document-reader-content` (with
`data-document-reader-title`), fetched at the link's address, so the
rental conditions are the exact archived version the form holds. It is
parsed by DOMParser and stripped of scripts, forms, embeds, SVG/MathML,
styles, ids, namespaced attributes and event handlers before it enters
the page, and a link or image keeps its address only on an allowlist of
schemes (`http:`, `https:`, `mailto:`, `tel:`, `data:image/` for an
image), judged after the URL parser — the rule `Core\Security\HtmlSanitizer`
follows; a failure is said in the
dialog with « Réessayer » and « Ouvrir à part », never a navigation. A
link to this site inside the dialog — the notice's own « page de
préférences cookies », « Ouvrir à part » — goes to `window.open()` — through
`x-safari-` on an iPhone or iPad, where the installed application would
otherwise keep its own page in its one window (`document-viewer.js`'s
`browserAddress()` rule): followed in place it would replace the form
behind the dialog. The document is fetched with a timeout, and when the
network does not answer the reader reads the copy the service worker keeps
for offline reading — a `fetch()` is never a navigation, so the worker's
own offline fallback does not apply to it.
Reading is not agreeing: the click is cancelled before the `<label>` it
sits in can tick its box. The marked links are exactly the ticket's —
the booking request, the three sign-in modes, the public registration
form, the footer — and `DocumentReaderScopeTest` fails on any other until
the scope is decided.

**A photo taken on the spot is a tile, not a drop zone** (#989). Where a
manager photographs what is in front of them — an incident, a meter —
the photos are a row of 72 px square thumbnails ending with a dashed
« + Photo » square of the same size
(`modules/rental/views/management/_photo_tile.html.twig`). The tile opens
a two-choice menu, « Prendre une photo » (`capture="environment"`, the
rear camera) and « Choisir dans la galerie », both
`accept="image/jpeg,image/png,image/webp"` — no HEIC, so that iOS
converts the photo itself. Each photo is reduced in the browser
(`photo-reduce.js`: 2 400 px on the longest side, JPEG 0.85, the original
sent as it was on any failure — the server normalises anyway) and waits
as a thumbnail before the tile; its cross takes it back without a
question, since nothing has left the phone. An attached photo's cross is
a form of its own behind `data-confirm` (§7.5). The limit is said under
the row and held by the tile, which disappears once it is reached.
Thumbnails are the `thumb` derivative (`file_url(id, 'thumb')`), never a
photo embedded in the page. Without JavaScript the row's plain file field
is shown instead. The drop zone above stays the component for a document
picked from the phone's files.

### 7.10.1 Selection: the two components

The site has exactly two selection components, and §1.4 states the rule for
choosing between them. Neither hides anything — no `+N`, no client-side
fold, no post-render measurement — and both render every item server-side.

- `partials/select_bar.html.twig` — one full-width row opening a native
  `<details>` panel. The panel is `<details>` rather than an offcanvas
  precisely so it works with JavaScript off, which the offline pages need.
  `mode: 'multi'` dispatches `select-bar:change` (`detail: { selectedIds }`)
  and **never persists anything itself**; `window.SelectBar.setSelected()`
  reverts an optimistic toggle without re-dispatching.
- `partials/nav_rail.html.twig` — one scrollable row of Bootstrap
  `nav-underline` tabs (§7.6's sub-navigation entry).

Both take their touch height from `.tap-target` in `app.css`'s
`pointer: coarse` block (§7.2), never from an inline `min-height`. Colours
are Bootstrap semantic utilities only (§7.8) — the panel and the rail both
follow dark mode.

Three thin mapping layers are the reference implementations, and their
include signatures are the point: `section_picker`, `calendar_picker`
(both → select bar) and `page_picker` (→ nav rail). A layer's call sites
never change when the component underneath does. If you find yourself
editing a call site to accommodate a component change, the signature has
drifted and that is the bug.

### 7.11 Contextual help

One help button per page, always visible, at the right of the breadcrumb
bar (`partials/help_button.html.twig` — the bar shows at every width, so
this single placement covers mobile, desktop and installed PWA). When a
topic covers the page it opens the help panel
(`partials/help_panel.html.twig`: bottom sheet on mobile,
right-hand drawer at lg and up), whose content is server-rendered into
the page so it works offline; otherwise it links to `/aide`, which the
mobile offcanvas footer also links, next to connexion/déconnexion.
Topics are Markdown files in `docs/help/` (core) or `modules/<id>/help/`
(modules) — see ARCHITECTURE.md §8.64; a new end-user-facing page must be
covered by a topic, existing or new (AGENTS.md checklists), which
`tests/Core/Help/HelpMenuCoverageTest` enforces over every page the
application renders.

**La recherche d'abord, l'assistant ensuite** (ARCHITECTURE.md §8.87).
Le panneau s'ouvre toujours sur un champ de recherche, y compris sur une
page qu'aucun sujet ne couvre — une page sans sujet n'est plus un cul-de-sac
mais la porte d'entrée du corpus. Le classement se fait dans le navigateur,
sans réseau : la recherche répond hors ligne, à tous les rôles, et sans
fournisseur d'IA configuré.

« Demander à l'assistant » n'apparaît **que sous les résultats** de cette
recherche, jamais au-dessus et jamais à sa place, et seulement si le
connecteur est opérationnel et le rôle suffisant (`chief`). L'ordre est
la décision : on cherche une page dont on connaît un mot, et on demande à
l'assistant quand la recherche n'a pas répondu.

**Un seul champ par écran.** Le clic sur ce bouton **envoie** la question
déjà tapée, immédiatement. Le panneau n'a donc pas de champ à lui : celui
de la recherche est celui de la question, et le bouton est l'envoi. Deux
boîtes de saisie l'une sous l'autre sur le même écran — laquelle cherche,
laquelle demande ? — est ce qu'un lecteur ne peut pas démêler, et faire
appuyer sur un second bouton pour confirmer ce qu'on vient de demander
n'ajoute rien. Ce champ unique porte donc une croix pour le vider d'un
clic : effacer à la main une question longue est ce qui décourage d'en
poser une seconde.

**Une attente se voit.** Deux appels ont lieu côté serveur et le second
est le lent : la ligne « Je cherche dans l'aide… » porte un indicateur qui
tourne, sans quoi trois secondes de texte immobile se lisent comme un site
bloqué.

Deux surfaces pour une seule conversation : un état du panneau, et la
page `/aide/assistant` pour l'échange qui mérite plus de place qu'un
tiroir — c'est la seule des deux qui porte son propre champ, n'ayant pas
de recherche au-dessus. Même partiel, même endpoint, même session. Les
échanges sont annoncés pour ce qu'ils sont — « Vos échanges avec
l'assistant », et ils disparaissent à la déconnexion — sans quoi une pile
de questions et de réponses se lit comme quelque chose que la page a
décidé d'afficher. Les sujets que l'assistant a lus s'affichent en liens
sous sa réponse : elle se vérifie contre sa source.

**Le lien vers la page documentée.** Un sujet ouvert depuis `/aide` ou
depuis un résultat de recherche affiche « Aller sur la page « X » »
(`Core\Help\HelpPageLinkResolver`) — un lecteur qui lit comment faire
quelque chose veut ensuite aller le faire. Trois règles : seuls les
chemins `exact` d'un sujet donnent un lien (un motif ne désigne aucune
page précise) ; le rôle vérifié est celui de la **route cible**, pas
celui du sujet ; et la page sur laquelle on se trouve déjà est omise —
c'est le cas ordinaire dans le panneau.

Five categories, and a topic belongs in one of them unless there is a
reason it cannot: **Premiers pas**, **Espace membres**, **Espace
animateurs**, **Espace chefs d'U**, **Configuration**. They follow the
§7.1 lexicon and the menu labels; `/aide` presents them in that order.

**« Le saviez-vous ? » — la fenêtre d'astuces** (ARCHITECTURE.md §8.95).
Une modale Bootstrap (`partials/help_discovery_dialog.html.twig`), et non
le panneau d'aide : celui-ci est ouvert **par** la personne et cohabite
avec la lecture de la page, alors qu'une astuce doit se remarquer. Deux
comportements dans un même composant seraient une source de régression
permanente.

Une carte à la fois, et l'ordre à l'intérieur d'une carte est la décision :
**la question d'abord** (« Comment mettre le prénom de chacun dans un
e-mail groupé ? »), le titre du sujet ensuite, son résumé, puis « En savoir
plus ». C'est ce qui distingue une astuce d'une table des matières — le
titre « Publipostage » ne dit rien à qui ne connaît pas déjà le mot.

**Une carte se lit hors de sa page** (#1802). La carte est faite de trois
champs du sujet — la **première** `question:`, `title:` et `summary:` — et
rien d'autre : elle interrompt la visite d'une page sans rapport, et son
lecteur n'a vu ni la page du sujet, ni la carte précédente, ni l'article.
Une question parfaite dans le panneau d'aide de sa page (« Pourquoi le
numéro par défaut choisi n'est-il plus utilisé ? ») ne dit plus rien
ailleurs. Tout sujet qui peut être proposé (tout ce qui n'est pas
`discovery: off`) se relit donc à froid, et sa carte doit être :

- **en contexte** — le nom de la fonctionnalité, tel que l'interface
  l'écrit, figure dans la carte, de préférence dès la question
  (« Téléphone d'urgence : que se passe-t-il si… ? ») ou à défaut dans le
  titre. Jamais « le numéro », « ce réglage », « la liste » sans référent ;
- **autonome** — compréhensible par qui ne connaît pas la fonctionnalité ;
- **instructive** — le résumé répond, donne la capacité ou l'action en une
  ou deux phrases courtes. Un résumé qui annonce (« Quand…, et
  pourquoi… ») au lieu de dire est un défaut : « En savoir plus » apporte
  le détail, jamais le sujet ;
- **sans redite** — question, titre et résumé se complètent ;
- **pertinente** — un diagnostic de panne, une opération exceptionnelle ou
  un détail qu'on ne cherche qu'en consultant l'aide de la fonctionnalité
  passe en `discovery: off` : l'article reste lisible, il n'est simplement
  plus proposé. Un sujet d'administration n'est pas exclu pour autant :
  certains sont utiles à leur public ;
- **exacte et courte** — vocabulaire réel de l'écran, comportement
  actuel, lisible sur un téléphone.

Les trois champs servent aussi l'index, la recherche locale et
l'assistant : on reformule pour la carte sans retirer le vocabulaire de
recherche, qu'on déplace au besoin vers une autre ligne `question:`. Un
contrôle mécanique (`HelpDiscoveryInvariantsTest`) refuse ce qu'il sait
voir — trois champs qui se répètent, un résumé en forme de question —,
le reste relève de la relecture.

L'en-tête porte « Le saviez-vous ? » et le corps s'ouvre sur un indicateur
de position discret (« 2 / 5 »), en haut à droite : le squelette partagé
`partials/modal.html.twig` possède l'en-tête, et y toucher rouvrirait la
dérive que ce partiel existe pour empêcher.

Le pied enchaîne **« Suivant »** en bouton primaire — qui devient
**« Terminé »** sur la dernière carte, avec au-dessous « Voir d'autres
astuces » s'il reste des sujets éligibles — puis deux liens discrets,
**« Pas avant une semaine »** et **« Ne plus me proposer »**. Refuser doit
rester aussi simple que continuer, mais une astuce n'est pas un
consentement : ces deux-là sont des liens, pas des boutons de même poids
que « Suivant » (§1.7 ne s'applique qu'au bandeau cookies).

Rien n'est enveloppé dans un `<form>`, et cela se dit : une
`.modal-dialog-scrollable` dont le corps et le pied partagent un
formulaire pousse son pied hors de l'écran sur mobile, parce qu'un
`<form>` sans `overflow` ne rétrécit jamais. Ici il n'y a rien à
soumettre — la persistance est un `fetch`.

**Une seule fenêtre par passage.** L'application installée propose sa
fenêtre de bienvenue, « Bienvenue dans votre application ! » (§7.14) : ce
jour-là, aucune astuce. Tant que cette fenêtre est à l'écran la fenêtre d'astuces ne
s'ouvre pas et ne consomme rien, et une fois la question répondue le délai
ordinaire s'applique pour le reste de la journée. Deux modales l'une après
l'autre, c'est ce qui fait fermer les deux sans lire ni l'une ni l'autre.

**Quelle astuce, et quand — la clé `discovery`.** L'ordre dans lequel les
sujets sont proposés est **éditorial** et se déclare dans le sujet
lui-même, comme `role_min` et `paths` : écrire de l'aide ne touche jamais
au code. La valeur est **un nombre entier — le plus petit passe en
premier — ou `off`**. Le corpus n'en utilise que quatre, et le choix se
fait à la rédaction :

- **`discovery: 0`** — un seul sujet, `installer-application`, et c'est
  le seul endroit du corpus où l'ordre n'est pas une préférence mais un
  enchaînement : on montre comment installer l'application, la personne
  l'installe, et l'application lui propose alors une clé numérique et
  les notifications (§7.14). Cet enchaînement commence par cette astuce, donc elle ouvre
  la toute première fenêtre d'un compte — « quelque part parmi les
  vingt-quatre `1` » ne serait pas ouvrir. **Ne créez pas un second `0`** :
  à deux, c'est de nouveau la graine qui choisit lequel passe devant, et
  `HelpDiscoveryInvariantsTest` le refuse.
- **`discovery: 1`** — le sujet décrit une capacité qu'une personne peut
  ignorer et qui lui fait gagner du temps. C'est la première carte qu'on
  lui montrera. Exemples du corpus : `presences-feuille`, `publipostage`,
  `camps-encoder`, `mes-paiements`, `reinscription`,
  `attestations-couverture`, `points-attention`.
- **`discovery: 2`** — le défaut : utile, mais on le trouve en arrivant
  sur la page. **Ne l'écrivez pas.** L'absence de clé vaut 2, et cent
  vingt lignes `discovery: 2` seraient du bruit dans chaque fichier pour
  aucune information ; le test refuse la valeur écrite en toutes lettres.
- **`discovery: 3`** — vrai mais périphérique : un cas particulier, ou la
  variante d'un sujet déjà étiqueté 1 — `presences-anime` à côté de
  `presences-feuille`, `camps-modifier` à côté de `camps-encoder`.
- **`discovery: off`** — hygiène de compte, obligation légale, opération
  technique : ça ne se découvre pas, ça se consulte au moment voulu. Au
  minimum `cookies`, `donnees-personnelles`, `se-connecter`,
  `mon-compte`, `reinitialisation`, `installation-serveur`,
  `sauvegardes`, `mises-a-jour`.

**Une astuce pour une partie seulement d'un rôle — la clé `audience`**
(#1813). `role_min` ne sait pas dire « les gestionnaires d'un bien loué » :
n'importe quel membre peut en être nommé un, donc les sujets de gestion des
locations sont `identified`, et proposés en astuce ils atteindraient chaque
parent pour un espace qu'il n'a pas. Un sujet peut alors écrire
`audience: rental.asset_manager` : il n'est **proposé** qu'aux comptes que
le module désigne — ici, ceux qui voient « Gérer mes locations ». La clé ne
restreint que les astuces : l'article reste lisible, cherchable et dans
l'index pour tout son rôle. Elle ne remplace donc pas une bonne carte :
une carte ciblée se lit tout autant hors de sa page. Une audience
qu'aucun module activé ne déclare rend le sujet non proposé, avec une
erreur de chargement visible ; `audience` avec `discovery: off` est refusé.

**Les quatre valeurs ci-dessus sont une convention du corpus, pas une
limite du format.** La clé accepte n'importe quel entier — 15 s'intercale
entre 3 et le reste, 900 relègue — précisément pour qu'un arbitrage
éditorial nouveau ne demande pas de renuméroter cent trente fichiers ni
d'ajouter un cas dans le code. Servez-vous-en quand un sujet doit
réellement passer avant ou après un autre, jamais pour graduer finement
ce que 1, 2 et 3 disent déjà : quatre valeurs se tiennent en tête, vingt
ne se tiennent plus et le corpus cesse d'être relisible.

**Une vingtaine de `1` au total, pas davantage.** Leur intérêt est d'être
les premières cartes, ce que cinquante sujets prioritaires ne permettent
plus. La contrainte du bas est l'autre moitié de la même règle :
`tests/Core/Help/HelpDiscoveryInvariantsTest` exige **au moins trois
sujets en priorité 1 à chaque plancher de rôle** — sans quoi un animé
n'ouvrirait que sur des cartes de priorité 2 et le tri éditorial ne lui
servirait à rien — et tient aussi le plafond. Six planchers, une
vingtaine de sujets : quatre chacun.

**Charte rédactionnelle** — enforced mechanically where possible by
`tests/Core/Help/HelpInvariantsTest.php`, by review otherwise:

- Vouvoiement, phrases courtes, voix active. Le ton d'un collègue qui
  explique, jamais d'un manuel.
- Vocabulaire du §7.1 : **animé**, **animateur**, **chef d'unité**,
  **Staff d'Unité**. Jamais « chef » seul, jamais « utilisateur ».
- On décrit ce que la personne contrôle et ce qui se passe à l'écran.
  Jamais un nom de classe, de table, de route ou de réglage technique.
- ~400 mots par sujet maximum. Au-delà, c'est deux sujets.
- Les sections commencent à `##` (le titre du sujet est déjà le `<h1>`
  de la page) ; jamais de `#` seul.
- Pas de capture d'écran en v1 : elles périment à chaque évolution de
  l'UI et alourdissent l'artefact. Le rendu supporte les images
  (`/assets/` uniquement) pour le jour où un écran est réellement
  inexplicable en mots.
- Un encadré d'avertissement (`> `) par sujet au maximum, réservé à ce
  qui est irréversible ou contre-intuitif.
- Pas de lien externe, sauf vers le site de la fédération
  (lesscouts.be).
- Pas de lien vers une autre page du site non plus : le rendu ne
  reconnaît que les URL absolues `http(s)://`, et un `[texte](/aide/x)`
  s'afficherait tel quel. Un sujet renvoie vers un autre sujet par
  `related`, et nomme une page par son libellé (« la page Maintenance »),
  jamais par sa route.
- Le rendu ne connaît ni tableau, ni bloc de code, ni liste imbriquée :
  titres `##`, paragraphes, listes à puces, listes numérotées, gras,
  italique, `code` en ligne, un encadré `> `, et une image `/assets/`.

**Le champ `question:`** — répétable, 2 à 4 par sujet, exigé par
`HelpInvariantsTest`. Une seule source qui alimente à la fois le
classement de la recherche locale et le catalogue que voit l'assistant :
une question bien écrite améliore les deux d'un coup, et aucun des deux
ne peut diverger de l'autre.

- Formulées **comme un animateur les taperait**, pas comme un sommaire.
  « Comment prévenir tous les parents d'une section ? », jamais « Envoi
  d'e-mails groupés ».
- Elles portent le vocabulaire réel des gens, y compris quand il diffère
  du titre : c'est tout l'intérêt du champ. Un sujet « Publipostage »
  gagne « Comment envoyer un mail personnalisé depuis un fichier
  Excel ? ».
- Jamais deux fois la même question dans le corpus. Deux sujets qui
  revendiquent la même question sont une ambiguïté réelle, qui perdrait
  autant la recherche locale que le modèle.
- **Si l'on n'arrive pas à en formuler deux vraies, le sujet décrit un
  écran au lieu de documenter une tâche : il se réécrit, il ne
  s'enrichit pas.** C'est un diagnostic, pas une formalité.

**Réviser un sujet existant.** Ce qui précède dit comment *écrire* ;
ceci dit comment *réviser*, et vaut pour toute reprise du corpus.

- Ouvrir les vues Twig et le contrôleur de la page couverte. Un sujet se
  révise en regardant l'écran réel, jamais de mémoire.
- Vérifier chaque libellé cité dans le corps. Un libellé absent des
  templates est une dérive à corriger, pas une formulation à conserver —
  `tests/Core/Help/HelpLabelDriftTest` relit l'interface et le vérifie,
  avec une liste d'exceptions courte et justifiée sujet par sujet.
- Vérifier que le `role_min` du sujet correspond au plancher réel de la
  route qu'il couvre.
- Un sujet documente une **tâche**, pas un écran. On n'énumère pas les
  champs d'un formulaire ; on explique ce qu'on cherche à obtenir et ce
  qui peut mal tourner. Première phrase : à quoi sert cette page, en une
  ligne, pour quelqu'un qui vient d'arriver dessus. Puis le déroulé.
  L'avertissement en dernier.
- Ne pas documenter l'évident. Un bouton « Enregistrer » ne mérite pas de
  phrase ; on écrit ce qu'on ne devine pas : préconditions, effets de
  bord, ordre des opérations.
- **Corriger ce qui est faux, compléter ce qui manque, ne pas réécrire ce
  qui est correct.** Une révision qui reformule tout devient irrelisable,
  et personne ne peut plus dire ce qui a changé.

### 7.12 Rich text

The « lien » button in every rich-text toolbar goes through
`window.ScoutMagicRichText.insertLink()`
(`public/assets/js/rich-text-link.js`). Five toolbars used to implement it
separately, so none of them ever fixed the three things it gets right: the
selection survives the dialog (a modal takes focus, and a contenteditable
that loses focus loses its range), a bare host becomes `https://…` rather
than a relative link that 404s, and a `javascript:` URL is refused with a
reason rather than silently stripped later by the server-side sanitiser.

**The link dialog asks for the text as well as the address** (issue
#840): « Texte du lien » above « Adresse du lien », built with
`ScoutMagicConfirm.form()` rather than a dialog of its own. The text
starts as the selection. Kept as it is, the selection itself is wrapped
(`createLink`), so whatever bold or italics it carried stays. Changed,
the new text replaces the selection as a link built from nodes. Left
empty, the address is shown, as it always was. The magic wand
(`bi-magic`) beside the text asks `POST /api/lien/libelle` for a
proposal: the page's `og:title`, then its `<title>`, then the file name
the address ends with. When there is none, a line under the field says
so and asks for the text. Only `http(s)` addresses are looked up: a
`mailto:` or a path on this site has no page to read, and the dialog says
that without making a request. The server side is
`Core\Http\LinkLabelResolver` (SECURITY.md §17: the one scraper, and a
budget per account).

**The toolbar is the same module's, for the same reason**
(`wireToolbar()`). A toolbar is wired by calling
`wireToolbar(root, surface)` — never by a script's own `[data-command]`
loop. Three of them existed, and what they disagreed about was a bug a
visitor could see (issue #306): one passed no `formatBlock` argument, so
its H2/H3/« Paragraphe » buttons did nothing at all; and two selected the
same buttons of the same shared modal, so in configuration mode every
toggle was applied and undone in one click. `wireToolbar()` is idempotent
per button, which is what makes the second impossible to reintroduce.

**A save route answers with the string it stored.** The third half of that
issue was the editors repainting the page with their own copy of what they
had just sent, while `Core\Security\HtmlSanitizer` had already pruned it
on the way in: a heading stayed on screen until the next page load, then
vanished. So `/api/editable-content`, `/api/rich-text-content`,
`/config/rgpd/save` (which stores the policy's draft, issue #1756) and
`/config/emails/{id}/corps` each return what they kept, and the editors
paint that.

**There is deliberately no sanitiser in the browser.** A first cut of that
fix put one there — an allowlist mirroring the PHP one, so the editor
could show what the server was going to keep. It was wrong twice over: a
second copy of a security-relevant list, guessing at the real one; and it
meant parsing untrusted markup in the visitor's own page, which CodeQL
flagged as an XSS sink and was right to, since the safety of the whole
thing rested on a hand-rolled sanitiser nothing could verify. Asking the
server what it kept costs one field in a response that was already being
made.

**One look, one HTML: the canonical form** (issue #844). Every generic
toolbar offers the same gestures, so the HTML they can mean is a closed
grammar — `p`, `h2`, `h3`, `ul`/`ol` > `li`; inside them `a[href]` >
`strong` > `em` > `u` > text, and `br` — always nested in that order,
never styled. `canonicalFragment()` and `canonicalHtml()` rebuild any HTML
into it, and three moments go through them: a **paste** (`wireSurface()`,
which every `wireToolbar()` call installs), **opening** a stored text, and
the HTML an editor **sends or posts**. A pasted
`<span style="font-weight:700">` and the Bold button's `<b>` therefore both
leave as `<strong>`; before, the first reached the server as a span, lost
its style there, and the formatting changed on save. It does not run after
each toolbar command: rewriting the live DOM under the caret would lose the
selection and the browser's own undo history. The news editor adds `img` to
the grammar (`{ images: true }`); a rich-text form field turns pasted
`{{ keyword }}` text into chips before it lands (`decorate`). A text being
**reopened or saved again** is canonicalised with `{ stored: true }`: what
the sanitiser accepted and no button makes — `img`, `h4`, `blockquote`, a
link's `target`, `rel` and `title` — survives, so saving an untouched text never changes it. Only a paste is
held to the toolbar's own gestures.

This is not the client-side sanitiser the paragraph above refuses. **The
clipboard's HTML is never read as a string**: parsing it here, even in an
inert `DOMParser` document, is a cross-site scripting sink by CodeQL's
reading, and an open CodeQL alert blocks the release. The browser parses it,
with its own paste sanitiser, into a hidden contenteditable next to the
surface — the « paste bin » of the established editors — and only the
resulting nodes are read. (`canonicalFragment()` parses strings only for
the editor's own HTML: a stored text the server already sanitised, or what
the editor is about to send.) It writes nothing but elements it creates
itself and text nodes, and copies no attribute but an href or image src that
passed the scheme allowlist. Security stays where
it was: `HtmlSanitizer` cleans every string the server receives, and it is
not widened to match. `tests/fixtures/rich-text/canonical-paste.json` is
the contract both sides read — Vitest holds that a paste becomes the
canonical HTML, PHPUnit that the sanitiser keeps it byte for byte.

**Images inside rich text are bounded once, by `.rich-text`.** Everything
written through a rich-text editor is stored as HTML and printed with
`|raw`, and nothing in this site's CSS or in Bootstrap constrains an
`<img>` in it — `.img-fluid` is opt-in and no editor here adds it. A
4000px photo pasted into a news article therefore came out at 4000px and
pushed the page sideways. Every rich-text container carries `.rich-text`
(a news article's body, `editable()` and `rich_text_field`, the help
pages, the RGPD page, a rental's conditions, a camp's note); `app.css`
gives `.rich-text img` `max-width: 100%; height: auto`, and from 992px up
caps it at **420px** — the same value `components.css` caps a group's
media grid at, because an image slightly too small is a much smaller
problem than one too large. `editable()` wraps its own output
(`Core\View\TwigFactory`) so a new call site gets the rule without
knowing it exists. **The bodies of RECEIVED emails are deliberately
excluded** (the rentals and camps modules): that HTML arrives with its own
hard-coded widths and the rule would degrade a rendering nobody here
controls. `tests/Core/View/RichTextImageRuleTest.php` holds both halves.

### 7.13 Saving: a button, or on change

Two shapes, and which one a control gets is not a preference:

- **One independent control** — a switch, a select, a checkbox in a
  repeated row — saves **on change**, with a `ScoutMagicToast` confirming
  it. No button. That is how the notification preferences, the module
  toggles, the backup frequency, the SOS default number, the passage and
  départs rows, and each calendar's « Vu par » / « Modifié par » already
  work.
- **A group of fields that only means anything together** — the event
  defaults (title + hours + place), a reminder's switch + delay, any real
  form — gets one « Enregistrer » button and saves as a unit. Saving
  half of a coherent set on each keystroke is not autosave, it is a
  half-applied form.

An autosaving page **says so**, once, near the controls: « L'enregistrement
est automatique — il n'y a pas de bouton "Enregistrer". » A visitor cannot
tell the two shapes apart by looking, and someone who assumes the other
one either loses their change or hunts for a button that does not exist.

### 7.14 « Bienvenue dans votre application ! »

La fenêtre que l'application **installée** propose après une connexion,
une fois les obligations passées — le bandeau cookies répondu, le prénom
et le nom donnés (ARCHITECTURE.md §8.111, #1810). Le moment est la
décision : la personne vient de choisir de garder ce site sur son
téléphone, et c'est le seul instant où ces questions vont de soi. Un mois
plus tard, ce sont des interruptions.

**Une fenêtre, deux propositions indépendantes**, chacune une section
avec son icône, sa phrase et son bouton primaire : **« Connexion
simplifiée »** (`bi-fingerprint`, « Configurer une clé numérique », avec
le champ facultatif « Nom de cette clé ») et **« Notifications push »**
(`bi-bell`, « Activer les notifications »). Deux fenêtres l'une après
l'autre, c'est ce qui fait fermer les deux sans lire ni l'une ni l'autre ;
une seule fenêtre où chaque action est indépendante, c'est ce qui permet
d'en faire une et pas l'autre. Configurer la clé ne vaut ni accord ni
refus des notifications, et inversement.

**Seules les propositions possibles apparaissent** — absentes, jamais
grisées. Le serveur n'envoie que celles que le compte peut recevoir (pas
de clé encore, une connexion de moins de dix minutes ; le push configuré
sur le site) ; le navigateur retire celles que l'appareil ne sait pas
faire (pas de WebAuthn, une autorisation de notifications déjà décidée).
S'il n'en reste aucune, la fenêtre ne s'ouvre pas.

Le pied, en colonne comme celui des astuces (§7.11) : **« Plus tard — je
les configurerai depuis « Mon compte » »** en lien discret, précédé d'une
phrase qui en dit la portée (« vaut pour votre compte … sur aucun
appareil »). Le libellé porte la destination, et ce n'est pas une
précaution de style : ce refus est définitif pour ce qui n'a pas été
configuré, et un simple « Plus tard » se lirait comme un report. La croix,
Échap et un clic sur le fond disent la même chose et sont enregistrés de
même. Quand plus rien ne reste à configurer, « Plus tard » et sa phrase
s'effacent au profit d'un seul **« Terminé »**.

Chaque action garde ses propres états, dans sa section : la réussite en
vert (« C'est fait »), et la proposition réussie ne se repropose pas ;
l'annulation de la demande de l'appareil en avertissement, avec le bouton
toujours là pour réessayer ; un refus de l'appareil pour les
notifications en avertissement, parce que rien n'est cassé — seuls les
réglages du navigateur peuvent revenir dessus ; une connexion devenue
trop ancienne pour ajouter une clé, expliquée sans renvoyer vers la page
de connexion (la clé reviendra à la prochaine connexion) ; une vraie
erreur en rouge. Ni une erreur technique ni un refus de l'appareil ne
sont enregistrés comme un « Plus tard ».

### 7.15 A step marked by clicking its disc

A workflow step that only a person can declare done (the human steps of
« Année scoute », `admin/scout_year/_step.html.twig`) is marked by its
**numbered disc and nothing else**: no checkbox beside it, no « Marquer
comme faite » / « Remettre à faire » button. One click marks the step,
one click on the green disc puts it back.

- The disc is a `<button type="submit">` (`.step-disc-button` around the
  `.step-circle`) in a form of its own, so it works without JavaScript.
  It carries `aria-pressed` (the step's state) and an `aria-label` /
  `title` naming the **effect** of the click — « Cliquer pour marquer comme
  faite », « Étape faite — cliquer pour la remettre à faire » — never just
  the number it shows.
- **No confirmation.** The gesture is undone by the same gesture
  (§7.5, « What does not »); a dialog on it would teach the reader to
  dismiss the ones that matter.
- The request states the wanted state (`done: true|false`), never
  « toggle », so a double click or a second tab can only restate it.
  While it runs the disc is disabled and marked busy; on failure a toast
  `error` says nothing changed and the disc keeps its state.
- A disc the site decides (an observed step) is a picture, not a button:
  drawn with a dotted ring (`.step-circle--observed`), with no control.

The rental journey's discs (`modules/rental/views/management/
_journey_steps.html.twig`) predate this rule and ask first, because there
a tick stops the site from checking the step ever again; that is the
exception, and the reason is written there.

### 7.16 « Bien démarrer dans votre unité »

La carte de la page d'accueil qui rassemble les réglages qu'un parent
arrivant ne sait pas forcément exister (ARCHITECTURE.md §8.131, #1812) :
installer l'application, configurer une clé numérique, activer les
notifications, abonner son agenda, ajouter une adresse e-mail familiale.
**Des raccourcis, jamais un assistant** : chaque ligne mène à l'écran qui
le fait déjà (« Mon compte », le bloc d'abonnement du calendrier, la fiche
de l'animé, l'aide à l'installation), et la carte n'ouvre rien d'elle-même.
Ce n'est pas une seconde fenêtre de bienvenue (§7.14), et elle ne passe
qu'après les obligations — bandeau cookies répondu, prénom et nom donnés.

**Sa place** : sous le bandeau de l'accueil (paiements, activité des
groupes, annonce), jamais à sa place ni dans son ordre — la carte n'est
pas un quatrième bandeau, c'est une `card` à part entière, **sous la photo
d'accueil et au-dessus du texte de bienvenue** (#1829) : la photo reste ce qui
présente l'unité en premier. Titre `h5`, une phrase d'introduction en
`small`, puis une ligne par étape : icône, intitulé en gras, une phrase
qui dit à quoi ça sert, et l'action en `btn-sm` cible tactile
(`tap-target`).

**Seules les étapes utiles apparaissent** — absentes, jamais grisées, et
sans progression chiffrée : une étape inutile ne compte pas. Le serveur
retire ce que le compte a déjà (une clé) ou a refusé dans la fenêtre de
bienvenue (« Plus tard » sur la clé ou les notifications vaut ici aussi) ;
le navigateur retire ce que l'appareil ne sait pas faire. Installer ne se
propose ni dans l'application déjà ouverte, ni là où rien ne permet de
l'affirmer : avec l'invite du navigateur quand il en annonce une
(« Installer », qui ne s'ouvre qu'au clic), ou avec l'aide pas à pas sur
iPhone, où l'installation est manuelle. La carte se masque seule quand il
ne reste aucune ligne.

**Deux étapes seulement se marquent** : l'abonnement au calendrier et
l'adresse familiale, les deux dont le site ne peut pas voir la fin —
copier un lien ne prouve pas qu'un agenda s'est abonné. **« C'est fait »**
et **« Pas utile »** en `btn-link`, à côté de l'action, retirent l'étape de
la même façon ; aucun ne demande de confirmation, c'est un choix
d'affichage. Plusieurs animés : un bouton par fiche, au prénom
(« Fiche de Léa ») ; un seul : « Ouvrir la fiche ».

**« Ne plus afficher »**, en pied de carte, en lien discret : la carte
disparaît pour le compte, sur tous ses appareils. Les réglages restent
dans « Mon compte », le calendrier et les fiches. **« Revoir les astuces »**
(« Mon compte ») la rend, avec les étapes marquées « C'est fait » ou « Pas
utile » : un seul bouton pour les astuces et la carte, offert dès que l'une
des deux a quelque chose à rendre (#1829). Il ne défait aucun réglage réel et
ne rouvre pas la fenêtre de bienvenue.
