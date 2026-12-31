# Functional specifications

## 1. Context

Belgian scout units in the "Les Scouts" federation manage their members through Desk (federation web platform). This website complements Desk by providing a public-facing and member-facing site for the unit, generated primarily from the Desk CSV export. The same codebase is reusable across units — all unit-specific content is configurable.

### 1.1 Modules, and where each one is specified

Everything beyond the core site is a module (`modules/<id>/`, ARCHITECTURE.md §7). Each one has a section of its own here; the pages a module adds are also listed, per menu, in §4. This table is the index, and it is meant to stay exhaustive — a module without a section in this document is a gap in the document, not a module without a specification.

| Module | Name in the interface | Specified in |
|---|---|---|
| `attestations` | Attestations | §41 |
| `banner` | Bannière | §36 |
| `calendar` | Calendrier | §27 |
| `camps` | Camps | §26 |
| `covoiturage` | Covoiturage | §45 |
| `data_migration` | Migration de données | §49 |
| `documents` | Documents | §46 |
| `fees` | Cotisations | §31 |
| `finance` | Finances | §28, §30, §48 |
| `gallery` | Photos et vidéos | §33 |
| `groups` | Discussions | §20 |
| `inbound_mail` | Courrier entrant | §23 |
| `leadership` | Encadrement | §25 |
| `llm_connector` | Intelligence artificielle | §39 |
| `mass_mail` | Envoi de mails | §24, §29 |
| `member_stats` | Statistiques | §35 |
| `news` | Actualités | §32, §29 |
| `official_documents` | Documents officiels | §44 |
| `presences` | Présences | §43 |
| `registration` | Inscriptions | §17, §18, §19 |
| `rental` | Locations | §22 |
| `retro` | Rétrospectives | §37 |
| `social` | Réseaux sociaux | §47 |
| `sos_staff` | Téléphone d'urgence | §38 |
| `support_dashboard` | Tableau de bord support | §21.3 |
| `test_tools` | Outils de test | §40 |
| `trombinoscope` | Trombinoscope | §34 |
| `usage_stats` | Fréquentation | §42 |

Two of them never exist on a unit's installation: `test_tools` (reference and development installations only) and `support_dashboard` (the statistics receiver only). Both declare that in their manifest — see §21.3 and §40.

## 2. Users and roles

### 2.1 Role hierarchy

| Role | Level | Typical Desk functions | Site access |
|---|---|---|---|
| Public | 0 | — | Public pages only |
| Identified | 1 | All registered members, parents | Member pages, module pages |
| Intendant | 2 | Intendant functions | Partial chief area |
| Chief | 3 | Animateurs | Full chief area |
| Admin | 4 | Chef d'unité | + admin area |
| Superadmin | 5 | Designated site administrators | + Configuration |

"Admin" is displayed as "Chef d'Unité" throughout the UI (e.g. Correspondances Desk's function role picker) — it is never labeled "Admin" to an end user. "Superadmin" is the true top-level site administrator role and has no distinct UI label.

### 2.2 Identity model

- A person is identified by an **email address**.
- One email can be associated with multiple members (e.g. parent email linked to their children).
- Effective role = highest role among all members linked to the email for the current scout year.
- Mapping between Desk functions and site roles is configurable by admins.

### 2.3 Authentication

Three methods, all resolving to the same email:

**Magic link** (default, always available): enter email → receive link → click to confirm (can be on another device). Login page polls for confirmation. Token: single-use, 15-minute expiry.

**Confirming a link is not logging in.** The session is created in the window that ASKED for the link, and only there; the browser the link happened to be opened in stays anonymous and is told where its session is. A link arrives by email and an email is read wherever it is convenient — a shared tablet, a work laptop, somebody else's webmail, a corporate scanner following links automatically — and none of those should end up holding a session for the address. Opening the link in the very window that asked for it (request on a phone, open the mail app on the same phone) does sign that window in: it was going to collect that session anyway.

**Password**: enter email + password. Available only if user has configured a password.

**Passkey (WebAuthn)**: one-tap with biometrics or security key. No email field (discoverable credentials). Multiple keys per account.

### 2.4 An account carries a first and a last name, and both are mandatory

`user_accounts.first_name` / `last_name` used to be optional, and most rows
carry neither: the setup wizard collects an e-mail address and nothing else, and
`Core\Import\DeskImportService` creates one account per member e-mail without
ever writing a name onto it. They are mandatory now, in the application rather
than in the schema — the columns stay nullable, because the rows that predate
the rule have nothing to be migrated from.

An identified session missing either name is answered with an **interstitial
screen** (`/account/complete-profile`) instead of the page it asked for, and
goes no further until both are filled in. « Mon compte » enforces the same rule
from the other side: saving with either field empty is refused rather than
stored as NULL. Existing accounts therefore meet the screen at their next
connection, once, and never again.

Three properties of the block, each of them a way it could be got wrong:

- **Every identified account, whatever its role.** No exemption for a chef
  d'unité or a superadmin — the first account of every installation has no name
  by construction, so an exemption would mean the rule never applies to the one
  person who administers the site.
- **Logging out is always possible**, and it is the only way out. A validation
  that will not let go locks somebody out of their own site.
- **A public route is never intercepted.** The block applies to a session, not
  to a visitor: the RGPD page, the cookie preferences, the web manifest and the
  unit's icons — which the screen itself loads — keep answering. The verdict is
  read from the route's own declared `role_min`, so a route added later is
  covered without anybody listing it.
- **Nothing optional is offered on top of it.** « Le saviez-vous ? » (§8.95 of
  ARCHITECTURE.md) and the installed application's welcome dialog (digital key
  and notifications) are not shown to an account that has not given its name, on the
  screen or on any public page it can still reach: their answer is a request to
  `/api/...`, which the block turns into a redirect to the form, so every
  button — « Ne plus me proposer » included — would fail with « Votre choix n'a
  pas pu être enregistré ». Withholding them records nothing on the person's
  behalf (no tip marked seen, no delay, no decision on the welcome dialog); both come
  back, as usual, once the profile is complete.

Why it matters beyond tidiness: the name is what the site proposes as the
signatory of the official documents a parent prints (§44), so a blank one there
is a blank line on a form the federation expects signed.

**The connection by magic link confirms on one device and signs in another**
(§2.3), so the screen appears on the device that CARRIES the session, never on
the one that opened the link.

## 3. Menus

Five main menus, visibility by role:

### 3.1 Notre unité (public)
Public pages.

### 3.2 Espace membres (identified)
**Dynamic entries** (one per member linked to email, named by totem/prénom, section subtitle; if the `registration` module is active, one more per registration request linked to the same email, for as long as that request stays visible there — see §17) + separator + **static entries** from active modules.

### 3.3 Espace animateurs (intendant / chief)
Filtered by role — intendants see only `role_min: intendant` pages, chiefs see all.

### 3.4 Espace chefs d'U (admin)
Administrative tools.

### 3.5 Configuration (superadmin)
Site-wide settings, modules, functions, and the free-text pages the unit
writes itself (§4.5).

### 3.6 Navigation
- **Mobile**: hamburger (left), unit name (right). Offcanvas from left. User card, accordion sub-menus, login/logout. Every sub-page entry starts with an icon, in the same box the per-member entries use for their avatar, so all the labels in a menu line up.
- **Desktop**: horizontal bar, user at right. A menu opens a mega-menu panel under the bar — titled columns (at most four) of text rows, each with its icon; per-member entries keep their avatar and section. Click to open, click/Escape/outside press to close, never hover. No permanent sub-menu row.
- **Breadcrumb**: visible at every width, on desktop as much as on mobile — with no permanent sub-menu row, it is what states the current page's ancestry.

### 3.7 How a person is shown

One shared component draws a person everywhere the site shows one — the member entries in the menu, the connected person in the header and menu, the author of a message in a discussion group, "Mon compte": a circle holding **their photo if one is known, their initials otherwise**.

Two photos, never mixed. A **member's** photo belongs to a scout year and is the one on their member page. A **login's** photo is set from "Mon compte", belongs to the person rather than to a year, and is what appears next to their name and their messages. It is optional (initials otherwise), only its owner can set or remove it — an administrator cannot, from anywhere — it is visible only to identified visitors, and removing it deletes the file.

### 3.8 How a phone number is shown

Every phone number the site shows — a member page, a staff list, a camp, a booking, a carpool — is written in **international form, Belgian numbers included** (`+32 472 54 67 71`), whatever way it was typed. The stored value is never changed. A leading « 00 » reads as « + », a « (0) » after the country code is dropped, and the country code is read to its full length (`+352` is Luxembourg, not `+35`). A field holding something other than one number — two numbers, or a number with a note such as « après 18h » — is shown exactly as typed, with no action offered: the site does not guess which number to dial.

On a **touch screen**, the number is the one target of its cell, and tapping it opens a sheet at the bottom of the screen: **Appeler, SMS, WhatsApp, Signal, Copier le numéro**, in that order. Each opens the matching application on that number; a phone without WhatsApp or Signal lands on that service's own explanation page. A **Belgian landline** (anything but `+32 4[5-9]…` on nine digits) is offered the call and the copy only, and the sheet says why; a foreign number is offered everything, since nothing tells its landlines from its mobiles. On a **screen without touch**, the number is plain text followed by a « Copier » button. Without JavaScript, the number is a plain call link.

The sheet never shows a number the page itself would not: who sees which number is decided by each page, exactly as before. Numbers in e-mails stay plain text. The help topic « Appeler ou écrire à un contact depuis son numéro » describes it for users; ARCHITECTURE.md §8.124 says how it is built.

## 4. Core pages

### 4.1 Notre unité

| Page | Content |
|---|---|
| Accueil | Editable text and photos (configuration mode). Three optional module blocks, each absent when its module is disabled: one randomly drawn banner (banner module, §36), a column of the most recent **public** articles (news module, §32) and, for an identified visitor with unread groups, a summary of what happened in their groups since they last looked (groups module, §20) |
| Contact | Editable text; Staff d'U section's group photo and name/totem roster; Les Scouts federation logo (links to lesscouts.be) with its own editable text |
| Sections | Generated from Desk import; each card shows the section's staff photo, its designated "responsable" name, email, and a small editable text block |
| RGPD | Content set via the RGPD configuration page (§4.5): default reference text, admin-edited custom text, or AI-generated text. Links to the cookie preferences page for the cookie list (no longer embedded inline). |
| Calendrier (module) | Public activity calendar (month/week view); read-only ICS subscription feeds. Accepts `?section={id}` to preselect that section's calendar (used by the member page's own link, §4.2). |
| Actualités (module) | Public news article list/detail, each with an optional registration form (fields, capacity, payment) |
| Inscriptions (module) | Public form to request a spot for a child (open/closed by the admin, optionally on a schedule), with an optional availability display by birth year; a tracking link/page for the family (minimal view by token — one link per request, generated at filing, never renewed, valid 18 months by default, §17.3 —, full view once identified and linked); see §17 for the staff side |
| Documents (module documents) | The documents the unit shares — rules, equipment list, forms — in the order the Staff d'U set, each with its type, size and date and a download button. Filtered by the reader: a visitor sees the public ones, a member what is meant for them, and the page tells a signed-in reader how many it keeps back — an anonymous one is invited to sign in instead. See §46 |

### 4.2 Espace membres

| Page | Content |
|---|---|
| {Member display name} × N | One page per linked member — for the linked accounts alone, no role opening it otherwise (issue #2207) — two-column layout (same grid/stacking as Accueil, §4.1). Header: photo (replaceable by the member themselves outside configuration mode), display name, section, scout year. Right column: branch card (federation logo + link, per the member's age branch). Left column, in order: section name/email; section responsable (full legal name + postal address); badges assigned within the section; Staff d'U "Référent {section}" badge holders; next upcoming section event and links to Trombinoscope/Calendrier filtered on that section (both optional modules); the member's own functions this year; recent mass-mail communications with a "view as sent" detail page (module, optional); private documents — the member's own, those of the site's current scout year and the two before it whatever year of the page is shown, newest first, each labelled with its scout year (issue #1094; older ones are kept and the Staff d'Unité reads every year from the admin member sheet, §41.7); photo galleries linked to the member's sections this scout year (module, optional); **their own formation level** — the level reached, in French, and nothing else: no milestones and no next step, because the path stopped being a single queue once Pi-days and the Woodbadge got boxes of their own, and the tracking belongs on Espace chefs d'U > Formations (module `leadership`, optional, and self-only: a chief on somebody else's page never sees it); known contact emails (self-service: add/delete/resend verification/reactivate); all personal info from Desk with a mandatory note that it can't be edited here. Chiefs can adjust a member's scout year offset (+1/0/-1) when age-vs-section mismatch requires it. |
| {Member email detail} | One page per mass-mail communication meant for the member — one per list communication, one per mail-merge row (§8, §24) — reachable from the member's own page and from the « Nouvel email » notification: subject, section, sent date, full body as actually sent; « Non envoyée » when nothing could leave for them. Like the member's page, it opens only for an account linked to that member, whatever its role — a chef d'unité works from `/admin/members/{id}` (§4.4) — and it says nothing of the other members the communication was meant for |
| Réinscription {année cible} (module registration) | One card per animé the account is linked to — animés only, so a parent who is also an animateur gets no card for themselves — asking whether the child comes back next scout year. **No member id in the URL**: the children come from the signed-in address, and a save re-derives that same list, so a forged request naming somebody else's child is refused. A card asks only what there is to choose: a child who stays in their section, or who moves into a branch with a single visible section, gets a sentence and a free comment; a child moving into a branch with several gets the preferred section (« Peu importe » included), the « avec qui » fields, then the comment. A departure asks only for an optional reason. **All the children are on one form with one button** (« Enregistrer mes réponses », issue #2153): only the answers this family changed are written, in one transaction (the journal records, as before, the departure box moving); each card remembers what it was drawn with, so an untouched card never overwrites what another guardian saved meanwhile, and a card edited on both sides is reported instead of replaced; a child left blank stays « Sans réponse » and the confirmation names them; a child with something typed but no answer chosen, or a text past its limit, writes nothing at all and the page comes back with everything typed and the error on that card. One child in the request that the address may not answer for refuses the whole submission. The « avec qui » fields are plain text with **no autocompletion, no validation and no feedback of any kind** — the form behaves identically whether or not a name matches somebody, which is what keeps one family from learning who the other families' children are. A family may change their answer as often as they like while the campaign is open. See §18.5 |
| Les animateurs (module trombinoscope) | Every section's chief/chief-d'unité staff, grouped by section, with the section's designated "responsable" highlighted, each animateur's own contact details (behind the module's single setting) and each section's own address. Accepts `?section={id}` to preselect a section (also used by the member page's own link above). Carries a « Télécharger le PDF » action producing the printable version (§34). |
| Photos (module gallery) | Photo/video albums (identified: view; chief: manage — see §4.3). Opening a media fills the screen; **one control** offers to save it at the best quality the site keeps of it. Each file is named after the photo's own name plus its media id — so two photos two phones both called `IMG_1234` are saved as two files rather than one overwriting the other — and the whole album's ZIP names its entries exactly the same way. |
| Absences (module presences) | Shown only to an account linked to at least one animé. For each child, the next two meetings of their section, grouped by meeting: excuse the child (« Absent (excusé) ») and leave a word for the staff, both saved as they are touched, within the deadlines the unit set. A search finds later meetings by meeting, child or section. The staff's own pointing and comment are never shown here — see §43.8 |
| Covoiturage (module covoiturage) | The carpools the staff organised for upcoming outings, and on each one the cars offered for the way there and back: offer seats, ask for seats for the members linked to the account, accept or refuse the requests on one's own car. Personal phone numbers only reach the other party of a request: the requester's from the moment it is made, the driver's once it is accepted — see §45 |
| Discussions (module groups) | Private discussion groups the caller belongs to, most recently active first, plus an Archives tab for past-year ones. A group page is a feed: pinned posts, then posts newest-activity-first, each with up to four photos/videos, an optional link preview, one level of replies, and six fixed reactions. Members report; moderators restore or delete. See §20. |
| Notifications | Notification centre: list of received notifications (read/unread state, mark read individually or all at once), notification preferences (channel selection per type, quiet hours for push), push subscription management. Unread count shown in header badge. |

### 4.3 Espace animateurs

| Page | Role | Content |
|---|---|---|
| Staffs | intendant | SectionPicker + staff info per section (chief/chief-d'unité only — animés are not shown), the section's responsable first (the trombinoscope's flag, for the year on screen) and the others alphabetical; alphabetical alone when nobody is designated or the module is off. Section's staff group photo, editable in configuration mode (one per scout year, falls back to the most recent earlier year). Badges assignable to staff (chief only, see Core\Badge). Section documents (an animateur of that section only, see §15.2): add/reorder/delete/update PDF attachments per section and scout year (e.g. planning, camp info sheets), displayed both on the Staffs page and the member page. Section name/email are configured from Correspondances Desk (§4.5), not here. |
| Animés de la section | intendant | `/chefs/membres`: per section, its animateurs, intendants and animés with their contacts (§ issue #1116 for who sees them) and year-over-year movement badges; Excel export and PDF roll-call sheet. Each section's animateurs open on its responsable (the trombinoscope's flag, for the year on screen — #1336, the Staffs rule) and the others are alphabetical; intendants and animés are alphabetical. The roll-call sheet keeps the screen's order; the Excel export keeps every section in one alphabetical run (it has no animateurs list to open, and it is the order a mail merge or a sort relies on). |
| Finances (module) | intendant | Bank statement import, receivables, receipts, movements, outils (§30). `intendant` opens the module; which **accounts** it opens is narrower — see §28. |
| Statistiques (module) | chief | Member statistics |
| Calendrier (module) | chief | Chiefs' calendar view (month grid, event edit) |
| Camps (module) | chief | Camp sites and the stays made there. Search over places (name, address, postal code, city); "À venir" and "Lieux" lists; a collapsed map of the places that have coordinates. A place sheet shows its stays, the rating of its most recent RATED stay (never an average), an optional AI summary, and — for a chef d'unité only — merge and archive. A stay carries its sections, price, participant count, contacts, links, documents, photos, a free-text note, a review and its own change history. A "Courrier des camps" screen lists what the module attached to a stay, what it proposes attaching, and — on a mailbox declared dedicated to camps — everything else that mailbox holds; a message that concerns no stay can be set aside from that list, reversibly, without being deleted and without escaping the retention. |
| Envoi de mails (module) | chief | Mass email to selected members/sections across one or more scout years; a mail-merge mode sending one personalized email per row of an uploaded Excel file (see §24); when the Inscriptions module is also active, an extra predefined, non-editable "Inscriptions {année cible}" list is available (see §18.3) |
| Rédiger les actualités (module news) | chief | Article list with each one's visibility, editor (rich text, mandatory summary and image, form builder, A4 poster with QR code, optional AI keywords/summary), responses and their payment state, Excel export and « Écrire aux répondants » — see §32. An article belongs to its author: only they and the Staff d'U may edit it |
| Médias sociaux (module social) | chief | The one composer everything the unit publishes outside goes through — an album, an article, or a communication written from nothing: one image (from the gallery, always blurred, or uploaded), a title written on it, a text — published on the unit's Facebook Page, Instagram account and discussion groups, and « Ce qui est parti », every publication destination by destination with its retry — see §47.6 and §47.7. « Partager » on an album or an article opens it prefilled. A communication belongs to its author: only they and the Staff d'U may change or publish it |
| Rétrospectives (module) | intendant | Create/manage post-activity retrospective boards (§37) |
| Gérer les photos (module gallery) | chief | Manage photo/video albums |
| Départs de l'unité (module registration) | chief | Mark which of this year's animés won't be back next scout year, per section — see §18.1 |
| Prévisions d'effectifs (module registration) | chief | Read-only projected headcount for next scout year, per section and unit-wide — see §19.1 |
| Présences (module) | chief | Qui était là, réunion par réunion : une feuille par évènement de calendrier de section, quatre états par animé, un commentaire chiffré, et le registre annuel de la section. **Une seule entrée de menu** côté staff — tout le reste du module s'atteint depuis cette page ; la page « Absences » des familles est dans l'Espace membres (§4.2). Voir §43 |
| Organiser les covoiturages (module covoiturage) | chief | Create a carpool for an outing — one or several calendar events, or a section — its place and dates, then follow who rides in which car; editing and deleting stay open to the creator, the staffs of the sections concerned and the Staff d'U — see §45 |

### 4.4 Espace chefs d'U

| Page | Role | Content |
|---|---|---|
| Import Desk | admin | CSV upload/import for current scout year. Year selection. Function mapping status. |
| Journal | admin | Searchable event log. |
| Année scoute | admin | The whole scout-year transition, as a workflow of three phases and fourteen steps (§16.3): preparing next year with the staffs, encoding it into Desk, then updating the site. The order is advice, not a gate; steps are either observed by the site or ticked off by hand, per target year. Steps belonging to a disabled module are absent. Displays effective year, public year, staff year, member/section counts. Public year activation is manual-only and available year-round; a non-blocking warning appears when the current public year is past its end date. When the Inscriptions module is active: the final step is refused server-side while any registration request is still pending/accepted (any target year); the staff-year step shows the same count as a non-blocking warning — see §19.2. |
| Badges | admin | Transversal roles, e.g. Infirmier/Trésorier, plus one auto-generated "Référent {section}" badge per visible section, assignable only to Staff d'U members — add/rename/activate/deactivate; default badges and badges already assigned can only be deactivated, never deleted. Lived in Configuration at superadmin; a chief d'unité manages them now, from « Configuration », one page of the Badges rail (`/admin/badges/configuration`). The old `/config/badges` address redirects there. The rail's first tab, named after the year (`/admin/badges`), lists who wears which badge this year — grouped by badge, only the badges worn, a deactivated badge still worn kept and marked, each person with that year's section and function and a link to their sheet; read only. The second tab, named after the year before (`/admin/badges/annee-precedente`), shows the same for the closed year, with no action at all, and is there even when that year has nothing to show. Assigning a badge to a person stays on Staffs. See ARCHITECTURE.md §8.11 |
| Membres | admin | Member search (name/email/phone), with a membership filter (**actifs** by default, inactifs, tous) and an on-demand widening to every past scout year. Results are grouped by person. Excel export of all results or of a checked selection, in the canonical member-export format — reusable as-is as a mail-merge audience (§24). A result opens **the member's own page**, `/admin/members/{id}` (below). |
| Bannière (module) | admin | Homepage banner messages: rich text, minimum viewer role, active/inactive, delete. One of them is drawn at random on every homepage load — the list's own order is for the administrator's convenience and decides nothing on screen (§36) |
| Gérer le téléphone d'urgence (module sos_staff) | admin | On-call duty roster (month grid), default forwarding number, live redirect status, scheduled redirection list |
| Rétrospectives — Config (module) | admin | The rules common to every board: minimum role to create one and to close one, the defaults a new board starts from (word length, vote budget, refresh interval) and the automatic AI moderation mode. Each board then keeps its own settings — see §37 |
| Formulaire d'inscription (module registration) | admin | See §17 — request management in four sub-pages: Tableau de bord (four figures, capacity-verification table), Demandes (year selector, request list with filter/search/export, "non clôturées" encart with bulk refuse/withdraw), Gabarits, Réglages (opening and recurring schedule, year code, capacities — age brackets are read-only, federation-fixed, shared with the Statistiques module), and a per-request fiche (status transitions, section prévue, tarif, internal notes, acceptance/refusal emails, « Lier à un membre Desk ») |
| Passages de branche (module registration) | admin | Split arriving families and promoted animés between sections ahead of next scout year — see §18.2. Chef d'unité only (not a per-section chief), since spreading arrivals across sections needs the whole unit at once |
| Encadrement (module leadership) | admin | Three lists of people to contact, read out of the Desk import — training paths, age-related legal deadlines, steward registrations. See §25 |
| Biens à louer (module rental) | admin | Which assets exist and who runs each one — creating an asset, its general description, its managers, archiving it, and the accounting account its money is expected on. Everything that is a property of one asset is set in that asset's own managed space instead. See §22 |
| Attestations (module attestations) | admin | Découper le PDF d'attestations reçu de la fédération et déposer l'attestation de chaque membre sur sa page. Un lot = un fichier déposé, avec son année scoute, sa catégorie et son libellé. Écran de vérification avant publication, envoi aux familles en pièce jointe, écran de couverture (qui n'a pas encore reçu la sienne) et reprise complète d'un lot. Voir §41 |
| Cotisations (module fees) | admin | Checking what the federation bills against the unit's own roster: the season's snapshot, tariff accuracy per household, and the report of an imported invoice. See §31 |
| Listes de diffusion (module mass_mail) | admin | Qui l'unité écrit : les listes par défaut (une par section, « Membres actifs », « Animateurs uniquement » et « Anciens »), en lecture seule, et les **listes personnalisées**, chacune sur sa propre page (`/admin/listes-de-diffusion/{id}`, fil d'Ariane « Listes de diffusion / {nom} »). La page des listes ne modifie rien : une carte par liste personnalisée — nom, description, « 2 groupes de membres · 1 groupe de contacts », « ≈ N destinataires » pour l'année scoute effective — mène à sa page et garde l'activation et la suppression ; « Nouvelle liste » demande un nom et une description, puis ouvre la page de la liste créée. Une liste personnalisée est une suite de **blocs** additionnés, sans exclusion, sans ordre et sans limite de nombre, de deux sortes. Le **groupe de membres** croise trois critères — fonctions, sections et badges — en ET entre les axes et en OU à l'intérieur de chacun, un axe laissé vide (« Peu importe ») ne restreignant rien ; il exige **au moins un choix**, à l'écran comme au serveur, n'a pas de nom (une phrase sous les sélecteurs énonce la combinaison) et un compteur en direct dit combien de membres il atteint pour l'année scoute effective ; « les animateurs **ou** le trésorier » s'écrit donc en deux groupes. Le **groupe de contacts** porte un nom et des personnes extérieures — la commune, le curé, le propriétaire d'un terrain de camp, un ancien — tenues **uniquement par fichier Excel** : export de trois colonnes (`Nom`, `Adresse`, `Désinscrit` en lecture seule), « Télécharger un modèle vide », et fichier corrigé qui **remplace** les contacts du groupe, colonnes reconnues par leur en-tête. Le fichier est analysé dès qu'il est choisi et l'aperçu chiffré s'affiche (ajoutés, retirés, inchangés, doublons, lignes refusées), mais **rien n'est écrit avant « Enregistrer »**, qui applique ensemble le nom et le fichier ; « Annuler » abandonne les deux, et le fichier déposé est supprimé dès l'analyse. Aucune adresse ne s'ajoute, ne se corrige ni ne se retire à l'unité : on modifie une ligne du fichier. Une liste vaut l'**union de ses blocs, dédoublonnée sur l'adresse** ; une liste sans bloc est valide et ne désigne personne. Sa page affiche le total pour l'année effective, la ventilation membres / contacts, les blocs rangés par sorte (une ligne cliquable qui rouvre le dialogue du bloc, et sa corbeille) et « Voir les destinataires » — la liste résolue comme l'envoi la résout, pour une des années qu'un e-mail peut viser, chaque ligne nommant le ou les blocs qui l'apportent. Retirer un bloc demande une confirmation qui dit ce qu'il désignait, que les e-mails déjà envoyés ne changent pas et qu'aucun e-mail n'est envoyé. À l'envoi, **les années choisies s'appliquent aux groupes de membres ; les groupes de contacts sont toujours inclus**, et la page d'un e-mail le dit sous les cases d'années quand la liste choisie contient des contacts. Une désinscription vaut pour toute l'unité — tous les groupes de contacts à la fois — et survit à tout fichier comme au retrait d'un groupe. Dans un groupe, la ligne du contact reste visible, grisée et définitivement exclue des envois quand un fichier remplace le précédent, et un fichier ne la réabonne jamais ; le retrait du groupe supprime ses lignes, mais pas la désinscription. Nom et adresse d'un contact sont chiffrés au repos, et un plafond réglable (« Contacts par groupe (maximum) », 2000 par défaut) borne chaque groupe. La liste « Anciens » est **calculée à la volée** — ni table, ni jonction, ni tâche planifiée : est un ancien celui qui a été actif lors d'une année scoute passée, ne l'est plus cette année, apparaît dans au moins `former_members_min_scout_years` années scoutes distinctes (2 par défaut, le seuil étant en années parce que `member_years` est un instantané annuel) et est parti depuis moins de `former_members_max_years_since_departure` années scoutes (10 par défaut, `0` levant la borne). Elle est la seule à exiger `unit_mail_consent`, chaque ancien y étant joint à l'adresse de **sa** dernière année active — d'où l'absence de choix d'année à l'envoi — et sa description nomme la plus ancienne année importée, avant laquelle le site ne connaît personne. Une liste déjà utilisée par un e-mail se désactive, jamais ne se supprime. C'est un chef d'unité qui décide à qui l'unité écrit, d'où le plancher `admin` ; la page vivait dans Configuration au plancher `superadmin`. La cadence d'envoi n'est pas ici : elle appartient au fournisseur qui l'impose, et s'édite dans la section « Avancé » de sa fiche, sous Configuration > Courrier sortant. Voir §24 |
| Courrier reçu (module inbound_mail) | admin | L'archive des messages relevés dans les boîtes de l'unité, **y compris ceux qu'aucun module n'a reconnus** — c'est ici qu'on les oriente à la main, et ce qui reste sans rattachement disparaît à la rétention. Un seul rôle répond de cette archive, d'où l'absence de toute seconde route à un plancher plus bas. Les filtres ne portent que sur les métadonnées — boîte, message associé ou non, automatique ou non : **rien n'y cherche dans le contenu**, un index en clair de tout ce qu'on écrit à l'unité étant ce qui transforme une archive avec rétention en archive sans. Les boîtes elles-mêmes se déclarent dans Configuration > Courrier entrant. Voir §23 |
| Documents (module documents) | admin | What the public « Documents » page shows: add a document (title, description, visibility, file), edit it — a new file included — reorder by drag and drop, delete. Each row shows the stable address to share and, folded away, the past versions only the Staff d'U can still open. See §46 |
| Réinscriptions (module registration) | admin | The campaign that asks the families of this year's animés whether the child comes back (§18.5): its recurring MM-JJ window, the two reminder delays, a manual switch that forces the state either way, the current state with the planned close date, and a manual « relancer les familles sans réponse » button — unavailable on a closed campaign, since reminding somebody to fill in a form they can no longer fill in is worse than not reminding them. The tracking is **counts only** — answers received out of total, départs annoncés, sans réponse — never a list: a list here would be a list of children whose parents have said they are leaving, sitting on a configuration screen. Individual decisions belong to « Départs de l'unité » and « Passages de branche ». |

#### The page of one member (`/admin/members/{id}`)

`/admin/members/{id}`, `role_min: admin` — the consolidated view of what the site knows about one person, and the page a search result opens.

It used to render below the search results, as `?member={id}` appended to the query. A route with an identifier is what this codebase does everywhere a person carries this much detail (`/config/inscriptions/demandes/{id}`, `/members/{id}`), and it is what makes the address shareable: `?member=42` bolted onto a search dragged the `q=` along, so a link pasted to a colleague replayed an unrelated search. On a phone the alternative — a dialog holding all of this — would have been a page in less good: no back button, trapped scrolling, and a form that closes when you tap beside it.

**The Desk half is read-only** and keeps its padlock: name, first name, birth date, sex, totem, section, function, address, e-mail as a `mailto:` link, both phone numbers as `tel:` links, disability, supplementary insurance. The member's secondary e-mail addresses are shown here too, **in reading only** — they are strict self-service (ARCHITECTURE.md §8.27), so the page offers no control at all rather than one the server would refuse.

**The four site actions are four cards.** The old « Données du site » heading was dropped: once the page grew, everything past the Desk half is site data.

1. **Année dans la branche** — the −1 / 0 / +1 group and the branch-year pill, recoloured on change. The action itself stays `role_min: chief`, unchanged, and is not aligned onto the page's own `admin` floor.
2. **Départ** — the "leaving next year" box and its optional 1000-character comment, available for **any member found by search, staff included**.
3. **Voir le site à sa place** — the temporary member addition (ARCHITECTURE.md §8.42). This one changes **the reader's session**, not the member, and says so with a « Votre session » label in its header and the full explanation in its body, the last sentence included: *« Aucune modification n'est enregistrée : le retrait ou la déconnexion annule tout. »* Without it nobody dares click. No other visual treatment — the card is identical to its neighbours.
4. **Ajouter à mes contacts** — the member's contact card (ARCHITECTURE.md §8.115), offered as a QR code to scan and as a `text/vcard` file to download, **both at once and with no device detection**. The dialog states in one sentence what the card holds and for which scout year, and promises nothing about what happens afterwards: `UID` and `REV` help a client recognise the same person, some honour them and others file a second entry, so no wording may suggest the card updates itself in an address book. The card carries the full name (never the totem alone), the unit and section, the year's function, every known e-mail address, both telephone numbers **unlabelled** — the screen says « Tél. parent 1 / 2 », the card says nothing, deliberately — every postal address, the portrait (file only, never the QR code) and the history of functions year by year, capped at five years in the QR code and complete in the file. It carries **none** of the disability, supplementary insurance, sex, birth date, Desk identifier, patrol, formation level or communication consents; the disability is health data and is the one this page puts one line away from the telephone numbers. **This button exists on this page only** — not on the trombinoscope, where it would give every identified member a way to collect the staff's contact details one by one. Every card produced is journaled with the member's identifier and nothing else.

**The core blocks** the page adds: the member's photo, the badges of the scout year, the year's functions, and the **parcours dans l'unité** — every section the person has been in, year by year, read from the membership periods keyed on the persistent member identity so the history survives the years that produced it.

**Les notes internes.** Dated staff notes about the person, each carrying its author and its date — the only free text the site holds about a member. It exists because `registration_requests.internal_notes_encrypted` covers the *request* and stops the day it is accepted: nothing covered the person afterwards.

Deliberately **dated entries and not one field**. A registration request lives a few weeks; a member stays ten years and passes through several staffs. A single field overwrites — the 2026 Baladins chief would silently replace what the Louveteaux chief wrote in 2023, and nobody would know anything had gone.

**Any reader may edit or delete any entry**, not only its author: everyone who can read these is a chef d'unité, so restricting a delete buys nothing and costs something real — a note written on the wrong person has to be able to disappear, or somebody works around it by appending « ignorer la note ci-dessus ». The author and the date stay on screen; an edited entry says so.

Where it lives *is* the decision. On this page, at `role_min: admin`, so **only the Staff d'Unité and the superadmin reach it** and the router's guard is the whole guarantee — there is no per-section compartmenting to apply. The cost is accepted: a chef de section who wants to write something down about one of their own animés has nowhere to do it.

**It is never visible to the member or their parents** — not on their page, not in an export meant for them, not as a mail-merge field. The admin export of `/admin/members` never gains this column either, although all its readers are chefs d'unité: an exported file leaves the site's protections, travels by e-mail, lands in a shared folder and outlives whoever produced it.

**Les paiements.** Ce que la personne doit encore, et — repliés, jamais mêlés — ceux qui sont clos. Les deux viennent du module Cotisations/Finance ; sans lui, le bloc n'existe pas. Ce qui appelle une action est en haut, seul : y mêler l'historique noierait les une ou deux lignes qui demandent quelque chose.

Pas de QR ni d'IBAN ici, contrairement à la page du membre : un chef d'unité regarde **où en est** un paiement, il ne le fait pas à la place de la famille. Une ligne close porte son issue — payé, abandonné, ou **trop-perçu remboursé**, dit précisément parce que « remboursé » laisserait croire que tout est reparti. La liste close est plafonnée aux plus récentes, et **le dit** : une liste tronquée en silence se lit comme une liste complète. L'historique complet reste dans le module Finance, qui est fait pour ça.

**La demande d'inscription d'origine**, quand il y en a une : une ligne, un lien vers la demande, et où elle a abouti. Jamais une copie de son contenu — la demande garde sa page, et en recopier trois champs créerait un second endroit à tenir en phase avec Desk. Les deux pages sont `admin`, donc quiconque voit le lien peut l'ouvrir.

**N'avoir ni créance ni demande d'origine est le cas courant**, pas une anomalie : rien ne s'affiche, plutôt qu'un bloc vide annonçant « aucune donnée ».

**Le parcours**, en trois blocs alimentés par des modules. Le **parcours de formation** — les paliers et l'étape suivante, ici visibles du Staff d'Unité : « Espace admin > Formations » porte déjà exactement le même plancher, donc rien n'y apparaît qu'un lecteur ne puisse ouvrir à un menu de distance. C'est le seul endroit où le parcours est dessiné : la page de l'animé, elle, n'affiche que son niveau (§4.2). Les **camps** où sa section est partie, du plus récent au plus ancien. Et les **groupes de discussion** auxquels la personne appartient, les ouverts d'abord, avec la mention « Animateur » quand elle en anime un.

**Les camps sont une déduction, et la page ne prétend pas le contraire.** Rien n'enregistre les participants d'un camp un par un : ce sont des **sections** qui partent. Une ligne apparaît donc quand la section de la personne est partie une année où elle en faisait partie. C'est ce que le site sait ; une liste de participants serait inventée.

**Les groupes, c'est l'appartenance et rien d'autre** : aucun message, aucune réponse, aucun décompte. Un chef d'unité a besoin de savoir par quels groupes la personne est joignable ; ce que les gens s'écrivent n'est pas un fait à résumer sur une page de staff.

**A member's private documents ARE on this page**, all scout years together, each openable and resendable by e-mail — this reverses what this paragraph used to say, and the guarantee behind it (no chief and no admin bypass on `files.owner_member_id`) was withdrawn deliberately: see §41.7 for the reasoning and the three bounds, and ARCHITECTURE.md §8.3 for the mechanism. **One thing is still never on this page**: a **writable** secondary-address control, for the reason above.

**Searching, and who it proposes.** The repository never filtered on `is_active` and the result has always carried the flag — what was missing was a way to narrow. The filter is **actifs** by default (what is wanted nine times out of ten), with *inactifs* and *tous* one tap away, and it travels with the query so a submit keeps it. The row is unchanged otherwise: the export checkbox, the initials pill, the totem after the first name, the section and function, and the status badge whose exact words stay « inscrit » / « non inscrit », never « actif ». **The two exports coexist** — the whole search, and the checked selection — and are never merged; both follow the filter the screen is showing.

**Widening to the past years is an explicit act.** A search loads and decrypts a whole scout year in PHP — there is no blind index on names, so nothing can be filtered in SQL. At a few hundred members that is fine; across five years it is five times the AES work, on every keystroke. So it is a button carrying the query already typed, never a pre-ticked box and never fired on typing. **Results are grouped by person**, on `members.id` — the persistent identity, never on a name, since two children can share one — and a person found in several years is one line carrying the years they were found in. Someone present only in a past year is marked as a former member, and has no checkbox: the canonical member export is one scout year's columns, and they have no row in this one.

**A former member's page opens.** The old "belongs to the effective scout year, or 404" check is deliberately relaxed — it would refuse exactly the people the widened search exists to find. What replaces it: the `member_years` row must exist. **The page then always shows the member's last known year, and says which** — not the year the search matched. Somebody looking up a former member wants their most recent contact details, and without the year being stated a chef d'unité reads them as current and phones a number that stopped working years ago. A link carrying an older year's identifier normalises onto the latest one.

### 4.5 Configuration

All pages in this menu require the `superadmin` role — Maintenance included since issue #619, its POSTs and `/api/` routes as much as its pages (it was `admin`, reachable by address from outside the menu; ARCHITECTURE.md §3/§8.15).

| Page | Content |
|---|---|
| Configuration générale | Module registry + configuration mode toggle. Badges moved to Espace chefs d'U > Badges (§4.4). |
| Pages de texte | The unit's own free-text pages (ARCHITECTURE.md §8.116): a menu name, a page title, the menu section and — where that section has columns — which column. **The section is the access level**: a page filed under « Notre unité » is public, one under Configuration is read by superadmins only, and there is deliberately no separate permission field, since two settings for one question end with the forgotten one deciding. The address is derived from the title at creation and **frozen** afterwards, so a link shared the same afternoon survives a typo being fixed. The list orders the menu entries by drag and drop, its toggle hides a page — hidden means **no route at all**, so its address answers exactly as an address that never existed — and its bin deletes the page together with its text, with no archived-but-kept state. The creation button reads « Créer et ouvrir »: it saves, switches the session into configuration mode and lands on the page, because a page that has just been created empty has exactly one sensible next step. The text itself is written on the page, with the site's ordinary editing mechanism, never in this screen. Creation, deletion, activation and deactivation are journaled with the page's identifier and nothing else. |
| Correspondances Desk | A box at the top of the page names what the site **currently** cannot match to anything it knows — an unqualified function, or a branch the code sorts last. It is the site's present state and not a record of the last import: a function created months ago and never qualified is still listed, because it is still unresolved — with what the site did instead, how many records are affected, and where to fix each one; it disappears by itself once everything is resolved, and says that the labels are also reported to the maintainer when the daily report is enabled. Map Desk functions to site roles; rename sections, set section email, and toggle section visibility across the site. Per age branch: federation logo (uploaded, falls back to a shipped default per canonical branch, else nothing) and explanation link (defaults to the Les Scouts federation page), shown on the member page's branch card (§4.2). |
| Paramètres | Key-value settings grouped by module, edit via dialog. |
| Actions planifiées | Scheduled actions list with status. |
| Configuration RGPD | Choose the RGPD page's content mode: default reference text, custom rich text, or AI-generated from an admin-provided prompt (requires an AI connector module to be enabled). Auto-saved on every mode/content change; each mode tracks its own last real content-change date/time (UTC), never "today" on every view. |
| Maintenance | Seven sub-pages sharing one rail (issue #619): Santé de l'hébergement (the landing page, `/config/maintenance`: one line per host dependency — cron, ffmpeg/ffprobe, archive encryption, libsodium, GD, the IMAP client's extensions, PHP, database, `storage/` — with its state, what stops working without it and what to ask the host; disk space stays on Configuration › Stockage), Pare-feu (#2108: the application firewall's mode — désactivé, observation, actif —, the figures of the last seven days, the sources held back with their reason, tier and end, lifted by one button, and the list of the addresses and IPv4/IPv6 blocks never held back; Santé de l'hébergement carries one line about it, information only and never a problem), Mise à jour, Sauvegarde manuelle, Sauvegarde automatique, Sauvegardes récentes (with the restore), Réinitialisation — each block moved as it was. Backups (on-demand + automatic, database-only/config-only/full, encrypted). **No archive carries the content of a declared storage location** — the gallery included — because a location has a lifecycle of its own; the page says so where the scope is chosen, and a full reset leaves those folders alone for the same reason (ARCHITECTURE.md §8.109). Plus the **portable backup**, the one archive that carries the site's encryption keys and can therefore be restored onto a *different* installation, kept one at a time and meant to be downloaded then deleted; update from GitHub releases (check/install with automatic rollback on failure); restoring a backup (from this server with no password to type, or an uploaded archive — a portable one included, with its passphrase) and the reset actions (settings to defaults, full reinstall) — each destructive action requires typing an exact confirmation word; and the **off-site destination**, chosen from the storage locations the site has declared so backups do not sleep on the server they protect — a Google Drive folder is declared like any other destination, in Configuration > Stockage, and this page only says which one the archives go to. |
| E-mails | Inventory of every automatic e-mail the site sends, grouped by origin (core first, then each module that declares one), with its state — par défaut, personnalisé, or non modifiable. Each rewordable e-mail has its own page: subject (one line of plain text), body (the shared rich-text editor), the list of the variables it accepts as insertion buttons, a preview filled in with example values, a « m'envoyer un test » button (through the configured delivery path, sandbox included, at most one send per 30 seconds per account), and a « revenir au gabarit par défaut » action that deletes the customisation so the e-mail follows the shipped template's improvements again. The four authentication e-mails (lien de connexion, réinitialisation du mot de passe, confirmation d'adresse) are listed for completeness but carry no editor: a broken login e-mail locks everyone out, including whoever broke it, so a POST naming one is refused with a 403 and a `security` journal entry whatever it came from. The site header, footer and the unit's name belong to the frame and are never customisable. |
| Support | Everything on this page is a box **collapsed by default** except the one that matters first — « Signaler un problème » — because a page whose every block is open is a page nobody reads to the end. Usage-statistics switch, with the plain-language explanation of what is reported and an explicit statement that the report is **not** anonymous (it carries the instance URL). A « envoyer un rapport de test maintenant » button that transmits one report immediately and shows the answer. The destination is deliberately **not** on this page, in any form: it is a project-level fact, not a unit-level choice. Read-only state of the last successful and last failed/skipped send, **inside** the usage-statistics box rather than beside it: it is the state of that switch and belongs with it. Exact JSON preview of what would be sent, collapsed by default, shown whether reporting is on or off. Diagnostic support package: generate on demand (background task, progress indicator, then a download link), and the warning about what an archive can contain. One package is kept at a time, encrypted at rest, superadmin-only, purged after 7 days, never transmitted automatically. **A « Signaler un problème » card**: the direct link to the repository's issues page, the page's only primary button, shown even when the sending form is unavailable — bugs and requests are all reported there, publicly, and **no support address appears anywhere on the page**. **An « Envoyer des informations techniques » form**, for the evidence a public repository cannot carry: a category from the receiver's own closed list, a free-text description, and a contact address pre-filled with the signed-in superadmin's own — plus, stated before the send and not after, exactly what travels with it (the installation identifier, the site version, the PHP version, and nothing else). Sending never switches the daily report on; where a unit refused it, it stays refused and the form says so. After a send the page shows the **reference** to quote in the GitHub issue, and the **five last submissions** stay listed, each collapsed by default; the local status is « Envoyé » — there is no other status, no thread and no later interrogation of the server: the answer comes on the issue. A server that cannot be reached leaves **no local trace of a ticket and the administrator's text on screen**, so they can retry without retyping it. **A « Tester l'acheminement des e-mails » card**: one button that sends a diagnostic probe carrying a correlation key and no personal data, one run an hour with the reopening time said rather than a button greyed out for no stated reason, and the key of the last run so it can be quoted in a signalement. The result is read by the support, not here. No "next scheduled send". |
| Synchronisation des contacts | Le coupe-circuit du site pour la synchronisation des carnets d'adresses, et la liste de **tous** les appareils autorisés, tous comptes confondus, avec leur propriétaire, leur dernière synchronisation et une révocation sur chacun. Une fonctionnalité qui réplique des données personnelles sur des téléphones personnels doit avoir les deux : un interrupteur qui arrête tout d'un coup sans traquer les identifiants un par un, et une vue qui répond à « qui synchronise ? ». Couper n'efface rien — les copies déjà descendues restent sur les appareils, et la page le dit. Un appareil enregistré et jamais synchronisé est signalé comme tel : c'est un identifiant valide qui traîne. `role_min: superadmin` (ARCHITECTURE.md §8.117). |
| Outils de test (module) | Present **only** on the ScoutMagic reference installation and on local development installations — the module declares `"visible_when": ["reference_installation", "local_installation"]` and is filtered out of module discovery everywhere else. Index of the available tools; today one: the **bac à sable e-mail**. Armed, no e-mail leaves the server — each message is assembled by the real mailing library, DKIM signature included, then stored here. The page carries the switch, its state in plain French, and — only when armed — the one exception the capture admits, as a checkbox: laisser partir les liens de connexion, so the site stays usable while everything else is captured (those messages are filed here too, marked « Remis au destinataire »). List of captured messages (objet, destinataire, date, taille, pièces jointes, badge DKIM, badge « Remis » le cas échéant) with search on the subject, on the recipient's exact address, and an opt-in bounded search inside the message bodies; pagination. Detail page in five tabs: aperçu HTML (rendered in a sandboxed frame), texte brut, en-têtes, source MIME, pièces jointes — plus a `.eml` download. Retention by count (500 by default, daily purge) and a danger-zone action to empty the sandbox behind a typed confirmation word. `superadmin` only. |
| Supervision (module support_dashboard) | Present **only** on the ScoutMagic installation acting as statistics receiver — the module declares `"visible_when": ["statistics_receiver"]` and is filtered out of module discovery everywhere else. Table of the installations reporting in, with filters, free search, sort and pagination; five indicator cards and two current-state charts, all recomputed on the filtered set; a detail dialog carrying every metric, who registered the installation's domain (asked of the registry from the daily report, since a site cannot report that about itself) and the exact raw JSON of the last accepted report; XLSX export of the filtered set; manual deletion behind a confirmation; a monthly-history chart independent of all of the above; and a « Correspondances » screen listing the Desk values no installation's code recognises, derived from the reports held and announced once per value (§8.51ter). `superadmin` only. |
| Fréquentation (module usage_stats) | Deux questions et rien d'autre : **« le site sert-il ? »** — combien de comptes se sont connectés ce mois-ci, rapporté au nombre de comptes existants — et **« qu'est-ce qui sert ? »** — quelles pages et quels modules sont ouverts, et surtout lesquels ne le sont jamais, ce qui est ce qui permet de décider qu'on désactive un module que personne n'ouvre. Aucun suivi nominatif, aucun cookie, aucune adresse IP. Voir §42 |
| Finances (module) | Accounts, categories, categorization rules, danger zone. An account's section is what ties it to a treasurer (§28), so leaving it empty makes the account the unit's own. |
| Photos (module gallery) | Quatre onglets. **Général** : albums externes autorisés, nombre maximum de médias par album, et l'**emplacement des nouveaux albums** — le libellé compte, il s'applique aux albums créés à partir de ce moment et les albums existants ne bougent pas. **Photos** et **Vidéos** : les limites de taille, de dimension et de durée. **Albums** : la migration d'un album d'un emplacement vers un autre, en arrière-plan, les albums délégués — ceux qu'un autre module possède — listés avec les autres parce qu'ils occupent une place réelle et n'apparaissent nulle part ailleurs. Les emplacements eux-mêmes se déclarent dans Configuration > Stockage et non ici. |
| Calendrier (module) | Default view, supplementary calendars, ICS feed links. Each calendar carries **two** independent settings, one per question: « Vu par » (qui voit le calendrier) and « Modifié par » (qui y écrit). « Modifié par : ses animateurs » keeps a section calendar in the hands of that section's staff; « Modifié par : les chefs d'unité » leaves it visible to everyone who may see it while only the chefs d'unité change its events — an arrangement the single visibility setting could not express. Narrowing the audience to the chefs d'unité raises the write setting with it. |
| Stockage | Où ce site écrit ses fichiers, et ce qu'il y a dessus. **Tableau de bord** : ce qui ne va pas d'abord — un emplacement en erreur est énoncé avec sa conséquence (« les galeries ne peuvent plus rien écrire »), pas seulement avec un badge ; puis qui utilise quel emplacement ; puis l'espace **par volume**, regroupé par périphérique de sorte que deux dossiers d'un même disque ne soient pas comptés deux fois, chaque volume disant laquelle des deux mesures il utilise — le quota déclaré, qui ne couvre que le volume principal, ou celle du système ; puis les emplacements distants, dont l'occupation reste inconnue quand le type de stockage ne sait pas la dire sans tout parcourir. **Emplacements** : une fiche par destination — état, cible, conséquences (Photos, Vidéos, Sauvegardes, Place restante, produites à partir des capacités déclarées et jamais affichées telles quelles), usages servis, test, modification, suppression. Un emplacement local peut viser un sous-dossier de `storage/` ou un chemin absolu (montage réseau, second disque) ; aucune archive ne reprend le contenu d'un emplacement et une réinitialisation complète ne l'efface pas, où qu'il soit. **Ce qui protège un emplacement est un autre emplacement** : sur sa fiche se déclarent une destination, un délai de grâce et une cadence, et une passe nocturne copie ce qui manque puis — seulement si son listage est allé au bout — marque ce que la source n'a plus. Marquer n'est pas supprimer : un fichier revenu perd son compte à rebours, et la suppression n'atteint que ce qu'une passe précédente avait marqué et dont le délai est écoulé. Au-delà d'une proportion de disparitions en une seule passe, la purge s'arrête et le dit. « Rapatrier depuis la copie » remet en place ce que la source a perdu — la réparation dont on a besoin après une restauration. Le tableau de bord liste les emplacements sans copie qui tourne, à côté de ceux en erreur. Voir ARCHITECTURE.md §8.110. Un dossier situé dans la racine web est refusé. Le test de santé écrit réellement un fichier témoin, le relit et le supprime, sous un délai maximal — un montage réseau peut figer, et une page de configuration qui se fige est la seule page qui permettrait de le réparer. **Un compte Google Drive se raccorde ici aussi** : la fiche porte l'identifiant du client OAuth, l'adresse de redirection à déclarer chez Google au caractère près, le compte raccordé, et l'avertissement sur l'écran de consentement — publié, faute de quoi Google retire l'autorisation au bout de sept jours sans rien dire. Voir ARCHITECTURE.md §8.104 et §8.107. |
| Migration de données (module data_migration) | One-off import of the unit's former website, from ZIP archives prepared there: only the imports whose target module is enabled are offered, each analysed and previewed before anything is written, executed in slices, resumable, and re-runnable without duplicates — see §49 |
| Courrier sortant | Par où partent les messages du site. **Fournisseurs** : un relais par fiche — nom, serveur SMTP, port, identifiants (conservés chiffrés hors de la base, jamais réaffichés), et derrière un dépliant « Avancé » sa cadence, son quota journalier et la case « Déléguer la signature DKIM au fournisseur SMTP » — décochée par défaut ; cochée, le site n'ajoute pas sa propre signature DKIM aux messages confiés à ce relais, qui signe lui-même (utile quand il modifie le message pour suivre les ouvertures ou les clics, ce qui casse la signature du site). Le choix suit le relais de chaque tentative, repli compris ; l'envoi local signe toujours, et la page « Authentification » nomme les relais délégués sans prétendre qu'ils signent effectivement. L'**envoi local** y figure toujours, conseillé en dernier recours mais déplaçable jusqu'en tête de chaque voie : il n'a ni identifiants ni quota — aucun n'est connu — et sa cadence a un défaut volontairement prudent. **Acheminement** : trois listes ordonnées, une par voie (Authentification, Transactionnel, Masse), chacune donnant la chaîne de repli — on essaie le premier actif, puis le suivant s'il échoue ou atteint son quota. Glisser-déposer sur grand écran, flèches sur mobile. Une voie garde toujours au moins un fournisseur actif : vider la voie « Authentification » laisserait tout le monde à la porte du site. L'envoi local ne peut jamais être supprimé, seulement déplacé ou désactivé. La cadence ne s'applique **qu'à** la voie « Masse » ; quand une voie bascule sur le fournisseur suivant, elle adopte sa cadence et son quota, jamais ceux du précédent. **Une part du quota d'un fournisseur partagé entre la voie « Masse » et une autre est réservée au courrier hors publipostage** — les liens de connexion, mais aussi le transactionnel qui partage le même fournisseur : elle est retranchée du plafond que voit la voie « Masse » et d'aucune autre, calculée sur la pointe quotidienne hors publipostage des trente derniers jours plus une marge, plancher pour un site sans historique, plafond à la moitié du quota — et « Acheminement » l'affiche sous la voie « Authentification » **avec la phrase qui dit d'où elle sort**. **Un fournisseur qui échoue trois fois d'affilée pour une raison qui lui appartient est mis à l'écart** quelques minutes, plus longtemps à chaque rechute jusqu'à quatre heures, remis en service au premier succès ; une adresse refusée ne compte pas, et une voie n'est jamais vidée par ce mécanisme — si tous ses fournisseurs sont à l'écart, l'envoi local est tout de même essayé s'il est actif dans la voie, où qu'il soit, sinon sa dernière entrée. **Un message qu'aucun fournisseur d'une voie n'a pu prendre est mis de côté chiffré et réessayé** — cinq minutes, puis de plus en plus tard, jusqu'à une durée de vie réglable —, la page en donnant le compte voie par voie ; **la voie « Authentification » ne diffère jamais**, un lien livré demain n'étant plus un lien de connexion. Passé ce délai, un message est abandonné, conservé un temps puis purgé avec son contenu, et **une relance manuelle** les remet en file par fenêtre d'âge et par voie, la fenêtre proposée par défaut étant la plus courte. Deux alertes opérationnelles, hors e-mail : voie d'authentification épuisée, file différée qui ne se vide plus. **Tableau de bord** : trois lignes — authentification du domaine, un fournisseur d'envoi, retours relevés — et une phrase disant que tout le reste est facultatif ; les options avancées sont listées en dessous avec leur état, jamais masquées, et l'écran dit sa propre limite (« Un message classé en indésirables n'apparaît nulle part ici : il a été accepté »). **Authentification** : les adresses d'expédition, de réponse (facultative) et des rapports DMARC, le sélecteur DKIM, et le tableau disant ce qu'une même adresse fait quatre fois — expéditeur affiché, réponses, retour des rebonds, rapports DMARC — parce qu'un bénévole ne déduira jamais seul que **c'est sur le domaine du retour des rebonds que le SPF est vérifié**, et non sur celui de l'expéditeur affiché. La vérification DNS vit ici et nulle part ailleurs : l'assistant d'installation garde la saisie initiale puis pointe vers cette page, et ces champs n'y sont plus modifiables — un même champ à deux endroits finit par avoir deux valeurs. Elle est lancée par un bouton explicite plutôt qu'à l'ouverture de la page, exige que le SPF autorise **tous** les relais actifs des chaînes et non seulement le premier, et retient ce qu'elle a vu pour que le tableau de bord annonce un état daté. **Les retours se vérifient par aller-retour réel** : le site s'écrit à lui-même et attend de voir le message revenir dans une boîte relevée par le courrier entrant — jamais une comparaison d'adresses, une adresse d'unité étant très souvent un alias délivrant dans une boîte portant un autre nom. Trois états — vérifié (avec la boîte et la date), jamais arrivé, jamais vérifié — et modifier une adresse remet son état à « jamais vérifié ». Sans le module « Courrier entrant », ou sans boîte qui lui soit ouverte, la vérification annonce qu'elle est impossible et le reste de la page fonctionne. **Sonde** : un message de test **identique à un vrai envoi de l'unité** — même gabarit, même expéditeur affiché, même signature DKIM, parce qu'un message dépouillé serait classé autrement — envoyé vers une destination libre, **par un fournisseur choisi et par lui seul** (aucun repli : basculer discrètement sur un autre relais mesurerait le mauvais chemin) et par une voie choisie, « Masse » par défaut puisque c'est celle qui pose problème. Un code court dans le sujet permet de retrouver le message dans une boîte encombrée. **Le verdict est saisi à la main** — réception, indésirables, jamais reçu — parce qu'aucun site ne peut voir l'intérieur de la boîte d'un autre, et **il est consigné** avec la date, la destination, le fournisseur et la voie : c'est l'historique qui tranche un débat, deux lignes disant « même destinataire, réception via l'un, indésirables via l'autre » valant toutes les explications. Le nom du fournisseur est conservé tel quel, pour qu'un relais supprimé plus tard n'emporte pas la preuve de ce qu'il a fait. L'écran indique qu'on peut y coller l'adresse témoin d'un service d'analyse extérieur pour obtenir un verdict chez plusieurs fournisseurs d'un coup. **Aucune cadence périodique** : un message de test qui tombe en indésirables et y reste renforce ce classement à chaque envoi, et l'instrument deviendrait la cause de ce qu'il mesure ; l'écran dit aussi de ne jamais sortir le message des indésirables, ce qui fausserait la mesure suivante. Voir ARCHITECTURE.md §8.106. |
| Courrier entrant (module) | The unit's own mailboxes, read-only, that other modules attach replies from: several at once, each either the unit's general mail (read by every module) or reserved to one module. Passwords encrypted, never redisplayed, never in an error message. See §23 |
| Camps (module) | Default country for a new place; how many past stays a place sheet shows. A mailbox of the camps' own is reserved under Configuration > Courrier entrant, not here; automatic creation of a stay from a message; unsorted-mail retention in months. Automatic geocoding of a place's address through OpenStreetMap; AI summaries of what a place's stays and reviews add up to. |
| Téléphone d'urgence (module) | Telephony provider credentials (OVH: application key/secret, consumer key, line selection), excluded sections |
| Intelligence artificielle (module) | The AI provider and its API key — one provider active at a time, key stored encrypted and never redisplayed. Saving tests the connection and discovers the provider's models; the three capability tiers are assigned automatically, with no model to pick by hand. Consumed optionally by other modules (RGPD text, retro moderation and summaries, finance receipt extraction and categorization, news keywords/summaries, group moderation, camps summaries) — see §39 |
| Réseaux sociaux (module social) | La Page Facebook et le compte Instagram professionnel de l'unité, reliés par **sa propre** application Meta : une carte par plateforme avec le compte connecté, l'état de l'autorisation (sans expiration pour la Page ; renouvelée chaque semaine pour Instagram, avec sa date de fin), la date de la dernière vérification, « Tester la connexion » et « Reconnecter » ; sous chaque carte, l'identifiant et la clé secrète de l'application (conservée chiffrée, jamais réaffichée) et l'adresse de redirection à déclarer chez Meta. Voir §47 |

### 4.6 Pages outside menus

| Page | Content |
|---|---|
| Connexion | Three-tab login (magic link / password / passkey). |
| Aide | Index of every help topic the visitor's role may see (`/aide`), grouped by category with a `?q=` search, plus one page per topic (`/aide/{id}`). Fed by Markdown files shipped in the release (`docs/help/`, `modules/<id>/help/`) — help is product documentation, never unit-editable content. A per-page help button (right of the breadcrumb bar) opens a panel without leaving the page: the search first, then the topic(s) covering that page; a topic below the visitor's role does not exist anywhere (404 by direct URL). |
| Recherche dans l'aide | Instant, ranked in the browser from an index shipped in the page, on `/aide` and in the help panel alike. Works offline, at every role, and with no AI provider configured — it never calls anything. A topic opened from a result offers a link to the page it documents. `role_min: public`. |
| Assistant | `/aide/assistant`, and the same conversation as a state of the help panel. Answers a question in French **from the help topics alone** — it never reads the unit's data, so « où voir ce que les familles doivent encore ? » is answerable and « combien la famille Dupont doit-elle ? » is not. Offered only under the local search's results, and only when an AI provider is configured. The topics it read are shown as links. The conversation lives in the session and is cleared on logout; a per-account hourly quota bounds the spending. `role_min: chief`. |
| Mon compte | Six onglets depuis #2261 (ARCHITECTURE.md §8.138) : « Profil », « Sécurité », « Notifications », « Signature » (si une signature est gardée), « Carnet d'adresses » (`admin` et `superadmin`), « Préférences ». Name, surname. Password. Passkeys. Notification preferences (link). Cookie preferences (link). **« Notifications »** : l'interrupteur « Notifications push » de **cet** appareil, puis la liste « Appareils qui reçoivent vos notifications » — **tous** les appareils auxquels le serveur envoie les notifications du compte, chacun avec son libellé (navigateur et système, déduits à l'enregistrement) et sa date, et un bouton « Retirer » ; un nouvel appareil déclenche une alerte de sécurité au titulaire, trois par jour au plus (#1531). **« Déconnecter partout »** : ferme toutes les sessions, retire clés numériques, appareils synchronisés, **appareils de notification** et, sauf case cochée, le mot de passe ; au-dessus du bouton, la carte liste les **adresses secondaires portées par les fiches** que l'adresse du compte atteint, chacune avec « Retirer » — elles ne sont jamais retirées d'office, une adresse secondaire étant souvent celle de l'autre parent (#1531). La réinitialisation du mot de passe retire elle aussi tous les appareils de notification et propose les mêmes adresses, non cochées. **« Signature »** : un onglet qui n'apparaît que lorsqu'une signature personnelle est enregistrée, ou sur sa page même ; sans signature, la page s'ouvre depuis un document à signer ou par son adresse. Sa page (`/account/signature`, `role_min: identified`, sans fiche membre ni rôle particulier) : voir la signature enregistrée, la supprimer (après confirmation), et un bouton « Enregistrer ma signature » / « Remplacer ma signature » qui ouvre le dialogue de signature partagé (#1356) pour tracer ou importer (PNG, JPEG, WebP, 5 Mo au plus), avec « Annuler » et « Enregistrer la signature » ; arrivé depuis un document à signer (`?retour=`), le dialogue s'ouvre de lui-même. Elle appartient au compte, jamais à un membre ; elle est chiffrée, vue et utilisée par son seul titulaire — aucun administrateur —, et n'est jamais apposée sans confirmation, document par document ; un document déjà signé n'est jamais modifié. C'est elle que propose la contresignature d'un contrat de location (§22.6). L'image vient d'une route du seul titulaire, jamais mise en cache, et n'apparaît jamais sur « Mon compte », qui est gardée pour la consultation hors ligne (ARCHITECTURE.md §8.125). « Revoir les astuces » — repropose every discovery tip from the top, offered only once some have been seen. **« Carnet d'adresses »**, onglet offert aux seuls `admin` et `superadmin` et menant à `/account/devices` (même plancher) : les identifiants avec lesquels un carnet d'adresses se synchronise — la liste, la création, la révocation. Le mot de passe d'un accès n'est montré **qu'une seule fois**, à sa création, et n'est jamais récupérable ensuite. La page énonce la vérité désagréable avant le bouton et non après : la copie descendue reste sur l'appareil, suit ses sauvegardes, et révoquer n'efface rien. Elle rappelle aussi que l'accès suit le rôle — un chef qui quitte le staff perd la synchronisation au passage suivant, sans révocation manuelle (ARCHITECTURE.md §8.117). Depuis IT-03 la page donne aussi **l'adresse à taper dans le carnet d'adresses** : l'**adresse complète** (`…/carddav/staff/`), donnée comme valeur du champ « Serveur » et répétée dans le panneau qui affiche le mot de passe — le domaine seul envoie le client vers `/.well-known/carddav`, que plusieurs hébergements servent eux-mêmes avant que PHP ne soit atteint, et la connexion n'aboutit alors jamais (sur iPhone : « Vérification » sans fin, mot de passe pourtant correct). La page dit pourquoi, et nomme le chemin iOS jusqu'au champ. Elle porte aussi un bouton « Vérifier que cet hébergement laisse passer la synchronisation » : certains hébergements mutualisés refusent `PROPFIND` et `REPORT` avant PHP, et le seul symptôme côté téléphone est « impossible de se connecter », impossible à distinguer d'un mot de passe erroné (§4.7, ARCHITECTURE.md §8.118). |
| Préférences cookies | Cookie categories with toggles. Accessible from banner, RGPD page, and Mon compte. |
| Astuces de découverte | « Le saviez-vous ? » — a small dialog offering, from time to time, one help topic this account has never been shown, one card at a time: the question it answers, then the topic, then a link to it. Served from the help corpus itself, so no text is written twice. Never on `/aide`, an `/api/` answer, the login form or the offline page, and never to a visitor with no account. « Pas avant une semaine » and « Ne plus me proposer » are one delay and one refusal, both undone by « Revoir les astuces » on Mon compte. Never on a day the installed application's welcome dialog was shown. `role_min: identified`. |
| Bienvenue dans votre application | A dialog the **installed application** offers after a sign-in, once the cookie banner and the profile are answered, with up to two independent proposals: « Configurer une clé numérique » (only while the account has no digital key and signed in less than ten minutes ago) and « Activer les notifications » (only where push notifications are configured). A proposal this device cannot carry out is absent. « Plus tard » — or any other close — declines, for the account and on every device, only what was presented and not configured; a technical failure or a permission the device refused is not recorded as a refusal. Both stay available on Mon compte. Never on Mon compte, an `/api/` answer, the cookie preferences, the login form or the offline page. While it is on screen, and for the rest of that day once answered, no discovery tip is offered. `role_min: identified`. |
| Bien démarrer dans votre unité | A card on the **home page**, for every signed-in account once the cookie banner and the profile are answered, under the announcement band and never in its place. Shortcuts, never a wizard: « Installer l'application » (absent in the installed application; the browser's own prompt where it offers one, the help page on iPhone and iPad), « Configurer une clé numérique » (no key yet), « Activer les notifications » (push configured, permission not asked yet on this device), « Abonner mon calendrier » (calendar module enabled — leads to the subscription block, which explains each agenda; gone by itself once the account's personal link has been fetched twice at least 6 hours apart, a presumed subscription), « Ajouter une adresse e-mail familiale » (only when the account follows at least one animé — one link per animé's page). A line this device cannot carry out is absent; a refusal given in the welcome dialog settles the same line. « C'est fait » / « Pas utile » exist only for the calendar and the family address, which the site cannot observe with certainty; « Ne plus afficher » hides the whole card. Both are kept **on the account**, on every device, never in the browser. `role_min: identified`. |
| Upload | Generic file upload (drag-drop, file selection, mobile camera). |
| Installation | First-run setup (DB, unit settings, email, admin). Same page as Configuration later. |
| Manifest / Icônes PWA | Progressive Web App manifest (JSON) and adaptive icons (192px, 512px, maskable) for installable app. Offline fallback page. |
| Tirer pour actualiser | In the **installed application only** (never in a browser tab): from the very top of a page, pulling down shows a small round indicator, and releasing it past the threshold reloads the current page; a shorter pull retracts with no effect. Nothing happens on a page already scrolled, on a sideways movement, from inside a dialog or the menu, or on a second pull while the first is refreshing, and the browser's own gesture never reloads a second time. When the page is confirmed offline, the pull first asks the server again: still unreachable, nothing is reloaded and the « Hors ligne » banner and greyed links stay; reachable again (even while iOS still claims to be offline), the page comes back online and reloads once. Light and dark themes; no movement under « réduire les animations ». ARCHITECTURE.md §8.25. |

### 4.7 La synchronisation des carnets d'adresses (CardDAV)

Un serveur CardDAV **en lecture seule**, pour que le carnet d'adresses d'un
téléphone contienne les animateurs de l'unité et se tienne à jour tout seul,
sans que personne ne réexporte un fichier à chaque changement.

**Qui y est.** Les animateurs et le Staff d'U de l'année en cours —
exactement l'ensemble que le trombinoscope montre déjà à tout membre
identifié. Aucun animé, aucun numéro de parent, et rien de ce que la liste
« ce qui ne sort jamais » de la fiche de contact énumère, la donnée de santé
comprise.

**Qui peut s'y connecter.** Un `admin` ou un `superadmin`, avec un identifiant
d'appareil créé depuis « Mon compte » (§4.6). Le rôle est revérifié à chaque
requête : quitter le staff coupe la synchronisation au passage suivant.

**Ce que le client peut faire.** Lire, et rien d'autre. Une modification faite
dans le téléphone ne remonte jamais — la source de vérité est Desk — et le
serveur refuse explicitement l'écriture plutôt que de l'ignorer, pour que
l'application montre un carnet en lecture seule au lieu de laisser croire que
la modification est partie.

**L'adresse** est le domaine du site : l'autodécouverte standard fait le
reste. Les applications qui ne savent pas la faire acceptent l'adresse
complète, affichée sur la même page.

**L'hébergement peut bloquer.** Certains hébergements mutualisés refusent les
méthodes `PROPFIND` et `REPORT` avant que PHP ne les voie. Le bouton de
vérification de « Mon compte » le dit en une phrase, et dit aussi que le site,
lui, est correctement configuré : sans cela le seul symptôme est « impossible
de se connecter » côté téléphone, impossible à distinguer d'un mot de passe
erroné (ARCHITECTURE.md §8.118).


### Creating something once

Tapping « Créer » or « Envoyer » twice creates one object (issue #2144): a payment campaign, an article, a registration request, a retrospective, a mass e-mail, an album or a calendar event. The button is blocked on the first tap and says that it is working; if a second request leaves anyway, the site answers it with the object the first one created, and no e-mail, notification or receivable leaves twice. A refused form is corrected and sent again as usual, and the button comes back after an error or when returning to the page. Creating two identical objects on purpose stays possible, by opening the form again.

## 5. Cookie consent

### 5.1 Banner
Displayed on first visit. Options: "Accepter tout", "Refuser tout", "Personnaliser". Choice stored in strictly-necessary cookie (13-month expiry).

### 5.2 Preferences page
Displays all cookie categories with description and toggle. Strictly necessary shown but not toggleable. Cookie list generated dynamically from core declarations + active module declarations.

### 5.3 Access points
- Consent banner ("Personnaliser").
- RGPD public page (link).
- Mon compte page (for identified users).

### 5.4 RGPD page integration
The RGPD page does not embed a cookie list inline — it links to the dedicated preferences page (§5.2) for the full, always-current list. Its own textual content is managed separately (§4.5 Configuration RGPD).

## 6. Configuration mode

- Activated by admin, session-only.
- Banner on all pages.
- Text: click-to-edit rich text editor.
- Photos: click-to-replace via upload page.
- Edits visible to all, journaled.

## 7. Desk CSV import

### 7.1 Pipeline
Upload → vérifie que l'année cible est importable aujourd'hui (§7.1.2) → valide les en-têtes → confronte le fichier au roster (barrière anti-export filtré) → groupe par `desk_id` → résout les correspondances → met à jour → **conserve le CSV chiffré** → journal.

Le CSV consommé n'est plus supprimé : il est conservé chiffré, rattaché à
la ligne d'import, pendant une durée exprimée en années scoutes (2 par
défaut). Le fichier déposé en clair, lui, est effacé à la fin de la
requête, succès ou échec. Voir `SECURITY.md` §13.

À sa première apparition dans un import, chaque fonction standard reçoit
un rôle confirmé : Animateur, Animateur responsable et Candidat animateur
en Chef ; Animateur d'unité, Candidat cadre local, Collaborateur d'unité
et Equipier d'unité en Chef d'Unité ; Iama local en Public ; Scout en Animé.
Avec Trombinoscope actif, seuls Animateur responsable et Animateur d'unité
sont responsables de section par défaut. Cet indicateur est distinct du rôle
et de la fonction principale Desk. Aucun libellé approximatif ne reçoit
ces droits. Les fonctions absentes ne sont pas précréées et une fonction
inconnue reste Animé, non confirmée. Un nouvel import conserve toute
correspondance déjà enregistrée, confirmation et indicateurs compris.
Ces choix restent modifiables dans Correspondances Desk, avec les
notifications communes de réussite ou d'erreur après réponse du serveur.

### 7.1.1 Historique, rapport et conservation

Chaque import laisse une ligne (`import_journal`) à laquelle se rattachent
le fichier CSV chiffré qu'il a consommé et l'instantané du roster qu'il a
figé. Deux écrans en découlent, tous deux en `role_min: admin` :

- **`/admin/import/historique`** — les imports de l'année scoute
  sélectionnée : date, auteur, compteurs, fichier téléchargeable via
  `/files/{id}`, et la durée de conservation en clair.
- **`/admin/import/{id}/rapport`** — ce que cet import a changé, figé au
  moment où il a eu lieu. Ordre de lecture : impact d'accès (rôles
  `admin` gagnés ou perdus, nouvelles fonctions et éventuelles correspondances
  encore à confirmer), impact structurel (sections devenues inactives, arrivées,
  départs, changements de section et de fonction), qualité des données
  (membres sans adresse exploitable, sans e-mail, sans fonction ni
  section, lignes non retenues).

Le rapport ne recalcule rien : il lit le diff stocké. Les **points
d'attention** — l'état actuel de l'unité, recalculé à chaque affichage —
sont un écran distinct, précisément pour que l'un puisse être daté et
l'autre vivant.

### 7.1.2 Années importables

L'import n'accepte que les années que `Core\Import\DeskImportYearPolicy`
permet le jour même ; la page ne propose qu'elles et le serveur refuse
toutes les autres, quelle que soit la requête. Deux réglages MM-JJ —
`scout_year_import_next_start_date` (« Ouverture de l'import pour l'année
suivante », `07-01` par défaut) et `scout_year_desk_encoding_date`
(« Date d'encodage Desk », `08-15`) — sont placés dans l'année civile de
**fin de l'année publique réellement configurée** :

| Période (hors mode configuration) | Années importables | Proposée |
|---|---|---|
| avant l'ouverture | publique | publique |
| de l'ouverture à la veille de la date d'encodage | publique **et** suivante | suivante |
| à partir de la date d'encodage, jusqu'à la bascule | suivante | suivante |

- Après la bascule publique, la règle repart de la nouvelle année
  publique ; une deuxième année d'avance n'est jamais ouverte au motif du
  calendrier (bascule le 20/08/2027 vers 2027-2028 : seule 2027-2028
  jusqu'au 30/06/2028).
- L'année publique choisie pendant la période intermédiaire demande une
  **confirmation** (dialogue, sans case à cocher) ; le formulaire porte
  alors `confirmed_year` égal à l'identifiant de l'année, que le serveur
  exige — un envoi forgé ou rejoué sans lui est refusé. Ce champ est
  distinct du mot `REMPLACER` de la barrière anti-export filtré, qui
  reste entière.
- **Mode configuration** (lu côté serveur) : toutes les années
  existantes ; une année hors de la règle habituelle demande la même
  confirmation. Toutes les validations du fichier et la barrière
  s'appliquent.
- Année refusée : message clair, rien n'est lu ni écrit, journal
  `desk_import_year_refused` (identifiants et raison seulement).
- Fichier illisible (en-têtes manquants, vide, année inexistante) :
  journal `desk_import_refused` (année et raison : `headers`, `format` ou
  `other`). Erreur en cours d'import, tout annulé : journal
  `desk_import_rolled_back` (année et classe de l'erreur). Ni nom de
  fichier, ni cellule, ni message brut ; le compte agissant est noté.
- La page montre toujours les trois périodes avec leurs dates, celle du
  jour mise en évidence (aucune en mode configuration), et ne propose
  que les années permises.
- `/admin/import?annee={id}` présélectionne cette année si elle est
  permise, et l'ignore sinon — c'est le lien de l'étape d'import de la
  page Année scoute (§16.3). Le bloc « Dernier import » suit l'année
  sélectionnée ; son lien d'historique porte `?annee=`.
- À l'enregistrement, les deux dates doivent être au format MM-JJ,
  tomber avant le `09-01`, et l'ouverture précéder strictement la date
  d'encodage ; un refus cite les deux valeurs. Une paire **stockée**
  incohérente (écrite autrement que par la page des réglages) fait
  retomber **les deux** dates sur leurs défauts.
- Le rejeu du jeu de référence et les tests passent explicitement une
  politique sans restriction ; le chemin web ne peut pas la demander.

### 7.2 Mapping tables

| Desk field | Mapping table | Blocks on new |
|---|---|---|
| FONCTION | functions | Yes (security) |
| Branche | age_branches | No |
| Tarif | fee_categories | No |
| Section | sections | No |

Section identity always comes from the "Section" column. The Desk export also has a separate "SECTION" (all-caps) column, which is never used — it can hold incorrect/stale data.

### 7.3 Section configuration
Sections identified by Desk code. Name and email configurable from the Staffs page (chief). Name and site-wide visibility also configurable from Configuration > Correspondances Desk (admin) — a hidden section disappears from every section picker (Staffs, Trombinoscope, public Sections page) until made visible again.

A section with no member in the public scout year nor in any later one becomes inactive automatically (kept, never deleted) and is likewise excluded from every section picker until a later import gives it members again. Importing another year — next year's file in July, a past year replayed in configuration mode — therefore never hides a section of the year everybody is served, nor a section that only exists next year (issue #1460) — see §7.1 pipeline and ARCHITECTURE.md §8.1/§8.8.

## 8. Email system

- Central `MailService`, subject prefixed `[{short_name}]`.
- SMTP relay or local. DKIM signed — except through a relay whose DKIM signature is delegated to it (per provider, off by default, issue #1962). Multipart mandatory.
- DNS verification page (SPF, DKIM, DMARC) with live status.
- DMARC report email configurable separately.
- Mass emails (module `mass_mail`) are addressed to a list, resolved and frozen when the email is sent. **A message
  always goes to exactly one address**, and a classic list sends one message per distinct, valid, authorised address,
  however many members, blocks, contact groups or scout years lead to it — a member with three addresses gets one at
  each, a family address shared by two members gets one. Separately, **every member the list designates keeps the
  communication on their page** (one entry, even with several addresses, and « Non envoyée » when nothing could leave
  for them); sharing an address with a designated member never makes somebody else a recipient. The « Nouvel email »
  notification goes at most once per account per communication (per row for a mail merge, §24), never again on a
  resend. A custom list is the union of its blocks (« Listes de diffusion », §4): the scout years chosen on the email
  page apply to its member groups, its contact groups are always included, and the page says so under the year boxes.
  Every unsubscription — from any message — holds for the whole unit, members' addresses included, and survives any
  replacement file. The tracking page counts messages and names how many members were targeted.
  The module's suppression list stores group-mail consent for **every** address, regardless of its origin or login
  validity. Unsubscribing preserves login, open sessions, personal messages and already-frozen recipients. The
  personal profile displays « Désinscrite des e-mails groupés » and offers « Rétablir les e-mails groupés » after
  confirmation; this restores only unit-wide consent for that address, leaving login statuses, pending confirmations
  and bounce blocks unchanged. « Réactiver » remains reserved for an inactive address and does not lift a group-mail
  unsubscribe. Unsubscribe notifications are sent once, after commit: confirmation to the holder and notice to
  Staff d'U when member profiles are involved. Desk links use the address on the current public-year profile.
  On a past year's record whose Desk address has since been replaced or removed, the card shows that former
  address without its state or buttons, with « Ouvrir la fiche actuelle »; restoring group mail or lifting a bounce
  block for a Desk address that is no longer the member's current one is refused, however the request names it
  (issue #1539).

## 9. Scheduler

- Schedule at time or after delay. Find and cancel own tasks.
- Real cron or poor man's cron. Atomic execution.
- Configuration page for diagnostics. Failures journaled.

## 10. Settings

Key-value, typed, with label, mandatory description, optional regex. Grouped by module. Edit via dialog. Read-only settings shown greyed.

## 11. SectionPicker

Reusable component. Sections (not branches), branch subtitle. Rendered as a
**select bar** (`partials/select_bar.html.twig`): one full-width row showing
the current section, opening a panel with the full list. Never a horizontal
scroll row and never wrapped chips — a section list is open-ended and its
labels are long. Default: highest-role member's section.

## 12. Progressive Web App (PWA)

The site is installable as a Progressive Web App on supported browsers/devices.

### 12.1 Manifest
- Dynamic manifest.webmanifest with site name, short name, theme color, background color
- Adaptive icons (192px, 512px, maskable) generated from unit logo with configurable background color
- Icon version tracking for cache invalidation on logo changes

### 12.2 Service worker
- Offline support with network-first strategy for core pages
- Cache versioning tied to app version (GitHub release install triggers cache invalidation)
- Offline fallback page when network unavailable

### 12.3 Configuration
- Theme color and background color configurable via settings (Configuration > Paramètres)
- Icon automatically regenerated from logo when uploaded
- Version number from VERSION file, incremented on each GitHub release

## 13. Notification system

Centralized notification dispatch and delivery across channels.

### 13.1 Channels

Three, and a type may offer any combination of them:

- **In-app**: notification centre (bell icon in header, unread count badge). The bell's own panel previews the **five most recent unread** notifications under the count, and says how many more are pending; the full list is one click away.
- **Push**: browser/mobile push notifications (Web Push API, opt-in via subscription)
- **Email**: the same notification sent to the account's own sign-in address. The channel for somebody who never installed the site and never allowed push. Every type declares it `off` or `default_off`, so it is never a surprise: a recipient opts in, per type. Sent in the background like push, and never twice — each notification carries the moment its email copy left (`notifications.email_sent_at`), claimed before the message is handed to the transport.

A type declares each channel as on, off, `default_on` or `default_off`: the first two are **locked** (the recipient's preference page shows the switch greyed out and cannot change it — a security alert about your own account is never switchable off), the last two are defaults the recipient may override.

### 13.2 Notification types
Modules can dispatch typed notifications (e.g. a calendar event reminder, a new gallery album, a message in one of my groups, a rental request left unanswered). Each type has:
- Default channel preferences, per channel (in-app, push, email), each either locked or a default the recipient may override
- User-configurable per-type channel overrides
- Role-based visibility (minimum role required to receive)
- Optionally, a **second, higher role from which its defaults are actually on**. The type is still offered to everybody from its minimum role up, with the same switches — they simply start off below that second role. It is for a notification one audience wants unprompted and another should be able to ask for: the site installing an update on its own is something whoever runs the site is told about without asking, and something an administrator may switch on.

### 13.3 Preferences
- Per-type channel selection — one switch per channel (in-app, push, email) on each type's row. Reached from the top of the notification centre, above the list. The list of types shown depends on the reader's role and on which modules are active.
- Quiet hours for push notifications: filling in a start and an end holds push notifications back between those two hours and delivers them when the range ends (a range crossing midnight works); in-app notifications are never held. Leaving both empty follows the site-wide range.
- Push subscription management (subscribe/unsubscribe) — granted per device, from « Mon compte » on that device. « Mon compte » also lists every device the account's notifications are sent to, each removable; a device the account did not have is announced to the holder by a security alert (three a day at most; beyond that it is still registered, listed and journaled), and « Déconnecter partout » and a password reset remove them all (#1531). **At most 10 devices per account**: switching push on for an eleventh removes the device registered longest ago (a device that registered again counts from that new registration), so a new phone always works and the oldest one simply stops receiving pushes until it is switched on again. Switching push on is limited to 10 times in 10 minutes per account; past that the site answers « Trop de demandes d'activation des notifications en peu de temps. Réessayez dans quelques minutes. » and registers nothing (#1529). Registering a device does **not** need a recent login: the server cannot tell a new device from a browser whose push service renewed its endpoint (decision left to the maintainer, ARCHITECTURE.md §8.24)
- **Discretion**: a per-account switch that strips the title and body from the push payload, so a locked screen shows a generic « Nouvelle notification ». The full text stays readable in the notification centre. One choice, applying to all of the account's devices.

### 13.4 Delivery
- In-app: stored in database, displayed in notification centre, badge count in header
- Push: sent via Web Push API (VAPID), respects quiet hours and discretion, and is simply skipped when the account has no subscription — the in-app and email copies are unaffected. Sent in the background (`core/send_notifications`) under a time budget that holds between two devices of the same account too: the devices a run did not reach are sent by the next run, never dropped, and a device already reached is not sent the notification again
- Email: rendered from a core template and sent through the ordinary mail service, to the account's own address — never a member's contact address. Handed to the scheduler (`core/send_notification_emails`), never sent inside the request that triggered the notification
- Quiet hours hold back **push only**. An email is not what makes a device buzz at 3 a.m. in the way a push is, and delaying one by up to nine hours would make a time-sensitive notification useless without making anybody's night quieter
- Discretion applies to push **and** email: with it on, the email carries the generic title, no body, and a link. It is a statement about screens other people can read, and a mail notification lands on the same lock screen a push does
- A send that the transport refuses is journaled and never retried: a retry cannot tell "never left" from "left, then the connection dropped", and the notification is in the recipient's centre either way
- All notifications logged in journal
- An **automatic update** — a new version or a development build the site installed on its own, with nobody there to ask for it — announces itself like any other type: it succeeded, or it failed and what was restored. On by default for superadmins, offered and off by default for administrators. A manual installation still answers the person who started it, and only them: one installation is never announced twice.

## 14. Member email management

Members can manage their own secondary email addresses (self-service only, no chief/admin override).

### 14.1 Adding an email
- Enter email address on member page
- Confirmation email sent with unique single-use link (15-minute expiry)
- Email becomes "active" only after confirmation
- Unconfirmed emails can be re-sent or deleted

### 14.2 Email states
- **Pending**: added but not yet confirmed (verification email sent)
- **Active**: confirmed and usable for login
- **Deactivated**: previously active but deactivated by the member (can be reactivated without re-verification)

### 14.3 Operations
- **Add**: enter new email, sends verification email. Needs a login less than ten minutes old, like adding a passkey: past that, the member confirms who they are on the login page and comes back (#1531). The member's current addresses (the Desk address of the latest record and every active secondary address) and the account that acted receive a security alert when the address is added, and again when it is confirmed (four alerts a day at most per member, reactivations included; beyond, the change still happens and is journaled); both are journaled at level `security`
- **Resend**: re-send verification email for pending addresses
- **Reactivate**: restore a deactivated email to active state (same recent-login requirement as Add; journaled at `security`, and the current addresses of every member the address is restored on, plus the acting account, receive a security alert)
- **Delete**: remove email (pending or deactivated only; active emails must be deactivated first)

### 14.4 Access control
- Member can only manage their own emails (verified on every action, regardless of role)
- No chief/admin bypass — this is strictly self-service, except under a temporary member addition (SECURITY.md §32), which keeps managing the member's addresses on their behalf: the recent-login requirement is then the admin's own session's, and the admin is told of the change along with the member's addresses
- Public confirmation link (unauthenticated, like password reset)

### 14.5 Logging in with a secondary address
- An active secondary address is a login identity **of its own**, never an alias for the member's main address
- It logs in by magic link (the only method available to it — it starts with no password and no passkey)
- What it gives access to is exactly the member(s) it is currently active on, and the role those members carry — never the other members reachable from the main address, and never that account's own password or passkeys
- Deactivating or deleting it ends that access on the next page load

## 15. Section documents

Chiefs can attach PDF documents to sections (per scout year), displayed on both the Staffs page and member pages.

### 15.1 Use cases
- Section planning documents
- Camp information sheets
- Activity schedules
- Parent information

### 15.2 Management (Staffs page, animateurs of that section only)
- **Who**: an animateur manages the documents of the sections they staff, and only those — the four write operations below are all re-checked server-side against the account's own sections (a chef d'unité manages every section). Reading is unrestricted: every animateur sees every section's documents, whether or not they can edit them.
- **Add**: upload PDF, enter title, select section and scout year
- **Reorder**: drag-and-drop or move up/down to change display order
- **Update**: change title or replace PDF file
- **Delete**: remove document
- Optional compression with Ghostscript if available on server (reduces file size)
- Warning displayed for large files when compression unavailable

### 15.3 Display
- Staffs page: listed per section with download links
- Member page: section's documents shown in member's section card (filtered by member's scout year)
- Only PDF files allowed (enforced by upload handler)
- Scoped by section and scout year (each year has its own set of documents)

## 16. Scout year transition

Annual transition from one scout year to the next, managed through a guided workflow of three phases and fourteen steps.

### 16.1 Year types
- **Public year**: year visible to identified members and public visitors (current year, displayed site-wide)
- **Staff year**: optional override for chiefs/intendants (allows staff to work on next year while members see current year)
- **Preview year**: session-only override for admins (temporary view of any year for verification)

### 16.2 Effective year resolution
For each request, the effective year is determined in order of precedence:
1. Preview year (if set in session by admin)
2. Staff year — for whoever is **staff of the staff year itself**, i.e. reaches `intendant` resolved in that year, and not merely for whoever holds that role in general
3. Public year (fallback for all other users)

Point 2 is what gives the outgoing and incoming staff opposite answers on the same day (§16.5): each is served the one year where they actually have a section. Nothing merges two years — see §16.5's last paragraph.

**Which year an access decision is taken in is a different question from which year is displayed**, and only the first one matters for permissions. The preview moves what is displayed and never who may see it.

### 16.3 Transition workflow (Espace chefs d'U > Année scoute)

The page walks a chef d'unité through the whole season, not only the moments where the site itself changes year. Fourteen steps, grouped into the three phases the season actually has, in this advised order. Every step is one of two **natures**, shown as a tag (never a module tag): **« Décision humaine »** — done when someone marks it, and only then — or **« Constaté par le site »** — done when the site sees it, never marked by hand.

**Phase 1 — Préparation** (*« Idéalement avant le {date d'encodage Desk} »*)

| # | Step | Nature | Present if | Where it happens |
|---|---|---|---|---|
| 1 | Départs de l'unité | human | Inscriptions | Départs (§18.1) |
| 2 | Passages de branche | human | Inscriptions | Passage (§18.2) |
| 3 | Nouvelles inscriptions | human | Inscriptions | Inscriptions (§17.6) + « section prévue » |

**Phase 2 — Encodage et contrôles Desk** (*« Plutôt à partir du {date} »*)

| # | Step | Nature | Present if | Where it happens |
|---|---|---|---|---|
| 4 | Encoder les nouveaux staffs dans Desk | human | always | Desk (outside the site) |
| 5 | Encoder les animés dans Desk | human | always | Desk (outside the site) |
| 6 | Importer les données Desk pour {cible} | observed | always | Import Desk |
| 7 | Vérifier les cotisations de {cible} | human | Cotisations | Desk, checked against the import |
| 8 | Prévisualiser le site de {cible} | human | always | This page — session-only |

**Phase 3 — Mise à jour du site et publication** (*« Le site est à jour pour {cible} : c'est typiquement au tour des staffs d'agir. »*)

| # | Step | Nature | Present if | Where it happens |
|---|---|---|---|---|
| 9 | Activer {cible} pour les staffs | observed | always | This page |
| 10 | Éphémérides de l'année | human | Calendrier | Calendrier |
| 11 | Attribuer les badges | human | always | Staffs |
| 12 | Photos individuelles des animateurs | human | Trombinoscope | Trombinoscope |
| 13 | Photos de groupe des staffs | human | always | Staffs |
| 14 | Activer {cible} pour tout le monde | observed | always | This page, after a review |

**Steps of a disabled module are absent, not greyed out**, and the remaining steps renumber accordingly. A phase left with no step at all disappears with them. The step keys stored with each mark (`departures`, `passage`, `confirm_registrations`, `desk_staff`, `desk_members`, `import`, `fees`, `preview`, `activate_staff`, `ephemerides`, `badges`, `trombinoscope`, `staff_photos`, `activate_public`) never change, so no mark is lost when the order does.

**How a step becomes done.** One source per step, never two:
- **Observed** (6, 9, 14): a successful Desk import of the target year is on record — the latest row of the import journal, which only a successful import writes (6); the staff year is the target (9); the public year is the target (14). The server refuses to mark these steps by hand.
- **Human** (every other step, the preview, the passages, the éphémérides and the staff photos included): someone marked it. What the site can check about such a step is shown as **points to check** (« à vérifier »), never as the step being done — an animé without a destination section, a section without its group photo of the target year (last year's photo, which the site keeps showing, does not count). A human step **may be marked done with points still to check**: they stay shown next to « Étape faite », and the chief keeps their judgement. The preview, in particular, marks nothing: being in the preview is not having reviewed it.

States shown: **À faire**, **Étape faite**, **Bloquée** (an observed step whose action the server refuses), and the « n à vérifier » count, which stacks on the first two. A check that needs the target year's data says « Le contrôle sera disponible après un import réussi de {cible} » until that import exists, and produces neither a point to check nor a « ✓ ».

**What each step checks** (its Détails dialog; each check is a `Core\ScoutYear\Step\Check\*` class reading the core or a module's `Api\` contract, for the target year explicitly). « After the import » means the waiting message until then:
- **1 Départs** — the state of the target year's re-enrolment campaign (scheduled, running, finished, with its dates) and the animés announced as leaving, each linked to their sheet. Scheduled or running refuses the mark (hard block 1 below) with « La campagne de réinscription {cible} n'a pas encore commencé (ouverture le …). » or « … est en cours (fermeture le …). », followed by « L'étape pourra être marquée une fois la campagne terminée. » A campaign reopened after the mark is a point to check (« Campagne rouverte après le marquage »). No campaign configured for the target at all is a point to check with a link to the campaign settings, never a refusal.
- **2 Passages** — passages expected, and the animés still without an arrival section, by name (to check); « Aucun passage à effectuer » when there is none.
- **3 Nouvelles inscriptions** — requests still pending, and accepted ones without a « section prévue » (both to check); the switch veto is a separate reminder.
- **4 Nouveaux staffs** (after the import) — per section checked, the Staff d'U left out: its number of animateurs, and its responsable for the target year through the `SectionResponsableProvider` hook. A section with animés and no animateur is to check; with the Trombinoscope module, so is a section without a responsable; without it, the responsable reads « non vérifiable ».
- **5 Animés** (after the import) — the three gaps between what was prepared and the import: announced leavers still active, passages imported into another section than the one chosen, accepted requests missing from the import (each to check, by name).
- **7 Cotisations** (after the import) — the « Justesse des tarifs » counts: households to correct and members without a usable address (to check), households set aside (information). Never invoices nor payments.
- **10 Éphémérides** — the events within the target year's dates, then, after the import, per section checked, the Staff d'U left out; only a section with none is to check.
- **11 Badges** (after the import) — per section, the badges worn that year with their holders; default badges worn nowhere and transversal badges present in some sections only (to check). A referent badge is filed under the Staff d'U and is never a gap of the section it names; one nobody wears at all is listed with the default badges worn nowhere.
- **12 Photos individuelles** (after the import) — per section checked, the Staff d'U included, the animateurs with a photo of the target year, one carried over from an earlier year, or none; the last two are to check and each person is named with a link to their sheet.
- **13 Photos de groupe** (after the import) — the sections checked, the Staff d'U included, without a group photo of the target year itself.

*Sections checked* are the visible sections with active members in the target year.

**The order is advice, not a gate.** The page highlights the first step still to do, and every control stays usable at all times — except the three **hard blocks**, each refused by the server whatever the page shows, a forged or replayed request included:
1. **Marking step 1** while the re-enrolment campaign of the target year is not finished — finished meaning started and no longer open, never inferred from a count (§18.5). A step already marked is not unmarked if the campaign is reopened afterwards; unmarking is never refused.
2. **Step 9** without a successful Desk import of the target year — the staff would otherwise be shown an empty year. The step's main action is then the import itself.
3. **Step 14** while the staff year is not the target, while the target has no successful import, or while the Inscriptions module reports open requests (§19.2). Every reason is shown at once, with where to resolve it, and the switch is refused with all of them.

A refused activation is journalled (`scout_year_staff_activation_blocked`, `scout_year_public_activation_blocked`, level `security`) with its reasons. Open registration requests are only a reminder on steps 3 and 9, never a block there.

**Marks** are recorded per target year with who marked and when; they can be taken back, and next year's run therefore starts blank on its own — there is no reset step.

**How the page behaves.** A summary heads it: « n étapes faites sur N », a bar, « n points à vérifier », « n blocages ». Each step shows **one action only** — the most relevant for its state, chosen by its check (step 9 without an import: « Importer {cible} »; with one: « Activer pour les staffs ») — and « Détails », a dialog holding its checks, the people to correct, who marked it and when, and **every** action of the step. The numbered disc of a human step is its **only** marking control: one click marks it « Étape faite », a click on the green disc takes it back; it carries `aria-pressed` and a name saying what a click does, and asks nothing (it is reversible). Every button that acts at once (preview, leave the preview, activate or deactivate for the staff) asks first through the site's confirmation dialog, saying the consequence and that no e-mail is sent; links to another page ask nothing. **Nothing reloads the page**: every action is a JSON call to the same route as its no-JavaScript form, with an explicit `done: true|false` (never « toggle »), answered with the state recomputed on the server — the same Twig fragment as the page, cards, summary and steps — which the page swaps in; a refusal answers 422 with that recomputed state too, so two open tabs never contradict each other. While a call runs the control is disabled and the page marked busy; a network or server error changes nothing and says so in a toast.

**The review before the switch.** Step 14's action opens a dialog — even while blocked: « {publique} → {cible} » in large, the real blockers with the link that resolves each one (its confirmation, « Basculer sur {cible} », is disabled while one remains), the points to check (« n'empêche pas la bascule »), the steps not done, and the steps done, folded. It is only a display: the server checks everything again on confirmation. The switch is always manual (§16.4).

**Dernière bascule.** The page reads the latest switch for everyone back from the journal (`scout_year_public_activated`): « Dernière bascule : {ancienne} → {nouvelle}, le … par … ». Nothing new is stored for it; once the journal retention has purged that entry, the line is simply absent.

**The date separates the phases, and closes the public year to the import.** One admin-configurable parameter (day and month, 15 August by default, « Date d'encodage Desk ») separates the preparation phase from the Desk-encoding phase and marks which of the two the calendar is currently in. On this page it enables, disables or triggers nothing — see §16.4. It is also, with its companion « Ouverture de l'import pour l'année suivante », what decides which years the Desk import accepts (§7.1.2): from that date on, only the target year can be imported.

### 16.4 Manual transition only

The transition to a new public year is exclusively manual — step 14 is available year-round, and nothing switches the public year automatically. There is no switch window, no scheduled switch and no date-based fallback transition. What step 14 does require is a state, never a date: the staff year on the target, a successful import of the target, and no open registration request (§16.3).

This is deliberate: the "inscriptions" module vetoes step 14 while registration requests are still open (§19.2), and a date-driven automatic transition would have bypassed that veto — a calculated date can't be told "not yet". Manual and automatic are incompatible, so manual wins.

The Desk-encoding date of §16.3 does not reopen this question. On the transition page it labels phases: no step is disabled before it, none is triggered on it, and a malformed value simply falls back to the default rather than affecting the page. What it does decide is outside this page: from that date, the Desk import accepts only the year after the public one (§7.1.2) — it closes an import, it never switches a year.

Without an automatic catch-up, a unit that never runs the transition would stay on a stale public year indefinitely with no visible sign. The Année scoute page shows a non-blocking warning when the current public year is past its end date, inviting the admin to run the transition workflow — it never blocks anything and never changes anything on its own.

A freshly installed site with no public year configured yet still starts on a plausible year computed from the current date — this initial determination is unrelated to (and unaffected by) the removal of the automatic switch above.

### 16.5 Qui a accès pendant la transition, et à quelle année

Pendant la transition, le site a **trois** publics et non deux, et le troisième est celui qu'on oublie : le staff **sortant**, qui anime encore une section de l'année qui se termine et n'existe pas dans celle qu'on prépare.

| Audience | A un accès chef | Voit l'année |
|---|---|---|
| Staff **entrant** — animateur de l'année préparée, absent de l'année en cours | Oui, dès que l'année staff est activée | L'année préparée |
| Staff **présent dans les deux années** | Oui | L'année préparée |
| Staff **sortant** — animateur de l'année en cours, absent de l'année préparée | Oui, jusqu'à la bascule publique | L'année en cours, où il a sa section et ses animés |
| Membre ou parent | Non | L'année publique |

Deux animateurs voient donc, le même jour, deux années différentes. C'est voulu : l'en-tête du site indique toujours l'année effective. Un animé inscrit pour l'année préparée seulement peut se connecter, mais son espace reste vide jusqu'à la bascule.

**L'accès est décidé sur l'état du site, jamais sur la prévisualisation.** Les sources sont l'année publique, l'année calculée depuis la date et l'année staff — trois faits de l'installation. La prévisualisation, elle, est choisie par la personne qu'elle autoriserait et acceptée pour n'importe quelle année ayant existé : elle décide de ce qui est **affiché**, jamais de qui a le droit de le voir. Un rôle obtenu dans une année autre que l'année publique ne compte qu'à partir d'`intendant`, et une année à plus d'un an devant l'année publique — ou n'importe quelle année derrière elle — ne compte pas du tout. Voir ARCHITECTURE.md §4 « Scout year » pour le détail et pour ce que chacune de ces bornes coûte le jour où elle saute.

**Ce que la transition n'élargit pas**, c'est le contenu des écrans : aucune liste, aucun sélecteur, aucun tableau de bord ne fusionne jamais deux années scoutes. Qui peut ouvrir un écran est une question sur une personne ; ce qui s'y affiche est une question sur des lignes.

## 17. Registration module — staff-side request management (module registration)

A request's full life cycle after submission (§4.1's public form/tracking page covers the deposit itself): review, decision, communication with the family, reconciliation with the annual Desk import, and eventual retention/deletion. See ARCHITECTURE.md §8.36 for implementation detail.

### 17.1 States

Three progression states plus two exits:

| State | Meaning | Reached by |
|---|---|---|
| En attente (pending) | Received, not yet decided | Submission, or "revenir en attente" from any other non-final state |
| Acceptée (accepted) | Decided, not yet matched to a Desk member | Staff action |
| Encodée dans Desk (encoded) | Matched to a real, Desk-imported member — final | Automatic reconciliation at import, or manual linking (§17.4) — never a plain status change |
| Refusée (refused) | Decided negatively — final | Staff action |
| Retirée (withdrawn) | Abandoned, by the family or the staff — final | Staff action |

A final state (encodée, refusée, retirée) starts both retention clocks (§17.5). "Revenir en attente" is the only transition leaving a final state, and only from refusée/retirée/acceptée — never from encodée.

### 17.2 The decoupling rule

The tracking page (§4.1) never shows an acceptance or a refusal before the corresponding email (§17.3) has actually been sent — it shows "en attente" until then, regardless of the real internal state. The email must be one of the decision the request holds now: when a decision changes — accepted then refused, or accepted, put back « en attente » and accepted again — an email sent for the earlier decision announces nothing about the new one, and the family keeps seeing "en attente" until the new decision's own email has left. Staff-facing pages always show the real state plus whether/when the current decision's email was first sent, side by side; a resend never moves that date.

**A decision imported from the unit's old site** (chantier #1142, D2, §49.10) is the one exception: a request imported as accepted, refused or encoded had its decision told to the family by the old site, and its history holds a line « Communiquée par l'ancien site » instead of an email. That line makes the decision visible at once, exactly as a sent email does; no email of this site is sent, planned or pretended. It stops counting the moment the decision changes, like any email of an earlier decision.

### 17.3 Acceptance/refusal emails

Sent from the « E-mail de décision » block of a request's fiche (§17.6) or, while « Envoyer automatiquement les e-mails de décision » is on (§17.6, **Automatic sending**), by the site itself once the delay after the decision has passed — never at the moment of the decision. Each email's subject and body are customised on the Gabarits sub-page (§17.6); like the acknowledgement and the unit alert, both ship with a default text, so nothing has to be written before the first send. **The family's tracking link is one link per request**: its token is generated when the request is filed and is the very one the acknowledgement carried — an acceptance, a refusal, a resend, a retry after a failure and an automatic send all carry the same URL, and none renews, revokes or extends it. The link works for **18 months from the moment of filing** (calendar months, same time of day, the last valid day of a shorter month; the setting « Durée de validité du lien de suivi (mois) », 1 to 120, on Configuration › Réglages › Inscriptions applies only to requests filed afterwards, and the expiry is fixed when each request is filed); from the exact moment it expires, the public tracking URL answers the same « introuvable » as a wrong link, whatever the scout year, the in-year code, the status or a late filing. Expiry changes neither the request's state nor its retention, and does not affect the identified access by e-mail address; a decision email sent after the expiry still leaves, without a new token, and says the public tracking is no longer accessible. An email whose stored text has lost its tracking link is never sent: the attempt is recorded as failed with the reason (the acknowledgement is skipped, the request still filed). Resendable once sent; a delivery failure is shown to the staff member rather than silently recorded as sent, and can be retried. An acceptance email goes only to an accepted (or encoded) request and a refusal email only to a refused one. Both — and the receipt sent at submission — carry the unit in copy (`Cc:`), resends included, unless the « Copie des e-mails d'inscription » box of Réglages turns it off (§17.6); the unit alert, the reenrollment e-mails and the confirmation of a secondary tracking address never do.

Every email planned, attempted, sent, failed or resent is kept as its own entry of the request's history, never overwritten: a retry after a failure and a resend after a success each add one, and a send refused because the body was not written is recorded as a failure, never as a send. Two clicks at the same moment send one email. A change of decision cancels an email still planned for the old decision (« Annulé suite à un changement de décision »), and no email of an earlier decision can be started after the change; one whose sending was already under way at that instant finishes, is recorded, and still makes nothing visible to the family. The history is deleted with the request (§17.5).

### 17.4 Reconciliation and manual linking

At every Desk import, accepted requests for that scout year are compared against the freshly imported members by name + birth date. Exactly one match on each side migrates the request automatically: it becomes "encodée", any confirmed secondary tracking email moves to the real member's record, and the request's own page in Espace membres is replaced by the real member page (the fiche itself stays staff-visible, see §17.5). No match leaves the request as "acceptée", counted on the management dashboard as « Acceptées, pas encore dans Desk ». More than one possible match on either side (e.g. twins, or two families sharing a name) is never guessed — staff resolves it manually from the fiche (« Lier à un membre Desk ») by entering the child's Desk "numéro de tiers", which goes through the exact same migration as an automatic match, refusing an unknown number or one already linked to another request.

### 17.5 Retention

Two durations, both admin-configurable and both counted from the moment a request reaches a final state (never from its submission date):

| Setting | Default | Effect |
|---|---|---|
| Disparition de l'Espace membres | 3 months | A refused/retirée request stops appearing in the family's personal space (an encodée request disappears immediately, replaced by the real member page) |
| Suppression définitive | 2 years | The request row is permanently deleted, regardless of state, with the history of its acceptance/refusal emails |

A request still "en attente" or "acceptée" is never purged, however old.

### 17.6 Management page and fiche

**Management page** (Espace chefs d'U > Formulaire d'inscription, §4.4) — four sub-pages joined by one rail, none of whose boxes fold away, each with the full breadcrumb (Espace chefs d'U › Formulaire d'inscription › sub-page):

- **Tableau de bord** — four figures, four per row on a wide screen and two on a phone: the form open or closed; « Demandes en attente »; « E-mails de décision à envoyer », the accepted (or already encoded) and refused requests whose current decision's email has not been sent — planned, failed or never planned alike — exactly the decisions the family cannot see yet (§17.2); « Acceptées, pas encore dans Desk », the accepted requests not yet encoded. The three counts cover the current and the target scout year, never a past one. Below them, the capacity-verification table of the target year (capacity, projected headcount, accepted requests, remaining, and the same availability level shown to the public). No year selector, and no list of accepted requests awaiting Desk: the figure counts them, the Demandes list filters them.
- **Demandes** — the staff's internal notes on registrations, the state legend, a year selector (target year by default, plus the current and any past year still in the database — past years are consultation-only), the request list (searchable/filterable by state; the child's name opens the fiche, and the « Action rapide » column offers « Décider » on every pending request — « — » on any other, and nothing at all on a past year — see **Decision dialog** below; the fiche of a past-year request offers no decision button and no decision e-mail button either, and the server refuses every decision on it — dialog, fiche, bulk, e-mail, « Lier et encoder » and the automatic match with Desk — whichever page it comes from, #1936; a decision e-mail already planned before the year became past still leaves at its due date), and the non-final requests with bulk "tout refuser"/"tout retirer" actions (each behind an explicit confirmation showing the exact count affected; « Tout refuser » cannot be sent without the reason of its refusals, « Pas de place » or « Autre », which every request it refuses carries). A request's fiche is a sub-page of Demandes (breadcrumb Espace chefs d'U › Formulaire d'inscription › Demandes › Demande #…).
- **Gabarits** — the four emails of the request flow, as Configuration › E-mails shows them (the same list, editor, states and reset, narrowed to these four and open to the admin role): « Accusé de réception d'une demande d'inscription » (to the family, on filing), « Alerte à l'unité pour une nouvelle demande d'inscription » (to the unit's alert address, on every new request), « Acceptation » and « Refus d'une demande d'inscription » (to the family, from the fiche, or on their own after the delay while the automatic sending is on). Each row carries its description, its state — « Par défaut » (the text the site ships) or « Personnalisé » (the unit's own) — and links to its page, where the subject and the body are rewritten with the variables that email may carry, previewed with example values and sent as a test. The acceptance and the refusal ship saying respectively that the request « a été acceptée » and « n'a pas été retenue », with no reason. The acknowledgement, the acceptance and the refusal must contain « Lien de suivi de la demande » (`{{ lien_suivi }}`), marked « obligatoire » — the same link in all three (§17.3): a text without it is not saved, the message naming the variable, and a stored text that has lost it is not sent. The unit alert keeps the staff fiche's link and does not even offer the family's, which it could therefore never carry. « Revenir au gabarit par défaut » deletes the unit's subject and text, giving back a text with a working link. The re-enrolment emails are configured with the re-enrolment campaign.
- **Réglages** — opening and closing the form now, and its recurring yearly opening/closing dates, edited with native date pickers that show the next occurrence while only the day and the month are stored (the 29th of February is refused: a recurring date must exist every year); the in-year code, with what it is for; the box « Capacités par branche » (§4.1 form setup): the « Gérer les listes d'attente » checkbox, saved the moment it changes, then three bordered sub-boxes each with its own « Enregistrer » — « Décisions automatiques » (see **Automatic sending** below), the thresholds (a slider with two handles from 1 to 120 %, green « Oui » on the left, with a mark at 100 %, kept in step with the two number fields, which take what is typed as a draft and check it, rounded and bounded, when the field is left or Enter is pressed — an empty entry is ignored; a worked example translates both percentages into places for a capacity the chief picks, and a sentence explains what going beyond 100 % means), and the capacity grid, one row per branch × year of the journey (an empty box is « pas de limite », 0 closes the year, anything else than a whole number refuses the whole grid); the box « Priorités » (see below); and the box « Copie des e-mails d'inscription » — the switch « Mettre une adresse en copie », on by default, and « Adresse e-mail en copie », which left empty means the unit's own address (the « Email de contact » of the site's settings), saved together by one « Enregistrer » that refuses an invalid address and refuses to switch the copy on when no address can be resolved; the field is greyed out and kept while the switch is off. Age brackets are federation-fixed and shared with the Statistiques module, not something this screen configures.

**Automatic sending** (chantier #843, IT-09). The first sub-box of « Capacités par branche », « Décisions automatiques », with its own « Enregistrer »: the switch « Envoyer automatiquement les e-mails de décision » (off by default) and « Délai avant envoi », in hours (24 by default, a whole number from 1 to 720 — anything else is refused and nothing is saved). The switch can be turned on from the start — the acceptance and the refusal ship with a text — and turned off at any time. One email that cannot be sent — a broken mail server, an unreadable request — fails on its own, recorded with a sentence for the staff, and never holds back the others. Once on, every acceptance or refusal taken afterwards — dialog, fiche, « Tout refuser » — plans its email for the decision time plus the delay; changing the decision before then cancels it (« Annulé suite à un changement de décision ») and plans the new decision's email with a full delay again. Decisions taken before the switch was turned on are not planned: their email is still sent from the fiche. A request of a past scout year takes no decision at all any more (#1936). Turning it off cancels nothing: an email already planned leaves at its due date, which its fiche says, with « Envoyer maintenant ». The site sends the due emails itself (a scheduled task, checking at least every hour, at the due date when it is sooner), each exactly once — even after an interruption, a send whose outcome is unknown is shown « Envoi interrompu » and never repeated on its own — with the same template, the same copy to the unit and the same tracking link as a manual send; a text that has lost its tracking link is recorded as a failure, never as a send. Saving the sub-box says what will happen: from when the emails leave, or, when it is turned off, that the emails already planned still leave.

**Automatic acceptance** (chantier #843, IT-10). The same sub-box carries a second switch, « Accepter automatiquement les demandes « Oui » » (off by default), with its date of effect « À partir du » (a native date picker), saved by the same « Enregistrer ». It can be on only while waitlists are managed (no recommendation otherwise), and the automatic sending is on (an accepted family would otherwise wait for nothing): missing one, it is disabled, with the sentence of the mock-up naming what is missing, the server refuses it too, and nothing of the sub-box is saved; a date is required to switch it on, and one that is not a date is always refused. Turning « Gérer les listes d'attente » off switches it off as well — at once from this box, at the next hourly pass when it is done on the site's settings page — and turning waitlists back on does not switch it back on; unticking the automatic sending unticks it on the page. Once on, the site itself — a scheduled task, every hour — goes through each scout year still open to a decision (the current one and the target one, never a past one), branch × year of the journey by branch × year of the journey, along the recommendation's queue in its order: it accepts the first « Oui » request, recomputes the recommendation, accepts the next one, and stops at the first request that is not « Oui ». It never takes a year of the journey beyond its number of places except for a « Toujours Oui » request — so when « Oui » goes beyond 100 %, a « Oui » request that would exceed the capacity stays to decide by hand. A request filed before the date of effect is never accepted automatically (it is left aside without stopping the ones behind it, which were judged as if it were accepted), and neither is a request whose child already has a request refused in the same year (#1936: left aside the same way, the fiche saying « Une demande précédente pour cet enfant a été refusée le … » — it is not refused by the site, the family may have a legitimate reason to file again); « Peut-être » and « Non », possible duplicates and requests outside every age bracket never are either. Each acceptance is the same decision as a chief's — the email planned for now + the delay, cancelled by a change of decision — and is never taken over a decision a chief took meanwhile; the journal marks it « acceptation automatique ». A request the site cannot accept for an unexpected reason (an unreadable request) stays pending, the journal says so, and its year of the journey waits for a person while the others go on; a scout year whose recommendation cannot be computed is skipped for that pass, journaled, and the next one is still processed. Two passes close together, or overlapping, accept a request once. While it is on, the decision dialog says when a request will be accepted on its own (« Sans décision de votre part, cette demande sera acceptée automatiquement à la prochaine vérification du site, dans l'heure. »), or that the automatic processing will not take it (a possible duplicate, a request outside every bracket). Saving the sub-box says from when, and that the families receive the acceptance email after the delay.

**Recommendation** (chantier #843, IT-03). While waitlists are managed, every pending request of the current or the target scout year has a recommendation — Oui, Peut-être or Non — and a short explanation, for the staff only: no public page, tracking page or e-mail ever shows it. It is computed per branch × year of the journey, as a queue:

1. the requests matching a « Toujours Oui » criterion first, by date of filing — always Oui, and the only ones that may take a year past its capacity;
2. the others, sorted lexicographically by the « Classement » criteria in the order chosen, then by date of filing;
3. each one judged on the occupancy before it — the year's own occupancy (below) plus every request ahead of it counted as accepted — through the same two thresholds as the public level. The number of places is the limit that bites at the end of the ranking.

The three criteria are « Fratrie déjà dans l'unité » (the family declared a sibling who is still in the unit — an active enrolment in the current scout year or in the year the request targets, so a sibling already re-enrolled for that year counts and one with no active enrolment in either does not — one still enrolled this year but marked as leaving still counts; the fiche, the Passage page and the list and its export still show every declared sibling), « Ancienne demande restée sans place » (the same child — same name and birth date — had a request of an earlier scout year refused with the reason « Pas de place ») and « Ordre d'arrivée de la demande » (which can only rank, never be « Toujours Oui »). The « Priorités » box places them in three connected lists — « Toujours Oui », « Classement », « Désactivés » — with a locked line after « Classement », « Limite : le nombre de places de l'année de parcours »; by default the sibling criterion is « Toujours Oui », the old refusal then the order of arrival rank. The box stays editable while waitlists are not managed, and says it has no effect until they are. A possible duplicate — the same child filed twice in the same year — has no recommendation, except the one request of that child that stays: its oldest live request (pending, accepted or encoded), or the accepted or encoded one when the child already holds a place; a child born outside every age bracket has none either. With waitlists off, nothing is computed; a past year is consultation only. Every refusal stores a reason, « Pas de place » or « Autre », cleared if the request is put back in the pending list. Every screen that refuses asks for it — the decision dialog, the fiche and « Tout refuser » — and the server refuses a refusal without a valid one, changing nothing; a refusal recorded before reasons existed has none, and counts as neither.

**Decision dialog** (chantier #843, IT-04). « Décider » opens a dialog over the list: « Décider — {child} », the year of the journey (« Louveteaux · 1re année », as the list's « Créneau » column, the fiche, the export, the Passage page and the unit alert name it — « Hors des tranches d'âge » for a child born outside every bracket), the intended section and the date of filing; while waitlists are managed, the recommendation and its explanation on a background coloured by its level (green Oui, yellow Peut-être, red Non, grey when the request has none) and, for a possible duplicate, a warning naming the request it duplicates; the internal note (the fiche's own field, shown as stored); then « Annuler », « Refuser » and « Accepter ». « Refuser » does not refuse: it shows the reason, « Pas de place » or « Autre » — already « Pas de place » when the recommendation is Non — and becomes « Confirmer le refus », disabled until a reason is chosen. Two sentences say what happens to the e-mail: while the automatic sending is on, the date it would leave if decided now (« Si vous acceptez : l'e-mail d'acceptation partira le … », « Si vous refusez : l'e-mail de refus partira le … »); otherwise nothing leaves on its own, the e-mail is sent from the fiche — or, while a decision template is not written, that no e-mail can leave and the family keeps seeing « en attente ». The decision applies the same transition as the fiche, then saves the note when it changed; it is refused, changing nothing, on a request that is no longer pending or belongs to a past year. The list then comes back with its year and filters, and the confirmation every decision gives (see **Fiche** below).

**Occupancy and levels** (chantier #843, IT-02). The capacity-verification table counts, per branch × year of the journey, the **projected headcount** — the one projection of the Prévisions page (§19.1): every animé at their real year, those held back or moved ahead included; a child whose family has not answered the reenrollment counts as staying and is shown as such (« dont N sans réponse »); only an announced departure, by the family or by the staff, removes them — plus the **accepted requests**, each occupying exactly one place whether or not it is already encoded in Desk. The level is occupancy ÷ capacity read through two settings, « Oui jusqu'à X % de places occupées » (70 by default) and « Peut-être jusqu'à Y % de places occupées » (100), whole numbers from 1 to 120 with X < Y, bound included, « Non » beyond; an empty capacity is always « Oui », a capacity of 0 always « Non ». The public page reads the very same level — Oui = « Disponible », Peut-être = « Limitée », Non = « Complet ». With waitlist management off, the two thresholds stay displayed but disabled, their stored values kept, and they cannot be saved; no recommendation is computed.

**Export** (from the Demandes sub-page, `role_min: admin` — an export takes the role of the page it lives on, never a rung below it): the request list as a spreadsheet, **reflecting exactly what the screen shows** — the year selector, the state filter and the search all apply, and the button carries the number of rows that will leave, because exporting 200 requests while looking at the 12 pending ones is a surprise and the reverse is worse. It carries what the family submitted and what the unit decided: dates, states, identity, address, contacts, the requested and the offered section, the sibling count, the family's own remarks, and whether the decision email went out.

**The staff's internal notes are never in it.** Those are remarks about a family, and an exported file leaves every protection the site has: it travels by email, lands in a shared folder, and outlives whoever produced it. The journal entry records counters and the scout year only — never the search text, which is typically somebody's name. Every cell is written as text, so a remark beginning with `=` (a public form takes anything) opens as a remark and not as a live formula.

**Fiche** (one per request): fields in the same order Desk itself asks for them. Everything the family submitted is read-only except two staff-only fields — "section prévue" (the section actually offered, distinct from and never shown alongside the family's own "section souhaitée" to the family, restricted to the child's own age branch) and "tarif" (a household-size-based suggestion, always overridable, using the same estimation as an existing member's fee category — counting other accepted/encoded requests at the same address alongside existing members). A free-form « Note interne » (never shown to the family) completes the fiche, with a form and a button of its own, « Enregistrer la note », which never sends an email and never changes the status or the decision; it sits alongside the status banner and its available transitions. « Accepter » and « Refuser » there take the decision exactly as the decision dialog and « Tout refuser » do — one decision path for all three (chantier #843, IT-08); « Refuser » asks for the reason too, and a refused request shows it beside « Refusée » — on the fiche only. **After any decision** — dialog, fiche or « Tout refuser » — the confirmation answers « will an email leave? »: when the automatic sending planned it, « L'e-mail d'acceptation (de refus) partira le … » (« Les e-mails de refus partiront vers le … » after « Tout refuser »), with the reminder that changing the decision before then sends nothing; otherwise no email leaves on its own, so it says « Aucun e-mail n'est parti » and where to send it from (the fiche's block, read on the fiche; each request's fiche after a bulk refusal), or that the decision's template is still to write; either way the family keeps seeing « en attente » until then.

**Who decided** (issue #1456). Under the status, the fiche says who took the request's last decision and when: « Dernière décision le 29/11/2026 à 14:05, par Prénom Nom » — the account's first and last name — or « …, automatique » for an acceptance the site took itself (the automatic acceptance of the « Oui » requests). A decision is an acceptance, a refusal, a withdrawal or a return to « en attente », from the dialog, the fiche or « Tout refuser » / « Tout retirer », and the manual « Lier à un membre Desk » of a request that was not accepted; encoding an accepted request — at a Desk import or by hand — keeps the acceptance's author, and saving the note decides nothing. A pending request never decided, a request decided before this line existed and one imported from an old site show nothing. The line is on the fiche only, which is reserved to the staff that manages registrations; the family never sees it. Every such act is also journaled with the account that took it.

**« E-mail de décision »** (chantier #843, IT-08), on the fiche of an accepted, encoded or refused request — absent on a pending or withdrawn one, which holds no decision; on a request of a past scout year it only shows the history, with no button, and the server refuses every send (#1936). It is about the email of the decision the request holds now (« E-mail d'acceptation » or « E-mail de refus ») and shows one state: « Non planifié » (nothing sent or planned), « Prévu le … » (planned, with its due date — and, when the automatic sending has been turned off since, the reminder that it still leaves then), « Envoi en cours » (a send claimed moments ago), « Envoyé le … » (the latest send — the family sees the decision), « Échec le … » (the last attempt failed — the family still sees « en attente »), « Envoi interrompu » (a send claimed more than ten minutes ago that never reported back: whether it left is unknown), « Annulé suite à un changement de décision » (the email planned for the previous decision was cancelled and none is planned for the new one — with the automatic sending on, the new decision's email is planned at once and the block reads « Prévu le … » instead); « Communiquée par l'ancien site » (a request imported with its decision, §17.2: « Décision du … » when the old site gave the date, then « Aucun courriel n'est parti de ScoutMagic. La famille voit la décision sur sa page de suivi. » — no button, and the server refuses a send posted anyway); no state reads « à rédiger » any more, since the acceptance and the refusal ship with a text. Each state offers at most one button, each its own POST behind a confirmation and journaled: « Envoyer maintenant » (not planned, planned, cancelled), « Réessayer » (after a failure or an interrupted send), « Renvoyer l'e-mail » (after a success, with the unit in copy as the box sets it at that moment). A button the block does not offer at that moment is refused by the server too — a second « Envoyer maintenant » after the first went out never becomes a resend. Below it, the « Historique »: every planning, send, failure and cancellation of every email of the request, the earlier decisions' included, newest first, never rewritten; a failure shows the sentence written for the staff at that moment, never the mail server's own text.

## 18. Registration module — Départs, Passage, mailing list (module registration)

Two Espace animateurs pages that prepare the next scout year, plus an optional predefined list for the mass-mail module. See ARCHITECTURE.md §8.37 for implementation detail.

### 18.1 Départs

Espace animateurs, role `chief`. Scoped by section: an animateur/chief sees and can only act on the section(s) they staff; `admin`/`superadmin` see and can act on every section. For the selected section, lists this year's animés (never the section's own staff) with, per row, their year within their branch, a "won't be back next scout year" checkbox, and an optional comment that only appears once the checkbox is ticked.

The mark applies to the current scout year only and resets itself automatically at the next Desk import — it never needs to be manually cleared from one year to the next, and the page says so explicitly. Saving is automatic (no save button); the checkbox and the comment save independently of each other, so two people editing the same section around the same time never have one field's save overwrite the other's. The comment is encrypted at rest and never appears in the audit journal, an error message, or a section its author doesn't staff.

#### 18.1bis The reenrollment answer beside the box

Once the reenrollment campaign (§18.5) exists there are **two** ways for the site to learn that a child will not be back — a chief ticking the box, and a parent saying so — writing the same fact. Four rules keep it one fact:

- **The link runs one way.** A « quitte » answer ticks the box, a « réinscrit » answer unticks it. A chief moving the box never fabricates a family answer: an answer is something a parent said, and the family's own page reads it back to them.
- **The staff have the last word, and it lasts.** The answer owns the box only for as long as the box still holds what the answer last put there. The moment somebody on the staff moves it, their value is what every projection uses, and no later answer overwrites it — a chief who knows the family is wrong does not have to keep winning the same argument. Putting the box back where the automation left it hands ownership back, since the rule is « is the box still where I put it? », not « has a human ever touched this row ». The rule is decidable because the last applied value is stored (`registration_reenrollments.applied_leaving`); `leaving_marked_at` cannot answer it, being NULL both for « never marked » and for « a chief unticked it ».
- **Two comments, two fields.** The family's comment lives with their answer and is shown here **read-only and dated**, never editable or erasable from this page. `member_years.leaving_comment_encrypted` stays the staff's internal note, and its label says out loud that the family never sees it. An answer writes the flag alone, so it can never erase the note.
- **Counts at the top, decisions on the line.** A header line gives the number of rows where the box and the answer disagree, and the number of families still silent; a disagreeing row is flagged. Both are counts — who is leaving is a decision, and decisions belong on the line they concern.

The whole block is shown while a campaign is open, and afterwards for as long as answers exist. A unit that has never run one sees the page exactly as it was.

An automatic write is journaled — `member_leaving_set_by_family` and `member_leaving_cleared_by_family`, level `info`, **member id only**, never a comment — because a box that moves with nobody touching it is precisely what a journal exists to explain.

### 18.2 Passage

Espace chefs d'U, role `admin`, **not** scoped by section (splitting arrivals across sections needs to see the whole unit — the same reason it sits at the chef d'unité level rather than the same floor as Départs). Always targets the current public scout year **plus one** — never whatever year an admin happens to be previewing, and never a staff year override. This is a deliberate exception to the rule that otherwise governs every page on the site.

Two independent blocks:
- **New registrations**: accepted-but-not-yet-Desk-encoded requests for the target year, with the child's targeted slot, the section requested by the parent, any remarks, each declared sibling together with that sibling's own current section, and a "section prévue" picker — the exact same field shown on that request's own fiche (§17.6): editing it here edits it there, and vice versa.
- **Passages**: existing animés at the last year of their current branch (excluding anyone marked leaving in Départs, and excluding the oldest branch, which has nowhere further to go), grouped by their current section. Each row shows the animé's current year within their branch, everyone else at the **same address** (never called "fratrie" — a shared address can mean roommates or two families at one number just as easily as siblings, and is a different notion from the declared sibling links in the block above), and a destination picker limited to the sections of the branch they're moving into.

The destination chosen for a passage is stored by the module itself (keyed on the member and the target year), never written onto the member's Desk-sourced record — Desk stays authoritative once that year is actually activated and re-imported.

Above both blocks, a **statistics box**: one card per branch that has anybody in it, and inside each card one line per section — the projected total as a bar scaled to that branch's biggest section (so two bars in one card compare to each other, which is the only comparison the page invites), the girls / boys / non renseigné split as a 100 % bar **with the plain numbers written beside it** (a percentage alone hides that « 50 % » can be one child), and the certain / hypothèse split when the section really holds both. The number of people nobody has placed yet is a badge next to the switch; they are in no section's figures and would otherwise be invisible.

Two scopes, switchable: **« Effectif projeté »** (the default — what each section will actually hold) and **« Arrivées seules »** (only the people this page assigns: a branch change or an accepted registration). The second carries a warning, because it answers a different question: the animés who simply stay are not counted, so the view is for checking that arrivals spread evenly, never for judging whether the sections are balanced.

Every figure comes from the same projection the Prévisions page shows (§19.1, through the module's own `Api\ProjectedPopulationProvider`) — there is no second headcount, and the two pages cannot disagree about next year's Louveteaux. The box is recomputed **in the answer to a save**, not behind an endpoint of its own: one round trip, and no cached figure to go stale between a decision and its effect.

#### 18.2bis What the families asked for, beside the decision

Once the reenrollment campaign (§18.5) has run, each line carries what that family answered. A column from md up gives the read-only summary — the section they named, the « avec qui » names and whether each was recognised — and a full-width block under the line carries everything that can be acted on. It is a block rather than four more columns because these tables already scroll horizontally at 1280px, and four more would have pushed the assignment picker — the one control on the page — off screen at every width.

**Three owners, never mixed:**

- **The family's** preferred section and comment are read-only here, and dated. Correcting a parent's words on a staff page would be rewriting what a parent said.
- **The staff's** own reading of the wish is a separate value in a separate table. That is what lets a chief record a section for a family who never answered without an answer appearing where there is none — the same rule §18.1bis settles in the other direction.
- **The staff's** internal note is never seen by the family, never in an export a family receives, and never in the journal. Its label says so.

**A name is matched against the projected population of the arrival branch**, never against the whole unit: the children this one will actually be placed with are the only ones a typed « Léo » can mean, and scoping it there is what turns most ambiguities into a single match. Case, accents, punctuation and spacing are folded away by the site's one folding function; four spellings are tried, tightest first — « prénom nom », « totem nom », the totem alone, the first name alone — and the first that finds anybody wins, so a full name never also matches every other Léo. Several matches is the honest answer: the chief sees « N correspondances possibles » and picks one, which records their decision beside the raw name rather than in place of it.

**An optional AI re-reading** of the remaining free comments is offered when the `llm_connector` module is active and has a provider. It runs on an explicit gesture, never on page load, and the button says how many comments would be sent — because a family's comment reaching an external provider is a transmission (§RGPD). Each comment is sent **once**: the result is stored against a hash of the comment, so a family who edits theirs is re-read exactly once more. What comes back is shown **« à vérifier »** and is used by nothing until a chief confirms it. Negative wishes (« surtout pas avec X ») stay free text for a human to read, whatever channel they arrive through: they never feed a placement.

#### 18.2ter Répartir automatiquement

Two buttons above the tables. **« Optimiser la répartition »** opens a dialog announcing what the run will and will not touch — how many people are still to place, and how many assignments it will leave alone — and offering two methods:

- **« Souhaits et équilibre »** (the default): honours the wishes as far as the balance limits allow.
- **« Respecter les souhaits »**: everybody goes where they were asked to go, with no balancing at all.

One algorithm serves both — a greedy construction, then pair swaps with random restarts under a fixed seed — so the two can never disagree about what a wish is worth. It runs **synchronously, in the answer to the request**: no scheduled task, no polling, no waiting banner. That is a constraint on the algorithm rather than a wish about the interface; a strict budget guarantees an answer whatever the roster size, returning the best distribution found so far rather than an error.

**It never touches a line that already carries a section.** There is no record anywhere of who assigned what — deliberately, and the reset button has none either — so « chosen by hand » is read the only way it can be without inventing one: a line with a section is kept, a line without one is placed. A chief who wants everything reconsidered presses « Réinitialiser » first.

**Two hard limits, per branch**, both read as the spread between the fullest and the emptiest section, `(max − min) / max`, against `passage_max_section_imbalance_percent`: the number of **first years**, and the **total headcount**. When they cannot both hold, the first-year limit wins and the result says so — « écart d'effectif de 83 %, au-delà de la limite de 30 % — nécessaire pour répartir équitablement les premières années ». When even the first-year limit cannot hold, the least-bad distribution comes back with its own sentence. **The button never refuses to answer.**

**The score is lexicographic**, in this order: the section a family explicitly asked for, then siblings in the same section, then friend wishes. Lexicographic and not weighted — weights would let two friend wishes outvote a family's explicit request. « Siblings » means the links declared on a registration request and the « même adresse » link for branch changes, used exactly as the page shows them; `passage_keep_siblings_together` switches the criterion off. Only wishes **matched to exactly one member, or disambiguated by a chief**, count: never a raw name, never something the AI read into a comment and nobody confirmed, never a negative wish. The girls/boys mix is not in the score and stays displayed as it is.

**« Réinitialiser »** empties every destination of the target year, then puts back the ones that were never a choice — a branch with a single section — which is exactly what the hourly auto-assign already does. Everything is written in one transaction: a distribution half applied is worse than none. The statistics box (§18.2) is recomputed in the same answer.

### 18.3 Mailing list for the mass-mail module

When the mass-mail module (§4.3) is also active, its "nouvel email" list picker gains one extra, non-editable entry: **"Inscriptions {année scoute cible}"** — always named after the target year (never reused across years), containing every request that has been both accepted and encoded into Desk for that year (a still-pending, refused, or withdrawn request never appears). Its member list is recomputed at the moment an email actually sends, never fixed when the email is drafted. Available only to a chef d'unité (or above), same as the mass-mail module's own unit-wide lists. If the inscriptions module is disabled, this entry simply doesn't appear and the mass-mail module works exactly as it does today; if the mass-mail module is disabled, nothing changes on the inscriptions side.

Sending both this list and, separately, a section list that now includes the same newly-encoded child will reach that family twice — the same is already true of any two overlapping mass-mail lists today, so this isn't a new failure mode, and no automatic cross-email deduplication exists (or is planned) to prevent it.

### 18.4 Sending to a scout year that has not happened yet

A mailing list has no scout year of its own — it is a set of criteria, and the year is chosen on the composition page. Ticking a year **after the public one** raises a warning there, and only there: shown for the current year it would be permanent noise, and permanent noise is not read when it finally matters. The configuration page says the same thing once, where lists are defined, since it has no year to name.

Two wordings, because there are two situations. With the registration module enabled the audience is the **projection** (§19.1) — decided passages, accepted registrations, announced departures — and the warning says it is incomplete until Desk is encoded. Without that module there is nothing but Desk, and the warning says the list will only be right once next year is fully imported.

The projection also becomes the source of the recipients themselves for the two lists a population answers — a section's list and "tous les membres actifs" — which is what makes next year selectable at all before a Desk import (it used to be locked until one had happened). « Les chefs » and a custom list are deliberately left on Desk: a projection is animés only and carries no FONCTION, so it has nothing to say about either, and answering them from it would be inventing recipients.

Only projected people who **already have a Desk identity** become recipients. An accepted registration nobody has encoded yet is a real future member and the warning names it — « des destinataires peuvent manquer » — but the address expansion, the recipient rows and the one-click unsubscribe link are all keyed on a member id it does not have.

### 18.5 Réinscription — the family's own answer

Each year the unit asks the families of its animés whether the child comes back. The answer lives in the module, keyed on the member and the target scout year, and **the absence of an answer is a state of its own** — nothing is stored until a family answers, which is also how "who is still silent" is known.

An answer carries the decision (revient / ne revient pas), the preferred section when there is one to choose, an optional free comment, and the « avec qui » names. The **wish cap is a setting** (3 by default), revalidated server-side and applied silently: a form that posts more names has the extra ones dropped, never refused. Lowering the cap afterwards deletes nothing — it stops using the extra entries, and raising it again brings them back.

A name is a free-text mention of **another family's child**. It is resolved once, server-side, by a deliberately forgiving match (case and accents ignored, a full name preferred over a shared first name), and the outcome — one match, several, or none — is recorded rather than reported. Several matches is the honest answer, never a guess.

The same « avec qui » fields appear on the public registration form, under the same rule: they are shown only once the birth date says which branch the child joins, and only when that branch has more than one visible section.

The family's answer sets the departure flag of §18.1; the staff may correct it and their decision is what counts, but the family's own answer is never modified or erased by that correction.

**The campaign itself** runs on a recurring MM-JJ window (1 March → 15 May by default), set on Espace chefs d'U > Réinscriptions. **There is one campaign at a time, the target year's** (issue #796): the families are asked about the scout year after the public one, and that year's campaign is the last window that opens before that year begins on 1 September — the campaign « pour 2027-2028 » closes on 15/05/2027 with the default dates, and on 15/12/2026 for a window opened on 1 October and closed on 15 December. It is that campaign before its dates, during them and after them, until the public year moves on; on that day a campaign still running ends without a closing e-mail and the next year's takes over. The manual switch counts only for the target year it was turned on for (issue #1435): one left on across that day — reopened for a late family, or a close the scheduled task missed — opens nothing for the new year, accepts no answer and ticks no departure box, until somebody opens the new campaign; the next hourly pass turns it off and journals it once (`reenrollment_campaign_superseded`). A scheduled task opens and closes it, and **a missed date is missed** — there is deliberately no catch-up, unlike the public form's own scheduled opening: a campaign that opened four days late would announce a deadline closer than it says. The miss is nevertheless written down (issue #1500): the hourly pass journals `reenrollment_step_missed` (`warning`: `step` — `opening`, `reminder` or `closing` —, `planned_date`, `target_year_id`) once per campaign and per step, the same « manquée » the configuration page shows. A send journals `reenrollment_emails_sent` with `families`, `skipped` and `failed` (the addresses the transport refused; `warning` when above zero, never an address), and a send queued then stopped because the e-mails were switched off journals `reenrollment_emails_stopped` (`warning`: `reason` `emails_disabled`, `pending`). The manual switch opens and closes that one campaign: opened by hand, it opens now and keeps the close date, reminders and closing e-mail of the settings, however far off; it never touches the applied-on markers, so it can neither make a scheduled transition fire twice nor stop it firing at all.

Four e-mails go out, each declared in the module's `emails` section and rendered through the shared register (ARCHITECTURE.md §8.7bis), so a unit can reword any of them: **ouverture** (every family), then **deux rappels** and **clôture** (whoever still owes an answer). Every e-mail names its campaign's year, the same in May and in October. Three rules govern them:

- « having answered » means having answered for **all** one's children — a family who answered for two of three is still reminded, and the reminder names only the child who is missing;
- **one e-mail per address**, listing the children concerned, never one per child;
- a reminder whose computed date falls **before** the opening is skipped outright, never sent late.

Each e-mail goes out **once per campaign**: reopening a campaign whose opening e-mail left writes to nobody, closing again a campaign whose closing e-mail left neither, and a campaign that has not begun — or whose close date is behind us — is told nothing when it is closed, and nothing is announced to a campaign with no family left to write to. Every transition and every send is guarded by a marker keyed on the campaign's own close date: `poor_mans_cron` only advances on page visits, so each of these may be attempted many times in a day or not at all, and none of them may happen twice. The sends are batched and re-scheduled, with the cursor keyed on a family's own smallest member id so a batch never splits a family in two.

**The staff's page has two sub-pages** on one rail, its breadcrumb carrying every level (Espace chefs d'U / Réinscriptions / Réglages):

- **Tableau de bord** (`/config/reinscription`) — « État » (open or closed, the answers counted, never named) and **« Relancer maintenant »**, which describes the target year's campaign step by step: each of the four e-mails says what went out and when, or what is planned and for when — or that its date was missed, that it is skipped because it falls before the opening, or that the e-mails are switched off. Between two campaigns one grey line says how the previous one ended — only when it really ran, and on the day it really closed. The button queues the send to whoever has not answered, leaving within minutes; its question counts them and reads the same steps as the box, so the two never disagree. With the e-mails off, every step not yet sent says « Désactivé » (one already sent still says when) and the button is greyed, with a link to the settings.
- **Réglages** (`/config/reinscription/reglages`) — the dates, the reminder delays, the e-mails switch and the manual switch, which names the campaign it opens.

**Every save that changes something is confirmed**, and the confirmation always answers one question: does an e-mail leave? Yes — how many, which, to whom, and the button reads « Enregistrer et envoyer »; no — « Aucun e-mail ne partira », and why. It names the campaign concerned, with its year and dates, and lists what changes. A save that changes nothing asks nothing. The server holds this rule, without the script too, and refuses a confirmation given to a question that is no longer the one being asked. After the save, the page says what left and what did not.

**States on the family's side**: before the opening the menu entry is not there at all; during, the answer is theirs to give and change; after the closing the page **stays**, read-only, showing the answer given and inviting them to contact the staff — making it disappear would tell a family who had answered that their answer went with it.

## 19. Registration module — Prévisions and the year-transition veto (module registration)

The module's last piece: a read-only headcount projection for next scout year, and a hard block on transitioning the whole site to it while registration requests are still open. See ARCHITECTURE.md §8.38 for implementation detail.

### 19.1 Prévisions

Espace animateurs, role `chief`, **not** scoped by section, same "public year plus one" targeting as Passage. Read-only — nothing on this page writes anything.

The projected headcount for next year combines, without counting anyone twice:
1. Whatever is already re-imported from Desk for next year, if an import has happened — real, certain data.
2. Minus animés marked "won't be back" (Départs).
3. Plus passages, placed in their chosen destination section.
4. Plus accepted-but-not-yet-encoded registrations, placed in their chosen "section prévue".

The page also charts, per branch and year of the journey, the projected headcount (accepted requests included) against the configured capacity, all rows on one scale, with the typical birth year, the free places or the excess and the public availability level — the figures of the Inscriptions page.

A registration already encoded into Desk and reimported exists as a real member, not as a pending request any more — it is counted once, through source 1, never also through source 4.

Every number on the page distinguishes what's **certain** (already in Desk) from what's a **hypothesis** (a passage or registration not yet encoded, even once a destination has been picked) — a small icon/label pair next to every count, not just a one-time notice at the top.

A passage without a chosen destination, or a registration without a chosen section prévue, lands in a separate **"Non attribués"** card rather than any real section: still counted in the unit total and in the birth-year pyramid, counted in no real section, split by its two possible origins (passage / registration), with a direct link to the Passage page to resolve it. This card empties out as staff make decisions on Passage — an unintentional indicator of how trustworthy the rest of the page's numbers currently are.

The page shows: four headline numbers (projected total, variation vs. the current year, announced departures, new entries); for each section, a segmented bar showing the split by year within branch (a section top-heavy with its oldest year is a section about to empty out) and a single divided bar for the girls/boys balance with percentages; and one population pyramid by birth year across the whole unit (a dip in a given birth year foretells a section thinning out two or three years from now).

This page's charts are its own — it does not depend on, and works identically whether or not, the Statistiques module (§4.3) is installed or enabled.

### 19.2 Veto on the year transition (Espace chefs d'U > Année scoute, §16.3)

While the Inscriptions module is active:
- **Step 14** (activate the public year for everyone) is **refused** — checked on the server, not just by disabling the button — as long as any registration request is still `pending` or `accepted`, whichever scout year it originally targeted. The refusal states how many requests are blocking and links to the registration management page, which is where they're resolved individually or in bulk ("tout refuser"/"tout retirer", §17). The veto is one of step 14's three hard blocks (§16.3), and the review before the switch lists it with the others.
- **Step 9** (activate the staff year) shows the same count as a plain, non-blocking reminder — it happens much earlier in the season and staff need time to work through the backlog, so the veto never stops it. Step 3 recalls it too, separately from its own checks.

If the Inscriptions module is disabled or not installed, the veto does not exist: no request count is shown and none blocks anything. Steps 9 and 14 keep their other hard blocks (§16.3).


## 20. Groups module — private discussion groups (module groups)

Private group conversations for the unit: one group per section, created automatically, plus invitation groups a chief opens for anything else (a camp staff, a working group, a project). Not a social network — there is no directory, no public group, no self-join and no join request. A group is invisible to anyone who is not in it.

### 20.1 Who is in a group

Two sources, both resolved at every page load rather than copied anywhere:

- **A linked section.** Everyone with a membership period in that section, for the group's scout year. A Desk import that moves a member between sections therefore takes effect immediately, in both directions.
- **An explicit invitation.** A chief invites a member (or a whole section) individually, and chooses whether to notify them — by default an invitation notifies nobody. The same row carries the moderator flag.

A section group is tied to its scout year, which is what keeps last year's group readable by exactly the people who were in it. An invitation group is tied to a year only if the chief wanted it. A site admin is an implicit moderator of every group; a chief who is not a member of a group does not see it.

**A group is read as a member and acted in as a login.** Everything somebody does here belongs to the email address they are identified with: messages and comments are signed by it (there is nothing to choose when publishing), and **the moderator role is granted to one address, not to a member** — two addresses can reach the same member, and naming one moderator never makes the other one too. A member with no account cannot be a moderator: moderating is something one logs in to do.

### 20.2 What a group holds

Posts (up to 5000 characters, up to four photos or videos, an optional poll, and at most one link with an automatic title/description/image preview), one level of replies (up to 2000 characters, at most one image — replies are never nested), and six fixed reactions (👍 ❤️ 😂 😮 😢 👏), one per person per item. There is no separate field for a link: the first URL typed anywhere in the message is detected automatically, previewed live while composing, and removed from the stored text once its preview card is attached — the card represents it from then on. An author may edit their own post or reply for 15 minutes; an author or a moderator may delete one at any time. Publishing brings the new message into view rather than leaving the author looking at the composer.

**Who may publish is the group's own choice**: every member (the default), or its moderators alone — an announcement group, where one voice publishes and everybody answers. The restriction is about starting a conversation and nothing else: commenting, reacting and answering a poll stay open to every member either way. Staff d'U publishes in every group without being granted anything, being an implicit moderator of all of them.

**A group has one pinned message at a time.** Pinning a second takes the pin off the first — the moderator is told which message that is, and chooses how long the new one stays up (a day, a week, a month, or until a moderator takes it down) before it happens. A pin that reaches its deadline lapses on its own, and the message becomes an ordinary one again.

**Writing somebody's name calls them.** An "@" followed by a person's name in a post or a reply notifies them, and the site resolves it **from the stored text, server-side, every time** — the composer's autocomplete is a typing aid and nothing more. What an "@" may name is the group's own current membership and never anything wider, so a message can neither notify nor confirm the existence of somebody the writer could not otherwise see; it names the **person**, by the name their account carries ("@Marie Dupont", not a totem), so mentioning a parent of three does not mean knowing which of the three to type, and one message may name at most ten people — past that the writer meant "everybody" and should have said so.

Two dialogs answer "who": **the reaction tally** opens on who reacted and with which emoji, to any member of the group; **« vu par N »** opens on who has opened the group since the post was published, and only its own author may ask. "Seen" is exactly that — the group was opened after the message went up — never a per-message read receipt, which would cost a row per member per message to say something less true than it looks.

**A group tied to a scout year carries its own year in its name** — "Louveteaux (2025-2026)" — wherever it is written: the list, the group's own page, its members, reports and gallery pages, the breadcrumb. Its own year, whichever year the session is in: next year's group prepared for the staff, this year's and the archives of earlier years are therefore told apart at a glance. A group tied to no year has nothing to add.

Photos and videos live in a gallery album belonging to the group, never listed in the unit's own gallery and readable only by the group's members. "Galerie du groupe" shows them all on one page.

**A lost answer never doubles an action** (issue #1896). On a phone a message can reach the server and its answer be lost on the way back. A message or a reply sent again after that — the same text — is the one already published, never a second copy, and nobody is notified twice. A reaction or a poll answer asks for the state the member chose ("put it on", "take it off"), so a retry, or the same request sent twice, lands on that state instead of undoing the first one. A second tap is a new choice: the button already shows the first one, so the second asks for the opposite, as the screen says. When an action gets no answer the site says so, and says the action may have been recorded; it never sends it again on its own. A reaction or a poll answer shows at once, counts and percentages included, before the server has answered; several quick taps on the same item reach the server in the order they were made, and what stays on screen is the server's answer to the last one. If the server refuses, or does not answer, the item goes back to the last state the server confirmed and the reason is shown. A message or a comment shows in the conversation the moment it is sent — to its author only, marked « Envoi en cours », with no action on it — while the form keeps the text, photos and poll until the server answers; nobody else sees it and nobody is notified before the server has recorded it. A refusal takes it away again and the form still holds everything, with the moderation's rewording when it offered one; a lost answer says the message may have been published, and sending it again unchanged does not publish it twice. An edit shows its new text at once, as plain text, until the server's rendering replaces it; a refused or unanswered edit puts back the last text the server confirmed and reopens the form with the member's text. A deletion, once confirmed in its dialog, takes the item off at once and only puts it back if the server refuses or does not answer.

**On a wide screen the conversation stops filling it.** From a tablet in landscape upwards, the feed keeps a reading width and the space beside it becomes a side column: the group's search box, its members with their photos and a link to the full list, its latest photos — shortcuts to the "Membres" and "Galerie" pages the header already offers, not pages of their own. A message's photos are shown smaller there for the same reason: one photo used to be nearly as tall as the screen it was read on. On a phone nothing changes — a photo takes the width, which is the right size there.

### 20.3 Reporting and moderation

Any member may report a post or a reply, once, from the "…" menu on the item. Past a configurable threshold (2 by default), the item is hidden from everyone except the group's moderators. **Moderators have a page of their own** ("Signalements", reachable from the group's header as soon as there is something on it) listing every reported message — a reported comment appears through the conversation it belongs to — where they hide it by hand before any threshold, ignore the report (which also protects the item from a later automatic hiding), restore a hidden one, or delete it. **A moderator may never restore an item they wrote themselves** — another moderator, or a site administrator, has to; deleting their own content stays allowed. When the reported item was written by one of the group's own moderators, the report additionally reaches every site administrator, so the group's own moderation is never the only judge of a complaint about itself. The item's author is never told their content was reported. **Hiding is the maximum automatic consequence — nothing is ever deleted without a human deciding.** A restored item is never auto-hidden again, however many further reports arrive. The reporter is told nothing about the outcome, and who reported an item is never revealed to anyone.

When the AI connector module is active, a post or reply is checked before publication for personal attacks or disrespectful language, and its author is offered a rewording. The check fails open: no provider, a timeout or an error all mean the message is published unchecked. A refused message is never stored anywhere — it is handed back to its own author and nowhere else.

### 20.3bis Polls

A message may carry a poll: a question and from 2 to 10 answers. The composer always keeps one empty answer box waiting at the end — typing in the last one adds another, clearing one takes the spares back — so a poll grows as it is written and never shows a form full of blanks.

Two choices belong to the poll itself, made when it is written:

- **Who counts as one voter**: the connected person (the default — one answer per email address), or the member. Per member is what a parent of several children needs; when their account is linked to more than one member the group counts, a small dialog asks whose answer is being given at the moment of voting. **Which of their members the group counts is the group's own affair**: a section group asks its section's question, so only the children who are in it may be answered for; any other group — a camp staff, a project, the whole unit — draws no such boundary and offers every member the account reaches, the group's own first. A family of four reachable through one address therefore has four answers to give when the unit asks, and two when their own section does. The dialog says which is which: the members the group holds first, the others under a heading of their own (« Dans ce groupe » / « Hors de ce groupe »), and no heading at all when everybody is on the same side.
- **How many answers each voter may give**: one (the default, changeable at any time) or several, where tapping an answer again takes it back.

Results show how many people (or members) answered, never who answered what.

### 20.4 Notifications

Six types, all optional per member except one: a new post in one of my groups, a reply to my post, a reaction to my post or reply (debounced, so a burst of reactions is one notification), **being named by an "@" in a message or a reply** — the one to keep when the notification for every new post has been switched off — an invitation to a group (sent only when the person inviting asks for it), and — for moderators only — a report needing attention, whose in-app channel cannot be switched off. No email is ever sent for any of them. **Only somebody who can open the group is told, judged in the year their own session is in** (issue #1539): during a year transition the animateur already working in the next year and a family still in the current one are each asked in their own year, so a family whose child joins the section only next year hears nothing yet, and one whose child is in it this year is told.

### 20.4bis Managing a group

| Action | Who | Rule |
|---|---|---|
| Modifier le groupe | Moderator | Rename it, describe it, and choose who may publish (all members, or moderators only). An **invitation** group may also be linked or unlinked to the current scout year (same effect as the checkbox at creation); a **section** group's year always follows its section and is never editable here. |
| Épingler un message | Moderator | One pinned message per group, for a chosen length of time — see §20.2. |
| Modifier les membres | Moderator | Invite a member or a whole section; grant or revoke the moderator flag; remove an invited member. |
| Quitter le groupe | Any invited member | Deletes their invitation; access is lost immediately and coming back needs a new invitation. A membership that comes from a **linked section cannot be left** — it follows the Desk import. The **last moderator** may not leave until another one is appointed; site admins do not count. Their existing posts and replies stay in the group. |
| Archiver | Moderator | Moves the group to « Archives » at once, whatever its year (or none): read-only from then on, still fully visible to its members. |
| Rouvrir | Moderator or site admin | For a group of the current scout year, of a future one, or of no year — a past-year group stays archived, whatever year the session previews. Reopening puts it back in the current list and restarts the inactivity clock, so the nightly task does not archive it straight back; archiving it again later starts a new archive date. Content already deleted by the retention purge does not come back. |

An administrator caps how many **open, non-section** groups one person may have created (5 by default). Section groups are created automatically and never count; an archived group stops counting. The cap applies to administrators too.

### 20.5 Lifecycle and retention

Four nightly tasks, each with its own admin-configurable duration and none of them overridable per group:

| Task | Rule |
|---|---|
| Create section groups | One group per visible, active section per scout year, Staff d'U included — **for the years people are served, and those only**: the public year, plus next year once it is activated for the staff (§16), which already demands a successful import; the page creates the group of the year its session is in when the list is opened, so a missing group heals itself. A year that merely exists — Finances declares the next two ahead — gets no group. **A section has one group per year**, even when the task, a page and a chief try at the same moment: a chief asking for one that exists is taken to it when they can read it, told it exists otherwise, and gains no moderation either way. Idempotent. Groups created before this rule are left as they are. |
| Archive inactive groups and ended years | A group with no post, reply or reaction for `groups_inactivity_close_months` (12 by default) is archived: read-only, still fully visible to its members. A group that never held anything is counted from its creation. The same task archives the groups of a scout year that has ended, judged against the public year, never the year a session previews; a group of no year or of a future year is never archived for its year. A moderator may also archive a group by hand. All three give the same state, « Archivé », and an archive date the task never rewrites. |
| Purge posts | A post is deleted `groups_post_retention_months` (24 by default) after its last activity, with its replies, reactions, reports, media and cached link image — the files themselves, not only the rows. A pinned post is never purged, at any age; a pin whose deadline has passed is not one any more (§20.2). |
| Purge archived groups | An archived group is deleted `groups_closed_purge_months` (12 by default) after its archive date, whatever archived it, gallery album included. A group of the current or a future scout year is never purged. The task and setting keys keep their historical names: installed sites have tasks scheduled under them. |


## 21. Usage statistics, support package and support dashboard (core + module support_dashboard)

Three responsibilities that are deliberately **separate**, because each answers a different question, each has a different audience, and each fails independently of the other two. Conflating them is how a diagnostic archive ends up being transmitted automatically, or a telemetry switch ends up disabling a support tool.

### 21.1 Usage statistics — what an installation reports, once a day

An installation sends a small aggregated report to a configured destination, at most once per 24 hours. It exists so that a maintainer receiving a bug report can answer "what is actually running over there?" — PHP version, database engine, which modules at which versions, which hosting layout, real cron or poor-man's cron.

**It is not anonymous, and the page says so in as many words.** The report carries the instance's own URL, because a report you cannot tie back to a site you are supporting is close to worthless. It carries **no member data of any kind**: no name, no email, no section, no individual activity, no file content, no module configuration value. Counts of active members and active sections are just that — counts.

The switch is on the Support page, on by default, and offered again as a pre-checked box during first-time setup with a "voir ce qui sera envoyé" disclosure. **Turning it off disables sending and nothing else**: the Support page, the JSON preview and the support package all keep working. Nothing is ever sent retroactively for a period during which reporting was off.

**Where the report goes is not a unit-level choice** and appears nowhere in the interface — not as an editable field, not as displayed text. Changing it means standing up another receiver, which is a deployment act by whoever runs that receiver.

**A superadmin can send one report immediately, from the Support page, to check that reporting actually works** rather than waiting a day and re-reading a status panel. The manual send ignores the once-a-day interval and is the one case allowed to send to this installation itself — which is how the receiver's own report reaches its dashboard at all, and the only end-to-end check of the intake endpoint there is. It still respects the switch, still refuses from a non-public host, and still stands aside during maintenance; and it never overwrites the last-send state, which describes the *automatic* reporting.

A send is skipped, never retried within the day, when: reporting is off; the installation is in development-update mode; its `base_url` host is not publicly resolvable (localhost, a bare IP, a `.local`/`.test`/`.localhost`/`.invalid`/`.internal` name); the installation *is* the receiver; a maintenance operation is in progress; or a send already succeeded in the last 24 hours. Skips are journaled with a reason; a skip is not a failure. There is deliberately **no "next scheduled send"** anywhere in the interface.

### 21.2 Support package — a diagnostic archive the unit sends by hand, or not at all

A superadmin can generate a ZIP of diagnostics on demand: the same statistics document, a database **structure** dump with no application rows, the settings, the last 48 hours of the event journal, the declared scheduled tasks, `phpinfo`, a filesystem listing, external-command availability, `.htaccess` files and readable logs.

**Nothing is transmitted automatically** — no mail, no scheduled upload, no pre-filled attachment. The archive is generated locally, kept encrypted at rest, downloadable only by a superadmin, replaced each time a new one is generated, and purged after seven days. Exactly one is kept. It **can** be transmitted, by one deliberate act and no other: attached to a support ticket the administrator has just opened, after the page has listed in French what the archive contains and how big it is, and after an acknowledgement checkbox verified on the server. The upload is a separate call from the ticket, so a failure leaves the ticket intact and marked « archive non transmise », with a retry; being transmitted never extends the archive's seven days, and the receiver keeps it encrypted, superadmin-only, exactly as the installation that produced it did.

**Le paquet disponible affiche sa date ET son heure de génération, sur l'heure locale du site.** Cet horodatage est le seul de la page stocké en UTC ; affiché tel quel, il donnait une heure décalée d'une ou deux heures sur celle de l'administrateur, et sans heure du tout il ne disait pas si l'archive datait de ce matin ou de la veille au soir.

The page warns, **before** any action, that the archive can contain information specific to the system, that it is not intended to contain personal data but that this cannot be guaranteed, and that its contents should be checked before sending — particularly the PHP information, the access and error logs, and the filesystem diagnostics. `phpinfo` is captured without its variables section, so no live session cookie or environment credential is in it. There is deliberately **no bug-report form**: no name, no contact email, no incident description.

Each collector runs in isolation. A collector that fails, or that cannot run on a given host, is recorded in `collection-status.json` with a reason and never prevents the archive from being produced — on constrained shared hosting several will report "unavailable" permanently, and that is an expected result.

### 21.3 Support dashboard — what the receiver does with the reports (module support_dashboard)

This is the other end of §21.1, and the whole of the `support_dashboard` module. **It exists on exactly one installation**: the module declares `"visible_when": ["statistics_receiver"]` and is filtered out of module discovery on every installation that is not the configured statistics destination — routes, menu entry, registry row and scheduled tasks all follow from that single filter. Whether an installation is the receiver is decided from its own configured `base_url`, never from the `Host` header of a request, and an unparseable `base_url` matches nothing: "unknown" must never read as "yes".

**The intake.** `POST /api/statistics` is public because its caller is a machine with no session — one of the codebase's four deliberate CSRF exceptions. It refuses anything that is not HTTPS, caps the raw body before parsing it, rate-limits per source address (storing the address's blind index, never the address), and only then reads the bearer secret and validates the document's structure. Authentication is **trust on first use**: an unknown installation id registers itself, its presented secret is stored hashed, and every later report is verified against that hash. The secret is never stored in clear anywhere — not in a column, not in the journal, not in a response. A stranger can therefore register a fake installation, which is noise a superadmin deletes; nobody can ever take over a real one.

**A newer sender is never a rejection.** An unrecognised field is kept verbatim in the stored raw JSON, warned about in the journal (bounded — a stranger's field names are not mirrored wholesale into the event log) and ignored for processing. A missing field is stored as `NULL`, never `0` and never `false`, and every denormalised column is rewritten on each report including with `NULL`, so a sender that stops being able to measure something stops reporting it rather than freezing its last known value. A value a column cannot hold — a negative counter, an impossible date, an `instance_url` that is not `http`/`https` — is resolved to that same `NULL` rather than turned into an error on a route whose only contract is a status code. The response is a bare 204: an unknown installation and a wrong secret are indistinguishable from outside. A rejection is journaled with the source address and a fixed reason category, never free text.

**One state per installation, and no daily history.** Each accepted report overwrites the previous one.

**The menu entry is « Supervision », and the three screens under it are tabs.** It read « Support » — the same label the unit's own support page carries — so the one installation that has both showed two identical lines under Configuration, in the same group, going to two different places. The unit's page exists everywhere and keeps the name; the receiver's, which exists on one installation, is the one that moved. « Tableau de bord », « Tickets » and « Correspondances » are sub-pages of that single entry, rendered by the site's shared sub-navigation component like every other module's, not by a second one of its own. « Tickets » and « Correspondances » each name the page they hang under in their breadcrumb — an `ancestors` entry, which renders as a link back, and not a `parents` entry, which names a MENU and would render « Supervision » as inert text. The dashboard is that page, so it declares its `Configuration` menu parent and no ancestor: nothing can be its own ancestor.

**The dashboard** (`superadmin`, under Configuration) shows one row per retained installation. **No view state is remembered between visits** — filter, search, sort, page and history period live in the query string and nowhere else, so the page never opens on somebody else's stale filter and it sets no cookie; with no query string it always opens the same way, on the active installations, most recently received first. **An absent value is shown as "Non renseigné", never as `0`, "Non" or "Désactivé"** — it is left out of a total rather than added as zero, and it sorts last in both directions, since burying an unknown at the bottom of a descending sort would be the same lie as showing it as a zero. Reports come from installations of differing versions, so "this sender could not measure it" is a permanent, first-class state.

Filtering, sorting, paging and every aggregate are computed over the whole retained set at once, so the table and its own counters can never disagree. **Exactly five indicator cards and exactly two charts** (version/build distribution, auto-update mode distribution), recomputed on the filtered set: the restraint is part of the specification, and every other breakdown the payload would allow — by module, by installation method, by PHP version, by database engine, by OS — is deliberately out of scope. A dev build is its own slice, `1.0.33 (dev)` beside `1.0.33`, because answering a support question as though a branch build were the release answers it wrongly. The instance URL is always printed and linked only when it really is an `http`/`https` link. Clicking a row opens a dialog rendered server-side carrying every metric plus the exact raw JSON of the last accepted report, including fields this receiver does not understand — nothing on the page assembles markup out of a stranger's values in the browser.

**« Correspondances » lists the Desk values no installation's code recognises** (§8.51ter) — a function nobody qualified, or a branch sorted last for want of a match. A Desk tariff outside the three household ones is deliberately **not** among them: §8.75 says reporting one would be a false positive on every unit, and this code cannot tell such a tariff from one of the three spelled unusually. The list is **derived on every read** from the reports already held: the receiver runs the same ScoutMagic as the senders, so it recognises a value by calling its own code, and a value a later version learns leaves the page by itself with nothing to delete. Nothing is catalogued centrally, on purpose — a table of « known values » would have to be kept in step with the code for ever, and would be wrong exactly when it mattered.

Each line shows the kind, the raw value as first spelled, how many installations report it and which, when it first appeared and when it was last seen, **the oldest version still reporting it**, the effect in French, and the hard-coded table to complete. The version column is not decoration: a value corrected in the code keeps being reported by everyone who has not upgraded, and without it the same value is picked up again next month by somebody who thinks it was forgotten. A **function** is the one kind with no table to complete — this code has no list of known functions, so no release can recognise one — and the page says so rather than promising a fix that cannot come.

**One notification per value, ever**, sent when a report arrives rather than when somebody opens the page: a page nobody opens announces nothing, which is the whole problem this answers. It announces whatever is still waiting to be announced, not merely what the report in hand brought in — a value first seen while nobody had subscribed to the type is a value nobody has been told about, and it is the next report that tells them. It is generic and points at the page, so nothing of a federation's vocabulary travels to a phone. « Écarter » is reversible and filtered, never a delete — the next report would recreate the row and the judgement would have to be made again every morning. Only three facts are stored (first sighting, notification sent, set aside); everything else is recomputed.

**The XLSX export is of the filtered set, not of the page**, reproducible from the same query string, with one column per defined metric rather than per visible column. It deliberately carries no raw JSON payload, no contact address (a report contains none, and a column named for one would imply otherwise) and no "days since last report" (stale the moment the file is saved, when the timestamp and the status are both already there).

**Support tickets arrive on their own route.** `POST /api/support/tickets` is the second machine-to-machine endpoint of the same module, authenticated by the **same identity** as the report above — an installation has one, and a second credential would be a second thing to lose. A bad, malformed or absent signature is a **403** with a bare status and a `security` journal entry naming only the source address; **everything else answers 200 with the refusal in the body**, because a client that receives a non-2xx retries and there is nothing to retry about an unknown category or a spent hourly quota, while a ticket accepted and retried is a ticket filed twice. The categories are a closed list the receiver owns — installation, mise à jour, e-mail, import Desk, performance, autre — and every non-403 answer publishes it, so an instance renders a picker it was not shipped with. There is no self-declared urgency. The description and the contact address are personal data, encrypted at rest and never journaled.

**Tout se signale sur GitHub, et la page le dit avant tout le reste.** Bugs comme demandes vont dans un signalement public — suivi, commenté, retrouvable et refermé devant tout le monde — plutôt que dans un guichet que deux personnes voient : l'unité d'à côté qui a le même défaut n'apprenait rien, et celle qui l'avait signalé le mois précédent était réinterrogée. La carte « Signaler un problème » porte le lien direct vers la page des signalements, est le seul bouton primaire de la page, et **s'affiche même quand le formulaire d'envoi est indisponible** : le formulaire est un complément, jamais la porte d'entrée. **Aucune adresse de support n'apparaît nulle part** — une adresse à côté d'un traqueur public rouvre le guichet privé et y attire précisément les gens les moins à l'aise avec l'outil public. Ce qui reste local est ce qu'un dépôt public ne peut pas porter : les preuves techniques. On les envoie, on obtient une **référence**, on cite la référence dans le signalement, et les **cinq derniers envois** restent affichés, chacun replié — une référence sert à être recopiée, et personne ne signale dans la minute.

**Envoyer des informations techniques est un seul geste.** Le bloc demande une catégorie, une description, une adresse de contact et **deux cases obligatoires** — l'archive de diagnostic, et un e-mail de test. Un clic envoie alors le ticket, l'archive et la sonde ; il n'y a plus de bouton séparé pour l'une ou l'autre, parce que trois gestes étaient trois façons de n'envoyer que la moitié de ce qu'il faut. Les deux cases sont **revérifiées côté serveur** : un attribut `required` est une décoration qu'un POST fabriqué à la main contourne. Le **détail** de ce que contient l'archive — quinze rubriques décrites en une phrase chacune — est replié par défaut : déplié, il poussait le bouton d'envoi hors de l'écran. Ce qui reste visible est l'objet du consentement (ce que c'est, combien il pèse, combien de rubriques), le détail s'ouvre d'un clic **au-dessus** de la case, et les deux cases restent hors du repli — accepter de transmettre « quelque chose » n'est pas accepter de transmettre ceci. Si aucune archive n'existe encore, elle est générée en tâche de fond et jointe automatiquement dès qu'elle est prête — « toujours transmise » sans trou dans la promesse. Il en va de même d'une archive **trop ancienne pour le ticket** : plus d'une heure, ou générée avant la dernière mesure d'une lenteur (#1481). Conservée sept jours, celle du lundi partait avec le ticket du samedi, son journal et ses mesures arrêtés avant l'incident ; une nouvelle est donc générée et jointe ensuite, et la confirmation dit qu'elle est en cours de génération et partira ensuite plutôt qu'« elle est partie avec lui ». Une archive récente part tout de suite, comme avant. Rien de ce qui suit le ticket ne peut le défaire : une archive refusée ou un relais injoignable est une phrase de plus dans la confirmation, jamais un rapport perdu.

**Le rapport d'utilisation voyage dans le ticket.** Envoyé séparément, il arrivait comme un évènement sans lien : sur le receveur réel, un rapport et un ticket sont arrivés sans que rien ne dise qu'ils étaient le même fait. Il est désormais dans le corps du ticket, ce qui le **gèle** sur le ticket (la version qui tournait quand le problème a été signalé) **et** rafraîchit la fiche de l'installation, en une transmission. Cela vaut même quand l'envoi quotidien est désactivé — la décision de l'unité sur la télémétrie n'est pas touchée, rien n'est planifié, et le rapport part parce que quelqu'un a cliqué ; la page le dit au-dessus du bouton, et la politique de confidentialité aussi.

**Un ticket clôturé peut être rouvert.** Une clôture est un jugement, et un jugement peut se révéler faux trois jours plus tard quand l'unité réécrit ; sans cela, le seul retour en arrière était un second ticket, qui perd la note du premier et son archive. La note de résolution est **conservée** — c'est le seul récit de ce qui avait été fait — et affichée au-dessus du formulaire. L'archive repart sur sa durée de conservation d'origine plutôt que sur les quatre-vingt-dix jours qui suivent une clôture : un ticket rouvert n'est pas un ticket dont l'archive doit disparaître.

**Un ticket qui ne part PAS est journalisé lui aussi.** Seule la réussite l'était, et c'est la mauvaise moitié : on clique « Envoyer le ticket », rien ne passe, et le journal des évènements — que l'archive de diagnostic embarque — ne dit rien du tout. L'entrée porte le motif et la catégorie, en `warning` (une tentative qui n'aboutit pas n'est pas un site cassé), et ni la description ni l'adresse de contact.

**Un ticket reçu prévient les super-admins du receveur.** La file n'est pas une boîte que quelqu'un surveille : sans cela, un ticket envoyé un vendredi soir attendait qu'on pense à ouvrir la page. La notification ne porte que la référence et la catégorie — elle devient une notification poussée sur un téléphone, et un e-mail pour qui a activé ce canal, donc ni la description ni l'adresse de contact n'y figurent. Elle part **après** que le ticket est stocké, journalisé et confirmé, et un échec est journalisé plutôt qu'avalé : un receveur dont les clés de push sont mal configurées ne doit pas se mettre à refuser des tickets.

**Opening a ticket never costs a unit its telemetry decision.** An installation that refused the daily report has no identity; it is **provisioned on its first ticket**, on the instance side (secret into `secrets.enc`, never a settings row) and on the receiver's side by the same trust-on-first-use rule. Such a row is marked as having no telemetry and shown as a **third state**, « Sans télémétrie », beside Active and Obsolète — without that it would read as an installation silent for months, which is the one thing it is not: it never agreed to speak. It is excluded from both the active and the stale filters, since it answers neither question, and the mark goes the day a report arrives **on the statistics route** — never on the report a ticket carries, which the sender attaches to every ticket whatever the unit decided (issue #1480).

**A third machine route tests the mail path itself: the diagnostic probes.** The Courriel page's own test send proves that a relay accepted the message — nothing more. Whether it *arrived*, after how long, and what SPF, DKIM and DMARC were made of it, is a different question, and it is most of what actually goes wrong on volunteer-run hosting. `POST /api/support/mail-probes` answers it: an authenticated installation asks for a correlation key, the receiver issues one and names the mailboxes it currently synchronises, and the instance writes one message per address through its own mail configuration with the key inside the subject. **The receiver issues the key, never the instance** — it is the side that has to recognise the message, and one press of the button is one key and one row per address, which is what makes « jamais reçue » a state rather than a silence. The route is authenticated because its answer is a list of the receiver's own mailbox addresses, and every refusal answers the same bare 403. One run an hour per installation, held on both sides; a key is valid 48 hours and the ones nobody claims are purged. **A probe carries a correlation key and nothing else** — no name, no member address, no personal data of any kind — and only the message's *headers* are kept: the diagnosis is the authentication verdicts and the relay chain, and a message sent to oneself has a body nobody needs. A verdict is reported as the receiving server wrote it, with « non renseigné » kept distinct from « échec », because reading the first as the second sends somebody chasing a DNS record that is fine. The result — reception, delay, verdicts, relay chain — is read in the receiver's installation detail, `superadmin` only: those lines carry IP addresses and server names. On the instance side, a run that reaches two mailboxes out of three is reported as such rather than as a success or a failure, because that asymmetry is itself the diagnosis; a receiver with no mailbox configured answers « aucune boîte », which is the truth and not an error.

**Le receveur va chercher deux choses qu'une installation ne peut pas dire d'elle-même.** À l'arrivée d'un ticket, il relève les **enregistrements DNS** de l'hôte de l'installation et les conserve sur le ticket : la moitié des « le site ne répond plus » et des « les e-mails n'arrivent pas » est un enregistrement que la personne aura corrigé avant qu'on lise son ticket, donc c'est le relevé du moment qui vaut, pas celui du jour où un mainteneur ouvre la page. À la réception d'un rapport quotidien, il consulte le **WHOIS** du domaine et affiche l'enregistrement — registrar, dates, serveurs de noms — sur la fiche de l'installation : un site ne sait pas qui détient son propre nom, et « ce domaine expire dans trois semaines » arrive au support sous la forme « le site ne marche plus ». Une consultation par installation et par mois, jamais une par rapport : les registres limitent par adresse source, et se faire refuser est exactement la façon dont un diagnostic cesse de fonctionner sur le parc assez grand pour en avoir besoin. Les deux tournent **après** que la ligne qu'elles annotent est écrite et confirmée, et n'échouent jamais bruyamment — un ticket sans relevé reste un ticket. Le WHOIS **brut** peut nommer une personne physique : il est chiffré, ne s'affiche sur aucun écran, et ne ressort que dans le dossier d'un ticket, qu'on télécharge délibérément ; seuls les champs organisationnels sont analysés et affichés.

**La file des tickets se lit sur le receveur, et rien n'en repart.** Une liste triable et filtrable par installation, catégorie et statut, avec une recherche sur la description — faite **côté application, après déchiffrement** : la colonne est un `BLOB`, un `WHERE … LIKE` n'y trouverait rien, et un index aveugle serait une copie recherchable de ce que des gens ont écrit sur leur propre installation, pour une recherche par sous-chaîne qu'un mainteneur lance quelques fois par semaine. Le détail joint au ticket **les dernières statistiques connues de l'installation** — version, hébergement, effectifs — et c'est ce rapprochement qui justifiait de réutiliser l'identité des statistiques plutôt que d'en créer une seconde ; un ticket dont l'enregistrement d'installation a depuis été purgé reste lisible, avec ces cases vides. Les sondes e-mail de cette installation s'affichent au même endroit : « mes e-mails ne partent pas » et une sonde lancée le même après-midi sont la même question.

**La clôture porte une note de résolution**, et c'est le seul endroit où ce qui s'est réellement passé est écrit : le ticket est à sens unique, la réponse part de la messagerie du mainteneur, et sans cette note le corpus ne serait qu'une pile de questions. Une note vide est stockée comme une absence de note — « clos sans note » et « clos avec une note vide » sont le même fait.

**Deux horloges, parce que deux choses sont conservées pour des raisons différentes.** L'**archive** de diagnostic est constituée des journaux d'un serveur qui n'est pas le nôtre : elle est supprimée 90 jours après la clôture, et **au plus tard un an après la réception du ticket**, clos ou non. Cette seconde borne est celle qui compte : un ticket que personne n'a clos est le sort normal de celui que personne n'a pu reproduire, et « on l'a gardée parce que personne n'a cliqué » n'est pas une politique de conservation. Le **ticket** lui-même — catégorie, dates, description, note de résolution — est conservé deux ans, parce que « ce problème, on l'a déjà vu » ne se répond que depuis des tickets encore là. Supprimer une archive supprime **le fichier et son enregistrement**, jamais la seule référence : un `archive_file_id` mis à `NULL` laisserait sur le disque du receveur une archive chiffrée que plus rien ne désigne.

**L'analyse transversale est facultative, à la demande, et conservée.** Dépendance nullable vers le connecteur IA : sans module ou sans fournisseur actif, le bloc n'apparaît pas et le reste de la page fonctionne à l'identique. Elle regroupe les tickets par symptôme à partir des catégories, des descriptions et des notes de résolution ; **jamais l'adresse de contact, jamais l'URL de l'instance, jamais l'identifiant d'installation** — regrouper des rapports de bug par symptôme n'en a pas besoin. Elle ne se déclenche **que sur un geste explicite** et son résultat est stocké : envoyer ces descriptions à un fournisseur externe en fait un **sous-traitant**, y compris lorsque l'appel passe par l'API d'un autre module, et une transmission qui se produirait parce que quelqu'un a ouvert une page serait une transmission que personne n'a décidée.

**Active, stale, deleted — three states, two settings.** An installation is active while its last accepted report is newer than `support_active_threshold_days` (14 by default); past that it is stale, which is a display state only — the row stays, behind the status filter, because "we have not heard from them in three weeks" is a support fact worth seeing. `support_retention_months` (6 by default) decides when the record goes **in its entirety** — id, URL, last payload, reception metadata and credential hash — by the daily purge task or by a superadmin acting sooner behind a confirmation. Both settings refuse a zero, negative or blank value and fall back to their default: a threshold of zero would mark the whole fleet stale, and a retention of zero would empty the table on the next purge. One consequence is accepted rather than engineered around: an installation silent past the retention window that starts reporting again is a **new registration**, because its id is no longer known.

**The monthly history answers one question and nothing else**: how many distinct installations reported at least once in a given calendar month. Several reports from one installation in one month are one contribution. A month is finalised the day after it ends — every month that has ended, so a receiver left idle for a quarter catches up on its next run with no special path — and the working rows naming who contributed are **deleted at finalisation**, which is what makes "a finalised aggregate holds no individual identifier" true of the data on disk and not merely of the queries that read it. A finalised aggregate is **immutable and kept indefinitely**: neither retention, nor a manual deletion, nor an installation disappearing rewrites one, and there is deliberately no recompute anywhere. Its chart takes only its own period (6, 12, 24 months or everything, 12 by default) and is independent of every filter above it — a history that moved when somebody typed in the search box would be answering a different question than the one its axis claims.

## 22. Rentals module — letting the unit's own assets (module rental)

A unit lets its hall, its ground, its tents, its trailer. The module covers the whole of that, from a stranger finding the page to the deposit going back — and it is built around one asymmetry: **the people asking are not members**. They have no account, no session and no way to log in, and every design decision below follows from that.

### 22.1 Two spaces that never overlap

The **public space** (`/locations`) is for people outside the unit: an index, one page per asset, an availability calendar, a price estimate and a request form. The **managed space** (`/mes-locations`) is for the people responsible: the bookings, the money, the documents, the stay. A visitor never reaches the second, and a manager's page never renders anything the first should not have shown.

**A manager is not a chief.** Asset management is granted per asset to named members, chief or not, and the Staff d'U sees every asset by virtue of their function. **A superadmin has exactly the Staff d'U's capacities on every asset** (issue #1355) — the settings, the bookings, their files, the mail, the calendar feed, the account pin and the free entry of a renter's address — without a member record of theirs, a Staff d'U function or a designation as manager. They are recognised by their account's flag, read from the address on every surface, the background ones included, never from a session. What they do is theirs under their account, never under a member linked to their address: in the booking's history, and in every other trace that names an author — a comment, a step ticked by hand, a modification, a block, a document, a meter reading, an incident and its photos, a decision, a settlement (issue #1418). The screens that show such an author name the account, by its own name, and never « Auteur inconnu » for an action whose account is known; an action the site took on its own keeps having no author. It adds them to no notification, and a plain `admin` gains nothing from it. That grant is checked server-side on every surface — a hidden button, an absent menu entry and a breadcrumb are never protection.

**There is one authority, and the split between the two spaces is about what is being administered, not about who is trusted.** « Espace chefs d'U > Locations » answers "which assets exist and who runs each one": creating an asset, its general description, its managers, archiving it. Everything that is a property of one asset — its booking rules, its tariff, its deposit, its balance, its security deposit — is set in that asset's own managed space, by the people who run it; the Staff d'U reaches it there like any other manager. The one exception is the accounting **account** an asset's money is expected on, which is pinned on « Espace chefs d'U > Locations », a page at `admin` and up, and offered from the asset's settings only to the Staff d'U and a superadmin: the account list carries the unit's IBANs, and a manager may be a parent or a former leader.

**The texts of an asset's public page are its managers' to write** (issue #1891). Its presentation, the free text of its practical information and « Ce qui est inclus » are edited from the asset's « Informations » page in the managed space (`/mes-locations/{slug}/informations`, between Réservations and Gabarits), by anyone who manages the asset — a manager who is not a chief included — without the site's configuration mode. The form opens on what a visitor sees today, the asset's own text or the default the page shows while none was written, and saving writes the very entries the configuration mode edits: the two are two doors to one text, never two copies. The server builds the entries from the asset the address resolves to and reads only those three fields, sanitising them like every rich text of the site; the generic editing endpoints keep their own floor. Capacity, times and booking rules are not text and stay in Réglages; the rental conditions stay in Gabarits, where they are versioned (§22.5).

**With the Gallery module, an asset has a photo album too** (issue #1891). Its managers fill it from the asset's « Galerie photo » page (`/mes-locations/{slug}/galerie`, after Informations, shown only while Gallery is enabled): they drop photos in — photos only, JPEG, PNG or WebP, never a video or a document —, pick the cover and drag them into order. The asset's public page shows the cover and links to « Galerie photo », the list of assets shows each one's cover, and the gallery page shows the photos in their order. Without a chosen cover the first photo stands in; an asset without photos shows none of this. **These photos are public as soon as the asset is**, so the page warns its managers against any photo where a person, and above all a child, can be recognised. A visitor sees reduced renditions only — never the original, no download — served on the rental's own addresses after the rental's own rule, the asset published or the session one of its managers, and never cached by a browser or a proxy (§33.5). Deleting an asset deletes its album; while Gallery is switched off, an asset that has an album cannot be deleted, only archived, so its photos never outlive it unseen.

**None of the managed space is available offline.** Every screen in it is a screen where somebody writes — a price, a reading, a decision — and a write made against a stale offline copy is worse than a page that plainly says it needs the network. The public space is not cached either: it is about availability, which is exactly the thing that must not be stale.

**Designating a manager is a search, not a checklist**: a search-as-you-type box over the unit's members, showing a name, a section and a function — never an email address. Only members of a configurable minimum age (16 by default) are offered: a manager reaches renters' identities, the money and the contracts. The age is the real date of birth, and a member whose birth date is not encoded in Desk stays selectable rather than disappearing without explanation. A member the last Desk import dropped keeps their grant, shown as suspended: it can be removed deliberately, but never by a save that did not display it, and re-saving never silently reactivates it.

### 22.2 What the public sees, and what it never sees

The calendar shows a day as free, occupied or unavailable, and **nothing else**. Not who is in the hall, not what they are paying, not why it is blocked. A manual block and a letting are deliberately indistinguishable: why the unit cannot let its own hall is nobody else's business.

A visitor cannot page into the past, cannot page arbitrarily far forward, and cannot select a range the asset's own rules refuse — a minimum or maximum number of nights, a notice period, a horizon, an arrival weekday, a buffer between stays. **Availability is computed, never stored**: a hold that lapsed a minute ago frees its dates immediately rather than on the next scheduled run.

Assets with a quantity — eight tents — expose how many remain, and a request for more than that cannot be selected.

**Dates are exclusive, for everybody.** Whatever occupies an asset — a booking whose hold still runs, a booking held firmly (§22.5), a manual block — stops every other writer: a visitor's request, a manager's option, a contract sent, a confirmation. There is no exception for a manager: arbitrating between two requests for one week happens before the second one holds anything, and confirming over a competing request's running hold is refused like any other overlap. Every such write takes **one lock, the asset's own row**, re-checks availability under it — the stock and the buffer included — and writes before letting go, so two visitors sending the same week at the same second, or two managers confirming at once, cannot both succeed. A manual block takes the same lock and is the one writer that does not ask (§22.8). Every surface — the public calendar and form, the managed calendar, the calendar publication, the checks under the lock — reads one predicate at the real instant, never at midnight: a hold that lapsed at ten is free at five past.

### 22.3 Nights or full days

An asset is let either **by night** (a hall: the departure day is free again for the next arrival) or **by full day** (a trailer: the return day is still occupied). One flag, and it decides the calendar, the price and the availability check together — the three would otherwise disagree, and each of them alone looks right.

### 22.4 Price

Money is integers in cents, everywhere. A quote is built from the asset's own tariff — per person per night, per night, per stay, per unit — plus fees and taxes, with a billable minimum and per-renter-category rates. The billing unit is asked at the asset's creation (with a suggestion following the asset type) because it decides the calendar, the price and the availability together; it stays editable with the rest of the tariff. **An asset with no configured rate answers "tarif sur demande"** — never a table adding up to 0,00 € — and the managed and admin spaces both flag it until somebody fills the tariff in. Three amounts never mix: the **estimate** the visitor was shown, the **agreed** price the unit negotiated, and what has actually been **received**. The estimate is frozen at submission and never rewritten, precisely so a later negotiation cannot rewrite what somebody was told.

**An estimate still missing something is presented as « dès X € », never as a total.** No head count yet, no renter category chosen: what can be computed is a floor, and saying so is what keeps the site from quoting a figure it would have to walk back once the missing piece arrives. A complete estimate says « Total estimé ».

**A price is the tariff's lines and at most one discount.** Neither the renter nor a manager types a price line: the lines follow the dates, the units and the head count, and the one thing a manager adds is a discount — a label and the amount deducted, typed without a sign (a phone's decimal keypad has none) and always stored as a negative line — on the booking's « Modifications » page (§22.5). When the head count falls below the billable minimum the line says so out loud — « 25 pers. (minimum) » — rather than quietly quoting for more people than are coming. A minimum in people exists only for a per-person billing unit, and the settings offer it only then. **A grid cell nobody customised follows the default rate**, shown greyed with « par défaut » and only ever a hint in the dialog, so saving it unchanged freezes nothing; a filled cell, zero included, is a price of its own. **Two price periods never share a day** (issue #1355): one that would, bounds included and across the new year, is refused when it is added with the period in the way and the days in common named; a pair stored before that check is pointed out on the settings page and left alone.

**No VAT is ever computed.** Prices are what the renter pays, with a per-asset exemption note.

**A booking has one receivable, and one structured communication.** With Finance active and payments on for the asset, the receivable is the rental price **plus the security deposit**, and its communication serves the deposit, the balance, the security deposit and any complement — a renter paying with a second reference could only ever settle the wrong debt. It is raised **before the first contract is generated**, so the contract prints the real communication, and reused by every regeneration, version or modification after it. **Payments on and no receivable possible refuses the generation**, with the reason: a contract never leaves without its communication. With Finance inactive or payments off, the site works in an explicit degraded mode — no communication, the payments followed outside the site. **The deposit falls due a set number of days after the first contract is sent** — a later send does not move it; a replacement contract that **raises the deposit beyond what was counted** (receipts and steps ticked by hand) states a new deadline, the same number of days after its own send, never past the balance's day (when that day has already passed at the send, the delay stands, never past the arrival), which the booking takes at the countersignature with the new amount; a resend or a cancelled modification moves nothing (#2216) — and **the balance and the security deposit together a set number of days before arrival**; the security deposit has no deadline of its own. The deposit and the full payment are thresholds on the cumulative receipts, never a split of them between the rental and the security deposit. The amount follows the booking without the receivable ever being deleted (only the retention purge removes it): a direct change before the first send moves it, a modification in preparation does not, its countersignature does; a booking **refused, cancelled or expired brings it to 0**, so anything already received reads as an overpayment; a **validated final settlement brings it to the amount the unit keeps** (§22.7). A Finance call that fails after the booking was written is journaled and noted in the booking's history; the booking does not pretend otherwise.

### 22.5 The request, the hold, and the renter's own page

**A new request is a notification, never a direct email** — « Nouvelle demande de location », in the app, by push and by email by default, each channel the account's to set. It carries no renter identity: the asset, the dates, the reference and a link to the booking. It goes, like every reminder, to **the asset's active managers who have an account**; only when none of them can be reached does it go to the Staff d'U members of the current year who have one, and the journal says so — as it does when nobody at all can be told. The asset's page and its list of managers warn about that case, and name each manager who cannot be told and why.

A request holds the dates for a configurable number of days — 30 by default, **never past the start of the stay** — so two visitors cannot both be told yes, and the acknowledgement says until when. The hold lapsing releases the dates and **refuses nothing** — the request stays waiting, because nobody promised anything. On the booking, « Dates bloquées » is a **state, never a task**: ticked while a hold runs, a warning once an automatic one has run out on a request still waiting (« les dates ne sont plus bloquées depuis le … »), and never the step put forward — confirming holds the dates for good, there is nothing to block first. A manager's **option** is the other kind of hold: it lapsing without confirmation makes the booking expired, and the option field says which of the two is running. A deadline that passes frees the dates even with a contract out, and no scheduled task is needed for it.

**A signed copy holds the dates firmly.** From the moment the renter has sent a signed copy of the contract in force and the unit has not refused it, the dates no longer lapse — no deadline, no task frees them — and « Dates bloquées » reads « Dates bloquées fermement ». A confirmed or closed booking holds its dates firmly too. It is derived from the copies every time it is read, never stored, and it **confirms nothing**: confirming stays the manager's decision. A copy refused falls back to a provisional hold lasting at least three days from the refusal, capped at the start of the stay and never shortened, the time for the renter to send a correct one. A copy sent after the hold lapsed and somebody else took the week is refused before its file is stored. The reminder that a hold is about to lapse comes a week ahead by default, and never for dates held firmly.

The renter's acknowledgement email carries a link to their own tracking page. **That link is the authorisation**: they have no account. **It is given by e-mail only** (issue #2024): anybody can type somebody else's address in the public form, and the page shows the e-mails exchanged with it. Once the request is sent, the site shows « Demande envoyée » — the reference, the address the link went to, as typed, and never the link —; when the acknowledgement could not leave, that page says so and that the unit will send the link again. A visitor signed in with the very address they typed has proven it, and goes straight to their tracking page. Only an email that failed to send can be resent with the current link. For a lost delivered email, an authorised asset manager regenerates the link: this revokes the previous one and attempts to send the new link to the renter. The link has no time expiry. The token is stored **encrypted, not hashed** — a hash can only ever answer « is this the token? », and every email a manager's decision sends has to answer a different question, « what is this booking's link? ». The cost is stated where it is paid (`modules/rental/schema.sql`): the column survives a database copy taken without the application key, and no longer one taken with it — which is where every other identity column of that table already stood. Their page shows the state of their request, their contract and where its signed copy goes, what they owe and how to pay it, the incidents of their stay, and the practical information — never an internal comment, never a manager's note, never another booking. **The page is spread over four, in this order** (issue #2003), each with its own address behind the same link and the same check: « Tableau de bord », which the link opens (the state of the request, the contract, the payment), « Messages » (the exchange with the unit), « Informations » (the stay, its price, the calendar link, the incidents) and « Coordonnées » (the billing details, who is responsible on site, the unit's contacts once shown). An action comes back to the page it was made from, refused or not; the dashboard says when billing details are missing or a damage was observed, with a link to them; an e-mail written by a manager links straight to « Messages ». **« Incidents et dégâts » shows only what has been decided** (issue #980): each decided incident with its description, the day it was observed and « Facturé : 120 € » or « Non facturé »; why a damage is not billed is internal and never appears. An incident still being assessed is one fixed sentence — « Un dégât est en cours d'évaluation ; la caution reste retenue jusqu'à son règlement », or « Un dégât constaté pendant votre séjour est en cours d'évaluation » when no deposit is actually held for the booking (none asked, or asked and not received) — and nothing else: its description, its amount and what it waits for are never even read for this page, because a renter would take a proposed figure for a demand. The section is absent while there is no incident.

**The request form asks for what answering it needs, and nothing more.** Dates, head count, a name, an e-mail, a **phone** and the **purpose of the letting** are required — the last two in the browser *and* on the server, because a `required` attribute is a convenience for the visitor and never a guarantee to the unit. A manager answering a request needs a number to call when an arrival goes wrong and needs to know what the hall is for; a request giving neither costs the first two e-mails of every file. The **organisation stays optional**: a family letting the hall for a communion has none, and demanding one only makes them invent an answer. The **billing address and its country** are required too (#1944), because the contract cannot be drawn up without the renter's address (§22.6); the name is the one already given, and the company name, the billing e-mail, the VAT and enterprise numbers and the renter's own reference are offered, optional and said to be.

**The conditions a renter accepts are never empty.** They are per-asset rich text, and a standard Belgian body ships with the module, exactly like the contract (§22.6): a unit that has written nothing still presents complete conditions, said to be a starting point rather than legal advice. They are written by the asset's **managers**, from that asset's own settings page — not from the configuration mode on the public page, which needs a superadmin and therefore put the one person able to write them outside the people who let the hall. That is how so many assets ended up with none, while the form still made a visitor tick « J'accepte les conditions de location » over an empty block: the renter accepted nothing, and the hash below attested to it faithfully.

**What the visitor agreed to is provable afterwards.** Each tick-box on the request form is recorded with the version *and* a hash of the exact text that was on screen, so re-wording the conditions later never changes what a past renter accepted.

**« À traiter » asks whether the unit has something to do, not what the status says.** Three things make that true: the booking's own status asks for a decision, **the step the booking's page puts forward is the unit's** — a contract to send, an inventory, a settlement —, or **that step is the renter's and the renter is late**. Late means the day the matching reminder would go out (contract, deposit, balance, security deposit), counted even when that reminder is switched off for the asset; a renter's step with no deadline never puts a booking there on its own. Every step says explicitly who has to act. A confirmed booking therefore stays on the list until its closing as long as the unit has steps left; a final booking never appears. **Every row says which of the three put it there**, because a list that grew without saying why reads as a list that has broken. The figure above the list, the same page's filter and the per-asset badge on « Gérer mes locations » all count that one definition; four copies of it is four chances for a tile to disagree with the list under it.

**A confirmed booking stops being cancellable once the stay is under way** (issue #2140): as soon as the arrival inventory is signed, a final settlement is validated, or the departure date is past (the day after, Belgian time). The refusal says why and points to « Clôturer la location » or « Clôturer avec un solde non recouvré »; the button is no longer offered. The other states keep their transitions.

**The invoice says what is left to pay** (issue #2140). Generated after a validated settlement, it prints the settlement's lines, the amount kept, the real head count and what has been received; generated before, the agreed total. Either way it ends on exactly one conclusion — « Reste à payer » (with account, communication and due date, thirty days after validation once settled), « Rien à payer », or « À vous rembourser » — with the figures the supplementary invoice uses, and its e-mail and the tracking page never ask for money it says is not owed. A unit's own template printing `{{ prix_total }}` gets the real total on such an invoice; contracts keep the agreed price.

**A booking moves through one lifecycle, and every step is on the booking.** The renter changes nothing from their page: to move the dates, change the head count or cancel, they contact the unit, and a manager makes the change (below). Cancellation is available from every live state, confirmed included, and **computes no refund**: what is owed after a cancellation is a conversation, not an arithmetic rule the module could get right.

**The milestone checklist is derived — and any step can be completed by hand.** "Deposit paid", "contract sent", "inventory taken" are computed from the booking's own state every time they are shown, so they cannot drift from it and no scheduled task has to keep them in step. But things happen away from the site — a contract accepted by e-mail, a deposit paid in cash — so **any step still to do can be marked done by hand** from its numbered disc, after an explicit confirmation that this is not good practice — except the two inventories, which are signed and never ticked (§22.7). The tick counts exactly like the site's own answer — for the step put forward, for « À traiter », and for the reminders, which stop chasing it — and the line says who ticked it and when; the booking's history keeps it. **A payment step ticked by hand is money the renter no longer owes** (#2216). « Acompte reçu », « Solde reçu » and « Caution reçue » keep, with the tick, what the step still lacked at that moment — the deposit less what had come in, the rental less what is counted, the security deposit — and everything the renter reads deducts it: the step put forward, the amount and its QR, the e-mail's transfer details, the invoice, which shows it on a line of its own (« Reçu hors virement ») so that its sum checks out. Finance's figures do not move: a tick creates no operation, and money ticked by hand is never a surplus promised back. One exception: when Finance has received exactly the deposit, that is the same money, and the deposit's tick does not count a second time. A tick from before #2216, stored without an amount, counts the step's amount as it reads today; a tick keeps its amount when the price rises, and the difference is asked for as after a deposit received by transfer. A tick reopens from the same disc — taking its amount away — a step the site completed itself does not, and **the site's answer wins** the moment it has one. The discs of « Réservation confirmée » and « Location clôturée » run the transition itself, with its usual confirmation and conditions; those of « Demande reçue » and « Dates bloquées » are inert. « Contrat envoyé » ticked by hand has the effects of a real send; reopened, it puts a booking still « Contrat envoyé » back to « Demande reçue ». Every change a person makes to a booking is kept as the booking's own history, with the value before and after.

**The money of a booking reads on « Finances », in a fixed order** (chantier #927): a **summary** — the price, the security deposit, what the receivable expects, what came in, what is still due or owed back, the deposit and the balance with their deadlines, nothing editable; the **movements of the account** reconciled with that receivable, this booking's share of each and nothing else of the account; and **how to pay** — beneficiary, IBAN, the communication, the amount due at this stage and the SEPA QR of that transfer, which enlarges to be scanned from the screen. The renter's tracking page shows the same block as soon as a receivable exists. **The security deposit goes back by bank transfer, and the site sees it**: once something is owed back — the deposit after a validated settlement, what an abandoned booking had paid — the page says « À rembourser », the manager transfers it from the bank with the booking's communication, and the import reconciles it on its own; « Rapprocher le remboursement » points at a transfer that left without it, among the account's unreconciled debits since the surplus arose, of at most what is owed back. **A payment that came in without the communication — the renter's insurer settling a damage — is reconciled by hand** (#980): « Rapprocher un virement » takes the amount received, mandatory, and optionally the payer's name, and lists only the account's unreconciled incoming transfers of that exact amount since the first contract was sent (else since the request), whose counterparty contains the name, ignoring case and accents — date, amount, counterparty and free text, never the account's list, never a transfer carrying any receivable's communication. The one picked counts whole, even beyond what is due, as an overpayment until the final settlement charges what it paid; no e-mail is sent, and the movement reads « Rapproché à la main par …, le … ». « Détacher » undoes a mistake until a settlement validated after the reconciliation has counted it. The search is a POST, journalled with ids and a count only, and says when no statement was imported since it starts. « Caution restituée » is ticked when nothing is owed back any more after such a refund — derived, never typed. Only without Finance, or with payments off on the asset, is the return written down by hand. On « Facture » the final settlement comes first, then the billing details — folded under their name and address once both are known, open while they are not — then the invoice.

**A booking is seven pages: « Tableau de bord », « Messages », « Modifications », « Finances », « Documents », « État des lieux », « Facture ».** A rail under the booking's name moves between them, and the reference, the renter and the dates are stated once, above it, on every one; where the booking stands is said by the dashboard. The dashboard leads with where the booking stands and the one step that moves it on, with the status's other decisions beside it — each decision is offered **once** on the page, because a page offering « Confirmer la réservation » twice is one where pressing either is a guess. Below come the steps of the journey, phase by phase, each saying what kind of step it is: one the site ticks by itself, one to do on one of the booking's pages (its link opens the right box on the right page), one waiting on the renter, or one that happens away from the site. Until the booking is confirmed, a phase it has not reached is shown as ahead and offers nothing; once confirmed, every phase is open. Comments and history stay on the dashboard; every change of dates, units, head count or price is on « Modifications »; the payments on « Finances »; the contracts and the files on « Documents »; the exchange with the renter on « Messages » (§22.9), right after the dashboard. The stay keeps its own page. A page that does not exist for this booking answers « page introuvable », never an empty page. **The unit's answer to a request is its contract.** Sending it sets the status « Contrat envoyé » from any state still waiting on the unit — never backwards from a confirmed or final one, and without a decision email: the one carrying the contract says it all — and keeps the dates held at least 15 days from that send (`contract_hold_min_days`), capped at the start of the stay, a longer hold untouched. Lengthening a hold is taking the dates again: a contract whose booking's hold lapsed while somebody else took the week is refused before it leaves, and an option likewise. « Réservation confirmée » is the **last** line of the agreement, and confirming is refused, server-side, while an applicable line before it is not done; « sans objet » lines block nothing. Confirming is therefore never one decision among others: the other answers — a refusal, a cancellation — stay behind « Autres décisions »; a question is a message (§22.9), not a status: « Informations demandées » is gone since #1966, and a booking that held it went back to « Demande reçue ». From « Contrat envoyé » a booking is confirmed, cancelled or put back on hold.

**Before the first contract is sent, a change applies at once; after it, only through a replacement contract.** The line is whether any contract of the booking has ever been sent (a « Contrat envoyé » ticked by hand does not count). Before it, « Modifier les dates, les participants ou le prix » writes straight onto the booking, without an e-mail, checked under the asset's lock like every writer of an occupation — the asset's capacity, its stock, and the periods somebody else holds — and kept in the history as « Appliquée directement »; a contract generated but never sent is marked « À régénérer ». After it, « Créer une modification » opens a **project**: the new terms and their price, saved as often as needed, while the booking keeps exactly its dates, head count, price and receivable. **A project holds its new dates from its first save** — the booking's old ones and the new ones together, none of them lapsing — so the week cannot go to somebody else while the renter signs; dates somebody else holds refuse the save, and overlapping the booking's own are no conflict. One project at a time per booking, and the database enforces it. « Générer et envoyer le contrat de remplacement » freezes the terms and mails a complete contract — same communication, same deposit deadline unless it raises the deposit beyond what came in (above, #2216) — that the renter signs and sends back from their tracking page like the first; a copy refused leaves the project waiting for another copy of the same contract. **Only the countersignature of that copy applies the project**, in one transaction under the asset's lock: the booking takes the new terms, the contract and copies before it read « Remplacé le », and the receivable moves to the new amount even below what was already paid, the difference becoming an overpayment to refund. The status does not change. « Annuler la modification » closes a project without touching the booking and frees its dates; the renter is told by e-mail only if its contract had gone out, and its documents stay, marked « Modification annulée le ». A booking refused, cancelled or expired closes its project with it. **Once a contract has gone out, nothing voids it on its own**: billing coordinates filled in afterwards, say, leave it in force — only a countersigned replacement retires it.

**The renter gives their own billing coordinates with the request** (#1944), into the very encrypted columns a manager types into by hand — one write path, and a manager keeps the right to correct them. The address and a two-letter country (prefilled BE) are required, refused on the server when blank, malformed or too long, and written in the same transaction as the request: a refusal leaves no booking, no occupation and no notification, and none of them ever reaches a notification, a manager's e-mail or the journal. They were first asked only on the tracking page, so that a visitor enquiring about a weekend would not type a VAT number; most bookings then reached the contract step without the address the contract cannot do without, and the optional fields keep that visitor's case light. The tracking page shows them and corrects them under the same rule — the address and the country stay required there —, while the manager's « Facture » page keeps every field optional, so an older booking that has none can still be completed one field at a time. The block presents itself as a task while it is empty and folds away once filled. No email chases it: the confirmation already carries the tracking link and a call to action, and a dedicated message or a reminder about it is deliberately not written.

### 22.6 Documents

A contract and an invoice are generated from a per-asset template, in three frozen levels: the asset's template, the booking's own copy of it (taken at first generation, so editing the template afterwards changes no existing booking), and the PDF. **Regenerating never overwrites**: v2 appears beside v1, because v1 may already be signed.

**A standard body ships as the working default.** While nobody has written a template, the editor opens pre-filled with ScoutMagic's standard Belgian contract and invoice (modelled on the Atouts Camps rental contract — a starting point to adapt, never legal advice) and generation uses that same text, so an asset whose managers never opened the editor still produces a complete contract. Saving any edit takes over; a « réinitialiser » action returns to the standard, and the page always says which of the two regimes is in force.

**The standard contract states what annex 8.1 of the Walloon tourism code requires** (« éléments minimums » of a camp-site rental contract, ministerial order of 1 October 2025, which the Atouts Camps label makes binding — issue #977): the landlord's and the renter's full coordinates, the adult responsible for the group on site, the period with its hours, the asset and **its address**, the price and the charges, the payment terms — the deposit and when it falls due, **the account number and its holder** (the asset's Finance account; without one the contract says the landlord gives it in writing rather than printing a blank), **the free-withdrawal deadline** and the day of the balance — the imposed wording on what each party owes when it fails the other, reproduced word for word, the inventory mention, the courts of the place without depriving a private renter of their own judge, and a place and date of signature for each party. The renter's own withdrawal is a scale worked out in dates for each booking, never « the deposit is kept and everything is due »: nothing owed up to the free-withdrawal deadline, half the price from the day after it until one month before the stay, three quarters in the last month — the stretches follow each other without overlap or gap, the half-price one simply absent when the deadline falls within the last month. A booking whose deadline had already passed when its contract was generated is told that the free period does not apply to it, never offered a past date. **A contract is not generated without the renter's name and address or without the asset's address**, and the refusal says what to complete and where: the renter on their tracking page, a manager on « Facture » for the renter, the asset's settings (« Contrat ») for the asset, which also hold the free-withdrawal deadline in days before arrival. The address of the conditions the renter accepted is printed **and is a real link** in the PDF. A contract is headed by its landlord, never by the site's name. The security deposit is returned « dans le mois suivant le départ ou le règlement d'un dégât en cours d'évaluation »: a damage still being assessed holds it back, so the contract never promises a date a pending incident would break (issue #980). Not legal advice: the text is a starting point to have reviewed.

Keyword substitution happens after the rich text is sanitised, and every substituted value is escaped — a renter whose organisation name contains markup would otherwise have it interpreted by the PDF renderer.

**A renter downloads one file from the site, and only one**: the contract signed by both parties, from their tracking page. Otherwise "for the renter" is a flag that means *email it to them*, not an access right: their documents reach them by email.

**A contract carries two signatures, in order.** It leaves unsigned; the renter prints it, signs it and sends a copy back from their tracking page — a PDF, a scan or a photo of each page. A manager opens it — **as it will be countersigned** (#1532): a PDF opens as its review copy, the renter's pages with what a screen shows over them (annotations such as a signature placed with a « fill and sign » tool, filled form fields, the default view of optional content) drawn in by Ghostscript, made once at the first opening and kept, and the same file is what the countersignature assembles; the renter's file is kept as it came; a photo or a scan opens as itself — and either **validates and countersigns** it, their signature added as a last page (where a signature goes on a photographed page is not something the site can know), the renter then receiving the contract signed by both parties; **the added page says what the unit countersigns**: who countersigned for the landlord and when, the renter's name, the contract the copy answers (the replacement contract for a copy of one) with its version and sending date, the total, deposit and security deposit that contract printed, the SHA-256 of that contract's PDF as filed and of the file the renter sent, the booking's reference, asset and dates and the day the copy arrived; the SHA-256 of the contract signed by both parties goes to the signature's journal line. **Without Ghostscript for the site's PHP** (reported in Santé de l'hébergement), or when it fails on the file, the review copy is the renter's pages without their annotations and fields, the manager must have opened it and ticks in the signature dialog that they countersign it as shown, and the added page says so. A copy whose contract would exceed 20 MB is refused, as too heavy to mail; or **refuses** it with a short reason the renter is mailed, and may send another. **The signature is the manager's account's** (§4.6, issue #926), given in the core's signature dialog, which is the confirmation: with one kept under « Mon compte », the dialog says « Ce document sera signé avec la signature enregistrée dans votre compte. Vérifiez son contenu avant de confirmer. », shows it and offers « Gérer ma signature »; without one, the manager traces or imports one for this contract alone, kept in their account only if they tick « Mémoriser ma signature dans mon compte pour une utilisation future » — unticked by default — in the same transaction as the signed contract, so a countersignature that fails keeps nothing. « Annuler » signs nothing. Locations keeps no signature of its own. **The account that signed is notified, and nobody else** (`rental.document_signed`, « Document signé avec votre signature », issue #926 decision Q1, the same for a signed inventory, §22.7): « Contrat signé » or « Contrat de remplacement signé », the asset, the booking's reference and the date and time of signing, linking to the booking's « Documents » — never the renter, a tracking link or the file, and no e-mail unless its recipient turns that channel on. A notification that fails is journaled and changes nothing of the countersignature. Copies, refusals and countersignatures belong to the contract they answer: a replacement contract (§22.5) has its own, beside the contract in force, on « Documents ».

**A signed inventory is never deleted** (#989), sent or not: its PDF is what the renter and the manager signed, and an e-mail that did not leave is resent from « Documents ».

**Sending is what locks a document.** Its text is editable while nothing of that type has gone out, and read-only afterwards: the renter holds a copy, and changing what that copy was made from behind their back is the confusion versioning exists to prevent. The confirmation on « Envoyer » says so before it happens rather than after. Regenerating is unaffected — v2 still appears beside v1.

**The text is written in rich text, and the keyword hazard is answered rather than avoided.** A contenteditable surface splits a run of text across elements as it is edited, so `{{ prix_total }}` becomes `{{ pri<b>x</b>_total }}` the moment somebody bolds a word that overlaps it. Three layers: each keyword renders as one indivisible chip, the server strips inline markup from inside a `{{ … }}` after sanitising and before substituting, and the "unknown keyword" warning stays the net for what neither caught. **Opening a document opens a new tab**: navigating to a PDF in the installed application would otherwise strand it on a blank screen with no way back, and `/files/{id}` is network-only, so offline the site says there is nothing to serve instead of showing nothing at all.

**A settlement validated after the invoice went out is billed by a supplementary invoice** (#980). The invoice records, when it is generated, what it bills — the booking's latest validated settlement and its kept amount, or the agreed total before any settlement — and prints what it always printed. Once a later settlement is validated with another kept amount, « Facture » offers « Générer la facture complémentaire »: a generated document of its own, numbered with the booking's reference and « C1 », « C2 »…, that carries **only the difference** from what was last billed and sent, the lines added or taken away, and **refers to the invoice it completes by its number (the reference and its version, « LOC-…-v1 ») and its date**. That invoice never changes. When the renter owes more, it states the balance due thirty days after the validation, with the booking's communication and a payment QR code; when the difference is in their favour, the amount the landlord pays back, with no QR. One supplement per settlement, however often the button is pressed; a later decision gives a second one, measured from the first and still referring to the invoice. Its text is not edited — it is worked out from two settlements — and it is generated, sent after a question naming the address (the documents e-mail, no new one) and listed on « Documents » like the invoice. One never sent whose settlement has been overtaken is not sent any more.

### 22.7 The stay

Meter readings are integers in thousandths, taken at arrival and departure; a meter that reads backwards is reported, never guessed at. The inventory checklist is snapshotted into the booking at confirmation, label and all, so editing the asset's list later rewrites no past inventory. "Nobody looked" is a distinct state from "somebody looked and it was fine".

**Photos are evidence, kept small and clean** (#989). An incident keeps up to five photos, a meter reading one. They are added through a « + Photo » tile, not a file field: « Prendre une photo » opens the phone's camera, « Choisir dans la galerie » its gallery, each photo waits as a thumbnail with a cross until it is sent, and the browser reduces it first (2 400 px on its longest side, upright, a JPEG drawn afresh, so no EXIF and no GPS position leave the phone); a browser that cannot sends the file as it is. The server re-encodes every photo before storing it — a JPEG at most 2 400 px on its longest side, upright, with no EXIF and no GPS position — and refuses a photo it cannot read (HEIC, on a server whose Imagick does not read that format) with a sentence saying what to change on the phone, rather than keeping it as it came. The photo inputs ask for JPEG, PNG or WebP, so that an iPhone converts before sending. Photos are added to and removed from an incident until the departure inventory is validated, and a reading's photo until its own phase is; then they are frozen with the PDF. A new photo for a reading replaces the old one, whose file is deleted. Each photo gets a thumbnail; removing the photo, and the retention purge, delete the file and its thumbnail with it.

**The inventory's PDF dates its incidents and carries its photos** (#989). At the departure, each incident reads « 12/07 à 18 h 40 — Porte du réfectoire forcée (photos 3 et 4) »: the moment it was reported, what was found, and the numbers of its photos; every time on the PDF, the signing included, is Belgian time. The photos follow the text in an annex, numbered in its order — the meters first, each meter's arrival photo beside its departure photo on the same row (the departure's PDF shows both), then the incidents' in the order they were reported — two to a row and three rows to a page, each with a caption: its number, the incident or the meter and the end of the stay, the reading for a meter, and the moment. The arrival's PDF holds the arrival's meter photos only. What is embedded is a copy of at most 1 600 px made for the PDF and never stored; a photo whose file is gone is left out, and the numbers run on without it.

**The inventory is signed on the spot, by both parties** (#989). Once the phase is filled in, « État des lieux » leads to a screen of its own, made to be read with the renter on the manager's phone: what the PDF will say — the gaps or the differences, the lines left without a value, the readings and, at the departure, the incidents with their date and photos — and **never an amount, a decision, what an assessment waits for, its reference or a reason**. The manager says what the renter does: « Le locataire signe ici » (the renter types their name and signs with a finger in their own frame), « Le locataire est absent » or « Le locataire refuse de signer », which set that frame aside and warn « Sans la signature du locataire, cet état des lieux prouve moins. Joignez des photos de ce qui compte. ». The manager signs in every case, with the account's signature or one traced there (« Mémoriser » keeps it, in the same transaction), and « Valider, signer et envoyer » is the confirmation — « Annuler » goes back without anything recorded. The PDF ends with two frames: « Accepté sur place par {nom tapé}, signé au doigt », « Le locataire était absent » or « Le locataire a refusé de signer » on the renter's side; « Signature enregistrée appliquée sur confirmation de {nom du compte} » or « Signé au doigt par {nom du compte} » on the manager's; then « Signé sur place, {bien}, {adresse}, le JJ/MM/AAAA à HH:MM », the asset's name alone while it has no address. **It goes to the renter by e-mail whatever they did**, absent and refusal included. The SHA-256 of the PDF as filed is kept with the validation and written to the booking's history, with what the renter did — never the name they typed: **the renter's typed name and drawing exist in the PDF and nowhere else**. The account that signed is notified (§22.6). The screen is answered `no-store` and works only online, like the rest of the stay's pages.

**The inventory can be signed on paper** (#989, lot F). Before validating, « Imprimer la liste à vérifier » on « État des lieux » opens the phase's blank checklist as a PDF, made on request and never stored, for the asset's managers only: each item with what it is checked against — the template at the arrival; at the departure the value found at the arrival, or the template's for a line the arrival has no value for — and a box to tick, each meter with an empty field (beside its arrival reading at the departure), free lines for the incidents, and two signature frames with a date. Walked through and signed by both parties, it is the signature: the fourth choice of the signing screen, « Signé sur papier », sets **both** electronic signatures aside — neither the renter nor the manager signs on the screen, and nothing either posts is read, « Mémoriser » included — and requires a photo of the signed sheet, refused without it (« Joignez la photo de la feuille signée par les deux parties : sans elle, l'état des lieux signé sur papier ne se valide pas. »). The photo goes through the same server-side normalisation as every photo of the stay, is filed with the booking's documents as a « Photo » not meant for the renter (it is in their PDF) that cannot be deleted, and is printed on the last page of the PDF, whose signatures read « Signé sur papier par les deux parties le JJ/MM/AAAA à HH:MM : voir la feuille signée, photo n ». The PDF still goes to the renter by e-mail; the account of the session that validated is recorded with the validation, in the booking's history and in the journal, but no electronic signing is journaled and no « signed with your signature » notification goes out, since nobody signed electronically.

**An inventory is never ticked by hand: an asset with nothing to walk signs a minimal one** (#989). The dashboard's « État des lieux d'entrée » and « État des lieux de sortie » steps have no box to tick and, once signed, never reopen — the renter holds the PDF. On an asset with neither items to check nor meters to read, the step leads straight to the signing screen, where the inventory is one statement: « Bien remis en bon état, sans remarque » at the arrival, « Bien rendu en bon état, sans remarque » at the departure, or the manager's free remark instead (2 000 characters at most), followed at the departure by the incidents noted, with their date and photos — and a departure with incidents and no remark says « Bien rendu ; incidents constatés ci-dessous », never « en bon état ». Having no checklist to print, it is never « Signé sur papier ». It is signed, filed, fingerprinted and sent exactly like a full one; the remark is kept, encrypted, with the validation, and « État des lieux » shows it. On an asset that keeps an inventory, the step leads to « État des lieux », which validates it, late if need be: the departure only starts once the arrival is signed. Both are chased by the reminders until they are signed, a minimal one included.

**The financial decision on a damage stays human.** An incident has three states (#980): « En cours d'évaluation », where it is recorded and enters nothing — with what the assessment waits for and a reference, both optional; « Facturer », where its amount becomes a line of the final settlement, never capped at the security deposit; and « Ne pas facturer », with an optional reason that stays internal. « Trancher » offers all three, says the current one and what each does, and a decision changes at any time, back to the assessment included. Until it is billed, the renter is asked for nothing. There is no « withheld from the security deposit »: it kept the same money as a charge, capped at the deposit, and the incidents decided that way were converted to charges of the same amount once per installation.

**A damage under assessment holds the settlement and the security deposit** (#980). While an incident is « En cours d'évaluation », a settlement version records but does not validate: « Facture » replaces « Valider » with a sentence and a link to the incident, « Finances » says « Caution retenue : dégât en cours d'évaluation », the « Décompte final réglé » and « Caution restituée » steps wait and say why, and the renter's next step is the one sentence that a damage is being assessed and, when a deposit is actually held, that it stays held until the damage is settled. Each version records a fingerprint of the incidents it was computed from (their states and charged amounts); a version whose incidents were decided differently since does not validate and is recorded again. More than a calendar month after the departure — the same day of the next month, or its last day — an attention point says « Caution retenue depuis N jours : dégât en attente de … », N counted from the departure, with the booking's reference, the asset and the insurer's reference, never the renter's name.

The final settlement never modifies the agreed price — it produces new lines beside it, so the evidence for exactly the disputes it exists to settle survives. Only what is priced per person re-scales to the head count that turned up. The per-person fees do, and so does the base price of an asset billed per person and per night or day (issue #2218), up as well as down: the agreed unit price × nights or days × the real count, never below the billable minimum (« 10 pers. (minimum) × 2 nuits »), the top-up to a minimum amount appearing or disappearing with the new base. Every other billing unit keeps its agreed price — the hall still costs what renting the hall costs — and a discount or a hand-edited line never moves, except that a discount cannot take the stay below nothing. A price agreed before the minimum was recorded on it takes what it billed when the minimum applied, and otherwise the asset's current minimum, never above what was agreed. A settlement already recorded or validated is not recomputed.

**A discount granted after the stay is a « Geste commercial » line of the settlement** — a label and an amount, always negative — never a new contract and never a change to the agreed price. **Validating the settlement brings the booking's receivable to the amount kept**: the agreed rental as settled, consumptions and charged damage, less the gesture. Whatever was received beyond it — the security deposit to give back, first — reads as an overpayment in Finance; a damage dearer than the deposit leaves a balance still due, on the same communication, **due thirty days after the validation** (#980) — the settings' balance date, counted before the arrival, is past by then; the latest validated version sets it, and the renter's page, the reminders, « À traiter » and the supplementary invoice all read that day. What the settlement keeps of the deposit follows from the money at validation: the refund owed comes first out of the deposit, so withheld = deposit − min(deposit, max(0, received − kept)). A version validated before #980 keeps its own figures. The insurer who pays a damage pays the unit, usually without the booking's communication: the transfer is attached to the booking from « Finances » (« Rapprocher un virement », §22.5), and the settlement that charges the damage takes it in. **An incident decided after the settlement was validated** leaves that settlement as it is: « Facture » says « Le décompte validé ne tient pas compte de la décision du … » and « Enregistrer un nouveau décompte » records a version with the validated lines — participants, consumptions, gesture — and the incidents as decided now; it validates like any other (§22.6 for what follows on an invoice already sent).

**Closing is guarded, and a balance may be written off** (#980). « Clôturer la location » is refused while a damage is « En cours d'évaluation », while money is still owed back to the renter — the security deposit, or an overpayment such as a payment made twice — or while money is still due, each time with a sentence that says what to do; without Finance, which cannot see the money, only the assessed damage and the deposit's return recorded by hand count. When money is still due on a validated settlement and the unit gives up on it, « Clôturer avec un solde non recouvré » opens a dialog with the amount, a **required reason** (« assurance refusée », « locataire injoignable »…) and the sentence « Aucun e-mail n'est envoyé au locataire ». It is offered only when the receivable still asks what the validated settlement kept, so the amount in the sentence and the one written off are the same. On confirmation — refused if the amount moved since the dialog showed it — the receivable is brought down to what was actually received, a new validated version carries the last validated one's lines plus « Montant non recouvré », with its date and its reason (encrypted, never shown to the renter), the reminders stop, the booking becomes « Clôturée » and its history says who, when and why. That version bills nothing: it never offers nor generates a supplementary invoice (§22.6). **A payment arriving afterwards pays the debt written off first** (#2216), automatically and up to the amount given up (`rental_settlements.unrecovered_cents`): the renter reads « Rien à payer » with no refund promised, the manager « Dette abandonnée payée après la clôture : … », and only what goes beyond the debt is owed back — on the tracking page, the invoice, the dashboard, « Finances » and « À traiter » alike. `statusFor()` counts it from the closing settlement, so the renter's page is right at once; the module's daily pass then raises the same receivable, with the same communication, by what was paid of the debt (through `Finance\Api\ExpectedReceivableInterface`), so that Finance stops listing it as a surplus for the treasurer — idempotent, and written in the booking's history. The booking stays closed, the closing settlement and its reason untouched, and the security deposit keeps the fate that closure gave it: a deposit never paid does not become « reçue » because the debt was.

### 22.8 The calendar, and who sees what on it

Occupancy can be published onto the unit's own calendar. Nothing is copied: it is computed on every generation, so turning publication off removes it with no cleanup and no orphans. An ordinary reader — member, parent, visitor — sees `Local Saint-Georges — loué` and nothing more; only a manager of that asset or the Staff d'U sees the organisation, the head count and the contact. **That distinction is applied before anything is serialised**, never by a template hiding a field it was given.

A cancelled booking is published as cancelled rather than removed, so a subscriber's calendar drops it instead of keeping it forever.

**A manual block over an already-booked period is accepted.** It neither fails nor overwrites the booking: a caretaker away during a letting is a real thing to record, and the two simply coexist. The public calendar shows the day as taken either way, which is all it ever says.

**Managers block and release dates straight on the asset's calendar** (#708, IT-07). A tap toggles one day; a finger slid at once from a day (or a mouse drag) treats every day between the first and the last together, across weeks, the first day deciding whether the gesture blocks or releases. There is no long press (#1657): a stroke that starts sideways or diagonally selects, one that starts clearly up or down scrolls the page — so a single column is selected by starting with a small sideways move. Past days do not react, and a gesture stops at the edge of the month shown. One request per gesture, at release; the days are turned back into periods — extended, cut in two, removed, merged only when their reasons match. The confirmation that follows only reports what changed: changing one's mind is another gesture on the grid, never an « Annuler ». A period always takes the whole asset, whatever its number of units: there is no quantity. The grid is the only place periods are drawn and freed: there is no list of them under it, so a reason is no longer given or changed there. The reasons already stored stay with their days as long as they stay blocked; a period released whole loses its reason, and blocking it again gives it none. A day held by both a booking and the unit shows both.

### 22.9 Correspondence

With the Courrier entrant module, replies are attached to the right booking automatically: by the signed reply address the site's own mail carried, then by the reference in the subject when the renter is the one writing, then by the thread headers, then by the sender's address inside a window around the stay. **An ambiguous match attaches nothing on arrival** — a manager reading the wrong file has no way to know it is the wrong one. With the AI connector, the model then settles it within the hour, choosing only among the bookings the rules put forward — several of one renter in range, or the one a reference names when somebody the booking does not know quoted it — or none; its choice is marked as the model's, teaches the booking the sender's address, and « Détacher » undoes both. Without the connector, the message appears on no booking. Every attachment says how it was made, and a sender match is labelled as the guess it is.

**Every booking has a « Messages » page, whatever the mailboxes** (« Courrier » until #1966; its old address redirects). It shows the exchange with that booking's renter and nothing else, read as a conversation, oldest first and opened at the bottom: the renter on the left, the unit on the right, each message with its author and its channel — the tracking page, an e-mail, the unit's box. An e-mail shows its subject, with « Voir » to read it whole; the site's automatic e-mails show nothing else. A struck-out eye beside the date marks what the renter's tracking page does not show; « Afficher au locataire » / « Masquer au locataire », in each message's « … » menu, changes it for all the managers, until one of them decides otherwise, without telling the renter — showing asks for a confirmation first, and an e-mail of somebody else is then presented as such, with neither name, address nor attachment. « Écrire au locataire », under the last message, opens a dialog. A long message unfolds with « Lire la suite » and the text it quotes stays folded. A received message lists its attachments, downloadable; an e-mail the site sent names the documents it carried on its card. The PDFs, Word files and photos of a filed message — received, or sent from the unit's box — also become documents of the booking, « Non classé » and internal, never twice for the same file: the contract the site generated, sent again by hand, stays one document. Other files stay on the message. An e-mail of the site that could not go out is marked « échec d'envoi », with « Renvoyer », which sends the same text again with the booking's current tracking link — once, however many clicks arrive at the same time; the stored copy never keeps that link, and shows « [lien de suivi masqué] » in its place. Whether a box is dedicated to rentals or shared with other modules makes no difference here; without a box gathering the rentals' mail, or without the Courrier entrant module, the page says so. Only mail that reached a box of the unit appears: an e-mail written from a personal address does not. There is nothing to sort, attach or confirm: a message the rules cannot attribute — several bookings of the same renter in range, or a reference quoted by somebody who is not the renter — appears on no booking unless the model settles it (above). **« Détacher »** comes after a confirmation (« Ce message ne concerne pas cette réservation ? »): the message leaves the booking with the attachments nobody re-classified, a document already filed — a signed contract for instance — stays, and the message is **never filed under that booking automatically again**, while it may still be filed under another. Nothing on this page deletes a message.

**The two sides write to each other on the site** (#1966). A manager writes from the field at the bottom of « Messages » — « Écrire au locataire » on the dashboard leads there —: an e-mail of the site, signed with their name, with the tracking link and the booking's reply address, no attachment. The renter writes from the tracking page (« Envoyer un message », 2,000 characters, for as long as the link works, a cancelled booking included), and that page shows the exchange, « Vos échanges avec nous »: what the renter wrote and what the unit wrote to them, signed with its author's display name, or with the unit alone for a message sent from the unit's box — never what the unit wrote to anybody else, nor an internal note. **Sending does not reload the page, on either side** (#2003): the field and its button wait for the server, then the message appears in its place, the field is emptied, the manager's dialog closes and the page shows the end of the conversation. A refused message, or an answer that never came, leaves the words where they are, to be sent again — a message already kept is recognised and never written twice. A manager's message kept but whose e-mail failed is in the conversation, « échec d'envoi », with « Renvoyer ». Without JavaScript the form posts and comes back to « Messages ». **An e-mail that has become pointless is not resent**: a reminder for a signed copy already received, a decision or a contract of a booking cancelled since; the reason replaces the button.

**Each new message is announced, and counted until read — by the team.** When an e-mail is filed under a booking, or the renter writes on the tracking page, its asset's managers receive « Nouveau message du locataire » — the booking and a link to its « Messages » page, never the sender or the subject. The count is the team's: a badge on the booking's rail, a banner on the dashboard, the booking under « Nouveaux messages » on the asset's overview and a count on its « À traiter » line. It drops for everybody once one manager opens the page, where « Nouveaux messages » marks where the ones nobody had read begin; « Marquer comme non lu » puts a message back for the whole team.

**What the unit wrote to the renter from its own box is there too.** On a box opened to the rentals, the folder the server marks as sent mail — or the one the operator names under « Dossier des envoyés » — is read as well, and an e-mail sent from it is matched the same way from its recipients: the reference when a recipient is the renter, the thread, then the recipient's address inside the window. It is shown « Envoyé », addressed « À : » the renter, never announced and never counted as unread. A sent e-mail filed under no booking is not kept, and the copy a provider keeps of an e-mail the site sent is never shown twice. Other modules never see sent mail.

**A booking knows the renter's other addresses.** The « Messages » page lists them, folded, under « Adresses du locataire » — the treasurer, a partner, a work address — which a manager adds or removes; each change is in the booking's history. Mail from or to one of them is matched exactly as the renter's own: the reference counts when they quote it, and the window when they write without it. When a person files a message by hand from the unit's general mail, or the model files it, the sender — or, for a message the unit sent, its only recipient — is added and marked « ajoutée automatiquement »; « Détacher » on that message removes it again, while an address a manager typed stays. Removing an address leaves the messages already filed where they are.

**A renter's « Répondre » names the booking.** Every e-mail about a booking carries the signed reply address when the operator allows it. With signed addresses off, the site's ordinary reply address applies, and a reply quoting the reference is still matched. Mass mailings are not affected.

### 22.10 The paperwork register

Per asset: a free-text label, an optional document, an optional expiry, a remark. **It is a reminder list and not a compliance check.** The module knows no regulation and computes no status: what a hall needs differs by commune, by federation and by year, and a green tick derived from a date would be a legal opinion. Suggested labels live in configuration so a rename costs a text field rather than a release. The page says all of this above everything else on it.

### 22.11 Reminders

Thirteen of them, from "a request nobody answered" to "a deposit still held after the stay". Eleven go to the managers of that asset through the notification centre; **two go to the renter, by email** — the practical information before the stay, and the signed copy still due before a hold runs out — because a renter has no account and a notification would reach nobody. None of them carries a name: a reference and an asset, and a link to the file where everything is.

**The money settings are three independent saves** (issue #1355): « Suivre les paiements via le site », saved the moment it is ticked with a toast and refused, back to its stored state, while no Finance account and category are pinned; « Acompte » with the two deadlines; « Caution ». Each keeps everything else, the account and the category included, and the deposit and the security deposit stay settable without Finance, since the contract states them. **The landlord is a choice of two**: the default one, named on the page and computed without the asset's own, or one specific to the asset. **The reminders section is a summary** — active reminders per recipient, customised delays, those switched off — and its fields sit in a dialog where each reminder names who it goes to, the asset's managers or the renter.

**Every delay is a setting, and an asset may differ from the unit.** Each reminder has a unit-wide default, and the asset's own « Réglages » page carries a « Rappels » section where one may be delayed, brought forward or switched off — a remorque has neither an inventory nor a security deposit, and those reminders on it are noise. A field left empty takes the unit's number, which is written underneath so what a manager reads is what would actually apply; **0** means "the day itself". Switching a reminder off is a separate checkbox, never an empty field.

Money that has not arrived is asked about again every week, because the answer can change between two Mondays — and the asking stops once the renters have arrived. **The missing contract is the one exception**: it gets a single second chance, once the stay is close, because a contract is a thing somebody has to sit down and produce rather than a payment that may already be in flight. Everything else is said once: an inventory nobody recorded will still be true next week, and repeating it teaches a unit to ignore the whole channel.

That second chance is **derived from the delay in force**, not fixed at three days out, so a unit that shortened the lead time does not get both sends on top of each other — nor, below a week, a daily nag where one extra nudge was promised. Two sends, whatever the number configured.

**A closed booking is chased for nothing** (#980): closing is the unit saying it is over, and since, with Finance, the closure is refused while money is due or a deposit still held, the only balance left on a closed booking is one the unit wrote off on purpose.

Nothing fires *on* a date — every rule is "is this true today" — so a host whose scheduled task ran late sends today rather than never. The configuration page says plainly when no real cron is detected, because on shared hosting a reminder can then arrive hours late and a unit that does not know that reads the delay as a bug.

### 22.12 Retention

A booking is deleted in full — lines, documents, files, tokens, readings, inventory, incidents, settlement, attached emails — after a configurable delay **counted from the close of the accounting year its last fact fell in**, so every letting of one financial year purges together. A refused or abandoned request is deleted on the same terms.

**Its last fact, not its departure** (#1533): the most recent of the stay's departure, the request's receipt, its passage to a final state, the last entry of its history and — with Finance — the last payment imputed to its receivable. A manager can move a stay's dates; the other four are facts nobody edits, so a booking received or touched within the retention is never purged, whatever its dates say. A manager may still enter a past stay after the fact, but not one ending before the first day of the previous scout year, and moving a stay to a departure already past writes a line in the site journal — reference, old and new dates, author — which outlives the booking. The purge's own journal line names the references it deleted, and nothing about the people.

**One anonymous row survives**: asset, month, days, amount. No identifier, no token, no file, nothing rattachable to a person. It exists so the asset's three figures — requests waiting, days let this year, this year's revenue — stay true after the purge instead of dropping to zero one morning. The default of seven years follows Belgian bookkeeping usage and is offered as an aid, never as legal advice.

### 22.13 What the AI may and may not do

With the AI connector enabled, a manager can ask for help: read a meter index off a photo, propose a category for an attachment, summarise a thread, list what a request does not say. **Every one of those is a suggestion a human accepts or discards.** The AI never accepts or refuses a booking, changes an agreed price, blames anybody for damage, withholds a deposit, triggers a refund or moves a final financial status — and the code that talks to it has no way to write anything at all. **One exception, and only one: filing an e-mail** (§22.9). Among the bookings the rules put forward for a message, the model may pick one, and the message is filed there marked as its choice — visible on the Messages page and undone by « Détacher ».

## 23. Inbound mail module — a read-only mailbox gateway (module inbound_mail)

Not a mail client. A gateway that connects one or more of the unit's own mailboxes **in read-only mode** so other modules can attach the replies that belong to them.

### Failure diagnostics

Every failed manual refresh records an `inbound_mailbox_sync_failed` event with its actor, mailbox address, origin, step and safe diagnostic codes. Scheduled refreshes journal the first failure and changes in its nature, then one `inbound_mailbox_sync_recovered` event on recovery. The deduplication signature is acknowledged only after journal acceptance, so an unreported scheduled diagnostic is retried while the same failure persists. Known credentials and email addresses are masked together in server refusal lines, including overlapping values. Authentication command payloads are removed without hiding ordinary login explanations, control characters stripped and retained text limited to 300 characters. Debug transcripts and processing-message contents are not retained. An unknown server token may still survive redaction; this residual risk is documented and applies to support archives too. The refresh flash message remains unchanged, and a journal write failure does not interrupt the refresh.

### 23.1 What it never does

It never marks a message read, never moves one, never deletes one, never creates a folder. The client contract has no vocabulary for any of it: bodies are fetched with `BODY.PEEK[TEXT]` and folders opened with `EXAMINE` — no flag is set and then removed, either (#1231) — so a treasurer who works through an unread inbox does not find it emptied by a background task.

### 23.2 What it keeps, and what it throws away

**Everything read is kept, recognised or not** — a message no module recognises is stored like the others, listed on the Chef d'Unité's « Courrier » page where it can be oriented by hand, and removed automatically after the configured retention (90 days by default) when it is associated with nothing — a proposition nobody confirmed does not keep it. Discarding it, as the module first did, silently lost a registration sent to the wrong address with nobody able to find out. The read position still advances past every message, so one awkward newsletter cannot block a mailbox forever. **A message the site does not read still shows** (#2102): too large (8 Mo by default, adjustable, and never more than the server's memory can take), too complex, of unknown size, or fatal to three passes, it keeps a line with its sender, subject, date, size and the mention « Non lu » with the reason; its content stays in the unit's own box. **The first relève of a folder is limited** (a new box, a folder ticked later, the sent mail, or a folder the server renumbered): only the messages received in the last 12 months, at most the 5 000 most recent by the server's reception date — never by their number on the server — and the journal says how many older ones were left aside.

A message keeps its subject, sender, date and both bodies, all encrypted at rest. The HTML is cleaned once on arrival and **remote images are removed rather than proxied**: a hidden image in a stranger's email is a read receipt, and proxying still fetches it. It is read in an isolated frame where no script can run, sized to the message; a link in it opens in a new tab.

### 23.3 Attachments

PDF, images and office documents only — no archives, nothing executable — with the real type read from the file's own bytes rather than its name or what the email claimed. Signature logos are filtered out, and the same file arriving ten times is stored once.

### 23.4 Configuration

`Configuration > Courrier entrant`, **superadmin only**. Several mailboxes at once, each with one of two usages: **the unit's general mail**, which every active module reads, or **reserved to one module**, which that module alone reads — a module has at most one reserved address, and the site refuses a second; the seed boxes of « Courrier sortant » are the exception, reserved only and possibly several, never the general address. There is no other setting about who reads what, and a box works as soon as it is saved. A box has no name: its address is what every screen shows. A manager may *use* a configured mailbox in their workflow but only ever learns its address and whether it is working — never the host or the port. Passwords are encrypted, never redisplayed even partially, and never appear in an error message.

**The list** shows one card per address: the address, its usage in one sentence, its state and last relève, and on a failure the sentence that says what to check, with Modifier, Désactiver and Supprimer — no host or port, and no per-module setting. **The form** asks, in this order, the address, the app password, the server, the port, the encryption, the usage and, for a reserved address, the module (only the active modules that read mail and have no reserved address yet). The usage proposed is the general mail while there is none, reserved to a module afterwards — a default only. When the provider is recognised from the address or from its domain's MX (Gmail and Google Workspace, Outlook and Microsoft 365, OVH, Infomaniak), the server, port and encryption are prefilled and, for Gmail the app-password help shows under the password field, and for Outlook and Microsoft 365 a sentence that Microsoft generally refuses IMAP password logins — only an OAuth connector, which the module does not have, would work; an unknown provider leaves them empty. **« Dossiers lus » shows only once the connection the form holds has answered** (#1343) — when the settings are complete, or with « Vérifier la connexion et choisir les dossiers » — and hides again when the server, address, port, encryption or password changes: the inbox ticked for good (it is always read, whatever the server calls nothing else), then the server's own folders to tick, none ticked by default, without its special folders (junk — except for a seed box —, trash, drafts, « Tous les messages », « Suivis », « Important »); a server that marks none of them lists them like the others. The sent folder is the one the server marks, shown as found automatically, or else chosen in a list of the server's folders — no folder name is ever typed. Saving checks the choice against the listing of the same verification. Without JavaScript the list never shows: a new address reads its inbox alone, an edited one keeps its folders. A box saved before this reads its inbox even when its list did not name it; a folder it names that the server lacks fails the relève, naming it. **« Vérifier et enregistrer » connects first**: an address that does not connect is not saved, and the form comes back filled as typed except the password, with one sentence saying what to check. An edit with an empty password keeps the stored one. A verification is not a relève (#1325): it never dates « dernière relève ». Listing the folders writes nothing on the box; a verified edit clears the error the list showed, which was about the settings it replaced, and the next relève says whether reading works. **« Relever le courrier maintenant », in « Courrier reçu », says what the boxes did**: a success with the messages read and kept, a partial relève when some boxes failed, a failure when all did. **A relève error names the step it stopped at** — connection, folder list, opening a watched folder, reading the messages, or processing what was read — and « le serveur n'a pas répondu » is said only of a connection that never happened. The server's own words are never shown; the server's error log gets the step and the technical names.

**Gmail connects over IMAP with an app password**, deliberately: a native connector would oblige every unit to pay for an annual security assessment, without which their sync would break every seven days.

**Signed reply addresses**, on by default (« Adresse de réponse signée sur les e-mails envoyés »): the mail the site sends about an object carries a `Reply-To` of the form `locations+rental.LOC-K7Q2M4.9f3a1b2c4d5e@unite.be`, so a bare reply is attached to that object on arrival whoever writes and whatever the subject. The twelve hex characters are a keyed signature; an address without it is an ordinary address. Requires a watched box whose account is an address and a provider that accepts `+tag` addresses; the operator turns it off when replies bounce, and replies to mail already sent are still recognised.

### 23.5 What a consuming module gets

Messages for one of its own business objects and — on the box reserved to it — that whole box's mail and its own standing propositions, through a triage list scoped to the references the requester may reach. **On the general box, a module's users never see a proposition** (rule A): it stays in « Courrier reçu », where the Staff d'U, who sees everything, confirms or dismisses it — the attention page counts those waiting — and once confirmed the message is attached and the module sees it. There is no "all messages", no mailbox listing and no search — so a manager who may open a booking does not thereby gain a window onto the unit's correspondence. A module says what it is sure of (an association, made unattended) and, if it wants a person to decide, what it merely suspects (a proposition, confirmed or dismissed by a person); when several objects fit, it proposes each and chooses none — or, like the rentals, files nothing — at most asking the AI connector, when the unit has one, to say which proposition to show first. A module may also record the Message-IDs of the mail it sends about an object, so the first reply to that mail threads onto the object even with the reference gone from the subject. A person's manual filing is a signal the module may learn from (an address the object did not know); an automatic one never is. A module may ask to be told when its propositions are written, and tells the people who settle them through an ordinary, declared, disableable notification (`camps.mail_proposition`, `camps.stay_from_mail`, `finance.mail_proposition`) that names the object and never the sender; what nobody settled on its reserved box is counted on the attention page, per module.

## 24. Mail merge — publipostage from an Excel file (module mass_mail)

An extra list type on the composition page: the recipients of one email come from a chief-uploaded Excel file instead of a mailing list, and **each row of the file is one communication**, with its own values: **one message per distinct address of the row**, each to that address alone. Addresses are never deduplicated between rows (two rows to one address are two messages), unlike a classic list, where an address shared by several members receives one message (§8).

### 24.1 The file

- `.xlsx` only, **first sheet only**, first row = column headers.
- Per row, delivery is resolved in this order: a non-empty **"Tiers"** value designates the member with that Desk identifier — one message goes to each address known for that member, an "Email" column on the same row is ignored for sending (it stays a variable, and the import warns, naming the lines), and the row appears once on that member's page (two rows for one Tiers, two entries); otherwise a non-empty **"Email"** value is the destination (several addresses allowed, separated by `;` or `,`; an address written twice in one cell gets one message, with a warning quoting the cell) and the row belongs to no member's page and notifies nobody; a row with neither, an unknown Tiers, or an invalid address **refuses the whole file**, with an error report naming every offending line at once. Nothing is partially imported.
- Header recognition is alias-based (case/accent-insensitive): "Tiers" ≡ "Identifiant Desk"; "Email" ≡ "Email(s)" ≡ "Contact" ≡ "Adresse email" ≡ "Courriel". The site's own Excel exports (member exports, form responses) are therefore reusable as audiences without editing.
- Every column is a **merge variable**, insertable into the subject and the body from the editor ("Cher {{Prenom}}, tu devras payer {{Montant}} €"). Values are always substituted as text (HTML-escaped in the body). A duplicated Tiers or address across rows is allowed (one row = one email) but reported as a warning at import.
- The uploaded file itself is deleted immediately after parsing; the imported rows are stored encrypted.

### 24.2 Who, and the rest of the flow

- Available to **every chief** (deliberate: the file, not a section list, names the recipients). An imported audience can only be used by the account that imported it, or a chef d'unité; every import is journaled.
- A « Tiers » code resolves any member of the unit, former members included, so that they can be invited to events (accepted by the maintainer, issue #1541).
- Scout-year selection does not apply — the file defines the audience.
- The normal draft → test → send workflow is unchanged. Test mode adds a **per-row preview** paging through the file's rows with the real substituted values (plus warnings for unknown variables and empty values), naming the addresses the row will go to, each separately; the test email carries the previewed row's values. The tracking page shows one line per message with its row number; a row left with no address appears as « Aucune adresse valide ».
- Every message carries the same one-click unsubscribe; an unsubscribed address is remembered (as an irreversible hash) and excluded from every future mailing.
- « Nouvel email » notifications: at most one per account and per row; three rows for three children to one family address notify that account three times.

### 24.3 Retention

Imported audience data is purged automatically **18 months** after the email was sent (fixed, non-editable setting), or 7 days after import if never attached to an email. The send tracking itself survives; the external-unsubscribe list is never purged.

### 24.4 Audience-reusable exports

Every Excel export of people the site produces — member exports ("Membres par section", the admin member search's results/selection export) and, for their contact column, module exports such as form responses — uses headers the mail-merge importer recognizes ("Identifiant Desk" ≡ "Tiers", "Email(s)"/"Contact" ≡ "Email"), so any of them can be re-imported as a mail-merge audience without editing. This is a standing rule for future exports too, not a per-screen coincidence.

### 24.5 Un envoi est une page

Chaque envoi — publipostage ou liste classique — a **sa propre page**, `/mass-mail/{id}`, avec son fil d'Ariane (*Espace animateurs / Envoi de mails / {sujet}*) et trois vues : **Composition**, **Destinataires**, **Suivi**.

C'est là qu'un brouillon s'écrit. Un brouillon dure : on le compose en plusieurs fois, on y revient le lendemain, on met le lien en favori, on l'envoie à un collègue pour relecture — rien de tout cela n'est possible dans une fenêtre. Partout ailleurs sur le site un détail est une page (un article, une campagne, une facture, une fiche de membre, un séjour) ; l'envoi de mails ne fait plus exception.

La création aussi : « Nouvel email » ouvre `/mass-mail/new`, la même page vide, qui redirige vers le brouillon créé. Le comportement ne change pas — mêmes listes, mêmes années scoutes, même import Excel refusé en entier avec ses lignes fautives, même aperçu par destinataire — mais le dépôt du fichier passe par la zone de dépôt du site, et l'éditeur de texte riche est celui des autres pages.

**Destinataires** répond, avant l'envoi, à la question qu'on se pose en dernier : à qui cela va-t-il partir ? Le fichier ligne par ligne pour un publipostage, sinon le nombre de messages (un par adresse distincte) et d'animés ciblés que la liste donne à cet instant — recompté à chaque visite, parce qu'une liste est vivante. Une fois l'envoi lancé la liste est figée, et la page renvoie vers **Suivi**, qui dit ce qu'il est advenu de chaque message.

## 25. Leadership module — three lists of people to contact (module leadership)

A reading tool for the unit team. It turns the Desk import into three lists and stores almost nothing, which is what stops it ever disagreeing with Desk. Four pages, all reserved to the chefs d'unité, plus one card each member sees on their own page. See ARCHITECTURE.md §8.65 for implementation detail.

### 25.1 What it never says

Two prohibitions shape every page, and both matter more than any feature listed below.

**Never a paperwork status.** The site holds nothing about a CQA or an extrait de casier judiciaire — not the document, not a date, not a state, not a reason, in any table, and not in the unit note either. So no page ever says one is in order, missing, valid or expired, there is no green tick and no "éligible ONE", and the verification itself belongs in Desk.

**Never "en ordre" for somebody who is not flagged.** Desk prefixes a function with « candidat » while obligations are not — or are no longer — in order, and takes the prefix off again by itself. Not being flagged at the last import says what Desk thought then, not what is true now, so somebody absent from the candidates list simply gets no line rather than a reassuring one.

Everything shown carries the date of the import it came from, because nothing here is fresher than that. Every threshold applied is shown with a version and the date a human last checked it against its source.

### 25.2 Formations

The unit's own free-text note (one for the whole unit, never one per member or per section — not encrypted, and the page says so), then:

- **À convaincre de commencer** — exactly two profiles: pionniers in their last branch year, and animateurs in their first year in the unit. Deliberately not a third: somebody starting the path in their fourth year of animation will not finish it while they are still animating, so listing them would misrepresent what starting achieves. With only one imported scout year the first-year half cannot be computed at all, and the page says so instead of showing an empty list.
- **Parcours à terminer** — everybody between T1 and T3, closest to their brevet first.
- **Situation des staffs** — per section: headcount, animateurs, brevetés, then a plain sentence saying what the ONE subsidy rules ask for and whether that is the case today. No colour, no score, no verdict: the module knows the ratio and nothing else — not a derogation, not an animateur borrowed from another section, not what the unit agreed with its ONE contact.
- A collapsible block listing the raw Desk formation levels the site cannot resolve, with the means to attach each to a step. This is the only place the mapping is edited: somebody who has just read "le calcul peut être incomplet" fixes it without leaving the page.

**Only the BACV counts towards the ONE ratio.** It is the qualification that body recognises; the Woodbadge is internal to scouting and carries none, and a brevet whose kind nobody recorded — the legacy « Brevet non précisé » box — *might* be a BACV, which a figure with regulatory weight may not read as *is*. The number therefore **falls** on the day a unit updates, and a sentence above the ratio says why: « {N} animateurs ont un niveau de formation à préciser. Ils ne sont pas comptés dans le ratio ONE », with a link straight to the mapping block. Without that sentence the change would be worse than no change at all.

An unresolved level is never counted as a brevet, so the brevet count is a **floor**. The page therefore warns that the count may be incomplete only where that could change the answer — never when the threshold is already met, and never when the section is short of animateurs (no level changes a headcount). The legacy box stands on the same side of that asymmetry — never counted, so never inflating the figure — but it is named in its own sentence rather than in the unrecognised list, because the site *does* recognise it: what is missing is which brevet it is.

**Parcours à terminer covers the path itself, and the Woodbadge is not on it.** T1 and Pi-days are two entrances to the same corridor, then T2 → T3 → BACV; the Woodbadge has no next step, so nobody is asked to follow it up. It is not a reason to appear on « à convaincre de commencer » either: that list is for somebody with no formation encoded at all.

### 25.3 Obligations

**Anniversaires des 20 ans** — animateurs reaching 20 within the alert window, with the days remaining. The only thing on this page that can be seen coming, and therefore the main block: from that age an extrait de casier judiciaire is legally required.

**Candidats au dernier import** — identity, age, function, section. Not a list of arrivals: the flag returns on its own when a CQA or an extrait expires, for an animateur of fifteen years exactly as for a newcomer.

One message per candidate, and nothing more precise, because nothing more precise is knowable: under 20, « CQA à signer » (the extrait is not yet required, so whatever is outstanding is the CQA — first signature or renewal alike, which is what Desk's own single label means); at 20 or over, **and when the birth date is unknown**, « CQA ou extrait — à vérifier dans Desk ». Age can only ever *exclude* the extrait, never name the missing document.

### 25.4 Intendants

From 1 September to 31 May: the registered stewards, longest-running first, with the days elapsed — attention past three weeks, critical past a month, against the free occasional-registration window. From 1 June to 31 August: no countdown at all, and a reminder that a registration then costs a guest fee even for a single day and that stewards should be deregistered after camp. No amount is ever shown.

When Desk holds no start date, the count falls back to the member's first appearance on the site, and **the line says that is what it is** — never a countdown presented as a Desk registration date. With no date at all there is no countdown, and the line says so. Stewards below the minimum age are reported separately, because it is a different question from the days and would be missed inside a list sorted by something else.

### 25.5 On a member's own page

The training path (T1 → T2 → T3 → Brevet) and the next known step, **visible only to the member themselves** — a chief or chef d'unité looking at somebody else's page does not see it, even though they may open the page. A level the site cannot resolve lights up no step and says so, rather than drawing a path nobody verified.

### 25.6 Out of scope

No export of any kind (planned separately), no per-member or per-section note, no "wants to become an animateur" field, no rules engine, no score, no percentage, no widget on the Staffs page, no public route, and no offline caching of any of these pages.

## 26. Camps module — the places the unit camps on (module camps)

"Où est-on déjà allés, et est-ce que c'était bien ?" is the question a staff asks every winter, and the answer used to live in the outgoing staff's head. This module keeps it: the terrains, the stays made on them, who to call, what it cost, and what the previous staffs thought. Reserved to animateurs; a few actions to the chefs d'unité only. See ARCHITECTURE.md §8.67 for implementation detail.

### 26.1 Two things, and neither is ever deleted

A **lieu** is a plot of land. A **séjour** is one stay on it. A stay that did not happen is *annulé* — never removed, because a place that cancels on its guests six weeks before departure is exactly what a future staff needs to know. A place that has fallen out of favour is *archivé*: gone from every ordinary screen and from search, still readable from the Archives.

Every field of a place is stored in clear: a plot of land is not a natural person, and its name and address are what the search runs on. Everything about the **people** attached to a stay is encrypted.

### 26.2 Dates, or a year

A stay carries real dates, or a bare year — never both, never neither. Half of what a unit remembers about its own past is "on est allés là en 2012", and refusing that would be refusing the memory. A year-only stay stays *à venir* for the whole of its year and becomes past on 1 January; nobody moves it by hand, and there is no status column for it.

### 26.3 The people

Contacts hang off the **stay**, not the place: they freeze the details used at the time of that booking, and a caretaker who has since left is a fact about that camp rather than an error to correct. They are the site's only **external third parties** — owners, caretakers, a neighbour with the key — with no relationship to the unit and no account here.

A contact can be **anonymised** at their own request (chef d'unité). Every row sharing that e-mail anywhere in the module is blanked, and so are the values those rows left in each affected stay's history. The confirmation screen states how many contacts and how many stays before anything happens. What survives is that a contact existed, when and by whom it was added — facts about the stay, not about the person.

### 26.4 The reviews

One review per stay, written and editable by every animateur: a unit speaks with one voice about a field it camped on. A **cancelled** stay may be reviewed — that is often the most useful thing to record — but never rated: nobody camped there. A place shows the rating of its **most recent rated stay**, with its year, and never an average.

The day after a stay ends, the animateurs of its sections are invited to write it — **once, with no reminder**. No section set sends it to the chefs d'unité only, never to everybody.

### 26.5 Finding a place again

Search covers a place's name, address, postal code and city. It deliberately does not reach the contacts or the booking person: those are encrypted, and the search box promises only what it delivers.

A **map** shows the places that have coordinates, collapsed by default and loaded only when opened — drawing it contacts the tile provider with the reader's IP. Coordinates are found automatically from the address, one place at a time in the background; **the moment somebody types or corrects them by hand, the automatic search never touches that place again**.

When a place is created, the ones that may already be it are offered. The comparison is textual first; an AI is asked only when that cannot decide, and it may only ever suggest. Places taken over from a former site by the data migration module (§49.5) go through the textual comparison alone, archived places included: a certain match is left untouched, a possible one is neither created nor merged and is named in the import's report, and the coordinates the old site gave are locked as typed by hand.

### 26.6 Putting things back together

Two **lieux** that are one plot can be merged (chef d'unité): every stay follows, and the merged place is archived. Two **séjours** of the same place can be merged by any animateur — safe to open that wide because nothing is lost: every value the surviving stay already had is appended to its note, dated.

Archiving a place is **refused** while a confirmed stay is still to come there. Hiding a terrain from search while the unit is booked to leave for it in July is how a staff loses the address of the field they are going to.

### 26.7 The mail, when there is any

With a **shared** mailbox the module claims narrowly: a reply in a known thread, or a known contact writing near their own stay. Never on a word in a subject.

With a mailbox declared **dedicated to camps** on `/config/courrier-entrant`, no other module reads it and the module's own users see all of it — including what nobody could attribute, which is stored like every other message and removed by the inbound-mail retention. Several stays matching one sender produce one proposition each and no attachment: choosing between them is a person's job.

What a message says is read conservatively — a date range, a single price. **An empty field is filled; a field that already has a value is never overwritten.** The reading is parked beside the value it argues with, with Appliquer and Ignorer, and both answers are recorded.

### 26.8 The summary

With an AI connector active, a place carries a few sentences summing up what its stays and reviews add up to, regenerated daily when something changed and never on a page view. It receives reviews, ratings, prices, statuses, dates, participant counts and sections — **never the contacts, never the received mail**. It is shown dated and explicitly as not a source of truth.

### 26.9 Out of scope

Deposits, payment tracking, contractual deadlines, a reservation workflow, cost per participant, bulk import of old camps, sharing places between units, several individual reviews per stay, sub-scores, rating averages, full-text search inside e-mails, documents or review comments, and deleting a place or a stay.

## 27. Calendrier — voir et modifier, deux réglages (module calendar)

### 27.1 The problem

A calendar had a single setting, « visibilité », that answered two different questions at once: who sees it, and who writes in it. A unit that wanted its "Animateurs" calendar readable by the animateurs but written only by the chefs d'unité had no way to say so — restricting it also removed it from the animateurs' screen. And any chief could create, move or delete an event in *any* section's calendar, including sections they have nothing to do with.

### 27.2 Who may write

Two conditions, both required:

- **The section.** A section's calendar is written by the animateurs of that section. A chef d'unité staffs every section and therefore writes everywhere. A supplementary calendar (the "Animateurs" calendar and any custom one) belongs to no section and is unaffected by this half.
- **The setting.** Each calendar carries its own « Modifié par » — *ses animateurs* (the default, which is how every calendar behaved before) or *les chefs d'unité*.

### 27.3 Who may read

Unchanged. « Vu par » alone decides it, and the month grid still shows the whole unit's activity to every animateur: an animateur of the Baladins goes on seeing what the Louveteaux are doing. Only writing is narrowed.

### 27.4 The two settings together

« Modifié par » may never reach further than « Vu par » — somebody who cannot see a calendar cannot write in it. Narrowing the audience to the chefs d'unité therefore raises « Modifié par » to the chefs d'unité with it, silently and by design; the opposite move, widening the write setting past the audience, is refused with a message.

### 27.5 In the interface

Both settings sit side by side on the superadmin calendar configuration page, on section calendars and supplementary calendars alike — the same labelled pair, in the same card, stacking one above the other on a phone rather than being squeezed onto one line — and each saves on change, with no « Enregistrer » button and a message confirming it. The page says that plainly, since a control that saves itself is indistinguishable from one that does not until you look for the button.

The warning that « Vu par » does not restrict the ICS links is stated once, above every calendar rather than above the supplementary ones only: a section calendar has no individual link, but its events travel in the « Unité complète » feed and in every member's personal feed just the same.

That page configures **one** notification, the reminder before a multi-day event. The evening-before activity reminder goes out at a fixed hour and is each member's own choice in their notification preferences — a second unit-wide setting for it existed on no page and only made the configuration look like it held two. On the chiefs' calendar page, an animateur is offered only the calendars they may actually write in — the "new event" dialog lists those and no others, and a day cell or an event belonging to a calendar they cannot write in does not open the form. An animateur the Desk import left attached to no section at all is told so on the page rather than left wondering why nothing opens; supplementary calendars remain available to them.

### 27.5a Emptying a calendar (issue #2112)

« Supprimer tous les évènements », on every real calendar's row of the configuration page — section, supplementary and the default « Animateurs », never « Unité complète », which holds no event — deletes the calendar's events, past and to come, and keeps the calendar: its settings, its colour and its ICS links. The button is disabled on an empty calendar. The confirmation names the calendar, says how many events are over and how many are not, and that the attendance recorded on them goes too, for good.

- **All or nothing**, with what a single deletion does for each event: pending reminders and automatic retros cancelled, attendance erased. Nobody is notified. The events of other modules shown in the calendar (rentals, duty periods) are not stored there and stay.
- **Exactly what was confirmed.** If an event was added or deleted since the page was shown, nothing goes and the page asks to be reloaded.
- **Refused while a carpool still to come is linked** to one of the events (the maintainer's decision): the message names the events. A carpool whose last trip is over refuses nothing, nor does a carpool module switched off. A single deletion is unchanged: it never refuses (§45).
- **The same ICS address fills it again** (§49.8): the import forgets the events emptied this way. An event deleted alone is still not brought back.
- Retrospectives already created stay, as after a single deletion.

### 27.5bis Events copied from another calendar

The data migration module's ICS import (§49.8) writes events through `Api\CalendarImportWriterInterface` with exactly this rule: the importing site administrator's role and sections, resolved again at every write, against the calendar they chose — the sections in that account's own effective year, never the year of whoever is driving the import (issue #1165). An imported event is an ordinary event afterwards — editable, deletable, in the feeds — but its creation announces nothing: no « Nouvelle activité », no automatic retrospective, and no reminder when it is already past.

### 27.5ter An event's place on the map (issue #1894)

The location stays free text. An event may also carry a point, optional: the map button next to « Localisation » opens the shared point picker on the text as typed, saved or not. A point found from the text follows the text — the text changes and the point is dropped, then searched again in the background; a point placed or dragged by hand stays until « Réinitialiser ». Moving the pin never rewrites the text, and moving only the point notifies nobody. The background search (one event per run, events not yet over) and the dialog's lookup share one switch, « Retrouver le point depuis la localisation ».

In every feed, `LOCATION` stays the text; an event with a point adds `GEO` and `X-APPLE-STRUCTURED-LOCATION`. `DESCRIPTION` is unchanged, and the ICS import does not read either property. Which application uses which property is documented in `docs/calendrier-ics-point.md`, with the checks still to be made on real devices: the site promises the point to no application.

A carpool linked to events uses their point, and may write its own destination back to them — under the calendar's write rule above, never the carpool's (§45.3).

### 27.5b The calendar's name in front of the titles, in the feeds

In every feed — personal, « Unité complète », one calendar's — an event's title starts with the name of the calendar it belongs to: `[Dauphins] Réunion`, `[Animateurs] Réunion`. A family with children in two sections sees whose meeting each one is. The name is the section's as configured, or the supplementary calendar's; it never depends on the reader or on the feed. A section without a name is called by its age branch, never by its Desk code. Events other modules publish in these feeds follow the same rule; one published in several of the reader's calendars still appears once, under one of the calendars that reader sees.

The prefix is not part of the title: the site's pages and the event dialog do not show it, and nothing is stored. A title that already starts with exactly that prefix gets no second one. Renaming a section changes the titles in the agendas already subscribed, at their next refresh, without duplicates and without subscribing again. The tenant's own feed of the Locations module is unchanged.

Titles imported from the former site with their section's name already in front lose it, once, automatically: only events the ICS import created, and only a name that is certainly their calendar's (§49.8).

### 27.6 Out of scope

Per-event permissions, per-person exceptions, a write role finer than *animateurs* / *chefs d'unité*, and any change to the ICS feeds (which are read-only by nature).


## 28. Finances — le trésorier de section (module finance)

### 28.1 The problem

An account could already be tied to a section, and the module already knew each account's own visibility level. Neither fact was ever consulted together: every intendant saw — and could import into, upload receipts to and recategorise — every section's account, whatever their own section. The « Trésorier » badge existed and meant nothing at all.

### 28.2 Who may reach an account

Two conditions, both required:

- **The account's own visibility level** — intendant, chef, chef d'unité — unchanged.
- **The section.** An account attached to a section is for that section's **treasurer**: whoever carries the « Trésorier » badge and animates that section, for the current scout year. Both at once — the badge alone grants nothing, and animating the section alone grants nothing either.

An account attached to no section is the unit's own money and depends on the first condition alone. Chefs d'unité reach every account unconditionally.

### 28.3 The rule starts switched off

It applies only once the unit has assigned the « Trésorier » badge to somebody **for the current year**. Until then — which is the state of every installation the day it updates, and of every unit that has not yet redone its badges after the year transition — nothing changes and every intendant keeps seeing every account. Deactivating the badge in Espace chefs d'U > Badges returns to exactly that behaviour, without erasing any past assignment.

This is deliberate and not a detail: without it, updating would lock a whole unit out of its own finances.

### 28.4 Everywhere, not just the account picker

The narrowing is a rule about access, not a filtered dropdown. It holds on the dashboard, the movements list and its search, the receipts, the statement import and the reconciliation page — and it holds for a request aimed straight at an endpoint with somebody else's account number in it, not only for what the screen offers.

### 28.5 The receipts follow too

A receipt is a file, and a file's own access level only knows about roles — it cannot say "the Louveteaux section". Left alone it would have made the whole rule cosmetic: the account disappears from the screen while its receipts stay downloadable by their direct link. Each receipt is therefore attached to its account, and asking for one asks the same question the screen asks.

This covers the receipts already stored before the change, not only the new ones, and it applies from the next page load on any installation — nobody has to open a particular screen for it to take effect. A receipt attached to no account at all is the sorting pile « Compte inconnu », where a receipt arriving by e-mail lands when nothing places it — including one recognised from its own content on the unit's general address, whose message stays unattached. It is open to the unit's treasurers and the chef d'unité, and to nobody else; once moved onto an account, it follows that account's rule.

A receipt that arrived by e-mail says on its card where it came from and why it was filed there — the account's IBAN quoted, its sender, the treasury's own box, or its content on the general address — with no link to the message itself, whose reading stays the courrier's rule. Reading the mail again never files it again: a deleted receipt comes back only in a new message, and a receipt moved onto another account stays there. The receipts filed before this existed are caught up once — their AI reading, a few an hour; the mail already associated with an account whose receipt was never filed, walked once — and neither catch-up brings back a receipt somebody deleted or overrides a reading somebody typed in.

A receipt that arrived by e-mail is matched to its bank movement — and, from the sorting pile, moved onto that movement's account — without anybody confirming only when its real sender is verified by the receiving server and is a member of the staff (an animator, a steward, the Staff d'U, a treasurer) in the scout year the message was received, not the year its date claims (#1526). A forwarded message's original sender never counts. For every other receipt from the mail the match is only proposed, in « Courrier à trier » above the receipts: a treasurer confirms it — the receipt then ends exactly where an automatic match would have left it — or refuses it, and that movement is never proposed for that receipt again. Until then nothing the document says appears as the movement's counterparty or description. Matches made before this rule existed were left as they were.

### 28.6 Out of scope

A treasurer who is not an animator of the section, a per-account list of named people, an accountant role spanning the whole unit but excluded from one section, and reassigning an existing receipt from one account to another.


## 29. Écrire aux répondants d'un formulaire (modules news + mass_mail)

### 29.1 Le besoin

Écrire aux gens qui ont répondu au formulaire d'un article demandait quatre manipulations : exporter les réponses en Excel, ouvrir le publipostage, réimporter le fichier qu'on venait de télécharger, puis composer. Tout ce qu'il fallait existait déjà — sauf le chemin entre les deux.

### 29.2 Ce que fait le bouton

Depuis la page des réponses, « Écrire aux répondants » prépare un **brouillon** de publipostage adressé à tous ceux qui ont répondu, et ouvre la page de ce brouillon (§24.5). Rien n'est envoyé : le message reste à écrire, et il part comme n'importe quel autre publipostage.

**Toutes les colonnes de l'export sont des variables de personnalisation**, dans le même ordre et avec les mêmes intitulés : les deux surfaces lisent une seule et même définition, elles ne peuvent pas décrire le même formulaire différemment. Chaque champ du formulaire, mais aussi **Montant attendu**, **Montant reçu**, **Communication structurée**, **Statut paiement**, et pour un formulaire à billet la référence, l'état du billet, l'heure d'entrée et le QR.

*La phrase qui excluait les colonnes de paiement — « ce sont des chiffres de comptabilité, pas quelque chose à insérer dans un mail au répondant » — est révoquée.* Elle vaut pour un chef qui écrit « rendez-vous samedi à 18h ». Elle ne vaut pas pour un rappel de paiement, où le montant restant dû **est** le message.

Ce qui arrive dans le message est écrit pour être lu par une famille : « Oui »/« Non » pour une case à cocher, « Payé »/« Partiel »/« Non payé » pour un statut, « 30,00 € » pour un montant. Jamais un code interne, jamais un mot anglais. Le filtre d'audience (§29.7) ne restreint rien : il décide **qui** reçoit, jamais **ce qui est disponible**.

### 29.3 L'adresse utilisée

Celle avec laquelle la personne a répondu, et elle seule — même quand on la reconnaît comme membre. Écrire à toutes ses adresses connues alors qu'elle en a choisi une précise serait une surprise désagréable. Conséquence à connaître : sa désinscription est enregistrée pour cette adresse, et non sur sa fiche de membre.

Deux réponses venues de la même adresse font un seul destinataire.

### 29.4 Qui peut s'en servir

La page des réponses s'ouvre aux intendants, le publipostage commence aux animateurs. Le bouton n'apparaît donc qu'à partir d'animateur, et la demande est refusée côté serveur pour un intendant même s'il la fabrique à la main. Les règles habituelles du publipostage s'appliquent ensuite : on envoie depuis sa propre section, sauf pour un chef d'unité.

### 29.5 Module de publipostage désactivé

Le bouton n'existe pas et la page des réponses fonctionne exactement comme avant. Rien ne casse, rien n'affiche d'erreur.

### 29.6 Hors périmètre

Un modèle de message prérempli, un envoi direct sans passer par l'écran de composition, et toute nouvelle règle de conservation — ces audiences sont purgées par le mécanisme existant du publipostage. Choisir un sous-ensemble de répondants faisait partie de cette liste ; ce n'est plus le cas (§29.7).


### 29.7 Choisir l'audience au clic

« Écrire aux répondants » ouvre un **court dialogue** : *tous les répondants*, ou *seulement ceux qui n'ont pas fini de payer*. Ce sont deux usages distincts et tous deux fréquents — l'information pratique avant l'évènement, le rappel de paiement — et rien sur l'écran ne dit lequel est visé.

« Pas fini de payer » veut dire **pas entièrement payé** : un paiement partiel est quelqu'un qui doit encore, et le ranger avec les payés le ferait disparaître de la liste à laquelle il appartient.

Le choix s'applique à ce que le filtre de l'écran affiche déjà : le filtre dit ce qu'on regarde, le dialogue dit qui, parmi eux, est visé.

**Le dialogue annonce le décalage bancaire.** Un virement fait la veille n'apparaît qu'après l'import du relevé suivant, et « ceux qui n'ont pas fini de payer » contiendra donc des gens parfaitement en règle. Sans cet avertissement, quelqu'un enverra des rappels injustifiés — c'est la même phrase que porte déjà le filtre « entrés sans paiement », redite au moment où la décision se prend.

**Quand le formulaire n'attend aucun paiement, le dialogue ne s'affiche pas** : il n'aurait qu'une option, et un clic qui ne décide de rien n'est pas un choix. Le brouillon se prépare directement, comme avant.

Le choix ne restreint pas les variables (§29.2) : il décide **qui** reçoit, jamais **ce qui est disponible**.

## 30. Finances — la page « Outils » (module finance)

### 30.1 Deux outils, une page

Ils ne partagent que leur emplacement. Tous deux répondent à une question qu'un trésorier se pose son téléphone à la main.

### 30.2 Code QR de paiement

Bénéficiaire, IBAN, montant, communication libre → un code QR que n'importe quelle application bancaire européenne scanne pour préremplir un virement. À coller dans un courrier, une affiche ou un e-mail.

**Il ne crée aucune créance.** Fabriquer un QR pour le montrer à quelqu'un n'est pas décider qu'un paiement est dû : enregistrer une attente au passage remplirait la page des paiements attendus d'argent que personne n'a promis, définitivement et sans rien pour y remonter.

L'IBAN est réellement vérifié (longueur et clé de contrôle), pas seulement sa forme — un seul chiffre changé est refusé. Le montant accepte la virgule.

### 30.3 Vérifier une communication

Une communication structurée relevée sur un extrait : est-elle correcte, et à quoi correspond-elle ?

Trois réponses possibles : **invalide** (ce n'est pas une communication structurée belge correcte), **valide mais inconnue ici**, ou **valide et reconnue** — avec alors ce qu'elle concerne, le compte et le montant attendu.

Ce que la page montre suit exactement les règles d'accès aux comptes (§28) : un paiement attendu sur un compte que vous ne pouvez pas ouvrir est traité comme inconnu, sans même vous dire qu'il existe.

Le journal du site retient qu'une vérification a eu lieu et son résultat, **jamais la communication saisie ni le libellé trouvé**.

### 30.4 Hors périmètre

Enregistrer un paiement, créer une créance depuis le générateur, un historique des QR produits, et la recherche par montant ou par nom — la communication est la seule clé.


## 31. Cotisations — vérifier ce que la fédération facture (module fees)

### 31.1 Ce que le module fait, et ce qu'il ne fait pas

Il vérifie. Il confronte ce que l'unité a encodé dans Desk et ce que la
fédération facture, et prépare les corrections à faire.

**Il n'écrit jamais dans Desk** et ne propose aucune action qui prétende le
faire : Desk est la source de vérité, le module la relit. **Il ne demande
pas d'argent aux familles** non plus — appel de fonds, part unité par
section, supplément précamp et page famille sont hors périmètre.

Toutes ses pages sont dans l'espace des chefs d'unité, réservées au chef
d'unité. Aucune route à un rôle inférieur, exports et points d'entrée
internes compris.

### 31.2 La photographie du roster

Une facture reflète l'état de Desk à sa date d'émission. Le site, lui,
réécrit la liste des membres à chaque import : il ne garde aucun état
intermédiaire. Comparer une facture de février à la situation de mars
fabriquerait de faux écarts, et ce sont ces faux écarts qui feraient
abandonner l'outil.

À chaque import Desk, le cœur du site fige donc la composition du roster, même si Cotisations est désactivé.

La photographie garde l’identifiant interne et les codes (tarif, section,
fonction, formation), le départ annoncé et les faits génériques d’appartenance :
première date connue de toutes les fonctions, complétude des dates et présence
précédente. Aucun nom ni date de naissance n’est copié. Les faits nouveaux sont
NULL pour les anciennes photographies, jamais reconstruits depuis l’état actuel.

Le drapeau « départ annoncé » est enregistré tel quel, jamais utilisé
comme filtre : Desk contient encore la personne, et la fédération la
facture encore.

Deux imports laissent deux photographies. Une photographie ancienne n'est
jamais réécrite : c'est elle qui rend une facture ancienne vérifiable.

### 31.3 La mémoire commence au premier import du site

Les factures antérieures à la première photographie ne sont pas vérifiables
ligne par ligne. La photographie existe dès le premier import Desk du site,
sans activation préalable de Cotisations.

### 31.4 La page d'accueil

Date de la dernière photographie et nombre de personnes qu'elle contient,
nombre de photographies enregistrées pour l'année scoute en cours, date du
dernier import Desk — rien de ce qui est affiché n'est plus frais que cet
import — et la liste de ce que le module proposera.

### 31.5 Justesse des tarifs

L'écran confronte la catégorie tarifaire encodée dans Desk à celle
qu'implique le nombre de personnes au même foyer. On corrige ensuite dans
Desk ; le site n'y écrit jamais.

**Un membre est dans un seul foyer : celui de son domicile.** La fédération
facture sur l'adresse principale, le type Desk « Domicile ». L'adresse
secondaire ne décide que si le domicile manque ou est inexploitable ; sans
adresse exploitable du tout, le membre est dans « Sans adresse ». L'estimation
d'une demande d'inscription et le rapprochement des finances suivent la même
règle. Une garde alternée ne compte donc plus un enfant deux fois : deux
enfants domiciliés chez des parents différents forment deux foyers, même s'ils
partagent leur adresse secondaire.

**Deux onglets d'action, et c'est la correction d'une erreur de
conception.** Un départ annoncé ne change pas l’effectif retenu aujourd’hui :
Desk contient encore la personne. Les écarts déjà présents restent indépendants
et peuvent nécessiter une correction.

- **« À corriger dans Desk »** — l'encodage ne correspond pas au compte
  retenu à partir des données *Desk*. Action immédiate, chiffrée si tous les
  contrôles et montants nécessaires sont déterminables.
- **« À prévoir »** — un mouvement connu changera certainement le tarif du foyer
  quand il sera acté ; cela n’efface pas les éventuels écarts présents. Chaque carte nomme son déclencheur (« Camille — départ
  annoncé le 06/01/2026 »). Montant étiqueté « à la bascule », jamais « en
  écart », sous un bandeau qui dit de ne pas y toucher maintenant.

Un foyer peut légitimement figurer dans les deux : l'écran affiche
l'arbitrage — corriger maintenant puis à la bascule fait deux modifications,
attendre n'en fait qu'une au prix d'une facture intermédiaire inexacte — et
ne tranche pas à la place du trésorier.

Trois onglets de contexte complètent l’écran : **« Non déterminables »**,
**« Ignorés »** et **« Sans adresse »**.

Un changement de compte qui ne change pas de catégorie (quatre personnes qui
passent à trois restent « famille ») n'apparaît nulle part : ce ne serait pas
une action.

### 31.6 Ce que chaque foyer affiche

La carte distingue membres physiques dans Desk et membres retenus pour le tarif,
avec une plage si certains pourraient être Invités. Le tarif du foyer n’est certain
que si toute la plage mène à la même catégorie. Trois membres certains suffisent
pour Familiale, sans masquer l’incertitude individuelle d’un quatrième.

Les Invités sont nouveaux dans l’année (aucune fiche précédente, même inactive)
et leur première de toutes les fonctions commence dans la période inclusive.
L’absence précédente exige un import de cette saison à la date observée ; sans
preuve, le résultat reste non déterminable. Les Invités prouvés ne comptent pas
pour Couple/Familial, même si Desk n’a pas de code Invités. Les IAmA comptent
et gardent le tarif choisi dans Desk : aucune éligibilité IAmA n’est devinée.

Le code encodé, le tarif applicable et le verdict sont écrits pour chaque membre.
Les départs comptent aujourd’hui ; la projection ne change que les membres ordinaires
restants. Les inscriptions acceptées n’ont pas encore toutes les données permettant
de savoir qui comptera : elles élargissent la plage projetée. Un contrôle incomplet
figure dans son onglet, l’export, l’étape Année scoute et les points d’attention.
Les montants exigent un barème confirmé pour la même saison ; un total incomplet
n’affiche pas la seule somme des valeurs connues. Aucune donnée historique n’est réécrite.

**« Ignorer ce foyer »** le met de côté avec un motif libre : c'est la
réponse aux colocations et aux familles différentes à la même adresse, sans
construire de fusion ni de séparation de foyers. Le foyer réapparaît si sa
composition change. Un export tableur reprend les mêmes lignes ; sa colonne
« Écart (€) » porte l'écart de chaque membre, dans le seul onglet « À corriger
dans Desk », pour que sa somme égale le total affiché. Un écart inconnu reste
vide, jamais 0.

### 31.7 Le barème, et ce qu'il ne fait pas

Cinq montants fédéraux par personne : **Normale, Couple, Familiale, IAmA liés
à l’unité et Invités**. Un champ vide signifie inconnu ; zéro reste un montant
explicite. Les correspondances Desk utilisent les tarifs réellement importés,
devinés ou choisis. Aucun code Invités n’est inventé : sans code correspondant,
le formulaire explique que la période d’inscription détermine cette cotisation.

La **période Invités** se règle sur la même page, avec début et fin inclus au
format jour/mois, par défaut **01/06–31/08**, et un montant de référence de
**18,25 €**. Les dates appartiennent à l’année civile de fin de l’année scoute
(2027 pour 2026-2027). La règle affichée évolue avec les dates et le montant.
La règle concerne les personnes absentes de l’année précédente et dont la
première fonction de l’année commence dans cette période ; ni une réinscription
ni un changement de section ne constitue une nouvelle inscription.

La référence livrée pré-remplit seulement les lignes jamais enregistrées,
pour sa propre année, en nommant sa source et sa date de vérification. Un ancien
barème à trois lignes peut recevoir les deux nouvelles sans écraser les autres,
y compris une valeur vide ou zéro enregistrée volontairement.

**Chercher les montants et la période**, disponible si l’IA est configurée,
conserve le formulaire et présente une proposition distincte, totale ou
partielle, pour l’année affichée uniquement. Les champs non trouvés sont nommés.
**Reprendre les montants** conserve les dates ; **Reprendre les montants et la
période** reprend aussi les bornes trouvées. L’application utilise les champs
actuellement soumis, refuse une proposition remplacée ou une autre année, et
n’enregistre rien. Seul **Enregistrer le barème** valide puis stocke ensemble
les cinq lignes, la période et l’année de référence. Une erreur ne laisse
aucune écriture partielle ; les champs saisis restent affichés.

Ces valeurs servent aux comparaisons, pas à créer une créance. **L’écart va
dans les deux sens** et son signe reste visible : sous-déclarer revient dans
la facture de régularisation, sur-déclarer non.

### 31.8 Ce que l'écran ne prétend pas savoir

Un foyer sans adresse exploitable n'est ni conforme ni en écart : il a son
onglet, et le résumé ne le compte pas comme vérifié. La date de l'import Desk
sur lequel l'écran se fonde est affichée : rien de ce qui est montré n'est
plus frais que cet import.

### 31.9 Lire une facture de la fédération

Le document est un PDF avec une vraie couche texte. Une ligne de tarif y
porte une référence, une description, une section, un prix unitaire, une
quantité et un montant, suivie de la liste nominative des personnes qu'elle
concerne. Un pied de document donne le total à payer, un IBAN et une
communication structurée.

**Le site refuse plutôt que de deviner.** L'arithmétique est le contrôle :
prix unitaire × quantité = montant sur chaque ligne, nombre de noms listés =
quantité sur chaque ligne qui en a une, somme des montants = total à payer.
Un seul échec et la facture n'est pas lue — le message désigne la ligne
fautive et donne les deux chiffres.

**Une référence tarifaire inconnue ne bloque jamais.** Les deux mises en
page exigent une référence de forme `XXX_…` : un récapitulatif de TVA ne
peut pas devenir une cotisation. Une cotisation récapitulative reste une
cotisation même sans noms ; un prix négatif indique une réduction. La
référence de déduction globale `COT_ACOMPTE`, sans section, reste un
ajustement, que son prix ou sa quantité soit négatif. Les quantités sont
stockées dans une colonne signée.

**Sans noms, pas de contrôle nominatif.** Une ligne récapitulative n'établit
pas que sa section est entièrement nommée, et son prix ne chiffre pas les
écarts nominatifs. Le contrôle de quantité reste possible si le tarif et la
section sont connus dans la photographie de Desk ; sinon il est non
déterminable. Le rapport explique cette limite. Les natures déjà
importées ne sont pas recalculées.

Une quantité négative de régularisation ne se compare pas à un effectif
de personnes, quelle que soit sa référence. La ligne et son montant restent
conservés, mais le rapport et le tableur ne lui attribuent aucun écart d'effectif.
Le prix reste contrôlable séparément si le barème est confirmé pour la saison
du document, même sans photographie ou section.

**Une répétition au saut de page est une seule ligne** si un marqueur de
page et la continuation ou la répétition de la liste nominative le
confirment, en plus de la même combinaison (référence, section, prix,
quantité, montant). L'en-tête du tableau répété sert aussi d'indice. Les
séparateurs de pages de l'extracteur ne sont utilisés que si le nombre de
blocs correspond exactement au total de pages imprimé. L'en-tête peut être
repris sans noms supplémentaires, si la liste est déjà complète sur la
page précédente. Deux cotisations indépendantes identiques restent deux
lignes. Une répétition ambiguë sans aucun nom refuse le document. L'écran
demande alors une liste nominative, sans parler de format inconnu ni de
total incohérent. Chaque référence et section ambiguës sont conservées
dans le diagnostic, même si plusieurs ont le même message.

**Ce que le site n'a pas compris est compté.** Un en-tête, un pied de page,
un sous-total : tout ce qui ne correspond à aucune des deux formes est
ignoré, et le nombre de lignes ignorées est rapporté. Un bond de ce compteur
d'une facture à l'autre signale que le gabarit a changé.

**Deux mises en page sont lues** : celle où chaque cellule est un mot, et
celle de l'export de la fédération, où les cellules d'une ligne sont collées
(section, description et référence d'un seul tenant, puis la quantité, le
montant et le prix unitaire), avec des quantités écrites `9,00` ou `-1,00`
pour un acompte déduit. Une quantité doit être un nombre entier de
personnes : `2,50` refuse le document plutôt que d'être tronqué.

**Une lecture partielle n'est jamais acceptée.** Une ligne qui ressemble à
une ligne de tarif sans pouvoir être lue refuse tout le document, même si le
reste tombe juste. L'écran distingue alors « Format non interprétable »
(le site ne sait pas lire cette mise en page) de « Total incohérent »
(la facture est lue et son calcul ne ferme pas). Le refus est noté au
journal avec l'étape, des codes et des compteurs — jamais un nom, une date,
une ligne du document ni le PDF, qui n'est pas conservé.

Les personnes se rapprochent sur **nom + prénom + date de naissance** : les
jumeaux existent et figurent sur la même facture. Les sections se rapprochent
sur le code Desk, jamais sur le nom affiché — un renommage depuis Correspondances Desk
ne doit rien casser. « Staff d'unité » est un libellé, pas un code, et
correspond au Staff d'U du site.

### 31.10 La séquence de la saison

La fédération n'envoie pas une facture, elle en envoie plusieurs : un acompte
en novembre, les factures finales de janvier et de février, une
régularisation du dernier trimestre. L'écran **Factures** les présente dans
l'ordre où elles sont arrivées, chacune avec son total, son statut de
vérification, et le cumul de ce que l'unité a payé.

**Le cumul additionne le total de chaque document, jamais ses montants
bruts.** L'acompte est déduit à l'intérieur de la facture finale par une
ligne négative : additionner l'acompte au brut de la finale compterait cet
argent deux fois. Le total imprimé, lui, est déjà net.

### 31.11 Importer une facture : trois issues, deux échecs

Il n'y a pas d'écran de correspondance. C'est délibéré.

**Dépôt.** Avant même que le fichier soit choisi, l'écran rappelle la date du
dernier import Desk et celle de la dernière photographie du roster. Ce rappel
est ce qui évite les deux autres états.

**Total incohérent.** La lecture ne retombe pas sur le total du document.
L'écran nomme la ligne où elle décroche et donne les deux chiffres. Rien
n'est enregistré : une facture à moitié lue produirait une vérification à
moitié fausse, ce qui est pire que pas de vérification. C'est le document qui
est en cause, et la réponse appartient à la fédération.

**Roster périmé.** Le document se lit parfaitement et tombe juste, mais il
facture une section que le site ne connaît pas. Ce n'est pas une
correspondance oubliée : c'est que Desk a changé et que le site n'a pas été
réimporté. L'écran le dit dans ces termes et offre un seul bouton — importer
Desk. **Aucun écran ne propose d'associer un code de section à la main** :
cela permettrait de masquer un roster périmé, et toutes les vérifications
suivantes seraient silencieusement fausses.

**Importer deux fois le même document ne fait rien.** Le numéro du document
est son identité. Un trésorier qui ne sait plus s'il a déjà importé janvier
doit pouvoir simplement essayer.

### 31.12 Ce qui est conservé, et ce qui ne l'est pas

Le site enregistre l'en-tête de la facture, ses lignes tarifaires, et — pour
chaque personne qu'une ligne nomme — **uniquement l'identifiant du membre
reconnu**. Ni nom, ni prénom, ni date de naissance ne sont recopiés. Une
personne que le site n'a pas su reconnaître devient une ligne anonyme : le
compte reste juste, et le rapport peut dire « 3 personnes facturées que le
site n'a pas reconnues » sans que cette table ait jamais porté un nom.

Deux membres que le site ne peut pas distinguer — mêmes nom, prénom et date
de naissance — ne sont rapprochés ni l'un ni l'autre. Un mauvais
rapprochement est pire que pas de rapprochement.

**Le PDF conservé.** Si le module Finances est actif, une case permet de
rattacher le PDF à un compte de l'unité : il y devient un justificatif de
dépense ordinaire, chiffré au repos, visible des mêmes personnes que ce
compte. C'est le seul endroit où les noms figurant sur la facture sont
conservés, et c'est précisément à cela qu'il sert. Le rapprochement avec le
mouvement bancaire reste manuel : un rapprochement automatique erroné dans
une comptabilité est pire qu'un rapprochement manuel.

Si Finances est désactivé, la case n'apparaît pas, aucun PDF n'est conservé,
et la vérification fonctionne à l'identique. Finances n'est jamais une
dépendance dure de ce module.

### 31.13 Le rapport de vérification d'une facture

La liste des factures, le rapport et son export partagent un même résultat
incluant contrôles et limites. Chaque rapport lit les lignes et la
photographie une fois ; aucun cache global ne masque un changement de réglage.

**Quantités et prix sont indépendants.** Les quantités utilisent les tarifs
Desk figés (Normale, Couple, Familiale, IAmA) et la règle Invités partagée,
prioritaire quand l'éligibilité est certaine. Les ménages actuels ne sont
pas recalculés. Une incertitude sur une date, une présence antérieure,
un tarif, une section ou une formation reste explicite et ne perturbe que
les cohortes auxquelles la personne pourrait appartenir. Les anciennes
photographies incomplètes ne sont jamais reconstruites avec les données actuelles.

Chaque prix de cotisation est comparé au barème confirmé pour **la même
année scoute que celle de la facture**. Zéro reste un prix connu ; une
valeur absente ou confirmée pour une autre année reste inconnue. Réductions
et ajustements sont hors de ce barème. Un prix erroné reste signalé même
si la quantité n'est pas déterminable : photographie absente, section
absente, quantité négative ou tarif réparti sur plusieurs lignes.
Les données et les montants historiques ne sont jamais réécrits.

Seules les lignes dont tous les contrôles applicables concordent sont
repliées et comptées. Le statut global est « Conforme » uniquement si
l'ensemble est vérifiable sans écart ni limite nominative ; sinon il
indique « Vérifiée avec écarts », « Vérification partielle » ou « Non
vérifiable ». Zéro écart ne signifie pas que la facture a été vérifiée.
Les écarts connus restent visibles avec les limites.

Les compteurs affichent séparément les lignes en écart et les constats
nominatifs, dans la liste, le rapport et le tableur. Ils ne sont pas additionnés :
une même situation peut apparaître dans les deux onglets.

**Les cinq constats nominatifs** restent : facturé mais parti, membre
absent de la facture, section différente, catégorie différente et
réduction breveté non appliquée. Une personne partante est une information
sur Desk, pas une erreur de facture. Une absence nécessite une liste
nominative non ambiguë couvrant effectivement la section **et le tarif**.
Une facture Invités seule ne signale donc pas les membres ordinaires.
Récapitulatifs, personnes non reconnues, crédits et cohortes réparties
limitent ces conclusions. Une ligne positive dont les identités sont
incomplètes peut cacher une personne sous un mauvais tarif ou une mauvaise
section : aucune absence nominative de même nature n'est alors déduite.
Les contrôles de quantité et de prix restent indépendants. Un crédit n'est pas une nouvelle accusation
sur la catégorie, la section ou le départ d'une personne.

Le brevet dépend du module Leadership s'il est actif, en respectant
l'indication « reconnu ». Sinon le repli reconnaît brevet, BACV et
Woodbadge ; un libellé absent signifie sans qualification, un libellé
inconnu ne prouve rien. Une réduction manquante n'est signalée que dans
une section connue avec une réduction nominative comparable.

Une section différente n'a jamais d'incidence financière. Les autres
incidences utilisent un prix non ambigu des lignes nominatives de la
facture, jamais un prix arbitraire parmi des valeurs contradictoires,
ni un barème actuel pour chiffrer un document historique. Les incidences
ne sont pas additionnées : plusieurs constats peuvent décrire le même écart.

L'écart de dates entre photographie et émission et les personnes non
reconnues sont affichés. Aucun nom de facture n'est conservé.
L'export contient trois feuilles : lignes reconstituées (colonnes
historiques conservées, prix attendu, écart de prix et limites ajoutés),
écarts nominatifs et limites de vérification. Toutes les cellules restent
explicitement du texte, y compris les valeurs commençant par un signe de formule.


## 32. Actualités — articles, formulaires et réponses (module news)

The unit's own publishing channel: articles on a public page, a column of the latest ones on the homepage, and — on any article that wants one — a registration form with capacities, a price and a payment reference. It is the module a fête d'unité, a camp registration or a call for volunteers goes through.

### 32.1 An article

Title, a **mandatory one-sentence summary**, a **mandatory image**, and a rich-text body. The summary is not decoration: it is the single line the list shows, the body of the printed poster, and the description a social network picks up when the link is shared — which is why the list never shows a stripped-down beginning of the article instead.

**Visibility is one of five**, and it decides where the article exists at all: `Public`, **`Membres connectés`**, `Animateurs`, `Chefs d'unité`, or **`Lien direct`** — the last one present in no list whatsoever, reachable only by its own address or by the QR code on its poster. An article belongs to its author: only they and the Staff d'U may edit it.

The first four are rungs of the role ladder; **`Lien direct` is not one** — it means *unlisted*, and holding the address is the whole permission. `Membres connectés` is the level the rest of the site is built on: the animés, their parents and the staff, once signed in. It exists so the unit can publish something for its families without publishing it to the world.

**A restricted article has to be reachable by the people it is for**, so the two lists that carry articles are aware of who is asking: the public `/news` list and the homepage column show `Public` articles to an anonymous visitor and `Public` + `Membres connectés` to a signed-in one. That is a narrowing of *content*, never the boundary: `/news/{id}` re-checks the article itself and answers 403, and the cover image's own `role_min` follows the article's visibility so the picture cannot say what the page refuses to.

**A `Membres connectés` article is never indexed, and never carries a link preview.** Both are forced on the server, not hidden in the editor. The reason is that the protection people expect from « réservé aux membres » is not the body alone: an article carries a title, a summary and a cover image, and a link pasted into a public WhatsApp group would render all three for anyone. A crawler never signs in, so an indexed page hands over exactly what the visibility was meant to keep in. `Lien direct` already worked this way for indexing, for a neighbouring reason.

**The poster is part of the feature.** Each article generates a ready-to-print A4 PDF carrying its image, its title, its summary and a QR code pointing at the article through a short URL. **Generating it is gated on the article's own visibility**, exactly like reading the article: the PDF carries the title, the summary and the link, so a chief who may not open an article reserved to the chefs d'unité may not pull those three out of its poster either.

**Search-engine indexing is opt-in per article**, with keywords and an optional stop date past which the page asks not to be indexed any more — evaluated **at each rendering**, so an expired announcement drops out on its own with no scheduled task to run. Every visibility but `Public` forces indexing off (issue #845 extended this from `Lien direct` and `Membres connectés`), **on the server** and again at rendering time, not by hiding a checkbox: a search engine would advertise to everyone a page that refuses all but the readers it was written for — and an article deliberately kept out of every list has no business being in one at all. When the AI connector module is active (§39), a button proposes keywords and a summary; without it, the buttons simply do not appear.

**An article is born a draft, and is online only once published** (issue #845). Three states, read from a status and a publication date and never stored as such: **Brouillon**, **Programmée** (published, with a date still to come) and **Publiée**. Before it is online an article is in no list, on no homepage and in no total; its page answers « Cette actualité n'est pas encore en ligne » with a 404 and `noindex` to anybody but those who manage the news — `Lien direct` included, and with nothing of the article on it, since that is where the QR code of a poster printed in advance leads; its form takes no response from anybody; it is not shared and carries no link preview; its cover image is refused at each request, so it opens at the very minute the article goes online with no task to flip it. Only a `Public` article may be indexed, and only once online. **The publication date is set once**, at the first publication — the click, or the time programmed — and never moved after: a return to draft and a republication keep it, which is also why an article that has been online is published again, never scheduled. **« Programmer… »** picks a date and a time to the minute; the lists read the date themselves, and a one-shot task tells the author « Votre actualité est en ligne » (`news.article_published`) — a manual publication is never announced. « Repasser en brouillon » keeps every response, payment and ticket and only closes the form. **Only a draft is deleted**, enforced on the server.

**An article imported from the unit's previous site is history, read-only for everybody** (chantier « Migration de données », lot D, §49.7). It carries the « Importé » badge in every list and on its page, under the banner « Élément historique en lecture seule » with the day it was imported; its page names no author — the account that ran the import did not write it. It is online since its original publication date, and that date is the one shown and sorted on. **No one may edit, publish, schedule, return to draft or delete it, nor change its form**: the editor is not offered, `/news/{id}/gerer` leads back to the article, and the server refuses every one of those actions whatever the route or the role (the lock is a column of the article itself, so it holds with the migration module disabled). It may have **no summary and no image** — never invented: the lists then show a neutral « Pas d'image » tile and no summary line; the requirement stays whole for every article written here. Its form shows the old site's questions as « Formulaire fermé », with the mention that the responses were not brought over, and **takes no response** — nor any correction of one — from anybody, the Staff d'U included. No daily digest, ticket, receivable or notification can ever come from it.

### 32.2 The form

One form per article, at most. Its fields are built one by one — short and long text, number, date, telephone, email, dropdown, radio, checkbox, switch, a tick-box of conditions, and a plain text block for explanations — each optional or required. A **number** field may additionally carry:

- a **maximum capacity**, which makes the form display how many places are left and close that option once it is full;
- a **unit price**, which is what makes the form a paying one.

The form's own settings are: who may answer (anybody, or identified visitors only), how many answers one person may give (unlimited, one per account, one per member), the opening and closing dates plus a manual force-close, who may read the responses (intendant, chief or chef d'unité), the receiving bank account when the finance module is active, and the address that receives the daily digest of new responses.

**A public form cannot limit answers per person**, and the site enforces it rather than trusting the setting: an anonymous submission is tied to no account and no member, so there is nothing to count against. For the same reason, a field whose options are "the members linked to this account" is unavailable there.

A form open to anybody is protected by the site's own human check (`Core\Security\HumanCheck`); an identified visitor never sees it.

### 32.3 Answering, and paying

The contact email address is always asked and pre-filled for an identified visitor; a form may also ask which of the account's own members is concerned. Remaining places are shown live and a full option disappears while the rest of the form stays usable. On a paying form the total is computed as the fields are filled in.

**A question whose options are "the members linked to this account" names them in full and records who they are, never what they are called.** Each member is offered as on the Contact page — « Totem (Prénom Nom) », or « Prénom Nom » without a totem — and the same label is used by the « Membre concerné » selector, the editor's preview, the edit form and every error re-display (issue #1381). The answer stores the member's **Desk id**, so two children sharing a first name or a totem are never confused, and a member renamed in Desk is still the same answer: every screen that reads it back — the confirmation page and e-mail, the responses page, the Excel export and the mail merge — shows their current name, and never a Desk code. Only the account's own members of the current scout year are accepted, checked on the server; a code an old record carried before a duplicate was merged still designates the member kept. A member the account no longer reaches is shown on its edit form as « Membre indisponible »: kept if left ticked, gone once unticked, never handed to somebody else. A code that designates nobody at all reads « Membre indisponible » too.

**Payment is by bank transfer, always, and never by card on the site.** When the finance module is active and an account is selected, submitting generates a **structured communication**, opens the matching receivable in the finance module, and the confirmation page and email both carry the amount, the account, that communication and a payment QR code. Reconciliation then happens through the imported bank statements: a response shows `Payé`, `Partiel` or `Non payé`, and until the statement is imported a payment that really was made still reads as not received — which is an import to do, not a family to chase. A `Partiel` is most often one transfer covering several children.

**A quantity is a whole number, checked by the server** (issue #1525). No number field takes a negative. A field carrying a price or a capacity takes a whole number written in digits — `0.5`, `1e2` or a leading space are refused, with a sentence naming the field — and at most its capacity, or 999 per response when it has none. A response whose total would be negative is refused. The same rules apply when a response is corrected.

**Correcting a response moves what is owed** (issue #1525 — this reverses the earlier rule that the first answer's amount stood). The receivable keeps its structured communication and the payments already matched, and its amount becomes the new total: raised, the response is « à payer » again for the difference; lowered below what was already received, the surplus appears to the treasurer as a trop-perçu to refund (Finances › Paiements à traiter); a free response that becomes paying gets its receivable and communication then; a response corrected to zero keeps its receivable at zero with its communication — so a transfer made before the correction, and imported after it, becomes a trop-perçu — and that receivable owes nothing, so it appears on no unpaid list. When the amount changes, the confirmation e-mail is sent again; after any correction the confirmation page shows the answers, what is still to pay and what was already received — or that the unit owes the difference back.

### 32.4 Correcting a response

A respondent may reopen their own response — answers and contact address — as long as **they were identified when they answered** and the form is **still open**. An answer sent without an account cannot be reopened by anybody claiming to be its author: there is no way to check. A **chef d'unité** may correct any response, including after the form has closed, to fix a manifest error — never to decide in somebody's place.

A capacity may have filled in the meantime: the save is then refused, naming the option that blocks it, and the previous response is kept intact.

Responses stored before the quantity rules existed and holding a negative or non-whole quantity are flagged once to the Staff d'U, as an attention point per article and a « Quantité à vérifier » badge on the responses page, until they are corrected or deleted; the door shows such a line as a warning instead of leaving it out.

### 32.5 The responses

One line per response, one column per question, opened at the role the form's own setting names. On a paying form two more columns appear — **Attendu** (the receivable opened at registration) and **Reçu** (what actually landed on the account) — and the state summarises the two.

**The Excel export is a mail-merge audience as it stands** (§24.4): it downloads the whole set, payment states included, with headers the mail-merge importer recognizes — no editing between the two screens. « Écrire aux répondants » does the same thing without the round trip through a file: it prepares a mail-merge draft addressed to everybody who answered, each form field available as a variable, and leaves the composer open — nothing is sent. It uses the address each person answered with, counts two answers from one address as one recipient, requires the `chief` role (the responses page itself opens at `intendant`), and is absent when the mass-mail module is disabled.

**The daily digest** mails **the address the form carries** how many new responses arrived since the last one, and sends nothing at all on a day with none. An empty address is how the digest is turned off, and it is the only way: there is no separate switch. A new form's address starts at its creator's, because that is where the digest used to go and the address they would otherwise type — but it is a default and nothing more. From then on it is the form's own setting: it can be a function's mailbox rather than a person's (« intendance@… », the mailbox of the camp), and changing the article's author, or having somebody else edit the article, never moves it. **A refused send costs only that form its digest** (issue #1446): the relay refuses a recipient it does not know or has suspended, and `MailService::send()` raises rather than queueing it for later. Each form is sent in its own `try`, so the forms after it are still mailed; the failing one is **not** marked as sent, so its responses go out in the next digest with those that come after; and the task is re-armed in a `finally`, so no pass ends the chain. The journal says so, module `news`, with no address and no article title: `digest_email_failed` (`warning`, `form_id` and `error_class`) for each form that failed and one `digest_pass_summary` (`info`, `forms`, `sent`, `failed`) when at least one digest was due.

### 32.6 Out of scope

No card payment. No automatic refund: a trop-perçu is refunded by the treasurer. No self-service correction of an anonymous answer. No article-level comment thread — a discussion belongs in a group (§20).


## 33. Galerie — albums photo et vidéo (module gallery)

Photo and video albums for the unit and its sections, readable by identified members only. There is no public gallery: these are pictures of children.

### 33.1 Two kinds of album

A **local** album holds files this site stores and serves. An **external** album is a link to somebody else's album; the site scrapes its title, description and image once, keeps its own EXIF-stripped copy of that image, and the card simply opens the other site. The remote image is never hotlinked — that would leak the reader's address to a third party and force the site's content-security policy open.

An album belongs to a **scout year** and either to one **section** or to the whole unit, and that is what decides who sees it: a member sees the unit's albums plus those of the sections they belong to, **for the current and the previous scout year**. A chief manages the albums of the sections they staff and the unit-wide ones; a chef d'unité manages every album — and the check is server-side on every operation, not a hidden button.

### 33.2 Uploading and preparing

Photos (JPEG, PNG, WebP) and, when the site allows videos at all, videos (MP4, MOV, WebM). Maximum size per photo and per video, maximum number of media per album, maximum video duration and whether the original video file is kept are all settings; video upload is switched off automatically when FFmpeg is absent from the server. A large file is uploaded in chunks.

**Renditions are built in the background**, never in the request: a thumbnail, a medium and a large version for a photo, a poster frame and a 720p/1080p pair for a video. Until it is ready a medium shows as being prepared, and it is excluded from downloads and from the album's archive rather than handed out half-made. Every derived photo is a JPEG and every derived video an MP4, whatever was uploaded.

The first medium uploaded becomes the album's cover; any other can be chosen instead, and media are reordered by drag-and-drop.

### 33.3 Saving what you are looking at

Opening a medium fills the screen. **One control** saves it, at the best quality the site keeps of it — not the preview on screen. **Each file is named after the photo's own name plus its media id**, so two photos called `IMG_1234` by two different phones become two files rather than one overwriting the other, and the whole-album ZIP names its entries exactly the same way — a family that saved three photos from the lightbox and then the album recognises the ones they already have.

An album too large for a single archive (512 MB) refuses the ZIP and says to save the media one by one, rather than failing halfway through a download.

### 33.4 Where the files live

Storage locations are configured site-wide (Configuration > Stockage): a local disk, an S3-compatible bucket or a Google Drive folder, and **several may coexist** — adding a new destination for future albums never breaks reading old ones. An album is pinned to the location it was created in; new albums go to the one chosen in Configuration > Galerie (« emplacement des nouveaux albums »), or to the site's default when none is chosen. Animateurs never choose. An album can be **migrated** to another location as a background task: it is unavailable while the copy runs, and a failed migration leaves it working exactly as before, since the source is only released at the very last step.

Each local location displays the free space on the disk that holds it, with the warning that this is the whole volume shared with the rest of the site — backups and updates included — and not a reserve for the gallery. An S3 location displays nothing: its capacity is the provider's business. A location's health is checked on demand and cached, never re-tested on every page view; when an S3 test fails and the AI connector is active, the error can be turned into a plain-language explanation.

### 33.5 Albums this module hosts for somebody else

Another module may own an album that gallery merely stores — a discussion group's photos (§20). Such an album is **excluded from every one of gallery's own listings, pickers and public interfaces**; it is reachable only through its owning module, which is also what decides who may see it. **One exception, and it is an administration one**: Configuration > Galerie, onglet « Albums » lists delegated albums beside the others, superadmin-only, because they occupy real space on a real location and an administrator reconciling « pourquoi ce volume est-il plein » would otherwise be looking at an account of the space that does not add up — and because migrating an album off a location has to be possible for those too. That list names the owning module and offers the migration; it opens no album, serves no medium, and is not a path to their contents. **Each delegated album is named by its owner, as its owner stands now** — « Groupe Staff d'U », « Grand camp — Ferme de la Hulotte — 12–19 juillet 2028 » — never by the identifier of a row: the name is recomputed on every page load, so renaming a group or correcting a stay's dates moves it with nothing recreated and no medium moved. An album whose owner has been deleted, or whose module is switched off, stays listed and says which of the two happened, keeping its technical identifier after the sentence for diagnosis: it may still be occupying space, and an album an administrator cannot see is an album whose storage bill nobody can explain. A rental asset's photo album (§22.1) is one of them, and the one whose photos are public: the rental module serves its reduced renditions itself, after deciding the asset is visible, and gallery's own routes and photo picker refuse it like any delegated album whose owner registered no access rule. The link-preview cache this module maintains is shared the same way: it caches a URL's metadata, never the image, so that one group's private preview can never be served to somebody with no membership in it.

### 33.6 Notification, and what is out of scope

**Creating an album** notifies every identified member (in-app and push on by default, email off), never its own creator — there is deliberately no per-section targeting, the same simplification the calendar module makes for its events. The notification carries the album's title and opens the gallery, so a member the album is not scoped to lands on a list without it rather than on a page they may not read. Adding media to an existing album notifies nobody. Neither does an album brought in by the data migration's « Galeries photo » import (§49.9): hundreds of historical albums arriving at once are not news.

No public album. No per-album storage choice for animateurs. No image editing beyond the automatic resizing and transcoding. No face recognition, no tagging of people, ever.


## 34. Trombinoscope (module trombinoscope)

Section by section, the faces of the people who run them: each animateur with their photo (or their initials), their name, their function and their badges. The card at the head of a section, framed and marked « Responsable », is that section's reference person.

**Only the encadrement appears** — animateurs and chefs d'unité active this year in each section. Never animés, never parents. The page is reserved to identified visitors: the faces of the unit's leaders are not exposed to anonymous ones.

**Each animateur's own phone number and e-mail address are shown under their photo**, governed by **one setting** for the whole module, on by default — the responsable's card and everybody else's follow the same switch, never two. That switch governs personal data and nothing else: a **section's** address belongs to the section rather than to whoever currently runs it, survives a change of responsable, and stays under the section's name whichever way the setting is set. That is what keeps the page useful with contacts hidden — you still know who runs what and where to write.

**A printable version, as a PDF.** « Télécharger le PDF » produces a document the Staff d'Unité can attach to an e-mail to the parents: **page one is the directory** — one responsable per section, with their photo, their totem, their name and how to reach them, and every section's address in the footer — then **one page per section** with all its animateurs in portraits, each with the badges they hold that scout year, in yellow chips after « Responsable » as on screen. Names are written as the page writes them, whatever the casing Desk delivered. It always covers the whole unit and the scout year in effect, whatever the page is filtered to on screen, and it carries nothing the same reader does not already see on screen: contacts hidden on screen are absent from the document.

Nobody prints all of it. A parent of Louveteaux prints page one and their own section's, which is why **each page carries its section's name at the top**, where the print dialog shows it, and repeats that section's address at the bottom — a detached sheet must be enough on its own. A **section with no designated responsable keeps its card** on the directory, with a dashed circle and « Responsable non désigné »: a visible hole prompts a correction, whereas omitting the section would suggest it does not exist. Section colours are printed as filled bands, which is the reason for a PDF rather than a print stylesheet: a browser drops background colours unless the reader ticks a box in a dialog they will not read, and a file can be sent whereas a page has to be visited by somebody with an account. An address is never shortened anywhere in the document; a totem or a long compound name may lose its tail.

**Nobody is added or removed by hand.** The wall is rebuilt from the Desk import: somebody missing or wrongly present is a function to correct at the federation, not a row to edit here. The photos are the ones on the members' own pages, which each animateur changes for themselves.

**Which function marks a section's responsable is configured once**, per function, on Configuration > Correspondances Desk — a flag on the function, not a designation per section per year.

**That flag feeds three other places**, through a core hook rather than any direct dependency: the responsable's name on the public Sections page, the same on a member's own page, and the default on-call target of the SOS module (§38). When the module is disabled, each of those simply shows or resolves nothing.

A section can be preselected (`?section={id}`) — which is what the "Trombinoscope de la section" button on a member's page uses. The page is available offline to identified visitors.


## 35. Statistiques (module member_stats)

A photograph of the unit's animés for the scout year in view: four counters (animés, boys, girls, other), then one block per branch — Baladins, Louveteaux, Éclaireurs, Pionniers — with **one bar per year within the branch**, its birth year facing it, and the gender breakdown of that year one tap away. All the bars share one scale, so a thin branch is visible at a glance, and **a hollow birth year is the point of the page**: it announces a section that will empty out in two or three years, in time to do something about it.

**Only animés are counted.** A member whose principal function is an encadrement one is not, whatever their age. A member is counted once, placed by the first non-staff function that has a branch (its own or its section's): a principal function without a branch no longer hides the section function that makes them an animé, so the page counts the same animés as « Animés de la section » (#834). A member with no known birth date, or whose age falls outside the four branches, is counted **nowhere** — so the total can be slightly below the federation's own headcount, which is stated rather than hidden.

**Age is computed at the start of the scout year**, never against today, so no member changes branch in the middle of a year, and it takes into account the individual year offset a chief may have set for a child kept back or moved up (§4.2).

The page follows the year the rest of the site is showing — including the staff year during the preparation of the rentrée — and its figures move after each Desk import.

**The four branches and their age ranges are a federation fact, defined once in the core** and shared with the Inscriptions module's capacity brackets (§17): the two screens can never disagree about what a Louveteau is.

The module is **read-only and stores nothing of its own** — no table, no snapshot, no cache — and shows no individual detail of any kind.


## 36. Bannière d'accueil (module banner)

The announcement boxes at the top of the homepage: registrations open, fête d'unité, a call for volunteers.

**One banner is drawn at random on every homepage load**, among those that are active and visible to that visitor — so two visitors, or two refreshes, may see different messages, which is exactly what lets several announcements run at once. When none matches, the homepage shows **nothing at all**, not an empty box. Nothing is cached: a banner deactivated now stops appearing on the next load.

Each banner carries a **minimum audience**: `Public` (everybody, anonymous visitors included), `Identifiés`, or `Animateurs`. That is what makes an internal announcement — "pensez à vos fiches médicales" — possible without exposing it to passers-by. There is deliberately no admin-level banner: a message nobody but the chefs d'unité could see has no audience on a homepage.

The text is rich text stored through the site's own editable-content mechanism, with the same sanitization as every other rich text on the site. **An empty banner shows nothing, even when active.**

A banner is activated or deactivated rather than rewritten — a seasonal announcement comes back the following year untouched — and deleting one is permanent. **The order of the list decides nothing on screen**: it exists so that the administrator can keep their own list tidy.

The page is in the Espace chefs d'U, at `admin`.


## 37. Rétrospectives (module retro)

After an activity, a board where everybody drops a few words and votes, **anonymously**: three columns — ce qui a bien marché, à améliorer, autres suggestions. Participants arrive by a link or a QR code; whether they must log in first is the board's **access mode** (§37.2).

### 37.1 Anonymity is the feature, not a setting

No table in this module carries anything that could link a word to a person — no member, no account, no session, no address, no cookie value. Deduplication of votes is a one-way fingerprint of (voter, board, comment) which can answer "has this person already voted on this one?" and nothing else; budget mode adds a second one, scoped to the board, which links a voter's own votes **within one board** and yields an unrelated value on any other. The short-lived rate-limiting rows are fingerprinted the same way and purged on a schedule.

The consequence is stated to participants rather than hidden: **a word cannot be edited or withdrawn by its author**, because nothing knows it is theirs. Re-read before adding.

### 37.2 A board's own choices

Made at creation, from site-wide defaults an administrator sets:

- **Access** (issue #833) — one setting, shown as a badge on the board's own card, which answers every access question at once:
  - **Animateurs** (the default, for a board created by hand and for one the calendar creates): only a logged-in intendant or above may open it;
  - **Membre identifié**: any logged-in account, parents included;
  - **Lien public**: whoever has the link, no account needed.

  It applies to every route of the board alike — the page, its QR code, the live refresh, writing, shortening, liking, voting and hiding. A visitor who is not logged in is sent to the login page and brought back to the board afterwards; a logged-in account below the floor gets a refusal saying the board is for the animators. The same setting decides **anti-duplicate**: one vote per account on a board that requires a login, one per device on a public one. Per device relies on a functional cookie; when cookies are refused the site falls back on the browsing session rather than blocking participation — and the help page says out loud that changing phone mid-way can hand somebody fresh points, because the exercise is only worth the sincerity of its answers. **The setting locks at the first vote**, in the form and on the server: changing who takes part mid-way would make the count meaningless.
- **Voting**: unlimited, or a budget of points per person; and whether the counters are visible throughout or only revealed at closing.
- **Length of a word**: 120 to 200 characters, 140 by default.
- **Closing**: automatic after two hours, a day, three days or a week, or by hand.
- Optionally, **a link to a calendar event**. The event then shows the board's link — while the board is open, never for a public board (its link is meant for those it was handed to), and only to a reader the access mode lets in, on the internal calendar and the public one alike.

The participation link and its QR code are created with the board. **Regenerating the link invalidates the old one immediately for everybody**, those who already scanned it included; the words and votes already collected are kept.

### 37.3 Living, and closing

The board fills in live — it polls for new words and votes at a configurable interval, so a projected board updates itself. Closing stops words and votes for good while leaving everything readable; when the AI connector is active a summary is written **once, at closing, and cached** so it survives the connector being disabled later, and the results can be emailed to a chosen address (the creating chief's own, by default). A closed board can be reopened, then archived.

Creating a board and closing one are **two separate role thresholds** (intendant and chief by default, both configurable): closing ends contributions definitively.

**A board can also create itself**: an event of the Calendrier module flagged for it opens its board at the event's own start time, and does nothing if a board is already linked or the module is disabled in the meantime (§27).

### 37.4 Moderation, and its limits

When the AI connector is active, a word can be checked before publication in one of three modes: **disabled**, **warning** (the default; the author is told and offered a rewording, but stays free to publish as written) or **enforced** (the rewording is required). Without a connector, the choice is greyed out and nothing is checked. A participant whose word is too long can also ask for a shorter version — a preview only, never saved, and bounded so "shorten this novel" is not a way to run up the bill.

**Hiding a word is a chef d'unité's decision and a last resort**: it is reversible, and it never reveals an author, because there is none to reveal. Together with the automatic moderation, that is the entirety of the safety net — which is why the warning mode is the sensible minimum on a board open to young participants.


## 38. Téléphone d'urgence (module sos_staff)

The unit's emergency number always rings somewhere. This module decides where, day by day, and programmes the operator's call forwarding itself.

### 38.1 The duty grid

A month grid crossing the days with the Staff d'U members. A cell rotates between three states — blank, **de garde**, **indisponible** — and saves immediately. Nothing is stored for the blank state: no row means available.

The left-hand columns show each day's **section activities**, so that duty is not handed to somebody already away on camp with their section. Which sections appear there is configurable; the Staff d'U section is never among them, being the one that takes the duty.

### 38.2 The default number

Days with nobody on duty forward to a **default number**, and that default is always **a Staff d'U member**, never a free-typed number — a handover must always be attributable to somebody reachable. Only members whose mobile is known are offered, and the number itself is resolved live at each read, so it follows the latest Desk import instead of going stale. Left unset, it resolves on its own to the Staff d'U section's responsable (through the Trombinoscope module, §34) or else to the first member of the roster. The save button stays inert until the value really changes: this field decides where emergencies ring.

### 38.3 Transitions

Saving the grid computes the day-to-day changes and schedules **one background transition per actual change**, at the changeover hour the administrator chose — and a change whose moment has already passed today is applied straight away rather than waiting for tomorrow. A transition is a sequence, not a single call: check the current state, set the forwarding, verify it afterwards, notify, journal. A technical failure is journaled **and** emailed to a superadmin, rather than left as a silent no-op on an emergency line. The person taking over and the one handing over are emailed too, when that setting is on.

The dashboard shows the **real** state of the forwarding, read live from the operator — not what the site believes it set — and the list of the transitions still to come. A forwarding that no longer matches the grid usually means the background tasks are not running: without a real cron at the host, they run late; §38.6 is the button that puts it right in the meantime.

Duty data older than a year — the assignments and the transitions scheduled for them — is purged whenever the grid is saved; there is no separate nightly task for it, and nothing to run by hand.

### 38.4 The operator

The telephony provider is pluggable; OVH is the one implemented. Its credentials are entered once, in three guided steps — the application key and secret, then an authorization to validate at the operator, then the choice of the line among the account's. They are **stored encrypted and never redisplayed**, and the authorization granted covers programming call forwarding and nothing else. A "test the connection" action checks the whole chain; an expired authorization at the operator is the usual cause of a forwarding that stopped following the grid, and it is replayed without touching the rest.

### 38.5 On the calendar

Consecutive duty days appear as single read-only events on the animateurs' calendar (§27) — **computed live from the duty grid** as virtual events, never written into the calendar's own storage, so the grid stays the single source of truth and the two can never disagree. They are consequently not editable from the calendar page: the duty grid is where the rota changes, and a calendar-side edit could never reach the telephony forwarding anyway. With the Calendrier module disabled, this does nothing at all.


### 38.6 The three pages, and putting a wrong redirection right

The unit chiefs' page « Gérer le téléphone d'urgence » is three sub-pages on the site's usual rail, in this order: **Tableau de bord** (the page it opens on), **Planning** and **Réglages**. Nothing was added or removed but the layout, and the permissions are those of the single page it replaces — the technical configuration of the operator stays on its own page, reserved to the super-administrator (§38.4).

- **Tableau de bord** — « Redirection actuelle » (the real state read from the operator and, when active, who the calls really reach), then « Redirections planifiées » (upcoming transitions in chronological order, the next one first and highlighted, followed by past transitions newest first; the complete list is ordered before pagination and covers the current and following month).
- **Planning** — the month: on a phone the list of days with who really receives the calls, the section activities, and the month navigation; on a computer the grid. Touching a day on a phone opens **the whole screen** — the date at the top, a labelled « Fermer » to come back, the Staff d'U members scrolling underneath each with its three named choices **Garde / Indispo / Rien** — never a strip at the bottom of the page with the second member cut off. Saving is automatic, with the same rules as before. The « Ma disponibilité » tab is gone: the planning has always let a chief set everybody's duties.
- **Réglages** — the default number (with its « Enregistrer » button and its immediate-effect warning), the changeover hour and the duty notifications, unchanged.

**Correcting the redirection.** The dashboard compares the operator's real state with where the planning says the calls should go *right now*: the member on duty, else the default number — and « right now » respects the changeover hour, so until it strikes the expected destination is still the previous day's. When the two agree there is no button. When the redirection is **inactive** where a destination is expected the block offers « Réactiver la redirection »; when it is **active on another number**, « Resynchroniser la redirection ». When the operator cannot be read, or no valid destination exists (no duty and no usable default number), the block says so and offers nothing: that is information, not a misalignment to fix.

One click starts it, with no confirmation. The destination is worked out again on the server when the click arrives — it depends neither on the month being browsed nor on anything the browser sends — and the change goes through the same sequence as a scheduled one: check, change, read-back, journal, and the usual notification to whoever takes the duty and whoever leaves it. The operator is then read once more, and **only a redirection that reads back as the expected one is reported as done**: a green toast « Redirection réactivée et vérifiée. » / « Redirection resynchronisée et vérifiée. » and the block redrawn without reloading the page. A refusal, an unreachable operator or a state that does not read back right is a red toast, the problem stays on screen and the button can be pressed again; while an operation runs the button is disabled, so repeated clicks start nothing. The planning and the transitions already scheduled are left exactly as they were.

## 39. Intelligence artificielle (module llm_connector)

One module owns every provider-specific detail — endpoints, request shapes, model names, error handling — so that no other module ever contains any. It gives the site an assistant for narrow tasks: reading an invoice or a receipt, suggesting an accounting category, summarising a retrospective, proposing keywords for an article, checking a message for personal attacks, explaining a storage error. **The AI proposes; it never decides**: every suggestion waits for a human, and without this module those features simply stay quiet — nothing breaks.

### 39.1 What a consuming module sees

Three capability **tiers** — economical, capable, document-reading — and nothing else. No model name, no provider name, ever, on the consuming side. A module asks whether the connector is available (a question that never throws: a provider whose stored key can no longer be decrypted, after a backup was restored onto another installation, counts as unavailable, not as an error), asks whether **its own tier** is available, and sends its request. Everything else — which provider, which model, retries, error wrapping — is this module's business.

### 39.2 Configuring it

One provider is active at a time; the page lists those supported with, for each, **where its servers are and its privacy links** — some host in the European Union, some do not — because the texts sent leave the unit's server. The API key is pasted once, **stored encrypted and never redisplayed** (leaving the field empty on a later edit keeps the current one), and it is the "enregistrer et activer" button alone that activates: changing the selection in the list only refreshes the display.

L’enregistrement **teste la connexion et découvre les modèles**, puis affecte les tiers automatiquement. Seuls les modèles dont la compatibilité avec la route de conversation est établie peuvent classer le catalogue, figurer dans les choix proposés ou servir de secours si le classement échoue. Un modèle d’embeddings, de transcription ou réservé à une route OCR distincte n’y est jamais affecté. La réponse du classificateur et le nom d’un modèle ne prouvent aucune capacité.

La capacité à lire des images est vérifiée séparément : les photos et PDF scannés requièrent le tier OCR, tandis qu’un PDF contenant du texte utilise le tier économique. En l’absence de capacité image établie, OCR reste indisponible ; il ne se replie pas sur un modèle texte. Les modules consommateurs n’essaient alors ni la rasterisation ni une requête image et ne signalent pas une absence de configuration comme un document illisible. L’extraction du texte d’un PDF et les correspondances financières fondées sur les métadonnées restent possibles avec le tier économique. Les reçus restent saisissables manuellement. Si aucun modèle de conversation n’est compatible, le test explique l’indisponibilité et ne déclare pas la connexion fonctionnelle.

Le test et le rafraîchissement hebdomadaire appliquent les mêmes règles et remplacent atomiquement le catalogue et ses affectations, en retirant les anciens modèles incompatibles ou disparus. Scaleway ne publie pas les capacités dans `/v1/models` : un registre conservateur issu de son catalogue officiel les établit par identifiant exact, et les identifiants inconnus restent indisponibles. La lecture d’images est établie par une sonde synthétique : un code aléatoire de huit chiffres figure uniquement dans les pixels d’un petit PNG, et la réponse doit le reproduire exactement. Au plus trois candidats économiques sont testés par découverte (32 tokens de sortie, délai réseau de 5 secondes chacun), avec arrêt dès la première réussite. Les preuves positives sont réutilisées sept jours et les échecs temporaires une heure. Le renouvellement hebdomadaire est planifié depuis le début de la découverte, une heure avant l’échéance ; un renouvellement indéterminé ne retire ni ne prolonge une preuve positive encore valable. Un refus explicite de la route reste excluant jusqu’à une preuve positive ou un changement de configuration, avec réévaluation possible après sept jours pour les candidats économiques de la liste bornée ; les autres modèles refusés restent exclus jusqu’au changement de clé ou d’endpoint. Ce cache technique est lié au fournisseur, à son endpoint et à sa clé ; les preuves d’une autre configuration ne s’appliquent pas. Ces appels peuvent être facturés et ne contiennent aucune donnée de l’unité. Il n’y a pas de choix manuel de modèle. Changer de fournisseur passe par le même bouton ; l’ancien cesse aussitôt d’être appelé. Le [guide technique du connecteur](docs/llm-connector.md) précise les sources de capacités et la maintenance du registre.

Après une mise à jour, la première vérification des fournisseurs configurés est amorcée automatiquement au prochain passage du planificateur, même si personne n’ouvre la configuration. Une ancienne tâche hebdomadaire future est avancée une seule fois ; une tâche déjà en cours ou une chaîne initialisée n’est pas dupliquée. L’absence de modèle image vérifié est expliquée sur la configuration. Un échec de découverte ou une sonde indéterminée entraîne une reprise pour le fournisseur concerné après quinze minutes, puis une heure, six heures et une fois par jour, à compter de la tentative précédente, sans déplacer le renouvellement hebdomadaire des autres fournisseurs. Les limites de chaque sonde et le cache d’une heure des échecs sans preuve positive restent appliqués ; ces reprises peuvent être facturées.

### 39.3 What it never does

**Never logs a prompt or a response.** Only metadata — which tier, which model, success or failure — reaches the journal. It is also where the site's outbound AI calls are bounded: every request carries a maximum answer length rather than relying on a provider's own default, which can silently truncate a long answer with no way to detect it.

The provider still bills the unit directly, on its own tariff; the site only keeps the unit from being surprised by it — see §39.4. Two settings elsewhere can generate noticeably more calls than the rest — the finance module's AI categorization rule and automatic moderation in groups — and the help page says so.

**A provider is a sous-traitant in the RGPD sense.** Enabling this module is a data-processing decision, and the site's RGPD page has to reflect it — its AI-generated mode knows how to take the chosen provider into account (§4.5), and the same holds for a module that only *optionally* reaches a provider through this one.


### 39.4 A daily ceiling on calls (issue #1835)

The connector counts every request it sends to a provider and refuses the next one once a **daily cap** is reached (setting `llm_daily_call_cap`, default 1 000, strictly positive, edited by the superadmin on the AI configuration page, which saves itself on change). There is no « unlimited » value and an unreadable setting falls back to the default: a ceiling that can be switched off by a typo is not one.

- **One counter for the whole installation**, not per module, per provider or per key, because the bill is the unit's. It resets at midnight, Brussels time. The counter and the day's cap check are one atomic statement, so two simultaneous requests cannot both take the last place.
- **What counts**: every POST to a provider (a conversation, a transcription, a ranking of the catalogue, a Scaleway vision probe), failed ones included — the provider may bill them. Reading a model catalogue (a GET) is free. A request that could not even be encoded is not counted: nothing left.
- **Past the cap** the request is refused *before anything leaves the server*, with a readable French sentence and the moment the budget comes back. Consumers degrade as they already do when the provider is down; the rest of the site is untouched.
- **A message is never lost to the cap**: an inbound e-mail whose reading is refused is asked for again when the budget is back (`AnalysisResult::retryAfter`), without using up one of its three reading attempts; a receipt is not marked « already asked »; no journal line is written per refused movement or per refused receipt.
- **If the counter itself cannot be read** (database error) the request is **refused**, with a different message: a budget that fails open is not a budget.
- **The page** shows the day's consumption, a progress bar, a split by tier (economical / capable / document-reading / catalogue ranking / probe / other) and, once reached, a notice that AI features are unavailable until tomorrow while the rest of the site stays usable. The alert is an **attention point** on the attention page (derived from the counter, so it needs no state of its own and cannot be forgotten) plus **one** journal entry a day (`llm_daily_budget_reached`). Changing the cap is journalled (`llm_daily_cap_changed`, old and new value). Counters hold numbers only — no person, no text, no file name — and are purged after 62 days.
- **Known limits, accepted**: the help assistant's visitor quota is charged before the call and one question can take two calls (a selection, then an answer), so the second may be refused after the first was spent — the visitor gets a readable error and nothing is stored; a cap raised while the scheduler is running is seen by the next process; a message whose reading is refused several days in a row is deferred at most seven times by `inbound_mail` and then given up with a journal line (the message is kept and can be requeued by hand); the catalogue ranking falls back to its heuristic tiers when refused, like when the provider is down; « configured » and « budgeted » stay two different questions (`isAvailable()` does not change when the cap is reached).

## 40. Outils de test — le bac à sable e-mail (module test_tools)

A toolbox that exists **only** on the project's reference installation and on developers' machines: the module declares `"visible_when": ["reference_installation", "local_installation"]` and is filtered out of module discovery everywhere else, so no deploying unit's installation ever loads it. Every route is `superadmin`, under Configuration. **That condition is what makes everything below admissible** — read it as a condition, not as a claim.

Its first tool is the **mail sandbox**.

### 40.1 Armed, nothing leaves the server

When capture is armed, every outgoing message is assembled by the real mailing library — recipient validation, MIME assembly, attachments, headers, **DKIM signature included** — and then stored here instead of being handed to SMTP. What is inspected is therefore the actual message the site would have sent, not a reconstruction.

**Capture admits exactly one exception, and it is a category, never an address.** No allowlist of addresses that really go out and no per-recipient exception: an operator who has to work out which half of the mail left the server cannot answer "what did this feature actually send?". The one exception is the **e-mail carrying a sign-in link**, and it exists because the sandbox otherwise deadlocks the very installation it is meant to make testable — armed, that e-mail lands on the sandbox page instead of in an inbox, so nobody can sign in to the site being tested, and nobody who signed in that way can come back to disarm the capture. Off by default; the operator turns it on knowingly.

The exception survives the test above because it stays answerable: **a sign-in link that goes out is filed here anyway**, badged « Remis au destinataire » in the list and on its detail page. Nothing leaves the server without leaving a row behind. Beyond that one category nothing records **which** feature sent a message — the subject and the timestamp are the identification, deliberately.

A message the library fails to assemble is **captured too, with its error, and the failure still reaches the caller**: a test tool that silently swallows a broken mail is worse than useless.

Three conditions must hold for capture to be wired at all — a reference or local installation, the module enabled, and the switch armed — and the switch is toggled from the sandbox page and nowhere else. It never appears among the ordinary settings: a switch that changes the sending behaviour of the whole site does not belong in a list of text fields. **Every toggle is journaled, in both directions.**

### 40.2 The page

A state block carries the switch, its state in plain French and — **only when armed** — the sign-in-link exception as a checkbox, with the consequence of whichever state it is in written out: unticked, the warning that sign-in links now land on this page, so the operator should sign in with a password or a passkey rather than lock themselves out of the switch; ticked, that they still reach their recipient and continue to be filed here as « Remis au destinataire ». Only when armed, because with the capture off every e-mail leaves regardless and a control that changes nothing is worse than no control. **Ticking or unticking it is journaled, in both directions**, like the switch itself.

Below it, the captured messages: subject, recipient (and, on a line of its own, the visible copies « Cc : … » when the message has any — the registration e-mails go out with the unit's address in copy, and the copy must be checkable without opening every raw message, issue #911), date, size, attachment count, DKIM badge, a « Remis au destinataire » badge on the ones the exception let out, newest first, paginated, with the whole view state in the query string and no cookie. **Two searches that cost different things**: the subject is stored in clear and searched plainly; the recipient is encrypted and therefore matched **only on an exact address** — a partial address finds nothing rather than quietly scanning everything; and an opt-in third search decrypts and reads the bodies, **bounded** (200 messages) because there is no index to lean on, which the page states rather than silently stopping.

The detail page lists the copies under « Copie (Cc) » when there are some. They are stored encrypted like the recipient and are not searchable. A message opens in five tabs — HTML preview, plain text, headers, raw MIME source, attachments — plus an `.eml` download. **The HTML preview always renders in a sandboxed frame** with neither scripts nor same-origin access, never inline in the page. Attachments and the `.eml` download through the site's ordinary file access, so nothing here introduces a file-access exception.

### 40.3 Storage and retention

The raw message, each body half and each attachment are stored **encrypted at rest** as `superadmin` files; nothing is ever written to disk in clear. Attachment names, types and sizes are read off the message at capture time, so the sandbox never has to parse MIME to offer a download.

**Retention is bounded by count, not by age** — 500 messages by default, the excess deleted daily, oldest first — because the bound that matters is the one that keeps the decrypted body search affordable: a sandbox left armed overnight collects thousands of messages that "older than thirty days" would not remove. A non-positive setting falls back to the default rather than meaning "keep everything". Rows and their encrypted files are always deleted together.

**"Empty the sandbox" is a danger-zone action**: the operator types the confirmation word and **the server compares it** — a check the caller can skip is not a control — and emptying is journaled, like the switch.

### 40.4 RGPD

**Deliberately unchanged.** The module cannot load on a deploying unit's installation, so it processes no data any unit is controller for. The absence of an RGPD entry for it is the correct outcome, not an oversight.

---

## 41. Attestations — découper et distribuer (module attestations)

L'unité distribue plusieurs sortes d'attestations nominatives. Les **attestations fiscales**, que la
fédération transmet en un **PDF unique** contenant celles de tous les membres — le document qu'une
famille joint à sa déclaration pour déduire les frais de garde. Et les **attestations de présence**,
remises juste après un camp. D'autres peuvent apparaître.

Ce n'est donc pas une fonctionnalité « fiscale » : c'est un mécanisme de **découpe et de distribution
d'attestations nominatives**, dont le fiscal est le cas le plus lourd. Aujourd'hui, le chef d'unité
découpe le PDF à la main et le distribue par e-mail, un par un.

Le site sait déjà stocker un document privé rattaché à une personne (`member_documents` +
`files.owner_member_id`) : ce qui manquait, c'est ce qui alimente ce stockage.

Espace chefs d'U, `role_min: admin` sur toutes les routes sans exception. Le module n'est pas activé
par défaut : une unité qui n'en distribue pas ne doit pas voir la page apparaître dans son menu.

### 41.1 Un lot, c'est un fichier déposé

Plusieurs PDF arrivent chaque année, souvent partiels : un premier envoi en février, un complément en
mars pour les inscriptions tardives, parfois une correction. Un lot correspond donc à **un fichier
déposé**, pas à une année ni à une campagne.

Chaque lot porte trois choses. Une **année scoute**, choisie au dépôt et valable pour tout le lot :
le site ne déduit rien du fichier lui-même. **L'année en cours est préremplie** — c'est le cas
courant, et c'est aussi celle-là qu'affiche par défaut l'écran de couverture (§41.8) — mais elle
reste un choix : une attestation fiscale portant sur l'année civile 2025 se traite en général pendant
l'année scoute 2025-2026, un rattrapage tombe ailleurs, et une attestation de présence ne se rattache
à aucune année civile.

L'année **en cours**, pas l'année publique : celle-ci reste en arrière pendant une bascule d'année, et
un chef d'unité qui dépose un fichier en février travaille dans la saison qu'il vit.

Une **catégorie** — fiscale, présence, autre. Étiquette courte choisie dans une liste fermée, qui ne
configure rien : elle sert uniquement à rapprocher les lots entre eux. Sans elle, deux questions que
les fichiers partiels posent inévitablement deviennent impossibles à répondre. *Ce membre a-t-il déjà
reçu la sienne ?* — un rapprochement sur le seul libellé confondrait une attestation fiscale et une
attestation de présence, deux documents parfaitement légitimes pour la même personne la même année.
*Qui n'en a toujours pas ?* — après trois fichiers partiels, seul le site peut le dire.

Un **libellé libre** — « Attestation fiscale 2025 », « Attestation présence camp Éclaireurs 2026 ».
C'est lui qui s'affiche sur la page du membre et qui distingue deux lots de la même catégorie.

### 41.2 Le découpage

Repris de l'ancien site, où il fonctionnait en production depuis plusieurs années.

**Le début d'une attestation est détecté, pas saisi.** Le site lit le premier champ texte de la
première page ; chaque page qui s'ouvre sur le même champ commence une attestation, et les pages
suivantes, jusqu'au prochain repère, lui appartiennent. Aucun paramètre à régler, aucune hypothèse
sur le format fédéral. Les attestations d'un même fichier n'ont pas toutes la même longueur (une
annexe pour certains membres seulement) : chacune est coupée là où elle commence vraiment, et non
toutes les N pages. La taille affichée est la plus fréquente ; l'écran de vérification signale les
attestations qui en diffèrent.

**Un contrôle croisé sur le contenu.** Tous les champs texte des pages d'une attestation sont
cherchés dans l'annuaire, pas seulement le premier qui correspond. Si les pages citent deux membres
différents — une coupe décalée qui a avalé la page d'un voisin, ou un payeur qui est aussi membre —
la ligne est un « conflit » : tous les candidats sont conservés, rien n'est coché d'avance, un
avertissement s'affiche, et une personne ouvre le PDF découpé avant de choisir. Une découpe décalée
attribuerait l'attestation de chaque famille à la suivante : c'est le pire résultat possible.

**Une page sans nom reste à vérifier, sauf si elle est commune à tous.** Une page qui ne nomme aucun
membre a pu être avalée par la coupe : la ligne n'est pas cochée d'avance. Certains modèles contiennent
pourtant une page générale, identique pour chacun (l'organisme de garde, par exemple). Le site la
reconnaît quand la page entière — texte, images et mise en page, pas seulement les mots — est la même
dans les attestations d'au moins trois membres sans nom commun, et qu'elle ne porte ni nom de membre,
ni numéro national. Elle ne retient alors plus la ligne ; elle reste dans chaque PDF découpé, à sa
place. Les autres contrôles s'appliquent toujours, et le moindre doute laisse la page à vérifier.

**L'appariement se fait sur le nom**, indexé dans les deux sens (« Nom Prénom » et « Prénom Nom »),
en minuscules et sans accents. C'est la seule information dont le PDF dispose : il ne porte ni
identifiant Desk, ni date de naissance.

**La table couvre toutes les années, pas seulement l'année en cours.** Une attestation fiscale porte
sur l'année écoulée : elle concerne souvent un membre parti entre-temps, absent du roster actuel et
sans page sur le site. Ne restreindre l'appariement qu'à l'année effective priverait précisément ceux
qui en ont besoin.

**Les homonymes sont traités comme une ambiguïté, jamais résolus d'office.** Deux membres peuvent
porter le même nom. L'ancien site gardait le premier appariement trouvé : un choix silencieux, sur un
document nominatif que le staff ne peut pas relire après coup, qui envoie l'attestation d'une famille
à une autre sans que personne ne s'en aperçoive. C'est l'erreur la plus grave que cette fonctionnalité
puisse commettre.

Un nom présent dans le PDF mais inconnu du site reste non apparié et n'est pas distribuable : sans
membre, il n'y a ni page où déposer le document, ni vérification d'identité.

### 41.3 L'écran de vérification

**Rien n'est distribué avant confirmation humaine.** L'appariement par nom échoue de façon
prévisible : accents, noms composés, nom d'épouse, inversion nom/prénom, membre parti en cours
d'année, personne étrangère à l'unité présente dans le PDF.

Après le découpage, l'écran présente une ligne par attestation : le nom **lu dans le PDF**, le membre
apparié, sa fonction principale, et l'état — apparié, non apparié, ou ambigu. Le nom lu est affiché
parce que c'est lui que le lecteur doit comparer : deux orthographes de la même personne, celle que
la fédération a imprimée et celle que Desk détient.

**Chaque ligne porte une case, cochée par défaut.** Tout est distribué sauf décision contraire :
c'est le cas courant, et l'inverse obligerait à cocher quarante lignes pour un lot normal. **Une
ligne sans membre ne peut pas être cochée** : elle n'a pas de destinataire.

**Un filtre par fonction principale** permet de n'afficher qu'un groupe et de le traiter d'un geste.
C'est ainsi qu'on écarte les animateurs d'un lot fiscal : filtrer, tout décocher. Le composant est
la select bar en mode multi — les fonctions viennent de Desk, varient d'une unité à l'autre et
portent des libellés longs.

Trois pièges, et ce sont les vrais risques de l'écran.

**Masquer, jamais retirer.** Une ligne filtrée garde l'état de sa case. Si le filtre supprimait les
lignes, décocher les animateurs puis filtrer sur « Scout » effacerait silencieusement les décisions
prises, et le lot partirait amputé.

**La commande d'ensemble n'agit que sur les lignes affichées, et son libellé porte leur nombre** :
« Désélectionner les 12 lignes affichées », jamais « tout désélectionner ». Agir en silence sur des
lignes masquées amputerait le lot sans que personne ne le voie. Elle prend toutes les lignes affichées
dont la case peut être cochée, « à vérifier » comprises (#2157). Avec un filtre, une ligne restée
affichée sans être d'une fonction choisie n'est pas touchée. Quand des lignes affichées lui échappent,
le libellé donne les deux nombres.

**Les lignes non appariées et ambiguës restent visibles quel que soit le filtre.** Elles n'ont pas de
fonction ; les masquer au premier tri les ferait disparaître sans jamais être traitées.

**Deux compteurs distincts** : « 12 affichées sur 55 » parle du filtre, « 43 à distribuer » parle du
lot. C'est le second qui décide, et le bouton « Publier 43 attestations » porte le même nombre.

### 41.4 Les doublons

Un membre présent dans deux PDF reçoit **deux documents ; ils coexistent**. Le site ne devine pas si
le second est une correction de la fédération ou un complément légitime, et remplacer
automatiquement ferait disparaître un document que personne n'a demandé de supprimer.

L'écran **signale** la ligne — « a déjà reçu une attestation fiscale pour cette année scoute, le
11/02 » — et laisse décocher. C'est un avertissement, pas un blocage. Le rapprochement se fait sur
membre + catégorie + année scoute, et ne regarde que les lots déjà publiés : un lot que personne n'a
validé n'a rien donné à personne.

**Un membre qui apparaît deux fois dans un même lot** est signalé de la même façon, sur les deux
lignes : c'est le même fait, et le lecteur choisit laquelle garder.

### 41.5 À la publication

Les lignes non cochées sont **supprimées** — leur découpe n'est pas conservée, aucun document n'est
créé. Une ligne sans membre part avec elles plutôt que de bloquer tout le lot : un chef d'unité ne
doit pas rester coincé sur un nom que Desk ne contient pas, et l'écran l'annonce avant qu'il valide.

Le lot garde en revanche **le compte de ce qui a été écarté**, pour qu'on puisse répondre six mois
plus tard à « pourquoi 43 attestations pour 55 membres ? ». Un compteur, pas des noms.

Chaque ligne conservée dépose **un document sur la page de son membre** (`member_documents`),
pointant vers l'attestation déjà découpée : la publication ne crée pas un second fichier, elle
rattache celui qui existe. Le document porte le libellé du lot et l'année scoute du lot, et la ligne
retient l'identifiant du document qu'elle a produit — c'est ce qui rendra le lot reprenable.

**Un lot publié est verrouillé, y compris pour celui qui l'a publié.** `owner_member_id` rend chaque
attestation illisible par le staff : il n'y a donc plus rien à vérifier ni rien à corriger, seulement
à reprendre en entier. L'écran continue d'afficher les lignes, en lecture seule — un lot publié reste
le relevé de ce qui est parti où.

### 41.6 Prévenir les familles

**Publier n'est pas envoyer, et c'est délibérément deux gestes.** Une attestation ne sert qu'au
moment où la famille en a besoin ; sans avertissement, elle la réclamera des mois plus tard, par
e-mail, au trésorier. Tant que personne n'a appuyé, l'écran affiche « Familles non prévenues » en
évidence.

L'envoi n'est **jamais automatique** : c'est un bouton du chef d'unité. Un lot déposé n'est pas
forcément un lot qu'on veut envoyer aujourd'hui, et une découpe se vérifie avant que quoi que ce soit
ne parte.

**L'attestation part en pièce jointe.** C'est ce qui résout le cas du membre parti : sa famille n'a
plus aucun accès au site, et c'est elle qui a le plus besoin du document. Un lien public porteur d'un
jeton a été écarté — un jeton qui circule vaut un accès, l'exposition serait la même avec en plus une
route et une exception au contrôle d'accès.

**Un message par famille, envoyé par petits groupes**, jamais dans la requête qui l'a demandé : deux
cents attestations, ce sont deux cents allers-retours SMTP, et une rafale est ce qui abîme la
réputation d'un domaine. Le déclenchement arme une tâche planifiée qui envoie une tranche puis se
réarme tant qu'il reste du travail.

**Une tranche en échec n'arrête pas l'envoi.** Une panne passagère (base de données indisponible,
échec de la notification finale) est rattrapée seule : la tranche suivante est replanifiée cinq
minutes plus tard, tant que le lot n'est pas terminé. Après cinq échecs d'affilée, l'envoi s'arrête
et l'écran remplace « Envoi en cours » par **« Envoi interrompu »**, avec le nombre d'attestations
qui restent à envoyer et le bouton **« Reprendre l'envoi »**. La reprise n'envoie que ce qui n'est
pas encore parti : une famille déjà servie ne reçoit jamais un second exemplaire, et deux clics ou
deux onglets ne lancent qu'un seul envoi. Chaque échec de tranche et chaque reprise sont consignés
au journal, sans nom.

**La notification finale part au plus une fois par lot**, même après une panne : le lot est marqué
« prévenu » avant qu'elle parte. Si elle échoue alors, l'échec est consigné au journal et elle n'est
pas renvoyée — les attestations elles-mêmes sont déjà parties par e-mail.

**Un envoi n'est jamais réessayé.** Un échec de transport ne sait pas distinguer « jamais parti » de
« parti, puis la connexion est tombée », et une attestation reçue deux fois est pire qu'une
attestation reçue une fois : la famille ne peut pas savoir laquelle fait foi. La ligne est marquée,
l'écran la compte, et le chef d'unité renvoie à la main depuis la fiche du membre.

L'adresse utilisée est celle **du membre, la plus récente que le site connaisse**. Un membre dont le
site ne connaît aucune adresse est compté « aucune adresse connue » plutôt que réessayé indéfiniment :
son attestation est bien sur sa page, et l'écran dit ce que ces deux compteurs — sans adresse, envoi
refusé — veulent dire et ce qu'on peut y faire.

**Une notification par compte, pas une par document.** Un parent de trois enfants recevrait sinon
trois notifications d'affilée, ce qui est exactement la façon dont on apprend à balayer ce genre de
message sans le lire. La notification ne nomme personne : elle porte le libellé du lot, parce qu'elle
s'affiche sur un écran verrouillé. Le canal e-mail de cette notification est désactivé — l'attestation
elle-même arrive déjà par e-mail.

### 41.7 Répondre à une famille après coup

« Nous n'avons rien reçu. » C'est la question qui revient, et sans réponse elle oblige à redéposer
tout le PDF fédéral.

Sur la fiche d'un membre, le Staff d'unité voit désormais ses **documents privés**, toutes années
confondues — la demande porte presque toujours sur une saison passée — et peut les ouvrir et les
**renvoyer par e-mail** à l'adresse que le site connaît pour ce membre.

**Cela retire une garantie que le site annonçait.** Un document rattaché à son propriétaire était
jusqu'ici illisible par le staff, sans exception de rôle. Ce n'est plus vrai, et le mécanisme n'est
pas cloisonnable : l'ouvrir pour les attestations l'ouvre pour tout ce qui sera un jour rattaché à
un propriétaire. Trois bornes l'encadrent :

- l'accès s'arrête au **Staff d'unité** — jamais un animateur de section, qui n'a aucune raison de
  lire l'attestation fiscale d'un animé ;
- le plancher de rôle du fichier reste vérifié à part, donc rien n'est atteint qu'un rôle
  n'atteignait déjà ;
- **chaque ouverture et chaque renvoi sont consignés au journal du site**, au niveau « sécurité »,
  sous forme d'identifiants uniquement — jamais un nom, jamais une adresse. C'est cette trace qui
  remplace la barrière retirée, et la page le dit à celui qui la consulte.

### 41.8 Qui n'a pas encore reçu la sienne

Les fichiers partiels rendent la question urgente : après un premier envoi en février, un complément
en mars et parfois une correction, personne ne recoupe trois lots à la main.

Un écran (`/admin/attestations/couverture`) répond, pour une **catégorie** et une **année scoute** :
qui détient son attestation et qui ne l'a pas. La liste des manquants passe en premier — c'est elle
qu'on transmet à la fédération pour réclamer le complément ; les autres sont repliés en dessous.

Deux règles décident si la réponse est juste. La population est le **listing de cette année-là**, pas
celui d'aujourd'hui : un membre parti était là quand l'attestation a été gagnée, et sa famille n'a
plus de page sur le site pour s'apercevoir qu'elle n'a rien reçu. Et le rapprochement se fait sur la
**personne**, pas sur sa fiche annuelle — sinon la même personne réapparaîtrait comme manquante dès
l'année suivante. Seuls les lots publiés comptent : un lot que personne n'a validé n'a rien donné à
personne.

### 41.9 Reprendre un lot

Un lot doit pouvoir être **repris en entier** : les documents déposés sur les pages des membres sont
retirés, les attestations découpées supprimées, le lot disparaît et l'on revient au dépôt d'un
nouveau fichier.

C'est indispensable parce que la seule erreur vraiment coûteuse — une découpe décalée d'une page —
n'est visible qu'après coup, et qu'elle donne à chaque famille l'attestation d'une autre. La reprise
doit être **une action franche** : supprimer quarante documents à la main sur quarante fiches, c'est
ainsi qu'une moitié de lot erroné survit.

La reprise ne retire que ce que **ce lot** a produit : un membre qui détient aussi une attestation
d'un autre lot la conserve.

**Ce qu'elle ne défait pas, c'est l'e-mail.** Les attestations déjà envoyées sont dans des boîtes
mail et rien ici ne les rattrape. C'est la phrase par laquelle commence la confirmation, pas une note
en bas de page : un lecteur qui croit que la reprise rappelle les messages n'enverra pas la
correction dont les familles ont besoin.

Un lot encore en brouillon s'abandonne de la même façon — c'est aussi la seule manière de se
débarrasser des attestations découpées d'un fichier qui n'aurait jamais dû être déposé.

### 41.10 Hors périmètre

La **génération** d'attestations par l'unité elle-même. Le site ne produit aucun document : il découpe
un PDF qu'on lui fournit. Une attestation de présence après camp entre donc dans le périmètre si elle
arrive sous forme de PDF groupé, pas si elle doit être composée par le site.


## 42. Fréquentation (module usage_stats)

Le module répond à deux questions, et à rien d'autre.

**« Le site sert-il ? »** Combien de comptes se sont connectés ce mois-ci, rapporté au nombre de
comptes existants. C'est la question d'un chef d'unité qui se demande s'il continue d'y investir du
temps.

**« Qu'est-ce qui sert ? »** Quelles pages et quels modules sont ouverts, et surtout lesquels ne le
sont jamais. C'est ce qui permet de décider qu'on désactive un module que personne n'ouvre.

### 42.1 Ce qu'il ne fait pas, et pourquoi

**Aucun suivi nominatif.** L'ancien site tenait une table `STATS_PAGES` dont la clé primaire était
`(PAGE, EMAIL, MONTH)` : on pouvait y lire que telle maman avait ouvert quatorze fois la page de son
fils. Personne n'a besoin de cette réponse, et la détenir vaudrait une déclaration RGPD lourde pour
une valeur nulle. Il conservait aussi les navigateurs dans `STATS_USER_AGENT` — même verdict.

**Aucun cookie n'est posé**, et c'est le point qui allège tout le reste : le régime de consentement
*analytics* se déclenche quand on écrit sur l'appareil du visiteur, ce qu'un comptage serveur non
nominatif ne fait pas. Il n'y a donc pas de bandeau à modifier, pas de catégorie à activer, pas de
refus à respecter — et le module ne déclare aucun cookie, ce qu'un test vérifie.

**Ni adresses IP, ni navigateurs, ni parcours individuels, ni entonnoirs, ni temps réel.**

### 42.2 Le modèle : un compteur par motif de route

Une seule table, `usage_page_views`, et sa forme est toute la décision de conception : un compteur
par **(mois, motif de route, public)**. Pas une ligne par visite, pas une ligne par visiteur, pas
une ligne par URL.

**Le motif de route, jamais l'URL.** `/members/{id}`, jamais `/members/42`. C'est ce qui agrège
naturellement — une unité de 260 membres produit une ligne pour la page d'un animé, pas 260 — et
c'est surtout ce qui garantit qu'aucun identifiant n'est conservé : il n'existe aucune colonne où un
identifiant pourrait être écrit.

La dimension « quel module » est gratuite : chaque route est déclarée par un module ou par le cœur,
donc le même compteur s'agrège autrement sans seconde table. Le public est ramené à trois valeurs —
anonyme, identifié, staff (intendant et au-dessus) — parce que ce sont les trois dont un lecteur
fait quelque chose ; distinguer un intendant d'un chef ajouterait une colonne sur laquelle personne
n'agirait.

**L'adoption ne demande aucune donnée nouvelle.** `user_accounts.last_login_at` existe déjà :
« 62 comptes connectés ce mois-ci » se calcule sans rien enregistrer de plus.

### 42.3 Le coût, et comment il est tenu

**Le comptage se fait après la réponse**, dans la queue de `public/index.php`, à l'endroit même d'où
le *poor man's cron* a été retiré pour que « a visitor no longer pays for background work ». Un test
vérifie que l'appel reste après `$response->send()` : au-dessus, la fonctionnalité réintroduirait
exactement le coût que ce retrait avait supprimé.

Trois précautions suffisent, et aucune table tampon n'est construite.

**Ne compter que ce qui le mérite** : les réponses HTML en 200 sur des routes de page. Pas les
appels JSON, pas les téléchargements de fichiers, pas les 404, pas les 403, pas les redirections,
pas les POST. Pas non plus les pages que l'application installée télécharge d'avance pour le hors
connexion, aide comprise : personne ne les a ouvertes, et le service worker les marque d'un en-tête
`X-Offline-Precache` (#1066). Cela élimine l'essentiel du volume sans rien perdre d'utile.

**Écarter les robots avant d'écrire.** Une comparaison de chaîne sur l'en-tête `User-Agent` coûte
quelques microsecondes et évite l'écriture entièrement. On **lit** cet en-tête pour décider, on ne le
**stocke jamais** — c'est la différence avec l'ancien site. La liste est courte et assumée comme
telle : un robot qui passe au travers gonfle le compteur d'une page, il ne fait jamais paraître le
site inutilisé et il n'identifie personne.

**Une seule écriture**, en `INSERT ... ON DUPLICATE KEY UPDATE` sur la clé unique. Quelques dizaines
de lignes qu'on incrémente, pas une ligne par visite. La contention sur la ligne d'une page
fréquentée est théorique à l'échelle d'une unité — deux requêtes sur la même page à la même seconde
n'arrivent pratiquement jamais — et la parade (écrire en ajout puis replier par tâche planifiée)
n'est délibérément pas construite : elle coûte une seconde table, une seconde tâche et une fenêtre
pendant laquelle les chiffres sont faux, et ne se construit qu'au vu d'une mesure.

Un échec d'écriture est silencieux : la réponse est déjà partie, il n'y a plus de page où afficher
une erreur, et un compteur ne vaut pas une entrée de journal.

### 42.4 Rétention

**Trois années scoutes** : celle qui court et les deux précédentes. C'est la portée que les écrans
savent dessiner, plus une année de marge, et la durée est écrite plutôt que laissée à
« indéfiniment » par omission. La coupure est au 1er septembre, pas au 1er janvier : couper au
milieu d'une saison supprimerait l'automne d'une année dont le printemps est encore à l'écran. Une
tâche planifiée quotidienne s'en charge.

### 42.5 Les trois écrans

`Configuration > Fréquentation`, `role_min: superadmin` sur les trois routes — le même niveau que
toutes les autres pages de ce menu. La sous-navigation est le nav rail partagé (jamais des chips :
un chip se lit comme un filtre qu'on bascule, ce qui est faux pour une sous-navigation), et sa
dernière entrée **quitte le module** vers `Configuration > Diagnostic`, où se règle la transmission —
elle n'en est pas une copie.

**Rien n'est mémorisé d'une visite à l'autre.** Le mois et le filtre par public vivent dans la
chaîne de requête et nulle part ailleurs : la page ne s'ouvre jamais sur le filtre d'un autre
lecteur, un lien vers « août 2026 » est un lien, et aucun cookie n'est posé — ce qui est aussi le
sujet du module.

**Vue d'ensemble.** Quatre tuiles — comptes actifs ce mois, comptes existants, la part que cela
représente, pages vues — puis la courbe des douze derniers mois, la répartition par public, et les
cinq pages les plus ouvertes.

Une limite est dite à l'écran plutôt que tue : **l'adoption n'est connue que pour le mois en cours**.
`user_accounts.last_login_at` ne garde que la dernière connexion, donc pour un mois passé la même
requête compterait les comptes dont la dernière visite remonte à ce mois-là — c'est-à-dire les gens
qui ont *cessé* de venir, l'inverse de ce qu'un lecteur y lirait. Répondre pour tous les mois
supposerait d'enregistrer le compte de chaque visite, exactement le suivi nominatif que §42.1
refuse. La courbe, elle, porte les **pages vues**, que la table connaît honnêtement sur trois ans.

**Le creux de juillet et d'août est commenté** : c'est celui des camps, et sans cette phrase on lit
une chute de fréquentation là où il n'y a qu'un camp.

**Ce qui n'est pas collecté est dit à l'écran**, pas seulement dans une politique : ni adresse IP,
ni navigateur, ni parcours nominatif, et aucun cookie posé. Cette dernière phrase est la plus utile
des trois — un chef d'unité qui ne trouve aucune catégorie *analytics* dans ses préférences de
cookies se demanderait sinon ce qu'on lui cache.

**Modules.** Le classement par usage, la tendance par rapport au mois précédent, et surtout le bloc
des **modules activés que personne n'a ouverts depuis douze mois** — le seul constat vraiment
actionnable de tout l'écran, avec sa conséquence (ils encombrent les menus de tout le monde) et sa
réassurance (les désactiver ne perd aucune donnée).

Deux précisions décident si ce bloc est juste. **Les modules réservés au staff portent un badge**,
déduit du `role_min` de leurs propres routes : sans lui, « Cotisations : trois personnes » se lit
comme un échec d'adoption alors que trois est le nombre attendu. Et **un module sans page à lui** —
qui ne publie que des points d'entrée d'API, ou qui travaille à travers les écrans d'un autre — est
laissé hors de la liste plutôt qu'affiché comme inutilisé : il n'y a rien à y ouvrir, donc la mesure
ne dit rien de lui.

**Pages.** Le détail par motif de route, filtrable par public. **Le motif est affiché en clair** —
`/members/{id}` — plutôt que documenté ailleurs : c'est la meilleure façon de montrer qu'aucun
identifiant n'est conservé. Le nom lisible d'une page vient du libellé de fil d'Ariane que sa route
déclare déjà ; une seconde table de noms français dériverait de la première.

### 42.6 La transmission au projet

**Presque tout existait déjà, et rien n'a été reconstruit.** `Configuration > Diagnostic` (§21.1) porte
l'explication, l'avertissement, la bascule `statistics_enabled` et l'envoi de test ; le paquet de
support verse déjà `statistics.json`. Cette itération n'ajoute qu'un champ au document que ces deux
chemins partagent.

**Un seul constructeur, deux chemins.** `Core\Statistics\StatisticsPayloadBuilder` prend l'agrégat
par module comme dépendance facultative, et l'envoi quotidien comme le paquet de support en héritent
d'un coup — ce qui préserve l'invariant que le collecteur documente : `statistics.json` est
*exactement le même document que le rapport quotidien enverrait*. Un second collecteur aurait
divergé à la première évolution.

**Seul l'agrégat par module part.** La question utile au projet est « quels modules servent dans les
unités », pas « combien de fois telle unité a ouvert son calendrier » : le champ porte un total par
module sur douze mois, et l'interface publiée n'expose rien d'autre — une interface capable de
répondre au détail finirait par en être priée.

**Absent n'est pas zéro.** Module désactivé (ou pas installé) : le champ vaut `null`. Module activé
que personne n'ouvre : il manque simplement de la liste, laquelle est présente. C'est la règle 1 du
constructeur — *indisponible vaut `null`, jamais `0`* — et elle porte tout le §42.7 : confondre les
deux ferait abandonner un module dont on se sert.

**La version de schéma ne bouge pas.** Le receveur n'accepte qu'une liste fermée de versions ; en
faire passer une nouvelle ferait rejeter en bloc le rapport de toute installation qui parle à un
receveur pas encore mis à jour. Un champ ajouté est précisément le cas que le protocole prévoit :
un champ inconnu est conservé tel quel et ignoré (§21.3).

**L'opt-out empêche l'envoi automatique, et lui seul.** Il ne vide pas le paquet de support :
quelqu'un qui demande de l'aide veut précisément qu'on voie ce qui tourne chez lui, et il déclenche
la transmission lui-même en joignant l'archive. C'était déjà le comportement — le collecteur appelle
le constructeur sans consulter le réglage — et c'est désormais écrit et tenu par un test, plutôt que
de subsister par accident.

**Le vocabulaire de la page Support est repris tel quel** : « Ce rapport n'est pas anonyme. Il
contient l'adresse de ce site […] Il ne contient en revanche aucune donnée de membre. » C'est plus
juste que « anonyme », qui serait faux, et aucun vocabulaire parallèle n'a été inventé. L'énumération
de ce qui part y a été complétée, et la politique de confidentialité par défaut avec elle.

### 42.7 Le tableau de bord de supervision (module support_dashboard)

Côté instance réceptrice, et **cette page existait déjà** : quatorze routes, un nav rail, une
dizaine de filtres, la répartition des versions et des builds, les tickets et leurs sondes, une page
de détail par installation et un export. Cette itération y ajoute deux choses et ne touche à rien
d'autre.

**Un bloc « Adoption des modules »** : activé dans N installations, réellement ouvert dans N. C'est
la seule chose que le tableau ne savait pas dire — il connaissait les modules *activés*, jamais ceux
qui servent — et c'est le constat qu'aucune unité ne peut produire seule.

**Trois compteurs par module, et le troisième tient le deuxième.** `activé` : combien
d'installations l'ont allumé. `utilisé` : combien de celles-là rapportent au moins une ouverture.
`ne mesure pas` : combien **ne peuvent pas répondre**, leur propre module « Fréquentation »
étant éteint. Confondre le troisième avec « zéro ouverture » ferait lire « nous ne mesurons pas »
comme « personne ne s'en sert » — la seule erreur, ici, qui ferait abandonner un module utilisé
toutes les semaines. Quand aucune installation affichée ne mesure, le bloc le dit au lieu de
dessiner une colonne de zéros orange : une page pleine de « 0 utilisés » est une affirmation, et
elle serait fausse.

**Calculé sur le jeu filtré**, comme les tuiles et les deux graphes : un bloc qui ignorerait le
filtre contredirait le tableau juste en dessous, sur le même écran.

**Les modules sont nommés par leur identifiant**, jamais par ce que les manifestes de *ce* receveur
leur donnent comme nom — même règle que les catégories de ticket : l'identifiant est ce dont les
deux côtés sont convenus, et un nom cherché localement serait faux précisément quand ça compte.

**Une colonne « Comptes actifs (30 j) »** sur le bloc des installations existant. Le libellé porte sa
fenêtre : le receveur ne conserve que le dernier rapport de chaque installation, donc un décompte
par mois calendrier dirait autre chose selon le jour où il a été construit, et la colonne
comparerait des calendriers. L'écran de l'unité répond « ce mois », lui, et ce chiffre-là ne voyage
pas.

**L'export gagne les deux colonnes correspondantes**, avec la même distinction : « Non renseigné »
pour une installation qui ne mesure pas, une cellule **vide** pour une qui mesure et n'a rien
ouvert. Les écrire pareil laisserait un lecteur trier la colonne et conclure que la moitié du parc
ne se sert de rien.


## 43. Présences (module presences)

Qui était là, réunion par réunion. Une seule entrée de menu pour le staff — « Présences », dans
l'Espace animateurs — et tout le reste s'atteint depuis cette page : c'est une contrainte du module,
pas une conséquence de ce qu'il contient aujourd'hui. Les familles ont la leur, « Absences », dans
l'Espace membres (§43.8).

### 43.1 Le périmètre est décidé par le calendrier, sans drapeau à cocher

**Tout évènement d'un calendrier de section ouvre une feuille.** `calendar_calendars.section_id` est
ce qui fait d'un calendrier celui d'une section, donc ce qui fait d'un évènement une soirée
pointable — il n'y a rien à activer par évènement, et donc rien à oublier d'activer. Deux exclusions
en découlent : les calendriers sans section (celui des animateurs, celui de l'unité) n'ouvrent
jamais de feuille, et les **évènements virtuels** qu'un autre module injecte dans le calendrier
(`rental`, `sos_staff`) non plus — ils n'ont pas d'identifiant réel et sont en lecture seule.

**Seuls les animés figurent sur une feuille.** Ni les animateurs, ni les intendants : ce n'est pas
leur présence qu'on suit.

**Aucune récurrence.** `calendar_events` n'en a pas — une réunion hebdomadaire y est autant de
lignes — donc une feuille s'identifie par le seul `calendar_events.id`, sans notion d'occurrence.

### 43.2 Quatre états, et « non renseigné » n'est pas une ligne

Présent, excusé, absent, non renseigné, plus un commentaire libre. **Rien n'est créé à l'avance** :
une feuille n'existe pas tant que personne ne l'a ouverte, et un animé sans ligne est « non
renseigné ». Une ligne qui finirait par ne porter ni état ni commentaire est supprimée plutôt que
gardée — « non renseigné » avec rien à côté est déjà ce que l'absence de ligne veut dire.

**Excusé compte comme absent** dans un taux de participation : la question à laquelle un taux répond
est combien d'animés étaient là. C'est le commentaire à côté qui dit que l'absence était annoncée.

Le lien pointe sur `members.id`, l'identité persistante, et non sur `member_years.id` : une présence
survit à l'année scoute qui l'a vue écrire, même raison que `files.owner_member_id` (§4). La liste
des animés qu'une feuille *propose* vient en revanche de la composition de la section **à l'année
scoute effective**, jamais d'un instantané figé à la création de l'évènement.

### 43.3 Les droits sont ceux de la section, recalculés à chaque lecture

Les **animateurs de la section** voient et modifient les présences de leur section, via
`Core\Member\SectionStaffAuthorizationService` — le service qui porte déjà la même règle pour les
documents de section (§15) et le calendrier. Les **chefs d'unité et superadmins** voient et
modifient tout. Un `identified` n'atteint rien.

Rien n'est mémorisé : un animateur qui quitte la section perd l'accès à la requête suivante, sans
que personne ait à révoquer quoi que ce soit. Un évènement d'une autre section et un évènement qui
n'existe pas répondent **la même chose** — la page 404 du site — pour qu'aucun visiteur ne puisse
cartographier les identifiants qui existent.

**La famille ne voit rien** de ce que le staff pointe ou écrit, jamais : ni sur la page de l'animé,
ni ailleurs. C'est un jugement du staff, il reste au staff — même régime que les notes de membre
(§4.2). Ce que la famille signale elle-même est une autre donnée, rangée à part (§43.8).

### 43.4 Le commentaire est une donnée personnelle sur un mineur

« Malade », « chez son père ce week-end » : du texte libre écrit par le staff au sujet d'un enfant.
Il est stocké en `BLOB` chiffré et déchiffré dans le Repository uniquement, jamais journalisé, jamais
repris dans un message d'erreur. La conservation suit l'année scoute et est déclarée sur la page RGPD.

Une demande d'effacement retire les commentaires et laisse les états : qu'un animé ait été là un
samedi n'est ni un récit ni un jugement — c'est ce qui était écrit à côté qui l'était.
`PresenceRepository::eraseComments()` fait exactement cela, **et aucun écran ne l'appelle encore** :
les deux effacements câblés sont ceux qui suffisent au cas ordinaire — la fiche du membre qui part
emporte les lignes (`ON DELETE CASCADE`), l'évènement supprimé emporte sa feuille. L'effacement
partiel, lui, relève des demandes traitées par l'unité (page RGPD §7) ; lui donner un bouton est un
chantier à soi, pas un coin du module qui l'a introduit.

**Le commentaire est borné côté serveur** à 500 caractères (`MAX_COMMENT_LENGTH`), le `maxlength` du
textarea n'étant qu'un confort : l'endpoint est du JSON, et au-delà de ~65 508 octets le chiffré ne
tient plus dans le `BLOB` — après quoi le déchiffrement échoue à *chaque* lecture ultérieure et
emporte la feuille, le registre, la page de l'animé et l'export de toute la section.

**Supprimer un évènement supprime sa feuille.** Aucune clé étrangère ne le fait — une table de module
ne contraint pas celle d'un autre (ARCHITECTURE.md §7.6) — donc le calendrier appelle
`Api\PresenceEventCleanupInterface` avant d'effacer la ligne de l'évènement. Sans cet appel, les états
et les commentaires chiffrés d'une soirée disparue resteraient en base : plus aucun écran n'y mène,
donc plus personne ne les relit ni ne les efface. Le code court de la feuille part avec eux ; la ligne
`short_urls` qu'il désignait, elle, reste, et redirige désormais vers une page qui refuse.

**L'état et le commentaire s'écrivent chacun dans sa colonne**, jamais dans la même requête. Deux
animateurs pointent la même liste en même temps : une écriture qui porterait les deux champs
remplacerait silencieusement ce que l'autre vient d'enregistrer. Chaque écriture est par ailleurs un
`upsert` en une instruction, pour que deux premiers appuis simultanés sur le même animé ne se
heurtent pas à l'index unique.

### 43.5 Le registre : trois questions, jamais une grille

**Une grille animés × évènements a été essayée puis abandonnée.** Elle montrait tout et n'apprenait
rien, et elle débordait de tout écran dès vingt-cinq animés sur trente réunions. Ce qui la remplace
est trois blocs répondant à trois questions distinctes — où en est la section, quelles dates ont
mobilisé, qui décroche — et il ne faut pas la réintroduire.

**Le geste du jour est en tête.** Un raccourci « Prochain évènement » ouvre la soirée à pointer avec
le nombre d'animés dont personne ne s'est encore occupé : la première soirée encore à venir, à
défaut la dernière passée qu'on n'a pas finie, et rien du tout quand il ne reste rien à faire. Un
animateur qui ouvre la page le samedi à 14 h veut pointer, pas consulter des moyennes annuelles.

**Une recherche unifiée, une seule.** Un champ cherche à la fois les évènements et les animés,
résultats groupés par nature : on tape ce qu'on a, on ne choisit pas un mode. La recherche se fait
côté serveur — les noms sont chiffrés au repos, il n'y a rien à filtrer dans le navigateur — via une
route JSON scopée à la section, revérifiée comme une page. **Le champ vide répond déjà** : les
évènements les plus récents et quelques animés. Un panneau vide au clic laisserait croire qu'il faut
connaître une syntaxe.

**Ce qui n'a pas été pointé n'est compté nulle part.** Une soirée que personne n'a ouverte a tous
ses animés « non renseigné », ce qui n'est pas une soirée à 0 % : c'est une soirée dont le site ne
sait rien. Elle est listée — pour être atteinte et remplie — et exclue du graphique, de la moyenne
et des taux individuels. La dessiner à zéro inventerait un effondrement de participation à partir
d'un samedi que quelqu'un a oublié de pointer. Le taux d'une soirée divise en revanche par
l'effectif **entier** de la section : un animé pour qui personne n'a répondu n'est pas un absent,
mais il n'est pas présent non plus.

**Le graphique porte une ligne de moyenne**, met en évidence la meilleure et la plus faible date, et
chaque barre mène à la feuille de sa date. Sans repère, un pourcentage isolé ne dit rien. La page
écrit à l'écran qu'une date basse s'explique souvent — un congé, la météo — et que le graphique la
montre sans l'interpréter.

**Le sélecteur de section est `partials/section_picker.html.twig`**, et comme le trombinoscope il ne
s'affiche que si plus d'une section est disponible : un animateur d'une seule section n'a rien à
choisir.

### 43.6 La page d'un animé, et l'export

**Un taux ne voyage jamais seul.** La page d'un animé affiche son taux annuel **à côté de la moyenne
de sa section** : vingt pour cent dans une section à quarante et vingt pour cent dans une section à
quatre-vingt-dix ne sont pas la même conversation. À quoi s'ajoutent l'évolution mois par mois — un
mois sans aucune soirée pointée n'y figure pas, pour la même raison qu'ailleurs — et l'historique
évènement par évènement **avec les commentaires**, qui est ce qu'on relit avant d'appeler une
famille et qui ne tenait pas dans un panneau dépliant.

La page montre les dix derniers évènements et le dit ; l'export porte l'année entière. Une soirée
que personne n'a pointée figure dans l'historique en « Non renseigné » plutôt que d'en être retirée :
un trou est un fait sur la section, et le masquer ferait lire une série de samedis oubliés comme une
série d'absences.

**La section d'un animé est résolue par intersection, jamais par consultation.** Le service énumère
les sections que le compte anime et cherche l'animé parmi les animés de chacune : un animé d'une
section que personne n'anime n'est trouvé nulle part, et il n'y a donc pas d'étape d'autorisation
séparée à oublier. La forme inverse — résoudre la section puis demander si elle est permise — est à
un refactoring de rendre la page avant d'avoir posé la question.

**L'export est une ligne par (animé, évènement)**, pas une colonne par évènement : trente réunions
feraient soixante colonnes une fois l'état et le commentaire portés, ce qu'aucun tableur ne trie ni
ne filtre. Le format long est celui qu'un filtre, un tri et un tableau croisé comprennent tous les
trois. Il passe par `Core\Export\TabularSpreadsheet`, la brique du site pour le domaine propre d'un
module — `Core\Member\Export\MemberExportService` possède les colonnes **membre** canoniques et son
propre docblock refuse de les élargir aux données d'un module. La garantie qui comptait est la même
des deux côtés : chaque cellule est écrite avec un type chaîne explicite, donc un commentaire
commençant par `=`, `+`, `-` ou `@` ne devient jamais une formule vivante à l'ouverture
(`SECURITY.md` §23).

**L'export est journalisé avec des compteurs seulement** — nombre d'animés, d'évènements, de lignes,
de commentaires — jamais un nom : le fichier emporte des noms et des commentaires sur des mineurs,
et une entrée de journal qui les nommerait mettrait dans le journal exactement ce que le journal ne
doit pas contenir. L'écran dit que le fichier quitte alors les protections du site.

### 43.7 Le lien dans l'agenda de l'animateur

Le flux ICS **personnel** d'un animateur porte, sous la description de chaque évènement de sa
section, une ligne « Prendre les présences : … ». Le motif est celui du module `retro`
(`Modules\Retro\Api\RetroEventLinkLookupInterface`), repris à l'identique parce qu'il vise le même
consommateur : `presences` publie son interface dans son propre `Api`, le flux personnel la prend en
dépendance nullable, et le composition root la câble quand le module est actif. Le cycle
(`presences` lit `calendar`, `calendar` lit `presences`) est cassé par un registre mutable
appartenant au calendrier, comme celui de `retro` à côté.

**Le lien est résolu à chaque lecture, pour le lecteur.** Le docblock de `PersonalFeedService` est
catégorique : « un gestionnaire qui a perdu son droit hier doit cesser de voir le détail
aujourd'hui, et un jeton qui se souviendrait de ses anciens droits serait une fuite permanente ». Un
animateur qui quitte la section cesse donc de voir le lien au rafraîchissement suivant de son
agenda, sans rien à révoquer. Le lien n'existe **que** dans ce flux : ni dans celui de l'unité, ni
dans celui d'un calendrier, qui n'ont aucun lecteur identifié à qualifier.

**Le lien est court, et créé une fois par évènement.** `Core\Url\ShortUrlService::createShortUrl()`
rend **le code, pas l'URL** — son commentaire précise qu'il n'a « aucune notion de schéma ni d'hôte »
— donc l'appelant compose l'adresse à partir de `base_url` ; sans `base_url` configuré il n'y a pas
d'adresse à composer et le lien n'est pas proposé, plutôt qu'émis relatif dans un fichier ICS où il
ne résoudrait rien. Le code est mémorisé dans `presences_event_links` et réutilisé : un agenda se
rafraîchit toutes les quelques heures, et un code par lecture remplirait la table tout en changeant
le lien à chaque synchronisation. L'index unique sur (évènement, sorte de lien) arbitre la course
entre deux agendas rafraîchis à la même seconde : la feuille du staff et la page des familles ont
chacune leur code (§43.8).

**Le lien court n'est pas une protection.** `/s/{code}` est une route publique : elle abrège, elle ne
défend rien. C'est la page de présences qui refuse un visiteur qui n'anime pas la section — un
contrôle nécessaire de toute façon, un lien pouvant être transféré. Deux barrières indépendantes,
dont aucune ne repose sur le secret du code.

### 43.8 Ce que la famille signale (#1713)

Une famille prévient d'une absence de son enfant à une réunion de sa section, et peut laisser un mot
au staff. La feuille de route et ses décisions D1–D16 sont dans
`docs/chantiers/CHANTIER-presences-absences-familles.md` ; l'architecture, dans ARCHITECTURE.md §8.130.

**La page « Absences »** (`/presences/absences`, Espace membres › Activités) n'apparaît que pour un
compte lié à au moins un animé. Elle montre les deux prochaines réunions de chaque enfant, regroupées
par réunion ; une recherche trouve les suivantes par réunion, par enfant ou par section. L'interrupteur
« Absent (excusé) » et le mot s'enregistrent seuls, comme la feuille du staff. Les enfants sont ceux
que la feuille propose (animés d'une section à l'année effective), recalculés à chaque requête.

**Les délais sont ceux du serveur**, réglés dans Configuration › Paramètres : excuser jusqu'à X heures
avant le début (limite activée par défaut, 24 h) ; retirer une excuse jusqu'au début, toujours ; le
mot jusqu'à la fin de la réunion ; ensuite, lecture seule. Passé le délai pour excuser, avant le
début, la page d'une famille qui n'a pas excusé donne l'adresse e-mail de la section si elle est
configurée, sinon demande de prévenir le staff de la section ; une famille qui a déjà excusé lit
qu'elle peut encore retirer l'excuse. Une fois la réunion commencée, plus d'adresse : la page dit que
l'excuse ne peut plus changer. Jamais le téléphone d'un animateur.

**Deux données, jamais mêlées.** L'excuse et le mot de la famille sont stockés à part de l'état et du
commentaire du staff, chacun avec son auteur et sa date. Le mot est chiffré, comme le commentaire du
staff. La famille ne voit jamais ce que pointe le staff ; le staff de la section et le Staff d'unité
voient ce que dit la famille, sur la feuille, la page de l'animé et l'export (colonne « Mot de la
famille », distincte du commentaire).

**L'état compté.** Un animé que le staff n'a pas pointé mais que sa famille a excusé compte comme
« Excusé » partout — compteurs, page de l'animé, registre, export — avec le badge « Excusé par la
famille » et le bouton « Excusé » en pointillé. Le pointage du staff l'emporte toujours, sans effacer
l'excuse : la ligne rappelle qui l'avait excusé et quand. Une soirée que seules les familles ont
renseignée n'est pas une soirée pointée : le raccourci « Pointer » la propose encore.

**Le lien dans l'agenda d'un parent.** Le flux ICS personnel d'un parent porte, sous chaque réunion
d'une section où il a un enfant et tant qu'elle n'est pas finie, une ligne « Prévenir d'une absence :
… » qui ouvre la page déjà filtrée sur cette réunion. Un parent qui anime aussi la section a les deux
lignes. Comme celui de la feuille (§43.7), le lien court ne protège rien : la page vérifie la
connexion et les droits.

**Un changement tardif prévient le staff.** Une excuse, un retrait ou un mot fait
`family_late_change_notify_hours` heures ou moins avant le début, ou pendant la réunion (24 h par
défaut, 0 : jamais), envoie « Absence signalée par une famille » aux animateurs de la section qui ont
un compte actif — jamais le texte du mot. Le changement est enregistré dans tous les cas ; la page ne
le dit à la famille par un toast, « Changement tardif : le staff de la section est notifié. », que si
quelqu'un a effectivement été prévenu (pas quand aucun animateur n'a de compte actif, ni quand l'envoi
a échoué).

## 44. Documents officiels — autorisation parentale et fiche santé (module official_documents)

Un parent ouvre la page de son enfant, télécharge le formulaire officiel de la fédération **déjà
rempli avec ce que le site sait**, l'imprime, le signe, et le remet à l'animateur. C'est tout : il
n'y a pas de signature électronique, pas de renvoi du document signé au site, pas de tableau de bord
pour le staff.

Le module n'est **pas activé par défaut**. Une donnée de santé ne doit exister sur une installation
que si quelqu'un l'a décidé, et un module jamais activé n'a jamais écrit une ligne dans sa table.
La table elle-même existe partout : `Core\Database\SchemaFiles::all()` migre le `schema.sql` de
chaque module, activé ou non, précisément pour qu'aucun DDL ne tourne au moment où quelqu'un clique
sur « activer » (ARCHITECTURE.md §7.3). Ce qui est garanti par la non-activation, c'est donc
l'absence de données, jamais l'absence de table. Le prix est assumé et se dit : module désactivé,
il n'y a plus d'autorisation parentale non plus.

### 44.1 Seule la version signée sur papier a une valeur

C'est le principe qui gouverne le module entier, et il s'énonce en une phrase : **la seule version
qui a une valeur légale est celle signée par les parents, sur papier.** Ce que le site enregistre
n'est qu'un brouillon de pré-remplissage. Il s'ensuit trois interdits, pas trois préférences :

- **Aucune vue staff sur ces données, jamais.** Ni maintenant, ni par extension future. Un animateur
  qui lirait la version du site lirait une version non signée, donc sans valeur — et croirait
  savoir.
- **Auto-service strict**, au sens d'ARCHITECTURE.md §8.27 : chaque action revérifie que le compte
  demandeur est lié au membre, quel que soit son rôle. Aucun contournement chef ou administrateur.
- L'avertissement « un document non signé n'a aucune valeur » s'affiche **sur la page web**, jamais
  sur le PDF : on n'écrit rien sur un document officiel qui n'en fasse pas partie.

### 44.2 Deux formulaires de la fédération, et deux seulement

Du « Pack admin membre » de la fédération, le module reprend l'**autorisation parentale** (une page,
aucun champ de formulaire) et la **fiche santé** (deux pages, soixante champs). Sont hors périmètre
la fiche d'inscription, la prescription médicale et les deux autorisations de publication de photos.

**Il n'existe pas deux autorisations parentales.** Un seul formulaire couvre n'importe quelle
période, via « du …/…/… au …/…/… » ; la distinction résidentiel / non résidentiel ne se traduit donc
que par la plage de dates choisie.

### 44.3 Les gabarits sont committés, convertis une fois par un mainteneur

Le PDF officiel est importé comme fond et le texte est écrit par-dessus, à des coordonnées fixes en
millimètres. `setasign/fpdi` ne lit, dans sa version libre, que les tables de références croisées
classiques — soit les PDF jusqu'à la version 1.4 — alors que les fichiers de la fédération sont en
1.7, la fiche santé avec flux d'objets.

La conversion se fait donc **une fois, sur un poste de développement**, et c'est le résultat qui est
committé sous `modules/official_documents/templates/`. **Aucun code serveur ne convertit quoi que ce
soit** : `qpdf` n'est pas une dépendance du projet et n'existe pas sur un hébergement mutualisé.

La procédure complète — convertir, laisser échouer le test qui épingle les empreintes, recaler les
coordonnées en regardant le PDF produit, puis seulement mettre à jour la constante — vit à deux
endroits, et aux deux : dans le `README.md` de ce dossier, et dans le message d'échec du test qui
épingle les SHA-256 des gabarits. Une procédure qui ne vit que dans un fichier que personne n'ouvre
est une procédure perdue.

### 44.4 L'accès : le lien compte ↔ membre, jamais le rôle

Les deux routes de l'autorisation parentale sont déclarées `role_min: identified`, et ce `role_min`
n'est **jamais** la protection réelle : il dit seulement que quelqu'un est connecté. Ce qui décide
est le lien entre le compte et **ce** membre-ci, revérifié dans le contrôleur à chaque action —
`MemberService::canAccess($email, $memberYearId, 'identified')`.

Le littéral `'identified'` à la place du rôle réel de l'appelant est ce qui rend la règle stricte :
la branche « chef ou administrateur » de cette méthode ne peut alors jamais répondre oui. Un chef
d'unité connecté comme chef se voit poser exactement la même question que n'importe qui. Le seul
chemin par lequel du staff atteint l'écran reste la **substitution temporaire de membre**
(ARCHITECTURE.md §8.42), que `canAccess()` honore précisément pour qu'un administrateur puisse agir
pour quelqu'un, et qui s'affiche à l'écran tant qu'elle dure.

Les deux routes portent `menu: "espace_animes"` et `label: ""` : elles n'apparaissent dans aucun
menu, on y arrive depuis la page du membre. Le modèle est
`Modules\MassMail\Controller\MemberEmailController`, qui déclare déjà une sous-page de cette page.

| Route | `role_min` | Gardée aussi par |
|---|---|---|
| `GET /members/{id}/autorisation-parentale` | `identified` | lien compte ↔ membre |
| `POST /members/{id}/autorisation-parentale` | `identified` | lien compte ↔ membre |

Le téléchargement est un **POST**, et ce n'est pas une formalité : ce que le parent saisit est son
propre nom et le lieu où il signe, et une chaîne de requête est ce que gardent un journal de proxy,
un historique de navigateur et un en-tête `Referer`. La réponse porte `Cache-Control: private,
no-store` — un document qui nomme une famille n'est pas quelque chose qu'un cache partagé conserve.

### 44.5 L'écran de génération

Un formulaire court : **nom du signataire** (pré-rempli avec le prénom et le nom du compte connecté,
obligatoires depuis §2.4, et modifiable), **qualité** — père, mère, tuteur ou répondant, une seule —,
**dates de début et de fin**, **lieu** (pré-rempli avec la ville du membre, libre parce que la
personne qui signe peut fort bien être ailleurs ce jour-là), et une case **activité à l'étranger**.

Un refus — une valeur manquante, une valeur trop longue — **réaffiche l'écran avec ce qui était
saisi**, jamais une redirection : une redirection perd tout ce que le parent venait de remplir, et
ce formulaire est exactement le genre que personne ne veut retaper.

Aucun jargon interne sur cet écran : il s'adresse à des parents. Ni « Desk », ni « année de
membre », ni un nom de champ technique quelconque.

### 44.6 Le sélecteur d'événements ne parle qu'au navigateur

Le sélecteur propose les événements de la section du membre **en cours ou à venir** dans l'année qui
vient et qui **couvrent au moins une nuit** (`endDate > startDate`) — c'est ce à quoi sert une
autorisation parentale, et un samedi après-midi ordinaire n'en demande aucune. Il lit
`Modules\Calendar\Api\CalendarEventLookupInterface::findEventsInWindow()`, et non
`SectionEventLookupInterface` : la seconde replie les calendriers supplémentaires à côté de celui de
la section, si bien qu'un camp d'unité porté par un calendrier non sectionnel serait proposé par
l'une et invisible à l'autre.

**Le serveur ne reçoit jamais qu'une date de début et une date de fin**, jamais un identifiant
d'événement : le `<select>` n'a pas d'attribut `name` et ne fait que remplir les deux champs de date
dans le navigateur. Il n'y a donc rien à re-résoudre côté serveur, et aucune confiance accordée au
client sur un identifiant.

Dépendance optionnelle au sens d'ARCHITECTURE.md §7.5 : module `calendar` absent ou désactivé, le
sélecteur disparaît et les deux champs de date restent. Le module `camps` n'est pas consommé — c'est
un référentiel de lieux et d'historique, pas la source des dates d'une activité à venir.

### 44.7 Ce qui est écrit sur le formulaire, et ce qui est biffé

| Emplacement du formulaire | Source |
|---|---|
| Animateur responsable : prénom, nom | responsable de section, via `Core\Module\SectionResponsableProvider` |
| Animateur responsable : adresse complète | `MemberService::findProfileByMemberAndYear()` — `hydrateMemberProfile()` ne charge pas les adresses (ARCHITECTURE.md §8.22) |
| Je soussigné(e) | saisie |
| père / mère / tuteur / répondant | les trois non retenues **barrées d'un trait** |
| autorise (prénom, nom) | le membre, par son **nom légal** et jamais son totem |
| Baladins / Louveteaux / Éclaireurs / Pionniers | les non concernées **barrées d'un trait** |
| de l'unité | le nom du site, précédé du code de l'unité quand le paramètre `official_documents_unit_code` est rempli |
| du … au … | saisie |
| Fait à … le … | lieu saisi, date du jour |

Les deux lignes « Signature représentant·e légal·e 1 » et « 2 » restent **vides** : le formulaire
prévoit deux signatures pour un seul « Je soussigné(e) », et signer est tout l'intérêt de l'imprimer.

**Le nom légal, jamais le totem** : la personne que cherchent une assurance ou un hôpital n'est
jamais « Akéla ».

**Une branche peut n'être aucune des quatre imprimées** — Staff d'U, Iama, Route, ou une branche
qu'une unité a inventée. Dans ce cas **rien n'est barré** : barrer les quatre dirait « aucune de
celles-ci » sur un formulaire dont la phrase a besoin que l'une d'elles tienne. La branche est lue
par `Core\Import\AgeBranchRepository::canonicalSortOrder()`, ce qui fait de « Éclaireurs »,
« eclaireurs » et « Éclaireurs (mixte) » une seule et même réponse.

**La note (1) du formulaire** — la phrase sur la sortie du territoire belge — est **barrée par
défaut**, sur ses deux lignes imprimées : une activité en Belgique est le cas ordinaire. La case
« activité à l'étranger » la laisse tenir.

**Le code de l'unité est un paramètre du module**, `official_documents_unit_code`, et non une donnée
dérivée : rien de ce que le site importe ne le porte. La colonne `member_years.unit_code` est la
« Fonction au sein de l'unité » du fichier de la fédération — une fonction, pas une unité. Laissé
vide, seul le nom du site est écrit.

### 44.8 Le calage des coordonnées vit dans un seul fichier

`Modules\OfficialDocuments\Pdf\ParentalAuthorizationLayout` est la **carte unique** du document :
chaque champ y est une position en millimètres et une largeur disponible, chaque mention à biffer un
segment. Rien de tout cela n'est dispersé dans le service, ce qui fait d'une nouvelle version du
formulaire un changement de coordonnées et non une réécriture.

`scripts/pdf-template-grid.php` est l'utilitaire de développement qui produit le gabarit avec une
grille millimétrée en surimpression, pour placer ces champs. Le `README.md` du dossier des gabarits
le désigne par ce nom exact : s'il change de nom, ce README change dans la même PR.

Un test vérifie que chaque champ déclaré tient dans les limites de la page et qu'aucun nom attendu
ne manque — un champ déplacé hors de la feuille est invisible sur le PDF produit, et donc exactement
le genre d'erreur qu'on ne voit pas en relisant une carte de coordonnées.

**Une valeur trop longue pour sa ligne est d'abord réduite en corps** ; si elle ne tient toujours pas
au plus petit corps admis, **ce qui tient est écrit et le reste est signalé — jamais dessiné
au-delà de la ligne**. Une valeur débordante imprimée en entier passe par-dessus ce que le
formulaire imprime à côté : sur la fiche santé, une remarque de quatre-vingts caractères dans la
colonne gauche du tableau des contacts d'urgence traverse le cadre et la cellule du contact 2, et les
deux personnes qu'un secouriste appellerait se surimpriment. Couper n'est acceptable que parce que
ce n'est jamais silencieux — voir ci-dessous.

Ce qui arrive ensuite dépend ensuite de **qui peut y faire quelque chose**.

- Une valeur que le parent a tapée — son nom, les dates, le lieu — **réaffiche l'écran** avec ce qui
  était saisi : il peut la raccourcir, et vaut mieux l'apprendre là que sur le papier.
- Une valeur que le site fournit — le nom du membre, l'adresse du responsable, la ligne d'unité —
  **ne bloque rien** : le document part quand même. Le parent ne peut pas raccourcir l'adresse de
  quelqu'un d'autre, et lui demander de le faire mettrait son autorisation hors d'atteinte pour de
  bon. La valeur est écrite de toute façon, serrée, donc il reçoit un formulaire correct avec une
  ligne à l'étroit — ce qu'un chef corrige ensuite dans les réglages du module ou dans le fichier de
  la fédération.

**Rien n'est écrit sur disque** : le PDF sort en mémoire. Sur un hébergement mutualisé, un fichier
temporaire est un fichier que le processus de quelqu'un d'autre peut lire.

### 44.9 La fiche santé : une ligne par membre, remplacée sur place

`official_documents_health_sheets` : `member_id` unique en `ON DELETE CASCADE`, un `content_encrypted`
MEDIUMBLOB, `last_used_at`, `created_at`, `updated_at`, et le consentement à la conservation
`consent_given_at` / `consent_given_by` (§44.21).

**Un seul BLOB chiffré portant un document JSON**, et non une colonne par champ. Ce contenu n'est
jamais cherché, jamais filtré, jamais trié : il est lu pour un membre à la fois, par son propre
foyer. Des colonnes n'achèteraient rien et coûteraient une migration chaque fois que la fédération
déplace une ligne de son formulaire. Même raisonnement qu'`entity_changes` et que
`mail_deferred_messages.payload_encrypted`. **Chiffrement et déchiffrement dans le Repository
uniquement.**

**Pas de `scout_year_id`** — l'exception qu'`AGENTS.md` § Database autorise pour cette forme : la
fiche décrit une personne telle qu'elle est aujourd'hui, elle est remplacée sur place, et sa
fraîcheur est portée par `last_used_at`. Clé sur `members.id` comme `member_notes` : les allergies
d'un enfant ne recommencent pas chaque septembre.

`last_used_at` bouge à l'enregistrement **et** à la génération du document (IT-04) : produire la
fiche est une famille qui s'en sert, donc cela repousse la purge autant que la retaper.

### 44.10 L'écran de la fiche santé

Les rubriques suivent le formulaire officiel dans son ordre : identité (en lecture seule), deux
personnes à contacter en cas d'urgence, médecin traitant, puis la santé — taille, poids,
participation, niveau de natation, les douze cases d'affections, maladies et opérations, tétanos,
allergies, régime alimentaire, médicaments. **Les libellés sont ceux du PDF « Fiche santé individuelle,
Les Scouts ASBL, version 2026 », mot pour mot** (seuls les espaces et retours à la ligne de mise en
page sont regroupés) : « La personne est-elle allergique (aliments, médicaments, etc.) ? », « Si oui,
lesquels ? », « Quelles sont les conséquences ? », « La personne prend-elle un traitement ? »… Un
libellé raccourci retire une explication utile à celui qui remplit.

**Trois questions sont des choix explicites** — Non précisé / Oui / Non — et non plus des textes
dont la présence déciderait de la réponse : allergies, médicaments et régime alimentaire (§44.15).
Les précisions qui en dépendent (« Si oui, lesquels ? », les conséquences, le traitement, « Si oui,
lequel ? ») ne s'affichent que pour OUI, par `public/assets/js/health-sheet.js` ; sans JavaScript tout
reste visible. **Masquer n'efface jamais** : OUI → NON → OUI retrouve le texte, et un texte masqué est
tout de même envoyé — c'est le serveur qui décide de l'export d'après les choix enregistrés, jamais le
navigateur. « Est-elle autonome dans la prise de ces médicaments ? » n'est posée que si le traitement
vaut OUI. « Précisez : » sous la participation et « Date du dernier rappel : » restent saisissables
après NON : ils expliquent une restriction ou datent un rappel.

**L'identité est montrée telle que le PDF l'imprimera** : dix lignes (« Nom : », « Prénom : », « Date
de naissance : », « Rue : », « N° : », « Bte : », « Code postal : », « Localité : », « Tél. / GSM : »,
« Email : ») lues par `HealthSheetFilling::identity()`, c'est-à-dire de la même source que le document —
le nom civil et non le totem, la première adresse qui porte une rue, le mobile avant le fixe.

**Un seul formulaire découpé en sections repliables**, jamais plusieurs pages : une famille qui en
remplit la moitié et enregistre ne doit rien perdre.

**Tout est facultatif et une fiche vide est un état valide.** Il n'y a donc aucune validation qui
puisse échouer — et par conséquent aucun message d'erreur susceptible de renvoyer une valeur de
santé. Ce n'est pas une simplification : c'est ce qui rend la règle de §44.12 tenable.

L'identité n'est ni stockée ni modifiable ici : elle vient de l'inscription à la fédération. L'écran
le dit avec le chemin de correction — « prévenez votre animateur » — et **sans jamais écrire le mot
« Desk »**, qu'un parent ne connaît pas.

**« Tout effacer »** vide l'enregistrement, derrière une simple boîte de dialogue (`data-confirm`,
jamais un gestionnaire en ligne, qui serait mort sous la CSP). Pas le mot-clé à retaper de la page
Maintenance : celui-ci protège une installation entière, pas les données de quelqu'un sur lui-même.
Le bouton vit dans un **formulaire séparé** de celui qui enregistre, pour qu'une touche Entrée
égarée ne soit pas à un geste de la destruction.

### 44.11 Aucune donnée de santé hors de la fiche

Ni dans le journal, ni dans un message d'erreur, ni dans une exception, ni dans un paquet de
support.

Un enregistrement ordinaire **n'est pas journalisé du tout** : la seule chose intéressante à en dire
serait ce qui a changé, c'est-à-dire exactement ce qui ne doit pas être écrit. « Tout effacer » l'est
— détruire des données sans pouvoir dire *que* c'est arrivé empêcherait de répondre à une famille
demandant pourquoi sa fiche a disparu — mais avec **l'identifiant numérique du membre et rien
d'autre** : pas un nom de rubrique, pas un décompte de champs remplis. Le consentement à la conservation
(`health_sheet_consent_given`, §44.21) l'est de la même façon, avec en plus le compte qui l'a donné.

Violer cette règle ne produit aucun symptôme : rien ne devient rouge, le journal se met simplement à
contenir ce qu'il ne devrait pas. Elle est donc tenue par un test qui lit chaque argument dont
l'entrée est construite, en tirant la liste des champs du value object plutôt qu'en la retapant.

### 44.12 Ce que la page RGPD en dit

Le module a sa sous-section en 2.4 de la politique de confidentialité, et sa règle dans le prompt de
régénération (`Core\View\RgpdContentService::buildSystemPrompt()`), parce qu'il écrit des données
personnelles — le nom du membre, le nom et l'adresse du responsable de section, le nom du parent qui
signe — et, depuis la fiche santé, parce qu'il en **conserve**.

Les faits y sont tenus par un test plutôt que par la bonne volonté : **seule la version signée
compte**, **aucune vue staff et aucun contournement chef**, **aucun sous-traitant ni appel à une
IA** ; côté autorisation parentale **rien de ce que le parent tape n'est enregistré**, et côté fiche
santé **elle est conservée, chiffrée au repos, effaçable d'un bouton, et invisible à toute l'unité** — et
sa base légale est le **consentement explicite** de la personne qui l'enregistre (§44.21), non l'intérêt légitime.

Ce test a déjà servi une fois : la notice disait « rien de ce que le parent tape n'est enregistré »
du module entier, ce qui était vrai de la seule autorisation parentale et que la table de la fiche
santé a rendu faux. Il est passé au rouge le jour où cette table est arrivée, et c'est ce qui a
forcé la phrase à être corrigée plutôt que laissée en promesse que le site ne tient plus. **Une
notice qui ne décrirait que la moitié ne conservant rien serait pire que pas de notice du tout** :
une famille la lirait et conclurait que le site ne détient aucune donnée de santé sur son enfant.

### 44.13 Le bloc sur la page du membre

La page d'un membre gagne un bloc « Documents officiels », placé avant « Documents privés », qui
porte le lien vers chaque formulaire et l'avertissement de §44.1. Il n'est rendu que pour **le
membre lui-même** — pas pour un staff qui consulte la fiche, quelle que soit la portée de ce qu'il a
le droit de voir par ailleurs.

Le bloc arrive par `Modules\OfficialDocuments\Api\MemberOfficialDocumentsProvider`, une dépendance
optionnelle de `Core\Member\MemberPageService` : module absent ou désactivé, le bloc n'existe pas et
la page est celle d'avant.


### 44.14 La fiche santé imprimée : deux pages et une soixantaine d'emplacements

`POST /members/{id}/fiche-sante/pdf`, gardée par le même lien compte ↔ membre que le reste du module
(§44.4). Un POST et non un lien : tout sur ce document est la santé d'un enfant, et une URL est ce
que gardent un journal de proxy, un historique de navigateur et un en-tête `Referer`.

Le même moteur qu'§44.7 : le formulaire de la fédération importé en fond, les valeurs écrites
par-dessus, **rien sur disque**. `Modules\OfficialDocuments\Pdf\HealthSheetLayout` en est la carte
unique, sur les **deux pages** du document — une page est une propriété de chaque emplacement, et le
formulaire lui-même fait courir « maladies importantes ou opérations subies » d'une page à l'autre.

**Les coordonnées sont mesurées sur le gabarit aplati par FPDI, pas à l'œil.** Le gabarit est rendu à
300 dpi après import, et chaque ligne pointillée est trouvée en classant les colonnes de pixels : de
l'encre au-dessus de la ligne de base est un libellé imprimé, de l'encre seulement là où vit un point
est une ligne à remplir. Aplatir d'abord n'est pas un détail : une case qui se serait révélée être un
champ de formulaire plutôt qu'un dessin aurait disparu à l'import, et chaque croix serait tombée sur
du papier blanc. Elles sont dessinées — vérifié, pas supposé.

Un test relit ces lignes dans le gabarit lui-même et vérifie que chaque emplacement tombe sur l'une
d'elles. Un formulaire republié avec une marge déplacée de trois millimètres rend le test rouge, là
où un document produit resterait plausible et faux sur chaque exemplaire imprimé.

### 44.15 Ce que le site répond, et ce qu'il ne répond pas à la place de la famille

Le formulaire imprime huit paires de cases OUI/NON. **Une croix n'est mise que là où la famille a
répondu, et aucun texte ne décide d'une réponse.** Une question laissée de côté laisse les deux cases
vides — « on ne sait pas », ce qui est vrai et qu'un humain lit correctement. Cocher NON sur une
question « allergique ? » vide serait le site affirmant à un secouriste qu'un enfant n'a pas d'allergie,
sur la foi d'un formulaire web que personne n'a rempli.

« Allergique ? » et « prend-elle un traitement ? » ont chacune leur choix (`allergic`, `takes_treatment`)
et sont cochées **comme la famille a répondu, NON compris** : le site a longtemps coché OUI dès qu'une
zone de texte était non vide, donc « Aucune » ou « Aucun » écrit sous les allergies cochait OUI — le
contraire de ce que le parent voulait dire. Le régime alimentaire a le même choix (`follows_diet`) à
l'écran, mais **aucune case n'est ajoutée au document officiel**. Les cases d'autonomie ne sont écrites
que si le traitement vaut OUI, et jamais cochées NON d'office.

**Ce que les zones qui dépendent d'un choix impriment** est décidé à un seul endroit,
`HealthSheetFilling::paragraphs()`, pour que l'avertissement de dépassement (§44.16) — qui lit ce qui est
réellement exporté — et le téléchargement ne puissent pas diverger : OUI imprime ce que la famille a écrit
(rien si elle n'a rien écrit : on n'invente aucun texte, et un brouillon partiel reste enregistrable),
**NON imprime « Sans objet » une seule fois dans chaque zone** (les deux des allergies, le traitement, le
régime), un choix non précisé n'imprime rien, quel que soit le contenu des zones. « Sans objet » est
calculé à la génération du PDF et **jamais enregistré** : ce que la famille avait saisi reste dans le
document chiffré, caché derrière le NON. Il n'y a ni migration ni reprise des anciennes fiches : un texte
d'allergie saisi avec le choix « non précisé » n'est plus exporté, et c'est voulu. Une liste d'affections
laissée vide n'est pas un NON à chacune : rien n'en est déduit.

Ce qui suppose des vocabulaires fermés côté saisie : les questions OUI/NON (participation, tétanos,
allergies, médicaments, régime, autonomie) et le niveau de natation sont des listes de choix et non du
texte libre. Une réponse « oui sauf la natation » ne cocherait aucune case imprimée.

**Une liste déroulante réaffiche toujours la réponse enregistrée.** Le partial `form_field` d'un `<select>`
ne lit que le `selected` de chaque option et ignore `value` : la fiche rouvrait donc chaque choix sur « Non
précisé », ce qui ressemblait à une perte de données et effaçait la réponse à l'enregistrement suivant. La
page marque l'option enregistrée elle-même.

### 44.16 Le texte libre déborde, et l'écran le dit avant l'impression

Le formulaire réserve deux ou trois lignes pointillées aux allergies, aux traitements et aux
informations utiles. Ce qu'un parent y écrit est découpé sur les lignes disponibles, aux coupures de
mots, **chaque ligne mesurée à sa propre largeur** — celle de « Mentionnez toute information utile »
fait onze millimètres.

Ce qui ne tient pas **n'est jamais tronqué en silence** : la page web nomme les réponses concernées,
sous le libellé que le parent a devant les yeux et non sous le nom d'une ligne du gabarit. Ces
libellés vivent dans `Value\HealthSheet::LABELS`, à côté des clés qu'ils nomment, et un test tient
les deux listes ensemble : une réponse sans libellé sortirait telle quelle sur la page, en anglais,
devant une famille.

La « Remarque » de chaque contact d'urgence suit ce chemin-là comme les autres : c'est une zone de
texte à l'écran, donc du texte libre, et la traiter comme une valeur d'une seule ligne la faisait
sortir de sa colonne. Le
document reste téléchargeable — ce qui tient est écrit, et une famille dont la liste d'allergies est
longue a besoin de son formulaire ; c'est elle qui sait ce qu'elle peut raccourcir, ou choisir d'y
joindre une feuille.

Comme en §44.8, un débordement sur une valeur que **le site** fournit (la rue du membre, son adresse
e-mail) ne dit rien au parent : il ne peut pas la raccourcir, elle est écrite serrée, et c'est un chef
qui la corrige à la source.

### 44.17 Imprimer, c'est utiliser la fiche

La génération touche `last_used_at`, exactement comme un enregistrement. Une famille qui retélécharge
son formulaire chaque septembre sans rien y changer n'a pas abandonné sa fiche, et la purge de
conservation lit cette date-là.

Rien n'est enregistré par un téléchargement : le document est dessiné à partir de ce qui est en base,
donc une saisie non enregistrée n'apparaît pas dessus. L'écran le dit sous le bouton.

### 44.18 Rien n'est ajouté au document de la fédération

Le pied de la page 2 porte déjà les mentions RGPD de la fédération, y compris la durée de
conservation et la destruction après le séjour. **Le site n'écrit rien de plus** : l'avertissement de
§44.1 vit sur la page web, jamais sur le papier. On ne complète pas un document officiel avec ce qui
n'en fait pas partie. Les seules écritures du site sont les valeurs que la famille ou l'inscription
fournissent, les croix de la famille — et « Sans objet », que l'écran ne stocke jamais (§44.15).

Les consignes du papier — les deux emplacements « Insérez ici une vignette de mutuelle », la prescription
médicale qui doit accompagner tout médicament, la trousse de secours, les deux signatures (dont celle de la
personne concernée dès 13 ans) et le texte d'accord qui les accompagne — sont **expliquées** dans un court
bloc sous « Télécharger la fiche à imprimer ». Ce sont des explications du document à compléter et à signer :
elles ne créent ni case de consentement ni signature électronique, et ne remplacent pas les mentions propres
au site sur l'accès, le chiffrement et la conservation (§44.11, §44.19).

### 44.19 La conservation : dix-huit mois sans usage, puis l'oubli

`Modules\OfficialDocuments\Task\PurgeHealthSheetsHandler`, quotidienne, auto-replanifiée sur le patron de
`Core\Notification\Task\PurgeNotificationsHandler`. Elle efface toute fiche dont `last_used_at` remonte à plus de
`official_documents_health_sheet_retention_months` — réglage du module, **défaut 18 mois**, donc réinitialisable par
« Paramètres par défaut » comme le reste.

**Ce que « usage » veut dire est toute la conception.** Le compteur repart sur une mise à jour **et** sur la génération
d'un document (§44.17). Retélécharger le formulaire de septembre dernier sans rien changer n'est pas un geste passif :
le parent a ouvert la page, vu les valeurs et décidé de les imprimer. Traiter cela comme un abandon effacerait, une
fois par an et en silence, des données encore utilisées.

**Purge silencieuse**, comme le chantier le décide : aucune notification, aucun avertissement préalable. L'inverse —
« votre fiche santé sera effacée dans un mois » — ferait voyager une information médicale dans une boîte aux lettres
que le site ne maîtrise pas, pour éviter une suppression qu'il suffit d'ouvrir la page pour repousser.

**Rien n'est déchiffré pour en décider** : `last_used_at` est une colonne DATETIME indexée pour elle seule
(§44.9). Une purge qui aurait dû ouvrir soixante champs de données de santé pour lire une date serait le seul
traitement de cette installation à passer sur les réponses médicales de toutes les familles en une fois, à quatre
heures du matin, sans personne pour regarder.

**Chaque ligne est supprimée sous sa propre condition revérifiée.** Choisir les identifiants puis supprimer par
identifiant seul laisse une fenêtre : une famille qui enregistre sa fiche ou imprime son document entre les deux
requêtes voit ses données effacées quand même, et le journal enregistre alors une purge pour une fiche qui était en
usage à l'instant où elle est partie. L'effacement est définitif et la donnée n'est nulle part ailleurs. Le `DELETE`
porte donc `AND last_used_at < ?` et `rowCount()` dit ce qui est réellement parti.

Délibérément **pas** une transaction avec `SELECT … FOR UPDATE` : celle-ci tiendrait un verrou sur toutes les fiches
périmées le temps de la passe, et prendrait une portée transactionnelle que le dépôt ne possède pas — son appelant
peut déjà être dans une transaction, et PDO ne s'imbrique pas. La condition revérifiée donne la même garantie sans
rien verrouiller.

Les identifiants sont tout de même lus d'abord, et cette moitié-là compte aussi : supprimer sur la seule date
prendrait des lignes devenues périmées après la lecture, sans les nommer, et une suppression non journalisée est une
suppression dont aucune famille ne pourra jamais obtenir l'explication.

**Le journal porte l'identifiant du membre et rien d'autre** — même forme que « Tout effacer » (§44.11), et pour la
même raison : la purge ne doit pas écrire ce qu'elle existe pour détruire. Une passe qui n'efface rien n'écrit rien.

La tâche se replanifie **dans un `finally`** : une exécution qui a échoué ne doit pas être une règle de conservation
qui s'arrête pour de bon. Et sa **première occurrence est amorcée dans `public/index.php`** — déclarer un gestionnaire
dans `module.json` apprend au planificateur quelle classe traite quelle clé et n'enfile rien du tout, donc une tâche
auto-replanifiée que personne n'a jamais enfilée ne se replanifie jamais (ARCHITECTURE.md §8.49).

Le réglage est lu **avec l'identifiant du module**. `SettingService` range un réglage de module dans sa propre portée ;
le relire sans elle cherche `_core_::…`, ne trouve rien et répond la valeur par défaut, sans erreur nulle part. La clé
étant préfixée du nom du module, la méprise est facile — c'est exactement ce qui a désactivé silencieusement le code
d'unité de l'autorisation parentale (issue #433).

### 44.20 Ce que l'aide dit de la conservation — **Décidé**

Le formulaire de la fédération demande d'être complété au début de **chaque année scoute**. Les dix-huit mois du site
sont donc plus permissifs que ce qu'elle attend : une fiche de dix-sept mois se pré-remplira sans que rien ne signale
qu'elle a sauté une année.

Le site ne corrige pas cet écart — il n'a pas à imposer le calendrier de la fédération — mais **l'aide le dit**, et le
parent voit les valeurs à l'écran avant de produire le document. C'est là que se repère une taille qui n'est plus la
bonne ou un traitement terminé depuis.

### 44.21 Le consentement explicite à la conserver — **Décidé** (issue #1671)

La fiche santé conserve des données de santé : une catégorie particulière au sens de l'article 9 du RGPD,
dont le traitement est interdit sauf exception. Pour un site comme celui-ci, l'exception est le **consentement
explicite** de la personne (art. 9.2.a). L'intérêt légitime, que la page RGPD annonçait, est une base de
l'article 6 : il ne lève pas cette interdiction. Cette lecture vient d'une revue du code et non d'un juriste ;
elle est à faire confirmer, par la fédération par exemple.

**Une case, et non un changement de texte.** Tant qu'**aucune fiche n'existe**, l'écran porte, juste avant
« Enregistrer », une case **jamais cochée d'avance** : la personne accepte que le site conserve, chiffrées, les
informations saisies, pour pré-remplir la fiche de la fédération, jusqu'à N mois après leur dernier usage (le
réglage de l'unité, celui que la purge applique — §44.19) ; elle peut tout effacer à tout moment. Sans la case,
**rien n'est enregistré** : l'écran revient (422) avec ce qui a été tapé, le message dit pourquoi à l'endroit de
la case, et ne nomme aucune rubrique.

- **Qui consent.** Le compte qui enregistre — le parent ou le membre. Pas d'accord distinct pour le jeune de
  13 ans et plus.
- **La trace.** `consent_given_at` et `consent_given_by` sont écrits **à la création de la ligne** et jamais
  déplacés par un enregistrement ultérieur ; `consent_given_by` passe à NULL si le compte est supprimé (la date
  reste). Une fiche qui existe s'enregistre sans la case : l'accord a été donné à sa création et n'est pas
  redemandé à chaque modification.
- **Le retrait.** « Tout effacer » supprime la ligne, donc l'accord avec elle ; la purge de conservation de même.
  Une nouvelle saisie **redemande** l'accord, puisqu'il n'y a plus de ligne.
- **Les fiches déjà enregistrées** sont laissées telles quelles : pas de reprise, pas de demande rétroactive, pas
  de suppression. Elles ont un accord NULL, restent lisibles et modifiables, et l'écran ne leur montre pas de case.
- **L'atomicité.** Un enregistrement sans la case est un `UPDATE` (`HealthSheetRepository::replace()`) : s'il ne
  trouve pas de ligne — jamais consentie, ou effacée pendant que le formulaire était ouvert — il n'écrit rien. Seule
  la voie avec la case crée la ligne (`save()`), et dit si elle l'a créée, ce qui décide de la ligne de journal.
- **Le journal.** `official_documents` / `health_sheet_consent_given`, niveau `info`, contexte `member_id`, avec le
  compte qui agit : aucune valeur, aucun nom de rubrique, comme pour l'effacement (§44.11), qui n'est pas modifié.
- **Produire le document sans rien conserver** n'est pas offert : le PDF est tiré de la fiche **enregistrée**
  (§44.5), il n'existe pas de voie « imprimer sans enregistrer ». Ce qui reste sans accord : l'autorisation
  parentale, qui ne conserve rien, et le formulaire vide.
- **Les textes.** La page RGPD par défaut donne le consentement explicite (art. 9.2.a) pour base légale, dit
  comment le retirer, et ne réserve plus l'intérêt légitime qu'au pré-remplissage de l'autorisation parentale ; le
  prompt de régénération (règle 33bis) dit la même chose ; l'aide du module décrit la case. Tout cela est tenu par
  `OfficialDocumentsRgpdCoverageTest`.

## 45. Covoiturage (module covoiturage)

Chantier « Module Covoiturage » (issue #365, `docs/chantiers/covoiturage.md`) ;
conception technique en `ARCHITECTURE.md` §8.120.

Lors d'une sortie ou d'un camp, les familles qui ont des places libres
rencontrent celles qui en cherchent — **et rien de plus** : pas
d'itinéraire, pas de partage de frais, pas de géolocalisation de qui que ce
soit. Le module est optionnel et désactivé par défaut.

### 45.1 Deux pages, deux menus, deux libellés

| Page | Menu | Colonne | Libellé | Rôle |
|---|---|---|---|---|
| Proposer et demander (`/covoiturage`) | Espace membres | Activités | Covoiturage | membre identifié |
| Organiser (`/covoiturage/organiser`) | Espace animateurs | Activités | Organiser les covoiturages | animateur (`chief`) |

Seul un animateur crée un covoiturage ; tout membre identifié propose des
places ou en demande. Un animateur qui conduit utilise la page membre comme
tout le monde : la vue du staff ajoute de la visibilité, elle n'enlève rien.

### 45.2 Trois objets

1. **Un covoiturage**, créé pour une sortie : le lieu (une adresse et,
   facultativement, un point sur la carte), la date de l'aller, une date de
   retour facultative, et zéro, un ou plusieurs évènements du calendrier.
   Une sortie répliquée dans plusieurs calendriers de section est **un seul**
   covoiturage lié à tous ces évènements ; sans évènement, il porte une
   section.
2. **Des offres de places**, une par voiture et par sens : heure de départ,
   point de rendez-vous, places, nom du conducteur (pré-rempli avec le
   titulaire du compte, modifiable), téléphone, note.
3. **Des demandes**, sur une offre, pour des personnes nommées — les
   membres liés au compte.

**Le lieu appartient au covoiturage, jamais à l'offre** : destination de
tous les allers, départ de tous les retours ; le conducteur ne choisit que
le point de rendez-vous, qui est visible de tous et ne doit pas être une
adresse personnelle.

### 45.3 Règles

- **Création** : un évènement déjà relié à un covoiturage ne peut pas en
  recevoir un second — la page propose de rejoindre l'existant ; des
  évènements qui n'indiquent pas le même lieu demandent une confirmation.
- **Lieu des évènements** (#1894) : l'adresse reprend la localisation des
  évènements retenus et leur point sur la carte, sans nouvelle recherche.
  Un évènement dont la localisation diffère — autre texte, aucune, ou point
  absent ou à plus de 100 m de celui du covoiturage — est nommé dans
  l'avertissement. Une case, décochée par défaut et décochée de nouveau dès
  que les évènements ou l'adresse changent, met à jour leur localisation et
  leur point dans le calendrier ; sans point au covoiturage, celui des
  évènements est retiré, et une phrase le dit. Il faut pouvoir modifier
  chacun de ces évènements dans le calendrier : sinon la case est grisée,
  et rien n'est enregistré si l'un d'eux est refusé.
- **Places** : comptées en personnes ; seule l'acceptation les retient ;
  une demande s'accepte entière ; le nombre de places d'une voiture ne
  descend jamais sous celui déjà accordé ; retirer une place accordée est
  une action distincte du refus, confirmée.
- **Téléphone** : recopié tel que la personne l'a confirmé. Celui du
  demandeur est montré au conducteur dès la demande (#703) ; celui du
  conducteur au demandeur une fois la demande acceptée ; à personne
  d'autre.
- **Qui voit le covoiturage** (#1893) : un trajet libre, sans évènement,
  est visible de tout membre identifié. Un covoiturage lié à des évènements
  ne l'est que des comptes que ces évènements concernent selon « Mes
  évènements » du calendrier — section liée **et** visibilité du calendrier
  —, de ses gestionnaires et de ceux qui y ont déjà une voiture, ou une
  demande en attente ou acceptée. Les évènements d'un covoiturage ont tous la même visibilité
  (public, animateurs, Staff d'U) : un mélange est refusé à l'enregistrement.
  Un covoiturage dont un évènement a disparu, ou dont les évènements ne sont
  plus de même visibilité, est masqué aux familles et signalé aux
  organisateurs et dans les points d'attention ; retirer tous ses évènements
  demande une confirmation explicite. Un refus répond « introuvable », par
  toutes les routes.
- **Visibilité** : le conducteur voit les demandes sur ses voitures, le
  demandeur la sienne, les animateurs d'une section concernée et le Staff
  d'Unité voient qui monte dans quelle voiture.
- **Sections concernées** : celles des évènements retenus, **et** celle de
  l'animateur qui a créé le covoiturage. Aucune section n'est demandée dans
  le formulaire : elle est déduite du créateur, retenue une fois pour
  toutes à l'enregistrement — un changement de section l'année suivante, ou
  une modification par un autre animateur, ne la déplace pas. Un créateur
  dont le compte n'est lié à aucun membre ayant une fonction dans une
  section ne fait ajouter aucune section, et aucune n'est choisie à sa
  place. La section retenue est affichée, sur le formulaire et sur la page
  du covoiturage.
- **Heure de départ suggérée** (#703) : à l'aller, le lieu de départ est
  pré-rempli avec l'adresse des locaux de l'unité, et l'heure avec le début
  le plus tôt des évènements liés de ce jour, moins le trajet et 5 minutes
  quand l'itinéraire est trouvé (OSRM, depuis le serveur), moins
  30 minutes sinon. Au retour, l'heure est la fin la plus tardive, et
  l'arrivée estimée n'est donnée que si le trajet est connu. Un évènement
  sur la journée entière est écarté ; sans évènement à heure, rien n'est
  suggéré. La suggestion reste modifiable, et une ligne dit comment elle a
  été obtenue.
- **Suppression** d'un covoiturage : impossible dès qu'une voiture y est
  proposée.
- **Conservation** : les covoiturages passés restent visibles, repliés,
  jusqu'à leur effacement automatique 30 jours (réglable) après leur
  dernière date, avec tout ce qu'ils contiennent.

### 45.4 Notifications et agenda

Huit notifications, chacune à sa seule partie (demande reçue, rappel d'une
demande en attente, demande retirée, place confirmée, demande refusée,
place retirée, voiture modifiée, voiture annulée) ; les animateurs n'en
reçoivent aucune au titre de leur rôle. Dans le calendrier personnel (ICS),
sous chaque évènement lié, une ligne par trajet que le lecteur conduit ou a
demandé, avec son statut et le lien — jamais un numéro de téléphone.

### 45.5 Ce que le cœur y a gagné

- **Un sélecteur de recherche** (`partials/search_picker.html.twig`, choix
  simple ou multiple, repli sans JavaScript) et son contrat de réponse
  (`Core\View\SearchPickerResult`) — `ARCHITECTURE.md` §8.30bis.
- **Le géocodage et la carte** (`Core\Geo`, `public/assets/js/map.js`),
  sortis du module camps, avec le verrou manuel d'un point placé à la main —
  `ARCHITECTURE.md` §8.119. Depuis l'issue #642, le formulaire d'un
  covoiturage cherche aussi l'adresse pendant la saisie
  (`Core\Geo\AddressLocator`).
- **Le lieu, la recherche et l'enrichissement dans l'API du calendrier**
  (`EventSummary::$location`, `searchUpcomingEvents()`,
  `EventDescriptionEnricherInterface`) — `ARCHITECTURE.md` §7.6.

## 46. Documents (module documents)

Chantier « Module Documents » (issue #508, `docs/chantiers/module-documents.md`).

L'unité partage des documents — le règlement d'ordre intérieur, la liste
du matériel de camp, une fiche médicale vierge — sur une page à elle, avec
une adresse qui ne change pas quand le document est mis à jour. Le module
est optionnel et désactivé par défaut.

### 46.1 Deux pages

| Page | Menu | Groupe | Rôle |
|---|---|---|---|
| Documents (`/documents`) | Notre unité | — | public, contenu filtré selon le lecteur |
| Documents (`/admin/documents`) | Espace chefs d'U | Communication | Staff d'U (`admin`) |

### 46.2 Cinq visibilités

Les mêmes que celles des actualités, avec les mêmes libellés : **Public**,
**Membres connectés**, **Animateurs**, **Chefs d'Unité**, **Lien direct**.
L'intendant voit ce qui est destiné aux membres connectés, jamais ce qui est
réservé aux animateurs. « Lien direct » n'est pas un rôle : le document
n'apparaît sur aucune liste, pour personne, et quiconque a son adresse le
télécharge, même sans compte — mais seulement en passant par cette
adresse : son fichier ne s'ouvre pas en devinant son numéro. Un document
créé en « Lien direct » reçoit une adresse portant un segment aléatoire,
pour ne pas se deviner ; un document listé qu'on passe ensuite en « Lien
direct » garde son adresse, tirée du titre et donc devinable, et le
formulaire le dit. La page publique ne compte jamais un document en lien
direct parmi ceux qu'elle ne montre pas.

### 46.3 L'adresse stable

Chaque document a une adresse, `/documents/{slug}`, figée à sa création :
changer le titre ne la change pas. Elle redirige vers le fichier courant,
servi par `/files/{id}` comme tout fichier du site ; seul un document
public peut être indexé par les moteurs de recherche.

### 46.4 Les versions

Remplacer le fichier d'un document garde l'ancien comme **version
précédente**. Une version précédente n'est plus accessible qu'au Staff
d'U, même sur un document public et même par son ancien lien : c'est ce
qui fait qu'une correction corrige vraiment. Les cinq dernières versions
précédentes sont gardées ; au-delà, la plus ancienne est supprimée,
fichier compris. Supprimer un document supprime aussi ses versions. Les
membres ne voient jamais l'historique.

### 46.5 L'écran de gestion

- **La liste**, dans l'ordre de la page publique, se réordonne au
  glisser-déposer (des flèches sur un écran étroit). Chaque ligne montre
  le titre, la visibilité, la date du fichier lui-même (une modification
  du titre ou de la visibilité ne la change pas), un bouton qui copie
  l'adresse à partager, et le tag rouge « Expiré » le cas échéant ; sous
  un document remplacé au moins une fois, ses versions précédentes,
  repliées, chacune téléchargeable (#731).
- **Un seul formulaire** pour ajouter comme pour modifier : titre,
  description facultative, visibilité, fichier (obligatoire à l'ajout,
  facultatif ensuite). L'avertissement sur le remplacement n'apparaît
  qu'une fois un fichier choisi ; passer un document listé en « Lien
  direct » prévient que son adresse, tirée du titre, reste devinable.
- **Types acceptés** : PDF, documents bureautiques et OpenDocument,
  texte, CSV et images, 25 Mo au plus ; un PDF est compressé quand
  l'hébergement le permet.
- **Journal** : ajout, modification, remplacement de fichier,
  suppression d'une version, suppression — identifiants seulement,
  jamais un titre.
- **Validité** (#731) : chaque document a une date d'expiration, deux ans
  après sa création par défaut, modifiable dans le formulaire ; la
  repousser suffit à confirmer qu'il reste valable. Remplacer le fichier
  repart sur deux ans, sauf si la même modification fixe une date ; une
  modification des seules informations ne la touche pas. Expiré, le
  document reste en ligne et accessible ; un point d'attention agrégé
  (« 3 documents sont expirés ») renvoie vers la liste et disparaît quand
  il n'en reste aucun.


## 47. Réseaux sociaux (module social)

Chantiers « Partage vers Facebook et Instagram » (issue #528,
`docs/chantiers/CHANTIER-partage-social.md`) puis « Médias sociaux »
(issue #706, `docs/chantiers/CHANTIER-medias-sociaux.md`), qui en remplace
plusieurs décisions et fait foi là où les deux divergent. Cette section
décrit : le **connecteur**, **l'image publiée**, **le partage depuis un
album ou une actualité**, **l'écran Médias sociaux** et **le groupe de
discussion comme destination**.

### 47.1 Ce que le module relie

- **La Page Facebook de l'unité** — jamais un profil personnel, jamais un
  groupe : Meta a retiré la publication dans les groupes le 22 avril 2024.
- **Le compte Instagram professionnel de l'unité** — un compte personnel
  n'a pas d'API de publication ; il est refusé à la connexion avec une
  phrase qui dit comment le passer en compte professionnel.

L'unité crée **sa propre** application Meta : tant que seuls ses propres
comptes s'y connectent, aucune revue par Meta n'est nécessaire.

### 47.2 L'écran « Configuration › Réseaux sociaux »

`superadmin`. Une phrase d'introduction, puis une carte par plateforme :

- le compte connecté (le nom de la Page, ou `@` et le nom du compte
  Instagram) et son état — « Connectée », « Connecté », « Autorisation
  refusée », « Autorisation expirée » ou « Non connecté » ;
- l'état de l'autorisation : « Jeton de page sans expiration » pour
  Facebook ; pour Instagram, la date du dernier renouvellement et la date
  jusqu'à laquelle elle vaut ; puis la dernière vérification ;
- « Tester la connexion » (un appel réel à Meta) et « Reconnecter » (un
  nouveau passage par l'écran de consentement de Meta), **sur chaque
  carte** : Facebook et Instagram sont deux connexions distinctes chez
  Meta, et l'une peut échouer quand l'autre fonctionne ;
- dans un volet « Application Meta », ouvert tant qu'aucune clé n'est
  enregistrée : l'adresse de redirection à déclarer dans l'application,
  au caractère près ; l'identifiant (une suite de chiffres, refusé sinon)
  et la clé secrète de l'application, conservée chiffrée et jamais
  réaffichée — laisser le champ vide conserve la clé actuelle ; et
  « Déconnecter », qui efface le compte et la clé. Changer d'identifiant
  d'application déconnecte le compte : une autorisation appartient à
  l'application qui l'a obtenue.

Sans adresse du site (Configuration › Réglages), la page le dit et ne
propose pas de connexion : c'est elle qui compose l'adresse de
redirection. Quand le compte Facebook gère plusieurs Pages, le site
demande laquelle est celle de l'unité ; seule une Page proposée par ce
consentement-là peut être choisie.

### 47.3 Garder la connexion en vie

Une tâche quotidienne renouvelle l'autorisation Instagram quand elle a une
semaine (elle en vaut soixante) et vérifie les deux connexions. Une
autorisation expirée n'est plus envoyée ; il faut reconnecter. Une
connexion qui cesse de fonctionner est inscrite **une fois** au journal,
pas chaque nuit.

### 47.4 Ce qu'il ne fait jamais

- **Aucun secret, aucun jeton, aucun nom de compte dans le journal**, les
  messages d'erreur ou les traces : le journal dit quelle plateforme et
  quel évènement ; une erreur de Meta y garde son code et son message,
  débarrassés de tout ce qui ressemble à un jeton.
- **Rien n'est publié de lui-même.** Chaque publication est décidée par un
  animateur, sur la page de partage (§ 47.6), après avoir vu l'image.
- **Meta est un destinataire au sens du RGPD.** Tant qu'un compte est
  raccordé, la page Protection des données générée par IA le décrit ;
  sans compte raccordé, elle n'en dit rien.

### 47.5 L'image publiée

Toute publication porte une image composée par le site : un carré de
1080 px — le format que Facebook et Instagram montrent tous deux en
entier —, l'image de fond, un titre incrusté (trois lignes au plus,
raccourci au-delà) et l'adresse du site juste dessous. L'adresse est sur
l'image parce qu'Instagram ne publie pas de lien.

**Le bloc titre + adresse est centré dans la zone que tous les recadrages
courants conservent** (ticket #929). Une seule image part partout, et
chaque destination la recadre à sa façon, centrée : un fil de discussion
en 4:3 (lignes 135 à 945), la grille de profil Instagram en 3:4 (colonnes
135 à 945), un aperçu Facebook d'environ 1,91:1 (lignes 257 à 823). Leur
intersection — colonnes 135 à 945, lignes 257 à 823 — contient tout le
texte, avec 30 px de marge, et l'adresse a une ligne de base fixe (780) :
un titre plus long monte au lieu de descendre. Le titre est en 56 pt, au
plus 3 lignes sur 750 px, centrées ; l'adresse en 30 pt. Un voile
sombre et doux, de la taille du bloc, se limite à son voisinage : le reste
de la photo n'est pas assombri. Ces recadrages sont des scénarios de
test, pas une promesse sur ce que les plateformes feront demain ; une
seule image est produite, jamais une par destination.

- **Une photo de la galerie part au flou que le chef a choisi**, « Net »
  compris. Un curseur va de « Net » à « Très flou », l'aperçu le suit, et
  l'intensité est une proportion du côté de l'image — sur toute l'image,
  jamais sur des visages détectés. **La page dit toujours une seule chose
  vraie** (ticket #928) : à « Net », la photo part telle qu'elle est —
  « Cette photo de la galerie part sans flou. » ; de là jusqu'à **30 % de
  la course du curseur** (0,06 du côté, borne incluse du côté du flou
  important, `CardService::BLUR_CAUTION_RATIO`), le flou est faible et les
  visages peuvent rester reconnaissables — « Le flou est faible : les
  visages peuvent rester reconnaissables. » ; à partir de là, le flou est
  important, ce qui est **un choix de présentation du mainteneur et non une
  garantie d'anonymat** : le texte ne promet pas que personne ne se
  reconnaît. Le seuil est un choix du site, jamais une preuve ; le flou est
  appliqué sur toute l'image, jamais sur des visages détectés. Le flou choisi
  est enregistré avec la communication et figé avec elle, si bien qu'une
  destination publiée plus tard reçoit la même carte. Le réglage non
  modifiable qui imposait autrefois un minimum dit désormais **où le
  curseur commence**, et plus quel flou s'applique.
- **Meta vient chercher l'image** à une adresse publique aléatoire, valable
  une heure. Passé ce délai, l'adresse répond « introuvable » comme une
  adresse qui n'a jamais existé, et l'image est effacée dans la journée.
  Chaque téléchargement est inscrit au journal, sans l'adresse.

### 47.6 Partager un album ou une actualité

**Le bouton.** « Partager » apparaît sur la page de modification d'un
album et dans l'éditeur d'une actualité, **dès qu'une destination est
possible pour la personne qui regarde** : un compte Meta relié et en état
de marche, **ou** un groupe de discussion où elle a le droit de publier.
C'est l'icône de partage seule, avec « Partager » pour nom accessible et
pour infobulle, sur une cible tactile de 44 × 44 pixels.

Quand aucune destination n'est possible, le bouton est **absent** et la
page le dit en une ligne — un bouton qui disparaît sans un mot ressemble
à une panne — avec un lien vers la configuration des médias sociaux pour
qui peut l'ouvrir, et sans lien pour les autres : un lien qui mène à un
refus est pire que pas de lien.

Il ouvre **le composeur**, déjà rempli, à `/medias-sociaux/nouvelle/album/{id}`
ou `/medias-sociaux/nouvelle/article/{id}`. Il n'y a plus de page de
partage dédiée.

**Qui.** Un animateur (`chief`) ou plus, et seulement sur ce qu'il peut
déjà modifier : un album qu'il gère, une actualité qu'il peut modifier.
Pour tout autre album ou actualité, la page répond « introuvable ». Un
album délégué (à un camp, par exemple) ou en cours de déplacement ne se
partage pas. La même question est posée **à chaque usage** : à l'ouverture
du composeur, à l'enregistrement, à chaque aperçu et à chaque publication.

**Ce que le composeur montre**, dans cet ordre :

- **une ligne qui dit ce qu'on partage** : « Partage de l'album *titre* » ;
- **aucun champ d'adresse**, jamais : le lien est celui de la source ;

- **l'image exacte qui sera publiée** — pour un album, sa photo de
  couverture floutée (§ 47.5) avec son titre et l'adresse du site ; pour
  une actualité, son image, non floutée puisqu'elle est déjà publique ;
- **la légende**, proposée d'avance et modifiable (2 200 caractères au
  plus, la limite d'Instagram) : pour un album « Les photos de « titre »
  sont en ligne ! À voir sur adresse », pour une actualité « titre — à lire sur
  adresse » ;
- **les destinations connectées, chacune avec son état** : disponible
  (cochée) ; déjà publiée (cochée, grisée, avec sa date) ; en échec (la
  raison donnée par Meta et une case « Je confirme : réessayer sur … ») ;
  en cours ; indisponible, avec la raison — un album sans photo de
  couverture ou une actualité sans image pour Instagram, une actualité
  réservée aux animateurs ou aux administrateurs, un compte dont Meta
  n'accepte plus l'autorisation, un site sans adresse ;
- l'avertissement : « Une fois publié, c'est public et hors du site : ni
  vous ni ScoutMagic ne pourrez le reprendre », et la raison pour laquelle
  l'adresse est écrite sur l'image — elle n'est pas cliquable sur
  Instagram ;
- « Voir l'historique » et « Publier », avec son mot et son icône. Il n'y
  a pas de « Enregistrer » : « Publier » enregistre tout, et ramène à
  l'historique.

**Le titre et l'image venus d'une source sont verrouillés** — ils se
changent sur l'album ou l'actualité — et « Téléverser » comme
« Galerie » disparaissent : la couverture d'un album appartient à l'album.
**Les adresses derrière ces deux boutons refusent aussi**, et pas
seulement les boutons : cacher un bouton ne cache rien à une adresse
tapée, et un choix de photo accepté là n'aurait aucun effet visible —
la carte continuerait de lire l'image de la source — pour qui vient de
choisir une photo.
Le texte reste libre. Rien de la source n'est recopié dans la
communication, qui la nomme seulement : il n'y a donc jamais deux réponses
possibles à « qu'y a-t-il sur cette carte ». Si la source disparaît, la
page ne répond pas « introuvable » : elle s'ouvre en disant que ce qui
était partagé n'existe plus et qu'elle ne peut plus être publiée.

**Un clic sur « Partager » ne crée rien.** Ce n'est pas une décision de
publier : la source voyage dans le formulaire, et le serveur la redécrit,
par le module propriétaire, avant d'écrire quoi que ce soit.

**Ce qui part.** Sur la Page, un album comme une actualité partent **en
lien**, et c'est Facebook qui fabrique l'aperçu ; sur Instagram, qui
n'accepte jamais de lien, c'est l'image. Un album part en lien **à une
condition** : que l'image dessinée par le navigateur ait été enregistrée,
puisque c'est elle et elle seule que la page publique montre (§ 47.9).
Quand le navigateur n'a pas pu dessiner — un cas que le site garde
supporté —, l'album part en photo, le serveur composant la carte comme
avant : une photo avec son image vaut mieux qu'un lien vers une page qui
n'en a pas. Le lien d'une actualité mène à
la page de l'actualité, dont Facebook lit la couverture, le titre et le
résumé. Celui d'un album mène à **la page publique de la communication**
(§ 47.9), qui montre l'image du composeur, son titre et son texte —
l'album, lui, reste à sa visibilité, et cette page n'en montre rien
d'autre. Une communication écrite de rien n'a pas de page à offrir et
part en image.

**Et le composeur le dit**, sous l'image, en distinguant les deux : pour
une actualité, que Facebook fabriquera son propre aperçu depuis la page
de l'article et n'affichera donc pas cette image — les deux ne se
ressemblent pas, celle du composeur portant le titre écrit dessus et
l'adresse du site ; pour un album, que le lien mène à une page de ce site
qui montre cette image, et que l'album reste réservé aux membres. La
phrase ne promet « exactement ce qui sera publié » que là où c'est vrai.
Seule une actualité publique, en lien direct ou réservée aux membres
identifiés peut quitter le site : ce sont les visibilités dont l'image est
déjà un fichier public.

**Une seule fois par communication et par destination.** Le serveur
refuse une deuxième publication de la **même communication** au même
endroit, même si la page est renvoyée deux fois — et pour toujours, sans
fenêtre de temps : le même album, le même message, le même animateur
**sont** la même communication, et c'est une clé unique de la base qui le
dit. Le même album avec un **autre** message est, lui, une communication
nouvelle, et il peut repartir là où il est déjà allé : c'est permis, avec
avertissement (§ 47.7). La règle vaut aussi quand on **réécrit** un
brouillon : lui donner le texte d'une communication que cet album a déjà
revient à en faire la même, ce que le site refuse en une phrase, sans
toucher à ce qui est écrit. Une destination en échec se retente
seulement si la case de confirmation est cochée, et les destinations déjà
publiées ne sont pas touchées. Après « Publier », la page se réaffiche
avec un message qui dit, destination par destination, ce qui est parti
et ce qui a échoué.

**Le journal** inscrit chaque publication réussie ou échouée : l'album ou
l'actualité, la plateforme, qui a publié — ni la légende, ni aucun jeton.

### 47.7 L'écran Médias sociaux

« Médias sociaux », dans l'espace animateurs (`chief` et plus), à
`/medias-sociaux`, est la page d'où part tout ce que l'unité publie au
dehors. Son titre est « Médias sociaux » et la liste en dessous
« Ce qui est parti ».

**Un seul composeur**, et deux façons d'y arriver : « Nouvelle
communication », pour ce qui n'est ni un album ni une actualité, ou le
bouton « Partager » du § 47.6, qui l'ouvre pré-rempli. Une vraie page,
dans cet ordre :

1. **l'image en grand**, telle qu'elle sera publiée, titre et adresse
   compris ; sans image, la page dit qu'aucune publication ne part sans
   image ;
2. **le curseur de flou**, de « Net » à « Très flou », quand l'image vient
   de la galerie (§ 47.5) — y compris pour un album partagé, dont la photo
   est de la galerie elle aussi ;
3. **« Galerie » et « Téléverser »**, sur une ligne, à parts égales, avec
   sous eux : « Une image téléversée part telle quelle. Une image de la
   galerie part au flou que vous choisissez, le même vers toutes les
   destinations. » Téléverser prend un clic : le bouton ouvre le sélecteur
   de fichiers et l'envoi part dès qu'un fichier est choisi (JPEG, PNG ou
   WebP, 10 Mo au plus) ;
4. **ce que cette source a déjà connu**, quand elle a déjà été partagée :
   un bloc d'avertissement, une ligne par partage déjà parti — la
   destination, la date, l'auteur —, **tous les partages de toutes les
   communications qui partagent cette source**, partages faits à la main
   compris (§ 47.10). Il ne barre rien : ce qu'il s'agit d'éviter est
   l'oubli, pas la répétition voulue ;
5. **le titre sur l'image** (120 caractères, obligatoire pour publier) ;
6. **le texte de la publication** (2 200 caractères) ;
7. **les destinations**, avec leur état comme au § 47.6, l'avertissement
   que c'est public et hors du site, puis « Publier ».

**« Publier » demande confirmation, destination par destination.** La
fenêtre reprend chaque destination cochée — et chaque groupe de
discussion retenu, nommé, et non la case qui les ouvre — avec, pour
chacune, ce qu'elle a déjà reçu de cette source : « Cet album est déjà
parti sur Facebook le 12 septembre 2026, avec le même message », ou
« Jamais partagé ici. ». **« avec le même message » est la phrase pour
laquelle cette fenêtre existe** : c'est le cas qui signale presque
toujours un oubli. Elle se décide sur le texte **tel qu'il est au moment
du clic**, et non tel qu'il était à l'ouverture de la page : réutiliser un
album avec un texte neuf est précisément ce que cette version permet, donc
un verdict calculé à l'affichage parlerait d'un message que le chef vient
de réécrire. Elle dit aussi, comme avant, qu'une publication est
publique et hors du site, et reprend l'avertissement du composeur quand
une photo de la galerie part sans flou ou à flou faible. Elle n'interdit rien.

**Une publication échouée du même message est relancée au clic** (décision
du 20/10/2026, ticket #881). Le composeur prérempli ne lit aucun
historique : il montre une destination « disponible » même quand le même
message, par le même animateur, y a déjà échoué. La fenêtre le dit —
« La publication de ce même message a échoué le 12 octobre 2026 — elle
sera relancée. » — pour chaque destination cochée dont le texte écrit au
moment du clic est celui qui a échoué (avec un texte réécrit, c'est une
autre communication : pas de ligne). Au clic, le site relance cette
publication, le même chemin que « Réessayer », au lieu de la refuser ; la
confirmation tient lieu de celle d'un réessai. Une destination déjà
publiée reste refusée (« déjà parti »), une publication en cours aussi, et
deux clics de suite ne relancent qu'une fois. Le composeur d'une
communication enregistrée garde sa propre case « Je confirme ».

Les boutons du point 3 et le titre du point 5 n'apparaissent pas quand
l'image vient d'une source (§ 47.6) : l'image et le titre sont ceux de
l'album ou de l'actualité. **Il n'y a pas de « Enregistrer »** : « Publier » enregistre
tout, un aller-retour vers la galerie ou un téléversement garde le
brouillon seul, sans bouton ni mention, et rien n'est publié ni figé avant
« Publier ». Après « Publier », retour à l'historique.

Une communication appartient à son auteur et aux administrateurs ; pour
tout autre animateur, elle est « introuvable ». **Dès qu'une publication
est partie vers une destination, elle ne change plus** : le texte est
figé, et l'image aussi dès lors qu'il y a de quoi la figer — l'image que
le navigateur a dessinée, conservée, ou les colonnes propres d'une
communication qui a son image à elle. Il reste un cas où l'image est
relue à la source à chaque envoi : un partage d'album ou d'actualité
pour lequel aucune image n'a pu être conservée (un partage fait avant
cette version du site, ou un navigateur qui n'a pas réussi à l'envoyer).
Les pages qui promettent le contraire le disent alors, plutôt que de
promettre « la même image » à tout le monde. Une tentative refusée avant tout envoi — une
autorisation expirée, un texte trop long pour Instagram, une image
manquante — ne fige rien : la communication reste modifiable, et c'est
bien la prochaine image dessinée qui partira.

**« Choisir une photo »** propose **trente photos au maximum, sans
navigation** : les photos de couverture des quinze albums les plus
récents, quelle que soit leur année, complétées par les photos les plus
récentes hors couverture, le tout de la plus récente à la plus ancienne.
Albums hébergés seulement, photos seulement (pas de vidéo), une seule
photo. Ce qu'un animateur peut voir est la règle de la galerie, telle
quelle : tous les albums ordinaires, et un album délégué (un camp, un
groupe) quand son module le permet. Chaque vignette est un vrai bouton :
un clic la choisit. Les vignettes sont nettes ; le flou est appliqué à la
fabrication de l'image publiée. Pas de champ de recherche.

**« Ce qui est parti »** montre les trente derniers contenus partis —
albums, actualités et communications —, chacun avec son titre, le début
de son texte, sa date et son auteur, **son icône de partage** (§ 47.10)
et **une ligne par destination** : publié (avec sa date et « Voir »),
échec (avec sa raison, conservée, et « Réessayer »), partagé à la main
(§ 47.10), ou **non demandé**. « Voir » et « Réessayer » sont des
icônes à la même place en bout de ligne ; une ligne sans action garde une
case vide de même largeur. **« Réessayer » n'est proposé que sur une
communication que l'animateur peut modifier** — la sienne, ou n'importe
laquelle pour le Staff d'U —, comme l'icône de partage : la page de
reprise répond « introuvable » aux autres, et l'échec d'un collègue reste
lisible sans bouton. Un partage ancien enregistré sous la clé d'un album
ou d'une actualité garde le sien, que décide le module propriétaire.
« Réessayer » ouvre une confirmation qui dit
ce qui repart — le même texte, vers cette destination seulement, et
l'image soit telle qu'elle a été publiée, soit refaite à partir de
l'album ou de l'actualité tel qu'il est aujourd'hui quand aucune image
n'a pu être conservée —, que la destination déjà publiée n'est pas
touchée, et la raison de l'échec précédent.

### 47.8 Le groupe de discussion comme destination

Avec le module Groupes actif, la page de partage d'un album ou d'une
actualité et la communication libre proposent une destination de plus,
**interne** : les groupes de discussion du site.

- **Deux lignes seulement** sous Facebook et Instagram : la case
  « Groupe de discussion », puis les groupes retenus, écrits en clair,
  avec un bouton crayon (« Changer les groupes de discussion ») qui ouvre
  le choix.
- **Le choix se fait dans une fenêtre** : une case par groupe, avec son
  nom et son nombre de membres. Seuls les groupes où l'on a le droit de
  publier y apparaissent — c'est le module Groupes qui le décide. La
  fenêtre dit que chaque groupe reçoit sa propre publication, avec ses
  propres règles de modération.
- **Chaque groupe reçoit sa propre publication** : le texte, **la même
  carte que toutes les autres destinations**, au flou que le curseur du
  composeur indiquait, et **un vrai lien** vers l'album ou l'actualité.
  Le groupe recevait autrefois la photo telle quelle, au motif qu'il est
  privé et que ses membres voient déjà la galerie ; ce motif tenait tant
  que le flou était une règle fixe, et il a cessé de tenir quand le flou
  est devenu le choix du chef — « la même carte partout » est ce que le
  composeur montre et promet désormais. Le chef qui veut qu'un groupe ait
  la photo nette met le curseur sur « Net », et la page le dit en toutes
  lettres avant.
- **Chaque groupe est une destination à part entière** : sa propre ligne
  dans « Ce qui est parti », son propre état, et la règle « une seule
  fois » appliquée groupe par groupe. Un même album peut partir dans deux
  groupes, une fois dans chacun. Un échec se relance comme ailleurs, sur
  confirmation.
- **La publication reste une publication ordinaire du groupe** : limite
  de rythme, modération, signalement et notifications s'appliquent ; le
  partage ne se glisse pas sous ces règles.

Sans le module Groupes, la destination n'apparaît simplement pas.

### 47.9 La page publique d'une communication

**Pourquoi elle existe.** Facebook ne publie pas une image et une légende
pour un album : il publie un lien, et fabrique son aperçu à partir des
balises Open Graph de la page visée. L'album, lui, reste à sa visibilité
— un robot d'aperçu ne se connecte nulle part, et les photos de l'unité
ne deviennent pas publiques parce que l'une d'elles a été partagée. Cette
page est ce que Facebook, WhatsApp ou Messenger peuvent lire.

**Ce qu'elle montre** : l'image qui a été publiée, le titre et le texte
que la première destination a reçus, et un bouton **« Voir sur le
site »** qui mène à la source. Cette image est **celle que le navigateur
a dessinée**, et rien d'autre : la page ne compose rien et ne relit
jamais la source — c'est ce qui garde le reste de l'album hors d'une
adresse publique. C'est aussi pour cela qu'un album dont l'image n'a pas
été enregistrée ne part pas en lien (§ 47.6) : cette page-là n'aurait
rien à montrer. Rien d'autre — ni les autres photos de
l'album, ni le corps d'une actualité. Si la source a été supprimée
depuis, le bouton disparaît et la page continue d'afficher ce qui a été
publié.

**Son adresse est un jeton**, 32 octets tirés au hasard, jamais un
identifiant qu'un passant pourrait incrémenter : `/partage/{jeton}`
itérable donnerait de quoi récolter toutes les communications jamais
partagées. L'image a la sienne sous le même jeton,
`/partage/{jeton}/carte.jpg`, et c'est **l'image stable** — pas l'adresse
éphémère d'une heure qui sert Instagram : Facebook met l'aperçu en cache
et revient relire la page des jours plus tard.

**Elle naît du geste qui en a besoin, et d'aucun autre** : ouvrir le
composeur n'en crée pas, afficher l'historique n'en crée pas. Elle
**reste en ligne** ensuite, sans retrait possible, même si la source est
supprimée — un lien déjà publié n'est plus à personne.

**Pour l'icône de partage, ce geste est la pression du bouton et non le
clic** (§ 47.10), et c'est un écart assumé : la feuille de partage du
téléphone exige une activation utilisateur que l'aller-retour réseau
dépense, donc l'adresse doit être demandée avant que le clic n'arrive.
Une pression sur laquelle le chef se ravise laisse donc une page
publique derrière elle. C'est le prix accepté : cette page n'est
atteignable que par qui tient ses 32 octets, rien n'y mène, et elle ne
montre que ce que le chef avait déjà composé. L'alternative était une
feuille qui ne s'ouvre jamais sur un téléphone — l'appareil même pour
lequel elle existe.

**Elle n'est pas indexée.** L'adresse est l'autorisation, et un résultat
de recherche la donnerait à des gens à qui personne ne l'a partagée. Un
aperçu de lien restitue une adresse que quelqu'un a choisi de publier,
ce qui est un autre acte.

`SECURITY.md` § 6 décrit l'exception que cette page et son image font à
« tout téléchargement passe par `/files/{id}` », et pourquoi elle est
étroite.

### 47.10 Partager soi-même, depuis l'historique

Facebook et Instagram ne sont pas les seuls endroits où une unité raconte
ce qu'elle a fait. Le plus utilisé est le téléphone : WhatsApp, un
message, un courriel aux parents. Le site n'y publie pas et n'y publiera
pas — il **tend le lien**.

**Une icône de partage** sur chaque communication de « Ce qui est parti »,
et une seule, dont le geste est décidé par l'appareil :

- là où le navigateur offre la feuille de partage du système, elle
  l'ouvre, avec le titre de la communication et l'adresse de sa page
  publique (§ 47.9) ;
- ailleurs, elle **copie l'adresse** dans le presse-papiers et le dit sous
  le bouton.

Sans JavaScript le bouton n'apparaît pas, plutôt que d'apparaître mort :
l'adresse qu'il lui faut n'existe pas encore, elle est créée par la
demande que **la pression** envoie — pas le clic. La feuille de partage
exige une activation utilisateur que l'aller-retour réseau dépense, donc
l'adresse part en chemin dès `pointerdown` (ou dès Entrée ou Espace au
clavier, pour que le bouton ne dépende pas de l'appareil), et le clic
n'a plus qu'à ouvrir la feuille. Ce que cela crée de trop est décrit au
§ 47.9. Si le réseau est plus lent que le doigt, le clic attend quand
même et l'activation peut être perdue : le lien va alors au
presse-papiers, et l'historique écrit « Lien copié », parce que c'est ce
qui s'est passé.

**Il n'apparaît pas non plus sur la communication d'un autre.** La liste
montre tout ce que l'unité a publié, et chaque animateur la lit ; mais
partager une communication reste réservé à son auteur et aux
administrateurs, comme la modifier. Un bouton qui refuserait à chaque clic
serait pire que pas de bouton.

**Ce que la source refuse de laisser partir, l'icône ne le partage pas.**
Une actualité réservée aux animateurs, un album supprimé ou qui n'est plus
à vous, une image sans titre : ce sont les refus du § 47.6, et ils valent
ici aussi — une page publique, une fois créée, ne se reprend pas, et son
image reste lisible par qui tient l'adresse. Le clic répond alors la
raison, celle-là même que le composeur affiche, et ne crée aucune page.

Ce bouton-là n'est pas celui du paragraphe précédent : il refuse en
nommant la cause, qui peut disparaître — l'album revient, le titre
s'écrit —, là où un bouton posé sur la communication d'un autre refuserait
toujours et sans rien apprendre à personne.

**Le partage fige la communication**, comme une publication : dès le
premier, quel qu'il soit, l'image, le titre et le texte ne changent plus.
Ce n'est pas une précaution de principe — les applications relisent la
page à chaque affichage, et une image modifiée après coup ne serait plus
celle que les destinataires ont reçue, au bout du même lien.

**Une feuille refermée sans aller au bout ne fige rien et n'écrit rien** :
c'est le navigateur, et lui seul, qui dit si le geste a été mené à son
terme. Ouvrir le lien se fait en deux temps pour cette raison : la page
publique est créée d'abord — il faut bien une adresse à partager —, le
partage n'est enregistré qu'ensuite, et seulement s'il a eu lieu.

**L'historique l'écrit comme il le sait** : « Partagé depuis le téléphone »
ou « Lien copié », avec la date et l'heure, **jamais** « Publié » ni
« envoyé ». Le site a tendu un lien ; ce qui en a été fait ensuite ne lui
revient pas. Ces lignes n'ont donc ni « Voir » ni « Réessayer » : il n'y a
pas de publication distante à aller voir, et refaire le geste se fait avec
l'icône, pas avec un bouton de reprise.

Chaque geste est une destination à part entière, et la règle « une seule
fois » vaut pour lui comme pour les autres : la même communication copiée
deux fois ne s'inscrit qu'une, et le deuxième clic copie bien le lien sans
rien ajouter à l'historique.

**Le journal l'inscrit** comme il inscrit une publication : le geste, la
communication, qui l'a fait — ni le texte, ni l'adresse. Un partage fige
une communication pour toujours et met sa page publique entre les mains de
quelqu'un ; c'est un acte qu'un audit doit pouvoir lire.


## 48. Finances — l'import des extraits bancaires (module finance)

Chantier : `docs/chantiers/CHANTIER-import-coda.md`, issue #511.

### 48.1 Un fichier, pas de compte ni de format à choisir

Le trésorier dépose un fichier exporté de sa banque ; c'est tout.

- **Le format est reconnu tout seul.** Un CODA se reconnaît à sa structure, un CSV BNP Paribas Fortis à son en-tête, en français ou en néerlandais (#2197). La liste des formats n'apparaît qu'**après un échec de détection** (« Nous n'avons pas reconnu ce fichier ») : un choix toujours affiché serait repris par habitude, y compris à tort.
- **Chaque ligne rejoint le compte du site qui porte son IBAN**, celui que la banque écrit dans le fichier, retrouvé par l'index aveugle. L'erreur de destination n'est plus rattrapée : elle devient impossible. Un fichier CODA couvre souvent plusieurs comptes ; il est réparti en une fois.

Formats lus : **CODA** (le format normalisé de toutes les banques belges) et le **CSV BNP Paribas Fortis**.

Le CSV BNP se lit dans les deux langues de l'interface de la banque, sans choix à faire : mêmes colonnes dans le même ordre, en-têtes et statut en français ou en néerlandais. Les textes de la banque restent tels qu'elle les écrit. La « REFERENCE BANQUE » identifie une opération dans les deux langues : le même relevé exporté en français puis en néerlandais n'ajoute rien la seconde fois. Un fichier dont les colonnes ne sont ni l'un ni l'autre jeu est refusé en entier.

### 48.2 Ce qui est mis de côté, jamais créé

Les lignes d'un IBAN sont écartées — rien n'est écrit pour elles — quand :

- aucun compte du site ne porte cet IBAN (**un compte n'est jamais créé depuis un relevé**) ;
- le compte n'est pas actif ;
- plusieurs comptes actifs portent cet IBAN (aucun n'est choisi au hasard) — un compte actif l'emporte en revanche sur un compte archivé de même IBAN ;
- le compte est hors de portée de celui qui importe (rôle minimum du compte, règle du trésorier de section, §28). Le rapport le dit sans en dire davantage sur ce compte.

**Une ligne BNP n'a qu'un identifiant : la « REFERENCE BANQUE » que la banque écrit dans « Détails »** (issue #2073). Celle qu'un payeur tape dans sa communication n'en est pas une. Une ligne qui n'en a pas n'est **pas importée** : aucune clé n'est fabriquée à partir de son texte, qui confondrait deux paiements au même libellé. Les autres lignes du fichier entrent normalement et le rapport nomme chaque ligne ignorée (§48.5). Une ligne dont le « Statut » n'est ni vide, ni « Accepté », ni « Geaccepteerd » n'a pas eu lieu sur le compte : elle n'est pas importée non plus, et le rapport en donne le nombre par statut. Le CODA n'est pas concerné.

**Une ligne déjà connue prend la date du fichier** quand elle diffère de la date enregistrée, et l'année scoute correspondante — sauf si quelqu'un a déplacé ce mouvement à la main vers un autre exercice. Rien d'autre ne change : ni le libellé, ni le montant, ni la catégorie, ni les reçus, ni les rapprochements. Si la nouvelle date passe de l'autre côté d'un solde saisi à la main, ce solde est ajusté du montant de la ligne : le solde actuel ne bouge pas, seuls changent ceux entre les deux dates. Un solde donné par la banque (CODA) n'est jamais ajusté : une date qui passe de l'autre côté d'un tel solde change donc le solde actuel, qui était faux de ce montant. Une ligne de même référence mais d'un autre montant est un autre paiement : elle est ignorée, sans changer la date. En pratique la règle vaut pour le CSV BNP : la clé d'une ligne CODA contient sa date comptable, donc une date corrigée y donne une ligne nouvelle, à côté de l'ancienne.

À la mise à jour qui a introduit cette règle, les mouvements importés auparavant sous une clé fabriquée sont supprimés une fois, par une tâche planifiée : leurs reçus retournent parmi les reçus en attente, fichier intact, et les soldes se recalculent.

### 48.3 Tout ou rien

Une seule transaction couvre le fichier entier, sur tous ses comptes. Le fichier est refusé en entier, avant toute écriture, quand :

- une date n'appartient à **aucune année scoute** du site — l'exercice comptable est l'année scoute, et elle n'est **jamais créée** depuis un relevé : un octet décalé dans un fichier produit des dates plausibles et fausses. Le message nomme les dates et l'année manquante ;
- un relevé CODA est incohérent (ses mouvements ne mènent pas à son solde final) ;
- un solde est absent ou saisi à tort (§48.4).

Aucun message d'erreur ne contient de montant, d'IBAN de contrepartie ni de nom de contrepartie.

### 48.4 Le solde

- **Il vient du fichier quand le format le donne** (CODA : le solde final de chaque compte, à sa date). Un solde saisi est alors refusé.
- **Sinon (CSV BNP), il est saisi à la main** : obligatoire au premier import d'un compte, facultatif ensuite (issue #2113) — sans lui, le solde se recalcule depuis les mouvements. **Exception (issue #2147)** : le solde est aussi obligatoire quand le fichier contient au moins une nouvelle ligne datée du jour du solde de référence le plus récent (saisi, fichier ou purge) ou d'avant, et que sa dernière date (lignes sans référence comprises) est ce jour-là ou plus tard ; le site ne peut pas savoir si ce solde comptait l'opération, il ne le devine pas. Le fichier est alors refusé en entier, sous le verrou du compte, et le message dit combien d'opérations sont concernées. Un relevé qui finit avant ce jour, dont les nouvelles lignes sont toutes après, ou qui n'apporte rien, s'importe sans solde. Un compte déjà faux n'est pas réparé : on réimporte le relevé le plus récent avec le solde de la banque. Un montant illisible ou ambigu (« 1.234 ») est refusé avant tout import.
- **Un solde saisi fait foi** à la date de la dernière ligne du fichier, ou de la dernière ligne ignorée faute de référence si elle est plus récente. Il prend la place du solde saisi que cette date avait déjà ; celui qu'un fichier de la banque a donné pour ce jour reste enregistré, même si c'est le solde saisi qui compte désormais : réimporter le même fichier avec un autre solde est la façon de corriger un solde, il n'y a pas d'écran séparé.
- Le contrôle d'écart compare le grand livre au solde donné, par le fichier ou à la main, et signale la différence au rapport et au journal. Rien n'est demandé à confirmer.
- Réimporter le même fichier n'écrit pas un second point de solde.
- **L'ordre des imports ne fausse pas le solde.** Un relevé plus ancien, avec ou sans solde, ne change pas le solde d'aujourd'hui — sauf s'il change la date d'une ligne déjà présente et lui fait passer un solde donné par la banque (§48.2). Avant le premier solde de référence, un solde se calcule à rebours, jusqu'au plus ancien mouvement importé ; avant lui, il reste inconnu.

### 48.5 Le rapport de fin

Pas de récapitulatif à valider avant écriture : un rapport après coup. Par compte, les lignes lues, nouvelles et déjà présentes (réimporter une période déjà chargée ne crée aucun doublon), et l'écart de solde s'il y en a un. Une ligne sans « REFERENCE BANQUE » y est nommée par son numéro dans le fichier, sa date et son montant, avec le conseil de réexporter le fichier ; un relevé dont aucune ligne n'en porte est annoncé comme tel, pas comme déjà importé. Réimporter le même fichier redonne le même avertissement et n'écrit rien. Le rapport dit aussi combien de lignes déjà présentes ont changé de date, et l'ajustement du solde saisi s'il y en a un. Puis chaque IBAN écarté, son nombre de lignes et la raison — avec, pour un compte inconnu, la marche à suivre : l'ajouter avec son IBAN dans Configuration › Comptes, puis réimporter le même fichier.

Les lignes d'un même fichier gardent le lien entre elles : une ligne de suivi par compte, reliées par un identifiant de dépôt commun.

**Ce qui suit l'import ne peut pas le faire échouer** (issue #1455). Une fois le fichier écrit, trois étapes suivent, chacune pour elle-même : le rapprochement des paiements avec les créances, l'association des reçus en attente, la catégorisation automatique des nouveaux mouvements. Si l'une échoue, les mouvements restent importés, le rapport s'affiche quand même et un avertissement nomme l'étape et quand elle est reprise (le rapprochement, cette nuit ; les reçus, au prochain import du compte ; la catégorisation, au prochain import ou par « Exécuter les règles ») — jamais une page d'erreur qui ferait croire que l'import a échoué et pousserait à le refaire.

### 48.5bis L'historique des imports

« Historique des imports » (`/finance/import/history`, lié depuis l'écran d'import et le rapport de fin) liste, **compte par compte**, chaque relevé importé, du plus récent au plus ancien : la date, le format, le nom du fichier, les lignes lues, nouvelles et déjà présentes. Même plancher que l'écran d'import (`intendant`) et même choix de compte que le tableau de bord : seuls les comptes actifs que la session peut voir, règle du trésorier de section comprise (§28) ; un compte hors de portée demandé dans l'adresse n'est jamais montré, la page retombe sur un compte autorisé. Les lignes écartées d'un fichier n'appartiennent à aucun compte du site et n'y figurent pas : elles sont au journal.

### 48.5ter Le journal

Un parent dit « j'ai payé le 3 » : le support doit pouvoir lire si un relevé couvrant le 3 a été importé, par qui, ce qu'il a écarté, et qui a touché aux imputations depuis. Le journal (module `finance`, chaque ligne au nom du compte qui agit) écrit :

- **un import réussi** (`statement_imported`, info) : l'identifiant de dépôt, les comptes alimentés, le nombre de lignes nouvelles et déjà présentes, les comptes écartés **comptés par raison**, et par compte le nombre de lignes ignorées sans référence et de lignes au statut autre que « Accepté », et de lignes déjà présentes dont la date a changé, et l'écart de solde en centimes s'il y en a un ;
- **un import refusé** (`statement_import_refused`, avertissement) : la raison seule, parmi un ensemble fermé — format non reconnu, fichier invalide, date hors année scoute, solde après relevé manquant (au premier import, ou pour des opérations datées du jour du solde de référence ou d'avant), solde saisi à tort ;
- **une étape après l'import qui a échoué** (`statement_import_followup_failed`, erreur) : l'import, le compte, l'étape et la classe de l'erreur ;
- **chaque geste sur une imputation** (`allocation_changed`, info) : rattacher, répartir, détacher, abandonner, marquer à rembourser, imputer un trop-perçu ailleurs, déclarer sans créance — le mouvement, la créance et le montant en centimes. Un geste refusé n'écrit rien ;
- **« Notifier les familles »** (`campaign_families_notified`, info) : la campagne et le nombre de comptes prévenus.

**Jamais** d'IBAN, de nom de fichier, de communication, de libellé ni de nom, ni la phrase d'un refus, qui peut nommer un compte (ARCHITECTURE.md §8.6). Une ligne qui ne peut pas s'écrire ne défait jamais le geste qu'elle décrit.

### 48.6 La communication structurée

Le CODA la livre dans son propre champ ; elle est rangée à part (chiffrée, comme le libellé) et c'est elle que le rapprochement des paiements attendus lit en premier. Le CSV BNP la noie dans du texte libre, où elle est toujours cherchée.

### 48.7 Le remboursement rapproché par sa communication

Chantier : `docs/chantiers/CHANTIER-locations-modifications.md`, §2.6 (issue #927). Vaut pour **toutes** les créances, quel que soit le module qui les a créées.

- **Un débit dont la communication porte celle d'une créance est son remboursement.** À l'import, il est rapproché tout seul de cette créance, **dans la limite du trop-perçu** : ce qui est arrivé pour elle, moins ce qu'elle vaut, moins ce qui a déjà été remboursé. Le reste d'un débit plus grand reste non rapproché ; un débit qui désigne une créance sans trop-perçu n'est rapproché de rien. Réimporter le même extrait ne rapproche rien deux fois.
- **Un remboursement rapproché ne recule jamais.** Si le montant de la créance change ensuite, l'argent rendu reste rendu ; un remboursement plafonné peut seulement grandir, jusqu'au montant du débit, si le trop-perçu grandit.
- **Sans la communication**, le module qui a créé la créance peut proposer les **débits candidats** — non rapprochés, sur le compte de la créance, d'au plus le trop-perçu, depuis une date — en ne montrant que leur date, leur montant et le nom de la contrepartie, puis en rapprocher un : tout est revérifié au moment de le faire, et deux gestes simultanés ne remboursent jamais plus que le trop-perçu.
- **Un crédit qui cite les communications de plusieurs créances du même compte** ne crée de trop-perçu pour aucune (un autre numéro dans le libellé — référence SEPA, créance d'un autre compte — ne compte pas) : ce qui en reste après les créances n'appartient à aucune en particulier, n'est jamais compté deux fois ni remboursé automatiquement, et attend la décision d'un trésorier.
- Une décision humaine sur un mouvement (rattachement, retrait) n'est jamais défaite par le rapprochement automatique.
- Un remboursement automatique et un remboursement rapproché à la main en même temps ne rendent jamais, ensemble, plus que le trop-perçu.
- Le site ne déplace pas d'argent : le virement se fait à la banque.

### 48.8 Le paiement entrant rapproché à la main

Chantier : `docs/chantiers/CHANTIER-locations-incidents.md`, §2.6 (issue #980). Vaut pour toutes les créances ; le module Locations est le premier à s'en servir, pour le paiement d'un tiers (l'assureur du locataire) arrivé sans la communication de la réservation.

- **Le module qui a créé la créance cherche le crédit**, jamais la liste du compte : des crédits du compte de la créance, **du montant exact** saisi, depuis une date, rapprochés de rien. Le nom du payeur, facultatif, les restreint encore (sous-chaîne, sans tenir compte de la casse ni des accents). Pour chacun : la date, le montant, le nom de la contrepartie et le texte libre du virement, rien d'autre.
- **Sont toujours écartés** : un crédit qui porte la communication d'une créance, quelle qu'elle soit et sur quelque compte que ce soit (il se rapproche tout seul, ou il est signalé sur le mauvais compte) ; un crédit qu'un trésorier a déclaré ne correspondre à aucune créance ; un crédit déjà déclaré étranger à cette créance.
- **Le crédit choisi s'impute en entier, même au-delà de ce que la créance attend encore** : l'excédent se lit en trop-perçu jusqu'à ce que le montant de la créance le prenne en compte (le décompte validé qui facture le dégât). C'est la seule exception à la règle « une créance n'absorbe jamais plus que ce qu'elle doit ». Le rapprochement automatique la garde autour de cette exception : sa propre part sur la même créance fait de la place, puis la reprend quand le montant monte, et il ne touche jamais à la ligne posée à la main.
- **Tout est revérifié au moment de rapprocher** — compte, sens, montant, date, absence de communication, crédit rapproché de rien — et un même crédit ne paie jamais deux créances, même demandé deux fois au même instant.
- **Détacher** reprend un crédit rapproché à la main par erreur : seulement une ligne posée à la main, sur un crédit sans communication de créance. Le crédit redevient candidat, pour cette créance ou une autre. Ce qu'un module ajoute à cette règle (un décompte validé depuis) est le sien.
- Chaque mouvement d'une créance dit s'il a été rapproché à la main, par qui et quand, et s'il peut être détaché.

### 48.9 Hors périmètre

**Ponto** (téléchargement automatique des extraits via l'API d'Isabel) : tarif non publié, liaison DSP2 à refaire tous les 90 jours, et surtout le certificat client Ibanity, incompatible avec un logiciel libre auto-hébergé. Il fait l'objet d'une issue distincte. Écartés aussi : créer une année scoute ou un compte depuis un relevé, un récapitulatif à valider avant écriture, et un choix de compte ou de format toujours affiché.

## 49. Migration de données (module data_migration)

Le module reprend **une fois**, lors de l'adoption du site, des données que l'unité tenait sur son ancien site. Il est désactivé par défaut et ne dépend d'aucun autre module : chaque import dépend du sien. Ce chapitre décrit le socle commun (§49.1 à §49.4), puis chacun des dix imports (§49.5 à §49.14) ; l'index des formats d'archive, avec leur version et le module que chacun requiert, est `docs/formats/data-migration/README.md`. Désactiver le module, une fois la migration faite, ne supprime rien de ce qui a été importé et ne lève aucun verrou : la marque « Importé » des actualités et des courriels appartient à leur module (§49.7, §49.11).

### 49.1 Accès et disponibilité

- Une seule entrée de menu, « Migration de données », dans Configuration, colonne « Données et sauvegardes », réservée à l'administrateur du site (`superadmin`), à l'adresse `/config/migration-donnees`. Un chef d'unité (`admin`) n'y a pas accès : un import réécrit d'un coup l'historique de toute l'unité, c'est un outil de mise en service du site au même titre que la maintenance et les sauvegardes (décision du mainteneur, chantier #1142).
- L'accueil liste les imports **disponibles**, leur dernier état (« Jamais lancé », « Importé le … », « Interrompu à N % »…) et signale un import interrompu.
- Un import n'existe que si son module cible est actif : il n'apparaît pas sur l'accueil, et son adresse, ses appels AJAX et ses tranches répondent 404.

### 49.2 Le parcours commun

Chaque import suit les mêmes six étapes, sur la même page :

1. **Source** : dépôt d'un fichier ZIP par morceaux d'environ 8 Mo, jusqu'à 2 Go, avec reprise après une coupure dans le même onglet. Un import dont la source est un formulaire (le calendrier ICS) affiche son propre formulaire à la place.
2. **Analyse**, par tranches pilotées par la page. L'archive est vérifiée d'abord : chemins, liens symboliques, extensions, tailles mesurées à la décompression, manifeste, version majeure, empreinte SHA-256 de chaque fichier. Un défaut fait refuser **toute** l'archive, avec son motif, avant toute écriture, et efface le fichier. Chaque élément est ensuite classé sans rien écrire.
3. **Aperçu** : à importer, déjà présents, ambigus, ignorés avec leurs motifs et les références de l'ancien site (jamais un nom de personne), notes propres à l'import, années scoutes passées manquantes à cocher, et « Ce que l'import fera ».
4. **Confirmation** dans un dialogue. Rien n'est écrit avant. Les années cochées sont créées à ce moment, jamais l'année en cours ni une année future.
5. **Exécution** par tranches d'environ 5 secondes. Chaque élément est écrit dans sa propre transaction, avec sa correspondance. « Mettre en pause », la fermeture de la page ou dix minutes sans tranche interrompent l'import ; « Reprendre l'import » repart du curseur sans rien refaire. « Abandonner et effacer le fichier » garde ce qui est importé.
6. **Bilan** : importés, déjà présents, ignorés pour données manquantes ou non reconnues, erreurs techniques. « Relancer le même fichier » ne retente que ce qui n'a pas été importé.

Un import n'envoie aucun courriel ni aucune notification.

### 49.3 Correspondance et dédoublonnage

Le site retient, pour chaque objet importé, le quadruplet (installation d'origine, format, type d'objet, identifiant d'origine) et l'objet qu'il est devenu. Un objet déjà retenu est « déjà présent » et n'est jamais réécrit, même supprimé depuis ; seuls les évènements d'un calendrier vidé d'un coup sont oubliés (§27.5a). Les identifiants sont des chaînes, comparées octet par octet. Le format des archives est documenté pour les exporteurs dans `docs/formats/data-migration/`.

### 49.4 Conservation

Le fichier déposé est effacé automatiquement **24 heures** après le dernier mouvement de l'import, quel que soit son état : terminé, abandonné, en attente ou interrompu — **et que le module soit encore actif ou non** : le cœur du site purge lui-même ces fichiers chaque heure, si bien qu'un module désactivé une fois la migration faite ne laisse aucune archive derrière lui. Un import qui avance n'est jamais privé de son fichier. Rien n'est extrait sur le disque : les seules copies, une pièce jointe ou une image le temps de l'enregistrer, sont faites à côté du fichier déposé, jamais dans le répertoire temporaire du serveur, et effacées au début et à la fin de chaque tranche. Le fichier n'entre dans aucune sauvegarde. La correspondance du §49.3 est conservée sans limite, sauf pour les évènements d'un calendrier vidé, et ne contient aucune donnée personnelle.

### 49.5 Endroits de camp

Disponible quand le module Camps est actif. L'archive (format `scoutmagic-camp-places` 1.0.0, `docs/formats/data-migration/camp-places.md`) contient un fichier `places.jsonl`, un lieu par ligne : identifiant d'origine et nom obligatoires ; adresse, code postal, localité, pays, latitude et longitude, site web et état archivé facultatifs. Seuls les lieux sont repris : ni séjours, ni contacts, ni avis, ni prix, ni contrats, ni documents.

- **Doublons.** La correspondance du §49.3 est consultée d'abord. Ensuite, chaque lieu est comparé à ceux de Camps, **lieux archivés compris**, par la comparaison textuelle du module (nom, localité, adresse), **sans modèle de langage**. Une correspondance certaine compte le lieu « déjà présent » et ne modifie pas le lieu existant ; une correspondance possible le rend ambigu : il n'est ni créé ni fusionné, et l'aperçu (« Ambigus, non créés ») comme le bilan nomment le lieu auquel il ressemble (« Ressemble à « Ferme du Bois-Haut », Hamois »). Le nom d'un lieu n'est pas une donnée personnelle et peut apparaître au bilan. Les autres lieux sont créés.
- **Création.** Un lieu est créé avec les informations reconnues, archivé s'il l'était sur l'ancien site, et son historique dit qu'il vient de l'ancien site. Une valeur facultative qui ne convient pas (texte trop long, site web qui n'est pas en http ou https, mauvais type) est écartée, et l'aperçu compte ces lieux.
- **Coordonnées.** La latitude et la longitude sont contrôlées ensemble : si une seule est donnée, ou si l'une sort de ses bornes, les deux sont écartées et le lieu est créé quand même. Les coordonnées reprises sont marquées manuelles : le géocodage automatique ne les remplace jamais. Aucun géocodage n'a lieu pendant l'import ; un lieu sans coordonnées suit ensuite le géocodage habituel.
- Un lieu importé reste modifiable, archivable et fusionnable normalement dans Camps (§26).

### 49.6 Photos des membres

Import « Photos des membres », adresse `/config/migration-donnees/photos`. Fonction du cœur : il est proposé dès que le module est actif, sans autre module requis. Format `scoutmagic-member-photos` 1.x, décrit pour les exporteurs dans `docs/formats/data-migration/member-photos.md`.

- **Une ligne de `photos.jsonl`, une photo** : un membre par son identifiant Desk (`desk_id`), une année par son libellé, une image `images/<sha256>.<extension>` (JPEG, PNG ou WebP).
- **Membre** cherché par son identifiant Desk, anciens identifiants des fiches fusionnées compris. Introuvable : la photo est ignorée (« Membre introuvable dans ScoutMagic ») et aucun membre n'est créé.
- **Année** : une année passée absente du site est proposée à la création dans l'aperçu (§49.2) ; les photos d'une année non cochée sont ignorées.
- **Jamais d'écrasement.** Un membre qui a déjà une photo pour l'année la garde : la ligne compte parmi les « Déjà présents », et l'aperçu dit combien d'animés sont dans ce cas. Si le fichier vise plusieurs fois le même membre et la même année, seule la première ligne dont l'image est valide est prise ; les suivantes sont ignorées.
- **Contrôles** : l'empreinte annoncée par la ligne est celle que le manifeste a vérifiée ; le type réel de l'image (et non son nom), 10 Mo au plus, 16 mégapixels et 10 000 pixels de côté au plus, et une image qui se décode. Sinon la photo est ignorée avec son motif (« Image illisible »…).
- **Le traitement normal des photos de membre** : orientation appliquée, métadonnées supprimées, réencodage, vignette, fichier réservé aux visiteurs connectés. La photo s'affiche au trombinoscope et sur la fiche comme une photo ajoutée à la main, sans marque ni écran d'historique. Les photos de compte, de section et les albums ne sont pas touchés.
- **Limites** : 4 000 images par archive (le manifeste les inventorie toutes) ; au-delà, plusieurs archives du même site, qui se dédoublonnent entre elles.

### 49.7 Actualités et formulaires (module news)

Disponible si le module Actualités est actif. Format `scoutmagic-news-history` 1.0.0, documenté pour les exporteurs dans `docs/formats/data-migration/news-history.md` ; types d'objet `article` et `form`.

- **Actualités.** Chacune est créée **publiée à sa date d'origine**, sans annonce ni notification, avec son titre, son résumé s'il existe, son contenu (HTML nettoyé, ou texte en paragraphes) rangé comme celui d'une actualité écrite ici, et sa visibilité si elle est l'une des cinq du site. Une visibilité inconnue ou absente devient « Membres connectés », **jamais publique** ; l'aperçu les compte. L'image principale et les images du contenu sont enregistrées comme celles de l'éditeur (type vérifié, 5 Mo au plus, métadonnées retirées, mêmes droits d'accès) ; une image du contenu qui n'est pas dans l'archive est retirée, une image inutilisable est laissée de côté sans écarter son actualité. Une actualité sans résumé ou sans image est importée telle quelle (§32.1).
- **Formulaires.** Seules les questions sont reprises, dans l'ordre, avec leur type, leur libellé et leurs options. Le formulaire est **toujours fermé**, sans récapitulatif quotidien, sans billet, sans compte ni catégorie financière. **Aucune réponse n'est importée** : un fichier de réponses présent dans l'archive est listé comme ignoré et jamais lu. Un formulaire dont l'actualité n'est ni importée ni importable est ignoré (« Formulaire sans actualité reconnue ») ; une actualité n'a qu'un formulaire.
- **Écartés avec leur motif** : actualité sans titre, sans date de publication lisible ou datée dans le futur, pas publiée sur l'ancien site, nom de fichier différent de l'identifiant ; formulaire sans question, avec une question d'un type inconnu ou mal formée.
- **Lecture seule, pour toujours** (§32.1). Le verrou est porté par l'actualité elle-même (`imported_at`, `import_source`) et tient module de migration désactivé.

### 49.8 Calendrier ICS (module `calendar`)

« Calendrier (fichier ICS) » copie **une fois** les événements d'un agenda en ligne dans un calendrier du site. Il n'existe que si le module Calendrier est actif. C'est le seul import dont la source est un formulaire et non un ZIP : il n'a donc pas de document de format.

- **Formulaire** : « Adresse du calendrier (ICS) » (http, https ou webcal://, lu comme https), « Calendrier de destination », choisi parmi ceux que l'administrateur qui importe peut modifier, et « Importer les événements à partir du », par défaut aujourd'hui moins deux ans. La page dit « Copie unique, pas un abonnement » et que les événements récurrents ne sont pas importés. « Lire le calendrier » télécharge le fichier.
- **Téléchargement** : par le seul outil de récupération du site (SECURITY.md §17), adresses internes refusées à chaque redirection. Le fichier doit commencer par `BEGIN:VCALENDAR` (une page web ou une image est refusée sur son type, mais un calendrier servi en `text/plain` ou sans type est accepté) et faire au plus 5 Mo ; au-delà, il est refusé et non tronqué. Une adresse qui ne répond pas, une page web ou un fichier illisible renvoient au formulaire avec un motif. L'adresse n'est pas conservée, seulement son empreinte SHA-256 et le nom de son hôte.
- **Lecture** par la bibliothèque `sabre/vobject`, événement par événement (un fichier de 5 Mo lu d'un bloc dépasserait la mémoire de l'hébergement).
- **Exclus**, chacun avec son motif à l'aperçu et au bilan :
  - tout événement porteur de `RRULE`, `RDATE`, `EXDATE` ou `RECURRENCE-ID` (« Événement récurrent, exclu »), sans exception ;
  - un événement antérieur à la date minimale, jugé sur son jour de début à Bruxelles ;
  - un événement annulé (`STATUS:CANCELLED`) ;
  - un événement illisible ou incomplet : sans UID, sans début, sans titre, avec une date invalide, un fuseau inconnu, une fin avant le début (y compris, à l'heure de Bruxelles, un événement qui commence dans la première heure du passage à l'heure d'hiver et finit dans la seconde : il se lit 02:45 puis 02:15 le même jour, ce que le calendrier refuse à l'écriture), un texte hors UTF-8, plus de 256 Kio, ou un UID déjà vu dans le fichier.
- **Heures** : converties à Europe/Brussels (une heure sans fuseau est lue comme heure de Bruxelles). Les fuseaux renommés depuis (Inde, Groenland, Myanmar) sont lus sous leur nom actuel, qu'ils soient donnés par leur ancien nom ou par un numéro Exchange : un calendrier est lu de la même façon sur tout hébergeur. Un événement en date seule devient « toute la journée » ; la date de fin exclusive de l'ICS devient la date de fin inclusive du calendrier. Le titre est ramené à 200 caractères, le lieu à 255, et une description HTML devient du texte.
- **Dédoublonnage** sur (empreinte de l'adresse, empreinte de l'UID ; l'UID lui-même n'est pas conservé, car il peut contenir une adresse électronique) : la même adresse relue, même en webcal://, trouve ses événements « déjà présents », quel que soit le calendrier choisi la seconde fois — sauf ceux d'un calendrier vidé depuis (§27.5a), qui sont importés à nouveau. L'aperçu et le bilan désignent un événement par son jour et son rang dans le fichier (« 19/04/2025 · événement n° 9 »), jamais par son titre ni par son UID.
- **Écriture** par l'interface `Modules\Calendar\Api\CalendarImportWriterInterface` : les droits du compte qui importe sur le calendrier choisi sont recalculés depuis son compte à l'analyse et à chaque écriture, y compris l'année scoute dans laquelle ses sections sont lues (la sienne, jamais celle de la personne qui fait avancer l'import) ; un calendrier devenu non modifiable fait ignorer l'événement (« Calendrier de destination non modifiable »). L'événement est créé **sans** notification « Nouvelle activité », sans rétrospective automatique, et sans rappel s'il est passé ; un événement à venir reçoit les rappels de tout événement.
- **Titre** : le nom du calendrier de destination, entre crochets au début du titre (« [Dauphins] Réunion »), est retiré, puisque les flux l'ajoutent eux-mêmes (§27.5b). Seuls sont reconnus le nom de la section ou son code Desk, ou le nom du calendrier supplémentaire, sans égard à la casse, aux accents ni à la ponctuation. Tout autre texte entre crochets (« [Annulé] », une autre section, un ancien nom) reste, et un titre n'est jamais vidé. Les événements importés avant cette règle ont été nettoyés de la même façon, une seule fois ; ceux dont le début entre crochets n'est pas reconnu sont comptés au journal, par jour et calendrier, sans leur titre.
- L'aperçu indique le calendrier de destination, la conversion des heures et le nombre d'événements antérieurs, récurrents et illisibles.

### 49.9 Galeries photo (import `galeries`)

Disponible si le module `gallery` est actif. L'archive (format `scoutmagic-gallery-links` 1.0.0, documenté dans `docs/formats/data-migration/gallery-links.md`) liste dans `albums.jsonl` les albums que l'ancien site montrait par un lien. Chacun devient un **album externe** ordinaire de la Galerie (§33), sans badge ni verrou ; aucune photo n'est copiée.

- **Aucune notification** « Nouvel album » : l'album est créé par l'interface `Modules\Gallery\Api\ExternalAlbumWriter`, sans le service qui notifie. Son auteur est l'administrateur qui importe.
- **Section** par code Desk (D10). Sans code, l'album est visible de toute l'unité ; un code inconnu fait ignorer l'album (« Section sans correspondance »), jamais élargir sa visibilité.
- **Année scoute** : celle du fichier, sinon celle de la date de l'album (obligatoire). Une année passée absente est proposée à la création ; un album d'une année non cochée est ignoré, jamais rangé dans l'année en cours.
- **Page de l'album** : son titre, sa description et son image Open Graph sont relus **pendant l'exécution seulement**, un album par tranche, par le même outil de récupération protégé que les albums ajoutés à la main. L'aperçu l'annonce (« Comptez environ deux secondes par album »). Le titre du fichier l'emporte ; sans titre dans le fichier, celui de la page est pris ; sans aucun des deux, l'album est ignoré. Une page illisible laisse les seules données du fichier.
- **Dédoublonnage** : en plus de la correspondance (§49.3), une adresse déjà connue de la Galerie, comparée avec le schéma et l'hôte en minuscules et sans fragment, rend l'album « déjà présent ». L'album existant n'est pas modifié.
- Les albums externes désactivés dans la configuration de la Galerie font ignorer chaque album.

### 49.10 Inscriptions de l'année suivante

Import « Inscriptions de l'année suivante » (`inscriptions`, format `scoutmagic-next-year-registrations` 1.x, `docs/formats/data-migration/next-year-registrations.md`), proposé tant que « Inscriptions » (`registration`) est actif. Il reprend les **nouvelles** demandes d'inscription encore en cours sur l'ancien site — jamais les réponses à une campagne de réinscription — comme des demandes ordinaires du §17.

- **L'année scoute visée** est nommée par chaque demande et doit déjà exister : elle n'est jamais déduite d'une date et cet import ne la crée jamais. L'aperçu la nomme, avec le nombre de demandes par statut.
- **Les règles du formulaire public** (§17, un validateur partagé par les deux) : une demande à laquelle manque un champ que le formulaire exige, ou qui porte une valeur qu'il refuse, est ignorée, et le bilan nomme le champ (« Champ obligatoire manquant : téléphone »). L'import ne demande ni l'acceptation de la politique de confidentialité de ce site, ni la réponse sur une ancienne unité, que l'ancien site n'a peut-être jamais posée.
- **Le statut** est `pending`, `accepted`, `refused`, `withdrawn` ou `encoded`, écrit une fois, tel quel ; toute autre valeur fait ignorer la demande, jamais convertie. `encoded` n'est repris qu'avec un membre Desk présent sur le site et lié à aucune autre demande. Sont conservés : la date de réception historique, le motif de refus, les sections souhaitée et prévue et la catégorie de cotisation (par code Desk ; un code inconnu est laissé de côté), les notes internes, l'ancienne unité, les frères et sœurs (par identifiant Desk ; un membre introuvable est laissé de côté) et les adresses secondaires dans leur état (`valid` ou `pending`).
- **Rien n'est envoyé** : ni accusé de réception, ni alerte à l'unité, ni e-mail de décision, ni confirmation d'adresse, ni lien de suivi. Chaque demande reçoit un jeton de suivi natif, envoyé à personne ; celui de l'ancien site n'est jamais repris. Une demande acceptée, refusée ou encodée est marquée « Communiquée par l'ancien site » (§17.2) : sa famille voit la décision tout de suite.
- **Doublons** : une demande déjà importée (par son identifiant sur l'ancien site) est « déjà présente » et jamais modifiée. Celle qui ressemble à une demande déjà déposée pour le même enfant et la même année est importée quand même et signalée « doublon possible » dans la liste, comme une famille qui aurait déposé deux fois (§17) ; l'aperçu les compte.
- **Après l'import**, les demandes suivent le parcours ordinaire — décisions, acceptation automatique, rapprochement avec Desk — sans marque « Importé ».

### 49.11 Historique des courriels (module mass_mail)

Import « Historique des courriels », disponible si le module Envoi de mails est actif. Archive au format `scoutmagic.email-history` 1.0.0 (`docs/formats/data-migration/email-history.md`) : un fichier par courriel sous `communications/`, les corps sous `content/` et les pièces jointes sous `attachments/`.

- **Ce qui fait un courriel** : un sujet, un contenu (HTML ou texte), une date d'envoi avec fuseau et une adresse d'expéditeur. Sans l'un d'eux, le courriel est ignoré avec son motif (« Sans sujet », « Sans contenu », « Sans date d'envoi », « Sans expéditeur »…). Tout le reste est facultatif.
- **Section (D6)** : si l'adresse d'expédition est celle d'une section, le courriel lui est rattaché ; sinon il va au Staff d'U. L'adresse et le nom d'expéditeur d'origine sont conservés, chiffrés, et affichés tels quels.
- **Destinataires** : facultatifs. Chaque adresse connue devient un message dans son état d'origine : « Accepté par le serveur d'envoi », « Erreur » ou « Inconnu » — jamais « Remis », et jamais « En attente ». Un identifiant Desk relie le courriel à la fiche du membre (alias de fusion compris) ; un identifiant inconnu est ignoré, sans créer de membre. Le nom de la liste d'origine est gardé comme simple texte : les destinataires ne sont jamais recalculés depuis l'annuaire actuel.
- **Publipostage (D3)** : un seul courriel, avec son texte modèle ; les versions personnalisées ne sont pas reprises.
- **Contenu et pièces jointes** : le HTML est nettoyé comme tout courriel du site. Une pièce jointe dont l'empreinte, le type réel ou la taille ne conviennent pas (PDF ou image, 10 Mo) est ignorée, et le courriel importé sans elle. Un courriel ne lit pas plus de **20 pièces jointes ni plus de 25 Mio** de pièces jointes dans l'archive : au-delà, les suivantes sont écartées sans être lues et le courriel est importé sans elles — l'aperçu et le bilan disent combien, et un courriel anormal ne bloque plus l'import. Une image intégrée (`cid:`) est reprise comme pièce jointe si elle est fournie comme telle.
- **Dédoublonnage** : la correspondance du §49.3 (type d'objet `email`), et en plus la provenance que le module Envoi de mails garde sur le courriel lui-même : une relance ne duplique rien, même sans sa correspondance.

**Dans Envoi de mails**, un courriel importé porte le badge « Importé » dans la liste, la composition, le suivi et sur la fiche des animés concernés, avec le bandeau « Élément historique en lecture seule ». Il n'a ni formulaire, ni pièce jointe modifiable, ni bouton « Renvoyer ». Le serveur refuse de le modifier, de le supprimer, d'en changer les pièces jointes, d'en lancer l'envoi ou d'en renvoyer un message. Ce verrou est porté par le courriel lui-même : désactiver la migration de données ne le lève pas. Sur la fiche d'un animé, un courriel importé est daté de son envoi d'origine. Il n'y est marqué « Non envoyée » que si l'ancien site a enregistré l'échec de tous les messages de cet animé, et sa page précise que c'est d'après l'ancien site : un statut inconnu n'est jamais un échec.

### 49.12 Adresses e-mail secondaires (import `adresses-secondaires`)

Import « Adresses e-mail secondaires », adresse `/config/migration-donnees/adresses-secondaires`. Fonction du cœur : il est proposé dès que le module est actif, sans autre module requis. Format `scoutmagic-member-emails` 1.x, décrit pour les exporteurs dans `docs/formats/data-migration/member-emails.md` (issue #1766).

- **Une ligne de `emails.jsonl`, une adresse** : un membre par son identifiant Desk (`desk_id`, chaîne), l'adresse (`email`), et si l'ancien site l'a gardé le moment où elle a été ajoutée (`added_at`, ISO 8601 avec fuseau).
- **Membre** cherché par son identifiant Desk, anciens identifiants des fiches fusionnées compris. Introuvable : l'adresse est ignorée (« Membre introuvable dans ScoutMagic ») et aucun membre n'est créé.
- **Une adresse importée est confirmée, sans courriel.** Elle devient une adresse secondaire `valid` (`confirmed_at` = le moment de l'import, `created_at` = `added_at` s'il est valide et passé, sinon l'import) : elle reçoit les messages du membre et **permet de se connecter à son nom**, sans que son titulaire ait cliqué sur un lien. C'est la seule exception à la confirmation de ce chapitre (§39) et c'est une décision du mainteneur, qui fait confiance à l'ancien site ; l'aperçu l'écrit en avertissement et le document du format demande de n'exporter que des adresses en service. Aucun courriel de confirmation ni alerte de sécurité (#1531) n'est envoyé, et le domaine n'est pas vérifié (aucune requête réseau).
- **Mêmes règles qu'un ajout à la main** (`Core\Member\ImportedMemberEmailWriter`) : adresse normalisée (espaces retirés, minuscules) et valide, 254 caractères au plus, une ligne par adresse et par membre, jamais l'adresse Desk actuelle du membre (« Déjà l'adresse principale du membre (Desk) »), **5 adresses secondaires au plus** par membre en comptant celles que l'import vient d'ajouter dans la même exécution (« Plus de 5 adresses secondaires pour ce membre »).
- **Jamais d'écrasement.** Une adresse que le membre a déjà, quel que soit son état (confirmée, à confirmer, désactivée), est « déjà présente » et laissée telle quelle : l'import ne confirme pas une adresse en attente et ne réactive pas une adresse retirée ; l'aperçu dit combien de lignes sont dans ce cas. Une adresse répétée dans le fichier pour le même membre est importée une fois, les suivantes sont ignorées (« Adresse en double dans le fichier »).
- **Dédoublonnage** : la correspondance du §49.3, type d'objet `email` et identifiant `<desk_id>/<empreinte à clé de l'adresse normalisée>` (l'index aveugle du site, jamais une empreinte sans clé qu'on pourrait recalculer pour tester une adresse supposée) — le site ne garde jamais l'adresse dans la table de correspondance. Une relance, ou une archive plus récente du même site, n'ajoute rien de ce qui a déjà été importé, même si le membre a retiré l'adresse depuis.
- **Journal** : une ligne `member_email_imported` (catégorie `core`, niveau `security`, car c'est une voie d'accès) par adresse importée, avec l'identifiant du membre et celui de la ligne, jamais l'adresse. Le bilan nomme la ligne (`desk 004518 · ligne 12`) et le motif, jamais l'adresse.
- **Limites** : 50 000 lignes (au-delà l'archive est refusée), 16 Mio décompressés, 16 Mio d'archive ; seuls les fichiers `json` et `jsonl` sont admis.

### 49.13 Catégories et commentaires des mouvements (import `finances`, module finance)

Import « Catégories et commentaires des mouvements », adresse `/config/migration-donnees/finances`, proposé quand le module Finances est actif. Format `finance-movement-notes`, décrit pour les exporteurs dans `docs/formats/data-migration/finance-movement-notes.md` (issue #2074).

- **La source est un classeur Excel**, déposé dans le formulaire de l'étape 1 : le fichier qu'une page Finances exporte, tel quel, sans ZIP ni manifeste (10 Mo, 20 000 lignes de mouvements au plus ; seule la première feuille est lue, sur 40 000 lignes au plus, vides comprises). Ses colonnes sont reconnues par leur intitulé (casse, accents et ordre indifférents), les autres sont ignorées. Obligatoires : « Numéro de compte », « Date », « Montant », et au moins l'une de « Catégorie » ou « Commentaires ». Facultatives : « Séquence », « Contrepartie », « Communication », « Détails » — cette dernière avec « Communication » seulement, sans laquelle la référence du payeur ne se distingue pas de celle de la banque. Un fichier illisible, sans ces colonnes, avec une colonne en double, vide ou trop long est refusé en entier, avant toute écriture. Une date ou un montant qui ne se lit pas avec certitude n'est jamais deviné : la ligne est ignorée (« Ligne illisible : … »).
- **Par la référence bancaire d'abord (issue #2222).** Quand « Détails » porte la référence que BNP Paribas Fortis y écrit (`REFERENCE BANQUE : …`), lue exactement comme l'import des extraits BNP la lit pour identifier le mouvement (§48 ; le dernier marqueur, jamais celui du payeur, tous ses chiffres gardés comme texte), la ligne désigne **le seul mouvement des comptes de son IBAN**, archivés compris, **qui porte cette référence**, quel que soit son exercice : ni la date, ni le montant, ni la contrepartie, ni la communication, ni la séquence n'interviennent. Aucun : ignorée (« Aucun mouvement de ce compte ne porte cette référence bancaire »), **sans repli** sur la voie suivante, qui pourrait désigner une autre opération. Plusieurs : ambiguë (« Plusieurs mouvements portent cette référence bancaire »). Un marqueur que la banque n'a pas écrit en entier — celui du payeur seul, un intitulé sans chiffres, des chiffres arrondis par un tableur — est signalé (« Référence bancaire illisible dans la colonne « Détails » ») et jamais deviné. Un mouvement importé d'un CODA ne porte pas cette référence : il n'est retrouvé que par une ligne sans « Détails » exploitable.
- **Il ne crée ni mouvement ni compte** — seulement les catégories inconnues, ci-dessous. Une ligne sans référence bancaire cherche le mouvement **déjà importé** des extraits bancaires (§48) qu'elle désigne : un compte du site qui porte l'IBAN, archivé ou non, le même montant au centime et du même signe, la même date — à défaut de mouvement à cette date, 3 jours d'écart au plus, un CODA et un export de la banque ne datant pas toujours de même un mouvement —, puis, s'il reste plusieurs candidats, l'IBAN de contrepartie, puis la communication. Un seul candidat : la ligne s'applique. Aucun : ignorée (« Aucun mouvement correspondant dans ScoutMagic », « Compte inconnu dans ScoutMagic »). Plusieurs : ambiguë (« Plusieurs mouvements correspondent ») et rien n'est écrit. Deux lignes du fichier indiscernables (même compte, date, montant, contrepartie et communication) sont ambiguës toutes les deux, comme deux lignes du même IBAN et de la même référence bancaire (« Une autre ligne du fichier porte la même référence bancaire »), où qu'elles soient dans le fichier. De même, deux lignes différentes qui retrouvent le même mouvement, par l'une ou l'autre voie (« Une autre ligne du fichier désigne le même mouvement ») : la seconde écraserait la première, aucune n'est appliquée. Le fichier entier est relu à chaque tranche, de sorte que cela vaut d'une tranche à l'autre.
- **Ce qui est remplacé**, par l'une ou l'autre voie. Une cellule remplie remplace la catégorie ou le commentaire du mouvement, **même choisis ou saisis à la main** — l'aperçu et la confirmation le disent ; une cellule vide (ou d'espaces) les laisse, chaque champ indépendamment. Le commentaire est remplacé en entier, chiffré comme toujours. La catégorie, cherchée par son nom parmi les catégories actives, devient un **choix manuel** (`category_source = manual`) : ni les règles, ni l'IA, ni une créance (§48.5) ne la changent ensuite. La même catégorie, posée jusque-là par une règle, l'IA ou une créance, est donc réécrite pour devenir ce choix manuel. Rien d'autre du mouvement ne change : montant, date, libellé, contrepartie, exercice, reçus, imputations.
- **Une catégorie inconnue est créée**, active, sous le nom que le fichier lui donne, par la première ligne écrite qui la porte, et journalisée comme une catégorie créée dans la configuration (`category_created`, origine `data_migration`). Toute catégorie du fichier, quelle que soit sa position, est reprise ou créée (issue #2222). L'aperçu nomme chaque catégorie à créer avec son nombre de lignes, parmi les cinquante premiers noms de catégorie du fichier ; au-delà, il compte leurs lignes sans les nommer, et elles sont créées de même. Quand une catégorie **désactivée** porte déjà ce nom (ou plusieurs), la catégorie du mouvement ne change pas, le commentaire s'applique quand même, et une ligne au commentaire vide est ignorée. Rien n'est créé pour une ligne qui n'est pas écrite.
- **Écartées d'office** : « Séquence » à `0`, un mouvement non finalisé sur l'ancien site (« Mouvement non finalisé sur l'ancien site ») ; une ligne sans catégorie ni commentaire (« Rien à reprendre sur cette ligne »).
- **Redéposer.** Chaque dépôt est une source nouvelle : un export plus récent réexamine chaque ligne, et la règle de l'import compte « déjà présente » une ligne dont le mouvement a déjà cette catégorie et ce commentaire. « Relancer le même fichier » ne réapplique rien. Un fichier redéposé remplace aussi ce qui a été saisi dans ScoutMagic entre-temps : l'aide le dit.
- **Aucun effet de bord** : ni courriel, ni notification, ni recatégorisation automatique. Le module Finances écrit, par mouvement modifié, la même ligne de journal que la page des mouvements (`movement_updated`), avec l'origine `data_migration` et ce qui a changé, jamais le commentaire, un montant ni un nom. Le bilan désigne une ligne par son numéro dans le fichier, sa date et son montant (`ligne 3 · 05/12/2026 · 82,00 €`). Le nom d'une catégorie inconnue, tel que le fichier l'écrit, est gardé avec les compteurs de l'import pour que l'aperçu le nomme — pour les cinquante premiers noms de catégorie du fichier au plus ; au-delà, les lignes sont comptées sans être nommées ; la colonne « Détails » sert à lire la référence bancaire et n'apparaît ni au bilan ni au journal ; un nom de catégorie est une rubrique de la comptabilité, jamais une donnée sur une personne ; un mouvement retiré entre l'analyse et l'écriture compte comme une erreur, retentée à la relance, jamais comme importé. Seul un fichier reçu avec la requête est lu, jamais un chemin écrit dans le formulaire.
- **Accès** : celui du module (§49.1), le superadministrateur seul, qui voit tous les comptes ; la règle du trésorier de section (§28) ne s'y applique pas.

### 49.14 Campagnes de paiement (import `campagnes`, module finance)

Import « Campagnes de paiement », adresse `/config/migration-donnees/campagnes`, proposé quand le module Finances est actif. Format `scoutmagic-payment-campaigns` 1.x, décrit pour les exporteurs dans `docs/formats/data-migration/payment-campaigns.md` (issue #2273).

- **Seules les campagnes encore ouvertes** de l'ancien site, dont les familles ont déjà reçu la communication structurée. Une campagne importée est toujours ouverte ; elle n'a pas de classeur Excel et n'a été annoncée à personne. L'archive désigne le compte par son IBAN et la catégorie Finances par son nom, créée si aucune ne le porte.
- **La communication est reprise telle quelle**, jamais recalculée (§48.6). Invalide : la ligne est ignorée (« Communication structurée invalide »). Déjà donnée à une créance du site, supprimée ou non, ou portée par deux lignes de l'archive : ambiguë, rien n'est écrit.
- **Une campagne par catégorie.** L'ancien site donnait à un membre la même communication chaque année pour une même catégorie : un virement ne dit pas laquelle de deux campagnes il paie. Deux campagnes de la même catégorie dans l'archive sont donc ambiguës toutes les deux.
- **Aucun mouvement antérieur au début de la campagne ne la paie** (`reconcile_from`). Les mouvements bancaires déjà importés qui portent la communication et datent d'au moins ce jour paient la ligne ; les plus anciens reçoivent une imputation de 0 centime, que le rapprochement automatique ne reprend jamais. Cela vaut pour les mouvements présents à l'import : **les extraits de toute la période se chargent avant**. Un mouvement chargé ensuite et daté d'avant la campagne est rapproché comme un autre s'il date de l'année scoute en cours ou de la précédente.
- **Ni montant reçu, ni statut** : ils se déduisent des mouvements. Une ligne clôturée à la main sans être soldée (`waived`) devient une créance abandonnée.
- **Chaque ligne est un élément** : un membre par son identifiant Desk, fiches fusionnées comprises, un montant en centimes entiers (de 1 centime à 5 000 €), une note de trésorier et des champs de publipostage facultatifs. Une ligne écartée n'empêche pas les autres, contrairement à un classeur déposé dans Finances. Une campagne peut donc avoir moins de lignes que l'archive ; relancer le même fichier ajoute celles qui manquent, sans rien réécrire. Une ligne dont la campagne n'est ni importée ni importable est ignorée (« Campagne inconnue »).
- **L'aperçu** dit combien de lignes ont déjà un virement et combien n'en ont pas, combien seront abandonnées, et en avertissement combien de virements sont écartés parce que trop anciens. Aucune ligne payée : il rappelle de charger les extraits d'abord.
- **Dédoublonnage** : la correspondance du §49.3, types d'objet `campaign` et `row`.
- **Journal** : `campaign_imported` par campagne, puis les imputations et les abandons comme s'ils étaient faits à la main (§48.8). Ni le journal ni le bilan ne citent une communication, une note ou un nom : le bilan donne l'identifiant de l'ancien site.
- **Limites** : 20 campagnes, 5 000 lignes, 2 Mio par fichier ; trois fichiers en tout, `json` et `jsonl` seulement.
