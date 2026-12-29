# The quality pipeline

Everything that stands between a change and production: what runs, where,
what it actually proves, and the GitHub configuration none of it works
without.

This document **points**; it does not copy. `AGENTS.md`, `ARCHITECTURE.md`,
`SECURITY.md`, `CONTRIBUTING.md` and `design.md` remain the source of truth
for the rules themselves — a rule restated here would drift from its
original, and the original wins. What follows is the map: which layer
catches what, and what each one cannot see.

## The layers, and what each is for

| Layer | Runs | Catches | Blind to |
|---|---|---|---|
| **Static analysis** | Locally, before each commit; CI | Signature drift, unresolved identifiers, wrong argument counts | Anything that only shows at runtime |
| **Unit & integration tests** | Locally; CI (two engines) | Behaviour, RBAC boundaries, architecture invariants | The application failing to boot at all |
| **End-to-end** | CI on every push; the full tier again on every release tag | The app not booting, a broken composition root | Everything a browser does not exercise |
| **Dynamic scan** | CI on every push; again on every release tag | Over-permissive routes, what the running app actually answers | Logic the scan does not reach |
| **CodeQL** | CI, GitHub-managed | Taint flows into DOM sinks | Non-JavaScript defects |
| **SonarQube Cloud** | CI; release gate | Quality, duplication, security hotspots | Intent |
| **AI triage** | Every issue opened or reopened, plus a nightly pass over the untriaged backlog | Whether a report is a real defect, the one fact a blocked report is missing, and the workaround when the behaviour is correct — and, when the reporter cited a support ticket, what that site's anonymised logs show | Anything a running installation shows that its diagnostic archive does not — it reads the code and an extract, but reproduces nothing, changes nothing, and gates nothing |
| **AI review** | Pull requests it is eligible for — not drafts, and `Claude review` not on forks | Cross-file reasoning, stale documentation, intent mismatches | Nothing reliably — it is a reader, not a gate |
| **Release gates** | `scripts/release.sh`, on the releaser's machine or on a runner through `release-cut.yml` | Deployment state, the CI verdict on the released commit, security advisories, dependency freshness, how long since each dependency last released (a warning), whether an engine has removed the deprecated browser API the editors need, Sonar | What the AI reviewers read — intent, cross-file reasoning, stale docs. It runs no test and no scan of its own: it reads the runner's verdict on all of them |
| **Release workflow** | `.github/workflows/release.yml`, on the tag | The same gates a second time, on a runner nobody configured by hand, with each tool's native output kept, signed and attached to the Release | Nothing the gates themselves are blind to — it is a record of them, not a new judge |

No single layer is trusted alone, and the ones that overlap do so on
purpose: the `test` job and `database-mariadb` run the same suite against
different database engines, and that difference is the point.

## Tests

### PHP — PHPUnit

Six suites, registered in `phpunit.xml`: `Core`, `Modules`, `Bootstrap`,
`Security`, `Integration`, `Architecture`.

**A new test directory must be added to `phpunit.xml` in the same change.**
`vendor/bin/phpunit` runs the suites that file lists and nothing else, so an
unlisted directory is one nobody runs — which is exactly what happened to
`tests/Security/` and `tests/Integration/` for months.

`tests/Architecture` is not a formality. `ModuleBoundariesTest` fails the
build on the first reference from outside a module to anything but its
`Api\` namespace, and `ModuleSchemaBoundariesTest` on a foreign key crossing
module tables. Both are absolute (`ARCHITECTURE.md` §7.5).

**A rendering test sees production's Twig, or it proves nothing about the
page.** Templates are rendered through `Tests\TestTwig` (the real
`TwigFactory::create()`), never through an environment a test assembles
itself — the rule, its short list of replaceable functions and the reason
(issue #465) are in `AGENTS.md` § Tests;
`Tests\Core\View\TestEnvironmentsUseTheRealFactoryTest` enforces it.

**The suite has a temporary directory of its own, removed when it ends**
(issue #1015). `tests/bootstrap.php` points `TMPDIR` at
`scoutmagic-phpunit-<pid>-<random>`, under the system's temporary directory,
before anything calls `sys_get_temp_dir()` — whose first answer PHP keeps —
and deletes it recursively at shutdown. Everything a test writes there, with
or without a `tearDown()`, goes with the run: before this, every run left
hundreds of entries in `/tmp`, and a long-lived container counted over
100 000. A run killed outright leaves that one directory, named for what it
is. A test still cleans up after itself; this is the net under the ones that
do not. `Tests\Bootstrap\TestTemporaryDirectoryTest` fails if the redirect
stops taking effect, and the bootstrap itself refuses to run if
`sys_get_temp_dir()` was answered before it.

### The two database engines

Production runs **MariaDB 10.11**. CI runs the suite twice:

- `test` — **MySQL 8**, with coverage, feeding SonarQube
- `database-mariadb` — **MariaDB 10.11**, the whole suite, no coverage

Each runs in four parts, one job and one database each (issue #2224), put
back together by `test-report` and `database-mariadb-report`: see § PHPUnit
in parts.

They disagree on how `INFORMATION_SCHEMA` reports column defaults, display
widths and `CURRENT_TIMESTAMP`, which is why `SchemaIntrospector` reads the
server version. `npm run test:engines` runs both locally.

The asymmetry that matters: **code correct on MySQL and wrong on MariaDB
reaches production**, because the `test` job is green. That is why
`database-mariadb` runs the *whole* suite rather than `--group=database` —
the day someone adds a database-backed test without that group, the narrow
version would miss it silently.

**The other direction costs a CI cycle, and the remote container cannot
see it coming.** Code correct on MariaDB and wrong on MySQL never reaches
production — the `test` job stops it — but it is invisible to a local run,
because the Claude Code remote container runs MariaDB and nothing else
(`CLAUDE.md` § This container). A green `vendor/bin/phpunit` there proves
the MariaDB half and says nothing about the other.

The concrete case, because it is the shape to recognise rather than the
word to remember: a column named `last_value` in `schema/core.sql` parsed
on MariaDB and was refused by MySQL 8, where `LAST_VALUE` is a reserved
word (the window function, reserved since 8.0.2). Nineteen errors in one
test class, all « syntax error near 'last_value' », after a completely
green local run. **The reserved-word lists of the two engines are not the
same**, MySQL's window-function family being the part MariaDB does not
reserve, so a new identifier is exactly where the engines part company. A
schema change deserves the CI `test` job's verdict before it is trusted;
`npm run test:engines` runs both locally where a MySQL is available, which
in that container it is not.


### PHPUnit in parts

The suite took 68 to 108 minutes in one job with coverage, twice per
release, under a 180-minute cut (issue #2224). It now runs in four parts,
for each engine, the way the browser suite already did:

- `scripts/phpunit-parts.php split <part> 4 <list-out>` writes each part
  its share of the test files **PHPUnit itself lists from `phpunit.xml`**
  (`--list-test-files`), so a test suite added there is split with the
  others and there is no second list to forget. Shares are balanced by
  `tests/phpunit-timings.json`, seconds per file; a file it does not know
  weighs the median. Regenerate it from a run's `phpunit-reports` artifact
  with `php scripts/phpunit-parts.php timings phpunit-report.xml` when the
  parts drift apart — a stale file costs balance, never coverage.
- `scripts/phpunit-parts.php merge` (`test report`, `database-mariadb
  report`) **refuses** a missing part, a test file no part was given or
  two parts were, and a part's log that does not hold a test of exactly
  the files that part was given (a test inherited from a parent class
  counts for the class that ran it), then writes the one JUnit log and, for MySQL, the one
  Clover report, merged with php-code-coverage's own `Merger`, that
  SonarQube Cloud and the evidence pack read as before.
- `tests/Architecture/PhpunitPartsAreCompleteTest.php` keeps the matrices,
  the `split`s, the `merge`s and the job names on the same number of parts.

What a part cannot see: a test that only passes after another one ran in
the same process. Splitting moves files between processes, so such a test
goes red the day the balance moves it — on a pull request that did not
touch it. Fix the test's dependency; never pin a file to a part.

PHPStan and the syntax check moved to their own job, `PHP syntax and
PHPStan`, beside the tests rather than before them. The syntax check is one
pass, `php -l` on 64 files at a time on every core.
### The skip that looks like a pass

Database-backed tests call `markTestSkipped` when no server answers. They do
not fail. So `vendor/bin/phpunit` on a machine with no database returns
green **having skipped exactly the tests that needed one**, and nothing in
the output says the run proved less than it looks.

Inside a Claude Code remote session the `SessionStart` hook has started
MariaDB and exported `TEST_DB_*`; in a local checkout that hook exits at its
first line. Read the skipped count before believing a green run.

**A skip is right on a laptop and wrong on a runner, and until issue #393
twenty-four classes could not tell the two apart.** `TEST_DB_HOST` being set
— or `CI` — is a promise that a server is there, so a refused connection is
then a broken run, not a test to quietly drop. Measured by pointing those
variables at nothing:

| | before | after |
|---|---:|---:|
| Skipped | 154 | **3** |
| Errors | 28 | **194** |

The 28 were the three classes that already made the distinction in their
own words; the other hundred and fifty-one tests stopped being verified in
silence, in a run that still exited 0. What they cover is exactly what
SQLite cannot show — declared-schema migration, default-value introspection
where the two engines disagree, the install and cron locks, backup and
restore, the portable package — so the `database-mariadb` job, which exists
*because* production runs MariaDB, degraded into a second SQLite pass that
looked identical to the one it is built to differ from.

The rule now lives in one place, `Tests\DatabaseTestHelper::
skipOnlyWhenNoServerWasPromised()`, and
`Tests\Architecture\DatabaseBackedTestsReallyRunTest` holds it there: a
database-motivated `markTestSkipped()` written anywhere else fails the
build, so the twenty-fifth class cannot re-decide it. **Read the skipped
count still** — the guard answers « could the connection have been made? »,
which is the same question only while every database skip is a refused
connection.

**And the guard recognises a database reason by its words, which is a
weakness with a name.** `DocumentTextLockOnTheRealEngineTest` creates a
MySQL schema of its own and skipped on « A schema of its own could not be
created » — a database reason carrying none of `Database`, `MySQL`,
`MariaDB` or `TEST_DB_`, so the guard read it as unrelated and a runner
whose user cannot `CREATE DATABASE` would have dropped that whole class in
silence. `schema` and `PDO` are in the list now. When writing a skip, do not
rely on the list catching you: call the helper.

### Who carries `database`, and what the group is still for

**The rule lives in [`AGENTS.md` § Database](../AGENTS.md#database)**, with
its three build idioms, the inheritance and composition it follows, the
attribute spelling, and why the `@group` doc-comment is inert.
`Tests\Architecture\DatabaseBackedTestsCarryTheGroupTest` holds it, and its
own docblocks carry the nine review findings behind each clause.

Restated here it would drift, and the original would win — this document
points, it does not copy (`AGENTS.md` § Pipeline documentation maintenance).
A reviewer had to say so about the first version of this very section, which
had copied the rule in full.

What belongs here is what the map is for: **what this layer proves, and what
it does not.**

- CI does not use the group — both PHP jobs run the whole suite,
  `AGENTS.md` § Database says why. Its one live use is **manual selection**,
  which this repository recommends where a newcomer cannot miss it: the
  `SessionStart` hook prints
  `run 'vendor/bin/phpunit --group=database' for the MySQL-backed suite` on
  every open. That is what makes an omission expensive rather than untidy.
- **The group selects; it switches no connection.** A test reaches MySQL only
  if it opens one itself from `TEST_DB_*`. Everything built on
  `DatabaseTestHelper::createTestDatabase()` runs on in-memory SQLite, group
  or no group, in every job — see the next section.
- Measured on the commit this change branched from (`7ee8aeb1`), the group
  selected **9 619** tests where it should have selected **12 354**, out of a
  suite of 20 751. A hundred and seventy-four classes built a database and
  said nothing. The base is named because the pair only means something as a
  pair: every later merge moves both numbers — the branch selects 12 471 of
  20 845 once `main`'s own new classes and the four composition misses are
  in — and a ratio quoted without the tree it was taken on is the kind of
  figure this section had three copies of.

### The engine a test actually runs on, which is not what the group says

`#[Group('database')]` selects nothing for CI: the `database-mariadb` job
runs the **whole** suite, deliberately, and what the group serves is
`vendor/bin/phpunit --group=database` run by hand. Nor does it switch a
connection. A test reaches MariaDB or MySQL only through
`Tests\UsesProductionEngine` — or, for the handful whose subject is the
schema itself, by opening one from the same fixture's
`productionEngineConnection()`. Everything built on
`DatabaseTestHelper::createTestDatabase()` runs on in-memory SQLite, group
or no group, in every job (issue #481 counted it: that is almost all of
it, and it stays that way — rebuilding the suite on the real engine was
weighed and turned down).

That matters wherever the two engines disagree about something other than
syntax. The case that cost a round here: **SQLite reports the rows an
UPDATE MATCHED, MySQL and MariaDB report the rows it CHANGED** unless
`PDO::MYSQL_ATTR_FOUND_ROWS` is set, which this application does not set
(`Core\Config\SettingRepository::replaceIfUnchanged()` documents the same
trap). An upsert deciding « no row exists » from `rowCount()` is therefore
correct on the test engine and raises a duplicate-key error on the
production one, and no quantity of SQLite coverage will ever say so.

A test for behaviour of that kind belongs on the real engine, and
`Tests\UsesProductionEngine` is what makes that a `setUp()` line rather
than a page of connection code:

- `$this->productionEngine()` is a database of the class's own holding the
  **whole declared schema as `Core\Database\MigrationRunner` builds it** —
  no table written by hand, so the columns, defaults and indexes are the
  ones an installed site has — emptied before each test and dropped after
  the class. The connection is a `Core\Database\Connection`, opened with
  the site's own attributes (no `FOUND_ROWS`, no emulated prepares).
- A refused connection goes through
  `DatabaseTestHelper::skipOnlyWhenNoServerWasPromised()`: skipped on a
  laptop, a failure wherever `TEST_DB_HOST` or `CI` promised a server.

The class **asserts its own premise** —
`Tests\Core\Mail\Feedback\Bounce\BounceSendReceiptMysqlTest` checks that
this engine really does report changed rows before testing anything that
depends on it. A premise nobody checked is how the defect got in. Which
repository queries need such a class is a rule, not a judgement call:
`AGENTS.md` § Database lists them.

Building from the migration rather than from a copy of the schema is not a
detail. The first run of the fixture found that the migration drops
`ON UPDATE CURRENT_TIMESTAMP` from every column that declares it (issue
#590) — a test that had laid out its table by hand had been checking a
clause no installed site has. The clause is no longer declared anywhere:
`updated_at` is written from PHP, as the calendar, news and presences
modules already did, and `Tests\Architecture\SchemasDeclareNoOnUpdateTimestampTest`
fails the day a schema declares it again.

**The schema files themselves are loaded as written** (issue #1517). The
suite reads them through `SqlParser`, which forgives what a server does not:
`modules/rental/schema.sql` carried a trailing comma after its last index for
as long as nobody fed it to a `mysql` client, which answers `ERROR 1064` at
that table and then fails every table referencing it. Two checks close it.
`Tests\Architecture\SchemaFilesAreValidSqlTest` refuses a comma before a
closing parenthesis in any schema file (comments and string literals
ignored, the detector itself shown a sample of the defect and of what
resembles it), on every run; `Tests\Core\Database\RawSchemaFilesOnMysqlTest`
submits core and every module, statement by statement, to an empty database on
the production engine, and reports each statement the server refuses.

### Measuring a resource, and the two readings that are not the same

A test that guards a **ceiling** — memory, time, size — has to observe the
peak, not the state afterwards. `memory_get_usage()` before and after is
the state afterwards: the allocation is returned before the second
reading, so the test goes green over an implementation that allocated
eighty megabytes in between. That is how a decompression-bomb guard came
to be « verified » by a test that passed just as happily with the bomb
(`Tests\Core\Mail\Feedback\Dmarc\BoundedArchiveTest`, which now uses
`memory_reset_peak_usage()` then `memory_get_peak_usage()`).

And the argument matters: `memory_get_peak_usage(true)` reads the OS
arena, which does not shrink, so it reports the high-water mark of the
whole process and answers about no particular call. `false` reads PHP's
own accounting, which is the question a ceiling test is asking.

**Then break it with the real defect, not with a stub.** The corrected
test was run against a naive `gzdecode()` (84 MB), against an
input-bounded loop that looks careful and is not (34 MB), and against the
implementation — three outcomes, so the test says which of the three it
is looking at. The middle one is the reason: it was my own first
implementation, and only a test that discriminates could have said so.

### JavaScript — Vitest

`tests/js/`, one `<name>.test.js` per script under `public/assets/js/`.
Required for deterministic browser logic reasonably decoupled from its DOM;
not for a thin script that only wires two elements together. Specs import
the real production file — never a copy of its logic.

### End-to-end — Playwright

`tests/e2e/`, one command: `npm run e2e`. It provisions a throwaway install
and database, serves it through the real `public/index.php`, and drives it
with headless Chromium. It exists to catch what PHPUnit structurally cannot:
**the application failing to boot at all.**

Two tiers, `full` a strict superset of `confidence`:

- `npm run e2e` — the confidence tier, every scenario not tagged `@full`. CI
  runs this on every push. About 32 minutes of tests when it was split
  (2026-12-27); its three CI jobs then took 8, 15 and 17 minutes, set-up
  and coverage included. The bound is per part; see below.
- `npm run e2e:full` — everything, including the per-module boot matrix.
  The release workflow's evidence run does this (`checks.yml`,
  `evidence: true`); it is the release standard, not the push standard.

A new scenario lands in `confidence` by default. Relegate one to `full` only
when it is costly *by nature*, never because it is slow through inefficiency
and never to get a flaky test out of CI's way.

**CI runs it in parts, one job each** (issue #2096): three for the
confidence tier, and on a release two more for the `@full` tests. A single
job had been cancelled at its ceiling with nothing red on two release tags,
each costing the whole release. Each part is a complete `scripts/e2e.sh` run
with its own database and server, so `workers: 1` still holds inside it;
`Checks / End-to-end report` then makes one `coverage-e2e.xml` and, on a
release, one Playwright report of them (`scripts/e2e-merge-parts.sh`, which
refuses a report holding fewer tests than the suite). A part is bounded at
40 minutes: when one nears it, look first for a scenario that got slow or
belongs in `full`, then add a part in `checks.yml`, instead of raising the
bound. `tests/Architecture/E2ePartsAreCompleteTest.php` fails when the
list of parts has a hole. **A spec file may not rely on what another file
left behind**: where the suite is cut moves with every scenario added.

**CI sets `E2E_COVERAGE=1`, and that changes behaviour, not just reporting**
— coverage slows every request enough to alter timing. The Calendrier click
in `tests/e2e/specs/rental-management.spec.js` documents a failure that
surfaced only under it. Reproduce a red `e2e-tests` with the flag on.

**A red scenario is named where the API can read it.** On GitHub Actions,
`scripts/e2e-summary-reporter.mjs` turns every scenario whose final outcome
is a failure (a test that passes on retry is not one) into an annotation on the job's check run and a line of the job
summary (file, line, title, first line of the error). Both browser jobs get
it, the DAST profiles included, since `scripts/dast.sh` hands its
environment to Playwright. Before it, a failure said « exit code 1 » to the
API, and the raw log and the Playwright report live on a storage host an
agent session cannot reach — issue #912 had to be diagnosed from a log
pasted by hand.

### Dynamic scan — OWASP ZAP

`scripts/dast.sh`, profiles `passive`, `standard`, `deep`, `audit`.
`tests/dast/` holds the ZAP plans — configuration, not tests: nothing there
runs under PHPUnit and it needs no `<testsuite>` entry.

Two profiles run in CI:

- `--profile=standard` → the **authorization matrix**: every route replayed
  as every role, each answer compared to the `role_min` it declares. An
  over-permissive route fails the commit that introduced it.
- `--profile=passive` → ZAP's passive rules over the browser suite.

The active profiles, `deep` and `audit`, lift two anti-robot barriers on
their throwaway instance before scanning: the public-form rate limit
(`human_check_rate_limit_max_attempts`) and the form lifetime
(`human_check_form_validity_seconds`). They replay every recorded request
hundreds of times from one address, with the HumanCheck token recorded at the
start, so past the fifth replay — or past 4 h of an `audit` run — each replay
would only meet the barrier. The passive profile and `scripts/e2e.sh` keep
the production values.

The browser under the scan accepts ZAP's certificate during the TLS
handshake (`--ignore-certificate-errors`, added by
`tests/e2e/playwright.config.js` from the same `E2E_IGNORE_HTTPS_ERRORS`
that turns on `ignoreHTTPSErrors`), not only request by request. Without
it a navigation started while assets were loading could fail with
`net::ERR_TOO_MANY_RETRIES`, which reads as a broken scenario and is a
harness defect; docs/developpement.md § Analyse de sécurité dynamique has
the mechanism, and `tests/js/playwright-config.test.js` holds the flag in
both directions.

Both need Docker and a pulled `ghcr.io/zaproxy/zaproxy:stable`;
`scripts/dast.sh` refuses to download a missing image and exits before
scanning, so a missing prerequisite looks nothing like the failure you came
to reproduce.

### Static analysis

`vendor/bin/phpstan analyse` before **every** commit touching PHP, and
`npm run typecheck` before every commit touching `public/assets/js/`.
Passing tests is a different guarantee: PHPStan's scope covers `core/`,
`modules/` and both `public/` entry points precisely because a composition
root is where a signature change goes unnoticed until every request 500s.

Both carry a baseline — `phpstan-baseline.neon`,
`js-typecheck-baseline.json` — holding accepted pre-existing debt. A clean
run means no *new* finding. **Never add a finding of your own to a
baseline**; regenerating one is for deliberately accepting existing debt,
never for hiding what you just introduced.

## Continuous integration

`.github/workflows/ci.yml`, on every push to `main` and every pull request
against it. **The gates themselves live in `.github/workflows/checks.yml`**,
a reusable workflow that `ci.yml` and `release.yml` both call — one
definition of what "green" means, so the fast loop and the release pass
cannot drift apart. Because they are called, a pull request shows them as
`Checks / <job>`:

| Job | What it runs | Engine |
|---|---|---|
| `Checks / PHP syntax and PHPStan` | `php -l` on every file in one parallel pass, then `phpstan analyse --memory-limit=1G` | — |
| `Checks / test (1/4)`, `… 2/4`, `… 3/4`, `… 4/4` | `scripts/phpunit-parts.php split <part> 4 <list-out>`, then `phpunit --test-files-file` on that share of the suite, `--coverage-php --log-junit` | MySQL 8 |
| `Checks / test report` | `scripts/phpunit-parts.php merge`: one JUnit log and one Clover report from the parts above, refused unless they ran every test file once | — |
| `Checks / database-mariadb (ubuntu-24.04, 1/4)` to `… 4/4`, and the same for `ubuntu-26.04` | the same four shares of the PHPUnit suite on the named runner image, `--log-junit` | MariaDB 10.11 |
| `Checks / database-mariadb report (ubuntu-24.04)`, `Checks / database-mariadb report (ubuntu-26.04)` | `scripts/phpunit-parts.php merge`, one runner image's parts: one JUnit log, the same completeness check | — |
| `Checks / javascript-tests` | `npm ci`, `npm run typecheck`, `npm run test:coverage` | — |
| `Checks / End-to-end (browser) (confidence 1/3)`, `… 2/3`, `… 3/3` | `npm run e2e -- --shard=1/3` (2/3, 3/3) with `E2E_COVERAGE=1` | MySQL 8 |
| `Checks / End-to-end report` | `scripts/e2e-merge-parts.sh`: one coverage report from the parts above | — |
| `Checks / Authorization matrix` | `./scripts/dast.sh --profile=standard` | MySQL 8 |
| `Checks / Dynamic scan (passive)` | `./scripts/dast.sh --profile=passive` | MySQL 8 |
| `Checks / security` | `composer install`, then `composer audit` | — |
| `Checks / SonarQube Cloud` | scanner + Quality Gate, consuming the coverage artifacts; on a pull request, then `scripts/check-sonar-release.sh` with `SONAR_PULL_REQUEST` (the release gate's questions, asked of the pull request's analysis) | — |
| `All checks` | nothing of its own: needs every job above, runs whatever they concluded, red unless all succeeded | — |
| `Analyze (…)` | CodeQL, GitHub-managed default setup | — |

PHPStan has a 1 GiB limit for both ordinary and evidence runs. A cold analysis
of the current codebase exhausted 512 MiB before tests could start; the
analysed paths, level and baseline are unchanged.

**`All checks` is one status check standing for every gate.** The ruleset
on `main` blocks a merge only on the checks it is told to require, by
name, and a check it is not told about blocks nothing — red or still
running (issue #170: three jobs gated nothing, and #168 merged with a scan
in flight). Requiring every job by name is the fragile fix: each name is a
merge that stalls forever the day that job is renamed or removed, since
the ruleset keeps waiting for a check that will never report again. So
`ci.yml` carries one job whose name never changes and whose `needs:` is
reviewed like any other line; it runs with `if: always()` so an upstream
failure leaves it red rather than *skipped* (a skipped required check
reads as "expected" — the misreading #152 lost an hour to). It is a
required context on `main` **since 2026-09-06**, which is what closed
issue #170 — see § Branch ruleset on `main` below.

`checks.yml` takes one input, `evidence`. Off, it is what the table shows.
On — only `release.yml` sets it — each job also keeps what its tool emits
natively and uploads it as an `evidence-*` artifact, the end-to-end jobs
run the full tier (`npm run e2e:full`, the release standard: two parts more,
`full 1/2` and `full 2/2`) with a screenshot per test, and `SonarQube Cloud` is skipped, because a tag is not
a branch SonarCloud should analyse. § Releases below says what becomes of
those artifacts.

`.github/workflows/dev-build.yml` is separate: every push to `main` builds
the installable artifact and attaches it to a rolling **prerelease** tagged
`dev-latest`. The prerelease flag is an invariant — the stable channel reads
`releases/latest`, which excludes prereleases, and that single fact is what
keeps the two update channels apart.

`.github/workflows/issue-sanitize.yml` (issue #1117) removes what the rendered
view of an issue hides but an agent reading the raw text sees: HTML comments
(`<!-- … -->`, an unclosed one to the end of the text, inside code blocks too)
and their siblings — declarations, CDATA, processing instructions —, every
Unicode Default_Ignorable_Code_Point (tag characters, zero-width characters,
the soft hyphen, Bidi controls, variation selectors used to smuggle bytes;
a lone emoji style selector excepted), and Markdown link reference definitions
(`[x]: # (…)`, rendered as nothing; at any indentation and inside code too,
never looked for in a title) and footnote definitions (`[^x]: …`, dropped when
nothing refers to them, so all of them go) — and, since issue #1254, what
Markdown renders as nothing or only on an action nobody takes: an entity
spelling an invisible character, an empty link carrying a title, the
alternative text and title of an image (emptied, the image still shows),
the colour, phantom, CSS and tiny-size commands of a formula (removed, their
text shows), `<sub>`/`<sup>`/`<small>` nested past one level, and a folded
`<details>`, kept folded behind a visible « ⚠️ [bloc replié : contenu non
relu] ». It runs on every new or edited issue title, body and
comment, rewrites the text with a VISIBLE « ⚠️ [contenu caché retiré
automatiquement] » in place of each hidden run, lets a text written by a bot
keep only this repository's own markers in their exact form (its workflows
write them on purpose; anything else a person adds to a bot's issue goes), keeps
line endings as they were, and writes
nothing when nothing was hidden, which is also what keeps its own `edited`
event from looping. It holds `issues: write` alone and runs two scripts read
from `main` (`scripts/strip-hidden-issue-content.sh`, the filter, and
`scripts/sanitize-issue-thread.sh`), each tested offline by its `.test.sh`
through `tests/Security/BacklogProjectScriptsTest.php`. Each call to the
filter has 30 seconds (issue #2075): past them, or when it fails, the text is
neither printed nor written, the run is red and names it, and the nightly scan
sets that issue aside and triages the others. The two triage
workflows run the same script on the whole thread themselves, before their
agent starts, since nothing makes this workflow finish first, and so does
« fixe le backlog » where it reads a ticket: `scripts/read-issue-thread.sh`
(the `read` action of `backlog-project.yml` for a session without `gh`)
prints the filtered thread and exits 3, naming each text, when it still had
something to remove — the sign the rewrite was skipped, on which the session
gives the ticket up and reports it. It prints only the body and the comments of
the maintainer and of the repository bot; the others are listed, never quoted,
and a body last edited by someone else carries a warning (issue #1583). What it does not do: detect a malicious
instruction that is visible — the maintainer reads it before moving an issue
to Ready — nor anything rendered misleadingly but visibly (a link whose text
differs from its target).

`.github/workflows/issue-triage.yml` is not CI and gates nothing: it runs
on `issues: [opened, reopened]` and answers the reporter — and on
`issue_comment: [created]`, which is how the reporter answers back. It is the one
workflow here that is triggered by a member of the public, which is why it
holds `issues: write` and `id-token: write` and **nothing else** — no
`contents`, no checkout, no path to `main` at all. Claude reads the code
through the GitHub MCP tools; a checkout is only ever needed in order to
write. Its judgement lives in `.claude/skills/triage/SKILL.md`, reviewed
like code, and the workflow fetches that file from `main` rather than from
a working copy it does not have.

**No second verdict once the maintainer has moved the ticket** (issue
#2045). A reopening or a reporter's answer on an issue that already has a
verdict and was moved on Project #1 (to Ready or further) posts no new
verdict: `scripts/triage-project-gate.sh` reads the issue's timeline with
the repository token, and a Status change by anyone but the Project's own
automation, after a `triage:done` the bot applied, stops the job before
any label changes. Otherwise a reporter could comment, close and reopen,
and the verdict that rephrased their comment, posted as
`github-actions[bot]`, would reach the backlog agent as trusted text. The
first verdict of a ticket is never held back: the maintainer often moves a
ticket while it is being written (24 of the 60 latest tickets), and it
reads the text the maintainer accepts. The gate is asked again just before
a verdict is posted, in `issue-triage.yml` and in the nightly
`issue-backlog-scan.yml`: a move made while a second verdict is written
withholds it too, and the ticket loses `triage:pending`. When the timeline
shows no Project event at all, the gate cannot see the moves: it then
triages no ticket that already has a verdict, and says so as a warning on
the run. Two limits remain: a move in the seconds between that last check
and the post is not seen, and any Status change counts, whichever project
made it (the events name none; this repository has one). The skill also
takes only the reporter's and the maintainer's words as evidence; any
other comment is named, never rephrased.

**The model decides; the workflow writes.** `issues: write` is
repository-wide — GitHub has no issue-scoped token — so while the agent
held the GitHub write tools, nothing but the prompt stopped a hostile
issue body from talking it into commenting on, relabelling or closing a
*different* issue, and a prompt is exactly what an injected body competes
with. Both workflows now give the agent the **read** tools one by one
(never the whole `mcp__github` server) and take its verdict back as JSON
through `--json-schema`. Shell steps apply it: the per-issue job writes at
`github.event.issue.number`, the scan only to the issues it selected
before the agent started, refusing any other number and going red for it.
Two consequences worth knowing: the agent never names a **label** — it
returns one of four verdicts and the shell maps them, so an invented label
cannot be applied by anyone — and naming individual tools fails *closed*
if the action's pinned image renames one, which is the price of the
guarantee and the reason to re-check those names whenever the action SHA
is bumped.

**The verdict also carries planning metadata, applied by steps of their
own** (issue #923). Beside the verdict and the comment, both agents return
`effort` (`S`/`M`/`L`/`unknown`), `category` (`test`/`idea`/`confirmed_bug`)
and `blocked_by` (issue numbers, each with the passage that proves it) — all
closed or validated shapes, and **no field for a priority**, which is the
maintainer's alone and which no workflow, script or agent writes
(`tests/Security/BacklogProjectScriptsTest`, `IssueTriageWorkflowPermissionsTest`).
After the verdict has landed and been verified, a step holding only
`github.token` runs `scripts/triage-title.sh` (the `[Bug]` / `[Test]` /
`[Idée]` prefix, derived from the verdict and the category, rest of the title
untouched) and `scripts/triage-dependencies.sh` (the native `blocked by`
links: issues only, open only, no self link, no cycle, never a removal); a
second step holding only `PROJECTS_TOKEN` runs `scripts/project-effort.sh`
(`Effort`, only when empty). None of them can cost the reporter their answer,
each is red and visible when it fails, and each is tested offline by its
`.test.sh` neighbour, which PHPUnit runs. The setup, the other Project
workflows (`project-canceled-sync.yml`, `backlog-project.yml`,
`project-backfill.yml`) and the hourly watch are in `docs/backlog-automation.md`.

That price was paid on the first live run. The list named
`mcp__github__issue_read`; the pinned image spells those tools
`get_issue` and `get_issue_comments`, so the triage of #181 was denied 48
times, triaged a report it had never read, exhausted its turn budget
retrying and went red with no verdict — while every audit in
`tests/Security/IssueTriageWorkflowPermissionsTest.php` passed, because
they all asked whether the list was *safe* and none asked whether it was
*sufficient*. Both spellings are listed now, two tests cover the open half
of the trade (the agent can read an issue and its comments; both workflows
read with the same list), and the symptom to recognise is in the
transcript verbatim: `Claude requested permissions to use
mcp__github__<name>, but you haven't granted it yet`.

Both issue workflows also **deny the tools that assume a "later"** —
`Agent`, `Task`, `ScheduleWakeup` — because an agent that hands an issue to
a subagent and ends its turn waiting for the answer has, in a one-shot run,
simply thrown the work away. That was the root cause under every symptom
below, and it took a preserved transcript to see; the same flag is what
finally makes the "no shell" claim in those files true, since
`--allowedTools` never did.

**The support ticket extract, and the trade it made.** A reporter who sent
a support ticket from their site can cite its reference (`SUP-` plus six
characters) in the bug form's optional field or in a reply, and a step
before the agent (`scripts/support-triage-extract.sh`) fetches from the
support site a **reduced, anonymised copy** of that ticket's diagnostic
archive — IP addresses, e-mail addresses and accounts replaced by per-run
tokens, `phpinfo` and the site's parameters left out (ARCHITECTURE.md
§8.49sexies, SECURITY.md §18ter) — and unpacks it under
`support-extract/<issue>/` for the agent to read. That is the one thing a
triage that reads code could never see. It cost the "no file tools"
sentence: `Read`, `Glob` and `Grep` are **allowed** now, and what their
denial used to protect is protected instead by four boundaries, each
asserted in `tests/Security/IssueTriageWorkflowPermissionsTest.php`: the
paths a token can be read from (`/proc`, `~/.claude/`, the action's
`_temp` directory) are denied by name; `WebFetch` and `WebSearch` are
denied, so an agent that reads a stranger's log line has nowhere to send
anything — its only exit is the JSON verdict; that exit passes
`scripts/triage-comment-gate.sh`, which withholds a comment carrying an
address or anything shaped like a credential and turns the run red; and
the retry's transcript is printed only on a run that fetched no extract,
with the extract removed from the runner in a step that always runs. The
token the fetch presents lives in `SUPPORT_TRIAGE_TOKEN` and is read by
that one step; the support site's address lives in the `SUPPORT_SITE_URL`
repository variable. Both scripts come from `main` through the API at
run time — there is still no checkout — and each has a `.test.sh` beside
it. A reporter's linked page is no longer fetched; the skill file says to
ask for its content instead.

Whose reference counts is the whole of the security argument, so it is
stated here: the issue's **body**, and comments by the issue's own reporter
(matched on user id) or by the repository owner. A passer-by cannot make
somebody else's triage read an archive of their choosing, and nobody can
read an archive whose reference they do not hold — the reference is shown
to the person who sent the ticket and to nobody else. The support site
binds a reference to the first issue that cites it and refuses a second.

**It also checks its own outcome, retries once, and goes red when the
issue is still untriaged** — and that is not belt-and-braces, it repairs a
hole that made the workflow look two-thirds reliable. `claude-code-action`
exits 0 whenever the agent's turn ends normally, and *ended normally
having written nothing* is a normal end: on 2026-09-05, four issues opened
within nine minutes (#172–#175) produced four green runs and four issues
still carrying `triage:pending`. One had its verdict comment and never got
its labels; three had neither, inside their turn budget, with no timeout
and no permission denial. Nothing anywhere was red.

So the job checks what the attempt actually RETURNED — `have_verdict`,
since the agent writes nothing — and if no usable verdict came back it
waits a minute (whatever ends an attempt early is transient and short,
and retrying into the same second meets it again) and runs the agent a
second time with the *same* prompt and arguments. Retrying is safe by
construction rather than by instruction: exactly one verdict is applied
per run, so two successful attempts still produce one comment. Then, once
the job has written, it reads the issue's labels back: `triage:done`
present and `triage:pending` gone is the only thing that counts as
triaged, because the labels are the state (§ Labels below) and a comment
without them reads to the rest of this pipeline exactly like an issue
nobody looked at. If both attempts leave the issue untriaged the
job fails, keeps the second attempt's full transcript (the only place it
is kept — `show_full_output` is off by default, and the first
investigation into this ran aground on a log that had discarded the
evidence), and the issue keeps `triage:pending` so the nightly scan takes
it regardless.

**A comment never cancels a triage in flight.** Both triggers share one
concurrency group, per issue, and it does not cancel in progress — because
it did until issue #181, where the reporter's own clarification, posted
three minutes after opening, started a second run that killed the first
and was then skipped by the guard (the issue did not carry
`bug:needs-info` yet). No verdict, no comment, and no red run: a cancelled
run reports neither failure nor success. Queuing costs minutes and orders
the two correctly — the comment run waits, and re-triages on that comment
if the verdict was `bug:needs-info`.

**A `bug:needs-info` answer restarts it.** Asking the reporter a question
was, until issue #176, a one-way door: no workflow here listened to
comments, and the nightly scan skips `triage:done` — the label the
question is filed under — so the reply reached nothing, however complete
it was. A comment on an **open** issue carrying `bug:needs-info`, on
something that is not a pull request, written by somebody who is not a bot
and who is either the issue's own reporter or the repository owner, now
sends that issue back to `triage:pending` (dropping `triage:done` and
`bug:needs-info`) and re-triages it against everything it says now.

**A comment on an issue carrying `bug:not-a-bug` does the same.** That
verdict is reached by reading code rather than by running the site, and a
reporter who comes back to say it still happens is the best evidence
available that it was wrong — so their reply is a re-triage, not a new
ticket. Since that verdict stopped closing anything, the push-back now
lands on a live thread instead of on a strikethrough. **A CLOSED issue is
outside this whatever it carries**: closed as `completed` by a merged fix
it carries `bug:confirmed` and a comment there is a conversation about
work that is done; closed by the maintainer after they read a
`bug:not-a-bug`, it is a human decision, and re-triaging it would be the
pipeline second-guessing the person it answers to. The
order matters: reset first, because `triage:done` left over from the first
pass would make the verification below pass over a run that did nothing —
and the reset **reads itself back** and fails the job when the labels did
not move, because `gh api -X DELETE` cannot tell an absent label from an
expired token. The bot exclusion is what stops the loop: the verdict this
job posts is itself a comment. The reporter clause is what stops a
passer-by — opening an issue costs a triage by design, taking one over does
not — and it says `OWNER` rather than `MEMBER`/`COLLABORATOR` on purpose,
since `author_association` is a relationship and not a permission: on an
organisation-owned repository those two include the Read and Triage roles,
which hold no write access at all. The prompt's duplicate guard is stated the same way for
both cases: a verdict is a duplicate only when nothing has been said since
it.

`tests/Security/IssueTriageWorkflowPermissionsTest.php` asserts that
shape: the labels read back, both halves of the predicate, the retry, its
gate, the single shared prompt and the single shared argument list, the
comment trigger with each clause of its guard, the label reset that must
precede the agent — and the write boundary above: that no allowed tool is
the bare server or carries a writing verb in its name, that a schema comes
back with the verdict as an enum, that the shell is what maps a verdict to
a label — and, since #181, that the list is also *sufficient*: the tools
that read an issue and its comments are there, under every spelling, in
both workflows.

**A verdict replaces the one before it.** The label reset strips the old
`bug:*` labels when a *comment* brings an issue back, but that step is
skipped on the `issues:` path — and a reopened issue is re-triaged from
there. #181 came out of it carrying `bug:confirmed` *and* `bug:not-a-bug`:
one was the answer, the other was the answer before the reporter corrected
it, and the pair told a maintainer nothing. The removal now sits beside the
write, in both workflows, and is asserted there — together with the read-back
that makes it safe: each deletion is allowed to fail, because the ordinary
reason one fails is that the label was not there, so what the job trusts is
the label set it reads afterwards. Exactly one `bug:*` label, or none for a
feature request, or the run goes red naming what it found.

`.github/workflows/issue-backlog-scan.yml` is the same triage, applied to
the issues that workflow never saw: everything filed before it reached
`main`, and everything whose run was lost to a cancelled job or a failed
one. It runs at 03:17 UTC, takes the **oldest five** open issues carrying
`triage:pending` or no triage label at all, and runs the same skill file on
each. Same permissions, same absence of a checkout, same reasoning — **and
the same verification, retry and red run**, because it met the same failure
the first time it ran.

That is worth stating plainly, since this file is where somebody will look
for it. Dispatched by hand the moment it merged, with four issues waiting,
the scan triaged **one** of them and ended `success` after 29 turns of a
180-turn budget. Nothing stopped it; it treated one issue as the task. A
safety net that reports success over three reporters it never answered is
not a safety net, it is a second place for issues to disappear — so it now
counts the candidates **before** the agent runs, counts them again after,
and compares what the run cleared against what it selected.

Against what it *selected*, never against an empty backlog: the cap is five
a night by design, so a backlog of two hundred leaves a hundred and
ninety-five behind and that is a complete run. Two details in that counting
fail silently when wrong, and both are asserted in
`tests/Security/IssueTriageWorkflowPermissionsTest.php`. GitHub's `/issues`
endpoint **returns pull requests too**, and a pull request carries no
triage label — so without excluding them every open pull request counts as
an untriaged issue and the job goes red every night demanding the agent
triage things that are not issues. And the one-hour cutoff is captured
**once**, before the agent, then reused: recomputing it afterwards would
let an issue that was fifty-nine minutes old at the start join the
candidate set at the end and read as work the agent failed to do.

The minute is 17 and not 0 on purpose: GitHub defers and drops scheduled
jobs under load, and load peaks at the top of the hour. A dropped run is a
night of backlog nobody triages, and nothing reports it.

It also leaves alone any issue **opened in the last hour**. The two
workflows cannot share a lock — one groups its concurrency per issue
number, the other per workflow, and GitHub offers nothing spanning the two
— so a brand-new issue would look untriaged to both agents at once and the
reporter would get two verdicts on the same report. Waiting costs nothing:
the per-issue job either labelled it, or failed and this scan takes it
tomorrow night.

The cap is the design, not a limitation: without it the first run against a
real backlog posts a comment on every untriaged issue at once, which is
both a large bill and a bad morning for whoever filed them. A backlog is
drained over nights.

Four GitHub behaviours shape that file, and all four fail *silently* —
they are in the list at the end of this document for that reason, and
repeated in the file's own header because that is where somebody editing it
will be looking.

**And a fifth, which cost this workflow two days of not running at all.**
A context named where it is not available does not resolve to an empty
string: it makes the whole file an **invalid workflow**. This one
interpolated `${{ steps.before.outputs.selected }}` into a job-level
`env:`, and `jobs.<job_id>.env` is built before the first step runs, so
the `steps` context is not among the ones it may read. What GitHub does
with an unusable workflow is the part nobody expects: it creates a
**failed run attributed to the push** — for a file that declares no
`push:` trigger — with zero jobs, no log to open, and the run named by
its file path instead of by its `name:`. 124 of those accumulated across
every branch between 2026-09-06 and 2026-09-08 (issue #256), and the tell
was in the name: every `push` run was called
`.github/workflows/issue-backlog-scan.yml` and every `schedule` run was
called `Issue backlog scan`. The louder half was invisible: an invalid
workflow does not run for its own triggers either, so the nightly triage
made **zero** scheduled runs while the bad line was on `main`, and the
only symptom was a red run for an event nobody had asked for. The prompt
now carries a `__SELECTED_ISSUES__` placeholder that the `before` step
resolves into `GITHUB_ENV`, which keeps the one-copy property the
job-level `env:` was there for;
`tests/Architecture/WorkflowContextsAreAvailableWhereTheyAreUsedTest`
refuses the `steps` context outside a step in every workflow here.

`.github/workflows/external-sources-check.yml` watches the pages outside
this site that it depends on (issue #355). Every Monday at 05:41 UTC it
checks the repository out and runs `scripts/check-external-sources.php` —
the script the sixth release gate runs, over the register
`Core\ExternalSource\ExternalSources`. Both the weekly run and the release
gate pass `--retry-unreachable`, which asks a second time a source that did
not answer at all (issue #760: a host answering one request in three made
the gate a coin toss; issue #1405: the same silence made the weekly run
file an issue for an address that was right, `scaleway-privacy` among them)
— never one that answered with a status, which a 404, a 410 or a 500 still
is. `Tests\Architecture\ExternalSourcesWeeklyRetryTest` pins the option in
the workflow, so taking it out is seen. When every source conforms the job
ends there, green, having opened nothing. On a divergence, Claude reads the
changed pages by `.claude/skills/external-sources/SKILL.md` — what moved,
the new address, the new fees amounts — and returns one title and body per
divergent source as JSON; a shell step then opens an issue per source, or
comments on the one already open for it, found by a hidden
`<!-- external-source:<id> -->` marker. A fingerprint of the script's own
wording stops a weekly repeat of a divergence the issue already reports —
unless the earlier report had no analysis and this week's has one, which
is then added.

The split is issue-backlog-scan's: the agent holds read tools only (the
checkout, the web, GitHub's read tools), the source ids come from the
script and not the model, and if the agent returns nothing the issue still
opens with the script's report as its body. Permissions are `contents:
read`, `issues: write`, and the `id-token: write` the action's
authentication needs. An issue opened with `github.token` starts no
workflow, so `issue-triage.yml` never sees it: the workflow applies
`bug:confirmed` itself, the label AGENTS.md asks for on a filed defect. And
like the backlog scan, it is a `schedule` workflow — GitHub disables those
after sixty days without activity on the repository, silently. `tests/Architecture/ExternalSourcesAreRegisteredTest`
keeps the register honest: a federation or console URL in shipped code that
it does not list, a listed file that no longer names its URL, or a
`module.json`/`schema/core.sql` default that differs from it fails the
build.

The same workflow's second job, `native-engine` (issue #1955), runs the
security gate's `scripts/check-native-advisories.php` every Monday too: the
C engine inside MuPDF.js, its version read from the WebAssembly module that
`npm ci` installs, against the NVD's version ranges and the Debian security
tracker, with the applicability register `scripts/native-advisories.json`.
It opens no issue — an applicable, unpatched flaw of a shipped component is
reported as `SECURITY.md` says, not in the public tracker. A CVE that needs a
decision, or a source that did not answer, turns the job red, and the
scheduled run's failure notice is the signal. It checks the default branch's pin, which is the next release's: a CVE that hits only the engine of a release already out is seen here only while `main` still pins that engine. The tag workflow runs the same check (`release.yml`, job `native-engine-evidence`) and files its output in the evidence pack. What to do then:
`SECURITY.md` (update MuPDF.js first; otherwise write the analysis into the
register). Blind to: a CVE neither source has published yet, and a flaw in
the engine's own bundled libraries that is filed only under their names.

`.github/workflows/claude-review.yml` is the AI reviewer; see below. It
carries two jobs: `Claude review`, which reads the diff, and `Claude review
status`, which posts the comment saying what that check's green means. They
are separate jobs so that the write permission the second one needs never
reaches the step that runs Claude.

The steward skill (`.claude/skills/steward/SKILL.md`) maps each job to the
local command that reproduces it, and records which ones cannot be
reproduced locally at all. Changing a job's name, commands, engine or
environment makes that table wrong — update it in the same change.

## Code review

Three readers, none of which blocks a merge on its own judgement. The
Claude review carries a second, security pass on sensitive diffs — see
§ The security pass below.

**CodeRabbit** — configured in `.coderabbit.yaml`, free on this public
repository. Reviews **once, when a pull request opens**;
`auto_incremental_review` is off, because a pull request that answers its
own review takes several corrective pushes and re-reviewing each one buys
little while spending an hourly quota (10 included reviews per hour, and
this repository has exhausted it in a busy morning). Ask for another pass
with `@coderabbitai review`. `request_changes_workflow` is off so it cannot
submit an approval that would satisfy a required review. Its
`path_instructions` point it at the rules a diff can break here without any
check noticing, and `knowledge_base.code_guidelines.filePatterns` is what
lets it actually open `ARCHITECTURE.md`, `SECURITY.md`, `design.md` and
`CONTRIBUTING.md` — the built-in defaults cover `AGENTS.md` and `CLAUDE.md`
and not those.

**Reviewing once has a cost, and it is not the missed findings.** Everything
CodeRabbit posts is pinned to the commit range it first read — not just the
findings, but the walkthrough, the file list, the merge-risk line and the
**pre-merge checks**. The comment carrying all of it is rewritten in place
on every push, so it reads as current at a glance. On #320, ten commits in,
its Title check reported that the title announced rich-text editor changes
« qui ne figurent pas dans les changements fournis ». They were there, in
commits 2 to 10; it had read commit 1. **A verdict pinned to an old diff
does not announce itself as stale — it announces the pull request as
wrong.** Its own « Commits » block names the range it actually read
(`Reviewing files that changed … between <base> and <sha>`), and that line
is what to check before treating any of the rest as a statement about the
pull request in front of you. `@coderabbitai review` re-reads the current
head.

**And it reads the diff, and only the diff.** It runs no test, computes no
coverage, starts no browser: everything under § Tests above is invisible to
it, and so is every runtime behaviour those layers exist to catch. That is
the division of labour between the three readers rather than a shortcoming
— but it means a CodeRabbit finding, like any reader's, is a claim to check
against the code, not a result. The habit at the end of § The failure mode
this repository keeps meeting applies here in both directions: ask what its
comment would look like if it had not read this diff. Pinned to commit 1,
it looks exactly the same.

**Claude review** — `.github/workflows/claude-review.yml`, running
`anthropics/claude-code-action` against the maintainer's Claude subscription
via `CLAUDE_CODE_OAUTH_TOKEN`. Runs on open, ready-for-review, reopen and
**every push**; the `claude-review` label asks for a pass without one. Read
the header of that file before changing it: it documents a gap that matters
and is not obvious.

It reports findings as inline comments and says nothing when it finds
nothing, so a second job, **`Claude review status`**, posts one comment per
pull request — rewritten in place on every run — stating whether the review
ran, was skipped, or failed. Without it, a green check and no comment means
either "read it, found nothing" or "declined to read it", and only the run
log tells you which.

**It made 105 runs before anybody could show that one of them had
reviewed anything, and the check was green for all of them.** The reviewer
really ran; on every run sampled it never got past the first step of the
command it was given. `claude_args` granted a single
tool — the one that posts a finding — because that is what makes the action
install the inline-comment MCP server. True, and incomplete: the same list
is the permission allowlist, and the code-review command is built entirely
on subagents. The four runs sampled had each spent five turns, been refused
exactly one tool, launched no review agent and posted nothing — on a
one-line pull request (#193) and a twenty-five-file one (#200) alike, and
with no Opus model in any of them, which the command's two bug-hunting
agents are by definition. Meanwhile CodeRabbit was finding real defects in
the same diffs. What the reader above said about all of it was "Reviewed,
nothing to report".

**The refused tool was `Skill`, and it was not `Task`.** The first run that
kept a transcript naming its denials was #208, and it named four. The first
is the whole story: `Skill{skill: "code-review:code-review"}`. The `prompt:`
this workflow passes is a slash command, and a slash command is invoked
through the `Skill` tool — so on all 105 runs the code-review procedure was
never loaded, and what ran was an agent improvising a review from the diff
with whatever tools it happened to hold. It also settles the question
`issue-triage.yml` left open: built-in tools **are** gated by
`--allowedTools`. The other three denials were one `git fetch` of the pull
request head, refused and retried twice; `Skill` is granted, and the fetch
was granted then and taken back since (below).

**And that same run found a third way to review nothing.** It ended with
`result` reading *"Waiting for the background diff-summary agent to
complete before proceeding to the parallel review step"* — three review
agents spawned, two collected, no comment posted, `subtype: success`. A
subagent starts in the background unless the caller says otherwise, and
ending a turn to wait for one works in a session a person can resume;
nothing resumes a workflow run. Launched was 3 and, with the refused tools
granted, refusals would have been 0 — so **both signals added on 2026-09-07
would have passed it**, and the comment would have read "Reviewed, nothing
to report" over a review that stopped in the middle. The status job now
reads a third number, `subagent_stats.completed` against `spawned`, and
goes red when they differ; the reviewer is also told in
`--append-system-prompt` to wait for the agents it launches, which is a
mitigation rather than the guard, because it asks a model to remember
something.

Three things changed on 2026-09-07, and the third is the one that
generalises:

- The reviewer is granted the tools its procedure needs — `Task`/`Agent`
  first — and told, through `--append-system-prompt`, that the status
  comment below is written by the workflow rather than by Claude. Step 1 of
  the command stops the whole review when it believes Claude has already
  commented, and that comment is headed "Claude review".
- `show_full_output: true`, so a run keeps its transcript. Three rounds of
  fixes to the issue triage could not find its cause because no run kept
  one; the first that did explained it in a line.
- **The status job reads that transcript instead of the exit status**, and
  **goes red when it cannot show a review happened**. Its signals are how
  many review agents were launched, how many of them finished, and how many
  tool calls were refused: facts about the run, not estimates of it, and
  none needs a threshold. A refusal is disqualifying when it falls outside
  the refusals this workflow has **decided** — declared once, in
  `DELIBERATE_DENIALS` at the top of the file, so that a refused call the
  allowlist meant to refuse is the allowlist working and a refusal of
  anything else is a gap. See below for why that is a declared list rather
  than one tool name.
  `tests/Architecture/ClaudeReviewIsVerifiableTest` pins each of these
  against the single edit that would undo it.

**The first review that ever ran end to end was #217**, the first pull
request after that fix landed: 10 min 47 s against the 13 seconds a
declined run takes, `Skill` in its tool list, sixteen agents launched and
sixteen finished, `claude-opus-5` among its models for the first time, five
inline findings posted — a stale SSRF claim, a route count off by 130, two
paragraphs describing a cron that no longer exists. It also **failed the
status check**, over nineteen refused `Bash` one-liners (`grep`, `ls`,
`find`, `wc`, `jq`, and five `python3 -c` / `php -r`) that it went on to do
with `Grep` and `Read` instead. The read-only utilities are granted now;
the interpreters are not and will not be, because that job carries
`CLAUDE_CODE_OAUTH_TOKEN` and `id-token: write` past a diff this repository
does not control, and `pull-requests: read` bounds neither. That is the
"say in this file why it must stay denied" branch the steward skill offers
next to "grant it", and it is why the verdict counts refusals outside
`Bash` rather than all of them: a check that cries wolf over its first real
review is a check people learn to skip.

**What bounds the two reviewers is their tool lists, not the job's
`permissions:`** (issue #2045, finding L29 of the audit of 23 December
2026). The action trades `id-token: write` for the Claude GitHub App's own
token and gives that to the agent, so `pull-requests: read` bounds nothing
the agent does: on run 51238377996 (#2012) a granted `gh pr comment`
posted as `claude[bot]`, where this file had said it would get a 403. A
first fix narrowed the shell commands granted; the review of #2070 then
found each remaining one reaching further than its name —
`wc --files0-from=/proc/self/environ` printed the environment,
`gh pr view --jq env` the App token, `git diff /dev/null <path>` a file
outside the checkout, `git log --output=.git/config` rewrote git's
configuration and with it what the next `git diff` ran — and a permission
rule matches a command's prefix, not what its flags do. So **the reviewers
have no shell** (the maintainer's choice over a longer deny list): `Bash`
is denied whole, and a step before each agent, in which no agent runs,
writes into `.pr-review/` what they used it for — the diff, the changed
paths, the commits, the head sha, the pull request and its inline
comments. That step fails when the branch itself ships a `.pr-review`
(a link committed there would receive its writes), and a call naming
`.pr-review` in its path, pattern or glob counts as opening the diff only
when it is a Read of `diff.patch`.
They read those and the repository with `Read`, `Grep` and
`Glob`, and post only through the action's inline-comment tool. Also
denied: Write, Edit, WebFetch, WebSearch, and reading /proc, Claude's
settings and the runner's temporary directory. The allowlists are compared
whole by `ClaudeReviewIsVerifiableTest`, so any grant added later fails
there. `CLAUDE_CODE_SUBPROCESS_ENV_SCRUB` stays, with bubblewrap installed
for it, for the hooks that still start processes. The summary the
code-review skill posts when it finds nothing is a refused `gh pr comment`;
the status job writes that verdict. A pull request that edits
`claude-review.yml` is not reviewed (the action skips it), so the first run
that shows these limits at work is the one on the next pull request.

**"A refusal is red unless it was decided" needed somewhere to write
"decided".** The rule above shipped as a single literal — the count
excluded `Bash` and nothing else — and every tool decided after it was
decided in a comment the check could not read. So the check called three
complete reviews "not a review", in three pull requests, over three
different tools: `Bash` on #224 (fixed by #254), `Write` on #260,
`WebFetch` on #259. That is a series rather than a coincidence, and
naming a fourth tool in the `jq` would only have added a term to it
(issue #261). The decided refusals are now one list at the top of the
workflow, read by the `jq` that counts and named in the comment that
reports, with the reason for each written beside it. `Write` and
`WebFetch` are on it as refusals rather than grants: the run that settled
it (34260813534) was refused `Write` twice, both times for a throwaway
script to check string literals against a file, inside a run of
twenty-three refusals that also included `python3`, a heredoc, a loop and
a pipe — granting `Write` would have cleared two of twenty-three and left
the review red at the next loop. The reviewer did not need to write; it
needed to run code, which is the one thing this job will not grant. And
`WebFetch` does not inherit `Write`'s cheapness at all: a file in a
throwaway workspace is inert, while an outbound request to a URL the
agent chose, from a job holding `CLAUDE_CODE_OAUTH_TOKEN` and
`id-token: write` past an untrusted diff, is an exfiltration channel.

**The truncated reviews had a tell, and it was in the tool list.** On
2026-09-08 the same commit was reviewed twice and stopped part-way both
times — 7 agents launched, 3 collected, three minutes and two dollars
against the 11 min 37 s and 8-of-8 of a complete pass on the same pull
request. `ScheduleWakeup` appears in the tool list of every one of those
runs and in neither of the two complete reviews of that day (issue #262).
A reviewer that schedules a wake-up has ended its turn, and nothing wakes
a workflow run up: the SDK closes it a success with four agents still
reading, which is the #208 failure in a new spelling. It is refused now,
declared on the same list, and the prompt says why — there is no later
turn to schedule. The `spawned` against `completed` comparison remains
the guard; this only stops the reviewer walking into it.

**Then it happened again under another name, which is the lesson rather
than the repeat.** Run 34447638775 (pull request #299) stopped at 7 agents
launched and 3 finished — the September figures to the digit — and
`ScheduleWakeup` appears nowhere in its tool list. `Monitor` does, refused,
the only refusal of that run outside the decided list (issue #300).
Refusing a tool *by name* had closed the door taken first, not the
behaviour behind it: « arrange to be called back later », which a one-shot
run cannot do whatever it is spelled. `Monitor` is on the list now and the
prompt names both, but the list is still an enumeration, and an
enumeration only covers the spellings somebody has already met. **A third
name on a truncated pass is the signal to stop enumerating** — that is
written beside the list itself, so whoever meets it does not simply add a
fourth line. What makes the enumeration survivable meanwhile is that the
launched-against-finished guard catches the truncation every time; the
cost of a new name is a review to re-run, not a diff nobody read.

**The third name arrived on 2026-09-20, and it has no name.** Between
2026-09-10 and that day the workflow made 300 runs: 221 green, 41
cancelled by `concurrency`, and **35 red**. Every one of the fifteen
sampled was red on the same signal — agents launched and never collected
— and not one of them had been refused a tool outside the decided list.
`ScheduleWakeup` and `Monitor` appear in none of them. What the
transcripts carry instead is a field that was never set:

| run | `requested` | started in background | collected | outcome |
|---|---|---|---|---|
| 35514703160 | **unset 2** | 2 | 0 of 2 | stopped in the setup step |
| 35515224252 | background 5 / foreground 3 | 5 | 2 of 8 | stopped mid-review |
| 35513770169 | background 1 / **foreground 11** | 1 | 12 of 12 | five findings posted |

Three runs on the same pull request, within two hours, on the same
allowlist and the same prompt. The only variable that moves is which
agents were told to run in the foreground — and in the first of them the
flag was not set to `true`, it was **not set at all**. A subagent whose
caller says nothing starts in the background, so the mistake no longer
needs a tool to be spelled with, and an allowlist cannot refuse a
default. The prompt has asked for `run_in_background false` since
2026-09-08; asking is what produced those rows.

The first run also shows the reviewer trying to obey and having nothing
to obey with. It called `ListAgents`, which only reports; then ran
`Bash true`, described in its own transcript as *"no-op, waiting for
background agents to complete"*, which returns instantly; then ended its
turn. Nothing in the allowlist blocks, because everything that blocks had
been refused as a way of "arranging to be called back later".

So the enumeration stops being the answer, and what replaces it is not a
name but a default: every `Agent`/`Task` launch in a workflow run now
starts in the foreground, whether or not its caller said so.
`.claude/hooks/subagents-in-foreground.sh` rewrites the call before it
runs, through the `updatedInput` a `PreToolUse` hook may return — and
that the reviewer's session loads this repository's hooks is a fact about
the action rather than a hope: its SDK options carry
`settingSources: ["user", "project", "local"]`, and the `SessionStart`
hook already fires in every review run. Scoped to `GITHUB_ACTIONS`, it
leaves interactive sessions their background agents, which they can
collect because they have a later turn and a person to wake them.

**It is also the cheapest change in this section.** Across twelve
complete runs, cost tracks **turns** (r = 0.86) and not agent count
(r = 0.06) — and the high-turn runs are exactly the backgrounded ones,
because a main thread with no blocking primitive polls its agents turn
after turn and re-sends the conversation each time:

| run | started in background | turns | cost |
|---|---|---|---|
| 35511781916 | 9 | 608 | 24.23 USD |
| 35510803664 | 7 | 346 | 12.01 USD |
| 35500543867 | 9 | 305 | 10.14 USD |
| *eight runs, all foreground* | 0–1 | 15–38 | 3.19–10.98 USD |

So the same defect that leaves part of the diff unread also roughly
doubles what the run costs. The median complete review is 8.80 USD.

**The hook grants what it rewrites, and that is why a workflow has to opt
in.** Claude Code applies `updatedInput` only on an `allow` decision, so
the hook necessarily allows the `Agent`/`Task` call it rewrites. A hook
that fired on every workflow run would therefore have granted both tools
inside `issue-triage.yml`, **which denies them on purpose** —
`--disallowedTools "Agent,Task,ScheduleWakeup,…"`, itself the fix for
2026-09-05, when a backlog scan spawned three `Agent` subagents,
scheduled a wake-up, ended its turn, and three reporters got nothing. A
hook written to stop lost subagents would have re-opened the door to
exactly that, in another workflow, in silence.

So the hook does nothing unless the job sets
`CLAUDE_SUBAGENTS_FOREGROUND=true`, and only the review job sets it.
Adding that variable to a workflow is a decision with two halves — every
subagent runs in the foreground, **and** `Agent`/`Task` are granted there
whatever the allowlist says — so it does not belong in a job that means
to deny them. `Tests\Architecture\SubagentsStartInForegroundTest` pins
both halves: the hook stays silent without the variable, and
`issue-triage.yml` neither sets it nor stops denying the tools.

Within the review job the grant changes nothing, since `claude_args`
grants `Task` and `Agent` outright — but it does mean removing `Agent`
from that list would no longer stop a launch. The hook's own header says
to delete it in the same change if that day comes.

**The guard stays, and it is the reason a hook is allowed to be the fix
at all.** A hook that is absent, unreadable or silently wrong has to be
caught by something that reads what the run did rather than what it was
told to do. Three things changed there on the same day, and none of them
loosened it:

- **`spawned == 0` became its own verdict.** `agent_calls` counts
  Agent/Task *tool calls*, which a transcript records whether or not the
  call started anything, while `spawned` counts agents that started. A run
  whose every launch was refused therefore had `agent_calls` above zero
  and `spawned` equal to `completed` equal to zero — the green branch. The
  signal built to catch #208 would have reported #208 as "Reviewed,
  nothing to report".
- **Agents that ended early stopped being called "still reading".**
  `completed != spawned` is true for an agent in flight, for one that
  failed and for one that was killed; the comment said the first about all
  three. `failed` and the three `killed` counts are read now, and that
  ending has its own sentence.
- **The verdict names the cause.** The status comment carries a
  `Review agents started in the background` row, because that number is
  what separates a truncated run from a complete one and it used to live
  only in a transcript nobody opens.

What did **not** change is the strictness: 154 agents of 155 is still red
(run 35462506063, 9.08 USD, findings posted). One agent still reading is
one part of the diff nobody read, and a ratio does not make it read. The
answer to a review that loses one agent in a hundred is to stop losing it
— a gate widened until the loss fits through is the failure this whole
section is about.

**The review procedure cannot be pinned, so it is now reported.** Both
actions are pinned to a commit, but `plugin_marketplaces` is handed to
`claude plugin marketplace add <url>`, which takes a URL and not a ref
(anthropics/claude-code-action, `base-action/src/install-plugins.ts`):
the procedure that runs is whatever that marketplace's default branch
holds when the job starts. That is not theoretical — `ReportFindings` and
`TaskStop` appear in the tool list of runs from 2026-09-14 and in none
before. The status comment now carries the commit the run actually
loaded, which turns "the reviewer behaves differently today" from a
mystery into a diff between two rows.

**A skip after the eligibility checks is no longer a review** (issue
#1160). The code-review procedure opens with eligibility agents — is the
pull request closed, a draft, already reviewed by Claude — and stops there
when one of them says yes. Run 43150076305 did exactly that on #1148: it
found Claude's own inline comments on an *earlier* head, launched two
agents, collected both, and ended « I must stop and not proceed with
another review » — and every count above agreed with itself, so the
comment said "Reviewed, nothing to report". The evidence step now reads
two more things off the transcript: `diff_reads`, the tool calls that open
the code (`Read`, `Grep`, `Glob`, or a `Bash` call that *is* a `gh pr
diff`, `git diff` or `git show`; an eligibility check needs none of them),
and `declined`, whether the final message says it stopped. Either one
gives the verdict « The reviewer declined to review », red — the wording is
the second line of evidence rather than the only one, since the procedure
is not pinned and its sentence can change. The prompt now also says that
comments on an earlier commit review that commit, not the new head.

**And the reviewer was told to stop trying to save the diff to a file.**
One run on #403 spent 40 refused `Bash` calls on it — `>`, `|`, `tee`, a
heredoc, twice with `dangerouslyDisableSandbox: true` — before falling
back on fanning the work out to background agents. The shell operators
stay denied for the reason the interpreters do, and the prompt now says
so and names what to use instead: `git diff` per path, `--name-only` for
the list, `Read` and `Grep` for the contents.

**What the reviewer costs, and where that money actually goes.** A
complete review has a median cost of 8.80 USD and a median wall-clock of
11.7 minutes (p90 17.8, longest 25.2) — against a CI median of 18.5
minutes, so **the review is not the critical path for a merge**, and
making it faster would not make anything merge sooner. Over the 300 runs
to 2026-09-20 the bill is of the order of 2 000 USD for ten days, and it
is not spread evenly: 300 runs fall on 36 branches, median 2 runs each,
**and the four largest pull requests account for 200 of them**. One
+8 756-line diff was reviewed from scratch 66 times.

That distribution decides which levers are worth pulling, and the two
cheapest are not in this file:

- **Keep a long-lived pull request in draft while it is being iterated.**
  The review job already skips drafts and `ready_for_review` picks the
  pull request up the moment it stops being one, so this costs nothing to
  adopt and gives up no guarantee — the diff that gets reviewed is the
  one somebody means to merge. On the window measured it would have
  removed something like half of all runs.
- **The `settle` job** above, which moves the existing mid-review
  cancellation to before the money is spent. Worth about the 13.7% of
  runs that are cancelled today, and it costs twelve minutes of latency
  on every push — see the job's own comment for why twelve.

**What is not worth pulling: a cheaper model for the bug-hunting
agents.** The orchestrator is already Sonnet; only the bug-hunting
subagents are Opus, and they are the part doing the reasoning the review
exists for — multi-hop, cross-file findings like *"a late-arriving copy
after the 2-day sweep is never pruned, causing full mailing content to be
permanently retained"*, which contradicted a privacy notice written in
the same pull request. The measurement also says it would not help much:
cost tracks turns, not agents. And it is not a setting — the plugin asks
for `"model": "opus"` per agent, `--model` does not override that, and
the procedure is not pinnable. If the question comes back, answer it with
an eval over the pull requests where the reviewer has already posted
verified findings, not with an opinion.

**Two more names went on the list, and they are a different shape — the
truncation rule above is not what they trip.** Pull request #321 went red
three times over two tools: `Edit` on run 34735356561 (12 agents launched,
12 finished) and `WebSearch` on 34737982651 and 34740739636 (16 of 16, then
10 of 10). Every one of those runs completed every agent it started, posted
its findings inline, and was then reported as "not a review". Nothing was
truncated, so « a third name on a truncated pass » had not happened; what
had happened is smaller and duller. `Edit` is `Write`'s other door and
`WebSearch` is `WebFetch`'s — each pair is one decision, and only one half
of each had been written down. The reasons carry over unchanged: a reviewer
has nothing in the checkout to modify, and a search query leaves this job
for something the agent chose exactly as a fetched URL does, from a run
holding the subscription token while reading an untrusted diff.

**What that cost is worth noting, because it is the argument for naming
both halves of a pair at once.** The check is the one required context a
review can fail on its own, and it was red on four of five heads of a
single pull request while the reviewer was doing its job perfectly — on
the last of them posting « No issues found ». A gate that cries on a clean
diff is a gate people learn to merge past, which is the same extinction
mechanism `docs/exigences-non-fonctionnelles.md` §4 describes for an alert
with no re-arm gap.

The fix has a delivery problem of its own, and it is this file's §
Reading a green result in miniature: the action refuses to run Claude when
`.github/workflows/claude-review.yml` differs from the copy on `main`, and
it exits `success`. So **the pull request that repairs this file gets
« Green without a review » and a red `Claude review status`**, which is a
REQUIRED check — it cannot merge on its own. That is how #262's fix
landed, and it needs the maintainer to merge with the required check
knowingly bypassed.

**Then a working reviewer found the ceiling.** #217 took 10 min 47 s
against a `timeout-minutes: 20` written when a review took a few minutes
and the number was a formality. Pull request #257 — 185 files, the whole
accepted backlog in one change — was cancelled at 20m20s and again at
20m21s on an independent run. Nothing was wrong with either run: the
reviewer was working when the clock stopped it. But `Claude review` is
one of the two required contexts on `main`, GitHub reports a cancelled
required check as unmergeable, and no re-run can help, because the second
attempt is as long as the first. **A ceiling written to bound a runaway
had become an undeclared size limit on pull requests**, and it announced
itself as a merge refusal rather than as anything about the reviewer. The
ceiling is 60 minutes now, chosen against what a review of that size
costs rather than against what a normal one does; issue #262 collects the
reviewer's defects, and this is the first that blocked a merge outright.

**It went down to 40 and came back.** On 2026-09-20 the ceiling was
lowered to 40 minutes against measurement: over 221 complete reviews the
longest had taken 25.2. Two weeks later pull request #823 (#720, step 6)
was cancelled at 40m20s on two different heads, each time with the
reviewer still working, and was unmergeable for nothing, as #257 had been
at 20. The ceiling is back at 60 (#824). The lesson is the same one twice:
the longest review measured is not the longest review a real diff needs,
and a ceiling set from the first becomes a size limit on the second.

The mirror of § Reading a green result applies here: a **red** result can
prove nothing too. Cancelled is not failed, and neither is a verdict on
the diff — the run has to be read before either is treated as one.

**SonarQube Cloud** — posts a Quality Gate on each pull request. It is
skipped entirely on pull requests from forks, because `SONAR_TOKEN` is not
exposed to those runs. Absence of the comment there is not a failure.

### The security pass

**What it is.** A second Claude pass in `.github/workflows/claude-review.yml`
(issue #1926), after the same twelve quiet minutes as the review, that reads
the diff against `.claude/skills/security-checklist/SKILL.md`: sixteen
questions drawn from the five audits of November and December 2026, each
with the issue that shows it going wrong. The review hunts bugs and
departures from `CLAUDE.md`, and `CLAUDE.md` points at `SECURITY.md` without
summarising it, so until this pass security was reviewed by chance — and
two audit findings, #1900 and part B of #1914, came in through pull
requests that review had read. Agents that **write** code are sent to the
same file by `AGENTS.md` § Security checklist: preventing beats reviewing.

**When it runs.** Only when the diff touches a sensitive zone. The
`Security scope` job reads the list of changed files and their patches and
tests them against `SECURITY_SENSITIVE_PATHS` (routes, controllers,
`core/Security`, `core/Http`, `core/File`, `core/Mail`, `core/Notification`,
`core/Maintenance`, `core/Scheduler`, inbound-mail consumers, the three entry
points, the workflows, `SECURITY.md`) and `SECURITY_SENSITIVE_CONTENT` (the
AI connector, an external program or a library that starts one, `|raw`,
`innerHTML`), both at the top of the workflow. A pull request that touches
none skips the three security jobs and is not lengthened. A file whose diff
GitHub is too large to show counts as touched, since its content cannot be
tested. `Tests\Architecture\SecurityReviewIsWiredTest` holds the two
expressions to the zones the checklist names.

**How it reports.** `Claude security review` runs one agent — no subagents,
`Task` and `Agent` refused on purpose — with the review's read-only
allowlist. Each finding is **one inline comment** on the line concerned:
the abuse scenario in one sentence and the number of the question. Its last
message carries `SECURITY-VERDICT: none` or `SECURITY-VERDICT: N findings`
and names the questions it actually asked. `Claude security review status`
then posts one comment, rewritten in place, with the verdict, what sent the
pull request there, the turns, the refusals, the cost and the duration —
read off the transcript by the review's own reader (a YAML anchor, so the
two cannot drift) — and the pass's last message in a fenced block. It goes
red only when no pass can be shown to have happened: never started (the
workflow differs from `main`), no transcript, an error, a tool refused that
was not decided, no code opened (reading the checklist itself does not
count), no verdict line, or a verdict whose finding count differs from the
inline comments that were actually posted. A pass that does not say what
it found has not found nothing.

**What « non-blocking » means here, exactly.** Neither check is required:
the ruleset names `Claude review` and `All checks` only. But the findings
are review threads, and § Branch ruleset on `main` requires every thread
resolved before a merge, so **each finding holds its pull request until it
is answered**. That was the maintainer's choice over a summary-only trial.
A security thread is closed by the maintainer, never by the agent that
wrote the fix — so a false alert costs the maintainer a reply, and the false
alert rate is what the trial measures.

**What it does not replace.**

- **It sees the diff, and only the diff.** #1901 was a neighbouring path
  nobody had modified; no pull request review would have found it. A full
  audit is still needed before each major release.
- **The author and the reviewer are the same model**, with the same blind
  spots.
- **It costs a second run** on every sensitive pull request, and its
  duration is reported on the comment so the cost is seen, not guessed.
- **The pull request that changes `claude-review.yml` gets no pass**, for
  the reason the review gets none: the action refuses to run a workflow that
  differs from `main`, and the status comment says « Skipped by the
  action ». That pull request has to be read by a person, or by an agent
  asked to, before it merges.

**Promotion to a required check** is the maintainer's decision, on the
evidence of a few weeks of runs: the number of findings, the share of them
that were false alerts, and the time added. That record is kept on issue
#1926, together with the replay of the pass on the diffs that introduced
#1900 and #1914 B.

## Releases

`scripts/release.sh [--minor|--major] [--notes-file <path>]`, or the same
script on a runner through `.github/workflows/release-cut.yml` — see
§ Cutting a release on a runner below.

Both are optional: without a bump flag the patch component moves, and
without `--notes-file` the notes are the auto-generated commit list, which is
acceptable only for a manual release — see the end of this section.

**Fix first, release later.** Before running it, resolve every open GitHub
security item: CodeQL alerts, Dependabot alerts, and active SonarQube Cloud
findings. The gates below are the final check, not the fix.

Eight gates, all run **before** any commit or tag, one after another, and
the release stops at the first one that refuses. Six of them fail closed;
the two exceptions are the dependency age gate, which only ever warns, and
the deprecated browser API gate, which reports « non vérifié » rather than
refusing — see below for why, and § The failure mode this repository keeps
meeting for what makes that safe:

| Gate | What it checks |
|---|---|
| **Deployment** | production is on the previous release and answers `GET /api/version` |
| **Continuous integration** | `All checks` is green on the commit being released — or on its first parent when the commit differs from it by `VERSION` alone — and the working tree is clean |
| **Security** | `composer audit`, `npm audit`, the C engine inside MuPDF.js against the NVD and the Debian tracker (`scripts/check-native-advisories.php`, register `scripts/native-advisories.json`; a source that does not answer refuses too — issue #1955), open CodeQL findings, open Dependabot alerts |
| **Dependency freshness** | `composer outdated --direct`, and every vendored front-end library against its upstream release — GitHub releases for the committed ones, the npm registry for MuPDF.js, which is downloaded at build time and whose `package-lock.json` pin must match the registry's own tarball integrity; a newer version released less than 24 hours ago (`DEPENDENCY_GRACE_HOURS`) does not refuse and is named in the notes |
| **Dependency age** | `scripts/check-dependency-age.php` — the date of each dependency's most recent release, a column of the notes' inventory with a one-sentence assessment for any silent over a year; a warning for any that has published nothing for more than a year. Never refuses |
| **Deprecated browser API** | `scripts/check-deprecated-api.php` — whether any engine has removed `document.execCommand`, generic entry and per-command entries alike. Does not fail closed (with Dependency age, which only warns) |
| **SonarQube Cloud** | `scripts/check-sonar-release.sh` — see below; in pull request mode it also ends the `sonarqube` job of every pull request |
| **External sources** | `scripts/check-external-sources.php`: every page in `Core\ExternalSource\ExternalSources` — federation pages answer 200 with their expected content and the fees page's three amounts readable and equal to the scale shipped in `modules/fees/data/federal-scale.json`; provider console and legal links alive (2xx, 3xx, 401, 403) |

**The External sources gate is the one that looks outside the
repository**, and it is last for that reason: a federation page that moved
or a console that died says nothing about the code, but a release is when a
shipped default holding that address reaches every installed site. The
same script runs weekly (below, `external-sources-check.yml`), so a
divergence this gate meets should already have its issue. It has no
exemption for an unreachable network: a source that stays silent through
its second try (`--retry-unreachable`, issue #760) is a dead link, the same
as a 404. A status — a 404 included — is never retried and counts at once.

**None of them runs a test**, and that is the design rather than a gap.
PHPStan, both PHPUnit engines, the JavaScript analysis and tests, the
browser suite, the authorization matrix and the passive scan run on a
runner — on the pull request, on the push to `main`, and again on the tag,
where what each tool emits is signed into the evidence pack. Running them
on the releaser's machine as well used to take twenty-five of the release's
thirty minutes and was the *least* trustworthy of those runs: one database
engine where CI uses two, four of the reproductions on the wrong engine
entirely (see the steward skill), and a verdict appearing nowhere a reader
of the Release could check. The **Continuous integration** gate buys back
the one thing that was worth keeping — failing *before* the tag exists — by
reading the verdict GitHub has already reached on the same commit.

That gate refuses three ways, and each says something different: a dirty
working tree (the artifact is zipped from it while the verdict is about
`HEAD`, so uncommitted changes would ship untested), no `All checks` run
for the commit at all (never pushed, or the workflow never started — and
"no verdict" is not a pass), or a run that is red, cancelled, or still
going after a bounded wait.

**One verdict is borrowed, and only one.** When the commit being released
differs from its first parent by the file `VERSION` and nothing else — what a
version bump is, and what `release-cut.yml` needs because a runner cannot
push to `main` — the gate reads the parent's `All checks` and says so in the
notes, naming both commits. The tree is the parent's plus one line, the
bump's own pull request ran the pipeline with that line before merging
(`All checks` is required), and the tag's Release workflow runs every gate
again. It exists because that commit's own pipeline took over an hour on
`main` and was twice refused by a runner incident unrelated to its content.
A second file or a root commit is judged on `HEAD`, as before, and a red or
missing parent refuses. A merge is no special case: its tree is compared with
its first parent like any other commit's. `scripts/release.test.sh` pins each
of those cases but the merge.

**The dependency freshness gate has a window.** A newer version released
less than `DEPENDENCY_GRACE_HOURS` (24) ago does not refuse and is written
into the notes as not yet installed; an older one, one whose release date is
missing or unreadable, and any known advisory do. It holds only when every
release above the installed one is that young (read from Packagist, the
GitHub releases or, for MuPDF.js, the npm registry), so a package several releases behind is refused; a vendored
file, which no manifest audit sees, is also refused when a published
advisory affects its version. The preparation installs only versions
released more than six hours ago (AGENTS.md § Leaving the release gates
green), so a version published after the preparation cannot turn a green
rehearsal red. The window is a clock, though: a rehearsal that passes with
a version 23 hours old can be refused two hours later, once that version
has passed 24 hours — a release cut late needs the dependency updated.

Gates fail closed on a missing tool or service rather than silently doing
less.
**The Security gate has one deliberate exception**: a
`Resource not accessible by integration` answer to the CodeQL or Dependabot
alert query is a permission gap rather than a finding, so it warns and the
release continues — every other error from those calls still aborts, and
`composer audit`/`npm audit` block regardless, being unaffected by any GitHub
permission. A release that printed that warning has **not** been checked
against those two sources; the warning names the Security-tab URL to read by
hand. `AGENTS.md` § Releases governs what to do about it.

That exception belongs to **`scripts/release.sh`**, which runs with whatever
access the person (or session) running it has — and under `release-cut.yml`
that access includes both alert scopes, so the exception should not fire
there. **The Release workflow's own
`github-security-evidence` job no longer shares it for Dependabot** (issue
#831): the job asks for `vulnerability-alerts: read`, and a Dependabot source
it still cannot read **fails the job**, after the evidence has been uploaded —
a signed pack must not attest that one of its own sources went unread. Only
the code-scanning source keeps the warning-and-carry-on rule there.

**The SonarQube release rule, in one sentence:** 100% of findings must be
fixed, except those that are *all three at once* — software quality
`MAINTAINABILITY`, severity `LOW`, and tagged `convention`. An issue carries
a *list* of impacts and is exempt only when every one of them qualifies; an
issue with no impacts at all is not exempt.

**The dependency age gate** (`scripts/check-dependency-age.php`, issue #841)
answers what neither of the two before it can. The Security gate asks
whether a shipped version is *known* to be vulnerable and the freshness
gate whether a newer one *exists*; neither notices a dependency whose
maintainers have stopped, since nobody files an advisory against code
nobody reads and « up to date » is trivially true of a package that
publishes nothing. So this gate dates every dependency the notes'
inventory lists — each PHP package in `composer.lock` through Packagist,
each JavaScript package `package.json` names through the npm registry,
each vendored library through the npm package of its project — by
its most recent publication of *any* version (a project still shipping
fixes to an older branch is maintained). The dates are not a table of
their own: they are a column of the inventory (« Dépendances livrées »),
which the gate renders in place of the bare inventory, so each package has
one row with its version, licence and last publication. A dependency
silent for more than 365 days is marked ⚠️ there and gets an
**Évaluation** — one sentence saying whether that matters and whether to
consider replacing it in a later version, written by a person in
`INVENTORY_STALE_ASSESSMENT` (`scripts/dependency-inventory.php`); a stale
package with no entry prints *À examiner*, so a dependency going quiet is
a decision somebody has to write down. It is also named on « Vérifications
effectuées » and warned about on the console.

**It warns and never refuses**, by the issue's own wording: a stale
dependency is a question for the maintainer — replace it, fork it, or
accept it knowingly — not a defect in the commit being released. For the
same reason it is not fail closed: a registry that does not answer leaves
that package « non datée » in the table and in the report line rather
than stopping a release. Only the script's own failure, a lock file or
`package.json` it cannot read, exits non-zero, since a table that silently dated half the
dependencies would read as a complete one. `--skip-dependency-age-gate`
leaves the dates out: the notes then carry the bare inventory, its
« Dernière publication » column reading « non vérifiée ».

**The deprecated browser API gate** (`scripts/check-deprecated-api.php`) is
the other gate that does **not** fail closed — and, unlike the dependency
age gate above, one that can still refuse. It
asks whether any engine has removed `document.execCommand`, which six files
under `public/assets/js/` are built on (issue #379), by reading MDN's
`browser-compat-data` — the machine-readable form of what caniuse.com shows.
An unreachable or restructured source is reported as « non vérifié
automatiquement » in the release notes rather than blocking, because the
question is about a removal that has happened nowhere yet; a removal found
in the data blocks. The blocking half of that pair lives in the browser
suite, where `rich-text-commands.spec.js` exercises all twelve commands in a
real Chromium — see § The layers, and what each is for.

**Bypass flags** (`--skip-deployment-check`, `--skip-ci-gate`,
`--skip-security-gate`, `--skip-dependency-check`,
`--skip-dependency-age-gate`, `--skip-deprecated-api-gate`, `--skip-sonar-gate`, `--skip-sources-gate`)
exist for genuine emergencies. Each prints a warning naming exactly what
was not checked. Using one to route around a real finding is how a release
ships a known defect — and `--skip-ci-gate` is the widest of them by far,
since nothing else in the script looks at the code at all: a run with it
has been tested by nobody until the tag's own workflow says otherwise, and
that runs *after* the tag exists.

After the gates pass, the script bumps `VERSION`, commits, tags `vX.Y.Z`
and pushes the tag — and that push starts the second half. On a runner
(`--on-runner`) there is no commit, `VERSION` having been bumped by a pull
request beforehand, and the push starts nothing: the script dispatches
`release.yml` on the tag instead.

### The Release workflow and the evidence pack

`.github/workflows/release.yml` runs on every `v*` tag, and on
`workflow_dispatch`, which means two different things depending on the ref
it is dispatched on. **On a branch** it is how the chain is rehearsed
without cutting a version: the run keeps the pack as a workflow artifact
and creates no Release. **On a `v*` tag** it is exactly a tag push — the
tag's name and commit, SonarCloud's analysis of that commit required, the
draft created — which is how `release-cut.yml` starts every release, and how
a run that never started for a pushed tag is started by hand. Both are told
apart by one condition, `github.ref_type == 'tag'`, on the last step. It calls `checks.yml` with `evidence: true`, so **every gate
runs a second time, on a runner nobody configured by hand**, with each
tool's native output kept. Beside them it records the repository's open
CodeQL and Dependabot alerts as GitHub's API returns them (for CodeQL, or a
file saying the call was refused and where to read by hand; a Dependabot call
that is refused fails the job, the file being kept as the diagnosis), and fetches
SonarCloud's complete analysis **of the released commit** through
`scripts/sonar-evidence.php` — waiting for `ci.yml`'s analysis of that
commit if it is still running, and refusing if it never arrives, because
"not analysed yet" and "analysed and clean" are different answers.

Only if all of that is green does the last job build the pack: every
`evidence-*` artifact, a `manifest.json` naming the repository, the commit
and the run URL, a `SHA256SUMS` over every file, all in
`evidence-vX.Y.Z.tar.gz`. It **signs the archive** through
`actions/attest-build-provenance` — GitHub's own identity via Sigstore —
and creates the Release as a **draft** carrying it. A red gate creates no
draft at all.

| Evidence | Where it comes from |
|---|---|
| PHP tests on MySQL 8, with coverage | PHPUnit `--log-junit`, `--coverage-php` of the four parts, merged into one JUnit log and one Clover report (`Checks / test report`) |
| PHP tests on MariaDB 10.11 | PHPUnit `--log-junit` of the four parts, merged (`Checks / database-mariadb report (ubuntu-24.04)`, `Checks / database-mariadb report (ubuntu-26.04)`) |
| PHP static analysis | PHPStan's verdict, its version, level, paths, baseline size, **and the list of every file it analysed** (from `--debug`; the JSON report lists only files with errors, so on a clean run it is empty) |
| JavaScript static analysis | `tsc`'s verdict through `npm run typecheck`, its version, baseline size, and the files it checked |
| JavaScript tests, with coverage | Vitest `--reporter=junit`, plus the lcov |
| End-to-end | Playwright's own HTML report, full tier, one screenshot per test, plus the browser-side Clover |
| Authorization matrix | `authz-matrix.json`, every (route, role) pair and its verdict |
| Dynamic scan | ZAP's full HTML report and SARIF, plus counts per level — published deliberately, see below |
| Dependency audit | `composer audit`'s output |
| GitHub security alerts | open CodeQL and Dependabot alerts, and the commit's `Analyze (…)` check runs |
| SonarCloud | quality gate, every measure, the same per file, every open issue sorted by the release rule, every hotspot, and a French front page |
| Provenance | `manifest.json`, `SHA256SUMS`, and the Sigstore attestation |

**How an auditor checks it.** The reports are produced by the same
pipeline they attest to, and anybody who can change that pipeline can
change what it emits — so the pack is built to be cross-checked rather
than trusted. `manifest.json` names the run; that run's log is
timestamped, retained by GitHub and editable by nobody with write access
here. `SHA256SUMS` detects a pack edited after the fact. And the
signature is the part nobody in this repository can forge:

```
gh attestation verify evidence-vX.Y.Z.tar.gz --repo xdubois-57/scoutmagic
```

fails if the archive was altered by a byte, or built anywhere other than
this workflow in this repository.

**The full DAST report is in the pack, on purpose.** This repository is
public, so Release assets are public — and so are the workflow artifacts
`Checks / Dynamic scan (passive)` already uploads on every run. The scan
describes a throwaway instance on `127.0.0.1` running code anybody can
read; what survives that is that a header or cookie finding on it is a
finding about the shipped configuration, so publishing one publishes a
to-do list before it is done. The trade is a pack anybody can audit
without a GitHub account, at the cost of saying out loud what the scan
reports — worth making only while the report stays clean, which the gate
(red at Medium and above, before any pack is built) is what ensures. One
`if:` in `checks.yml` reverses it.

**The evidence pack must never be a `.zip`.** Every installed site takes
the first Release asset whose name ends in `.zip` as the application
(`Core\Maintenance\GitHubReleaseClient::selectZipAssetUrl()`, and
`bootstrap.php`), GitHub sorts assets alphabetically, and those sites run
the code they already have — so `evidence-v1.0.42.zip` would be installed
as ScoutMagic on every site that updates, and no fix here would reach
them first. `tests/Architecture/ReleasePipelineIsWiredTest` pins the
extension, and `release.sh` counts the zips before publishing.

### Finishing the draft

The published archive carries `core/files.manifest` (issue #1938): the sha256 of every code file it ships, written by `scripts/build-file-manifest.php` from `scripts/build-artifact.sh` — the one build behind the release and the development channel — and required by that script and by `Tests\Architecture\ReleasePipelineIsWiredTest`. The updater verifies the archive against it and deletes what the new version no longer ships. The first update from a version without one deletes nothing, and the release notes of the first version that ships it say so.

`release.sh` does not create a Release of its own — two would target the
same tag, the workflow lands last, and it would quietly turn a published
Release back into a draft. While the runners work it builds the
installable artifact through `scripts/build-artifact.sh`; then it waits
for the run — reading its verdict again (for up to thirty minutes) until GitHub
answers, because an empty answer (an HTTP 504) is not a verdict and once stopped
a green run (v1.2.2) — **refuses on anything but `success`**. Two refusals, with
opposite remedies. A run that **concluded red** leaves a tag that points at
nothing: fix the cause on `main`, delete the tag — by hand, or with
`release-cut.yml`'s `discard_tag` — and re-run; the script recomputes the same
version and leaves an already-bumped `VERSION` alone. A verdict that stays
**unreadable** after the budget says so and tells the operator **not** to delete
the tag yet: the run may have gone green and created its draft, which
`discard_tag` refuses to leave orphaned — read the run and look for a draft
Release first. On success the script attaches `release-vX.Y.Z.zip` and `bootstrap/bootstrap.php`
to the draft, checks that exactly one `.zip` and the evidence pack are on
it, writes the notes, and publishes with `--latest`. A release is one
command, and it takes about an hour: the local gates, then the runner's.

**What the deployable archive carries, and what it does not.** Only the
evidence pack is attested: `release-vX.Y.Z.zip` and `bootstrap.php` are
built on the maintainer's machine and uploaded as they are, so no build
identity vouches for them. What a site checks before installing one is
the SHA-256 GitHub computes when the file is uploaded and publishes as the
asset's `digest` in its REST API (issue #2044, `SECURITY.md` § 20): the
updater and `bootstrap.php` read it from the API and refuse an archive
that does not match, or that has none. The development channel's
`scoutmagic-dev-{sha}.zip`, uploaded by `dev-build.yml`, is checked the
same way. That digest proves the file is the one GitHub stores, not who
put it there: an account able to upload the asset publishes its digest too.

The notes are four parts, and only the first is written by a person: the
note (or GitHub's generated commit list), the **Vérifications effectuées**
block (one line per local gate, as it ran or was bypassed), the
workflow's own description of the pack and how to verify it, and the
**dependency inventory** — `scripts/dependency-inventory.php`, every PHP
and JavaScript package at the version the lock files record, every
vendored front-end library at the version its banner declares, each with
its licence and the date of its last publication (with, for one silent
over a year, a sentence on whether that matters — the dependency age gate
renders it, this file supplies the sentences), and a table saying licence
by licence why it may be combined with this project's AGPL-3.0. A licence that table has never
seen is printed as *à examiner* rather than reassured about, and
`tests/Core/System/DependencyInventoryTest` fails the build the day one
appears without a written verdict. Nobody writes that list by hand.

**Release notes are mandatory when releasing from Claude**: write a French
Markdown file and pass `--notes-file` (through `release-cut.yml`, its `notes`
input). The auto-generated commit list is for manual releases only.

### Cutting a release on a runner: `release-cut.yml`

`.github/workflows/release-cut.yml` ("Cut release", `workflow_dispatch`
only) runs `scripts/release.sh --on-runner` on a GitHub runner, so that a
release can be started from anything that can dispatch a workflow and read
its log — a Claude Code cloud session, the Actions tab, a phone — with all
eight gates and no degraded mode. It exists because a cloud session cannot
run the script properly itself: its GitHub access is scoped to this one
repository (the dependency freshness gate's reads of `twbs/bootstrap` and
the other upstreams are refused, and the dependency age gate leaves the five
vendored libraries « non datée »), the CodeQL and Dependabot alert endpoints
answer `403 Resource not accessible by integration` (the Security gate's
warning path), and it may push to its own `claude/…` branch only — no tag,
no publication. On the runner none of that applies: the job holds
`security-events: read` and `vulnerability-alerts: read`, and `SONAR_TOKEN`
comes from the repository secret.

The workflow token has two limitations of its own, and `--on-runner`
answers each:

| Limitation | Answer |
|---|---|
| It cannot push to `main` — the ruleset requires a pull request | `VERSION` must already read the version being released, merged through a pull request; the script checks it **before the first gate** and refuses otherwise, rather than an hour later at the push. Releases v1.0.42, v1.1.0 and v1.2.0 were cut that way already (#192, #697, #1073) |
| A tag it pushes raises no `push` event, so `release.yml` would never start | the script dispatches `release.yml` on the tag (`gh workflow run release.yml --ref vX.Y.Z`), which § The Release workflow and the evidence pack describes as equivalent to a tag push |

Its inputs: `bump` (`patch`, `minor`, `major`), `notes` (the French notes;
empty means the generated commit list), `gates_only`, `discard_tag`, and
one boolean per bypass flag (`skip_ci_gate` passes `--skip-ci-gate`, and so
on). It refuses to run on any ref but `main`. **`gates_only`** passes
`--gates-only`: the eight gates, the « Vérifications effectuées » block they
would write, and a stop before any commit, tag, artifact or publication.
A rehearsal runs all eight gates and names every refusal at the end; a real
release still stops at the first one (issue #1768). AGENTS.md § Preparing and
cutting a release has the rule.
**`discard_tag`** is the recovery from a Release workflow that went red
after the tag: in a job of its own it deletes that `vX.Y.Z` tag and does
nothing else, and refuses a name that is not a release tag or a tag that has
any Release, draft included. Permissions: read-only by default; the release
job holds `contents: write`, `actions: write` (dispatching and watching
`release.yml`), `checks: read` (the CI gate) and the two alert scopes, the
tag job `contents: write` only. Runs are serialised and never cancelled
halfway.

What it is blind to is what the script is blind to: it is the same script,
not a new judge, and its header forbids it ever growing a check of its own.
What it cannot have is a rehearsal on a pull request — `workflow_dispatch`
only exists for a file already on `main`, so a change to it is first
exercised after merging. A `gates_only` run is that rehearsal, and should be
the first run of the workflow and of every change to it. `AGENTS.md`
§ Releases has the procedure a session follows.

## The GitHub configuration this all depends on

Two kinds of thing sit here, and the difference matters. **`.github/CODEOWNERS`
and the workflows are in the repository** — a pull request touching them is
reviewed like any other change. **The rest is not**: secrets, installed Apps,
the branch ruleset, the labels, the required-check list and CodeQL's default
setup live only in the repository's settings, where no diff shows them and no
check reports them.

What both kinds share is the failure mode: **nothing warns you when one is
missing or wrong.** A CODEOWNERS entry naming a non-collaborator sits in the
repository, reviewed and merged, and still matches nothing. Verify after any
change to either.

### Repository secrets

*Settings → Secrets and variables → Actions*

| Secret | Used by | Without it |
|---|---|---|
| `SONAR_TOKEN` | the `sonarqube` job in `checks.yml` (the scan, then `check-sonar-release.sh` in pull request mode), `check-sonar-release.sh` (locally, and through `release-cut.yml`, which passes it in the environment), `release.yml`'s SonarCloud evidence job | no Quality Gate on pull requests; the release gate fails closed, on a runner as on a laptop; a tag's Release workflow refuses for want of the analysis |
| `CLAUDE_CODE_OAUTH_TOKEN` | `claude-review.yml`, `issue-triage.yml`, `issue-backlog-scan.yml`, `external-sources-check.yml` | the review job fails at authentication, and no issue is ever triaged — neither on arrival nor overnight; a divergent external source still gets its issue, with the script's report and no analysis |
| `SUPPORT_TRIAGE_TOKEN` | the `extract` step of `issue-triage.yml` and `issue-backlog-scan.yml` | no support ticket extract is ever fetched: a cited reference is reported in the step's log and the triage runs on the issue alone, green |
| `PROJECTS_TOKEN` | one step each of `issue-triage.yml`, `issue-backlog-scan.yml`, `project-canceled-sync.yml`, `backlog-project.yml` and `project-backfill.yml` — the only places `ProjectWorkflowsTest` lets name it | `Effort` is never filled (the step goes red **after** the verdict is posted, which stays intact); Canceled issues are not closed (the hourly run goes red); `backlog-project.yml` fails, so a session without `gh` cannot read the queue or record a claim. Nothing is silent |

`CLAUDE_CODE_OAUTH_TOKEN` is generated with `claude setup-token` and spends
a Claude subscription rather than a metered API key. It is tied to the
person who generated it.

`SUPPORT_TRIAGE_TOKEN` is generated on the support site — Supervision ›
Tickets › « Générer un nouveau jeton » — shown once, and pasted here; the
site keeps only its hash (ARCHITECTURE.md §8.49sexies). Generating a new
one there invalidates this one at once, so the two are rotated together.

`PROJECTS_TOKEN` is a **classic personal access token with the `project`
scope**, owned by an account that may edit Project #1: `github.token` has no
permission on a user-owned Project, so there is no narrower credential. It is
the most powerful secret here that is not a model credential, which is why
`Tests\Security\ProjectWorkflowsTest` keeps the list of workflows allowed to
name it closed, each in exactly one step that starts no model and
interpolates no input into a shell, and why it is never given to an agent
(sessions without `gh` dispatch `backlog-project.yml` instead). It cannot write
an issue, so every issue write uses `github.token` in a step of its own.
It is tied to the person who created it; rotate it with the account.

One thing about `CLAUDE_CODE_OAUTH_TOKEN` that the extract makes worth
writing down: the extract is anonymised before it leaves the support site
(SECURITY.md §18ter), so what the triage agent reads is not personal data
— but which of the provider's terms govern what it reads depends on the
kind of token that authenticates the run (a subscription token and a
metered API key are not under the same terms), and that is the
maintainer's to check against the provider's current terms, not something
this repository can assert. Until it is checked, the anonymisation is the
guarantee, and it is the one the tests hold.

### Repository variables

*Settings → Secrets and variables → Actions → Variables*

| Variable | Used by | Without it |
|---|---|---|
| `SUPPORT_SITE_URL` | the `extract` step of both issue workflows | same as a missing token: no extract is fetched, and the step says so |

The support site's address, `https://…` with no trailing slash. A variable
rather than a literal in the workflow so that the file names no host, and
rather than a secret because it is not one.

### GitHub Project #1

*github.com/users/xdubois-57/projects/1* — outside the repository, so nothing
reports a mistake in it until a script fails on it.

| Field | Type | Exact contents | Read / written by |
|---|---|---|---|
| `Status` | single select | `Todo`, `Ready`, `In Progress`, `Done`, `Canceled` | queue, `project-agent.sh`, `project-canceled-sync.sh` |
| `Priority` | single select | `P0`…`P3` (anything starting `P0`…`P3` is ranked) | **read** by the queue; written by the maintainer only |
| `Effort` | single select | `S`, `M`, `L` | `project-effort.sh`, only when empty |
| `Agent` | **text** | free label of a session, e.g. `Claude A1` | `project-agent.sh` |

A renamed option or field is not a silent failure: the scripts look fields and
options up by name and stop with `Status option missing` / `Agent field
missing` / `Effort option missing`. The failure that **is** silent is the
other direction — an issue never added to the Project is not in the queue
(`project-effort.sh` adds the ones it estimates and nothing else does; enable
the Project's own *Auto-add to project* workflow if every new issue should
appear). `Ready` replaced the `status:accepted` label as the
authorisation to develop; `Canceled` closes the issue as `not_planned`
within the hour (`project-canceled-sync.yml`, a schedule because GitHub sends
no event for a user-owned Project).

### GitHub Apps

- **CodeRabbit** — installed on this repository, which is what makes the
  free open-source plan apply. `.coderabbit.yaml` configures it; the app
  installation is what runs it.
- **Claude** — installed for `claude-code-action`'s default authentication.

Nothing in the repository installs either. A missing app means silence, not
an error.

### Branch ruleset on `main`

*Settings → Rules → Rulesets*

- **Require a pull request before merging** — with no bypass, for the
  workflow token included. That is why `release-cut.yml` cannot commit the
  `VERSION` bump and a pull request carries it instead (§ Cutting a release
  on a runner).
- **Require conversation resolution before merging.** Every review thread —
  including a bot's — must be resolved before the merge button unlocks.
  This is what makes an AI reviewer's finding a hard blocker rather than a
  suggestion, and it is why an agent resolving a thread silently is handing
  itself a merge.
- **Require status checks to pass.** A check only appears in GitHub's list
  after it has run at least once, so add each one after its first run, not
  before. Two contexts are required **as of 2026-09-06**, confirmed
  against `GET /repos/xdubois-57/scoutmagic/rules/branches/main`:
  `Claude review`, and `All checks` (§ Continuous integration) — one name
  standing for every `Checks / …` job, stable across renames, red whenever
  any gate is red or was cancelled. The second is what closed issue #170
  at the source: a red `database-mariadb`, `Authorization matrix` or
  `Dynamic scan (passive)` now blocks the merge and holds an armed
  auto-merge, where until that day the three gated nothing at all. Do not
  add the individual `Checks / …` names as well: that is the fragile form
  — each name is a merge that stalls forever the day that job is renamed
  — and `All checks` already waits for all of them.
  **`Claude review status` is deliberately not on the list**, though since
  2026-09-07 it can go red (§ Code review). It warns rather than blocks
  while its signals — review agents launched, review agents finished, tool
  calls refused —
  build a run history: a check that has never been wrong on this repository
  is not yet a check worth deadlocking every merge on. Promoting it is a
  one-line change here and in the ruleset, and it is the maintainer's call.
- **Require branches to be up to date before merging** — *deliberately off.*
  It is the sub-option of the rule above, and turning it on again brings back
  the failure it was turned off for: with it on, a pull request must be even
  with `main` at the moment of merging, so every push to `main` invalidates
  every open pull request and each one has to re-run a fifteen-minute CI
  before it can land. A single agent never notices; a burst does. On
  2026-09-05 five pull requests landed on `main` within the hour, and #152
  lost four consecutive CI cycles to it — each time green, each time stale
  again before the merge call, and each recovery needed a human to be told.
  GitHub reports that state as `Required status check "Claude review" is
  expected`, which reads like a check that never ran rather than a branch
  that fell behind.
  What it protected against is real and is now caught one step later:
  two pull requests, each green alone, whose combination is not. CI runs on
  every push to `main` (`ci.yml`), so that combination is tested — after it
  lands rather than before, which means somebody has to answer for the
  window in between. **The maintainer does**, on the failure notification
  GitHub sends for a red run on `main`, and the answer is forward: the
  second pull request's author fixes it in a new pull request, the way any
  other red `main` is handled here. Not a revert by default — the two
  changes are both wanted, and reverting the one that merged second
  punishes an ordering nobody chose. Revert only when the fix is not
  quick and `main` has to be green for a release. The window is small by
  construction: it opens only when two pull requests are in flight at once,
  which on a repository with one maintainer means a burst, and it closes at
  the next push.
  The alternative that keeps the guarantee without the stall is a merge
  queue, and it is not free here: it needs every
  gating check to report on `merge_group`, and `Claude review` is bound to a
  pull request (its prompt names `github.event.pull_request.number`) while
  CodeQL runs as GitHub-managed default setup that this repository cannot
  give a trigger to. Revisit it if the combination failure ever actually
  bites.
- **Require review from Code Owners** — *not enabled, and not currently
  enableable.* See below.

### Auto-merge

*Settings → General → Pull Requests*

**Allow auto-merge — enabled.** It is what lets an agent carry out
"merge this" without sitting on the pull request: GitHub merges the moment
the ruleset above is satisfied, and nothing has to be watched or asked
again. It grants nothing — a pull request with auto-merge armed still
merges only when every rule passes — so the checklist in AGENTS.md
§ Merging a pull request is about *when an agent may arm it*, never about
what it lets through.

Note what turns it off again: **a push by someone without write access, or
a change of base branch, disarms auto-merge silently.** Nothing announces
it. A pull request that was going to land and then simply did not is the
first thing to check.

And note what it now waits for, and what it still does not. The
required-check list is two contexts, `Claude review` and `All checks`, and
the `code_scanning` rule above waits on CodeQL and SonarCloud — so an armed
pull request whose `database-mariadb`, `Authorization matrix` or `Dynamic
scan (passive)` is red no longer merges: `All checks` is red with it. Until
2026-09-06 those three gated nothing at all and an armed pull request
merged over them, which is what issue #170 was about.

What no ruleset can tell you is that a pipeline has *finished* — and an
armed pull request does not need to be told: it waits for `All checks` to
report, and for every review thread to be resolved. That is why, since
2026-10-18, AGENTS.md § Merging a pull request has an agent arm auto-merge
**as soon as the pull request is open**, rather than once every check is
green on the current head: the MCP tool refuses to arm a pull request that
is already mergeable, so waiting for green sent the last click back to the
maintainer. What the ruleset cannot hold — the PR checklist being true — is
settled before the pull request is opened, and an agent that learns a pull
request must not land disarms it first.

### Actions and the workflow token

*Settings → Actions → General*

`release-cut.yml` is the one workflow here whose token must do more than
read and comment: tag, publish, delete a tag, and dispatch another
workflow. Its jobs declare exactly what they need (§ Cutting a release on a
runner), and that only works while Actions may run here and the token may
be granted those permissions. A setting that restricts either makes the
run fail where the token is first refused — the tag push, the dispatch of
`release.yml`, or an alert query — and nothing in the repository warns of
it beforehand. A `gates_only` run exercises the reads, not the writes.

### The `release` environment

*Settings → Environments → release*

Who may start a release. Both jobs of `release-cut.yml` that change
anything — the one that cuts a release and the one that deletes an
unpublished tag — run in the `release` environment, and what that means is
entirely decided here:

- **Required reviewers: the maintainer.** With it, a dispatched run stops
  before its first step and waits for an approval, from the Actions tab or
  the mobile app, whoever dispatched it — a cloud session included. That is
  the point: any account or agent with write access can dispatch a
  workflow, and AGENTS.md's « only when the maintainer asks » is a rule, not
  a lock. *Prevent self-review* must stay **off** while the repository has
  one collaborator, or the maintainer could never approve a run they
  dispatched themselves.
- **Deployment branches: `main` only.** The workflow already refuses any
  other ref in its first step; this refuses it before the job starts.

**GitHub creates a missing environment on first use, with no rule at
all.** Until the reviewers are configured the `environment:` line protects
nothing, and the run looks exactly the same — the failure mode this
section opens with. Verify after creating it: dispatch with a
`discard_tag` that does not exist and check that the run waits.

A `gates_only` rehearsal is deliberately outside the environment: it
releases nothing, and an agent leaving the gates green (AGENTS.md § Leaving
the release gates green) must not need an approval for it.

What this does not stop: somebody with write access pushing a `v*` tag by
hand, which starts `release.yml` and its draft directly. A draft is
published by nobody but the script, and write access is the maintainer's
alone today; the day it is not, a tag ruleset is the missing half.

### Private vulnerability reporting

*Settings → Code security → Private vulnerability reporting*

**Enabled** — confirmed against
`GET /repos/xdubois-57/scoutmagic/private-vulnerability-reporting`, which
answers `{"enabled": true}` and is readable without a token on a public
repository. That is the cheapest way to check it, and worth doing rather
than assuming, because the failure is silent in both directions.

`SECURITY.md` and `.github/ISSUE_TEMPLATE/config.yml` both send a reporter to
the *Report a vulnerability* button on the Security tab. That button exists
only while this setting is on, and when it is off there is no error and no
check — the reporter simply does not find it, and the alternative on offer
is "contact the maintainer directly" with no address. Blank issues are
disabled, so the path that a stuck reporter would otherwise fall back on
(open a public issue about a vulnerability) is the one thing that must not
happen.

### Labels

`claude-review` — adding it to a pull request asks `claude-review.yml` for a
fresh pass without pushing a commit. The workflow's job guard matches this
name exactly.

`.github/workflows/issue-triage.yml` **writes** part of the taxonomy below:
it applies `triage:done` plus exactly one `bug:*` verdict and removes
`triage:pending`. It never applies or removes `status:accepted`, a legacy
label that no workflow or agent reads any more: Status = Ready on Project #1
is what authorises development (`docs/backlog-automation.md`).
`issue-backlog-scan.yml` writes exactly the same labels through exactly the
same skill file — there is one taxonomy and one method, not two.

The labels are also what the nightly scan **reads** to decide what is left
to do: an issue carrying `triage:done` is never picked up by *the scan*
again, and one carrying neither `triage:pending` nor `triage:done` is
treated as never triaged. The one thing that puts a `triage:done` issue
back in the queue is the reporter answering a `bug:needs-info` question,
which `issue-triage.yml` handles by resetting the labels itself (above);
that exception exists because the scan's rule made the question
unanswerable. That makes an unlabelled issue self-healing — but it also means a
label removed by hand puts an issue back in the queue, and it will be
answered a second time.

Which is why **a verdict comment is not a triage and the labels are.** An
issue can carry a careful, correct, published answer and still be
invisible to every other part of this pipeline, because nothing else reads
the comment: the maintainer's filters, the nightly scan and the per-issue
job's own verification all read the labels. That is the state issue #172
was left in, and it is what `issue-triage.yml` now checks for before
calling a run successful.

**No verdict closes an issue.** `bug:not-a-bug` used to, with reason
`not planned`; it was the one thing in this pipeline that ended a
conversation with somebody who had taken the trouble to write, decided by
a reader of the code who never ran the site, on a report the maintainer
had not seen. It is now an answer: the comment is posted, the label is
applied, the issue stays open, and the maintainer closes it when they have
read it. A label is cheap to disagree with; a closure is not — and the
recourse against a wrong reading is now a reply on a live thread rather
than a reopening.

The skill still makes that verdict expensive on purpose: it may only be
reached when the workaround can be written for the reporter without
jargon, and when it cannot, the interface misled a competent user and the
verdict becomes `bug:confirmed` about the interface instead. What changed
is the cost of being wrong, not the standard for being right.

**The one thing that does close an issue automatically is a merged fix**,
and on a body written to the convention below — `Corrige #158` — it is
`issue-fixed-comment.yml` that closes it, not GitHub. On every merge the
workflow reads the pull request body for the issues it names, posts one
comment per issue saying the fix is on `main` and in which pull request and
commit, and closes each as `completed` afterwards. An issue it could not
comment on is deliberately left open, and every failure but one turns the
run red (which one, and why, is two paragraphs down): an open issue is five
minutes of somebody's time, a silent closure is the thing the file exists
to prevent. A body that uses one of GitHub's own closing keywords instead
is the exception, and it is the old behaviour: GitHub closes that issue at
the merge and the workflow's comment lands beside the closure rather than
before it.

That order is the reason a pull request body here says `Corrige #158`
rather than `Closes #158`. GitHub's own closing keywords close the issue
server-side at the instant of the merge, seconds before any workflow can
run, so the earlier version of this file commented *beside* a closure that
had already happened — the reporter's first notification was still a
strikethrough. `Corrige` is not a keyword GitHub acts on, so nothing closes
the issue but the workflow, after it has spoken. What that costs is the
issue's *Development* sidebar link, which only a closing keyword creates;
what stands in its place is the timeline cross-reference `Corrige #158`
still produces and a comment that names the pull request and the commit
outright. English keywords are still read, so a body written the old way
gets its comment too — GitHub will have closed that one first, and the
workflow finds it already closed. The convention is asserted in
`tests/Security/IssueTriageWorkflowPermissionsTest.php`, because AGENTS.md
drifting back to `Closes` would be a green pull request that silently
restores the old ordering.

That guarantee is only as good as the run's exit code, and at first it was
not: every call in that job ended `|| echo "::warning …"`, so a run in
which nobody was told anything finished **green**, with two annotations on
a merge everybody had moved on from — the shape this document's last
section is entirely about. Now exactly one failure is tolerated, and it is
the one the code was describing: a **404**, meaning the number is not an
issue of this repository (deleted, mistyped, pointing elsewhere), which
warns and skips. Everything else fails the run, told apart by reading
`gh`'s own message the way `scripts/sync-issue-labels.sh` does. Two
consequences worth knowing: **the closing waits for the telling** — an
issue whose comment could not be posted is left exactly as it is, since
closing it anyway is the silent closure this job exists to prevent — and a
merged pull request **from a fork** now goes red instead of quiet, because
`pull_request` hands such a run a read-only token whatever the job's
permissions say, and no permission here can change that (the alternative,
`pull_request_target`, is forbidden for this file and asserted to be).

It also says it **once**: the comment carries an invisible marker naming
the pull request, and an issue already carrying it is skipped whole — no
second notice on a re-run, and no re-closing of an issue a human has since
reopened. And it reads the closing **reason**, not just the state, so a
report closed as `not planned` before its fix landed (GitHub's keyword
does not reopen a closed issue) stops being filed under "dropped" on a
thread that now says it is corrected.

One gap, recorded rather than papered over: **a feature request has no
verdict.** `feature.yml` opens issues with `triage:pending` like `bug.yml`,
but the three verdicts are all about defects, and `bug:not-a-bug` means
*we looked, and there is nothing to fix here* — the wrong thing to attach
to a request the maintainer may well want to build. Such an issue therefore gets
`triage:done` and no `bug:*` label at all. Closing that gap means a new
label, which means a decision about what it would be for; inventing one at
runtime is exactly what the script below exists to prevent.

The issue triage taxonomy — `triage:*`, `bug:*`, `status:accepted`,
`status:in-progress` — is the
one part of this section that *is* reproducible from the repository:
`scripts/sync-issue-labels.sh` is its single source, and running it creates
what is missing and repairs what somebody edited in the UI. It never
deletes, so `claude-review` and the older `bug` label survive it. Run it
after any change to that table, and read the summary — a run that reports
nothing to do is the normal one.

`.github/ISSUE_TEMPLATE/` holds the two issue forms (`bug.yml`,
`feature.yml`, both French) and `config.yml`, which turns blank issues off.
A form's `labels:` is what gives a new issue its starting state, and it
depends on the label existing — see the last section of this document for
what happens when it does not.

### The required checks are defined by the pull request itself

`Claude review` and `All checks` are job names in `claude-review.yml` and
`ci.yml`, both triggered by `pull_request`: the pull request's own copy of
those files defines them. One that rewrites them can show both green with no
review and no test.

**Accepted risk, decided by the maintainer on 20 December 2026 (issue
#1922): documented, not changed.**

- Running the checks from `main`'s copy would stop a workflow fix being
  tested in its own pull request, and would block every merge the day
  `main`'s copy is broken (this repository lived it with #262, merged past
  its required check).
- Requiring the maintainer's approval on `.github/` is impossible today:
  agents open their pull requests under the maintainer's account, and GitHub
  does not let an author approve their own.

The reach is narrow: merging needs write access, so a stranger cannot. The
case left is an agent, misled or mistaken, weakening a workflow in its own
pull request. The checks guard against error, not against an author who
already has write access. Giving agents their own GitHub identity would make
the approval enforceable (CODEOWNERS is read on the base branch).

### CODEOWNERS

`.github/CODEOWNERS` must name an account that actually has write access.
**GitHub ignores an entry naming anyone else, in silence** — no error, no
warning on a pull request, no failing check. This file named a
non-collaborator for its entire existence, so every rule in it matched
nothing.

`Require review from Code Owners` cannot be enabled while this repository
has a single collaborator: GitHub forbids approving your own pull request,
so the sole code owner who is also the sole author could never satisfy it,
and every pull request would be permanently unmergeable. Adding that account
to the ruleset's bypass list would restore merging and protect against
nobody. **Enable it the day a second person gets write access** — the same
day the protections it provides start having something to protect against.

### CodeQL

GitHub-managed default setup (*Settings → Code security*), not a workflow in
this repository. It produces the `Analyze (…)` checks. Its findings live in
the Security tab, and a green check means the scan **ran**, not that it
found nothing — `AGENTS.md` § CodeQL covers how to read them and what to do
after a push touching `public/assets/js/`.

### What forks cannot have

GitHub withholds secrets from workflow runs triggered by a pull request from
a fork. On such a pull request:

- **SonarQube Cloud is skipped** — the job's `if:` condition says so
  explicitly.
- **Claude review cannot run** — no `CLAUDE_CODE_OAUTH_TOKEN`.
- **CodeRabbit is unaffected by the secret rule**, being a GitHub App rather
  than a workflow — whether it reviews a given fork pull request is its own
  setting, not something this repository controls.

`Claude review` **is** a required status check on `main`, so a pull request
from a fork that leaves the workflows alone is permanently unmergeable here:
the check it needs can never report. That is live, not hypothetical, and it is a
governance decision about accepting outside contributions rather than a
configuration detail. Reopening the repository to outside contributions
means revisiting it; `.github/workflows/claude-review.yml` carries the same
note next to the token it depends on.

## The failure mode this repository keeps meeting

Red is not the danger. Every layer above is loud when it fails. What has
actually gone wrong here, repeatedly, is **something green that proved
nothing**:

- **A guard over an empty extraction can pass without checking anything.**
  The roster-snapshot data test now requires its DDL extraction to match each table
  and verifies an expected column before checking exclusions. A pattern requiring
  `IF NOT EXISTS` previously read no Core table and passed every exclusion against
  an empty string. `ModuleManifestTest` covers both declaration forms; its
  counterproofs inject forbidden columns only into fixtures, never shipped schemas.

- Database-backed tests **skip** rather than fail without a server, so
  `phpunit` is green having tested none of them.
- `Claude review` and `All checks` are defined by the pull request's own
  copy of the workflows, so one that rewrites them can show both green with
  no review and no test — see § The required checks are defined by the pull
  request itself.
- `Claude review` exits **success** when it refuses to run over a
  workflow-file mismatch, so the check is green having reviewed nothing —
  and that happens precisely on a pull request editing the reviewer. This
  is the one on the list with a reader attached: the `Claude review status`
  comment names which of the two a green check was.
  **The reader itself has now been the next instance of this failure mode
  twice.** It first judged on the run's duration, on the premise that a
  real review takes minutes. A review that finds nothing takes about as
  long as a refusal, so the verdict was near random on exactly the pull
  requests it was meant to reassure — green checks reported as unread, and
  no way to tell a true report from a false one (issue #159). It then
  judged on the action's own `conclusion` output, which is deterministic
  and answers a different question: *did the action start Claude*, not
  *did anybody review the diff*. An agent that starts, is refused a tool
  and ends its turn normally sets it, which is what every run sampled on
  2026-09-07 was doing — see § Code review. A heuristic standing in for a fact,
  then a fact standing in for a different fact: the same defect one level
  up, twice. It now reads the run's own transcript — agents launched,
  agents finished, tool calls refused — and goes red when none of them can
  show a review happened.
- **A CodeRabbit review is green, and current-looking, over a diff it
  never read.** `auto_incremental_review: false` means it reads a pull
  request once; the comment carrying the walkthrough, the file list, the
  merge-risk line and the pre-merge checks is then **rewritten in place**
  on every push, so a verdict pinned to commit 1 wears a fresh timestamp
  ten commits later. This one is worse than a silent pass: it does not
  report nothing, it reports the pull request as wrong. On #320 its Title
  check called out rich-text changes « qui ne figurent pas dans les
  changements fournis » — they were in commits 2 to 10. What reads it back
  is the comment's own « Commits » block (`Reviewing files that changed …
  between <base> and <sha>`); `@coderabbitai review` re-reads the current
  head. See § Code review.
- **An agent's own report of success means only that its turn ended.** It
  is the same reading error as the bullet above and it deserves its own
  line, because it applies to every job in this repository that runs one.
  A reviewer refused a tool, a triage that read an issue and gave up, a
  scan that answered one candidate of four: all three end normally, and
  the pipeline sees `is_error: false`. What separates them from real work
  is never the exit status but what the run *did* — a comment posted, a
  label applied, an agent launched — read back from the transcript or from
  GitHub's own state. Anything a job asserts about its agent must be a
  count of one of those.
- **A test can report a defect on every run and never make the suite red.**
  PHPUnit's *risky* and *warning* verdicts are printed and then forgotten:
  the command exits 0 unless `failOnRisky` / `failOnWarning` say otherwise,
  and `phpunit.xml` declared neither. Fifteen tests in
  `Tests\Bootstrap\BootstrapRequestHandlersTest` reported « Test code or
  tested code closed output buffers other than its own » on every run since
  they were written — a real defect in `bootstrapSendJson()`, named in the
  output, under a green `test` job, for months. What made it invisible is
  not that nobody looked: it is that the only thing anyone reads about a
  suite is whether it passed, and this verdict does not change that answer.
  `failOnRisky` is on now (issue #426), and `failOnWarning` and
  `failOnPhpunitDeprecation` joined it once the suite had reached zero of
  each (seven warnings, all test doubles answering a shape the real method
  never returns, and nineteen `with()` without `expects()`). The order matters and is the general rule for this whole family: **bring
  the count to zero first, then close the door**, or the flag lands red on
  day one and is reverted before it has ever protected anything.
- A `CODEOWNERS` entry naming a non-collaborator is **ignored silently**, so
  a protection rule can be enabled, appear active, and match nothing.
- A local reproduction that runs on the wrong database engine, or without
  the flag CI sets, **cannot go red** for the failure it is meant to
  reproduce.
- The release **Security gate passes on a permission gap**: denied access to
  the CodeQL or Dependabot alert API **in `scripts/release.sh`** is a warning,
  not a refusal, so a release can be published with those two sources never
  consulted. In the Release workflow only the CodeQL source is still that
  lenient (Dependabot's `vulnerability-alerts: read` scope is requested and
  an unreadable Dependabot source fails the job, issue #831). The evidence
  pack records an unreadable CodeQL source with the same honesty — a file
  saying `UNAVAILABLE` and why, rather than no file — so read the pack's
  `codeql-open-alerts.json` before reading its absence as clean.
- **A draft Release is invisible and stays so.** `release.yml` creates the
  Release as a draft, and `release.sh` is what publishes it; a script that
  died between the two — a laptop asleep, a network gone — leaves a tag,
  a draft with the evidence pack and no zip, and no installed site any the
  wiser. Nothing reports it. `gh release list` shows drafts; finish one by
  hand with `gh release upload` and `gh release edit --draft=false --latest`.
- **A required status check that is *skipped* reads as "expected".** GitHub
  shows it exactly like a check that has not reported yet, and the ruleset
  waits rather than refuses. This is why `All checks` runs under
  `if: always()`: without it, a failed gate would leave the verdict job
  skipped, and the pull request would sit looking like one whose CI is
  still running rather than one whose CI failed.
- **Auto-merge is disarmed in silence** by a push from someone without write
  access or by a change of base branch. The pull request simply stops being
  on its way to `main`, looking exactly like one nobody has merged yet.
- **A feature switched off in the end-to-end fixture is a feature the
  browser suite stops proving anything about.** `scripts/e2e-support.php`
  sets `help_discovery_enabled` to 0 when it provisions the instance, and
  it had to: « Le saviez-vous ? » opens on every page load of a signed-in
  account until it is closed once, a modal's backdrop intercepts pointer
  events, and forty-four scenarios that have nothing to do with the help
  could no longer click anything. Nothing about that setting reports
  itself — the suite simply goes green over a dialog nobody exercised.
  What holds it is `specs/help-discovery.spec.js`, which turns the
  setting back on for itself and drives the whole chain; delete that spec
  and the fixture's switch silently becomes a hole. Any other fixture
  that turns a shipped behaviour off owes the same pairing.
- **An issue form's label is dropped in silence when the label does not
  exist.** GitHub creates the issue anyway — no error on it, nothing in any
  log — so a report arrives with no triage state and looks exactly like one
  nobody has got to yet. `scripts/sync-issue-labels.sh` refuses to run when
  a form under `.github/ISSUE_TEMPLATE/` names a label outside its own
  table, which is the only place that pairing is ever checked.
- **An agent can end its turn believing it will be resumed.** The single
  most expensive silent failure this repository has met, and the cause of
  every symptom above. A backlog scan with three issues waiting spawned
  three `Agent` subagents, one per issue, called `ScheduleWakeup`, and
  ended with *"No need to schedule a wakeup — I'll be notified
  automatically when each research agent completes."* There is no later:
  these are one-shot runs, the process exits with the turn, and everything
  the subagents found is discarded. Sixteen turns of a three-hundred-turn
  budget, `subtype: success`, zero permission denials, not one write call.
  Both workflows now deny `Agent`, `Task` and `ScheduleWakeup` and say so
  in the prompt. It stayed unexplainable for three rounds of fixes because
  no run kept its transcript.
- **`--allowedTools` is a permission allowlist, not the tool surface.**
  Naming only the GitHub MCP server does *not* take `Bash`, `Read`, `Glob`
  or `Grep` away — a transcript caught the agent running `date` and `ls`
  on the runner while both workflow files claimed it "holds no shell".
  Only `--disallowedTools` makes that claim true. An untrue security
  comment is worse than none: it is the one somebody relies on. And "there
  is no checkout, so there is nothing to read" is not a reason to leave the
  read tools out: an empty *repository* is not an empty *filesystem* —
  `/home/runner/.claude/`, the action's `_temp` directory and
  `/proc/self/environ` are all still there, the last being where these
  jobs' tokens live, and secret masking covers the log rather than an issue
  comment the agent writes. Since the support ticket extract, the read
  tools are allowed and those three paths are denied by name instead —
  which moves the silent failure one step over: a path rule with a typo
  denies nothing and says so nowhere, which is why the exact rules are
  asserted in the permissions test rather than read by a reviewer.
- **A missing repository variable or secret is the empty string, not an
  error, and the extract step is green without it.** `SUPPORT_SITE_URL`
  unset, `SUPPORT_TRIAGE_TOKEN` unset, a token revoked on the support
  site: each means the triage runs on the issue alone, which is also
  what it does when no reference was cited — so a misconfiguration looks
  exactly like the ordinary case. The step prints one line naming which
  it was; nothing else does. If reporters who cite references keep being
  asked for the archive's contents, read that step's log first.
- **`claude-code-action` exits 0 on an agent that did nothing.** The step
  reports success whenever the agent's turn ends normally, and an agent
  that read the issue, gave up and said so ended normally. No timeout, no
  `error_max_turns`, no permission denial, no annotation — a green tick on
  an issue nobody answered. It applies just as much to an agent that did
  *part* of the job: the backlog scan's first run triaged one candidate of
  four and reported success. Worse, the transcript that would say why is
  discarded unless `show_full_output` is on. This is why both issue
  workflows read GitHub's own state back instead of trusting their own
  step, and why both retries print in full.
- **A missing step output is the empty string, not an error.** Delete the
  step that publishes `steps.before.outputs.expected` and every expression
  reading it silently becomes `''` — comparisons still evaluate, shell
  arithmetic still runs, and the job decides its verdict against nothing.
  Nothing in GitHub Actions warns about a reference to an output no step
  produces.
- A **scheduled job is deferred or dropped under load**, most of all at
  the top of the hour where every `0 *` cron fires at once. Nothing
  reports the drop; the run simply never happens. This is why
  `issue-backlog-scan.yml` asks for minute 17.
- **A context used where it is not available makes the file invalid, and
  GitHub reports that as a failed run on `push`.** Not as a syntax error,
  not on the trigger the workflow declares: a zero-job run with no log,
  attributed to a `push` event the file never asked for, and named by its
  file path instead of by its `name:`. Meanwhile the workflow does not run
  for its own triggers either — silently. `issue-backlog-scan.yml` put
  `${{ steps.… }}` in a job-level `env:` and spent two days producing red
  runs nobody had asked for and no nightly triage at all (issue #256). The
  path-instead-of-name in the Actions list is the tell, and
  `tests/Architecture/WorkflowContextsAreAvailableWhereTheyAreUsedTest`
  is the check.
- A **`schedule:` trigger only ever runs from the default branch**, so a
  change to `issue-backlog-scan.yml` on a pull request branch proves the
  YAML parses and nothing more. Its `workflow_dispatch:` is not a
  convenience — it is the only way to find out whether the workflow works.
- On a public repository, GitHub **silently disables a scheduled workflow
  after 60 days without commit activity**. No email, no failing run, no
  annotation: the nightly scan simply stops happening and the backlog
  quietly stops being triaged. A repository between releases reaches this
  easily. If issues stop getting verdicts, look at the Actions tab first.
- A scheduled run is **attributed to the last account that edited the cron
  line**, not to whoever merged it. The action refuses to act for an actor
  without write access, so a bot editing that one line would turn every
  subsequent nightly run into a successful no-op.
  `allowed_non_write_users: "*"` with an explicit `github_token` is what
  neutralises this — the same pair that lets members of the public have
  their issues triaged at all.

- **Two layers each documenting their own blind spot can leave a feature
  with none, and neither comment says so.** `public/sw.js` is never
  executed as a service worker anywhere in this pipeline.
  `tests/js/sw.test.js` exercises the real file — and says in its own
  header that there is « no real Service Worker runtime: fetch, Response
  and the Cache Storage API are all mocked below », which is the right
  call for jsdom. `tests/e2e/playwright.config.js` sets
  `serviceWorkers: 'block'` for the whole suite, and explains why:
  a worker caching in the background would make the request log
  non-deterministic, and « registering it is its own feature with its own
  future scenario ». Both statements are true and well reasoned; what
  neither can say is that the other exists. The logic inside `sw.js` is
  genuinely tested; its **lifecycle** — install, activate, a fetch served
  from a real Cache Storage, a navigation made offline, the installed
  app's wake — was tested by nothing, and no red anywhere would have
  announced it. The one browser scenario that touches the offline
  manifest, `pwa-prefetch-once.spec.js`, runs with the worker blocked like
  the rest.

  *Closed by issue #452.* `playwright.config.js` now declares a second
  project, `service-worker`, the only one with `serviceWorkers: 'allow'`,
  matching `specs/service-worker/**` — which the default project ignores,
  so the determinism every other spec depends on is untouched.
  `specs/service-worker/lifecycle.spec.js` runs the worker: install and
  activate both completed, the app shell read back out of a real Cache
  Storage, a navigation made with the network down answered by the
  application's own page rather than the browser's interstitial, and a
  precached stylesheet still served offline. Each of the three was shown
  failing under a mutation of `public/sw.js`. What the entry above says
  remains the lesson: the two layers were each right about themselves, and
  the gap lived in what neither could name.

  Since #883 the offline refresh itself runs in the worker, so the scenario
  that watched it, `pwa-prefetch-once.spec.js`, moved there too and became
  `specs/service-worker/offline-list.spec.js`: in a faked installed app, the
  pass downloads the list (an article and its image, the trombinoscope,
  Staffs, a help topic) without any of it being opened, a page off the list
  visited online is not kept, and with the network cut every request is
  also aborted at the context — offline emulation alone lets the worker's
  navigation preload through in Chromium, and a test that forgot it would
  read the network and call it the cache.

- **The deprecated browser API gate passes when it has not run, by
  design.** `scripts/check-deprecated-api.php` asks whether an engine has
  removed `document.execCommand`; an unreachable source or an upstream
  schema that moved makes it exit 0, so the release proceeds. That is the
  intended behaviour and it is argued in `AGENTS.md` § Deprecated browser
  API release gate — it warns about a removal that has happened nowhere
  yet, and a 502 is not a reason to refuse a release. It belongs on this
  list all the same, because the failure mode is the one this section is
  about: nothing distinguishes "no engine has removed it" from "nobody
  looked" except the report line, so **the report line is the mechanism**.
  It reads « non vérifié automatiquement (…) — à vérifier à la main sur
  caniuse.com » and lands in the release notes, where a reader sees it. A
  release whose notes say that has not had this check. What makes the
  arrangement safe is that the *blocking* half is somewhere else entirely:
  `rich-text-commands.spec.js` in the browser suite, which cannot be green
  without having run the twelve commands.

- **Scheduled workflows stop by themselves, and `Canceled` stops closing.**
  GitHub disables the `schedule:` trigger of a workflow in a repository with
  no activity for 60 days, with an e-mail to the last committer and no red
  run anywhere. `project-canceled-sync.yml` and `external-sources-check.yml`
  are such workflows: a quiet repository would leave a Canceled issue open
  and a moved federation page unreported, and every check would stay green
  because none would have run. The signal is the **Actions tab showing a
  scheduled run in the last hour (the sync) or week (the sources check)**;
  a repository that is being worked on keeps them alive, and *Run workflow*
  re-enables one that was switched off.
- **An issue that is not on the Project is not in the queue.** The queue is
  the Project's `Ready` items; an open issue never added to it is invisible
  to `fix the backlog`, and the queue is then correct, short and green.
  `project-effort.sh` adds the issues it estimates; nothing else does. If
  every new issue should appear, enable the Project's *Auto-add to project*
  workflow — which is Project configuration, not repository content.
- **A Routine that is paused or deleted looks exactly like an empty
  backlog.** The hourly watch (`docs/backlog-automation.md`) is configured in
  Claude Code, not in this repository, so nothing here reports that it is gone.
  Its run list is the only signal: a Routine with no run in the last hour is
  not watching.

The habit that catches these is cheap: ask what a green result would look
like if the thing had not run at all. When the answer is "the same", the
signal is not a signal. Where that distinction is known, it is written down
next to the thing it concerns — in the steward skill, in
`claude-review.yml`'s header, and here.


HTML portability (#1014) is checked by the MariaDB suite on Ubuntu 24.04
and 26.04. The other jobs use Ubuntu 26.04. PHP's bundled HTML5 parser
replaces the HTML parser tied to system libxml2; historical encoded tokens
remain supported. MariaDB artifacts carry the runner image's suffix so
the two results remain distinct.
