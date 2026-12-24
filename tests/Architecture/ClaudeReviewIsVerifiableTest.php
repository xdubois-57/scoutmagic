<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * `Claude review` was green 105 times without ever reviewing anything.
 *
 * The reviewer really ran — real turns, real subscription usage, a real
 * model — and it never got past the first step of the command it was
 * given. Every run spent five turns and was refused exactly one tool, on a
 * one-line pull request and on a twenty-five-file one alike, and posted no
 * inline comment on any of them, while CodeRabbit was finding real defects
 * in the same diffs. Two things made that possible and this file pins
 * both.
 *
 * FIRST, THE REVIEWER COULD NOT DO THE WORK. `claude_args` named one tool,
 * the one that posts a finding, on the reasoning that the action installs
 * the inline-comment MCP server only when a tool from it is named. True,
 * and incomplete: the same list is the permission allowlist. The
 * code-review command is built entirely on subagents — every one of its
 * steps begins "launch an agent" — and `Task` was not on the list.
 *
 * SECOND, NOTHING COULD SEE THAT. The status job read the action's
 * `conclusion` output, which answers "did the action start Claude", and
 * reported "Reviewed, nothing to report" whenever it was set. An agent
 * that starts, is refused a tool and ends its turn normally sets it. That
 * was the third reading this check has had and the second one to be wrong
 * in the same shape — a proxy standing in for the fact — after the
 * duration heuristic of issue #159.
 *
 * So the assertions below are not a description of the file. Each one
 * names a single edit that would put the repository back where it was on
 * 2026-09-07, with a check that says everything is fine.
 *
 * Like Tests\Architecture\AutoMergeRuleIsWrittenDownTest, this proves the
 * mechanism is still wired, never that a given review was any good.
 */
final class ClaudeReviewIsVerifiableTest extends TestCase
{
    private const WORKFLOW = '.github/workflows/claude-review.yml';

    /** Where the security pass's jobs begin, after the status job. */
    private const SECURITY_SECTION = "\n  # ─── THE SECURITY PASS (issue #1926)";

    private static function workflow(): string
    {
        $path = dirname(__DIR__, 2) . '/' . self::WORKFLOW;
        $contents = file_get_contents($path);

        self::assertIsString($contents, self::WORKFLOW . ' is unreadable');
        self::assertNotSame('', trim($contents), self::WORKFLOW . ' is empty');

        return $contents;
    }

    /**
     * Everything below reads one half of the file or the other, and a test
     * that splits on a heading which has been renamed would read the whole
     * file as the review job and pass over a permission it was meant to
     * catch.
     *
     * @return array{0: string, 1: string} the review job, then the status job
     */
    private static function jobs(): array
    {
        $workflow = self::workflow();
        $halves = explode("\n  status:\n", $workflow, 2);

        self::assertCount(
            2,
            $halves,
            'The two jobs can no longer be told apart: `status:` is not where this test expects the second '
            . 'one to start, so the permission assertions below would read the wrong job.',
        );

        // The security pass (issue #1926) follows the status job in the same
        // file, and has a status job of its own. Everything this test says
        // about « the status job » is about the first one, so the second
        // half stops where that section starts —
        // Tests\Architecture\SecurityReviewIsWiredTest reads the rest.
        $status = explode(self::SECURITY_SECTION, $halves[1], 2);

        self::assertCount(
            2,
            $status,
            'The security pass is no longer introduced by its section heading, so this test cannot tell '
            . 'where the status job ends and would read the security jobs as part of it.',
        );

        return [$halves[0], $status[0]];
    }

    /**
     * The refusals this file has decided, as the verdict reads them:
     * from `DELIBERATE_DENIALS` itself, never from the prose beside it.
     *
     * @return list<string>
     */
    private static function deliberateDenials(): array
    {
        $matched = preg_match('/^env:\n  DELIBERATE_DENIALS: "([^"]*)"$/m', self::workflow(), $found);

        self::assertSame(
            1,
            $matched,
            'The workflow no longer declares `DELIBERATE_DENIALS` as a single top-level env string. That '
            . 'declaration is the only place a refusal can be decided in a way the verdict reads, so '
            . 'without it every decision goes back into a comment nothing checks.',
        );

        return array_values(array_filter(explode(',', $found[1]), static fn (string $t): bool => $t !== ''));
    }

    private static function claudeArgs(): string
    {
        [$review] = self::jobs();

        $matched = preg_match('/claude_args:.*?(?=\n\n|\n      -|\n  [a-z])/s', $review, $found);

        self::assertSame(1, $matched, 'The review job passes no `claude_args:` at all.');

        return $found[0];
    }

    /**
     * The floor. A test reading a file that is not there passes
     * vacuously, and would report green over a reviewer nobody runs.
     */
    public function testTheReviewWorkflowIsStillThere(): void
    {
        $workflow = self::workflow();

        $this->assertStringContainsString('name: Claude review', $workflow);
        $this->assertStringContainsString('anthropics/claude-code-action@', $workflow);
        $this->assertStringContainsString('/code-review:code-review --comment', $workflow);
    }

    /**
     * A CEILING THAT BECAME A SIZE LIMIT ON PULL REQUESTS.
     *
     * `timeout-minutes` was 20, written when a review took a few minutes
     * and the number was a formality. Pull request #257 — 185 files — was
     * cancelled at 20m20s, and again at 20m21s on an independent run:
     * nothing was wrong with either, the reviewer was working when the
     * clock stopped it. `Claude review` is one of the two required
     * contexts on `main`, a cancelled required check is unmergeable, and
     * re-running cannot help because the second attempt is as long as the
     * first. So the guard against a runaway had quietly become a limit on
     * how large a change this repository can merge, and it announced
     * itself as a merge refusal rather than as anything about the
     * reviewer.
     *
     * The floor is what the largest real review needs, not what a typical
     * one costs. Raising the number is fine and lowering it below the
     * floor is the edit this catches.
     *
     * THE FLOOR IS 30 AND IT IS MEASURED. Over the 221 complete reviews to
     * 2026-09-20 the median is 11.7 minutes, the p90 is 17.8 and the
     * longest is 25.2 — and #257 above was cut at 20. So anything at or
     * below 30 is inside the range real reviews have needed, and the
     * ceiling was brought from 60 down to 40 against those numbers rather
     * than against the fear that set it to 60. It bounds a runaway; it
     * does not bound cost, because the most expensive run measured spent
     * 24.23 USD in 13.6 minutes. It went back to 60 on 2026-10-05, when
     * pull request #823 was cut at 40 on two heads with the reviewer still
     * working: the floor stays 30, the ceiling is the documented hour.
     */
    public function testTheReviewerIsGivenTimeToFinishALargeDiff(): void
    {
        [$firstHalf] = self::jobs();

        // The review job specifically. Since the `settle` job joined this
        // file, the first `timeout-minutes:` in that half belongs to a job
        // that sleeps — reading it would have this test guarding the wrong
        // ceiling, and passing while the real one went to zero.
        $begins = strpos($firstHalf, "\n  review:\n");

        self::assertIsInt(
            $begins,
            'The review job is no longer where this test expects it to start, so the ceiling it reads '
            . 'below may belong to another job entirely.',
        );

        $review = substr($firstHalf, $begins);

        $matched = preg_match('/^    timeout-minutes: (\d+)$/m', $review, $found);

        self::assertSame(
            1,
            $matched,
            'The review job declares no `timeout-minutes:`, so a review that never converges runs until '
            . "GitHub's own six-hour ceiling stops it.",
        );

        $this->assertGreaterThanOrEqual(
            30,
            (int) $found[1],
            'The review job is capped at ' . $found[1] . ' minutes. A review of the largest diff this '
            . 'repository has produced does not fit, it is cancelled rather than failed, and because '
            . '`Claude review` is required on `main` that shows up as an unmergeable pull request with '
            . 'nothing wrong in it — see docs/quality-pipeline.md § Code review.',
        );
    }

    /**
     * A JOB NOTHING WAITS FOR IS A JOB THAT DOES NOTHING. The `settle` job
     * exists so that a push landing during the quiet window cancels a
     * sleep rather than a review in flight — 41 of the 300 runs to
     * 2026-09-20 were cancelled mid-review, each having already spent
     * whatever it had spent. That only holds while the review actually
     * waits for it: drop the `needs:` and the job still runs, still shows
     * green, and saves nothing at all.
     */
    public function testTheReviewWaitsForTheBranchToSettle(): void
    {
        $workflow = self::workflow();

        $this->assertMatchesRegularExpression(
            '/^  settle:$/m',
            $workflow,
            'The `settle` job is gone, so every push pays for a review that the next push cancels '
            . 'half-way through — see docs/quality-pipeline.md § Code review.',
        );

        [$firstHalf] = self::jobs();
        $begins = strpos($firstHalf, "\n  review:\n");

        self::assertIsInt($begins, 'The review job is no longer where this test expects it to start.');

        $this->assertMatchesRegularExpression(
            '/^    needs: settle$/m',
            substr($firstHalf, $begins),
            'The review job no longer waits for `settle`, so the quiet window buys nothing: the review '
            . 'starts on the push exactly as before, and the sleep is a job that only burns runner time.',
        );
    }

    /**
     * THE FIX ITSELF. Drop either name and the reviewing procedure is
     * refused on its first call again, which is the state this whole file
     * documents.
     */
    public function testTheReviewerMayLaunchItsAgents(): void
    {
        $args = self::claudeArgs();

        $this->assertStringContainsString(
            'Task',
            $args,
            'The code-review command launches a subagent at every step. Without `Task` granted, the first '
            . 'one is refused and the review ends having read nothing — five turns, one denial, no findings.',
        );
        $this->assertStringContainsString(
            'Agent',
            $args,
            'Both spellings are granted on purpose: naming a tool that does not exist costs nothing, and '
            . 'naming none of the ones that do costs the whole run.',
        );
    }

    /**
     * WHAT THE 106th RUN TURNED OUT TO BE. The first run whose transcript
     * named its refusals named `Skill` first, on #208, and the input said
     * what it wanted: `code-review:code-review`. The `prompt:` this
     * workflow passes is a slash command, and a slash command is invoked
     * through the `Skill` tool — so the reviewing procedure had never been
     * loaded at all, and every "review" so far was an agent improvising
     * from the diff with the tools it happened to have.
     *
     * The failure is silent by construction: a refused `Skill` call does
     * not stop the run, it just leaves the command unread.
     */
    public function testTheReviewerMayRunTheCommandItWasGiven(): void
    {
        $this->assertStringContainsString(
            'Skill',
            self::claudeArgs(),
            'The `prompt:` above is a slash command, which the agent invokes through the `Skill` tool. '
            . 'Ungranted, that call is refused, the code-review procedure is never loaded, and the run '
            . 'improvises a review instead of failing — which is exactly how the first 105 looked.',
        );
    }

    /**
     * The other three refusals on #208 were one `git fetch` of the pull
     * request head, and it was granted for them. Issue #2045 took the whole
     * shell back: every command granted to a reviewer was found to reach
     * further than its name (`wc --files0-from`, `gh … --jq`, `git diff
     * /dev/null`, `git log --output`), and a permission rule matches only a
     * prefix. The agent's one way to post is the inline-comment tool:
     * `gh pr comment` was granted on the belief that it returned 403, and it
     * posted (run 51238377996), because the agent holds the App token.
     *
     * The allowlists are compared whole, so a grant added later — `Bash(env:*)`,
     * `Bash(curl:*)` — fails here rather than passing unnoticed.
     */
    public function testTheReviewersHaveNoShellAndPostOnlyInline(): void
    {
        $workflow = (string) file_get_contents(dirname(__DIR__, 2) . '/.github/workflows/claude-review.yml');
        preg_match_all('/--allowedTools "([^"]*)"/', $workflow, $allowed);
        preg_match_all('/--disallowedTools "([^"]*)"/', $workflow, $denied);
        $this->assertSame(
            [
                'Skill,Task,Agent,Read,Glob,Grep,TodoWrite,mcp__github_inline_comment__create_inline_comment',
                'Read,Glob,Grep,TodoWrite,mcp__github_inline_comment__create_inline_comment',
            ],
            $allowed[1],
            'A reviewer was granted something new. Each grant here reads an untrusted diff with the App token in '
            . 'its environment: say in the workflow why it cannot leak or write, then change this list.',
        );
        $this->assertCount(2, $denied[1], 'The review and the security pass each deny what they must not do.');
        foreach ($denied[1] as $list) {
            $tools = explode(',', $list);
            foreach ([
                'Bash', 'Write', 'Edit', 'NotebookEdit', 'WebFetch', 'WebSearch',
                'Read(//proc/**)', 'Read(~/.claude/**)', 'Read(//home/runner/work/_temp/**)',
            ] as $tool) {
                $this->assertContains($tool, $tools, "A reviewer is no longer denied {$tool}.");
            }
        }
        $this->assertMatchesRegularExpression('/^  CLAUDE_CODE_SUBPROCESS_ENV_SCRUB: "1"$/m', $workflow);
        $this->assertSame(2, substr_count($workflow, 'name: Install bubblewrap for the subprocess scrub'));
        $this->assertStringNotContainsString(
            'returns 403',
            $workflow,
            'The comment that the write is refused is back; it is false.',
        );
    }

    /**
     * The tool that was already there, and the one thing the old list got
     * right: the action installs the inline-comment MCP server only when
     * `claude_args` names a tool from it. Remove it and findings have
     * nowhere to go — silently, since a reviewer with nothing to say and a
     * reviewer with no way to say it look identical from outside.
     */
    public function testTheReviewerCanStillPostAFinding(): void
    {
        $this->assertStringContainsString(
            'mcp__github_inline_comment__create_inline_comment',
            self::claudeArgs(),
            'Without this tool named, the action never starts the inline-comment server and no finding can '
            . 'reach the pull request.',
        );
    }

    /**
     * The command reads the pull request through `gh`, and its linking
     * rule needs a full commit sha. With no shell (issue #2045), both come
     * from files a step writes before each agent starts, and both prompts
     * name them: without them the review guesses at the diff it was asked
     * to read.
     */
    public function testTheReviewerCanReadThePullRequest(): void
    {
        $workflow = (string) file_get_contents(dirname(__DIR__, 2) . '/.github/workflows/claude-review.yml');
        $this->assertSame(2, substr_count($workflow, '- name: Write the pull request out for the agent to read'));
        foreach (['diff.patch', 'files.txt', 'commits.txt', 'head.txt', 'pull-request.json'] as $file) {
            $this->assertSame(
                2,
                substr_count($workflow, '"${out}/' . $file . '"'),
                "Both jobs must write .pr-review/{$file} before their agent starts.",
            );
        }
        // The workspace is the pull request's own checkout: a `.pr-review`
        // the branch ships (a link to /dev/null, or to a file outside) would
        // receive these writes, so each step refuses one and makes the
        // directory itself (the second review of #2070).
        $this->assertSame(2, substr_count($workflow, '[ -n "$(git ls-files -- "${out}")" ]'));
        $this->assertSame(2, substr_count($workflow, '[ -L "${out}" ]'));
        $this->assertSame(2, substr_count($workflow, "\n          mkdir \"\${out}\"\n"));
        $this->assertStringNotContainsString('mkdir -p "${out}"', $workflow);
        // The eligibility checks read .pr-review/ now, so the evidence that
        // the diff was opened counts only diff.patch there (both jobs).
        $this->assertSame(2, substr_count($workflow, 'test("(^|/)\\\\.pr-review/diff\\\\.patch$")'));
        // A Glob or Grep names the folder in its pattern or glob as often as
        // in its path, with or without a slash (the third review of #2070).
        $this->assertSame(2, substr_count($workflow, '[.input.file_path, .input.path, .input.pattern, .input.glob]'));
        $this->assertSame(2, substr_count($workflow, '(($all | test("\\\\.pr-review")) | not)'));
        $this->assertSame(2, substr_count($workflow, 'or ((.name == "Read") and ($p | test('));
        preg_match_all('/--append-system-prompt "([^"]*)"/', $workflow, $prompts);
        $this->assertCount(2, $prompts[1]);
        foreach ($prompts[1] as $prompt) {
            $this->assertStringContainsString('.pr-review/', $prompt);
            $this->assertStringContainsString('head.txt', $prompt);
            $this->assertStringContainsString('Bash is refused whole', $prompt);
        }
    }

    /**
     * Step 1 of the command stops the whole review when it believes Claude
     * has already commented, and two things on every pull request here
     * look exactly like that: this workflow's own status comment, headed
     * "Claude review", and the maintainer's replies, which carry a Claude
     * Code signature. Neither is a review of the current diff.
     */
    public function testThePromptSaysTheStatusCommentIsNotAReview(): void
    {
        $args = self::claudeArgs();

        $this->assertStringContainsString(
            '--append-system-prompt',
            $args,
            'Nothing tells the reviewer that the status comment below is written by the workflow, so its '
            . 'first step can read it as "Claude has already commented" and stop.',
        );
        $this->assertStringContainsString(
            'not by Claude',
            $args,
            'The sentence that answers the already-commented gate has been reworded away.',
        );
        $this->assertStringContainsString(
            'fresh review of every push',
            $args,
            'The per-push guarantee `synchronize` exists for is no longer stated to the reviewer.',
        );
        // Issue #1160: the run that stopped had found Claude's own inline
        // comments on an EARLIER head, which the sentence above did not name.
        $this->assertStringContainsString(
            'comments Claude left on an earlier commit of this pull request review that commit, not this head',
            $args,
            'Nothing tells the reviewer that its own inline comments on an earlier head are no reason to stop.',
        );
    }

    /**
     * A run that keeps no transcript cannot explain itself. That is not a
     * preference: three rounds of fixes to the issue triage could not find
     * its cause because no run kept one, and the first that did explained
     * it in a line. This review had the same hole for 105 runs.
     */
    public function testTheTranscriptSurvivesTheRun(): void
    {
        [$review] = self::jobs();

        $this->assertMatchesRegularExpression(
            '/^\s+show_full_output:\s*true\s*$/m',
            $review,
            'With the full output hidden, the only account of what the reviewer did is the summary line, '
            . 'and the summary line is what said "success" 105 times.',
        );
    }

    /**
     * The verdict rests on these, and a missing step output in GitHub
     * Actions is the empty string rather than an error — so an output
     * dropped here would not fail anything, it would quietly make the
     * status job's tests compare against nothing.
     */
    public function testTheRunPublishesWhatItActuallyDid(): void
    {
        [$review] = self::jobs();

        $outputs = [
            'evidence', 'turns', 'denials', 'denied_tools', 'denials_other',
            'agent_calls', 'subagents_spawned', 'subagents_completed',
            // Added 2026-09-20. The first three numbers said a run had
            // stopped part-way through and nothing more, so answering
            // "why" meant opening the transcript by hand — 35 times in
            // ten days. `background` is the cause in every truncated run
            // recorded here, `gone` separates an agent that failed from
            // one still reading, and `nested` names the one case where
            // the orchestrator was not the one who had to collect.
            'subagents_background', 'subagents_nested', 'subagents_gone',
        ];

        foreach ($outputs as $output) {
            $this->assertMatchesRegularExpression(
                '/^\s+' . preg_quote($output, '/') . ':\s*\$\{\{\s*steps\.evidence\.outputs\./m',
                $review,
                'The review job no longer publishes `' . $output . '`, which the status job reads to decide '
                . 'whether a review happened.',
            );
        }
    }

    /**
     * The jq program the evidence step reads the transcript with, lifted
     * out of the workflow so a test can run it. Every other assertion here
     * reads the file as text; this one runs the thing itself, because what
     * it is being asked is what the reader DOES with a shape, which no
     * amount of string matching answers.
     */
    private static function jqProgram(): string
    {
        $workflow = self::workflow();
        $opens = strpos($workflow, "if ! jq -r '");

        self::assertIsInt($opens, 'The evidence step no longer reads the transcript with jq.');

        $start = $opens + strlen("if ! jq -r '");
        // The program ends where its arguments begin, and the first of
        // those is the decided-refusal list — see
        // testTheDecidedRefusalsAreReadByTheVerdictRatherThanOnlyByAReader,
        // which is what fails first if that argument is dropped.
        $closes = strpos($workflow, "' --arg deliberate", $start);

        self::assertIsInt($closes, 'The jq program is no longer closed where this test expects to find its end.');

        return substr($workflow, $start, $closes - $start);
    }

    /**
     * Runs that program over a one-message transcript carrying
     * `$subagentStats`, and returns the `key=value` lines it wrote.
     *
     * @param  array<string, mixed>|null $subagentStats null omits the key entirely
     * @return array<string, string>
     */
    private static function evidenceFor(?array $subagentStats): array
    {
        $result = [
            'type' => 'result',
            'subtype' => 'success',
            'is_error' => false,
            'num_turns' => 5,
            'permission_denials' => [],
            'total_cost_usd' => 0.1,
        ];

        if ($subagentStats !== null) {
            $result['subagent_stats'] = $subagentStats;
        }

        return self::evidenceForTranscript([$result]);
    }

    /**
     * Runs the reader over a whole transcript — the messages the SDK writes,
     * in order — and returns the `key=value` lines it wrote.
     *
     * @param  list<array<string, mixed>> $messages
     * @return array<string, string>
     */
    private static function evidenceForTranscript(array $messages): array
    {
        $transcript = tempnam(sys_get_temp_dir(), 'claude-review-transcript-');
        $program = tempnam(sys_get_temp_dir(), 'claude-review-filter-');

        self::assertIsString($transcript);
        self::assertIsString($program);

        try {
            file_put_contents($transcript, (string) json_encode($messages));
            file_put_contents($program, self::jqProgram());

            $output = [];
            $status = 0;
            // The real declaration, not a stand-in: a program run without
            // the argument the workflow passes it is not the program the
            // workflow runs.
            exec(
                'jq -r -f ' . escapeshellarg($program)
                . ' --arg deliberate ' . escapeshellarg(implode(',', self::deliberateDenials()))
                . ' ' . escapeshellarg($transcript) . ' 2>&1',
                $output,
                $status,
            );

            self::assertSame(
                0,
                $status,
                "The evidence reader died on this transcript instead of describing it:\n" . implode("\n", $output),
            );

            $evidence = [];

            foreach ($output as $line) {
                [$key, $value] = explode('=', $line, 2);
                $evidence[$key] = $value;
            }

            return $evidence;
        } finally {
            unlink($transcript);
            unlink($program);
        }
    }

    /**
     * The verdict chain itself, lifted out of the status job so a test can
     * run it, exactly as `jqProgram()` lifts the reader.
     *
     * It starts at `unreviewed=1` and stops where the chain stops deciding
     * and starts formatting a comment. Everything between those two points
     * is the decision; everything after it needs `gh`, a pull request and
     * a token, and none of that is what these assertions are about.
     */
    private static function verdictProgram(): string
    {
        [, $status] = self::jobs();

        $opens = strpos($status, 'unreviewed=1');
        self::assertIsInt($opens, 'The status job no longer starts from "assume nothing was reviewed".');

        $closes = strpos($status, '# `-` rather than an empty cell', $opens);
        self::assertIsInt(
            $closes,
            'The verdict chain no longer ends where this test expects. It reads from `unreviewed=1` to the '
            . 'first line of the comment formatting; if that boundary moved, this test is running either '
            . 'less than the decision or more than it.',
        );

        return "set -uo pipefail\n"
            . substr($status, $opens, $closes - $opens)
            . "\necho \"unreviewed=\${unreviewed}\"\necho \"verdict=\${verdict}\"\n";
    }

    /**
     * Runs that chain with one run's numbers in the environment, and
     * returns what it decided.
     *
     * @param  array<string, string> $evidence overrides for a complete review
     * @return array{verdict: string, unreviewed: string}
     */
    private static function verdictFor(array $evidence): array
    {
        $environment = [
            'REVIEW_RESULT' => 'success',
            'REVIEW_CONCLUSION' => 'success',
            'EVIDENCE' => 'present',
            'IS_ERROR' => 'false',
            'SUBTYPE' => 'success',
            'TURNS' => '30',
            'DENIALS' => '0',
            'DENIED_TOOLS' => '',
            'DENIALS_OTHER' => '0',
            'AGENT_CALLS' => '12',
            'SUBAGENTS_SPAWNED' => '12',
            'SUBAGENTS_COMPLETED' => '12',
            'SUBAGENTS_BACKGROUND' => '0',
            'SUBAGENTS_NESTED' => '0',
            'SUBAGENTS_GONE' => '0',
            'DIFF_READS' => '40',
            'DECLINED' => 'false',
            'RESULT_EXCERPT' => 'Found 2 issues, posted as inline comments.',
            'DELIBERATE_DENIALS' => implode(',', self::deliberateDenials()),
        ] + [];

        $environment = array_merge($environment, $evidence);

        $script = tempnam(sys_get_temp_dir(), 'claude-review-verdict-');
        self::assertIsString($script);

        try {
            file_put_contents($script, self::verdictProgram());

            $exported = '';

            foreach ($environment as $name => $value) {
                $exported .= $name . '=' . escapeshellarg($value) . ' ';
            }

            $output = [];
            $result = 0;
            exec('env ' . $exported . 'bash ' . escapeshellarg($script) . ' 2>&1', $output, $result);

            self::assertSame(
                0,
                $result,
                "The verdict chain died on these numbers instead of deciding:\n" . implode("\n", $output),
            );

            $decided = ['verdict' => '', 'unreviewed' => ''];

            foreach ($output as $line) {
                if (str_starts_with($line, 'unreviewed=')) {
                    $decided['unreviewed'] = substr($line, strlen('unreviewed='));
                }

                if (str_starts_with($line, 'verdict=')) {
                    $decided['verdict'] = substr($line, strlen('verdict='));
                }
            }

            return $decided;
        } finally {
            unlink($script);
        }
    }

    /**
     * THE ONE ASSERTION THAT RUNS THE DECISION RATHER THAN DESCRIBING IT.
     *
     * Every other test here reads the workflow as text and pins a shape,
     * which is what a regex can do; none of them could have told you what
     * this check SAYS about a given run. That gap is not academic: between
     * 2026-09-10 and 2026-09-20 this workflow went red 35 times in 300
     * runs, every sampled one of them on the launched-against-finished
     * comparison, and the comment it posted said "at least one was still
     * reading" whether the agent was reading, had failed or had been
     * killed. The cases below are real runs, by number, and each one
     * fixes both halves of the answer: the verdict and the flag.
     */
    public function testEachWayToReviewNothingGetsItsOwnVerdict(): void
    {
        $cases = [
            // Run 35513770169 on #403: every agent in the foreground, all
            // collected, five findings posted. The only shape that may
            // clear the flag.
            'a complete review' => [
                'evidence' => ['SUBAGENTS_SPAWNED' => '12', 'SUBAGENTS_COMPLETED' => '12', 'SUBAGENTS_BACKGROUND' => '1'],
                'expect' => 'Reviewed, nothing to report',
                'unreviewed' => '0',
            ],
            // Run 35514703160 on the same pull request, 38 seconds earlier
            // in the day: `run_in_background` was not set on either launch,
            // both agents started in the background, neither came back.
            'a run that stopped on the background default' => [
                'evidence' => ['AGENT_CALLS' => '2', 'SUBAGENTS_SPAWNED' => '2', 'SUBAGENTS_COMPLETED' => '0', 'SUBAGENTS_BACKGROUND' => '2'],
                'expect' => 'stopped part-way through',
                'unreviewed' => '1',
            ],
            // Run 35515224252: five of eight asked for the background
            // outright, two collected.
            'a run that asked for the background' => [
                'evidence' => ['AGENT_CALLS' => '8', 'SUBAGENTS_SPAWNED' => '8', 'SUBAGENTS_COMPLETED' => '2', 'SUBAGENTS_BACKGROUND' => '5', 'SUBAGENTS_NESTED' => '1'],
                'expect' => 'stopped part-way through',
                'unreviewed' => '1',
            ],
            // Run 35462506063: 155 launched, 154 collected, 9.08 USD,
            // findings posted. Red on purpose — see the branch itself.
            'a review that lost one agent in a hundred and fifty-five' => [
                'evidence' => ['AGENT_CALLS' => '155', 'SUBAGENTS_SPAWNED' => '155', 'SUBAGENTS_COMPLETED' => '154'],
                'expect' => 'stopped part-way through',
                'unreviewed' => '1',
            ],
            // Not the truncation, and it used to be reported as one.
            'agents that ended early' => [
                'evidence' => ['AGENT_CALLS' => '4', 'SUBAGENTS_SPAWNED' => '4', 'SUBAGENTS_COMPLETED' => '3', 'SUBAGENTS_GONE' => '1'],
                'expect' => 'without finishing',
                'unreviewed' => '1',
            ],
            // #208 again: the calls were made and refused, so nothing
            // started. Zero equals zero, which used to be green.
            'launches that started nothing' => [
                'evidence' => ['AGENT_CALLS' => '3', 'SUBAGENTS_SPAWNED' => '0', 'SUBAGENTS_COMPLETED' => '0'],
                'expect' => 'Nothing was launched',
                'unreviewed' => '1',
            ],
            'no launch attempted at all' => [
                'evidence' => ['AGENT_CALLS' => '0', 'SUBAGENTS_SPAWNED' => '0', 'SUBAGENTS_COMPLETED' => '0'],
                'expect' => 'The review agents never ran',
                'unreviewed' => '1',
            ],
            'a transcript this reader cannot count' => [
                'evidence' => ['SUBAGENTS_SPAWNED' => '-1', 'SUBAGENTS_COMPLETED' => '-1', 'SUBAGENTS_GONE' => '-1'],
                'expect' => 'Unverified',
                'unreviewed' => '1',
            ],
            'a tool refused outside the decided list' => [
                'evidence' => ['DENIALS' => '2', 'DENIALS_OTHER' => '2', 'DENIED_TOOLS' => 'Skill'],
                'expect' => 'A tool was refused',
                'unreviewed' => '1',
            ],
            'the action declining to run Claude at all' => [
                'evidence' => ['REVIEW_CONCLUSION' => ''],
                'expect' => 'Green without a review',
                'unreviewed' => '1',
            ],
            // Run 43150076305 on #1148 (issue #1160): two eligibility
            // agents launched and finished, nothing read, and a final
            // message saying so. Every count above agreed with itself.
            'a run that stopped after its eligibility checks' => [
                'evidence' => [
                    'AGENT_CALLS' => '2', 'SUBAGENTS_SPAWNED' => '2', 'SUBAGENTS_COMPLETED' => '2', 'TURNS' => '3',
                    'DIFF_READS' => '0', 'DECLINED' => 'true',
                    'RESULT_EXCERPT' => 'I must stop and not proceed with another review. No further action taken',
                ],
                'expect' => 'The reviewer declined to review',
                'unreviewed' => '1',
            ],
            // The same skip worded in a way the pattern does not know: the
            // transcript still shows the code was never opened.
            'a skip whose wording is new' => [
                'evidence' => [
                    'AGENT_CALLS' => '2', 'SUBAGENTS_SPAWNED' => '2', 'SUBAGENTS_COMPLETED' => '2', 'DIFF_READS' => '0',
                ],
                'expect' => 'never opened the code',
                'unreviewed' => '1',
            ],
            // And the wording alone is enough when something was read on
            // the way to deciding to stop.
            'a run that read a file and then said it stopped' => [
                'evidence' => ['DIFF_READS' => '1', 'DECLINED' => 'true', 'RESULT_EXCERPT' => 'Skipping this review.'],
                'expect' => 'its final message says it stopped: « Skipping this review. »',
                'unreviewed' => '1',
            ],
            'a transcript that cannot say whether the code was read' => [
                'evidence' => ['DIFF_READS' => '-1', 'DECLINED' => ''],
                'expect' => 'did not say whether any of them read the code',
                'unreviewed' => '1',
            ],
        ];

        foreach ($cases as $label => $case) {
            $decided = self::verdictFor($case['evidence']);

            $this->assertStringContainsString(
                $case['expect'],
                $decided['verdict'],
                'On ' . $label . ' the check says something else: ' . $decided['verdict'],
            );

            $this->assertSame(
                $case['unreviewed'],
                $decided['unreviewed'],
                'On ' . $label . ' the check '
                . ($case['unreviewed'] === '0' ? 'refuses to go green' : 'goes green')
                . ', which is the opposite of what this run showed.',
            );
        }
    }

    /**
     * Issue #1160, read off a transcript rather than handed to the verdict
     * as numbers: what the eligibility-only run of 43150076305 recorded —
     * two `Agent` launches, a `gh pr view` from each, a final message
     * refusing to go on — and a real review beside it.
     */
    public function testTheReaderTellsAnEligibilitySkipFromAReview(): void
    {
        if (shell_exec('command -v jq') === null) {
            self::markTestSkipped('jq is not installed, so the evidence reader cannot be run here.');
        }

        $use = static fn (string $name, array $input): array => [
            'type' => 'assistant',
            'message' => ['content' => [['type' => 'tool_use', 'name' => $name, 'input' => $input]]],
        ];
        $result = static fn (string $said): array => [
            'type' => 'result',
            'subtype' => 'success',
            'is_error' => false,
            'num_turns' => 3,
            'permission_denials' => [],
            'result' => $said,
            'subagent_stats' => [
                'spawned' => 2, 'completed' => 2, 'started_in_background' => 0, 'spawned_by_subagents' => 0,
                'failed' => 0, 'killed' => ['parent' => 0, 'user' => 0, 'system' => 0],
            ],
        ];

        $skip = self::evidenceForTranscript([
            $use('Agent', [
                'description' => 'Check eligibility',
                'prompt' => 'Is this PR closed, a draft, or already reviewed?',
            ]),
            $use('Bash', ['command' => 'gh pr view 1148 --comments']),
            $use('Agent', ['description' => 'Check eligibility again', 'prompt' => '…']),
            $use('Bash', ['command' => 'gh pr view 1148 --json state,isDraft']),
            $result("Claude has already left substantive review comments on this PR.\nI must stop and not proceed "
                . 'with another review. No further action taken.'),
        ]);

        $this->assertSame('0', $skip['diff_reads'], 'a `gh pr view` is not a reading of the code');
        $this->assertSame('true', $skip['declined']);
        $this->assertStringStartsWith(
            'Claude has already left substantive review comments on this PR. I must stop',
            $skip['result_excerpt']
        );

        $review = self::evidenceForTranscript([
            $use('Agent', ['description' => 'Find bugs', 'prompt' => '…']),
            $use('Bash', ['command' => 'gh pr diff 1148']),
            $use('Bash', ['command' => 'git diff origin/main...HEAD -- scripts/release.sh']),
            $use('Read', ['file_path' => 'scripts/release.sh']),
            $use('Grep', ['pattern' => 'run_gate']),
            $result('Found 1 issue, posted as an inline comment.'),
        ]);

        $this->assertSame('4', $review['diff_reads']);
        $this->assertSame('false', $review['declined']);

        // `gh pr diff` named inside another command's argument is not a
        // reading of the diff, and a word that merely contains `git show`
        // is not one either.
        $lookalike = self::evidenceForTranscript([
            $use('Bash', ['command' => 'echo "run gh pr diff later"']),
            $use('Bash', ['command' => 'gh pr view 1 --json body']),
            $result('Done.'),
        ]);
        $this->assertSame('0', $lookalike['diff_reads']);
    }

    /**
     * The cause, in the one place a reader will see it. A truncated run
     * and a complete one differ by which agents started in the background
     * and by nothing else this check records — so a verdict that says
     * "stopped part-way through" without that number sends whoever reads
     * it to the transcript, which is where the last ten days went.
     */
    public function testTheTruncationVerdictNamesItsCause(): void
    {
        $decided = self::verdictFor([
            'AGENT_CALLS' => '8',
            'SUBAGENTS_SPAWNED' => '8',
            'SUBAGENTS_COMPLETED' => '2',
            'SUBAGENTS_BACKGROUND' => '5',
        ]);

        $this->assertStringContainsString(
            'started in the background',
            $decided['verdict'],
            'The truncation verdict no longer says how many agents started in the background, so it names '
            . 'the symptom and not the cause.',
        );

        $this->assertStringContainsString(
            '5',
            $decided['verdict'],
            'The truncation verdict carries no count of backgrounded agents.',
        );
    }

    /**
     * THE STATUS JOB DECIDES "DID THEY ALL COME BACK" BY COMPARING TWO
     * NUMBERS, so any pair that is equal reaches the branch that claims a
     * review happened — and `-2` equals `-2`, as does `1.5`. Testing the
     * transcript's counts for `number` alone would let a `subagent_stats`
     * this reader does not understand agree with itself into "Reviewed,
     * nothing to report", which is the failure the whole reader exists to
     * stop, arriving through the very field added to stop it. Anything
     * that is not a count has to become the `-1` the status job already
     * knows how to refuse. (CodeRabbit, PR #209.)
     */
    public function testAMalformedSubagentCountIsRefusedRatherThanBelieved(): void
    {
        if (shell_exec('command -v jq') === null) {
            self::markTestSkipped('jq is not installed, so the evidence reader cannot be run here.');
        }

        $real = self::evidenceFor(['spawned' => 3, 'completed' => 2]);

        $this->assertSame('3', $real['subagents_spawned'], 'A genuine count no longer survives the reader.');
        $this->assertSame('2', $real['subagents_completed'], 'A genuine count no longer survives the reader.');

        $malformed = [
            'equal negatives' => ['spawned' => -2, 'completed' => -2],
            'equal fractions' => ['spawned' => 1.5, 'completed' => 1.5],
            'counts as strings' => ['spawned' => '3', 'completed' => '3'],
            'counts as null' => ['spawned' => null, 'completed' => null],
            'no counts at all' => [],
            'no subagent_stats' => null,
        ];

        foreach ($malformed as $label => $stats) {
            $evidence = self::evidenceFor($stats);

            $this->assertSame(
                ['-1', '-1'],
                [$evidence['subagents_spawned'], $evidence['subagents_completed']],
                'With ' . $label . ' the reader published something other than "unreadable". Equal values '
                . 'agree with each other, and agreement is what the status job reads as a finished review.',
            );
        }
    }

    /**
     * A failed review is exactly the one whose numbers matter. Without
     * `if: always()` the evidence step is skipped on failure, every output
     * arrives empty, and the status job cannot tell "it broke" from "it
     * found nothing".
     */
    public function testTheEvidenceIsReadEvenWhenTheReviewFails(): void
    {
        [$review] = self::jobs();

        $matched = preg_match('/id: evidence\n(.*?)\n        env:/s', $review, $found);

        self::assertSame(1, $matched, 'The step that reads the run back is gone, or no longer carries `id: evidence`.');

        $this->assertStringContainsString(
            'if: always()',
            $found[1],
            'The evidence step is skipped when the review fails, so the run that most needs explaining is '
            . 'the one that explains nothing.',
        );
    }

    /**
     * A rename on one side of the two jobs is invisible: the reader
     * silently becomes the empty string. So every value the status job
     * reads back must be one the review job publishes.
     */
    public function testEveryValueTheStatusJobReadsIsOnePublishedByTheReview(): void
    {
        [$review, $status] = self::jobs();

        preg_match_all('/needs\.review\.outputs\.([a-z_]+)/', $status, $read);
        preg_match_all('/^      ([a-z_]+):\s*\$\{\{\s*steps\./m', $review, $published);

        $read = array_values(array_unique($read[1]));
        sort($read);
        $published = $published[1];

        $this->assertNotEmpty($read, 'The status job reads nothing back from the review job any more.');

        foreach ($read as $name) {
            $this->assertContains(
                $name,
                $published,
                'The status job reads `needs.review.outputs.' . $name . '`, which the review job does not '
                . 'publish. GitHub resolves that to the empty string and the verdict is decided against '
                . 'nothing.',
            );
        }
    }

    /**
     * THE OTHER HALF OF THE FIX. A reader that can only ever report good
     * news is the failure it was built to catch, one level up.
     */
    public function testTheStatusJobGoesRedWhenNoReviewCanBeShown(): void
    {
        [, $status] = self::jobs();

        $this->assertStringContainsString(
            'unreviewed=1',
            $status,
            'The status job no longer starts from "no review has been shown to have happened".',
        );
        $this->assertStringContainsString(
            'exit 1',
            $status,
            'The status job cannot fail any more, so a review that never ran is once again a green check '
            . 'and a comment saying so.',
        );
    }

    /**
     * REVIEWING A REPOSITORY MEANS COUNTING THINGS IN IT. The first run
     * that ever got past its opening call (#217) was refused nineteen
     * shell commands, and not one of them was a `gh` call or a diff: they
     * were `grep`, `ls`, `find`, `wc`, `jq` — checking a document's claims
     * against the code, which is the work. Issue #2045 moved that reading
     * back to the tools the permission engine checks by path — `Grep`,
     * `Glob`, `Read` — because `cat`, `grep`, `head` and the others print
     * /proc/self/environ as readily as a source file — and later the whole
     * shell, `ls` and `wc` included (`wc --files0-from`).
     */
    public function testTheReviewerCanCountWhatItReads(): void
    {
        $args = self::claudeArgs();

        foreach (['Read', 'Glob', 'Grep'] as $tool) {
            $this->assertMatchesRegularExpression(
                '/--allowedTools "(?:[^"]*,)?' . preg_quote($tool, '/') . '(?:,[^"]*)?"/',
                $args,
                'The reviewer lost `' . $tool . '`, with which it checks a document against the repository.',
            );
        }
    }

    /**
     * THE OTHER BRANCH THE STEWARD SKILL OFFERS: "grant it in
     * `claude_args`, or say in this file why it must stay denied."
     *
     * `python3 -c` and `php -r` are arbitrary code execution — granting
     * them is granting `Bash` whole under another spelling — and this job
     * holds the maintainer's subscription token and `id-token: write`
     * while reading the one input this repository does not control. So
     * they stay denied, and the file has to say so, or the next person to
     * see them in `denied_tools` grants them to make a red go away.
     */
    public function testWhatStaysDeniedIsWrittenDown(): void
    {
        [$review] = self::jobs();

        $this->assertStringNotContainsString(
            'Bash(python3',
            self::claudeArgs(),
            'The reviewer has been granted `python3`, which runs anything. That is `Bash` whole, in a job '
            . 'holding CLAUDE_CODE_OAUTH_TOKEN and reading an untrusted diff.',
        );
        $this->assertStringNotContainsString(
            'Bash(php',
            self::claudeArgs(),
            'The reviewer has been granted `php`, which runs anything through `php -r`.',
        );
        $this->assertStringContainsString(
            'CLAUDE_CODE_OAUTH_TOKEN',
            $review,
            'The reason the interpreters stay denied is no longer written next to the list. Without it the '
            . 'next refusal in `denied_tools` reads as an oversight to be granted.',
        );
    }

    /**
     * WHY THE VERDICT COUNTS REFUSALS OUTSIDE `Bash` RATHER THAN ALL OF
     * THEM. Every tool on the allowlist is granted whole except `Bash`,
     * which is granted command by command on purpose — so a refused shell
     * line is the allowlist working, and a refusal of anything else is a
     * gap in this file.
     *
     * #217 is what the old rule cost: 16 agents launched, 16 finished,
     * 6.46 USD, five findings posted on the diff — reported as "not a
     * review" because it had also tried nineteen exploratory one-liners
     * and then done without them. A check that cries wolf over its first
     * real review is a check people learn to skip, which is how one dies.
     * `Skill` on #208 is the case that must stay red, and does.
     */
    public function testOnlyARefusalOutsideBashDisqualifiesTheReview(): void
    {
        [, $status] = self::jobs();

        $matched = preg_match('/elif \[\[ "\$\{DENIALS_OTHER\}" != "0" \]\]; then/', $status);

        $this->assertSame(
            1,
            $matched,
            'The verdict no longer turns on refusals outside `Bash`. Reading `DENIALS` instead marks every '
            . 'review that explored with a shell one-liner as no review at all.',
        );

        $this->assertMatchesRegularExpression(
            '/\| Tool calls refused \|/',
            $status,
            'The refusal row is gone. It is what named `Skill` on #208, which is how the reviewer’s real '
            . 'defect was found — demoting it from the verdict must not remove it from the report.',
        );
    }

    /**
     * LAUNCHED IS NOT FINISHED, and the gap between them is a third way to
     * review nothing that the first two signals cannot see.
     *
     * On #208 the reviewer spawned three agents, collected two, and ended
     * its turn on "Waiting for the background diff-summary agent to
     * complete before proceeding to the parallel review step". A subagent
     * runs in the background unless the caller says otherwise, and waiting
     * for one by ending a turn works in a session somebody can resume;
     * nothing resumes a workflow run, so the SDK closed it `subtype:
     * success` with no comment posted. Agents launched said 3, and with
     * the tools that run had been refused now granted, refusals would say
     * 0 — the two signals of 2026-09-07 would both have passed it.
     */
    public function testAnUnfinishedReviewIsNotAReview(): void
    {
        [, $status] = self::jobs();

        $this->assertStringContainsString(
            'SUBAGENTS_COMPLETED',
            $status,
            'The status job no longer reads how many review agents came back, so a run that stopped '
            . 'half-way through the diff is once again indistinguishable from one that finished it.',
        );

        // The comparison is arithmetic rather than a string inequality
        // since 2026-09-20 — `completed != spawned` was also true for an
        // agent that failed or was killed, and said "still reading" about
        // all three. What must not change is that a run with anything
        // still in flight cannot reach the green branch, and
        // testEachWayToReviewNothingGetsItsOwnVerdict is what proves it by
        // running the chain. This assertion holds the shape underneath:
        // the subtraction, and the fact that it is a strict `> 0`.
        $matched = preg_match(
            '/elif \[\[ \$\(\( SUBAGENTS_SPAWNED - SUBAGENTS_COMPLETED - SUBAGENTS_GONE \)\) -gt 0 \]\]; then/',
            $status,
            $found,
        );

        $this->assertSame(
            1,
            $matched,
            'Nothing compares the review agents launched against the ones that came back, so the verdict '
            . 'can again read "Reviewed, nothing to report" over a run that ended mid-review. The agents '
            . 'that ended early are subtracted because they are a different failure with a different '
            . 'sentence — never because a run may lose some of them.',
        );
    }

    /**
     * The mitigation for the same failure, on the other side of the same
     * run. It asks a model to remember something, so it is not the guard —
     * the comparison above is — but a reviewer told to wait for its agents
     * does not reach that guard in the first place.
     */
    public function testTheReviewerIsToldNotToWaitOnABackgroundAgent(): void
    {
        $this->assertStringContainsString(
            'run_in_background',
            self::claudeArgs(),
            'The prompt no longer tells the reviewer to wait for the agents it launches. Subagents start '
            . 'in the background, and a turn ended waiting for one ends this run — nothing will wake it.',
        );
    }

    /**
     * Exactly one branch may clear the flag, and it is the one that just
     * said a review happened. A second `unreviewed=0` anywhere else is how
     * this guard gets quietly repealed by somebody making a red build go
     * away.
     */
    public function testOnlyAFinishedReviewClearsTheFlag(): void
    {
        [, $status] = self::jobs();

        $this->assertSame(
            1,
            substr_count($status, 'unreviewed=0'),
            'More than one branch of the verdict clears the unreviewed flag. Only the branch that can show '
            . 'agents ran and no tool was refused may do that.',
        );

        $verdict = strpos($status, 'Reviewed, nothing to report');
        $cleared = strpos($status, 'unreviewed=0');

        self::assertIsInt($verdict, 'The verdict for a review that found nothing is gone.');
        self::assertIsInt($cleared, 'Nothing clears the unreviewed flag, so the check can never be green.');

        $this->assertLessThan(
            $cleared,
            $verdict,
            'The flag is cleared before the branch that claims a review happened, so some other outcome '
            . 'clears it too.',
        );
    }

    /**
     * A red job whose comment never got written says only that something
     * went wrong here. The comment is the part that says what.
     */
    public function testTheCommentIsWrittenBeforeTheJobFails(): void
    {
        [, $status] = self::jobs();

        // The LAST write against the FIRST exit, in that order on purpose:
        // a second `exit 1` inserted above the comment would leave a later
        // one below it, and reading the last exit would call that fine.
        $posted = strrpos($status, 'issues/${PR_NUMBER}/comments');
        $failed = strpos($status, 'exit 1');

        self::assertIsInt($posted, 'The status job no longer posts a comment.');
        self::assertIsInt($failed, 'The status job no longer fails on an unreviewed pull request.');

        $this->assertLessThan(
            $failed,
            $posted,
            'The job fails before writing its comment, so the pull request carries a red check and no '
            . 'explanation of it.',
        );
    }

    /**
     * The reason the two jobs are separate at all. `pull-requests: write`
     * in the review job would hand the write permission to the step that
     * runs a model over a pull request head this repository does not
     * control.
     */
    public function testTheReviewerStillHoldsNoWritePermission(): void
    {
        // The two `permissions:` blocks, in file order, rather than the two
        // halves of self::jobs(): a job's documentation sits above its key,
        // so the prose introducing the status job — which quotes the very
        // permission being looked for — falls on the review job's side of
        // that split. Reading the block itself is what makes this assertion
        // about the grant rather than about a sentence describing it.
        $matched = preg_match_all(
            '/\n    permissions:\n((?:      [^\n]*\n|      #[^\n]*\n|\n)+)/',
            self::workflow(),
            $blocks,
        );

        // Five since the security pass (issue #1926): review, status, then
        // security-scope, security and security-status, in that order.
        $this->assertSame(
            5,
            $matched,
            'This workflow no longer declares exactly five `permissions:` blocks, one per job. Either a job '
            . 'lost its block — in which case it silently inherits the repository default — or a new job '
            . 'appeared that this test has never looked at.',
        );

        // The same split for the security pass: the job that runs Claude
        // writes nothing, the one that reads the file list writes nothing,
        // and only the one that runs no model posts the comment.
        foreach ([2 => 'security-scope', 3 => 'security'] as $index => $job) {
            $this->assertStringNotContainsString(
                'write',
                str_replace('id-token: write', '', $blocks[1][$index]),
                "The {$job} job has been granted a write permission; only security-status may write.",
            );
        }
        $this->assertStringContainsString(
            'pull-requests: write',
            $blocks[1][4],
            'The security status job can no longer write the comment that says what the pass did.',
        );

        $review = $blocks[1][0];

        $this->assertStringContainsString(
            'pull-requests: read',
            $review,
            'The review job no longer declares its read-only access to pull requests.',
        );
        $this->assertStringNotContainsString(
            'pull-requests: write',
            $review,
            'The review job has been granted write access to pull requests. That permission belongs to the '
            . 'status job, which runs no model, and it is why there are two jobs.',
        );
        $this->assertStringContainsString(
            'pull-requests: write',
            $blocks[1][1],
            'The status job can no longer write the comment that says whether a review happened.',
        );
        $this->assertStringContainsString(
            'actions: read',
            $blocks[1][1],
            'The status job can no longer read the review job\'s timestamps. That endpoint answers without '
            . 'this permission on a public repository, so the job would keep working here and stop the day '
            . 'the repository turns private — before it has written its comment.',
        );
    }

    /**
     * `permission_denials_count` is the ACTION's console summary, computed
     * in base-action/src/run-claude-sdk.ts as
     * `resultMsg.permission_denials?.length ?? 0`. The execution file is
     * written from the RAW SDK messages a few lines later, and those carry
     * the `permission_denials` ARRAY and no count at all.
     *
     * Reading the console's field name out of the file yields null, which
     * this step turns into `-1`, and the status job would have called every
     * clean review a refusal — a check red on every pull request forever,
     * naming no tool. CodeRabbit caught it on the pull request that added
     * this file.
     */
    public function testTheRefusalCountComesFromTheArrayTheSdkActuallyWrites(): void
    {
        [$review] = self::jobs();

        $this->assertStringContainsString(
            'has("permission_denials")',
            $review,
            'The evidence step no longer reads the `permission_denials` array the SDK writes.',
        );
        $this->assertStringNotContainsString(
            '$r.permission_denials_count',
            $review,
            'The evidence step reads `permission_denials_count` off the execution file. That field exists '
            . 'only in the action\'s console summary; the file carries the array. The read returns null, '
            . 'and every clean review is reported as a refusal.',
        );
    }

    /**
     * The evidence step runs under `set -euo pipefail` inside the job that
     * owns the one required check on `main`. A jq that dies on an
     * unexpected shape would fail the step, fail the job, and block every
     * merge — over a reader that could not read a transcript.
     */
    public function testAnUnreadableTranscriptCannotFailTheRequiredCheck(): void
    {
        [$review] = self::jobs();

        $this->assertStringContainsString(
            'if ! jq -r',
            $review,
            'The evidence extraction is no longer guarded, so a transcript this step cannot parse fails the '
            . 'review job itself — turning the required check red over the reader rather than the review.',
        );

        $guarded = strpos($review, 'if ! jq -r');
        $appended = strpos($review, 'cat evidence.env');

        self::assertIsInt($appended, 'The evidence step no longer appends what jq produced.');
        $this->assertLessThan(
            $appended,
            $guarded,
            'The outputs are appended before jq has been shown to succeed, so a half-written extraction can '
            . 'still reach the status job.',
        );
    }

    /**
     * A REFUSAL IS RED UNLESS IT WAS DECIDED, and "decided" needs
     * somewhere to be written that the verdict actually reads.
     *
     * It did not have one. The refusal count excluded the single literal
     * `Bash`, and every other tool's reason lived in a comment — so each
     * tool decided after `Bash` was decided where the check could not see
     * it, and the check called three working reviews "not a review" over
     * three different tools in three pull requests: `Bash` on #224,
     * `Write` on #260, `WebFetch` on #259 (issue #261). Three in a row is
     * a series, and naming a fourth tool in the `jq` would only have
     * added a term to it.
     */
    public function testTheDecidedRefusalsAreReadByTheVerdictRatherThanOnlyByAReader(): void
    {
        [$review] = self::jobs();

        $this->assertNotEmpty(
            self::deliberateDenials(),
            'The list of decided refusals is empty, so every refusal counts as a gap — including the '
            . '`Bash` lines the allowlist refuses on purpose, on every review.',
        );

        $this->assertStringContainsString(
            '--arg deliberate "${DELIBERATE_DENIALS:-}"',
            $review,
            'The evidence step no longer passes the decided refusals to `jq`, so the count it publishes '
            . 'is taken against something other than what this file declared.',
        );

        $this->assertStringContainsString(
            '($deliberate | split(",")',
            $review,
            'The `jq` filter no longer reads the decided refusals as a list. A single hard-coded tool name '
            . 'in its place is what issue #261 was: correct for one tool and one pull request at a time.',
        );

        $this->assertDoesNotMatchRegularExpression(
            '/select\(\. != "Bash"\)/',
            $review,
            'The refusal count is filtering on a hard-coded `Bash` again. Every tool decided after it '
            . 'would be counted as a gap this file forgot, which is the defect, not the fix.',
        );
    }

    /**
     * `Write` AND `WebFetch` ARE REFUSED, NOT GRANTED, and that is a
     * decision rather than an omission.
     *
     * Issue #261 left the choice open and run 34260813534 settled it: the
     * two `Write` calls it was refused were both a throwaway script to
     * check string literals against a file, in a run of twenty-three
     * refusals that also included `python3`, a heredoc, a loop and a pipe.
     * Granting `Write` would have cleared two of twenty-three and left the
     * review red at the next loop — the reviewer did not need to write, it
     * needed to run code, and that is the thing this job will not grant.
     *
     * `WebFetch` is not the same call at all: a file in a throwaway
     * workspace is inert, an outbound request to a URL the agent chose,
     * from a job holding CLAUDE_CODE_OAUTH_TOKEN and `id-token: write`
     * while reading an untrusted diff, is an exfiltration channel.
     *
     * **Each of the two is named here with its pair**, because a pair is
     * one decision and half of one is what the list already cost: `Edit`
     * is the other door into `Write`, `WebSearch` the other door out of
     * `WebFetch`, and a list that pins only one half of each lets the
     * other be dropped with this test still green — which is the accident
     * this very change repairs.
     */
    public function testTheToolsThatStayRefusedAreNotQuietlyGrantedInstead(): void
    {
        $args = self::claudeArgs();
        $decided = self::deliberateDenials();

        foreach (['Write', 'Edit', 'WebFetch', 'WebSearch', 'ScheduleWakeup', 'Monitor'] as $tool) {
            $this->assertContains(
                $tool,
                $decided,
                'The refusal of `' . $tool . '` is no longer declared, so the next review that asks for it '
                . 'goes red as a gap in this file rather than as the decision it is.',
            );
        }

        $this->assertDoesNotMatchRegularExpression(
            '/--allowedTools "[^"]*\bWebFetch\b/',
            $args,
            '`WebFetch` has been granted. This job holds the maintainer\'s subscription token and '
            . '`id-token: write` while reading a diff anybody can write, and an outbound request to a URL '
            . 'the agent chose is the one refusal in this file that cannot be traded for convenience.',
        );

        $this->assertDoesNotMatchRegularExpression(
            '/--allowedTools "[^"]*\bWebSearch\b/',
            $args,
            '`WebSearch` has been granted, and it is `WebFetch`\'s refusal under another name: a query '
            . 'leaves this job for something the agent chose, and the diff it is reading can choose it.',
        );

        $this->assertDoesNotMatchRegularExpression(
            '/--allowedTools "[^"]*\bScheduleWakeup\b/',
            $args,
            '`ScheduleWakeup` has been granted. A workflow run is one-shot: there is no later turn to '
            . 'schedule, and a reviewer that reaches for one ends the run with its agents still reading.',
        );

        $this->assertDoesNotMatchRegularExpression(
            '/--allowedTools "[^"]*\bMonitor\b/',
            $args,
            '`Monitor` has been granted, and it is the same refusal as `ScheduleWakeup` under another '
            . 'name: arranging to be called back later, in a run nothing calls back. Issue #300 is what '
            . 'happens when only one of the two is closed.',
        );
    }

    /**
     * THE OTHER HALF OF ISSUE #262, and the cheap half. The guard that
     * catches a truncated review is the launched-against-finished
     * comparison above; this is what stops the reviewer reaching that
     * guard in the first place.
     *
     * `ScheduleWakeup` appeared in the tool list of every truncated run of
     * 2026-09-08 — 7 agents launched and 3 collected, twice on the same
     * commit — and in neither of the two complete reviews of the same day.
     * A reviewer that schedules a wake-up has ended its turn, and nothing
     * wakes a workflow up: the SDK closes the run a success with four
     * agents still reading. Telling it so costs a sentence.
     *
     * **It happened again on 2026-09-10, and that is why the sentence
     * names two tools.** Run 34447638775 stopped at 7 launched and 3
     * finished — the same figures — with `ScheduleWakeup` absent from its
     * tool list entirely and `Monitor` in its place, the only refusal of
     * that run outside the decided list (issue #300). Refusing a tool by
     * name had closed the door taken first rather than the behaviour, and
     * the behaviour is one sentence: nothing will wake this run up, so do
     * not stop. A THIRD name on a truncated pass means this assertion, and
     * the list it reads, should stop being an enumeration.
     */
    public function testTheReviewerIsToldWhyItCannotScheduleAWakeUp(): void
    {
        $args = self::claudeArgs();

        $this->assertStringContainsString(
            'ScheduleWakeup and Monitor are not granted and cannot help you',
            $args,
            'The prompt no longer tells the reviewer that arranging to be called back later cannot work '
            . 'here. That is what every truncated review of 2026-09-08 and 2026-09-10 did instead of '
            . 'waiting for its agents — under two different tool names.',
        );

        // The two names above are the spellings already met; this is the
        // rule they are spellings OF. Without it the prompt would still
        // pass the assertion above while saying nothing at all about a
        // third tool, which is precisely how #262's fix left #300 open.
        $this->assertStringContainsString(
            'Any other way of arranging to be called back later is the same mistake under a third name',
            $args,
            'The prompt names the refused tools but no longer states the rule behind them. An enumeration '
            . 'only covers what somebody has already met: the general sentence is the only part that can '
            . 'reach a tool nobody has seen truncate a review yet.',
        );

        foreach (self::deliberateDenials() as $tool) {
            if ($tool === 'Bash') {
                // Granted command by command, and the prompt says which
                // shapes are refused rather than naming the tool itself.
                continue;
            }

            $this->assertStringContainsString(
                $tool,
                $args,
                'The prompt never mentions `' . $tool . '`, which this workflow refuses on purpose. A '
                . 'refusal the reviewer cannot anticipate costs it the turns it spends rediscovering it — '
                . 'six tries at one question, on run 34260813534.',
            );
        }
    }

    /**
     * **The status comment is looked up among a bot's comments, never among
     * everybody's** (issue #1138).
     *
     * The status job finds « its » comment by the marker it writes, then
     * REWRITES whatever it found with the workflow's token — which can edit
     * any comment in the repository. Looked up in every comment, a person
     * who types the marker on a pull request has their own comment
     * overwritten by the review's status, or makes the status be written
     * somewhere other than the bot's comment. The comment is the bot's:
     * its author is of type `Bot`, which is also how
     * `issue-fixed-comment.yml` and `external-sources-check.yml` already
     * look for theirs.
     */
    public function testTheStatusCommentIsLookedUpAmongABotsCommentsOnly(): void
    {
        [, $status] = self::jobs();

        $lookup = 'select(.user.type == \"Bot\") | select(.body | contains(\"${MARKER}\"))';
        $this->assertStringContainsString(
            $lookup,
            $status,
            'The status job searches every comment on the pull request for its marker, whoever wrote it, and '
            . 'then overwrites the one it finds with a token that can edit any comment in the repository. Keep '
            . 'only the comments whose author is a Bot.',
        );

        // And no second lookup by the marker that skipped the author.
        $this->assertSame(
            substr_count($status, 'contains(\"${MARKER}\")'),
            substr_count($status, $lookup),
            'A search for the status marker does not restrict itself to a bot\'s comments.',
        );
    }
}
