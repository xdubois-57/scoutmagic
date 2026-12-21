<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The security pass of the pull request review (issue #1926).
 *
 * `Claude review` hunts bugs and departures from CLAUDE.md; it had no
 * security instruction of this project's own, and two audit findings
 * (#1900, part B of #1914) arrived through pull requests it had read. A
 * second pass now reads every pull request that touches a sensitive zone
 * against `.claude/skills/security-checklist/SKILL.md`.
 *
 * Each assertion below names one edit that would leave that pass looking
 * wired while doing nothing: a checklist that lost its questions, a
 * trigger that no longer matches the zones the checklist names, a prompt
 * that no longer asks for the verdict the status job reads, a reader that
 * stopped reading the transcript. Like ClaudeReviewIsVerifiableTest, it
 * proves the mechanism is wired, never that a given pass was any good.
 */
final class SecurityReviewIsWiredTest extends TestCase
{
    private const WORKFLOW = '.github/workflows/claude-review.yml';
    private const CHECKLIST = '.claude/skills/security-checklist/SKILL.md';

    private static function read(string $relative): string
    {
        $contents = file_get_contents(dirname(__DIR__, 2) . '/' . $relative);

        self::assertIsString($contents, $relative . ' is unreadable');
        self::assertNotSame('', trim($contents), $relative . ' is empty');

        return $contents;
    }

    /** The security section of the workflow: from its heading to the end. */
    private static function section(): string
    {
        $parts = explode("\n  # ─── THE SECURITY PASS (issue #1926)", self::read(self::WORKFLOW), 2);

        self::assertCount(2, $parts, 'The workflow no longer carries the security pass under its heading.');

        return $parts[1];
    }

    /** One job of the section, from its key to the next job's. */
    private static function job(string $name): string
    {
        $matched = preg_match(
            '/\n  ' . preg_quote($name, '/') . ":\n(.*?)(?=\n  [a-z][a-z-]*:\n|\\z)/s",
            self::section(),
            $found,
        );

        self::assertSame(1, $matched, "The security section has no `{$name}` job.");

        return $found[1];
    }

    /** A top-level env expression, as PCRE: the workflow writes it for `grep -E`. */
    private static function trigger(string $name): string
    {
        $matched = preg_match('/^  ' . $name . ": '((?:[^']|'')*)'$/m", self::read(self::WORKFLOW), $found);

        self::assertSame(1, $matched, "`{$name}` is no longer a single-quoted top-level env value.");

        return '/' . str_replace(['/', "''"], ['\/', "'"], $found[1]) . '/';
    }

    public function testTheChecklistHoldsItsSixteenQuestions(): void
    {
        $checklist = self::read(self::CHECKLIST);

        $this->assertStringStartsWith("---\nname: security-checklist\n", $checklist);
        for ($question = 1; $question <= 16; $question++) {
            $this->assertMatchesRegularExpression(
                '/^' . $question . '\. \*\*/m',
                $checklist,
                "Question {$question} is gone from the checklist, or no longer reads as a numbered question.",
            );
        }
        // Each question carries the issue that shows it going wrong: a
        // question without its example is a rule nobody can check.
        $this->assertGreaterThanOrEqual(16, preg_match_all('/\*\(#\d+/', $checklist));
    }

    public function testWritingAgentsAreSentToTheChecklist(): void
    {
        $this->assertStringContainsString(self::CHECKLIST, self::read('AGENTS.md'));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function paths(): iterable
    {
        yield 'a module manifest' => ['modules/rental/module.json', true];
        yield 'the router' => ['core/Http/Router.php', true];
        yield 'a route registrar' => ['core/Page/TextPageRouteRegistrar.php', true];
        yield 'a module controller' => ['modules/rental/src/Controller/RentalRequestController.php', true];
        yield 'a core controller' => ['core/Http/Controller/AuthController.php', true];
        yield 'core/Security' => ['core/Security/CsrfGuard.php', true];
        yield 'core/File' => ['core/File/FileRepository.php', true];
        yield 'core/Mail' => ['core/Mail/MailService.php', true];
        yield 'core/Notification' => ['core/Notification/NotificationService.php', true];
        yield 'core/Maintenance' => ['core/Maintenance/Task/AutoBackupHandler.php', true];
        yield 'core/Scheduler' => ['core/Scheduler/TaskContext.php', true];
        yield 'an inbound-mail consumer' => ['modules/finance/src/Mail/FinanceMessageConsumer.php', true];
        yield 'the web entry point' => ['public/index.php', true];
        yield 'the cron entry point' => ['public/cron.php', true];
        yield 'the scheduler bootstrap' => ['public/scheduler-bootstrap.php', true];
        yield 'a workflow' => ['.github/workflows/checks.yml', true];
        yield 'the policy' => ['SECURITY.md', true];
        yield 'a service' => ['modules/rental/src/Service/RentalBookingService.php', false];
        yield 'a template' => ['modules/rental/views/public/request.html.twig', false];
        yield 'a help topic' => ['modules/rental/help/locations-demande.md', false];
        yield 'a test' => ['tests/Modules/Rental/Booking/BillingIdentityTest.php', false];
        yield 'a stylesheet' => ['public/assets/css/app.css', false];
    }

    #[DataProvider('paths')]
    public function testTheTriggerMatchesTheZonesTheChecklistNames(string $path, bool $sensitive): void
    {
        $this->assertSame(
            $sensitive,
            preg_match(self::trigger('SECURITY_SENSITIVE_PATHS'), $path) === 1,
            $sensitive
                ? "{$path} is a sensitive zone in the checklist and would not reach the security pass."
                : "{$path} is no sensitive zone, and would lengthen its pull request for nothing.",
        );
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function lines(): iterable
    {
        yield 'an AI call' => ['+        $response = $this->llm->complete(new LlmRequest($prompt));', true];
        yield 'a program' => ['+        $process = proc_open($command, $spec, $pipes);', true];
        yield 'a bare exec' => ['+        exec($command, $output);', true];
        yield 'Imagick' => ['+        $image = new \Imagick($path);', true];
        yield 'ffmpeg' => ['-        $cmd = "ffmpeg -i " . $source;', true];
        yield 'raw output' => ['+    {{ body|raw }}', true];
        yield 'innerHTML' => ['+    node.innerHTML = html;', true];
        yield "PDO's exec" => ['+        $this->pdo->exec(\'DELETE FROM sessions\');', false];
        yield 'a static exec' => ['+        Database::exec($sql);', false];
        yield 'a nullsafe exec' => ['+        $statement?->exec($sql);', false];
        yield 'a JS regex exec' => ['+    const match = pattern.exec(text);', false];
        yield 'an ordinary line' => ['+        $total = $price * $nights;', false];
    }

    #[DataProvider('lines')]
    public function testTheContentTriggerCatchesWhatNoPathShows(string $line, bool $sensitive): void
    {
        $this->assertSame($sensitive, preg_match(self::trigger('SECURITY_SENSITIVE_CONTENT'), $line) === 1);
    }

    public function testThePassRunsOnlyWhereTheScopeFoundAZone(): void
    {
        $scope = self::job('security-scope');
        $this->assertStringContainsString('SECURITY_SENSITIVE_PATHS', $scope);
        $this->assertStringContainsString('SECURITY_SENSITIVE_CONTENT', $scope);
        // A file whose patch GitHub left out cannot be read for content,
        // so it counts rather than slips through.
        $this->assertStringContainsString('.patch == null and .changes > 0', $scope);

        $security = self::job('security');
        $this->assertStringContainsString('needs: [settle, security-scope]', $security);
        $this->assertStringContainsString("if: needs.security-scope.outputs.touched == 'true'", $security);
    }

    public function testThePassReadsTheChecklistAndEndsOnTheVerdictTheStatusJobReads(): void
    {
        $security = self::job('security');
        $status = self::job('security-status');

        $this->assertStringContainsString(self::CHECKLIST, $security);
        $this->assertStringContainsString('`SECURITY-VERDICT: none` or `SECURITY-VERDICT: N findings`', $security);
        $this->assertStringContainsString('^SECURITY-VERDICT:\ (none|([0-9]+)\ findings?)$', $status);
        // Read wherever it stands in the message, not on its first line
        // only: the first real run summed up first and concluded after.
        $this->assertStringContainsString("grep -E '^SECURITY-VERDICT:' | tail -n 1", $status);
        // A pass that does not say what it found is not « no finding ».
        $this->assertStringContainsString('ended without its verdict line', $status);
    }

    public function testThePassPostsInlineAndLaunchesNoAgent(): void
    {
        $matched = preg_match('/--allowedTools "([^"]*)"/', self::job('security'), $found);
        $this->assertSame(1, $matched);
        $tools = explode(',', $found[1]);

        $this->assertContains('mcp__github_inline_comment__create_inline_comment', $tools);
        $this->assertContains('Read', $tools);
        foreach (['Task', 'Agent', 'Write', 'Edit', 'WebFetch', 'WebSearch', 'Bash'] as $refused) {
            $this->assertNotContains($refused, $tools, "{$refused} is granted to the security pass.");
        }
    }

    public function testAGreenVerdictNeedsTheCodeReadAndTheThreadsPosted(): void
    {
        $security = self::job('security');
        $status = self::job('security-status');

        // The pass is told to Read the checklist, which the shared reader
        // counts as reading the code: the job counts reads of anything else.
        $this->assertStringContainsString('code_reads=', $security);
        $this->assertStringContainsString('.claude/skills/', $security);
        $this->assertStringContainsString('"${CODE_READS:--1}" == "0"', $status);
        // The count the pass says must be the threads that were posted:
        // a finding that failed to post holds nothing.
        $this->assertStringContainsString('posted=', $security);
        $this->assertStringContainsString('(.is_error // false) | not', $security);
        $this->assertStringContainsString('"${BASH_REMATCH[2]:-}" != "${POSTED:--1}"', $status);
        // A renamed file is judged by where it came from too.
        $this->assertStringContainsString('.previous_filename // empty', self::job('security-scope'));
    }

    public function testThePassIsReadByTheReviewsOwnReader(): void
    {
        $workflow = self::read(self::WORKFLOW);
        $security = self::job('security');

        $this->assertStringContainsString('run: &read-run-evidence |', $workflow);
        $this->assertStringContainsString('run: *read-run-evidence', $security);
        // Its decided refusals are the review's plus the agents it does
        // not grant — never a list of its own that could drift.
        $this->assertStringContainsString('DELIBERATE_DENIALS: ${{ env.DELIBERATE_DENIALS }},Task,Agent', $security);
    }

    public function testTheStatusCommentIsWrittenBeforeTheJobFails(): void
    {
        $status = self::job('security-status');

        $this->assertStringContainsString('<!-- claude-security-review-status -->', $status);
        $this->assertStringContainsString('if: always() && needs.security.result != \'skipped\'', $status);
        $posted = strpos($status, 'gh api -X POST');
        $failed = strpos($status, 'exit 1');
        $this->assertIsInt($posted);
        $this->assertIsInt($failed);
        $this->assertLessThan($failed, $posted, 'The job can fail before it has said why.');
    }

    public function testThePipelineDocumentDescribesThePass(): void
    {
        $doc = self::read('docs/quality-pipeline.md');

        $this->assertStringContainsString('### The security pass', $doc);
        $this->assertStringContainsString(self::CHECKLIST, $doc);
    }
}
