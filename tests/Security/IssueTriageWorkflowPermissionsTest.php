<?php

declare(strict_types=1);

namespace Tests\Security;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The two workflows under `.github/workflows/issue-*.yml` are the only
 * ones in this repository whose input is written by a member of the
 * public: anyone with a GitHub account can open an issue here, and its
 * title and body reach a model that then acts on this repository.
 *
 * What keeps that safe is not the prompt and not the skill file — a
 * prompt is an instruction, and instructions are what a hostile issue
 * body competes with. It is the token: each job holds `issues: write` and
 * `id-token: write`, checks nothing out, and therefore has no path to
 * `main` at all, whatever anybody talks it into. Adding `contents: write`
 * "just to look at a file" would hand every future issue body a way to
 * reach the default branch, and the GitHub MCP tools already read code
 * without a working copy.
 *
 * That property is one line away from being lost, and nothing else would
 * notice: a widened `permissions:` block is a green pull request, a green
 * CI run and a working workflow. So it is asserted here rather than left
 * to review — the same reasoning as every other audit in this directory.
 *
 * Every invariant below is asserted against BOTH workflows, from one data
 * provider, rather than written once and copied. The backlog scan was
 * added after the per-issue job and inherits exactly the same guarantees;
 * a copy would have let the two drift, and the one that drifted would be
 * the one nobody re-read.
 *
 * Deliberately line-based rather than YAML-parsed: this repository ships
 * no YAML parser for PHP (no `symfony/yaml`, no `ext-yaml`), and pulling
 * a dependency in for one audit would cost more than it buys on small,
 * hand-written files. The assertions below are written to fail closed —
 * an unreadable or restructured file fails rather than passes.
 */
class IssueTriageWorkflowPermissionsTest extends TestCase
{
    /** Triage on the issue that just opened. */
    private const TRIAGE = '.github/workflows/issue-triage.yml';

    /** The nightly pass over the issues that job never saw. */
    private const BACKLOG_SCAN = '.github/workflows/issue-backlog-scan.yml';

    /**
     * Says on an issue that its fix landed, on the merge that closes it.
     *
     * The third `issue-*.yml`, and the first that runs no agent: it holds
     * no Claude token, reads no issue body for meaning, and posts a
     * comment built from fixed text. Most of the audit below is about
     * what an agent may hold and therefore does not apply to it — but
     * « does not apply » is a decision, and a file that writes to issues
     * gets it recorded here rather than by being left out of the list.
     */
    private const FIXED_COMMENT = '.github/workflows/issue-fixed-comment.yml';

    /**
     * Strips hidden content from issues and comments before any agent
     * reads them (issue #1117). Runs no agent and holds no Claude token,
     * but it REWRITES public text, so what it may hold is asserted below.
     */
    private const SANITIZE = '.github/workflows/issue-sanitize.yml';

    /** The complete set either job may hold. Nothing may be added. */
    private const ALLOWED_PERMISSIONS = [
        'issues' => 'write',
        'id-token' => 'write',
    ];

    /**
     * The workflows every invariant in this file is asserted against.
     *
     * @return array<string, array{string}>
     */
    public static function issueWorkflows(): array
    {
        return [
            'per-issue triage' => [self::TRIAGE],
            'nightly backlog scan' => [self::BACKLOG_SCAN],
        ];
    }

    /**
     * Every `issue-*.yml`, agent-driven or not.
     *
     * A handful of invariants below are about the FILE rather than about
     * the agent — deny-by-default at the workflow level, pinned actions,
     * nothing checked out — and those hold for all of them.
     *
     * @return array<string, array{string}>
     */
    public static function everyIssueWorkflow(): array
    {
        return self::issueWorkflows() + [
            'fix landed on an issue' => [self::FIXED_COMMENT],
            'hidden content removed' => [self::SANITIZE],
        ];
    }

    /**
     * A third workflow reading issue bodies would get none of the
     * assertions below, and nothing would say so: the suite would stay
     * green over a file it has never looked at. So the provider above is
     * checked against the directory rather than trusted.
     *
     * Matching on the filename prefix rather than on content is the point
     * — a new `issue-*.yml` fails this test on the commit that adds it,
     * which is when somebody is still thinking about what it may do.
     */
    public function testEveryIssueWorkflowIsCoveredByThisAudit(): void
    {
        $found = glob(dirname(__DIR__, 2) . '/.github/workflows/issue-*.yml');

        self::assertIsArray($found, 'Could not list .github/workflows/.');

        $onDisk = array_map(
            static fn (string $path): string => '.github/workflows/' . basename($path),
            $found,
        );
        sort($onDisk);

        $covered = array_map(
            static fn (array $case): string => $case[0],
            array_values(self::everyIssueWorkflow()),
        );
        sort($covered);

        self::assertSame(
            $onDisk,
            $covered,
            'A workflow reading issue bodies is not covered by this audit. Every `issue-*.yml` must be '
            . 'listed in issueWorkflows(), because a job that reads untrusted public input and holds a '
            . 'Claude token is exactly the thing these assertions exist for.',
        );
    }

    /**
     * The floor under everything else here: a test that reads a file
     * which is not there passes vacuously, and the suite would report
     * green over a triage pipeline that no longer exists.
     */
    #[DataProvider('everyIssueWorkflow')]
    public function testTheWorkflowExists(string $workflow): void
    {
        self::assertFileExists(
            dirname(__DIR__, 2) . '/' . $workflow,
            $workflow . ' is missing — the tests below would pass over nothing.',
        );
    }

    /**
     * The workflow that speaks on a fixed issue holds `issues: write` and
     * nothing else, runs no action, and runs no agent.
     *
     * It is the only `issue-*.yml` with no Claude token, so most of this
     * file does not apply to it — which is exactly why what DOES apply is
     * written down. It writes to every issue in the repository, and the
     * numbers it writes to come out of a pull request body somebody else
     * wrote.
     */
    public function testTheFixedCommentWorkflowHoldsOnlyWhatItNeeds(): void
    {
        $file = $this->contents(self::FIXED_COMMENT);

        // Comment lines dropped first: the block explains itself at some
        // length, and matching around prose is how an audit ends up
        // asserting the shape of a paragraph.
        $declarations = array_values(array_filter(
            $this->lines(self::FIXED_COMMENT),
            static fn (string $line): bool => trim($line) !== '' && !str_starts_with(trim($line), '#'),
        ));

        $jobBlock = array_slice(
            $declarations,
            (int) array_search('    permissions:', $declarations, true) + 1,
        );

        self::assertContains(
            '    permissions:',
            $declarations,
            self::FIXED_COMMENT . ' has no job-level `permissions:` block, so its job inherits '
            . 'whatever the repository default happens to be.',
        );

        self::assertSame(
            '      issues: write',
            $jobBlock[0] ?? '',
            self::FIXED_COMMENT . ' no longer grants `issues: write` as the FIRST thing in its job '
            . 'block. `contents:` here would give a job triggered by a merge a path to the default '
            . 'branch; anything else is access nobody asked for.',
        );

        foreach (['contents:', 'pull-requests:', 'id-token:', 'actions:', 'packages:'] as $scope) {
            self::assertStringNotContainsString(
                "\n      " . $scope,
                $file,
                self::FIXED_COMMENT . ' grants `' . $scope . '` to its job. It comments on issues '
                . 'and closes them; it needs nothing else, and this job is triggered by a merge.',
            );
        }

        self::assertStringNotContainsString(
            'uses:',
            $file,
            self::FIXED_COMMENT . ' now runs an action. It needs none — it calls `gh api` and '
            . 'nothing else — and every action added here is a third party inside a job that '
            . 'writes to issues.',
        );

        self::assertStringNotContainsString(
            'CLAUDE_CODE_OAUTH_TOKEN',
            $file,
            self::FIXED_COMMENT . ' now holds the Claude token. It posts fixed text about a merge; '
            . 'an agent here would be reading somebody\'s pull request body with a token and a '
            . 'write scope, which is the whole subject of this file.',
        );
    }

    /**
     * A pull request closed WITHOUT merging fixed nothing.
     *
     * `closed` fires on both, and the difference is one boolean. Without
     * the guard, abandoning a pull request would tell every issue it
     * named that its fix had landed — and close the ones that were open.
     */
    public function testTheFixedCommentWorkflowOnlySpeaksForAMerge(): void
    {
        $file = $this->contents(self::FIXED_COMMENT);

        self::assertStringContainsString(
            'if: github.event.pull_request.merged == true',
            $file,
            self::FIXED_COMMENT . ' no longer checks that the pull request was MERGED. On a pull '
            . 'request closed unmerged it would announce a fix that does not exist.',
        );

        // The DECLARATIONS, not the prose — the same treatment
        // testTheFixedCommentWorkflowHoldsOnlyWhatItNeeds gives the
        // permission block, and for the same reason. The file explains at
        // some length why it is not on that trigger, and an audit that
        // reads a paragraph is an audit that fails when somebody rewrites
        // the paragraph. What must not happen is the trigger appearing in
        // the `on:` block; a comment saying the word is the file doing its
        // job.
        $declarations = array_filter(
            $this->lines(self::FIXED_COMMENT),
            static fn (string $line): bool => trim($line) !== '' && !str_starts_with(trim($line), '#'),
        );

        foreach ($declarations as $number => $line) {
            self::assertStringNotContainsString(
                'pull_request_target',
                $line,
                self::FIXED_COMMENT . ' now triggers on `pull_request_target` at line '
                . ($number + 1) . ', which runs with the base repository\'s secrets against a head '
                . 'somebody else controls.',
            );
        }
    }

    /**
     * Nothing a contributor wrote is interpolated into the shell, and
     * every issue number is checked before it reaches an API path.
     *
     * A pull request body is untrusted text for the same reason an issue
     * body is: anyone who can open a pull request writes it. `${{ }}`
     * inside a `run:` block pastes a value in before the shell parses the
     * line, which is a shell injection with extra steps.
     */
    public function testTheFixedCommentWorkflowNeverPastesABodyIntoItsShell(): void
    {
        $file = $this->contents(self::FIXED_COMMENT);

        self::assertStringNotContainsString(
            '${{ github.event.pull_request.body }}"',
            $file,
            self::FIXED_COMMENT . ' interpolates the pull request body somewhere other than an '
            . '`env:` mapping. It must reach the script as an environment variable and nowhere else.',
        );

        self::assertSame(
            1,
            preg_match('/^          PR_BODY: \$\{\{ github\.event\.pull_request\.body \}\}$/m', $file),
            self::FIXED_COMMENT . ' no longer passes the body through `env:`, which is the one safe '
            . 'way to hand somebody else\'s text to a shell.',
        );

        self::assertStringContainsString(
            "''|*[!0-9]*)",
            $file,
            self::FIXED_COMMENT . ' no longer checks that an issue number is a number before '
            . 'putting it in an API path. The regex that extracts them cannot produce anything '
            . 'else today; this is what keeps that a fact rather than a reading of a regex.',
        );
    }

    /**
     * The point of the workflow, asserted so it cannot quietly become a
     * closer that says nothing.
     *
     * The comment is posted first and the closure follows it, in that
     * order, because that order is why this file stopped relying on
     * GitHub's closing keywords: a keyword closes the issue server-side
     * at the merge, seconds before any workflow runs, and the reporter's
     * first notification is then a bare strikethrough.
     */
    public function testAFixedIssueIsToldSoBeforeItIsClosed(): void
    {
        $file = $this->contents(self::FIXED_COMMENT);

        $comment = strpos($file, '/comments');
        $close = strpos($file, '-f state=closed -f state_reason=completed');

        self::assertIsInt($comment, self::FIXED_COMMENT . ' no longer posts a comment at all.');
        self::assertIsInt(
            $close,
            self::FIXED_COMMENT . ' no longer closes as `completed` the issues its fix landed on.',
        );

        self::assertLessThan(
            $close,
            $comment,
            self::FIXED_COMMENT . ' closes an issue before saying anything on it. On a body that '
            . 'names its issues with `Corrige`, nothing else closes them — so this order is the '
            . 'only one there is.',
        );

        self::assertStringNotContainsString(
            'state_reason=not_planned',
            $file,
            self::FIXED_COMMENT . ' closes an issue as `not planned`. A merged fix completed it, '
            . 'and `not planned` is a lie the release notes would pick up.',
        );
    }

    /**
     * The doctrine and the workflow name the same marker, and it is one
     * GitHub does not act on.
     *
     * This is the invariant the ordering above rests on, and it lives in
     * two files nothing otherwise ties together: AGENTS.md tells whoever
     * writes a pull request body what to put in it, and the workflow
     * reads it back. A body that said `Closes #158` again would be closed
     * by GitHub at the merge, seconds before this workflow could speak —
     * a green pull request, a green CI run, and the old bad order
     * silently restored.
     *
     * Asserted against the script with its comments stripped. This file
     * carries more prose than shell, the header explains the marker at
     * length twenty lines above the command that reads it, and a test
     * satisfied by the explanation would pass while the extraction no
     * longer looked for anything.
     */
    public function testTheDoctrineNamesAMarkerGitHubWillNotActOn(): void
    {
        $script = $this->firstRunScriptContaining(self::FIXED_COMMENT, 'sort -un');
        $shell = implode("\n", array_filter(
            explode("\n", $script),
            static fn (string $line): bool => !str_starts_with(ltrim($line), '#'),
        ));

        self::assertMatchesRegularExpression(
            '/grep -oiE .*corrige/',
            $shell,
            self::FIXED_COMMENT . ' no longer reads `Corrige #158`, which is the marker AGENTS.md '
            . 'tells a pull request body to carry.',
        );

        $agents = $this->contents('AGENTS.md');

        self::assertStringContainsString(
            '`Corrige #158`',
            $agents,
            'AGENTS.md no longer tells a pull request body to name its issues with `Corrige #158`, '
            . 'which is the only marker ' . self::FIXED_COMMENT . ' can close in the right order.',
        );

        foreach (['Closes #', 'Fixes #', 'Resolves #'] as $keyword) {
            self::assertStringNotContainsString(
                $keyword,
                $agents,
                'AGENTS.md tells a pull request body to write `' . $keyword . '`, one of GitHub\'s '
                . 'own closing keywords. GitHub then closes the issue at the merge, before '
                . self::FIXED_COMMENT . ' can say the fix landed — which is the bug this '
                . 'convention exists to avoid.',
            );
        }
    }

    /**
     * A RUN IN WHICH NOBODY WAS TOLD MUST BE RED.
     *
     * Every call in that job used to end `|| echo "::warning …"`, so a
     * merge whose comments all failed finished green with two annotations
     * nobody reads. That is the failure shape the whole of this file is
     * about — issue-triage.yml is written the way it is because a triage
     * that wrote nothing used to report success — and it had reappeared
     * in the one workflow whose entire purpose is to stop a report going
     * silent.
     *
     * Exactly one failure may be tolerated, and it is the one the
     * original comment was describing: a 404, meaning the number is not
     * an issue of this repository. It is told apart by reading `gh`'s own
     * message, the way scripts/sync-issue-labels.sh tells "this label
     * does not exist yet" from "this token no longer works".
     */
    public function testAMergeThatToldNobodyIsARedRun(): void
    {
        $file = $this->contents(self::FIXED_COMMENT);

        self::assertStringContainsString(
            "grep -q 'HTTP 404'",
            $file,
            self::FIXED_COMMENT . ' no longer tells a 404 from any other failure. Either it fails '
            . 'on an issue number that was deleted since the body was written, or — far worse — it '
            . 'passes over a 403, a rate limit and a read-only token in the same breath.',
        );

        self::assertStringContainsString(
            'exit "${failed}"',
            $file,
            self::FIXED_COMMENT . ' cannot end red. A merge where every comment failed then reports '
            . 'success, and the reporters it could not answer are invisible: nobody reads a '
            . 'warning annotation on a green run of a workflow they have never heard of.',
        );

        self::assertSame(
            0,
            preg_match('/\|\|\s*echo "::warning title=Could not/', $file),
            self::FIXED_COMMENT . ' swallows a failed write into a warning again. A warning is what '
            . 'this workflow used to do instead of failing, and it is why a run that achieved '
            . 'nothing looked exactly like one that worked.',
        );

        // AND THE TOLERANCE IS THE SAME AT EVERY CALL. Each of the four
        // — read the thread, post the comment, read the state, close —
        // needs both branches, in the same order: 404 warns and skips,
        // anything else fails the job. The first version of this change
        // had them at two calls out of four, so an issue deleted in the
        // seconds after its comment was posted turned the merge red on
        // the one failure the file says out loud that it tolerates.
        // CodeRabbit caught it on the pull request; counting them is what
        // stops the next call added here from carrying only one.
        self::assertSame(
            preg_match_all('/"\$\{outcome\}" -ne 0/', $file),
            preg_match_all('/"\$\{outcome\}" -eq 1/', $file),
            self::FIXED_COMMENT . ' has an API call whose failure branch has no 404 branch in front '
            . 'of it, or the reverse. A 404 means the number is not an issue of this repository, '
            . 'which this workflow tolerates by design — tolerating it at some calls and not at '
            . 'others is a rule that says one thing and does another.',
        );
    }

    /**
     * AND AN ISSUE NOBODY COULD BE TOLD ABOUT IS NOT CLOSED.
     *
     * The ordering test above says the comment comes first in the file.
     * This one says the closing DEPENDS on it: an issue whose comment
     * failed must be left exactly as it is, because closing it anyway
     * produces — from the workflow whose whole purpose is to prevent it —
     * an issue closed with nothing said on it.
     *
     * The likeliest cause is a merged pull request from a FORK:
     * `pull_request` hands that run a read-only `GITHUB_TOKEN` whatever
     * the job's `permissions:` block says, and the alternative trigger is
     * forbidden here (see above). It cannot be fixed from inside the
     * file, so it is made loud instead.
     */
    public function testAnIssueThatCouldNotBeToldIsNotClosed(): void
    {
        $file = $this->contents(self::FIXED_COMMENT);

        self::assertStringContainsString(
            'title=Nobody was told',
            $file,
            self::FIXED_COMMENT . ' no longer says, in the run\'s own log, that a reporter went '
            . 'unanswered. That sentence is the only trace anybody gets of it.',
        );

        $told = strpos($file, 'title=Nobody was told');
        $close = strpos($file, '-X PATCH -f state=closed');

        self::assertIsInt($told);
        self::assertIsInt($close, self::FIXED_COMMENT . ' no longer closes anything.');

        self::assertLessThan(
            $close,
            $told,
            self::FIXED_COMMENT . ' closes an issue on a path that has not established the comment '
            . 'landed. A silent closure is what this workflow exists to prevent, and performing it '
            . 'itself is the one way it can be worse than not existing.',
        );
    }

    /**
     * It says it ONCE, across re-runs.
     *
     * Re-running a workflow is an ordinary thing to do — more so now that
     * a transient API failure turns the run red — and it must not post a
     * second identical notice on somebody's report, nor re-close an issue
     * a human has deliberately reopened since. So the comment carries an
     * invisible marker naming the pull request, and an issue already
     * carrying it is skipped whole.
     */
    public function testTheFixedNoticeIsSaidOnlyOnce(): void
    {
        $file = $this->contents(self::FIXED_COMMENT);

        self::assertStringContainsString(
            'issue-fixed-comment: pull request #${PR_NUMBER}',
            $file,
            self::FIXED_COMMENT . ' posts a notice carrying no marker, so a re-run comments a '
            . 'second time on every issue the merge named, and re-closes any that somebody has '
            . 'reopened in between.',
        );

        self::assertStringContainsString(
            'grep -qF "${marker}" <<< "${said}"',
            $file,
            self::FIXED_COMMENT . ' no longer matches the marker against comments it has already '
            . 'read. Piping `gh api` into `grep -q` is the shape to avoid: grep stops at the first '
            . 'match, the write end dies of SIGPIPE, and under `pipefail` the pipeline FAILS — so '
            . 'the check silently means the opposite on the only run where it matters.',
        );
    }

    /**
     * `completed` is set even on an issue that is already closed for
     * another reason.
     *
     * GitHub's closing keyword does not reopen a closed issue, so a
     * report closed as `not planned` before its fix landed keeps that
     * reason for ever — filed under "dropped", on a thread that now says
     * it is corrected, and read that way by the release notes. Comparing
     * the state alone cannot see it.
     */
    public function testAFixedIssueEndsClosedAsCompletedWhateverItWasBefore(): void
    {
        $file = $this->contents(self::FIXED_COMMENT);

        self::assertStringContainsString(
            "'.state + \" \" + (.state_reason // \"\")'",
            $file,
            self::FIXED_COMMENT . ' reads an issue\'s state without its reason, so an issue closed '
            . 'as `not planned` before the fix landed is left that way — the reason a merged fix '
            . 'was supposed to correct.',
        );

        self::assertStringContainsString(
            "\"\${state}\" = 'closed completed'",
            $file,
            self::FIXED_COMMENT . ' no longer compares against `closed completed`, so it either '
            . 'skips an issue that is closed for the wrong reason or re-closes one that is already '
            . 'right.',
        );
    }

    /**
     * The assertion this whole file exists for. `contents:` in either of
     * these blocks would give a job that reads untrusted public text a
     * path to the default branch, and it would be a green pull request, a
     * green CI run and a working workflow while doing it.
     */
    #[DataProvider('issueWorkflows')]
    public function testItGrantsNothingBeyondIssuesAndIdToken(string $workflow): void
    {
        $blocks = $this->indentedPermissionBlocks($workflow);

        // Exactly one job per file, so exactly one job-level block. Two
        // would mean a job this test has never looked at.
        self::assertCount(
            1,
            $blocks,
            $workflow . ' has ' . count($blocks) . ' job-level `permissions:` blocks; this test '
            . 'reads one. A second job means a second permission surface nobody is checking.',
        );

        self::assertSame(
            self::ALLOWED_PERMISSIONS,
            $blocks[0],
            'The permissions of ' . $workflow . ' changed. This job reads issue bodies written by the '
            . 'public and must keep no path to the repository: `contents` in particular would give one. '
            . 'If a new permission is genuinely needed, change ALLOWED_PERMISSIONS here in the same '
            . 'commit and say why in the pull request.',
        );
    }

    /**
     * The permission block above is the boundary; this is the habit that
     * keeps anyone from needing to widen it. A checkout is only ever
     * added in order to write, so a checkout appearing here is the first
     * half of a change that ends with `contents: write`.
     */
    #[DataProvider('everyIssueWorkflow')]
    public function testItNeverChecksTheRepositoryOut(string $workflow): void
    {
        foreach ($this->lines($workflow) as $number => $line) {
            // `uses:` lines only. The headers of those files discuss the
            // absence of a checkout at some length, and matching the
            // prose would fail on the very comment that explains the
            // rule — which is how an audit gets deleted for being noisy.
            if (preg_match('/^\s*-?\s*uses:\s*(\S+)/', $line, $m) !== 1) {
                continue;
            }

            self::assertStringNotContainsString(
                'actions/checkout',
                $m[1],
                'Line ' . ($number + 1) . ' of ' . $workflow . ' checks the repository out. '
                . 'A checkout is only ever needed in order to write; Claude reads code through the '
                . 'GitHub MCP tools, which need no working copy.',
            );
        }
    }

    /**
     * Deny-by-default at the top of the file, so that a job added later
     * without its own `permissions:` block inherits nothing rather than
     * the repository default. The failure it prevents is silent: such a
     * job runs, works, and holds write access nobody granted on purpose.
     */
    #[DataProvider('everyIssueWorkflow')]
    public function testItStillDeniesEverythingAtTheWorkflowLevel(string $workflow): void
    {
        // Column zero, not merely somewhere: a nested `permissions: {}`
        // inside a job denies that job and says nothing about the file's
        // default, which is the whole point of this assertion. Trimming
        // before comparing — as this test first did — accepted the wrong
        // one as the right one.
        $atTopLevel = array_filter(
            $this->lines($workflow),
            static fn (string $line): bool => preg_match('/^permissions:\s*\{\s*\}\s*$/', $line) === 1,
        );

        self::assertCount(
            1,
            $atTopLevel,
            $workflow . ' must carry exactly one `permissions: {}` at column zero. Without it, a '
            . 'job that forgets its own `permissions:` block inherits the repository default — which '
            . 'is how a workflow ends up with write access nobody granted it on purpose.',
        );
    }

    /**
     * Named for what it can actually check. A 40-character hex object SHA
     * is immutable whether it names a commit or an annotated tag object,
     * and telling those apart means resolving the object against the
     * remote — which a unit test does not get to do. What it does check is
     * that no reference is a movable ref, which is the property that
     * matters: these jobs hold a Claude subscription token, so code
     * arriving through a moved `v1` would run with it.
     */
    #[DataProvider('issueWorkflows')]
    public function testEveryActionReferenceIsPinnedToAnImmutableObject(string $workflow): void
    {
        $references = 0;

        foreach ($this->lines($workflow) as $number => $line) {
            if (!str_contains($line, 'anthropics/claude-code-action@')) {
                continue;
            }

            ++$references;

            // Asserted per reference rather than accumulated into one
            // flag: a later pinned line used to overwrite an earlier
            // unpinned one, so a second, movable reference passed.
            self::assertSame(
                1,
                preg_match('/anthropics\/claude-code-action@[0-9a-f]{40}(\s|$)/', $line),
                'Line ' . ($number + 1) . ' of ' . $workflow . ' does not pin '
                . 'anthropics/claude-code-action to a 40-character object SHA, the convention '
                . 'ci.yml already follows.',
            );
        }

        self::assertGreaterThan(
            0,
            $references,
            $workflow . ' no longer references anthropics/claude-code-action at all — this test '
            . 'would otherwise pass over nothing.',
        );
    }

    /**
     * Neither workflow has a checkout, so neither `opens` its skill — each
     * asks Claude to fetch the file from `main` through the GitHub tools.
     * That indirection has a failure mode nothing else covers: rename or
     * move the file and the fetch returns nothing, while the job still
     * runs, still authenticates, still has `issues: write`, and still
     * ends `success`. Claude would triage with no method at all — and
     * since IT-03 that method is what decides whether an issue gets
     * CLOSED, and with which reason.
     *
     * A green run proving nothing is the failure this repository keeps
     * meeting (docs/quality-pipeline.md, last section), so the pairing is
     * asserted here: every skill file a prompt names must exist.
     */
    #[DataProvider('issueWorkflows')]
    public function testEverySkillTheWorkflowNamesExists(string $workflow): void
    {
        $repoRoot = dirname(__DIR__, 2);
        $referenced = [];

        // The PROMPT only, never the whole file. Those headers discuss
        // the skill by name, so scanning every line — as this first did —
        // would keep passing after the path was deleted from the prompt,
        // reporting success over a workflow that no longer loads
        // anything. A check with that hole is worse than no check: it
        // states a guarantee it is not making.
        foreach ($this->promptLines($workflow) as $line) {
            if (preg_match_all('/(\.claude\/skills\/[A-Za-z0-9_\-\/]+\.md)/', $line, $matches) < 1) {
                continue;
            }

            foreach ($matches[1] as $path) {
                $referenced[$path] = true;
            }
        }

        self::assertNotEmpty(
            $referenced,
            $workflow . "'s prompt no longer names a skill file. Either it stopped pointing at one "
            . '— in which case the triage runs with no method, including no rule about closing — or the '
            . 'reference changed shape and this test is now checking nothing.',
        );

        foreach (array_keys($referenced) as $path) {
            self::assertFileExists(
                $repoRoot . '/' . $path,
                $workflow . ' tells Claude to fetch ' . $path . ', which does not exist. The job '
                . 'would still run, still succeed, and triage with no method — including the '
                . 'decision to close an issue.',
            );
        }
    }

    /**
     * Both jobs spend model time on public input, so both must have a
     * ceiling on it. `timeout-minutes` bounds the wall clock and
     * `--max-turns` bounds the work; a job missing either can be made to
     * run until GitHub's own six-hour limit by a sufficiently confusing
     * issue, and it would report success afterwards.
     */
    #[DataProvider('issueWorkflows')]
    public function testItBoundsBothTheClockAndTheWork(string $workflow): void
    {
        $lines = $this->lines($workflow);

        self::assertNotEmpty(
            array_filter(
                $lines,
                static fn (string $line): bool => preg_match('/^\s+timeout-minutes:\s*\d+\s*$/', $line) === 1,
            ),
            $workflow . ' declares no `timeout-minutes`. Without one the job inherits GitHub\'s '
            . 'six-hour default, and a confusing issue can spend six hours of the subscription.',
        );

        // The shared argument entry, never a comment mentioning it. Both
        // files explain --max-turns in prose above the entry that passes
        // it, so `str_contains` over every line — as this first did —
        // kept passing after the flag was deleted from the argument,
        // which is the exact mutation it exists to catch.
        $arguments = $this->agentArguments($workflow);

        self::assertSame(
            1,
            preg_match('/--max-turns\s+\d+/', $arguments),
            $workflow . ' passes no `--max-turns` in its agent arguments. The timeout bounds the '
            . 'clock; only this bounds the work, and the two are not substitutes.',
        );

        $this->assertBothAttemptsShareTheArguments($workflow);
    }

    /**
     * Both invocations are given that one entry rather than a copy of it.
     *
     * This is what lets every assertion here read a single string and
     * still be true of the retry — the attempt nobody re-reads, because
     * it only runs when something has already gone wrong. A retry given
     * its own inline arguments could be handed a wider tool list, a
     * bigger turn budget or no schema at all, and nothing would say so.
     */
    private function assertBothAttemptsShareTheArguments(string $workflow): void
    {
        $lines = $this->agentArgumentLines($workflow);

        self::assertCount(
            2,
            $lines,
            $workflow . ' passes ' . count($lines) . ' `claude_args:` input(s); one per agent step '
            . 'is two.',
        );

        foreach ($lines as $line) {
            self::assertSame(
                1,
                preg_match('/^\s+claude_args:\s*\$\{\{\s*env\.[A-Z][A-Z_]*_ARGS\s*\}\}/', $line),
                $workflow . ' writes agent arguments inline instead of referencing the job-level '
                . '`${{ env.…_ARGS }}` entry. Two copies drift, and the one that drifts is the '
                . 'retry — which is also the one that would quietly regain a write tool.',
            );
        }
    }

    /**
     * A run of either workflow that triaged nothing at all used to end
     * `success`, and that was the loudest signal anybody got.
     *
     * On 2026-09-05 four issues opened within nine minutes (#172–#175)
     * produced four green per-issue runs and four issues still carrying
     * `triage:pending`. #172 got its verdict comment and never got its
     * labels; the other three got neither, inside their turn budget, with
     * no timeout and no permission denial. The backlog scan — the safety
     * net for exactly that — then met the same failure on its own first
     * run: four candidates, one handled, 29 turns of a 180-turn budget,
     * `success`. `claude-code-action` exits 0 whenever the agent's turn
     * ends normally, and "ended normally having written nothing" is a
     * normal end, so neither job could tell the two apart and neither
     * could anybody reading the Actions tab.
     *
     * What tells them apart is GitHub's own state — the labels on the
     * issue, the size of the backlog — read back after the agent. Hence
     * the two properties asserted here for both workflows: a shell step
     * that asks GitHub what actually happened, and a way for the job to
     * fail when the answer is "nothing". What each one reads is asserted
     * per workflow below, because the two measure different things.
     *
     * This is the habit at the end of docs/quality-pipeline.md, applied
     * to the two workflows that most needed it: ask what a green result
     * would look like if the thing had not run at all. Delete these
     * checks and the answer goes back to "the same".
     */
    #[DataProvider('issueWorkflows')]
    public function testItChecksItsOwnOutcomeAndCanFailForIt(string $workflow): void
    {
        $scripts = $this->runScripts($workflow);

        self::assertNotEmpty(
            $scripts,
            $workflow . ' runs no shell script of its own. The agent step cannot report a triage '
            . 'that did not happen — it exits 0 on an agent that wrote nothing — so without a step '
            . 'that reads the outcome back, the job cannot fail for the one reason it exists.',
        );

        self::assertNotEmpty(
            array_filter($scripts, static fn (string $script): bool => str_contains($script, 'gh api')),
            $workflow . ' no longer asks GitHub what actually happened. Its own step outcomes cannot '
            . 'answer that question: they are `success` either way.',
        );

        self::assertNotEmpty(
            array_filter($scripts, static fn (string $script): bool => str_contains($script, 'exit 1')),
            $workflow . ' checks its outcome and does nothing with the answer. A job that knows the '
            . 'reporter was never answered and still reports success is the defect this check was '
            . 'added for, one step further along.',
        );
    }

    /**
     * What the per-issue job reads back, and why both halves of it.
     *
     * `triage:done` present is the agent saying it reached a verdict; the
     * ABSENCE of `triage:pending` is what stops the nightly scan triaging
     * the issue all over again. An issue carrying both is the
     * half-finished state #172 was left in — a careful, correct, published
     * verdict comment that every other part of this pipeline reads as an
     * issue nobody opened — and a check testing only the first half would
     * have called it triaged.
     *
     * Asserted as the expression that decides, never as the label names
     * somewhere in the file. An earlier version searched the scripts for
     * the two names and passed a mutation that gutted the predicate but
     * left `triage:pending` in an error message: the exact hole the header
     * of promptLines() describes, met again three tests later.
     */
    public function testThePerIssueTriageReadsBothHalvesOfTheVerdictBack(): void
    {
        // The scripts that read the labels back to decide whether a
        // VERDICT landed — which is what `landed=` picks out. The same
        // workflow reads labels for a different question too: the step
        // that sends an answered `bug:needs-info` issue back to
        // `triage:pending` checks its own reset the same careful way, and
        // its predicate is deliberately the mirror image of this one.
        // Demanding the verdict predicate of that step would be demanding
        // that it assert the state it exists to undo.
        $checks = array_filter(
            $this->runScripts(self::TRIAGE),
            static fn (string $script): bool => str_contains($script, '/labels')
                && str_contains($script, 'landed='),
        );

        self::assertNotEmpty(
            $checks,
            self::TRIAGE . ' no longer reads the issue\'s labels back from GitHub. Nothing else in '
            . 'this pipeline can distinguish an issue that was triaged from one the agent silently '
            . 'gave up on.',
        );

        foreach ($checks as $script) {
            foreach (['index("triage:done") != null', 'index("triage:pending") == null'] as $half) {
                self::assertStringContainsString(
                    $half,
                    $script,
                    self::TRIAGE . ' reads the labels back but no longer tests `' . $half . '`. '
                    . 'Both halves are the verdict, and a check missing either one reports an '
                    . 'untriaged issue as triaged — which is the failure it was added to catch.',
                );
            }
        }
    }

    /**
     * The half of "ask the reporter a question" that was missing until
     * issue #176: reading the answer.
     *
     * The triage's own `bug:needs-info` verdict used to be a dead end.
     * Nothing here listened to `issue_comment`, and the nightly scan
     * skips `triage:done` by design — the label the question is filed
     * under — so a reporter who answered was answering nobody, whatever
     * they wrote.
     *
     * Every clause of the guard is asserted because every one of them is
     * load-bearing, and the one that matters most is the bot exclusion:
     * the verdict this job posts is itself a comment, so without it a
     * `bug:needs-info` verdict wakes the job that wrote it, forever.
     */
    public function testAnAnsweredNeedsInfoIssueIsTriagedAgain(): void
    {
        $file = implode("\n", $this->lines(self::TRIAGE));

        self::assertSame(
            1,
            preg_match('/^  issue_comment:\n    types: \[created\]$/m', $file),
            self::TRIAGE . ' no longer triggers on `issue_comment: [created]`. A reporter answering '
            . 'the one question this pipeline is allowed to ask then reaches nothing at all, which '
            . 'is what issue #176 was: the verdict says `bug:needs-info` and the issue never moves '
            . 'again.',
        );

        $guard = $this->jobCondition(self::TRIAGE);

        self::assertNotNull(
            $guard,
            self::TRIAGE . ' has no job-level `if:`. With the comment trigger and no guard, every '
            . 'comment on every issue — and on every pull request — spends a triage.',
        );

        $clauses = [
            "github.event.comment.user.type != 'Bot'"
                => 'THE LOOP STOP: the verdict this job posts is itself a comment on the issue, so '
                . 'without this a `bug:needs-info` verdict wakes the job that wrote it, forever',
            'github.event.comment.user.id == github.event.issue.user.id'
                => 'the comment must come from the person who was ASKED; without it any passer-by '
                . "with a GitHub account can strip the verdict labels off somebody else's report and "
                . 'spend a triage doing it, as often as they care to type',
            "github.event.comment.author_association == 'OWNER'"
                => "the maintainer answering on somebody else's report is the other legitimate case, "
                . 'and it is recognised as the repository OWNER and nothing weaker — '
                . '`author_association` is a relationship and not a permission, so `MEMBER` and '
                . '`COLLABORATOR` would admit the Read and Triage roles of an organisation-owned '
                . 'repository, which hold no write access at all',
            "github.event.issue.state == 'open'"
                => 'a CLOSED issue is never re-triaged, whatever it carries: closed by a merged fix '
                . 'it is work that is done, and closed by the maintainer after they read a '
                . '`bug:not-a-bug` it is a human decision this pipeline does not get to revisit',
            "contains(github.event.issue.labels.*.name, 'bug:needs-info')"
                => 'the question this pipeline asked has been answered',
            "contains(github.event.issue.labels.*.name, 'bug:not-a-bug')"
                => 'the push-back case: a reporter who comes back to say it still happens is the '
                . 'best evidence available that the reading of the code was wrong. Since that '
                . 'verdict stopped closing anything the push-back lands on a live thread, and '
                . 'without this clause their only recourse would be to file the same defect a '
                . 'second time (issue #181)',
            '!github.event.issue.pull_request'
                => '`issue_comment` fires on pull requests too, and a review conversation is not a '
                . 'report',
        ];

        foreach ($clauses as $clause => $why) {
            self::assertStringContainsString(
                $clause,
                $guard,
                self::TRIAGE . ' no longer guards the comment trigger with `' . $clause . '` — '
                . $why . '.',
            );
        }
    }

    /**
     * A comment must never cancel the triage it arrives during.
     *
     * Both triggers share one concurrency group — per issue, which is
     * right — and while that group cancelled in progress, a comment on an
     * issue being triaged started a second run that killed the first and
     * was then skipped by the job's own guard, because the issue did not
     * carry `bug:needs-info` yet.
     *
     * Issue #181, 2026-09-06: opened at 07:16:09, the reporter added a
     * clarification at 07:19:30, the triage died at 07:19:50 having
     * written nothing. A cancelled run is not a failed one, so nothing
     * went red — the reporter's own follow-up silently killed the answer
     * they were waiting for, which is the exact class of silence this
     * whole file exists to refuse.
     *
     * Queuing is the fix, and it also orders the two correctly: the
     * comment run waits, and if the verdict is `bug:needs-info` it
     * re-triages on that comment.
     */
    public function testACommentNeverCancelsTheTriageItArrivesDuring(): void
    {
        $file = implode("\n", $this->lines(self::TRIAGE));

        self::assertSame(
            1,
            preg_match('/^\s+cancel-in-progress:\s*false\s*$/m', $file),
            self::TRIAGE . ' cancels a run in progress again. Its two triggers share one '
            . 'concurrency group, so that setting lets a comment on an issue kill the triage of '
            . 'that same issue — and the comment run is then skipped by the guard, leaving the '
            . 'report with no verdict, no comment and no red run. That is issue #181, and it is '
            . 'invisible: a cancelled run reports neither failure nor success.',
        );

        self::assertSame(
            1,
            preg_match('/^\s+group:\s*issue-triage-\$\{\{\s*github\.event\.issue\.number\s*\}\}\s*$/m', $file),
            self::TRIAGE . ' no longer scopes its concurrency group to the issue number. One group '
            . 'for the whole workflow serialises unrelated issues: two opened in the same minute '
            . 'wait for each other, and with cancellation off the wait is real.',
        );
    }

    /**
     * And the state change that must happen BEFORE the agent, not after.
     *
     * `triage:done` on the issue is what the two verification steps read
     * as "a verdict landed". On a re-triage it is already there from the
     * first pass, so a run that wrote nothing at all would verify as a
     * success — the precise failure mode this whole file exists to refuse.
     * Sending the issue back to `triage:pending` first is what makes the
     * check mean something again, and it is also what hands the issue to
     * the nightly scan if both attempts here fail.
     */
    public function testAnAnsweredIssueIsSentBackToPendingBeforeTheAgentRuns(): void
    {
        $writes = array_filter(
            $this->runScripts(self::TRIAGE),
            static fn (string $script): bool => str_contains($script, "labels[]=triage:pending"),
        );

        self::assertNotEmpty(
            $writes,
            self::TRIAGE . ' never puts `triage:pending` back on an issue it re-triages. The '
            . 'verification steps then read the `triage:done` left by the FIRST pass and call a run '
            . 'that wrote nothing a success — and nothing hands the issue to the nightly scan when '
            . 'this job fails.',
        );

        foreach ($writes as $script) {
            foreach (['triage:done', 'bug:needs-info'] as $stale) {
                self::assertStringContainsString(
                    $stale,
                    $script,
                    self::TRIAGE . ' puts `triage:pending` back but never removes `' . $stale . '`. '
                    . 'An issue carrying `triage:pending` and `triage:done` at once is the '
                    . 'half-finished state the verification steps cannot read, and `bug:needs-info` '
                    . 'left behind says the reporter still owes an answer they have already given.',
                );
            }
        }

        // And it must READ ITS OWN RESULT. `gh api -X DELETE` on a label
        // that is not there is a 404 — which is a fine outcome for "make
        // sure it is gone" and the reason the call may fail at all — but
        // an expired token, a secondary rate limit and a dropped
        // connection fail identically. Tolerating the first three means
        // running the agent against an issue that still says
        // `bug:needs-info`, and the next comment starts the whole thing
        // over. The calls are not the outcome; the labels are.
        foreach ($writes as $script) {
            self::assertStringContainsString(
                'index("triage:pending") != null',
                $script,
                self::TRIAGE . ' resets the labels without reading them back. Every call in that '
                . 'step can report success while the issue ends up in the wrong state, which is the '
                . 'exact failure this workflow was rewritten to stop reporting as green.',
            );

            self::assertStringContainsString(
                'exit 1',
                $script,
                self::TRIAGE . ' reads the reset back but cannot fail on it. A check that only '
                . 'prints is a check the agent runs straight past, against a state nothing has '
                . 'established.',
            );
        }

        // AND IT REOPENS. `bug:not-a-bug` is the one verdict that closes
        // a report, and a comment from its reporter is the pushback that
        // says it was wrong — so the reset has to undo the close as well
        // as the labels. Relabelling a still-closed issue would leave the
        // agent triaging something nobody can see in the list, and would
        // answer the reporter on a report that still reads as settled.
        foreach ($writes as $script) {
            self::assertStringContainsString(
                '-X PATCH -f state=open',
                $script,
                self::TRIAGE . ' sends an issue back to triage without reopening it. A comment on '
                . 'an issue closed as `bug:not-a-bug` is its reporter saying the verdict was '
                . 'wrong; leaving it closed means the only recourse against a wrong close is still '
                . 'to file the same defect twice.',
            );

            self::assertStringContainsString(
                'bug:not-a-bug',
                $script,
                self::TRIAGE . ' reopens the issue but leaves `bug:not-a-bug` on it. The verdict '
                . 'the reporter is contradicting would stay as the issue\'s state while it goes '
                . 'back through triage.',
            );
        }

        $lines = $this->lines(self::TRIAGE);
        $flip = $this->firstLineMatching($lines, '/labels\[\]=triage:pending/');
        $agent = $this->firstLineMatching($lines, '/uses:\s*anthropics\/claude-code-action/');

        self::assertNotNull($flip, 'The label reset disappeared between two assertions.');
        self::assertNotNull($agent, self::TRIAGE . ' no longer runs the agent at all.');
        self::assertLessThan(
            $agent,
            $flip,
            self::TRIAGE . ' resets the labels AFTER the agent has run. The reset exists so the '
            . 'verification steps can tell a verdict that landed from one that did not; done '
            . 'afterwards it erases the very thing they read.',
        );
    }

    /**
     * What the backlog scan reads back, which cannot be "the backlog is
     * empty": the cap is five a night by design, so a backlog of two
     * hundred leaves a hundred and ninety-five behind and that is a
     * COMPLETE run. The only honest measure is what the run cleared
     * against what it selected, which is why the candidates are counted
     * before the agent as well as after.
     *
     * Two details in that counting are load-bearing, and both fail
     * silently when wrong:
     *
     * `/issues` returns PULL REQUESTS as well as issues. They carry no
     * triage label, so without `.pull_request == null` every open pull
     * request counts as an untriaged issue — the job would then demand the
     * agent triage things that are not issues and fail every night for it.
     *
     * The cutoff is captured ONCE, before the agent, and reused after. It
     * has to be: candidates exclude issues opened in the last hour, so an
     * issue fifty-nine minutes old when the run starts is sixty-five
     * minutes old when it ends. Recomputing "an hour ago" afterwards would
     * let that issue join the set mid-run and read as work the agent
     * failed to do — a red run for an issue that was never selected.
     */
    public function testTheBacklogScanMeasuresItselfAgainstWhatItSelected(): void
    {
        $scripts = $this->runScripts(self::BACKLOG_SCAN);

        // The step that counts BEFORE the agent, bound to its id rather
        // than to a count of scripts that mention a label. Counting was
        // not enough: deleting this step left the two later counts in
        // place, so `>= 2` still held while every output it feeds —
        // `cutoff`, `candidates`, `expected` — became the empty string.
        $before = array_filter(
            $this->stepBlocks(self::BACKLOG_SCAN),
            static fn (string $step): bool => preg_match('/^\s+id:\s*before\s*$/m', $step) === 1,
        );

        self::assertCount(
            1,
            $before,
            self::BACKLOG_SCAN . ' has no single step with `id: before`. The backlog has to be '
            . 'counted before the agent as well as after: the cap is five a night, so "issues '
            . 'remain" is the normal outcome and only the difference says whether the run did what '
            . 'it selected.',
        );

        // The WRITE to `$GITHUB_OUTPUT`, not the name appearing anywhere
        // in the script. Every one of these is also a shell variable in
        // that same step (`cutoff="$(date …)"`), so a substring match
        // found the assignment and passed while the output it publishes
        // had been deleted.
        foreach (['cutoff', 'candidates', 'expected'] as $output) {
            self::assertSame(
                1,
                preg_match('/^\s*echo\s+"' . $output . '=.*GITHUB_OUTPUT/m', (string) reset($before)),
                self::BACKLOG_SCAN . ' no longer publishes `' . $output . '` to $GITHUB_OUTPUT from '
                . 'its `before` step. Every later step reads it through `steps.before.outputs`, and '
                . 'a missing output is the empty string in GitHub Actions, not an error — so the '
                . 'arithmetic that decides the job\'s verdict would silently be done against '
                . 'nothing.',
            );
        }

        // ONE predicate, in the job's `env:`, used by all three counts.
        // The verdict is `candidates - remaining`, and that subtraction
        // is only meaningful while all three select the same population:
        // edit the label rule in two copies of three and the job compares
        // different populations, reports a wrong verdict, and reports it
        // with no error at all. A review pointed out that the earlier
        // shape — the same filter written out in each step — was one
        // careless edit away from exactly that.
        $filter = implode("\n", $this->blockScalar(self::BACKLOG_SCAN, 'CANDIDATE_FILTER') ?? []);

        self::assertNotSame(
            '',
            trim($filter),
            self::BACKLOG_SCAN . ' has no `CANDIDATE_FILTER:` block. The three counts that decide '
            . 'this job\'s verdict have to select the same population, and a job-level `env:` entry '
            . 'is the only shape in which they cannot drift apart.',
        );

        self::assertStringContainsString(
            '.pull_request == null',
            $filter,
            self::BACKLOG_SCAN . ' counts untriaged issues without excluding pull requests. '
            . 'GitHub\'s `/issues` endpoint returns both, and a pull request carries no triage '
            . 'label — so every open one counts as an untriaged issue and the job fails every '
            . 'night demanding the agent triage things that are not issues.',
        );

        self::assertStringContainsString(
            'env.CUTOFF',
            $filter,
            self::BACKLOG_SCAN . "'s candidate filter no longer reads the cutoff from the step's "
            . 'environment. Interpolating it into the filter instead makes the cutoff a second '
            . 'thing to keep in step with this one, which is what defining the filter once was for.',
        );

        self::assertStringContainsString(
            'index("triage:pending")',
            $filter,
            self::BACKLOG_SCAN . "'s candidate filter no longer selects on `triage:pending`. That "
            . 'label is what an untriaged issue carries; without it the counts measure something '
            . 'else and the subtraction between them means nothing.',
        );

        // NO run script may spell the predicate out. That is the
        // invariant keeping the three counts identical, and it is
        // asserted over the scripts rather than by counting occurrences
        // in the file: a copy written inside a shell string carries
        // escaped quotes, which a literal count misses — as the first
        // version of this assertion did.
        //
        // Shell COMMENTS are stripped first. The steps explain in prose
        // that a failed run leaves the issues carrying `triage:pending`,
        // and an assertion that fired on the sentence explaining the rule
        // would be deleted for being noisy — which is how this file loses
        // an audit. The same reasoning as testItNeverChecksThe\
        // RepositoryOut() matching `uses:` lines rather than prose.
        foreach ($scripts as $script) {
            $code = implode("\n", array_filter(
                explode("\n", $script),
                static fn (string $line): bool => preg_match('/^\s*#/', $line) !== 1,
            ));

            // The PREDICATE, not the label name. The bare name was the
            // proxy until the apply step started writing labels itself:
            // it removes `triage:pending` from each issue it answers and
            // says so in an error message, both of which are the job
            // doing its work rather than a second copy of the selection
            // rule. `index("triage:pending")` is what a drifting copy of
            // that rule actually contains.
            self::assertStringNotContainsString(
                'index("triage:pending")',
                $code,
                self::BACKLOG_SCAN . ' spells the candidate predicate out inside a step instead of '
                . 'reading `${CANDIDATE_FILTER}`. A second copy is free to drift from the first, '
                . 'and the job would then subtract one population from another and call the answer '
                . 'a verdict — with no error anywhere.',
            );
        }

        $counts = array_filter(
            $scripts,
            static fn (string $script): bool => str_contains($script, 'CANDIDATE_FILTER'),
        );

        self::assertGreaterThanOrEqual(
            2,
            count($counts),
            self::BACKLOG_SCAN . ' counts the backlog fewer than twice — before the agent and '
            . 'after it are both needed, since only the difference is meaningful.',
        );

        // The cutoff captured BEFORE the agent, passed to the steps that
        // count after it. Recomputing "an hour ago" afterwards moves the
        // one-hour boundary mid-run: an issue that was fifty-nine minutes
        // old at the start joins the candidate set at the end, and the
        // job goes red over an issue it never selected.
        self::assertNotEmpty(
            array_filter(
                $this->lines(self::BACKLOG_SCAN),
                static fn (string $line): bool =>
                    preg_match('/^\s+CUTOFF:\s*\$\{\{\s*steps\.before\.outputs\.cutoff\s*\}\}\s*$/', $line) === 1,
            ),
            self::BACKLOG_SCAN . ' no longer reuses the cutoff captured before the agent ran, so '
            . 'the count that decides the verdict can include an issue the run never selected.',
        );

        self::assertNotEmpty(
            array_filter($scripts, static fn (string $script): bool => str_contains($script, 'EXPECTED')),
            self::BACKLOG_SCAN . ' no longer compares what it cleared against what it selected. '
            . 'Comparing against an empty backlog instead would fail every run on a repository with '
            . 'more than five untriaged issues, which is the state the cap exists to produce.',
        );
    }

    /**
     * Verifying alone would turn a silent failure into a red run, which is
     * better and still leaves the reporter unanswered. The retry is what
     * fixes the issue rather than merely reporting it, and every failure
     * observed so far would have been fixed by one: whatever ends an
     * attempt early is transient and short.
     *
     * A second attempt is only safe because the prompt re-checks for an
     * existing verdict immediately before it writes — see
     * testThePromptCanBeRunTwiceOnTheSameIssue(). Those two assertions
     * hold each other up: drop the re-check and this retry starts posting
     * a second verdict on somebody's report.
     */
    #[DataProvider('issueWorkflows')]
    public function testItTriesAgainBeforeGivingUp(string $workflow): void
    {
        $attempts = array_filter(
            $this->lines($workflow),
            static fn (string $line): bool =>
                preg_match('/^\s+uses:\s*anthropics\/claude-code-action@/', $line) === 1,
        );

        self::assertCount(
            2,
            $attempts,
            $workflow . ' invokes the agent ' . count($attempts) . ' time(s); it must be twice — '
            . 'an attempt and one retry. With a single attempt the workflow can report that an issue '
            . 'went untriaged but can do nothing about it, and the reporter waits for the nightly '
            . 'backlog scan instead of minutes.',
        );

        // The retry is CONDITIONAL, and on the check rather than on
        // anything the action reports about itself: the action's own
        // outcome is `success` on an agent that wrote nothing, which is
        // precisely the case that needs retrying. An unconditional retry
        // would also pay for a second full triage of every issue the
        // first attempt got right.
        $lines = $this->lines($workflow);

        self::assertNotEmpty(
            array_filter(
                $lines,
                static fn (string $line): bool => preg_match('/^\s+id:\s*first_check\s*$/', $line) === 1,
            ),
            $workflow . ' has no step with `id: first_check`. Deleting the step that reads the '
            . 'labels back leaves the retry gated on an output nothing produces — which in GitHub '
            . 'Actions is an empty string, not an error, so every run would retry and the job would '
            . 'never fail for an untriaged issue.',
        );

        // Each gate is bound to the STEP IT GUARDS, never counted. The
        // workflow carries three such lines — the wait, the retry, the
        // final check — so an assertion that merely counted two of them
        // survived deleting the one that matters: the retry's. Ungated,
        // the retry runs on every issue, and the suite stayed green while
        // it did. A review found exactly that hole in the first version
        // of this test, which is this file's own subject one level up —
        // an audit stating a guarantee it is not making.
        $steps = $this->stepBlocks($workflow);
        $gate = '/^\s+if:\s*steps\.first_check\.outputs\.have_verdicts?\s*!=\s*.true./m';

        $retry = array_filter(
            $steps,
            static fn (string $step): bool => preg_match('/^\s+id:\s*second_attempt\s*$/m', $step) === 1,
        );

        self::assertCount(
            1,
            $retry,
            $workflow . ' has no single step with `id: second_attempt`. That id is how the '
            . 'retry is identified — here, and by the conditions that gate it on the check.',
        );

        self::assertSame(
            1,
            preg_match($gate, (string) reset($retry)),
            $workflow . ' does not gate the retry on '
            . '`steps.first_check.outputs.have_verdict(s)`. Ungated, it runs a second full triage '
            . 'of every issue, including every issue whose first attempt returned a perfectly good '
            . 'verdict — twice the model time, for nothing.',
        );

        // A step that can fail the job, found by what it does rather
        // than by what it is called. Without one, everything above can
        // end green having achieved nothing — which is the failure this
        // whole file was written after.
        //
        // The blanket rule this replaced — every failing step gated on
        // the retry's condition — described the pipeline as it was when
        // the AGENT did the writing and the only honest reason to go red
        // was "two attempts and still no verdict". Now the job writes,
        // and each of its steps fails on its own honest reason: the reset
        // could not put the labels back, no verdict came out of either
        // attempt, a verdict named an issue this run did not select, the
        // labels do not say what they should afterwards. Requiring those
        // to carry the retry's gate would be requiring them not to
        // report what they exist to check.
        $failures = array_filter(
            $steps,
            static fn (string $step): bool => str_contains($step, 'exit 1'),
        );

        self::assertNotEmpty(
            $failures,
            $workflow . ' has no step that can fail the job — see '
            . 'testItChecksItsOwnOutcomeAndCanFailForIt().',
        );
    }

    /**
     * The two attempts must be given the SAME instructions. An attempt
     * that retries with a different prompt is a different triage, and the
     * difference would stay invisible until the day the two disagreed
     * about whether an issue may be closed — the outcome
     * `.claude/skills/triage/SKILL.md` guards hardest.
     *
     * GitHub Actions supports no YAML anchors, so the prompt lives once
     * under the job's `env:` and both steps reference it. That is the only
     * shape in which the two cannot drift, which is why it is asserted
     * rather than left to whoever next edits one of the two steps. It is
     * also what lets promptLines() keep reading one prompt per workflow.
     */
    #[DataProvider('issueWorkflows')]
    public function testBothAttemptsAreGivenTheSamePrompt(string $workflow): void
    {
        $inputs = array_values(array_filter(
            $this->lines($workflow),
            static fn (string $line): bool => preg_match('/^\s+prompt:\s*\S/', $line) === 1,
        ));

        self::assertCount(
            2,
            $inputs,
            $workflow . ' passes ' . count($inputs) . ' `prompt:` input(s); one per agent step is '
            . 'two. A step given no prompt runs in mention mode and triages nothing at all.',
        );

        foreach ($inputs as $line) {
            self::assertSame(
                1,
                preg_match('/^\s+prompt:\s*\$\{\{\s*env\.[A-Z][A-Z_]*_PROMPT\s*\}\}\s*$/', $line),
                $workflow . ' writes a prompt inline on an agent step instead of referencing the '
                . 'job-level `${{ env.…_PROMPT }}` entry. Two inline copies drift, and the one that '
                . 'drifts is the retry — the attempt nobody reads, because it only runs when '
                . 'something has already gone wrong.',
            );
        }
    }

    /**
     * The prompt carries two clauses that the retry above depends on, and
     * neither is decoration.
     *
     * The re-check is what makes running the same prompt twice safe: the
     * second attempt looks at the issue as it is at that moment and, if a
     * verdict is already there, sets the missing labels instead of posting
     * a second one. Placed immediately before the write and nowhere
     * earlier — reaching a verdict takes minutes, and a comment landing
     * inside that window is exactly what it guards against. This is the
     * same reasoning issue-backlog-scan.yml's own prompt is built on.
     *
     * The other clause says the labels are not the optional half. #172 is
     * why it is spelled out: a perfectly good verdict comment, posted, and
     * `triage:pending` still on the issue — which reads to every other
     * part of this pipeline exactly like an issue nobody looked at.
     */
    public function testThePromptCanBeRunTwiceOnTheSameIssue(): void
    {
        $prompt = implode(' ', array_map('trim', $this->promptLines(self::TRIAGE)));

        // What makes a second attempt safe is no longer a clause in the
        // prompt but the shape of the run: an attempt RETURNS a verdict
        // and the job applies exactly one, so two successful attempts
        // still produce one comment. The prompt has to say so, because
        // an agent that believes it is expected to post would spend its
        // turn looking for a tool that is not there.
        self::assertSame(
            1,
            preg_match('/you do not write anything/i', $prompt),
            self::TRIAGE . "'s prompt no longer tells the agent that it writes nothing. It holds "
            . 'no tool that posts, labels or closes — that is what stops a hostile issue body '
            . 'reaching another issue — and an agent that does not know it will burn its turn '
            . 'hunting for one instead of returning the verdict.',
        );

        self::assertSame(
            1,
            preg_match('/failed triage/i', $prompt),
            self::TRIAGE . "'s prompt no longer tells the agent that a verdict comment without the "
            . 'labels is a failed triage. That is not a nicety: the labels are the state, and an '
            . 'issue left carrying `triage:pending` is picked up and triaged from scratch by the '
            . 'nightly scan, which pays for the same analysis twice and tells the reporter nothing.',
        );
    }

    /**
     * THE ONE FAILURE THAT CAUSED ALL THE OTHERS, and the assertion that
     * keeps it fixed.
     *
     * On 2026-09-05 a backlog scan with three issues waiting spawned
     * three `Agent` subagents — one per issue, told to research and report
     * back — called `ScheduleWakeup`, and ended its turn with: "No need to
     * schedule a wakeup — I'll be notified automatically when each
     * research agent completes."
     *
     * There is no later. These are one-shot runs: the turn ends, the
     * process exits, whatever the subagents found is discarded, and the
     * reporters get nothing. Sixteen turns of a three-hundred-turn budget,
     * `subtype: success`, `is_error: false`, zero permission denials, not
     * one write call — precisely the green, silent, unexplainable failure
     * this pipeline kept producing, and it stayed unexplainable until a
     * run kept its transcript. It is intermittent because it depends on
     * the model choosing to delegate, which is why two issues in three
     * went untriaged rather than all of them.
     *
     * `Bash`, `Write`, `Edit` and `NotebookEdit` are on the same deny list
     * for a different reason. Both workflows state that the agent holds no
     * shell and no file tools; that was FALSE while `--allowedTools`
     * alone was relied on — it is a permission allowlist, not the tool
     * surface, and the same transcript shows the agent running `date` and
     * `ls /home/runner/work/…`. Denying them makes the sentence true, on
     * jobs whose input is written by the public.
     */
    #[DataProvider('issueWorkflows')]
    public function testItDeniesTheToolsThatAssumeALater(string $workflow): void
    {
        $arguments = $this->agentArguments($workflow);

        // Read from the one shared entry, which
        // assertBothAttemptsShareTheArguments() proves is what both
        // invocations are actually given — a retry left free to delegate
        // is a retry that reproduces the very failure this repairs.
        {
            self::assertSame(
                1,
                preg_match('/--disallowedTools\s+"([^"]*)"/', $arguments, $denied),
                $workflow . ' passes no `--disallowedTools`. '
                . '`--allowedTools` does not restrict the tool surface — it is a permission '
                . 'allowlist — so without this the agent can still delegate the work to a subagent '
                . 'and end its turn waiting for a result that a one-shot run will never deliver.',
            );

            $listed = array_map('trim', explode(',', $denied[1]));

            // Agent/Task hand work to something that outlives this turn;
            // ScheduleWakeup is a promise to come back. All three are
            // coherent in an interactive session and silently fatal here.
            foreach (['Agent', 'Task', 'ScheduleWakeup'] as $tool) {
                self::assertContains(
                    $tool,
                    $listed,
                    $workflow . ' does not deny `' . $tool . '`. '
                    . 'It assumes a later that a one-shot run does not have: the turn ends, the '
                    . 'process exits, and anything not already written to GitHub is thrown away — '
                    . 'as a green run that triaged nothing demonstrated.',
                );
            }

            // The tools both files claim the agent does not hold. The
            // READ half of this list is the half that looks safe to omit
            // — "there is no checkout, so there is nothing to read" —
            // and that confuses an empty repository with an empty
            // filesystem. The runner still carries
            // `/home/runner/.claude/`, the action's `_temp` directory and
            // `/proc/self/environ`, which is where this job's tokens are;
            // and GitHub's secret masking covers the LOG, not an issue
            // comment the agent writes. On a job whose every input is
            // typed by a member of the public, that is the difference
            // between a hardening detail and a disclosure path.
            foreach (['Bash', 'Write', 'Edit', 'NotebookEdit'] as $tool) {
                self::assertContains(
                    $tool,
                    $listed,
                    $workflow . ' does not deny `' . $tool . '`. '
                    . 'Both workflows tell the reader the agent holds no shell and writes nothing, '
                    . 'and `--allowedTools` does not make that true — a transcript caught the agent '
                    . 'running `date` and `ls` on the runner. An untrue security comment is worse '
                    . 'than none: it is the one somebody relies on. The shell is also the obvious '
                    . 'way around every path rule the extract relies on.',
                );
            }
        }
    }

    /**
     * THE SUPPORT TICKET EXTRACT, and the four boundaries that replaced
     * the sentence "the agent holds no file tools".
     * Since ARCHITECTURE.md §8.49sexies the agent may read an anonymised
     * copy of a support ticket's archive, unpacked on the runner before
     * it starts. `Read`, `Glob` and `Grep` are therefore ALLOWED — an
     * extract an agent cannot open is worth nothing — and what their
     * denial used to protect is protected instead by:
     *   1. path rules on the places a token can be read from — `/proc`,
     *      where the environment is, and the home and `_temp`
     *      directories where the action writes its own configuration;
     *   2. no network: `WebFetch` and `WebSearch` denied, so an agent that
     *      reads a log line written by a stranger has no way to send
     *      anything anywhere — its only exit is the JSON verdict;
     *   3. a gate on that exit: every comment passes
     *      scripts/triage-comment-gate.sh before it is posted;
     *   4. no transcript when an extract was read, and the extract
     *      removed from the runner in a step that always runs.
     * Each is asserted here because each is one line away from being
     * lost in silence — a path rule with a typo denies nothing and says
     * so nowhere, and `show_full_output: true` is exactly what that
     * input used to say.
     * The token is the fifth: it must appear in the `extract` step's
     * environment and in no other step's, since the agent step's
     * environment is what `/proc/self/environ` would show.
     */
    #[DataProvider('issueWorkflows')]
    public function testTheExtractIsReadableAndNothingThatHoldsATokenIs(string $workflow): void
    {
        $arguments = $this->agentArguments($workflow);

        self::assertSame(1, preg_match('/--allowedTools\s+"([^"]*)"/', $arguments, $allowed));
        $tools = array_map('trim', explode(',', $allowed[1]));

        foreach (['Read', 'Glob', 'Grep'] as $tool) {
            self::assertContains(
                $tool,
                $tools,
                $workflow . ' does not allow `' . $tool . '`. The support ticket extract is a '
                . 'directory on the runner, and an agent without file tools triages as if the '
                . 'reporter had never sent a ticket — while the workflow still fetched one.',
            );
        }

        self::assertSame(1, preg_match('/--disallowedTools\s+"([^"]*)"/', $arguments, $denied));
        $listed = array_map('trim', explode(',', $denied[1]));

        foreach (['WebFetch', 'WebSearch'] as $tool) {
            self::assertContains(
                $tool,
                $listed,
                $workflow . ' does not deny `' . $tool . '`. With file tools allowed, the network '
                . 'is the channel an injected log line would use to exfiltrate what the agent can '
                . 'read; denying it leaves the JSON verdict as the only exit, and that one is gated.',
            );
        }

        $rules = [
            'Read(//proc/**)',
            'Read(~/.claude/**)',
            'Read(//home/runner/.claude/**)',
            'Read(//home/runner/work/_temp/**)',
        ];

        foreach ($rules as $rule) {
            self::assertContains(
                $rule,
                $listed,
                $workflow . ' no longer denies `' . $rule . '`. That path is where a token can be '
                . 'read — the environment, or the configuration the action writes for its MCP '
                . 'servers — and `Read` is allowed now, so the path rule is the only thing between '
                . 'the agent and the credential.',
            );
        }

        // The token: in the extract step, and nowhere else.
        $steps = $this->stepBlocks($workflow);
        $holding = array_values(array_filter(
            $steps,
            static fn (string $step): bool => str_contains($step, 'secrets.SUPPORT_TRIAGE_TOKEN'),
        ));

        self::assertCount(
            1,
            $holding,
            $workflow . ' reads `secrets.SUPPORT_TRIAGE_TOKEN` in ' . count($holding) . ' step(s); '
            . 'exactly one — the step that fetches the extract — may hold it.',
        );
        self::assertSame(
            1,
            preg_match('/^\s+id:\s*extract\s*$/m', $holding[0]),
            $workflow . ' holds the triage token in a step other than `id: extract`. The agent '
            . 'step must never have it in its environment.',
        );
        self::assertStringNotContainsString(
            'anthropics/claude-code-action',
            $holding[0],
            $workflow . ' hands the triage token to the agent step.',
        );

        // The extract step runs BEFORE the agent, and the scripts it
        // runs come from `main` rather than from a checkout.
        $lines = $this->lines($workflow);
        $extract = $this->firstLineMatching($lines, '/^\s+id:\s*extract\s*$/');
        $agent = $this->firstLineMatching($lines, '/uses:\s*anthropics\/claude-code-action/');
        self::assertNotNull($extract, $workflow . ' has no step with `id: extract`.');
        self::assertNotNull($agent);
        self::assertLessThan($agent, $extract, $workflow . ' fetches the extract after the agent has run.');

        $fetch = $this->firstRunScriptContaining($workflow, 'contents/scripts/');
        foreach ([
            'support-triage-extract.sh',
            'triage-comment-gate.sh',
            'project-effort.sh',
            'triage-title.sh',
            'triage-dependencies.sh',
        ] as $script) {
            self::assertStringContainsString($script, $fetch, $workflow . ' no longer fetches scripts/' . $script . '.');
            self::assertFileExists(
                dirname(__DIR__, 2) . '/scripts/' . $script,
                $workflow . ' fetches scripts/' . $script . ' from main, and it does not exist.',
            );
        }

        // The gate stands in the step that posts.
        $apply = $this->firstRunScriptContaining($workflow, 'labels[]=triage:done');
        self::assertStringContainsString(
            'triage-comment-gate.sh',
            $apply,
            $workflow . ' posts the verdict comment without passing it through '
            . 'scripts/triage-comment-gate.sh. The skill file asks the agent not to quote an '
            . 'address; the gate is what refuses one.',
        );
        $gateAt = strpos($apply, 'triage-comment-gate.sh');
        $postAt = strpos($apply, '/comments');
        self::assertNotFalse($postAt);
        self::assertLessThan((int) $postAt, (int) $gateAt, $workflow . ' runs the gate after posting the comment.');

        // No transcript when an extract was read.
        $transcripts = array_values(array_filter(
            $lines,
            static fn (string $line): bool => preg_match('/^\s+show_full_output:/', $line) === 1,
        ));
        self::assertNotEmpty($transcripts, $workflow . ' keeps no transcript at all any more.');
        foreach ($transcripts as $line) {
            self::assertSame(
                1,
                preg_match('/show_full_output:\s*\$\{\{\s*steps\.extract\.outputs\.present\s*!=\s*.true.\s*\}\}/', $line),
                $workflow . ' prints the transcript unconditionally again: `' . trim($line) . '`. '
                . 'With an extract on disk the transcript is somebody\'s server logs, kept in a run '
                . 'log for ninety days.',
            );
        }

        // And the extract is removed, whatever happened.
        $cleanup = array_values(array_filter(
            $steps,
            static fn (string $step): bool => str_contains($step, 'rm -rf -- "${GITHUB_WORKSPACE}/support-extract"'),
        ));
        self::assertCount(1, $cleanup, $workflow . ' has no step removing the extract from the runner.');
        self::assertSame(
            1,
            preg_match('/^\s+if:\s*always\(\)\s*$/m', $cleanup[0]),
            $workflow . ' removes the extract only on success. A red run would leave it behind.',
        );
    }

    /**
     * THE ASSERTION THIS FILE'S SECOND GUARANTEE RESTS ON: the agent
     * holds no tool that writes.
     *
     * `issues: write` is repository-wide — GitHub has no issue-scoped
     * token — so while the agent held the GitHub write tools, nothing but
     * the prompt stopped a hostile issue body from talking it into
     * commenting on, relabelling or closing a DIFFERENT issue. A prompt
     * is an instruction, and an injected issue body competes with
     * instructions; "do not create, edit or delete anything else" was a
     * request, not a boundary.
     *
     * So the allowlist names read tools one by one, and this refuses the
     * two ways that silently comes undone: naming the whole `mcp__github`
     * server again (which grants whatever write tools the pinned image
     * happens to carry), and adding a write tool to the list by hand.
     *
     * The list of write verbs is deliberately about NAMES rather than a
     * fixed roster of tools. A tool this repository has never heard of,
     * called `mcp__github__create_…`, fails here on the commit that adds
     * it — which is the only moment anybody is thinking about it.
     */
    #[DataProvider('issueWorkflows')]
    public function testTheAgentHoldsNoToolThatWrites(string $workflow): void
    {
        $arguments = $this->agentArguments($workflow);

        self::assertSame(
            1,
            preg_match('/--allowedTools\s+"([^"]*)"/', $arguments, $allowed),
            $workflow . ' passes no `--allowedTools`. Without it the agent is offered whatever the '
            . 'pinned action image carries, which is the whole GitHub server — including every '
            . 'tool that writes.',
        );

        $tools = array_values(array_filter(array_map('trim', explode(',', $allowed[1]))));

        self::assertNotEmpty($tools, $workflow . ' allows no tools at all; it could not read an issue.');

        foreach ($tools as $tool) {
            self::assertNotSame(
                'mcp__github',
                $tool,
                $workflow . ' allows the whole `mcp__github` server again. That is a permission '
                . 'grant over every tool the server exposes, write tools included, and it is '
                . 'exactly what let an issue body reach an issue this run was never about. Name '
                . 'the read tools one by one, and re-check the names when the action SHA is bumped.',
            );

            foreach (['create', 'update', 'delete', 'add', 'write', 'merge', 'push', 'fork'] as $verb) {
                self::assertSame(
                    0,
                    preg_match('/(^|_)' . $verb . '(_|$)/', $tool),
                    $workflow . ' allows `' . $tool . '`, whose name says it writes. The agent '
                    . 'reads untrusted text from the public internet and the job token is '
                    . 'repository-wide: a tool that writes is a tool an issue body can aim at '
                    . 'another issue. The verdict comes back as data and this workflow does the '
                    . 'writing.',
                );
            }
        }
    }

    /**
     * THE OTHER HALF OF THE SAME TRADE, and the half nothing checked
     * until it failed on a live issue: the agent must be able to READ
     * the issue it is triaging.
     *
     * Naming read tools one by one fails closed, which is the point —
     * but "closed" includes the case where the list is a perfectly
     * safe list of names the server does not answer to. On 2026-09-06
     * the triage of #181 asked for `mcp__github__get_issue` and
     * `mcp__github__get_issue_comments` 48 times and was denied 48
     * times, because the allowlist named only `mcp__github__issue_read`
     * — the spelling this repository's own tooling uses, not the one
     * the pinned action's server exposes. The agent triaged a report
     * it had never read, spent its whole turn budget retrying the two
     * denied calls, overran the ceiling, and the run went red with no
     * verdict. Every test in this file passed on that commit.
     *
     * So the rule is the union, not the alternative: every spelling a
     * GitHub MCP image is known to use for reading an issue and its
     * comments is listed. Naming a tool the server does not have costs
     * nothing — the permission simply never comes up — while naming
     * none of the ones it does costs the reporter their answer.
     *
     * If a future image renames these again, this test does not know
     * it; nothing static can. What it does is make the list a decision
     * somebody has to change on purpose, with the incident above one
     * scroll away, rather than a name that quietly stopped meaning
     * anything.
     */
    #[DataProvider('issueWorkflows')]
    public function testTheAgentCanActuallyReadAnIssueAndItsComments(string $workflow): void
    {
        $arguments = $this->agentArguments($workflow);

        self::assertSame(
            1,
            preg_match('/--allowedTools\s+"([^"]*)"/', $arguments, $allowed),
            $workflow . ' passes no `--allowedTools`, so there is no list to read an issue with.',
        );

        $tools = array_values(array_filter(array_map('trim', explode(',', $allowed[1]))));

        $spellings = [
            'mcp__github__get_issue' => 'the issue body, as the pinned image spells it',
            'mcp__github__get_issue_comments' => 'the comment thread, as the pinned image spells it',
            'mcp__github__issue_read' => 'both, as a newer image spells it',
        ];

        foreach ($spellings as $tool => $what) {
            self::assertContains(
                $tool,
                $tools,
                $workflow . ' does not allow `' . $tool . '` — ' . $what . '. A triage agent that '
                . 'cannot read the report answers a report it never saw, and the symptom is a red '
                . 'run with no verdict rather than anything that names the missing tool. Every '
                . 'known spelling is listed on purpose: an unused name costs nothing, a missing '
                . 'one costs the reporter their answer.',
            );
        }
    }

    /**
     * A VERDICT REPLACES THE PREVIOUS ONE, and both workflows must say
     * so in the step that writes.
     *
     * The reset step strips the old `bug:*` labels when a comment
     * brings an issue back to triage, which covered the case anybody
     * was thinking about. It is skipped on the `issues:` path — and an
     * issue is re-triaged from there too, by being reopened. #181 came
     * out of that path carrying `bug:confirmed` AND `bug:not-a-bug`:
     * one of them was the answer, the other was the answer before the
     * reporter corrected it, and a maintainer reading the label list
     * learns nothing from the pair. The nightly scan meets the same
     * state from the other direction, since the issues it picks up are
     * the ones a per-issue run left labelled and unfinished.
     *
     * So the removal belongs beside the write, not beside the reset,
     * and this asserts it there: the apply step names all three `bug:*`
     * labels and deletes the ones the verdict is not.
     */
    #[DataProvider('issueWorkflows')]
    public function testAVerdictReplacesTheLabelsOfTheOneBeforeIt(string $workflow): void
    {
        $applied = $this->firstRunScriptContaining($workflow, 'labels[]=triage:done');

        foreach (['bug:confirmed', 'bug:not-a-bug', 'bug:needs-info'] as $label) {
            self::assertStringContainsString(
                "'" . $label . "'",
                $applied,
                $workflow . ' applies a verdict without naming `' . $label . '` among the labels '
                . 'a new verdict removes. An issue re-triaged after a first pass then carries two '
                . 'contradictory `bug:*` labels — which is what happened to #181 — and the label '
                . 'list stops being an answer to anything.',
            );
        }

        self::assertStringContainsString(
            'labels/${stale//:/%3A}',
            $applied,
            $workflow . ' names the stale labels but never builds the path that removes one. The '
            . 'colon has to be percent-encoded — GitHub reads an unencoded `bug:confirmed` as two '
            . 'path segments — and the removal has to happen in the step that writes the verdict, '
            . 'because the reset step that also strips them is skipped on the `issues:` path.',
        );

        self::assertStringContainsString(
            '-X DELETE',
            $applied,
            $workflow . ' builds the stale-label path without deleting anything with it.',
        );

        // AND THE RESULT IS READ BACK. Each of those deletions is
        // allowed to fail, because the ordinary reason one fails is
        // that the label was not there — which is only safe while
        // something afterwards looks at what the issue actually
        // carries. Without this, a DELETE that fails for a real reason
        // leaves the two contradictory labels in place and the run
        // still ends green.
        $verified = $this->firstRunScriptContaining($workflow, 'startswith("bug:")');

        self::assertStringContainsString(
            '/labels',
            $verified,
            $workflow . ' names the `bug:*` labels in a check that never asks GitHub what the '
            . 'issue carries. The removals above tolerate a failure; reading the result is what '
            . 'makes that tolerable.',
        );

        self::assertStringContainsString(
            '$expected',
            $verified,
            $workflow . ' reads the `bug:*` labels back but compares them against nothing. The '
            . 'predicate has to be the exact set the verdict called for — one label, or none for '
            . 'a feature request — or a leftover verdict passes as a triaged issue.',
        );
    }

    /**
     * And both workflows read with the same list.
     *
     * They do the same work on the same kind of input — one issue now,
     * five overnight — so a name that has to be added to one has to be
     * added to the other. The failure mode this refuses is the tidy one:
     * a live triage goes red, somebody fixes the list in the file that
     * went red, and the nightly scan keeps the broken list for as long
     * as nobody watches a scan run. That scan is the safety net for the
     * per-issue workflow; a safety net repaired second is not one.
     */
    public function testBothIssueWorkflowsReadWithTheSameToolList(): void
    {
        $lists = [];

        foreach ([self::TRIAGE, self::BACKLOG_SCAN] as $workflow) {
            self::assertSame(
                1,
                preg_match('/--allowedTools\s+"([^"]*)"/', $this->agentArguments($workflow), $allowed),
                $workflow . ' passes no `--allowedTools`.',
            );

            $tools = array_values(array_filter(array_map('trim', explode(',', $allowed[1]))));
            sort($tools);
            $lists[$workflow] = $tools;
        }

        $lists = array_values($lists);

        self::assertSame(
            $lists[0],
            $lists[1],
            'The two issue workflows allow different tools. They triage the same reports against '
            . 'the same code, so a read tool one of them needs is one the other needs too — and '
            . 'the backlog scan is what catches the issues the per-issue run failed on. Fix both '
            . 'lists in the same change.',
        );
    }

    /**
     * And the other half of that split: the verdict comes back as DATA,
     * against a schema, and the workflow applies it.
     *
     * `verdict` being an enum is not a nicety. It is what makes the label
     * unforgeable: the agent picks one of four values and a `case`
     * statement in the apply step maps that to the taxonomy
     * `scripts/sync-issue-labels.sh` owns, so no label the model spells —
     * invented, misspelt or argued for by an issue body — can reach an
     * issue. It is `.claude/skills/triage/SKILL.md` § "Never invent a
     * label" enforced rather than asked for.
     */
    #[DataProvider('issueWorkflows')]
    public function testTheVerdictComesBackAsDataAgainstASchema(string $workflow): void
    {
        foreach ($this->agentArgumentLines($workflow) as $line) {
            self::assertSame(
                1,
                preg_match('/--json-schema\s/', $line),
                $workflow . ' invokes the agent without `--json-schema`. That flag is the only '
                . 'channel out of an agent that holds no write tool: without it the run produces '
                . 'prose nothing can apply, and the reporter gets silence.',
            );
        }

        $schema = null;
        foreach ($this->lines($workflow) as $line) {
            if (preg_match("/^\s+[A-Z][A-Z_]*SCHEMA:\s*'(.*)'\s*$/", $line, $match) === 1) {
                $schema = $match[1];

                break;
            }
        }

        self::assertNotNull(
            $schema,
            $workflow . ' has no `…SCHEMA:` entry to pass to `--json-schema`.',
        );

        $decoded = json_decode((string) $schema, true);

        self::assertIsArray(
            $decoded,
            $workflow . "'s verdict schema is not valid JSON. The CLI exits with an error on an "
            . 'invalid schema, so every run of this workflow would fail — loudly, but on every '
            . 'issue.',
        );

        self::assertStringContainsString(
            '"enum"',
            (string) $schema,
            $workflow . "'s verdict schema no longer constrains the verdict to a fixed set. A free "
            . 'string there is a label name chosen by the model, which is the thing the apply '
            . "step's mapping exists to prevent.",
        );

        // All FOUR, and `feature-request` is the one it is tempting to
        // leave out. It is not a `bug:*` verdict, so it looks like a
        // detail — but both apply steps branch on it to write no `bug:*`
        // label at all, and a schema that dropped it would leave the
        // agent unable to reach the only verdict meaning "not a defect".
        // Every feature request would come back as a bug, and this test
        // would stay green: the fail-open shape the rest of this file
        // exists to refuse.
        foreach (['bug:confirmed', 'bug:not-a-bug', 'bug:needs-info', 'feature-request'] as $verdict) {
            self::assertStringContainsString(
                $verdict,
                (string) $schema,
                $workflow . "'s verdict schema no longer offers `" . $verdict . '`, one of the four '
                . 'verdicts this pipeline can apply — the three of '
                . '`.claude/skills/triage/SKILL.md` § 4 plus the feature request of § A feature '
                . 'request is not a bug. A verdict the schema cannot express is one the agent '
                . 'cannot reach.',
            );
        }

        // The mapping itself, in the shell rather than in the model. Both
        // workflows write `triage:done` from code; neither takes a label
        // name from the JSON.
        $apply = implode("\n", array_filter(
            $this->runScripts($workflow),
            static fn (string $script): bool => str_contains($script, 'labels[]=triage:done'),
        ));

        self::assertNotSame(
            '',
            $apply,
            $workflow . ' has no step that applies `triage:done` itself. Either the labels are '
            . 'back in the agent\'s hands, or nothing sets the state the rest of this pipeline '
            . 'reads.',
        );

        self::assertStringContainsString(
            'bug:confirmed|bug:not-a-bug|bug:needs-info',
            $apply,
            $workflow . ' no longer maps the verdict to a label in the shell. Taking the label '
            . 'name from the agent instead is how an invented label — or one an issue body asked '
            . 'for — gets applied.',
        );
    }

    /**
     * The report is the body PLUS the comments, and both prompts have to
     * say so.
     *
     * The bug form is a set of dropdowns — role, page, version, browser —
     * and a reporter who picks the wrong one corrects it in a comment
     * rather than editing the form. Issue #181 was filed with the role on
     * « Public (non connecté) » and corrected three minutes later to
     * superadmin: two different pages, two different `role_min`, two
     * different answers. An agent that reads the body alone analyses a
     * situation the reporter was never in, and answers with confidence.
     *
     * Asserted on both prompts because the failure is asymmetric and the
     * scan had it: reading the comments was written only into the
     * per-issue prompt, and the nightly job — which handles issues months
     * old, whose threads have had the most time to gather corrections —
     * mentioned comments only as untrusted input.
     */
    #[DataProvider('issueWorkflows')]
    public function testThePromptReadsTheCommentsAndNotOnlyTheBody(string $workflow): void
    {
        $prompt = implode(' ', array_map('trim', $this->promptLines($workflow)));

        self::assertSame(
            1,
            preg_match('/body AND its comments/i', $prompt),
            $workflow . "'s prompt no longer tells the agent to read the comments as well as the "
            . 'body. A reporter who picked the wrong role in the form corrects it underneath '
            . 'rather than editing the form, and a triage that reads the body alone answers a '
            . 'situation nobody was in — issue #181.',
        );

        self::assertSame(
            1,
            preg_match('/can CORRECT the form/i', $prompt),
            $workflow . "'s prompt no longer says that a comment can correct the form. Reading "
            . 'the comments is not enough on its own: the dropdown still says what it says, and '
            . 'the agent has to know which one wins.',
        );
    }

    /**
     * The cheap half of the fix above, in the prompt, so the deny list is
     * the backstop rather than the mechanism. A denied tool the model
     * still reaches for costs a turn and a confused plan; a model told
     * plainly that there is no later does not reach for it.
     */
    #[DataProvider('issueWorkflows')]
    public function testThePromptSaysThereIsNoLater(string $workflow): void
    {
        $prompt = implode(' ', array_map('trim', $this->promptLines($workflow)));

        self::assertSame(
            1,
            preg_match('/there is no later/i', $prompt),
            $workflow . "'s prompt no longer tells the agent that there is no later. It is a "
            . 'one-shot run: an agent that delegates and waits, or schedules a wake-up, ends its '
            . 'turn having written nothing — and the job reports success unless something else '
            . 'catches it.',
        );

        self::assertSame(
            1,
            preg_match('/do not schedule a wake-?up/i', $prompt),
            $workflow . "'s prompt no longer forbids scheduling a wake-up. That is the exact call "
            . 'a run made before ending its turn with three issues untriaged and a promise to come '
            . 'back.',
        );
    }

    /**
     * A `schedule:` trigger only ever runs from the DEFAULT BRANCH, so
     * nothing about this workflow can be exercised on a pull request
     * branch — pushing a change to it proves the YAML parses and nothing
     * else. `workflow_dispatch` is the only way to find out whether it
     * works, before or after it merges.
     *
     * Deleting it would leave a workflow that can only be tested by
     * waiting until 03:00 and reading the logs in the morning, which in
     * practice means it stops being tested.
     */
    public function testTheBacklogScanIsScheduledAndCanAlsoBeRunByHand(): void
    {
        $lines = $this->lines(self::BACKLOG_SCAN);

        self::assertNotEmpty(
            array_filter(
                $lines,
                static fn (string $line): bool => preg_match("/^\s+-\s*cron:\s*'\d*[1-9]\d* \d+ \* \* \*'\s*$/", $line) === 1,
            ),
            self::BACKLOG_SCAN . ' has no daily cron, or its cron fires at minute zero. GitHub defers '
            . 'and drops scheduled jobs under load, and load peaks at the top of the hour where every '
            . '`0 *` cron in the world fires at once — a dropped run here is a night of backlog nobody '
            . 'triages, and nothing reports it. Keep the minute non-zero.',
        );

        self::assertNotEmpty(
            array_filter(
                $lines,
                static fn (string $line): bool => preg_match('/^\s+workflow_dispatch:\s*$/', $line) === 1,
            ),
            self::BACKLOG_SCAN . ' has no `workflow_dispatch:`. A `schedule:` trigger only runs from '
            . 'the default branch, so without a manual trigger this workflow cannot be tested at all '
            . '— not on a branch, and not after merging except by waiting for 03:00.',
        );
    }

    /**
     * The cap is the difference between draining a backlog and waking two
     * hundred reporters at three in the morning with a comment each. It
     * lives in the prompt because the prompt is what the model reads, and
     * it is asserted here because a prompt is one edit away from losing
     * a sentence nobody misses.
     *
     * The wording is matched, not merely the number: a run cannot be
     * "capped at five" by mentioning five somewhere. If a rewrite makes
     * this fail, the right response is to re-read why the cap is there
     * and then update this test deliberately — not to loosen the regex.
     */
    public function testTheBacklogScanCapsWhatOneRunCanDo(): void
    {
        $prompt = implode("\n", $this->promptLines(self::BACKLOG_SCAN));

        self::assertSame(
            1,
            preg_match('/at most five/i', $prompt),
            self::BACKLOG_SCAN . "'s prompt no longer caps a run at five issues. Without the cap, the "
            . 'first run against a real backlog posts a comment on every untriaged issue at once — and '
            . 'spends the subscription doing it.',
        );

        self::assertSame(
            1,
            preg_match('/oldest first/i', $prompt),
            self::BACKLOG_SCAN . "'s prompt no longer says which five. Without an order, a capped scan "
            . 'can pick the same five every night and never reach the rest of the backlog.',
        );

        // AND THE CAP IS ENFORCED, not asked for. The prompt sentences
        // above are what makes the run sensible to the agent; these two
        // lines are what make it true. Selection moved out of the model
        // when the writes did: the shell takes the first five of an
        // ascending listing, and the apply step refuses every issue
        // outside that set, so a prompt the model misreads — or an issue
        // body arguing for a sixth — cannot widen the run.
        $selection = implode("\n", array_filter(
            $this->runScripts(self::BACKLOG_SCAN),
            static fn (string $script): bool => str_contains($script, 'selected='),
        ));

        self::assertStringContainsString(
            'head -n 5',
            $selection,
            self::BACKLOG_SCAN . ' no longer caps the SELECTION in the shell. The cap in the prompt '
            . 'is an instruction; this is the one the model cannot talk its way past.',
        );

        self::assertStringContainsString(
            'direction=asc',
            $selection,
            self::BACKLOG_SCAN . ' no longer lists candidates oldest first. "Oldest first" is then '
            . 'only a sentence in the prompt, and a capped scan that picks a different five every '
            . 'night never reaches the bottom of the backlog.',
        );
    }

    /**
     * The two workflows cannot share a lock: `issue-triage.yml` groups its
     * concurrency per issue number, this one groups per workflow, and
     * GitHub offers nothing that spans the two. So an issue opened while a
     * scan is running is `triage:pending` and looks untriaged to BOTH
     * agents, neither of which sees the other's comment until both have
     * posted one — and the reporter gets two verdicts on the same report.
     *
     * What closes the window is the prompt leaving brand-new issues to the
     * job that already has them. Deleting that one clause reopens it, and
     * nothing else in this repository would notice: the race needs an
     * issue opened inside a particular twenty-minute window at three in
     * the morning, so it would show up as an occasional inexplicable
     * double comment long after the change that caused it.
     */
    public function testTheBacklogScanStandsClearOfThePerIssueWorkflow(): void
    {
        $prompt = implode(' ', array_map('trim', $this->promptLines(self::BACKLOG_SCAN)));

        self::assertSame(
            1,
            preg_match('/opened more than one hour ago/i', $prompt),
            self::BACKLOG_SCAN . "'s prompt no longer excludes issues opened in the last hour. "
            . 'issue-triage.yml is triaging those already, and the two jobs hold no lock in common, '
            . 'so both can decide an issue is untriaged and both can post a verdict on it.',
        );

        // The floor covers the ordinary overlap. It does not cover a
        // reopened issue, which fires the per-issue workflow on an issue
        // of any age, nor that workflow running late. What covers those is
        // WHERE the verdict check sits: triage takes minutes, so a check
        // performed before that work looks correct and covers nothing.
        // The floor covers the ordinary overlap. What covers the rest —
        // a reopened issue, which fires the per-issue workflow on an
        // issue of any age, or that workflow running late — is that the
        // scan can only ever write to the issues it selected BEFORE the
        // agent started. It used to be a re-check the prompt asked the
        // agent to perform immediately before writing; it is now a
        // membership test in the step that does the writing, which is
        // the same guard moved somewhere an issue body cannot argue
        // with it.
        $apply = implode("\n", array_filter(
            $this->runScripts(self::BACKLOG_SCAN),
            static fn (string $script): bool => str_contains($script, 'SELECTED'),
        ));

        self::assertStringContainsString(
            ',${SELECTED},',
            $apply,
            self::BACKLOG_SCAN . ' no longer checks each verdict against the issues this run '
            . 'selected. Without it the scan writes wherever the agent says, which is wherever an '
            . 'issue body can talk the agent into — and the commas on both ends are what stop `12` '
            . 'matching inside `112`.',
        );
    }

    /**
     * The scan's own half-finished failure, in the prompt rather than in
     * the job. On its first run it selected four candidates, triaged one,
     * and ended its turn — 29 turns of a 180-turn budget, so nothing
     * stopped it; it simply treated one issue as the task.
     *
     * The verification step catches that afterwards and the retry repairs
     * it, but both cost a full second pass over the backlog. This clause
     * is the cheap half of the fix: say that the list is the task, and
     * that an issue analysed but left carrying `triage:pending` is
     * indistinguishable from one never opened — which is exactly what the
     * next scan will pay to analyse again.
     */
    public function testTheBacklogScanPromptRefusesToStopHalfway(): void
    {
        $prompt = implode(' ', array_map('trim', $this->promptLines(self::BACKLOG_SCAN)));

        self::assertSame(
            1,
            preg_match('/finish the list/i', $prompt),
            self::BACKLOG_SCAN . "'s prompt no longer tells the agent to finish the issues it "
            . 'selected. Its first run triaged one candidate of four and ended successfully; '
            . 'without this clause the job relies entirely on the verification step noticing, and '
            . 'pays for a whole second pass every time it does.',
        );

        self::assertSame(
            1,
            preg_match('/do not end your turn/i', $prompt),
            self::BACKLOG_SCAN . "'s prompt no longer forbids ending the turn on an issue still "
            . 'carrying `triage:pending`. The labels are the state: an issue analysed and left '
            . 'unlabelled reads exactly like one nobody opened, to the maintainer and to the next '
            . 'scan alike.',
        );
    }

    /**
     * The lines of the block scalar holding the prompt — what the model is
     * actually told, with the file's own commentary about it left out.
     *
     * Two spellings. Both workflows run the agent TWICE — an attempt and
     * a retry — and both attempts must be given the identical string, so
     * each defines its prompt once under a job-level `env:` entry
     * (`TRIAGE_PROMPT`, `SCAN_PROMPT`) and references it from each step.
     * GitHub Actions supports no YAML anchors, so that is the only way
     * one prompt reaches two steps; testBothAttemptsAreGivenTheSame\
     * Prompt() is what holds the shape in place. `prompt: |` is still
     * accepted for a workflow that invokes the agent once.
     *
     * @return array<int, string>
     */
    private function promptLines(string $workflow): array
    {
        $prompt = $this->blockScalar($workflow, 'prompt|[A-Z][A-Z_]*_PROMPT');

        self::assertNotNull(
            $prompt,
            $workflow . ' has no `prompt: |` or `…_PROMPT: |` block. The workflow runs in '
            . 'automation mode, so without one it tells the model nothing — and this test would '
            . 'silently check an empty set.',
        );

        return $prompt;
    }

    /**
     * The lines of the first block scalar whose key matches $keyPattern,
     * or null when the file has none.
     *
     * Shared by promptLines() and by the assertions about the backlog
     * scan's `CANDIDATE_FILTER`, because both are the same problem: a
     * string this repository deliberately writes ONCE under a job-level
     * `env:` so that the two agent attempts, or the three counting steps,
     * cannot be given subtly different versions of it. GitHub Actions
     * supports no YAML anchors, so that entry is the only shape in which
     * they cannot drift.
     *
     * Returns null rather than failing: what a missing block means
     * differs between callers, and each says so in its own words.
     *
     * @return array<int, string>|null
     */
    private function blockScalar(string $workflow, string $keyPattern): ?array
    {
        $block = [];
        $indent = null;

        foreach ($this->lines($workflow) as $line) {
            if ($indent === null) {
                // `|` keeps the newlines and `>` folds them; both are
                // block scalars and both are used here — the prompts are
                // literal, the argument lists folded, because a command
                // line wants one line however it is written.
                if (preg_match('/^(\s+)(?:' . $keyPattern . '):\s*[|>][-+]?\s*$/', $line, $match) === 1) {
                    $indent = strlen($match[1]);
                }

                continue;
            }

            // A blank line belongs to the scalar; the block ends at the
            // first non-blank line no deeper than the key.
            if (trim($line) === '') {
                $block[] = $line;

                continue;
            }

            if (preg_match('/^(\s*)\S/', $line, $depth) === 1 && strlen($depth[1]) <= $indent) {
                break;
            }

            $block[] = $line;
        }

        return $indent === null ? null : $block;
    }

    /**
     * Every job-level `permissions:` block, as a map of what it grants.
     *
     * Scoped deliberately. The first version of this test scanned the
     * whole file for `key: read|write|none` lines, which had two holes a
     * review found: an inline `permissions: { contents: write }` granted
     * something no line of that shape would show, and two unrelated
     * `issues: write` / `id-token: write` lines anywhere in the file could
     * reconstruct the expected set while the real block said something
     * else. Both are refused here — an inline mapping fails outright, and
     * only the lines indented inside the block are read.
     *
     * @return array<int, array<string, string>>
     */
    private function indentedPermissionBlocks(string $workflow): array
    {
        $lines = $this->lines($workflow);
        $blocks = [];

        foreach ($lines as $index => $line) {
            if (preg_match('/^(\s+)permissions:(.*)$/', $line, $m) !== 1) {
                continue;
            }

            [, $indent, $rest] = $m;

            // An inline mapping is legal YAML and unreadable here, so it
            // is refused rather than skipped — skipping it is exactly how
            // a grant would pass unseen.
            self::assertSame(
                '',
                trim($rest),
                'The job-level `permissions:` in ' . $workflow . ' is written inline. Write it as '
                . 'an indented block, one `key: value` per line, so this audit can read what it grants.',
            );

            $granted = [];

            for ($i = $index + 1; $i < count($lines); $i++) {
                $next = $lines[$i];

                if (trim($next) === '' || preg_match('/^\s*#/', $next) === 1) {
                    continue;
                }

                // The block ends at the first line no deeper than the
                // `permissions:` key itself.
                if (preg_match('/^(\s*)\S/', $next, $n) === 1 && strlen($n[1]) <= strlen($indent)) {
                    break;
                }

                if (preg_match('/^\s+([a-z][a-z-]*):\s*(read|write|none)\s*$/', $next, $g) === 1) {
                    // `none` grants nothing and is never a widening.
                    if ($g[2] !== 'none') {
                        $granted[$g[1]] = $g[2];
                    }

                    continue;
                }

                self::fail(
                    'Unreadable line inside the `permissions:` block of ' . $workflow . ': '
                    . trim($next) . ' — this audit fails closed rather than ignore what it cannot parse.',
                );
            }

            $blocks[] = $granted;
        }

        return $blocks;
    }

    /**
     * The job's steps, one string each, split on the `- ` that opens a
     * step in the `steps:` list.
     *
     * What it exists for: an assertion about a step's `if:` has to be
     * bound to THAT step. issue-triage.yml gates three steps on the same
     * condition, so counting the gates tolerates losing any one of them —
     * including the retry's, whose loss costs a second full triage of
     * every issue that never needed one, silently.
     *
     * @return array<int, string>
     */
    private function stepBlocks(string $workflow): array
    {
        $blocks = [];
        $current = null;
        $indent = null;

        foreach ($this->lines($workflow) as $line) {
            // Everything before `steps:` is out of scope — `on:`'s own
            // `- cron:` entries are list items too, and reading them as
            // steps would bind an assertion to a trigger.
            if ($current === null) {
                if (preg_match('/^\s+steps:\s*$/', $line) === 1) {
                    $current = [];
                }

                continue;
            }

            if (preg_match('/^(\s+)-\s+\S/', $line, $match) === 1
                && ($indent === null || strlen($match[1]) === $indent)) {
                $indent ??= strlen($match[1]);

                if ($current !== []) {
                    $blocks[] = implode("\n", $current);
                }

                $current = [$line];

                continue;
            }

            $current[] = $line;
        }

        if ($current !== null && $current !== []) {
            $blocks[] = implode("\n", $current);
        }

        self::assertNotEmpty(
            $blocks,
            $workflow . ' has no readable `steps:` list. Every assertion built on this helper '
            . 'would check an empty set and pass over a workflow it never read.',
        );

        return $blocks;
    }

    /**
     * Every `run:` block scalar in the file — the shell the job executes,
     * with the YAML around it and the file's own commentary left out.
     *
     * Scoped the same way promptLines() is, and for the same reason: the
     * header of issue-triage.yml discusses `triage:pending` at length, so
     * a test scanning every line for that string would keep passing after
     * the check that reads it had been deleted. An audit with that hole is
     * worse than no audit — it states a guarantee it is not making.
     *
     * @return array<int, string>
     */
    private function runScripts(string $workflow): array
    {
        $scripts = [];
        $indent = null;
        $current = [];

        foreach ($this->lines($workflow) as $line) {
            if ($indent !== null) {
                // A blank line belongs to the scalar; the block ends at
                // the first non-blank line no deeper than the `run:` key.
                if (trim($line) === '') {
                    $current[] = $line;

                    continue;
                }

                if (preg_match('/^(\s*)\S/', $line, $depth) === 1 && strlen($depth[1]) > $indent) {
                    $current[] = $line;

                    continue;
                }

                $scripts[] = implode("\n", $current);
                $indent = null;
                // Fall through: the line that ended this block may itself
                // open the next one.
            }

            if (preg_match('/^(\s+)run:\s*\|\s*$/', $line, $match) === 1) {
                $indent = strlen($match[1]);
                $current = [];
            }
        }

        if ($indent !== null) {
            $scripts[] = implode("\n", $current);
        }

        return $scripts;
    }

    /**
     * The one `run:` script in a workflow that contains a marker, as a
     * string — asserting that exactly one does.
     *
     * Both files have several shell steps and the assertions about the
     * step that WRITES must not accidentally be satisfied by another
     * one, nor pass silently when the step is restructured out of
     * existence. A marker matched twice is as much a failure here as a
     * marker matched never: it means the caller is no longer reading
     * the step it thinks it is.
     */
    private function firstRunScriptContaining(string $workflow, string $marker): string
    {
        $matching = array_values(array_filter(
            $this->runScripts($workflow),
            static fn (string $script): bool => str_contains($script, $marker),
        ));

        self::assertCount(
            1,
            $matching,
            $workflow . ' has ' . count($matching) . ' `run:` script(s) containing `' . $marker
            . '`; exactly one is expected. Either the step this asserts against is gone, or a '
            . 'second step now does the same writing and the two can disagree.',
        );

        return $matching[0];
    }

    /**
     * The agent arguments both attempts are given, as one string.
     *
     * They live in a job-level `env:` entry — `TRIAGE_ARGS`, `SCAN_ARGS`
     * — for the same reason the prompt does: GitHub Actions has no YAML
     * anchors, and two inline copies drift, with the retry being the copy
     * nobody re-reads. Every assertion about the tool surface therefore
     * reads that entry rather than the `claude_args:` lines, and
     * assertBothAttemptsShareTheArguments() is what keeps the two
     * connected.
     */
    private function agentArguments(string $workflow): string
    {
        $folded = $this->blockScalar($workflow, '[A-Z][A-Z_]*_ARGS');

        self::assertNotNull(
            $folded,
            $workflow . ' has no `…_ARGS:` entry. Every assertion about the tool surface reads '
            . 'that one entry, so without it they would each pass over nothing — and it is also '
            . 'what starts the GitHub MCP server.',
        );

        // Asserted here rather than at each call site, so no caller ever
        // holds a `?string` to feed `preg_match()`. The three tests that
        // read this all want the same thing and would each have repeated
        // the same guard and the same message.
        return implode(
            ' ',
            array_filter(array_map('trim', $folded), static fn (string $l): bool => $l !== ''),
        );
    }

    /**
     * The `claude_args:` inputs, which must each be that shared entry
     * rather than a copy of it.
     *
     * @return array<int, string>
     */
    private function agentArgumentLines(string $workflow): array
    {
        return array_values(array_filter(
            $this->lines($workflow),
            static fn (string $line): bool => preg_match('/^\s+claude_args:\s*\S/', $line) === 1,
        ));
    }

    /**
     * The job-level `if:` condition, as one string, or null when the
     * workflow has none.
     *
     * Written for the folded scalar the condition is spelled with — a
     * multi-line guard is the only readable way to write four clauses —
     * and it accepts a one-line `if:` too, so a future rewrite to either
     * shape is asserted rather than silently unread.
     */
    private function jobCondition(string $workflow): ?string
    {
        $condition = null;
        $indent = null;

        foreach ($this->lines($workflow) as $line) {
            if ($indent !== null) {
                if (trim($line) === '') {
                    continue;
                }

                if (preg_match('/^(\s*)\S/', $line, $depth) === 1 && strlen($depth[1]) <= $indent) {
                    break;
                }

                $condition .= ' ' . trim($line);

                continue;
            }

            if (preg_match('/^(\s+)if:\s*(.*)$/', $line, $match) === 1) {
                $inline = trim($match[2]);
                if ($inline !== '' && !in_array($inline, ['>-', '>', '|', '|-'], true)) {
                    return $inline;
                }

                $indent = strlen($match[1]);
                $condition = '';
            }
        }

        return $condition;
    }

    /**
     * The index of the first line matching $pattern, or null — how the
     * order of two steps is asserted without parsing YAML.
     *
     * @param array<int, string> $lines
     */
    private function firstLineMatching(array $lines, string $pattern): ?int
    {
        foreach ($lines as $index => $line) {
            if (preg_match($pattern, $line) === 1) {
                return $index;
            }
        }

        return null;
    }

    /**
     * Issue #923: the triage writes a title prefix, native `blocked by`
     * links and the Project's `Effort`, each by a deterministic step after
     * the verdict. The Projects credential is the dangerous one — a user
     * Project is outside every repository permission, so it is a PAT — and
     * it belongs to exactly one step per workflow, never the agent's and
     * never the title-and-links step's.
     */
    /**
     * Issue #2045 (finding L30): once the maintainer has moved a ticket on
     * the Project, a reopening or a reporter's answer must not bring a new
     * verdict, which « fixe le backlog » would read in full as the bot's.
     * The gate runs before anything changes a label, and every step that
     * resets, reads, triages or applies is conditioned on it; the follow-up
     * writes depend on `apply`, so they fall with it.
     */
    public function testNoReTriageRunsOnATicketTheMaintainerHasMoved(): void
    {
        $names = [];
        $gated = [];
        foreach ($this->stepBlocks(self::TRIAGE) as $step) {
            $name = preg_match('/- name: (.+)/', $step, $m) === 1 ? trim($m[1]) : '';
            $names[] = $name;
            $gated[$name] = preg_match('/^\s+if:.*steps\.gate\.outputs\.run == \'true\'/m', $step) === 1;
            if (preg_match('/^\s+id:\s*gate\s*$/m', $step) === 1) {
                self::assertStringContainsString('triage-scripts/triage-project-gate.sh', $step);
                self::assertStringContainsString('github.token', $step);
                self::assertStringNotContainsString('secrets.PROJECTS_TOKEN', $step);
            }
        }

        $gate = array_search('Check the ticket was not already moved by the maintainer', $names, true);
        self::assertIsInt($gate, 'The triage lost the step that stops a re-triage of an accepted ticket.');
        self::assertLessThan(
            array_search('Send the issue back to triage', $names, true),
            $gate,
            'The gate must run before the labels are reset, or a skipped re-triage leaves the issue pending.',
        );
        foreach ([
            'Send the issue back to triage',
            'Remove hidden content from the thread',
            'Fetch the support ticket extract',
            'Triage the issue',
            'Check whether the first attempt returned a verdict',
            'Wait before the second attempt',
            'Triage the issue (second attempt)',
            'Apply the verdict',
            'Fail if the issue is still untriaged',
        ] as $step) {
            self::assertTrue($gated[$step] ?? false, '"' . $step . '" runs whatever the gate said.');
        }
    }

    /**
     * Issue #2045, CodeRabbit on #2070: the check at the start admits the
     * run, and a move on the Project while the agent works must stop the
     * verdict too. So both workflows ask the gate again, per issue, before
     * the comment is posted — the nightly scan included, which retries
     * what the per-issue triage left pending — and what follows the
     * publication waits for it.
     */
    public function testTheGateIsAskedAgainBeforeAVerdictIsPosted(): void
    {
        $applies = [
            self::TRIAGE => ['Apply the verdict', 'late'],
            self::BACKLOG_SCAN => ['Apply the verdicts', 'moved'],
        ];
        foreach ($applies as $workflow => [$name, $answer]) {
            $apply = '';
            foreach ($this->stepBlocks($workflow) as $step) {
                if (str_contains($step, '- name: ' . $name . "\n")) {
                    $apply = $step;
                }
            }
            self::assertNotSame('', $apply, $workflow . ' lost its "' . $name . '" step.');
            $gate = strpos($apply, 'triage-scripts/triage-project-gate.sh');
            self::assertIsInt($gate, $workflow . ' posts a verdict without asking whether the ticket was moved.');
            self::assertLessThan(
                (int) strpos($apply, '/comments'),
                $gate,
                $workflow . ' asks the gate after the comment is posted.',
            );
            // The answer is acted on, not only asked for (the reviewer of #2070
            // found the tests green with it ignored).
            // A whole line, so a condition slipped in front of it fails too.
            self::assertSame(
                1,
                preg_match('/^ *if \[ "\$\{' . $answer . '\}" != run \]; then$/m', $apply, $hit, PREG_OFFSET_CAPTURE),
                $workflow . ' asks the gate and ignores its answer.',
            );
            $acted = (int) $hit[0][1];
            self::assertLessThan((int) strpos($apply, '/comments'), $acted);
            // A withheld verdict puts triage:done back, before triage:pending
            // goes: with neither label the nightly scan picks the ticket up
            // and withholds the same verdict again every night.
            $done = strpos($apply, "-X POST -f 'labels[]=triage:done'", $acted);
            self::assertIsInt($done, $workflow . ' withholds a verdict and leaves the ticket for the nightly scan.');
            self::assertLessThan((int) strpos($apply, 'labels/triage%3Apending', $acted), $done);
        }

        foreach ($this->stepBlocks(self::TRIAGE) as $step) {
            if (
                str_contains($step, 'triage-scripts/triage-title.sh')
                || str_contains($step, 'triage-scripts/project-effort.sh')
            ) {
                self::assertStringContainsString("steps.apply.outputs.published == 'true'", $step);
            }
        }
    }

    #[DataProvider('issueWorkflows')]
    public function testTheProjectsTokenIsInExactlyOneStepAndNeverTheAgents(string $workflow): void
    {
        $withToken = array_values(array_filter(
            $this->stepBlocks($workflow),
            static fn (string $step): bool => str_contains($step, 'secrets.PROJECTS_TOKEN'),
        ));

        self::assertCount(1, $withToken, $workflow . ' must expose the Projects token to exactly one step.');
        self::assertStringContainsString('- name: Set Effort on ScoutMagic Project', $withToken[0]);
        self::assertStringContainsString('triage-scripts/project-effort.sh', $withToken[0]);
        self::assertStringNotContainsString('anthropics/claude-code-action', $withToken[0], 'The agent was handed the Projects token.');
        self::assertStringNotContainsString('triage-dependencies.sh', $withToken[0]);
        self::assertStringNotContainsString('triage-title.sh', $withToken[0]);
        self::assertStringNotContainsString('github.token', $withToken[0], 'The Projects step must not also carry the repository token.');
    }

    #[DataProvider('issueWorkflows')]
    public function testTheTitleAndLinksStepHoldsOnlyTheRepositoryToken(string $workflow): void
    {
        $steps = array_values(array_filter(
            $this->stepBlocks($workflow),
            static fn (string $step): bool => str_contains($step, 'triage-scripts/triage-title.sh'),
        ));

        self::assertCount(1, $steps, $workflow . ' must have exactly one step running triage-title.sh.');
        self::assertStringContainsString('github.token', $steps[0]);
        self::assertStringContainsString('triage-dependencies.sh', $steps[0]);
        self::assertStringNotContainsString('secrets.PROJECTS_TOKEN', $steps[0]);
        self::assertStringNotContainsString('anthropics/claude-code-action', $steps[0]);
    }

    /**
     * The follow-up writes come after the verification of the verdict
     * (so a failure in them cannot skip it) and before the extract is
     * removed (which must always be last).
     */
    #[DataProvider('issueWorkflows')]
    public function testTheFollowUpWritesComeAfterTheVerdictChecks(string $workflow): void
    {
        $names = array_map(
            static fn (string $step): string => preg_match('/- name: (.+)/', $step, $m) === 1 ? trim($m[1]) : '',
            $this->stepBlocks($workflow),
        );
        $position = static function (string $prefix) use ($names, $workflow): int {
            foreach ($names as $index => $name) {
                if (str_starts_with($name, $prefix)) {
                    return $index;
                }
            }
            self::fail($workflow . ' has no step starting with "' . $prefix . '".');
        };

        $verified = $position('Fail if');
        self::assertGreaterThan($verified, $position('Normalise the title'));
        self::assertGreaterThan($verified, $position('Set Effort on ScoutMagic Project'));
        self::assertLessThan($position('Remove the extract'), $position('Set Effort on ScoutMagic Project'));
        self::assertSame(count($names) - 1, $position('Remove the extract'), 'Removing the extract must stay the last step.');
    }

    /** The verdict gained three planning fields and, deliberately, no Priority. */
    #[DataProvider('issueWorkflows')]
    public function testTheSchemaCarriesPlanningFieldsAndNeverAPriority(string $workflow): void
    {
        $schemaLine = null;
        foreach ($this->lines($workflow) as $line) {
            if (preg_match("/^\\s+(?:VERDICT|SCAN)_SCHEMA: '/", $line) === 1) {
                $schemaLine = $line;
            }
        }
        self::assertNotNull($schemaLine, $workflow . ' has no schema line.');
        $schema = json_decode(substr($schemaLine, (int) strpos($schemaLine, "'") + 1, -1), true, 512, JSON_THROW_ON_ERROR);

        $json = json_encode($schema, JSON_THROW_ON_ERROR);
        foreach (['"effort"', '"category"', '"blocked_by"'] as $field) {
            self::assertStringContainsString($field, $json, $workflow . ' no longer asks for ' . $field . '.');
        }
        self::assertStringContainsString('"unknown"', $json);
        self::assertStringContainsString('"confirmed_bug"', $json);
        self::assertStringNotContainsStringIgnoringCase(
            'priority',
            $json,
            $workflow . ' lets the model return a priority. Priority belongs to the maintainer alone (issue #923 § 8).',
        );
        self::assertStringContainsString('"additionalProperties":false', $json);
    }

    /** No shell step of either workflow can write a Priority or assign an issue. */
    #[DataProvider('issueWorkflows')]
    public function testNoStepWritesAPriorityOrAnAssignee(string $workflow): void
    {
        foreach ($this->runScripts($workflow) as $script) {
            self::assertDoesNotMatchRegularExpression('/priority/i', preg_replace('/^\s*#.*$/m', '', $script) ?? $script);
            self::assertDoesNotMatchRegularExpression('/--add-assignee|assignees\[\]|-f assignee|\/assignees/', $script);
        }
    }

    /** The validity predicate rejects a verdict outside the closed enums. */
    #[DataProvider('issueWorkflows')]
    public function testAVerdictOutsideTheEnumsIsNotUsable(string $workflow): void
    {
        $contents = $this->contents($workflow);
        $key = $workflow === self::TRIAGE ? 'VERDICT_VALID' : 'ENTRY_VALID';
        self::assertSame(1, preg_match('/^\s+' . $key . ': >-\n((?:\s{8,}.+\n)+)/m', $contents, $match), $workflow . ' lost ' . $key . '.');
        $predicate = trim((string) preg_replace('/\s+/', ' ', $match[1]));

        exec('command -v jq', $unused, $jq);
        self::assertSame(0, $jq, 'jq is required.');

        $base = ['issue' => 5, 'verdict' => 'feature-request', 'comment' => 'x', 'effort' => 'M', 'category' => 'idea', 'blocked_by' => []];
        $usable = static function (array $verdict) use ($predicate): bool {
            exec('printf %s ' . escapeshellarg(json_encode($verdict, JSON_THROW_ON_ERROR)) . ' | jq -e ' . escapeshellarg($predicate) . ' >/dev/null 2>&1', $out, $code);

            return $code === 0;
        };

        self::assertTrue($usable($base));
        self::assertTrue($usable([...$base, 'effort' => 'unknown', 'blocked_by' => [['issue' => 724, 'evidence' => 'Dépend de #724']]]));
        self::assertFalse($usable([...$base, 'effort' => 'XL']));
        self::assertFalse($usable([...$base, 'category' => 'bug']));
        self::assertFalse($usable([...$base, 'blocked_by' => 'x']));
        self::assertFalse($usable([...$base, 'blocked_by' => [['issue' => '724', 'evidence' => 'x']]]));
        self::assertFalse($usable([...$base, 'comment' => '']));
    }

    /**
     * @return array<int, string>
     */
    private function lines(string $workflow): array
    {
        return explode("\n", $this->contents($workflow));
    }

    /** One workflow file, whole. */
    private function contents(string $workflow): string
    {
        $contents = file_get_contents(dirname(__DIR__, 2) . '/' . $workflow);

        self::assertIsString($contents, 'Could not read ' . $workflow . '.');

        return $contents;
    }

    /**
     * Issue #1117. The sanitizing workflow rewrites text written by the
     * public, so it holds `issues: write` and nothing else, runs no action
     * at all (two scripts read from `main`, nothing checked out), never
     * pastes an issue's text into its shell — only numeric ids travel, by
     * `env:` — and never acts on a bot's event, which is also what stops it
     * from looping on its own rewrites.
     */
    public function testTheSanitizeWorkflowHoldsOnlyWhatItNeeds(): void
    {
        $blocks = $this->indentedPermissionBlocks(self::SANITIZE);
        self::assertSame(
            [['issues' => 'write']],
            $blocks,
            'issue-sanitize.yml must hold `issues: write` and nothing else.',
        );

        $code = implode("\n", array_filter(
            $this->lines(self::SANITIZE),
            static fn (string $line): bool => preg_match('/^\s*#/', $line) !== 1,
        ));
        self::assertDoesNotMatchRegularExpression('/^\s*-?\s*uses:/m', $code, 'issue-sanitize.yml runs no action.');
        self::assertDoesNotMatchRegularExpression(
            '/\$\{\{\s*github\.event\.(issue|comment)\.(body|title)/',
            $code,
            'issue-sanitize.yml must never interpolate an issue\'s text; the script reads it from the API.',
        );
        self::assertStringContainsString(
            "if: github.event.sender.type != 'Bot' && !github.event.issue.pull_request",
            $code,
            'issue-sanitize.yml must skip bots and pull request comments.',
        );
        self::assertStringContainsString('contents/scripts/${script}?ref=main', $code);
        self::assertMatchesRegularExpression('/^\s+timeout-minutes:\s*\d+/m', $code);
    }

    /**
     * Issue #1117: a marker is an HTML comment anybody can type, so every
     * lookup that acts on one reads a bot's text only — otherwise an
     * imitated `<!-- issue-fixed-comment: … -->` suppresses the « fixed »
     * notice, and an imitated `<!-- external-source:<id> -->` makes a
     * person's issue receive that source's updates.
     */
    public function testMarkerLookupsTrustOnlyABotsText(): void
    {
        $sources = $this->contents('.github/workflows/external-sources-check.yml');
        self::assertMatchesRegularExpression(
            '/select\(\.pull_request == null\)\s*\|\s*select\(\.user\.type == "Bot"\)\s*'
                . '\|\s*select\(\(\.body \/\/ ""\) \| contains\(env\.MARKER\)\)/',
            $sources,
            'external-sources-check.yml must find a source\'s issue among bot-opened issues only.',
        );
        self::assertMatchesRegularExpression(
            '/\/comments" --paginate\s*\\\\\s*--jq \'\.\[\] \| select\(\.user\.type == "Bot"\) \| \.body\'/',
            $sources,
            'external-sources-check.yml must read the fingerprints from bot comments only.',
        );

        $fixed = $this->contents(self::FIXED_COMMENT);
        self::assertMatchesRegularExpression(
            '/\/comments"\s*\\\\\s*--jq \'\.\[\] \| select\(\.user\.type == "Bot"\) \| \.body\'/',
            $fixed,
            'issue-fixed-comment.yml must look for its notice among bot comments only.',
        );

        foreach (['external-sources-check.yml' => $sources, 'issue-fixed-comment.yml' => $fixed] as $name => $file) {
            self::assertStringNotContainsString(
                "--jq '.[] | .body'",
                $file,
                $name . ' reads comment bodies without filtering on their author.',
            );
        }
    }

    /**
     * Issue #1117: both triage jobs clean the thread themselves, BEFORE
     * their agent runs — the sanitizing workflow starts on the same event
     * and nothing makes it finish first.
     */
    #[DataProvider('issueWorkflows')]
    public function testTheThreadIsCleanedBeforeTheAgentReadsIt(string $workflow): void
    {
        $file = $this->contents($workflow);
        $clean = strpos($file, '- name: Remove hidden content from the thread');
        $agent = strpos($file, 'anthropics/claude-code-action@');

        self::assertNotFalse($clean, $workflow . ' no longer removes hidden content before triage.');
        self::assertNotFalse($agent);
        self::assertLessThan($agent, $clean, $workflow . ' cleans the thread only after its agent has read it.');
        self::assertStringContainsString('sanitize-issue-thread.sh" thread', $file);
    }

    /**
     * Issue #2075: a text anybody writes once held the filter for minutes, so
     * every call to it is bounded, wherever it stands.
     */
    public function testEveryCallToTheHiddenContentFilterIsBounded(): void
    {
        $root = dirname(__DIR__, 2);
        $files = [
            ...(glob($root . '/scripts/*.sh') ?: []),
            ...(glob($root . '/.github/workflows/*.yml') ?: []),
        ];
        $calls = 0;
        foreach ($files as $file) {
            if (str_ends_with($file, '.test.sh')) {
                continue;
            }
            foreach (explode("\n", (string) file_get_contents($file)) as $line) {
                if (
                    preg_match('/^\s*#/', $line) === 1
                    || preg_match('/\bbash\s+\S*(?:\$\{strip\}|strip-hidden-issue-content\.sh)/', $line) !== 1
                ) {
                    continue;
                }
                $calls++;
                self::assertMatchesRegularExpression(
                    '/\btimeout -k \d+ "\$\{FILTER_SECONDS\}" bash /',
                    $line,
                    basename($file) . ' runs the filter without a time limit: ' . trim($line),
                );
            }
        }
        // Named where a session without the log looks: the run's annotations.
        self::assertStringContainsString(
            "elif grep -q '^FILTER-FAILED: ' \"\${err}\"; then",
            $this->contents('.github/workflows/backlog-project.yml'),
        );
        self::assertSame(2, $calls, 'The filter is called by the sanitizer and by the reader, once each.');
    }

    /**
     * Issue #2075: the scan's cleaning loop, run for real against a cleaner
     * that fails on one issue. The others stay selected, the one that failed
     * is reported, and the prompt names both lists.
     */
    public function testAThreadThatCannotBeCleanedDoesNotStopTheScan(): void
    {
        foreach ([['12,34,56', '12,56', '34', '2'], ['34', '', '34', '0'], ['12', '12', '', '1']] as [$before, $kept, $aside, $count]) {
            [$code, $log, $output, $environment] = $this->runTheCleaningStep($before);

            self::assertSame(0, $code, $log);
            self::assertSame("expected={$count}\nselected={$kept}\nset_aside={$aside}\n", $output);
            self::assertStringContainsString(
                'triage ' . ($kept === '' ? 'none' : $kept) . ' not ' . ($aside === '' ? 'none' : $aside) . "\n",
                $environment,
            );
            self::assertSame($aside !== '', str_contains($log, '::error title=Issue set aside::'), $log);
        }

        // After the cleaning, `before`'s selection is read by nothing: a step
        // that did would send the agent, or a write, to an issue set aside.
        $file = $this->contents(self::BACKLOG_SCAN);
        $after = substr($file, (int) strpos($file, '- name: Fetch the support ticket extracts'));
        self::assertStringNotContainsString('steps.before.outputs.selected', $after);
        self::assertStringNotContainsString('steps.before.outputs.expected', $after);
        self::assertMatchesRegularExpression(
            "/if: always\\(\\) && steps\\.clean\\.outputs\\.set_aside != ''\\n(?:.*\\n)+?\\s+exit 1\\n/",
            $after,
            'A run that set an issue aside must end red, or nobody ever looks at it.',
        );
    }

    /** @return array{int, string, string, string} exit code, log, GITHUB_OUTPUT, GITHUB_ENV */
    private function runTheCleaningStep(string $selected): array
    {
        $steps = array_values(array_filter(
            $this->stepBlocks(self::BACKLOG_SCAN),
            static fn (string $step): bool => preg_match('/^\s+id:\s*clean\s*$/m', $step) === 1,
        ));
        self::assertCount(1, $steps, self::BACKLOG_SCAN . ' has no single step with `id: clean`.');
        self::assertSame(1, preg_match('/^\s+run: \|\n(.*)\z/ms', $steps[0], $found));

        $dir = sys_get_temp_dir() . '/scan-clean-' . bin2hex(random_bytes(6));
        mkdir($dir . '/triage-scripts', 0700, true);
        try {
            file_put_contents(
                $dir . '/triage-scripts/sanitize-issue-thread.sh',
                "[ \"\$1\" = thread ] || exit 2\n[ \"\$2\" != 34 ]\n",
            );
            touch($dir . '/output');
            touch($dir . '/env');
            $process = proc_open(
                ['bash', '-c', $found[1]],
                [1 => ['file', $dir . '/log', 'w'], 2 => ['file', $dir . '/log', 'a']],
                $pipes,
                null,
                [
                    'PATH' => (string) getenv('PATH'),
                    'RUNNER_TEMP' => $dir,
                    'GITHUB_OUTPUT' => $dir . '/output',
                    'GITHUB_ENV' => $dir . '/env',
                    'ISSUE_NUMBERS' => $selected,
                    'SCAN_PROMPT' => 'triage __SELECTED_ISSUES__ not __SET_ASIDE_ISSUES__',
                ],
            );
            self::assertIsResource($process);
            $code = proc_close($process);

            return [
                $code,
                (string) file_get_contents($dir . '/log'),
                (string) file_get_contents($dir . '/output'),
                (string) file_get_contents($dir . '/env'),
            ];
        } finally {
            foreach (['/triage-scripts/sanitize-issue-thread.sh', '/output', '/env', '/log'] as $file) {
                @unlink($dir . $file);
            }
            @rmdir($dir . '/triage-scripts');
            @rmdir($dir);
        }
    }
}
