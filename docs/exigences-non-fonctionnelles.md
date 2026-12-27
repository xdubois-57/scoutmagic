# Non-functional requirements

Numbers, not prose. Everything on this page is a figure something else
reads: a review that has to answer "is that fast enough?", an alert that
has to answer "is that too full?", a default that has to answer "how
often?".

**A figure here is a decision, not a measurement.** It is what the project
commits to, and the thing to change when reality proves it wrong — never
the thing to quietly stop checking. When a change makes one of these
numbers unreachable, the number moves in the same pull request, with the
reason written next to it.

The target installation this whole page describes: **one Belgian scout
unit, on shared hosting, administered by a volunteer who passes by once a
week.** Not a fleet, not a datacentre, and nobody watching a dashboard.

---

## 1. Sizing target

| Figure | Value | Where it comes from |
|---|---|---|
| Members per scout year, typical | 178 | What `tests/fixtures/reference-dataset/`'s **committed** exports actually hold: 176 / 178 / 178 distinct `Tiers` across its three years, matching that fixture's own `README.md` |
| Members per scout year, design ceiling | 500 | `Core\Member\Service\MemberSearchService` reasons explicitly in "a few hundred members"; twice that is the point past which its in-memory, decrypt-everything search stops being defensible |
| Scout years kept online | 5 | Same docblock: "across five scout years it is five times the AES work" |
| Members in the whole database, ceiling | 2 500 | 500 × 5, the two rows above |
| Photos published per scout year | 800 | Roughly ten albums — camp, weekends, a few section outings. `gallery_max_media_per_album` (200) is a ceiling per album, not a typical figure |
| Stored bytes per photo | 2 MiB | **Three renditions are kept, not one**: `Modules\Gallery\Service\ImageProcessingService` writes large (`gallery_photo_max_dimension`, 3000 px, q90), medium (1200 px, q85) and thumb (300 px, q80), and `ProcessPhotoHandler` deletes only the original |
| Gallery volume expected | 8 GiB | The two rows above, over five years |
| Backups and attachments | 2 GiB | Around ten retained archives at roughly 150 MiB each — a `full_no_gallery` archive carries `vendor/`, which dominates it — plus five years of receipts, rental documents, mail attachments and member photos |
| `storage/` total expected | 10 GiB | The sum of the two rows above, and nothing else |

Three things that figure has to be read with.

**Video is not in it, and can dwarf it.** `gallery_max_video_upload_mb`
defaults to 2 048, so a dozen camp videos outweigh five years of photos.
A unit that publishes video sizes its hosting for video; nothing here
predicts that for them.

**No archive includes the gallery any more, and the sum is simpler for
it.** A file archive contains `storage/` minus every directory declared as
a storage location (D10 of the storage chantier, `ARCHITECTURE.md`
§8.109), and `storage/gallery` is one on every installation. So the row
above is the gallery itself, once, and not the gallery plus a copy of it —
which is also why the cross-family cap that used to keep exactly one
gallery-bearing archive was removed rather than adjusted. What protects
the gallery instead is the location's own copy (IT-04), whose destination
is another location and whose size is therefore somebody else's disk.

**10 GiB is more than the cheapest shared hosting gives**, which is the
point rather than an oversight: a unit keeping five years of gallery
online needs a plan sized for it, or it keeps fewer years online, or it
moves the gallery to object storage
(`Modules\Gallery\Service\Storage\ObjectStorageBackend`). Saying so is
what makes the disk block on Configuration > Maintenance worth reading —
and the declared quota worth filling in.

Past the ceiling the site is not expected to fail — it is expected to get
slow in the way §2 describes, and that is the signal to revisit the search
architecture rather than the hosting.

## 2. Rendering budget

Server-side render time, measured by `Core\Debug\RequestTimeline` on the
shared hosting described above, at the sizing ceiling of §1. These are the
numbers a timeline is read against; without them "is that slow?" has no
answer a review can hold anyone to.

| Page class | Budget | Examples |
|---|---|---|
| Ordinary page | **500 ms** | Home, a section's page, the calendar, a member's page |
| Costly page | **2 000 ms** | Member search across past years, statistics, « Justesse des tarifs », the invoice report |
| Background task pass | **20 s** | One `SchedulerRunner` pass; the budget `Core\Notification\Task\SendNotificationsHandler` already works under, and the shape every long task reuses (do some, reschedule the rest) |

Two figures that bound the ones above, and that come from the host rather
than from this project:

| Constraint | Assumed value |
|---|---|
| `max_execution_time` on shared hosting | **30 s**, and never more than 120 s |
| PHP memory limit | **128 MiB** |

A feature that cannot finish inside `max_execution_time` does not get a
bigger budget: it gets split into passes that reschedule themselves. The
mail collection starts no message after 10 s and leaves the rest to the next
pass, which a scheduled one brings forward to five minutes later (#2102).

A file or a message written by a stranger is refused, or handled in a child
process, before it can exceed the memory limit: 8 MB is the largest message
collected by default, since reading one takes about ten times its size.

## 3. Recovery objectives

| Objective | Value | What it means |
|---|---|---|
| RPO — maximum data loss accepted | **7 days** | A restore may lose at most one week of the unit's work. This is what fixes the target default frequency of scheduled backups at *weekly* — **`backup_auto_frequency` still ships as `monthly`**, which is issue #286 |
| RTO — target time to service | **4 hours** | From "the site is gone" to "the site answers again", by a volunteer following the help topic, on a host they may have to sign up with that morning |
| Off-site copies | **at least 1** | A backup that only exists on the server that died is not a backup |
| Restorable on a *new* installation | **required** | A backup restorable only onto the installation that made it does not meet the RTO above in the one scenario that matters |

The last row is why the portable backup exists at all: an archive without
`storage/keys/master.key` restores onto this installation and nowhere
else.

## 4. Alert thresholds

Every operational check is *armed* or *triggered*, and only ever
re-arms below a **strictly lower** value than the one that triggered it.
Without that gap, a value oscillating around a single threshold notifies
on every scheduler pass, and the alert is switched off within days.

| Check | Triggers at | Re-arms at |
|---|---|---|
| Disk usage | 85 % | 75 % |
| Age of the last successful backup | 10 days | 3 days |
| Age of the last real cron pass | 48 h | 6 h |
| Failed e-mail sends, over a 24 h window | 5 | 0 |
| A request answered without encryption | seen | none seen for 24 h |
| Stored backups that cannot be re-read | 1 | 0 |
| A portable backup left on the server | present for 7 days | deleted |
| Age of the last successful off-site backup | 10 days | 3 days |
| Off-site storage quota used | 90 % | 80 % |
| A witness file the web server must refuse (issue #2104) | served | every witness refused |
| The daily self-check of the web server's rules | could not run | ran |

The backup-integrity row is the other one that is not really a level, and
for a different reason: a backup that cannot be read is not a quantity
drifting across a boundary but a copy of the unit's work that no longer
exists. There is no count of them small enough to tolerate, so the pair is
one and zero, and the re-arm is the meaningful half — nothing repairs a
truncated archive, so the alert goes quiet when the last unreadable one
has been deleted. Backups taken before the digests existed are
`unverifiable` and are never counted: firing on them would light the alert
on the first pass of every installation that upgrades into it.

The portable-backup row is the only one whose subject is a **success**.
Every other check here reports something failing or drifting; this one
reports an archive that was produced perfectly and then left where it was
written. The archive carries `storage/keys/master.key`, so a copy still in
`storage/` is the site's encryption-at-rest sitting in a file next to the
database it protects, on the server the backup exists to outlive. Seven
days rather than one, because an operator who takes a backup on Sunday and
downloads it the following Saturday has done nothing wrong; the re-arm is
"deleted" because there is nothing left to measure once it is gone
(`Core\Alert\Check\PortableBackupLingerCheck`).

The HTTPS row is the one whose trigger side is not a number, and it is the
rule's limit case rather than an exception to it. Every other check watches
a level that drifts and has to decide how far it must come back; that one
watches an event — a request answered in clear, seen as it happens — so the
trigger is the event and the only number left is how long the site has to
stay quiet before the alert believes it. A site answering on *both* schemes
therefore never goes quiet, which is the right answer and not a tolerated
one: it is still handing passwords to the network.

Read the backup-age rows together with §3. A 10-day alert only makes sense
on top of a weekly scheduled backup, which is the RPO's other half — one
missed run plus the time an upload takes, and no more.

That half **is** shipped: `backup_auto_frequency` defaults to `weekly`, and
it had to change in the very commit that turned this alert on. A monthly
default would have left the alert *triggered* on a default installation two
thirds of the time — D1's own extinction mechanism, aimed at the alert it
exists to protect — so the two landed together (issue #286).

The **off-site** row carries the same two numbers as the local one on
purpose, and it is the more important of the two: in the scenario the RPO
is actually about — the server is gone — the off-site copy's staleness
*is* the realised data loss, so letting it drift further than the local
copy would be tolerating exactly what §3 refuses.

Both off-site rows are **not measured at all** on a site with no
destination connected, and the reading comes back *re-armed* rather than
*inconclusive*. Off-site sending is something a unit chooses to set up: one
that has not is not failing at anything, and an alert every installation
carried from its first day is an alert nobody reads. Re-armed rather than
inconclusive because inconclusive leaves the last reading standing for
ever — an operator who disconnects a destination precisely because they are
retiring it would be left with a permanent alert about a backup that is
never coming, and nothing able to clear it.

The off-site **quota** row sits higher than the disk row (90/80 against
85/75) for a reason that is a judgement and not an oversight: running out
of room on the server breaks the site — an upload refused, a write
truncated half way — while running out of room on the destination costs the
next send and nothing else, with every archive already there still
readable. What earns it an alert at all is that it is otherwise invisible:
nobody looks at the free space of a Drive they set up two years ago, and
the send that fails does so on the night it was needed.

Notification and attention point read the same check, run once. The
notification says "this has just tipped over"; the attention point says
"this is still true".

## 4bis. Backup retention

How many backups the server keeps, **per family**. The family is deduced
from the type and never stored (`Core\Maintenance\BackupFamily`).

| Family | Types | Setting | Default |
|---|---|---|---|
| Manual | `database`, `full_config`, `full_no_gallery`, `full_with_gallery` | `backup_keep_manual` | 3 |
| Scheduled | `auto_backup` | `backup_keep_scheduled` | 3 |
| Pre-operation | `auto_update`, `auto_reset` | `backup_keep_operational` | 3 |
| Portable | `portable` | **none** | 1 |

**The portable family has no setting at all**, and that is the mechanism
rather than an omission: `BackupFamily::quotaSettingKey()` returns null for
it, so the settings table is never consulted and no row — hand-written,
restored from an older site, or invented by a later version — can raise the
number. Every other family's quota is an administrator's to choose because
those are copies of the site and somebody with the disk for more of them is
entitled to more. This one carries `master.key`: the second copy is a
second liability sitting on the very server the backup exists to survive.

**There used to be one cap across all families** — a single archive
containing the photo gallery, not configurable — and IT-03 of the storage
chantier removed it along with the thing it weighed. No archive carries a
declared storage location any more (D10, `ARCHITECTURE.md` §8.109), so no
archive is gallery-sized and every family now reaches the number its
setting promises. A run of **resets** used to stop at one whatever
`backup_keep_operational` said; it reaches three like the rest.

**`full_with_gallery` is no longer produced and is still in the table
above.** Rows written before it was retired still carry it, and narrowing
the column is not available: the schema is applied by a pure differ with
no data-migration step, and under `STRICT_TRANS_TABLES` an `ALTER`
dropping a value a row still holds is refused — the migration would then
abandon and report itself broken on the Maintenance page. Classifying it
as *Manual* is what keeps those rows counted and purged rather than kept
for ever.

One number for everything was the previous rule, and it kept the wrong
backups: the automatic ones outnumber the deliberate ones on any
installation actually being maintained, so three consecutive updates
evicted the full backup an administrator had taken five minutes earlier.
A single ordered list keeps the noise and drops the signal.

The gallery cap is the one that decides whether the disk holds. Two
gallery archives are routinely more than every other backup combined,
which is also why that one is not a setting: an administrator who wants
a second copy has somewhere better to put it than the server it is
meant to survive.

Only a **completed** backup counts towards a quota or the cap. A row is
inserted `pending` before its background job runs and a failed job leaves
it behind with no file, so counting every row let an empty failure evict
the archive that had actually succeeded. One failure per family is kept —
it is what says the backup stopped working — and rows still being written
are never removed.

Purging runs **on creation and nowhere else**, and only for the family
just written. At boot or during a migration, an installation holding
five backups would watch two of them vanish in the middle of an update
nobody connected to retention.

## 5. Technical baseline

| Item | Requirement |
|---|---|
| PHP | **>= 8.4** (`docs/installation.md` § Prérequis) |
| MySQL | **>= 8.0**; the reference production installation is **MariaDB 10.11** and both engines are supported (`AGENTS.md` § Database) |
| PHP extensions | `openssl`, `pdo_mysql`, `zip` (with libzip crypto support for encrypted archives — `BackupService::supportsZipEncryption()` degrades cleanly without it), `mbstring`, `sodium` when available |
| Server-side runtime | No shell, no `mysqldump` binary, no Composer, no Node on the hosting server |
| Cron | `php public/cron.php` every minute (`docs/installation.md` § La tâche cron) |

### Supported browsers

The last two major versions of Chrome, Firefox, Edge and Safari, desktop
and mobile, plus the installed PWA on Android and iOS. That is what
`tsconfig.json`'s `ES2020` target already assumes; production JavaScript
is shipped unbundled and untranspiled (`AGENTS.md` § CSS / frontend), so
the language level in the source *is* the browser requirement.

### Accessibility

**WCAG 2.2 level AA** is the target for every page an end user reaches.
Two consequences already written down elsewhere, restated here only
because they are the ones with a number: touch targets meet the 24×24 CSS
pixel minimum AA requires, with 44 px as a comfort goal for small controls
(`design.md` §7.2), and every interactive control has an accessible name —
which is what the end-to-end suite asserts by reaching elements through
`getByRole`/`getByLabel` (`docs/developpement.md` § Tests de bout en bout).

Nothing measures this automatically yet. Adding `axe-core` to the existing
Playwright suite is the natural next step and is deliberately not in this
document's scope.
