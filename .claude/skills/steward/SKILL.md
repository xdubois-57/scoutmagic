---
name: steward
description: How to handle a pull request event on this repository — a review comment (human or bot), a red CI job, a SonarCloud gate. Covers which local command reproduces which CI job, what to validate before pushing, and what to escalate to the author rather than fix. Read this before acting on any PR event; AGENTS.md and CONTRIBUTING.md remain the source of truth for the conventions themselves.
---

# Stewarding a pull request

`AGENTS.md` says what the code must look like. `CONTRIBUTING.md` says how to
submit it. This file says what to do when a PR **comes back at you** — a
review comment, a red check, a quality gate — and it assumes both of those
have been read.

## The rule that outranks everything here

`main` requires **conversation resolution before merging**. Every review
thread must be resolved before the merge button unlocks, so an unanswered
thread is not a loose end — it is a hard block. Resolving a thread is a
claim that it was addressed. Never resolve one to tidy the page.

Which means resolution is also how an agent hands itself a merge. So:

**Reply in the thread, then resolve it. Every time, including the trivial
ones.** The reply says what changed and where — "`mb_substr` in
`excerpt()`, plus an accented case in the test provider" — never a bare
"fixed" or "done", which tells the maintainer nothing the resolution
marker didn't. One factual line is the whole requirement; do not restate
the finding back, and do not thank the reviewer.

This is deliberate overhead, and here is what it buys: the only human on
this repository is its maintainer, and the reviewer on the other side is a
bot. Without that line, checking that a fix actually matches its finding
means reading the diff by hand, on every thread. The line also outlives
the code — it stays readable in the thread after the diff it describes has
been rewritten.

A thread you are **not** fixing gets the reply and stays **open**: say why
in a sentence, and let the maintainer decide. Never resolve a finding you
disagree with; disagreeing is not addressing.

## Review comments

**A bot finding is a bug report, not an opinion.** An AI reviewer runs on
every non-draft pull request here. *Which* one is a setting the maintainer can change
in an afternoon, so read it off the PR — an author whose login ends in
`[bot]`, posting inline comments — rather than off a vendor name written
here, which is the kind of detail that goes stale without anyone noticing.
Verify what it reports against the code, then fix it. "It's stylistic" is a
conclusion you reach after reading the code, never a reason to skip reading
it.

**Its severity label orders your work; it does not settle anything.**
Whatever scale the current reviewer emits — P1/P2, high/low, a coloured
badge — it is that model's guess at importance. Whether a finding is real,
and what it would actually break, is yours to establish against the code.

The failure mode this repo has already lived through is the opposite of a
false alarm: a finding that reads like a nit and is a real defect. The
first bot review on this repository caught `strlen`/`substr` used where
every neighbour used `mb_strlen`/`mb_substr` — a one-word diff, and invalid
UTF-8 in a user-facing French label. Judge the consequence, not the size of
the patch.

**Reply in the language of the thread.** Reviews arrive in English; the
maintainer writes French. Match whoever you are answering. This is the one
thing `AGENTS.md` § Language exempts from its "everything written about a
change is French" rule, and the two files now say so to each other — a
thread reply is a conversation, not the record the change leaves behind.

**Two questions, and size answers before identity.**

Fix and push, whoever raised it: nits, renames, a missing test, a
one-function correction.

Propose and let the maintainer decide — however the ask arrived, and
however confident the reviewer sounds: a multi-file refactor, a schema
change, anything touching a module's `Api\` contract (`ARCHITECTURE.md`
§7.5), open-ended design feedback. **That a bot raised it changes nothing
here.** A bot finding is a bug report worth acting on, and it is still not
a licence to make a change this size on your own: verify it, then bring a
proposal.

Identity only breaks a tie. When you cannot size a human reviewer's ask,
treat it as the larger one.

## A red check — reproducing it locally

Each row gives the job's **distinguishing command**: what it runs that no
other job does. That is a starting point, not a transcript.
`.github/workflows/checks.yml` is the only exact account of a job — that is
where the steps live; `ci.yml` and `release.yml` merely call it — and when
the red step looks like setup rather than a test, go read it there before
trusting anything below.

Three things every row assumes, because CI does them and a warm container
does not:

- **Dependencies installed the way CI installs them** — every PHP job runs
  `composer install --prefer-dist --no-progress` first, every Node job runs
  `npm ci`, and the browser jobs also run `npm run e2e:install`. An
  already-populated `vendor/` or `node_modules/` never exercises any of
  that, so a manifest/lockfile drift or an unmet platform requirement fails
  in CI and nowhere else. Run them when the failing step *is* the
  installation, or when you touched a manifest or a lockfile.
- **The engine CI hands the job**, which is not the one you have. See
  below — it applies to four of these rows.
- **A browser Playwright will actually launch.** `npm run e2e:install`
  fetches the build the pinned `@playwright/test` asks for; this container
  ships its own under `/opt/pw-browsers` and they are usually a different
  build (1194 against the 1234 that 1.62.1 wants). The mismatch does not
  read as one: every spec fails in 2 ms, so a run looks like 75 broken
  tests rather than a browser that never started, and the reason is only in
  `tests/e2e/test-results/*/error-context.md` — never in the console
  output. Export `E2E_CHROMIUM_EXECUTABLE=/opt/pw-browsers/chromium`, which
  `tests/e2e/playwright.config.js` already reads, rather than downloading a
  second copy. Read the exit code from `npm run e2e:full` itself, too: pipe
  it into `tail` and the shell reports `tail`'s status, not Playwright's.

The gates live in `.github/workflows/checks.yml`, a reusable workflow
that `ci.yml` calls — which is why a pull request shows them as
`Checks / <job>`. The names below are the ones the pull request shows.

| CI job | Its distinguishing command |
|---|---|
| `Checks / PHP syntax and PHPStan` | `find core/ modules/ public/ -name '*.php' -print0 \| xargs -0 -n 64 php -l`, then `vendor/bin/phpstan analyse --memory-limit=1G` |
| `Checks / test (1/4)`, and `2/4`, `3/4`, `4/4` | `php scripts/phpunit-parts.php split 1 4 part.files` (the part the job's name gives), then `vendor/bin/phpunit --test-files-file part.files`; or the red test file alone |
| `Checks / test report` | `php scripts/phpunit-parts.php merge <directory of the parts> 4 phpunit-report.xml coverage.xml` — skipped whenever a part above is red: start from the part. Red on its own means the parts are not the suite (a file in no part, or in two) |
| `Checks / database-mariadb (ubuntu-24.04, 1/4)` to `… 4/4`, and the same for `ubuntu-26.04` | the same part as `test`, `vendor/bin/phpunit --test-files-file part.files` against a MariaDB 10.11 reachable through `TEST_DB_*`, on the named runner image |
| `Checks / database-mariadb report (ubuntu-24.04)`, `Checks / database-mariadb report (ubuntu-26.04)` | `php scripts/phpunit-parts.php merge <directory of the parts> 4 phpunit-mariadb.xml`, as `test report` |
| `Checks / javascript-tests` | `npm run typecheck`, then `npm run test:coverage` |
| `Checks / End-to-end (browser) (confidence 1/3)`, and `2/3`, `3/3` | `E2E_COVERAGE=1 npm run e2e -- --shard=1/3` (the part the job's name gives), or the red spec alone: `E2E_COVERAGE=1 npm run e2e -- <spec>.spec.js` |
| `Checks / End-to-end report` | `./scripts/e2e-merge-parts.sh <directory of the parts>` — skipped whenever a part above is red: start from the part |
| `Checks / Authorization matrix` | `./scripts/dast.sh --profile=standard` |
| `Checks / Dynamic scan (passive)` | `./scripts/dast.sh --profile=passive` |
| `Checks / security` | `composer audit` |
| `All checks` | nothing of its own — it reads the reusable workflow's roll-up, so it is red exactly when a `Checks / …` job failed or was cancelled, and green when every one either passed or was deliberately skipped (`Checks / SonarQube Cloud` on a fork). Start from the red job, never from here |
| `Claude review` | no local equivalent — read the findings on the PR; see below. First `Install bubblewrap for the subprocess scrub` (apt; it fails the job before the action starts, since `CLAUDE_CODE_SUBPROCESS_ENV_SCRUB` refuses to run without it — issue #2045), then two steps: the action, which reviews and keeps its whole transcript in the run log (`show_full_output`), then `Read what the run actually did`, which reads that transcript back into the counts the status job judges on. That second step never fails the job — a transcript it cannot parse is published as `evidence=missing`, because this is the one required check on `main` |
| `Claude review status` | no local equivalent — it posts the comment that says what the green above means, deciding from the review job's `result`, its `conclusion` output, and the transcript the run left behind; it is the one check here that can be red on its own |
| `Checks / SonarQube Cloud` | the scan has no local equivalent — read the bot's PR comment. Its last step can still refuse after a green Quality Gate (an unresolved issue outside the convention exemption, an unreviewed hotspot): `SONAR_TOKEN=… SONAR_PULL_REQUEST=<n> scripts/check-sonar-release.sh` asks the same questions of the pull request's analysis, and `scripts/sonar-evidence.php` lists the findings. A refusal that names findings you did not touch can come from a pull request analysed before `main`'s own analysis finished: re-run the job once `main` has been analysed |
| `Analyze (…)` (CodeQL) | no local equivalent — see `AGENTS.md` § CodeQL |

The issue workflows — `issue-triage.yml`, `issue-backlog-scan.yml` and
`issue-fixed-comment.yml` — are deliberately absent from that table, and
adding a row for any of them would make it wrong. None can turn a pull
request check red or block a merge: the first fires on `issues:`, the
second on a cron, and the third on `pull_request: [closed]` filtered to a
merge, so it starts only once the merge it reacts to has happened. There is
nothing to reproduce when one misbehaves, and nothing to reproduce it with.
`docs/quality-pipeline.md` covers them instead, and `release-cut.yml` too,
which is `workflow_dispatch` only and never runs on a
pull request (`AGENTS.md` § Releases).

`issue-fixed-comment.yml` is still worth watching after you merge: it says
on each issue the body named that the fix landed, then closes it, and it
exits non-zero when it could not say so — a comment the API refused, a
state it could not read back. That red run is on the merge commit rather
than on the pull request, and it means an issue is fixed and does not say
so. Finish that one by hand: comment, then close as `completed`, per
AGENTS.md § Fix the backlog, its closing step — named rather than
numbered, because the numbering has already drifted once under it.

Watch it after **each** ticket's merge rather than only at the end. The
backlog is fixed one Ready ticket per pull request now (same section,
§ Fix the backlog), so there is no single merge at which every issue is
meant to close.

The flags are not decoration — each is a failure the shorter command
cannot show you:

- **`--coverage-clover` / `--log-junit`** on `test`, and
  **`npm run test:coverage`** rather than `npm test`, because producing the
  reports is part of the job: they are what `sonarqube` consumes, and
  report generation can fail with every test passing.
- **`E2E_COVERAGE=1`** because CI sets it and `scripts/e2e.sh` defaults it
  off, and the difference is behavioural: coverage slows every request
  enough to change timing. The Calendrier comment in
  `tests/e2e/specs/rental-management.spec.js` documents a failure that
  surfaced *only* under it. Needs pcov or Xdebug — this container has pcov.
- **`composer audit`** reports on *installed* packages, so a stale local
  `vendor/` audits a different set than CI's freshly installed one. (This
  job runs no `npm audit`; that one is a release gate, not a CI check.)
- **`./scripts/dast.sh`** refuses to download a missing ZAP image and exits
  before scanning anything. CI pulls `ghcr.io/zaproxy/zaproxy:stable` in a
  step of its own; do the same first, or you cannot tell a missing
  prerequisite from the failure you came to reproduce.

**A green `Claude review` does not always mean a review happened.** The
action refuses to run when `.github/workflows/claude-review.yml` differs
from the copy on `main` — sound, since a pull request could otherwise
rewrite the reviewer and use its token — but it then exits *success*. So on
a pull request that edits that file, the check goes green in about fifteen
seconds having reviewed nothing.

You no longer have to open the run to find that out: the `Claude review
status` job posts one comment on the pull request, rewritten on every run,
saying whether a review happened and going **red** when it cannot show that
one did. Read that comment; it is the answer the check alone cannot give.

**And a green `Claude review` did not always mean a review happened even
when Claude ran.** For its first 105 runs the reviewer was refused one tool
call per run, launched no review agent, posted nothing, and reported
success. The first transcript that named the refusal named `Skill`: the
`prompt:` is a slash command, a slash command is invoked through that tool,
and the code-review procedure had therefore never been loaded on any of
them (#208, 2026-09-07; the story is in that file's header and in
docs/quality-pipeline.md § Code review). Which is why the comment's verdict
now rests on three rows — **`Review agents launched`**, **`Review agents
finished`** and **`Tool calls refused`** — read from the run's own
transcript. Agents launched at zero, fewer finished than launched, or a
tool refused **outside the decided refusals**, and no review happened,
whatever the check says.

**Those decided refusals are one list, `DELIBERATE_DENIALS`, at the top of
`.github/workflows/claude-review.yml`**, with the reason for each written
beside it — that file is where they are read, not repeated here, because a
second copy would be the one that goes stale. `Bash` is on it as the entry
granted command by command, so a refused shell line is the allowlist
working; the others are on it as refusals decided on purpose. A tool
refused that is **not** on that list is a gap in `claude_args`.

That distinction was bought on #217: a review
that launched sixteen agents, finished all sixteen, spent 6.46 USD and
posted five findings was reported as "not a review" because it had also
tried nineteen exploratory one-liners and then done without them.
`python3 -c`, `php -r` and shell loops stay denied on purpose — that job
carries the maintainer's subscription token past an untrusted diff — and
the reason is written next to the list.

**`Review agents finished` is the one that catches a run that stopped
half-way.** Subagents start in the background, and a reviewer that ends its
turn waiting for one ends the run — nothing wakes a workflow up, so the SDK
closes it a success with part of the diff unread. That is what #208 did:
three spawned, two collected, no comment.

**Read the `Review agents started in the background` row next to it, and
read it first.** That number is the cause: every truncated run this
repository has recorded started agents in the background, and the complete
ones started none or one. A launch that simply omits `run_in_background`
counts here too — the default is the background, which is why the
instruction in the prompt was never enough on its own.

`.claude/hooks/subagents-in-foreground.sh` now rewrites every launch in a
workflow run to the foreground, so **that row should read 0**. If a
truncated run shows anything else, the hook did not fire, and that is what
to look at rather than the reviewer's judgement: check it is still
registered as a `PreToolUse` hook in `.claude/settings.json`, still
executable, and that the review job still sets
`CLAUDE_SUBAGENTS_FOREGROUND: "true"` — the hook is inert without it, by
design, because allowing the rewrite also grants `Agent`/`Task` and
`issue-triage.yml` denies both on purpose.
`vendor/bin/phpunit tests/Architecture/SubagentsStartInForegroundTest.php`
answers all of that in a second.

**"Ended without finishing" is a different sentence and a different
defect.** It means agents failed or were killed rather than being left in
flight; nothing was waiting on a background agent, so the background row
will not explain it. Read the run log at the agents that ended early.

**"Nothing was launched" means the calls were made and refused.** Agents
launched above zero with none started is the #208 shape: look at the first
tool call in the transcript for what was denied.

A refusal names the tool: grant it in `claude_args`, or write down in that
file why it must stay denied.

**The `Review procedure` row is the commit of the review plugin this run
loaded.** It cannot be pinned — the action takes a marketplace URL and no
ref — so when the reviewer starts behaving differently on an unchanged
workflow, compare that row against the last run that behaved.

**A review costs about 8.80 USD and the review no longer starts on the
push.** Two things follow for anyone driving a pull request here. A push
now waits twelve minutes before the review begins (the `settle` job), so
a `Claude review` that has not appeared yet is not stuck — it is waiting,
and another push restarts that wait. And a pull request that will be
pushed to ten more times should be a **draft** while that happens: the
review skips drafts and picks it up at `ready_for_review`, which is the
difference between paying for one review and paying for eleven. Four
pull requests accounted for two thirds of all review runs in the ten
days to 2026-09-20.

**Its `Took` row is information, not evidence.** That comment used to
decide on duration — under a minute meant a skip — and it was wrong
routinely, because a review with nothing to report finishes in about the
same time as a refusal. It announced "green without a review" over reviews
that had read the whole diff (issue #159).

A comment carrying **no `Claude ran` row at all** predates that fix, so its
verdict came from the clock and settles nothing either way: open the run
and read whether Claude ran. One survives only on a pull request that has
had no run since — every run rewrites the comment in place.

**Before believing a green PHPUnit run, check the database was there.** The
database-backed tests `markTestSkipped` when the server does not answer, so
`vendor/bin/phpunit` reports green on a machine with no MariaDB — having
skipped precisely the tests the `database-mariadb` job exists to run. In a
Claude Code *remote* session the SessionStart hook has already started
MariaDB and exported `TEST_DB_*`; in a local checkout that hook exits at its
first line (`CLAUDE_CODE_REMOTE` is not `true`), and even remotely it can
warn and carry on after a failed setup. Confirm the connection instead of
assuming it — the run's skipped count is the cheapest tell.

### Four of these rows run on the wrong engine

`test`, `e2e-tests`, `authorization-matrix` and `dast-passive` are each
handed **MySQL 8** by CI, which passes the last three their own
`E2E_DB_*` / `DAST_DB_*` variables. Locally all four fall back to
`TEST_DB_*` — the **MariaDB 10.11** this container's session hook starts,
and what production runs. So the commands above reproduce the *scenario*
and not the *engine*, and a MySQL-only failure in any of those four jobs
will sit there staying green.

That is the mirror image of the danger `AGENTS.md` § Database describes for
production, and it bites hardest exactly when you do not yet know what a
red job means. So:

- **A part red on a test the pull request never touched** may be a test
  that only passed after another one ran in the same process: the split
  moves files between parts when the balance moves (docs/quality-pipeline.md
  § PHPUnit in parts). Run that part's list locally
  (`php scripts/phpunit-parts.php split <part> 4 part.files` then
  `vendor/bin/phpunit --test-files-file part.files`) and fix the hidden
  dependency; never pin the file to a part.
- **`test` red while `database-mariadb` is green** is an engine divergence
  until proven otherwise, and `npm run test:engines` — which runs the suite
  against both — is its reproducer, not plain `vendor/bin/phpunit`.
- **For the browser and scanner jobs**, point the job's own variables at a
  MySQL 8 server before running: `E2E_DB_HOST`/`E2E_DB_PORT`/`E2E_DB_USER`/
  `E2E_DB_PASSWORD` for `npm run e2e`, the `DAST_DB_*` equivalents for
  `scripts/dast.sh`. Both scripts prefer those over `TEST_DB_*`, and both
  start a throwaway `mysql:8.0` container when nothing answers at all.
- **A class on `Tests\UsesProductionEngine` creates a database of its
  own** (`sm_<class>_<pid>_<random>`), migrates the whole schema into it
  and drops it after the class. So the `TEST_DB_USER` needs
  `CREATE DATABASE`/`DROP` on the server, not only rights on
  `TEST_DB_NAME`: a red « could not be created » in `database-mariadb` or
  `test` is a runner that lost that privilege, not a flaky test. A killed
  local run leaves its `sm_*` databases behind; they are safe to drop.
  Reproducing `vendor/bin/phpunit <file>` locally is unchanged.

Do not paper over a divergence with a test that accepts both outputs —
`SchemaIntrospector` reads the server version for exactly this reason, and
that is where the branch belongs.

### Before you push a fix

1. Reproduce the failure locally first. A fix you never saw fail is a guess.
2. Run the checks matching the paths you touched — the same gating
   `CONTRIBUTING.md` steps 4-8 describe.
3. Re-read your own diff for what CI would reject.
4. Keep it minimal. A CI fix does not widen the PR.

A push that turns CI red costs a full cycle here: the confidence E2E tier
alone is ~8 minutes, and `Dynamic scan (passive)` is slower still.

### One round per reading, and the arithmetic that says why

A review round costs 5 to 9 USD and 8 to 25 minutes, CI takes another 20,
and every push cancels a review in flight and starts it again — the
cancelled one is paid for and thrown away. On one pull request here that
came to **seven rounds and some 45 USD**, and the reviewer was not the
reason: **five of its ten findings were in the code pushed to fix the four
before them.** Each round opened a new one instead of closing the last.

So, before pushing a fix for review findings:

- **Fix everything that round reported, then push ONCE.** Two pushes for one
  round pays twice for the same reading.
- **Never push while a review is in flight**, unless CI is red. The run is
  cancelled and restarted from zero.
- **Run the local reviewer first** — the `code-review` skill over the diff.
  It costs minutes and no dollars, and it reads the way the CI reviewer
  does.
- **Run the whole suite, not the suites you think are affected.**
  `vendor/bin/phpunit` entire takes about eleven minutes here, which is less
  than one wasted round.
- **Prove every new assertion can FAIL**, not merely that it passes. This is
  the rule that was missing when those five findings landed: the mutation
  proof was done for the production code and skipped for the guards' own
  fixtures, and two of them turned out to be assertions that could not fail
  at all. A fixture copied from a neighbouring assertion has to be
  re-checked against the pattern it is now applied to — that is exactly how
  both got in.
- **And mutating the production code is the wrong instrument for most of
  them.** Measured on #449's batches 6 and 7: thirteen targeted product
  mutations, all killed, over eight tests of which **six carried assertions
  that could not fail**. Two reviewers found them; no mutation did. The
  reason is structural — a product mutation kills a test by the shortest
  path available, which is almost never the assertion you believe you are
  exercising. Breaking a fallback made the whole page 500, so the test went
  red on the HTTP status; weakening a guard turned a refusal into a success,
  so it went red on the flash type. Both times the assertion under
  suspicion was never reached. So, per shape:
  - **An assertion of ABSENCE** (`assertNull`, `assertSame([], …)`,
    `assertStringNotContainsString`, a count that did not move) is proved by
    **removing the test's own failure staging** — the dropped table, the
    throwing double, the missing collaborator — and watching it go red. That
    can only fail through the assertion you aimed at.
  - **An assertion of STATE** proves a refusal **only if the un-refused path
    would have changed that state**. When the guard refuses before any effect
    AND the path it guards does nothing either, there is no state to assert
    and the message is the only witness. Writing one anyway produces a green
    line that guards nothing (measured: `findById()` on an id that is not a
    row answers null before and after the gesture).
  - **An assertion that follows an `assertSame` on the same field** is
    tautological. The exact match already pins the whole value.
  - **To doubt an assertion, name the regression it is supposed to catch and
    then write it.** Removing the assertion proves nothing — removing an
    assertion can never make a test fail. Asking « what plausible change
    makes this value different? » does; an audit row hoisted above an
    availability guard is the kind of answer that settles it.
  - **Pin an invariant in BOTH directions.** « The audit row is not written
    on failure » is half a rule: nothing in the repository exercised the
    success path, so the assertion held over a class that never audited
    anything at all.
  - **A staging removal that turns a test red proves ONE of its assertions,
    not all of them.** Ask which line died, and read the failure message
    rather than the exit code. Measured on #449's batch 8: removing the
    staging killed the test through its journal assertions, which was taken
    as « proved », while two `assertCount` calls in the same test could not
    fail at all — a reviewer found them afterwards. One red line per
    assertion you claim to have proved, or the claim covers only the first
    one to die.
    **And the mechanism is PHPUnit's own**: it stops at the first failing
    assertion, so one staging removal can only ever exercise the assertions
    up to that point. The rule above was written in the very commit that
    left a sibling assertion unproved for exactly this reason — the red came
    from the first of a pair, and the second was never evaluated. Two ways
    out, and the second is better because it needs no discipline: run the
    removal once per assertion with the others neutralised, or **fold them
    into a single assertion that cannot pass half-way**. Two counts over the
    same array became one ordered `assertSame`; the fallback relay's count
    was identical in both worlds (the breaker only stops the FIRST relay
    being tried), while the ordered sequence differs at its seventh entry.
  - **A measurement that overturns a premise has to be carried to every
    assertion resting on it, not only the one you were looking at.** Same
    batch, same test: the circuit breaker opens at the END of the third
    failure, so a loop bounded at the threshold proves nothing about being
    stepped over. That was measured, and the assertion thirty lines below
    was corrected for it — while the two above, resting on the same
    premise, were left as they were. Correcting the place you were looking
    at is not correcting the premise.
- **A finding you accept but defer becomes a GitHub issue, and no reasoning
  of yours overrides that.** `AGENTS.md` § « A problem you decide not to fix
  now becomes a GitHub issue » names this exact case — « a review bot's
  report you verified and accepted but judged out of scope » — and the only
  exception is a security vulnerability. Measured on #449's batch 8: a
  deferred `PDO::exec()` was recorded in a review reply and in the chantier
  journal, and **the reply cited `AGENTS.md` as the reason NOT to open one**,
  which is worse than forgetting because it publishes a false reading the
  next agent can pick up. The confusion to avoid: « where the fix is
  applied » (it rides the next change touching the file, no dedicated PR)
  and « which artefact keeps the trace » (an issue) are two rules, and the
  first does not answer the second. « A ticket would cost more in triage
  than it returns » is precisely the judgement the rule exists to forbid.
- **Read the template and the controller, never deduce behaviour from a
  docblock.** A `catch` that returns the neutral value is usually right; what
  breaks is the sentence the layer above builds on it. #600 and #637 are both
  that shape, found only by opening the Twig file — and #637 was missed first
  because the docblocks argued convincingly for the fallback while the page
  turned it into « le module est désactivé » with the module enabled.
- **Never restore a file with `git checkout` to undo a mutation.** It
  restores from `HEAD`, so it deletes the uncommitted work the mutation was
  testing, and every assertion after that fails for the wrong reason. Undo a
  mutation by **writing the original file content back verbatim, from a copy
  taken before the mutation, in a `finally`**. Do NOT undo it by searching
  for the mutated string and replacing it back: that assumes the string you
  wrote is unique in the file, and it often is not — a mutation that makes
  one method call another installs a body the other method already has. When
  that assumption breaks the revert silently does nothing, and the mutation
  stays in the tree. Measured on #449's batch 5, which left
  `RetroChiefController::archive()` calling `reopen()` on disk; only reading
  `git diff` afterwards caught it. So: **read `git diff` on the sources at
  the end of a mutation campaign**, before believing they are intact.

**And fix a flake before anything else.** A test that fails for a reason
that is not the defect it watches costs a round to every pull request that
follows, not just its own: two of those seven rounds went to instabilities
that had nothing to do with the diff. What makes every other ticket cheaper
goes first.

**Keep a self check-in armed until the pull request is merged**, re-armed
after each push. Webhook events for CI success and for a merge conflict
arrive late or not at all, and a head that went green an hour ago while
nobody looked is exactly the waiting this avoids.

## Things that are never the fix

- Skipping, disabling, or `@full`-tagging a test to get green. A slow
  scenario gets fixed; a flaky one gets fixed or deleted.
- Adding your own new finding to `phpstan-baseline.neon` or
  `js-typecheck-baseline.json`. Those accept *pre-existing* debt only.
- An empty commit, or closing and reopening the PR, to re-trigger CI.
- Bypassing a `scripts/release.sh` gate.
- Force-pushing or rebasing a branch you did not create. Merge `main` into
  the PR head to resolve a conflict; the merge commit keeps the author's
  checkout valid.

## SonarCloud on a PR

The `sonarqubecloud[bot]` comment carries the PR's Quality Gate, and it must
pass before merge. New issues it reports are this PR's to fix, whatever
their severity — the `MAINTAINABILITY`/`LOW`/`convention` exemption in
`AGENTS.md` § SonarQube Cloud release gate governs *releases*, not the PR
gate, and even there an exempt finding is still a finding.

**On a pull request from a fork it will never arrive.** The `sonarqube` job
is skipped there by design — `SONAR_TOKEN` is not exposed to fork runs, so
the job would fail rather than analyse — which means no bot comment and no
PR gate for an external contribution. Do not wait for one, and do not read
its absence as a PR that can never qualify: judge that PR on the checks
that did run plus your own reading of the diff, and expect SonarCloud to
have its say on `main` after the merge instead.

## What "done" means for a PR

Green CI on the current head, no merge conflict, **no thread left without a
reply**, and the PR template's checklist honestly filled. Threads you fixed
are replied to and resolved; the ones still open are open on purpose, each
carrying the sentence that says why, waiting on the maintainer.

A green PR with a silent thread is not done — and a PR whose threads were
all resolved without a word is worse, because it looks done.

**Never merge on your own initiative** — not to finish a PR, not because
everything finally went green, not because the maintainer seems likely to
agree. Green and merge-ready is where your work stops and you say so.

When the maintainer explicitly asks you to merge, that instruction is the
authorization and you carry it out. Nothing else substitutes for it: not
the PR's state, not this file, not your own reading of what they would
want.

Carry it out by **arming auto-merge**, not by watching the checks:

```shell
gh pr merge <number> --squash --auto
```

or, with no GitHub CLI on the box (a session running on the web), the
GitHub MCP server's `enable_pr_auto_merge` with `mergeMethod: SQUASH`. If
your build of that server has neither, say so — **never** substitute
`merge_pull_request`, which merges on the spot instead of arming.

**Arm it as soon as the pull request is open**, in the same turn — the
maintainer's decision of 2026-10-18, so that a pull request that only needs
the button never waits on them (AGENTS.md § Merging a pull request). Arming
it *is* merging, so what must be true at the merge still must:
**every check green on the current head**, no open thread, the checklist honestly filled,
nothing of your own left unfiled. The ruleset holds the first two —
`Claude review` and `All checks` are required contexts and conversation
resolution is required (`docs/quality-pipeline.md` § Branch ruleset on
`main`) — so an armed pull request waits for them; the checklist is yours
alone, and true before you open the pull request.

`All checks` needs every `Checks / …` job and goes red when any of them
fails or is cancelled, so a red `database-mariadb`, `Authorization matrix`
or `Dynamic scan (passive)` blocks the merge (issue #170), and a pipeline
still running holds an armed pull request until it reports.

Arming early is never walking away: stay with the pull request until it
merges. If you learn it must not land as it stands, **disarm it first** —
`gh pr merge <number> --disable-auto`, or the MCP server's
`disable_pr_auto_merge` — then say why.

Do not poll the PR instead. That is what cost #152 four CI cycles and three
interruptions on 2026-09-05, and it is why auto-merge is enabled at all
(AGENTS.md § Merging a pull request, `docs/quality-pipeline.md`
§ Auto-merge). Two failure modes to know: auto-merge never updates a branch
that has fallen behind `main`, and it is disarmed in silence by a change of
base branch or a push from an account without write access.


For HTML portability (#1014), `database-mariadb` runs the complete suite
on Ubuntu 24.04 and 26.04; the other PHP jobs use Ubuntu 26.04. Reproduce
an image-specific failure with that image and PHP 8.4, without restoring
`DOMDocument::loadHTML()` to work around the difference.
