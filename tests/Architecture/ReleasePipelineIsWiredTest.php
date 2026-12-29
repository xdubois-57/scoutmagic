<?php

declare(strict_types=1);

namespace Tests\Architecture;

use Core\Maintenance\GitHubReleaseClient;
use PHPUnit\Framework\TestCase;

/**
 * The release pipeline is four workflow files and a shell script that no
 * compiler connects: checks.yml holds the gates, ci.yml and release.yml
 * both call it, release.yml builds the evidence pack and the draft
 * Release, scripts/release.sh finishes that draft, and release-cut.yml
 * runs that script on a runner for whoever cannot run it themselves. Each of them can be
 * edited into a shape that still runs and proves less — a gate dropped
 * from the release job's `needs:`, an evidence upload left without its
 * guard, a second workflow quietly growing its own copy of the gates — and
 * nothing would go red for it.
 *
 * Two of the assertions below are about damage rather than drift, and both
 * are stated in the files themselves:
 *
 *  - THE EVIDENCE PACK MUST NEVER BE A .zip. Every installed site takes the
 *    first Release asset whose name ends in .zip as the application
 *    (GitHubReleaseClient::selectZipAssetUrl() and bootstrap.php), GitHub
 *    sorts assets alphabetically, and those sites run the code they already
 *    have — so no fix in this repository reaches them before they install
 *    a tarball of test reports as ScoutMagic.
 *  - THE VERDICT JOB MUST WAIT FOR EVERYTHING. `All checks` exists so that
 *    one required status check can stand for every gate (issue #170); a
 *    `needs:` that stops listing the reusable workflow, or an `if:` that
 *    lets the job be skipped, turns it back into a check that is green
 *    while a gate is red.
 *
 * Deliberately line-based rather than YAML-parsed, for the reason
 * tests/Security/IssueTriageWorkflowPermissionsTest gives: no YAML parser
 * ships with this repository, and the files are small and hand-written.
 * The assertions fail closed — a restructured file fails rather than
 * passes.
 */
final class ReleasePipelineIsWiredTest extends TestCase
{
    private const CHECKS = '.github/workflows/checks.yml';
    private const CI = '.github/workflows/ci.yml';
    private const RELEASE = '.github/workflows/release.yml';
    private const CUT = '.github/workflows/release-cut.yml';
    private const RELEASE_SCRIPT = 'scripts/release.sh';

    private static function read(string $relativePath): string
    {
        $contents = file_get_contents(dirname(__DIR__, 2) . '/' . $relativePath);
        self::assertIsString($contents, $relativePath . ' is unreadable');

        return $contents;
    }

    /**
     * The part of a file that starts at one marker.
     *
     * Guarded rather than `(int) strpos(...)`, which is 0 when the marker
     * is GONE — so the slice becomes the whole file, every assertion below
     * finds its needle somewhere else in it, and the test passes over a
     * block that no longer exists. That is this repository's own worst
     * failure mode (docs/quality-pipeline.md § The failure mode this
     * repository keeps meeting) reproduced inside the test written to
     * prevent it.
     */
    private static function sliceFrom(string $relativePath, string $marker): string
    {
        $contents = self::read($relativePath);
        $at = strpos($contents, $marker);
        self::assertNotFalse($at, $relativePath . ' no longer contains ' . trim($marker));

        return substr($contents, $at);
    }

    /**
     * Top-level job ids of a workflow file: two-space-indented keys under
     * `jobs:`, in order.
     *
     * @return list<string>
     */
    private static function jobIds(string $workflow): array
    {
        $contents = self::read($workflow);
        $jobsAt = strpos($contents, "\njobs:\n");
        self::assertNotFalse($jobsAt, $workflow . ' has no jobs: block');
        preg_match_all('/^  ([a-z][a-z0-9-]*):\s*$/m', substr($contents, $jobsAt), $matches);

        return $matches[1];
    }

    // ── The gates live once, and both pipelines call them ────────────────

    public function testBothPipelinesCallTheSameReusableGates(): void
    {
        foreach ([self::CI, self::RELEASE] as $workflow) {
            $this->assertStringContainsString(
                'uses: ./.github/workflows/checks.yml',
                self::read($workflow),
                $workflow . ' no longer calls checks.yml — the gates would drift from the other pipeline'
            );
            // Without it SONAR_TOKEN never reaches the sonarqube job, which
            // then fails at authentication on every same-repository run.
            $this->assertStringContainsString('secrets: inherit', self::read($workflow), $workflow . ' does not pass the secrets through');
        }

        $checks = self::read(self::CHECKS);
        $this->assertStringContainsString("on:\n  workflow_call:", $checks, 'checks.yml is no longer a reusable workflow');
        $this->assertStringContainsString("      evidence:\n", $checks, 'checks.yml lost its evidence input');
        $this->assertStringNotContainsString("\n  push:", $checks, 'checks.yml must run only when called — a direct trigger would run every gate twice');
    }

    /**
     * The gates and SonarCloud, by job id. A job that moves back
     * into ci.yml or release.yml is a gate one of the two pipelines no
     * longer runs.
     */
    public function testEveryGateIsInTheReusableWorkflow(): void
    {
        $expected = [
            'php-static', 'test', 'test-report', 'database-mariadb', 'database-mariadb-report',
            'javascript-tests', 'e2e-tests', 'e2e-report', 'authorization-matrix', 'dast-passive',
            'security', 'sonarqube',
        ];

        $this->assertSame($expected, self::jobIds(self::CHECKS));
        $this->assertSame(['checks', 'all-checks'], self::jobIds(self::CI), 'ci.yml carries only the call and the verdict');
    }

    public function testSonarCloudIsSkippedOnAnEvidenceRun(): void
    {
        $sonar = self::sliceFrom(self::CHECKS, "\n  sonarqube:\n");

        // A tag push is not a branch SonarCloud should analyse; release.yml
        // reads the analysis of the same commit back instead.
        $this->assertStringContainsString('!inputs.evidence', $sonar);
        $this->assertStringContainsString('scripts/sonar-evidence.php', self::read(self::RELEASE));
    }

    /**
     * Every evidence upload is guarded, named `evidence-*`, and the
     * release job collects exactly that pattern. An upload without the
     * guard runs on every pull request; one outside the pattern never
     * reaches the pack.
     */
    public function testEvidenceUploadsAreGuardedAndCollectedByOnePattern(): void
    {
        $checks = self::read(self::CHECKS);
        preg_match_all('/name: (evidence-[a-z0-9-]+(?:\$\{\{ matrix\.os \}\})?)\n/', $checks, $names);
        $this->assertGreaterThanOrEqual(7, count($names[1]), 'fewer evidence artifacts than gates');
        $this->assertContains('evidence-database-mariadb-${{ matrix.os }}', $names[1]);
        $this->assertStringContainsString('os: [ubuntu-24.04, ubuntu-26.04]', $checks);
        foreach (['ubuntu-24.04', 'ubuntu-26.04'] as $image) {
            $this->assertStringContainsString(
                'evidence-database-mariadb-' . $image . '/phpunit-mariadb.xml',
                self::read(self::RELEASE)
            );
        }

        $steps = preg_split('/\n      - name: /', $checks) ?: [];
        foreach ($steps as $step) {
            if (!str_contains($step, 'name: evidence-')) {
                continue;
            }
            $this->assertStringContainsString(
                'if: ${{ inputs.evidence }}',
                $step,
                'an evidence upload runs without the evidence guard: ' . strtok($step, "\n")
            );
        }

        $release = self::read(self::RELEASE);
        $this->assertStringContainsString("pattern: evidence-*\n", $release);
        $this->assertStringContainsString('with:\n      evidence: true', str_replace("\n", '\n', $release), 'release.yml does not ask for evidence');
    }

    // ── The verdict job: one required check standing for every gate ──────

    public function testTheVerdictJobNeedsTheGatesAndAlwaysRuns(): void
    {
        $verdict = self::sliceFrom(self::CI, "\n  all-checks:\n");

        $this->assertStringContainsString('name: All checks', $verdict, 'the required-check name changed; the ruleset lists it by name');
        $this->assertStringContainsString('needs: [checks]', $verdict);
        // Without always(), a failed gate leaves this job SKIPPED, which a
        // ruleset reads as "expected" rather than as red.
        $this->assertStringContainsString('if: always()', $verdict);
        $this->assertStringContainsString('needs.checks.result', $verdict);
        $this->assertStringContainsString('exit 1', $verdict);
    }

    // ── The release workflow: gates first, then the pack, then a draft ───

    public function testTheReleaseJobRunsOnlyAfterEveryOtherJob(): void
    {
        $release = self::read(self::RELEASE);
        $ids = self::jobIds(self::RELEASE);
        $this->assertContains('release', $ids);
        $others = array_values(array_diff($ids, ['release']));

        preg_match('/\n  release:\n.*?needs: \[([^\]]+)\]/s', $release, $needs);
        $this->assertNotEmpty($needs, 'the release job has no needs:');
        $needed = array_map('trim', explode(',', $needs[1]));
        sort($needed);
        sort($others);
        $this->assertSame($others, $needed, 'a job in release.yml is not waited for by the release job — its failure would not stop the draft');
    }

    public function testTheReleaseWorkflowIsStartedByATagAndCreatesADraft(): void
    {
        $release = self::read(self::RELEASE);

        $this->assertStringContainsString("  push:\n    tags:\n      - 'v*'", $release);
        $this->assertStringContainsString('workflow_dispatch:', $release, 'the rehearsal trigger is gone — a change to this file could only be tested by cutting a version');
        $this->assertStringContainsString("if: \${{ github.ref_type == 'tag' }}", $release, 'a dispatch run on a branch must never create a Release — only a run on a tag may');
        $this->assertMatchesRegularExpression('/gh release create .*\n\s+--draft/s', $release, 'the Release is not created as a draft');
        $this->assertStringContainsString('actions/attest-build-provenance', $release, 'the pack is no longer signed');
        $this->assertStringContainsString('SHA256SUMS', $release);
        $this->assertStringContainsString('manifest.json', $release);
    }

    public function testTheEvidencePackIsNeverAZip(): void
    {
        $release = self::read(self::RELEASE);
        // The whole line: the name carries a `${{ … }}` expression with spaces in it.
        preg_match('/EVIDENCE_ASSET: (.+)$/m', $release, $asset);
        $this->assertNotEmpty($asset, 'release.yml no longer names the evidence asset in EVIDENCE_ASSET');
        $this->assertStringEndsWith('.tar.gz', $asset[1]);
        $this->assertStringStartsWith('evidence-', $asset[1]);

        $script = self::read(self::RELEASE_SCRIPT);
        $this->assertStringContainsString('EVIDENCE_ASSET="evidence-${TAG}.tar.gz"', $script, 'release.sh expects a different evidence asset name than release.yml produces');
    }

    /**
     * The trap the naming rule protects against, demonstrated on the real
     * selector: with a `.zip` evidence pack, every installed site would
     * download the test reports as the application.
     */
    public function testWhyTheEvidencePackMustNotBeAZip(): void
    {
        $safe = [
            ['name' => 'bootstrap.php', 'browser_download_url' => 'https://example.com/bootstrap.php'],
            ['name' => 'evidence-v1.0.42.tar.gz', 'browser_download_url' => 'https://example.com/evidence.tar.gz'],
            ['name' => 'release-v1.0.42.zip', 'browser_download_url' => 'https://example.com/release.zip'],
        ];
        $this->assertSame('https://example.com/release.zip', GitHubReleaseClient::selectZipAssetUrl($safe));

        $trap = $safe;
        $trap[1] = ['name' => 'evidence-v1.0.42.zip', 'browser_download_url' => 'https://example.com/evidence.zip'];
        $this->assertSame(
            'https://example.com/evidence.zip',
            GitHubReleaseClient::selectZipAssetUrl($trap),
            'if this ever stops picking the evidence archive, the selector changed — and installed sites still run the old one'
        );
    }

    public function testTheReleaseWorkflowHoldsOnlyThePermissionsItNeeds(): void
    {
        $release = self::read(self::RELEASE);

        $this->assertStringContainsString("\npermissions:\n  contents: read\n", $release, 'the workflow default is not read-only');
        // Only the job that creates the Release and signs the pack may write.
        $this->assertSame(1, substr_count($release, 'contents: write'));
        $this->assertSame(1, substr_count($release, 'id-token: write'));
        $this->assertSame(1, substr_count($release, 'attestations: write'));
        foreach (['issues: write', 'pull-requests: write', 'security-events: write', 'packages: write'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $release, $forbidden . ' has no business in the release workflow');
        }
    }

    /**
     * The `github-security-evidence` job's text, from its id to the next job.
     *
     * Guarded like sliceFrom(): a job that has been renamed must fail the
     * test that reads it, not turn it into an assertion over nothing.
     */
    private static function securityEvidenceJob(): string
    {
        $release = self::read(self::RELEASE);
        $start = strpos($release, "\n  github-security-evidence:\n");
        self::assertNotFalse($start, 'release.yml no longer has a github-security-evidence job');
        $end = strpos($release, "\n  sonar-evidence:\n", $start);
        self::assertNotFalse($end, 'release.yml no longer has a sonar-evidence job after the security one');

        return substr($release, $start, $end - $start);
    }

    /**
     * The shell of the verdict step, dedented, ready to run with `bash`.
     */
    private static function securityVerdictScript(): string
    {
        $job = self::securityEvidenceJob();
        $at = strpos($job, "      - name: Refuse a release with an open security alert\n");
        self::assertNotFalse($at, 'the security verdict step is gone');
        $step = substr($job, $at);
        $run = strpos($step, "        run: |\n");
        self::assertNotFalse($run, 'the security verdict step has no run block');

        $lines = [];
        foreach (explode("\n", substr($step, $run + strlen("        run: |\n"))) as $line) {
            if ($line !== '' && !str_starts_with($line, '          ')) {
                break;
            }
            $lines[] = substr($line, 10);
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * Issue #831. The evidence pack carried `dependabot-open-alerts.json`
     * as an UNAVAILABLE marker because the job never asked for the
     * `vulnerability-alerts` scope, so the signed pack attested that one of
     * its own sources had not been read.
     */
    public function testTheSecurityEvidenceJobAsksForTheDependabotScope(): void
    {
        $job = self::securityEvidenceJob();

        $this->assertStringContainsString(
            "      vulnerability-alerts: read\n",
            $job,
            'without this scope the Dependabot alerts come back as "Resource not accessible by integration"'
        );
        // Read-only, and only that: the job records, it never changes anything.
        $this->assertStringNotContainsString('vulnerability-alerts: write', $job);
    }

    /**
     * Runs the verdict step's real shell against hand-made evidence files.
     *
     * @return array{int, string} exit code and combined output
     */
    private static function runSecurityVerdict(string $codeql, string $dependabot): array
    {
        // The verdict script calls jq. Without it `$(jq …)` yields '' inside
        // a `[ … ]` test, whose status `set -e` ignores, and '' is "not an
        // array": the refusal case would pass without the detection ever
        // running. A guard that fails, not skips: a skipped test proves less.
        exec('command -v jq', $unused, $jqMissing);
        if ($jqMissing !== 0) {
            self::fail('jq is required by the verdict script and by this test; install it rather than skip it.');
        }

        $directory = sys_get_temp_dir() . '/release_verdict_' . uniqid();
        mkdir($directory . '/evidence', 0700, true);
        file_put_contents($directory . '/evidence/codeql-open-alerts.json', $codeql);
        file_put_contents($directory . '/evidence/dependabot-open-alerts.json', $dependabot);
        file_put_contents($directory . '/verdict.sh', self::securityVerdictScript());

        $output = [];
        $code = 0;
        exec('cd ' . escapeshellarg($directory) . ' && bash verdict.sh 2>&1', $output, $code);

        foreach (glob($directory . '/evidence/*') ?: [] as $file) {
            unlink($file);
        }
        unlink($directory . '/verdict.sh');
        rmdir($directory . '/evidence');
        rmdir($directory);

        return [$code, implode("\n", $output)];
    }

    public function testAnUnreadableDependabotSourceRefusesTheRelease(): void
    {
        $unavailable = '{"status":"UNAVAILABLE","reason":"gh: Resource not accessible by integration (HTTP 403)","read_by_hand":"https://example.test"}';

        [$code, $output] = self::runSecurityVerdict('[]', $unavailable);

        $this->assertSame(1, $code, 'a release went out over a Dependabot source nobody read: ' . $output);
        $this->assertStringContainsString('dependabot-open-alerts', $output);
        $this->assertStringContainsString('not readable', $output);
    }

    public function testAReadableCleanSecurityEvidenceLetsTheReleaseGo(): void
    {
        [$code, $output] = self::runSecurityVerdict('[]', '[]');

        $this->assertSame(0, $code, $output);
    }

    public function testAnOpenDependabotAlertStillRefusesTheRelease(): void
    {
        $open = '[{"number":7,"package":"left-pad","severity":"high","summary":"x","html_url":"https://example.test/7"}]';

        [$code, $output] = self::runSecurityVerdict('[]', $open);

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('a release must not ship over one', $output);
    }

    /**
     * Only Dependabot is made mandatory: the ticket is about the one source
     * whose scope was missing, and an unreadable code-scanning source keeps
     * being a statement about the token rather than a finding.
     */
    public function testAnUnreadableCodeScanningSourceIsStillOnlyAWarning(): void
    {
        $unavailable = '{"status":"UNAVAILABLE","reason":"x","read_by_hand":"https://example.test"}';

        [$code, $output] = self::runSecurityVerdict($unavailable, '[]');

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('codeql-open-alerts: not readable by this run', $output);
    }

    /**
     * The two evidence jobs are JUDGES, not recorders, and both refuse
     * after uploading what they found.
     *
     * A pack that recorded an open vulnerability or a failing Quality
     * Gate while the Release went out anyway would be worse than no pack:
     * it would carry the proof that nobody read it. Both refusals also
     * repeat a check the local gate already made minutes earlier, which
     * is the entire reason a second judge on a machine nobody configured
     * by hand is worth having.
     */
    public function testTheEvidenceJobsRefuseRatherThanOnlyRecord(): void
    {
        $release = self::read(self::RELEASE);

        // An open alert stops the release; a call the token cannot make
        // does not — that is a statement about this run, not a finding,
        // and the local gate treats it the same way.
        $this->assertStringContainsString('Refuse a release with an open security alert', $release);
        $this->assertStringContainsString('open alert(s) — a release must not ship over one', $release);
        $this->assertStringContainsString("!= \"array\"", $release, 'the UNAVAILABLE marker is no longer told apart from a finding');

        // Both uploads survive their own job's refusal: a refusal is
        // exactly when somebody wants to read the reports.
        $uploads = preg_split('/\n      - name: Upload the evidence/', $release) ?: [];
        $this->assertGreaterThanOrEqual(3, count($uploads), 'release.yml no longer uploads its own evidence');
        foreach (array_slice($uploads, 1) as $upload) {
            $this->assertStringContainsString(
                'if: always()',
                $upload,
                'an evidence upload is skipped when its job refuses, so the report explaining the refusal is lost'
            );
        }

        $this->assertStringContainsString(
            'sonarEvidenceReleaseRefusals',
            self::read('scripts/sonar-evidence.php'),
            'the SonarCloud evidence no longer refuses an analysis that may not ship'
        );
    }

    // ── The script on a runner: release-cut.yml ──────────────────────────

    /**
     * The shell of every `run:` step of a workflow, without the YAML
     * around it.
     */
    private static function runBlocks(string $workflow): string
    {
        $blocks = self::runBlocksOf(self::read($workflow));
        self::assertNotSame('', $blocks, $workflow . ' has no run step');

        return $blocks;
    }

    /**
     * Every spelling of a `run:` step, not only the one this file uses
     * most: a block scalar (`run: |`, `run: >-`), a one-line command
     * (`run: composer install`), and either of them written on the step's
     * own dash (`- run: …`). A guard that reads the shell of a workflow
     * and cannot see one of those forms forbids nothing in it.
     */
    private static function runBlocksOf(string $yaml): string
    {
        $blocks = '';
        $indent = null;
        foreach (explode("\n", $yaml) as $line) {
            if ($indent !== null) {
                if ($line === '' || strlen($line) - strlen(ltrim($line)) > $indent) {
                    $blocks .= $line . "\n";
                    continue;
                }
                $indent = null;
            }
            if (preg_match('/^(\s*(?:- )?)run:\s*(.*)$/', $line, $found) !== 1) {
                continue;
            }
            if (preg_match('/^[|>][+-]?\d*\s*(?:#.*)?$/', $found[2]) === 1) {
                // The column of the `run` key itself: after the dash, when
                // there is one, since the block is indented deeper than that.
                $indent = strlen($found[1]);
            } elseif ($found[2] !== '') {
                $blocks .= $found[2] . "\n";
            }
        }

        return $blocks;
    }

    public function testTheShellOfAWorkflowIsReadInEveryFormAStepCanTake(): void
    {
        $yaml = <<<'YAML'
            jobs:
              one:
                steps:
                  - name: Block
                    run: |
                      echo block-literal
                      echo second-line
                  - name: Folded
                    run: >-
                      echo block-folded
                  - name: One line
                    run: echo single-line
                  - run: echo dash-single-line
                  - run: |
                      echo dash-block
                    env:
                      NOT_SHELL: env-value
                  - name: After
                    uses: some/action@v1
                    with:
                      not-shell: with-value
            YAML;

        $shell = self::runBlocksOf($yaml);

        foreach (['block-literal', 'second-line', 'block-folded', 'single-line', 'dash-single-line', 'dash-block'] as $command) {
            $this->assertStringContainsString($command, $shell, 'a run step written this way is invisible to the guards: ' . $command);
        }
        foreach (['env-value', 'with-value', 'some/action'] as $notShell) {
            $this->assertStringNotContainsString($notShell, $shell, 'what follows a run block is read as part of it');
        }

        // And on the real file: its two one-line steps are among what the
        // guards below read.
        $cut = self::runBlocks(self::CUT);
        $this->assertStringContainsString('composer install --prefer-dist --no-progress', $cut);
        $this->assertStringContainsString("npm ci\n", $cut);
    }

    /**
     * A release is cut by one script. The workflow that runs it on a
     * runner must stay a way of RUNNING it: the day it grows a check of
     * its own, a release cut from a cloud session and one cut from a
     * machine are judged by different rules.
     */
    public function testTheCutWorkflowRunsTheScriptAndJudgesNothingItself(): void
    {
        $cut = self::read(self::CUT);
        $runs = self::runBlocks(self::CUT);

        $this->assertStringContainsString('./scripts/release.sh "${args[@]}"', $runs);
        $this->assertStringContainsString('args=(--on-runner)', $runs, 'without --on-runner the script pushes VERSION to main and waits for a workflow nothing starts');
        $this->assertStringNotContainsString('uses: ./.github/workflows/checks.yml', $cut, 'the gates are called by ci.yml and release.yml; a third caller is a third verdict');
        foreach (['vendor/bin/phpunit', 'vendor/bin/phpstan', 'npm test', 'npm run', 'composer audit', 'npm audit', 'check-sonar-release', 'sonar-evidence', 'gh release'] as $own) {
            $this->assertStringNotContainsString($own, $runs, 'release-cut.yml runs `' . $own . '` itself — that belongs to scripts/release.sh, where a local release reaches it too');
        }
    }

    public function testTheCutWorkflowIsStartedByHandAndOnlyOnMain(): void
    {
        $cut = self::read(self::CUT);

        $this->assertStringContainsString("\non:\n  workflow_dispatch:\n", $cut);
        foreach (["\n  push:", "\n  pull_request", "\n  schedule:", "\n  workflow_run:", "\n  workflow_call:", "\n  issue"] as $trigger) {
            $this->assertStringNotContainsString($trigger, $cut, 'a release must never start by itself: ' . trim($trigger));
        }
        $this->assertStringContainsString('"${REF}" != "refs/heads/main"', self::runBlocks(self::CUT), 'a run dispatched off main is no longer refused by name');
        // Two releases at once would compute the same version; one
        // cancelled between the tag and the publication leaves a tag
        // pointing at a draft nobody finishes.
        $this->assertStringContainsString("concurrency:\n  group: release-cut\n  cancel-in-progress: false\n", $cut);
        // git describe needs the tags: a shallow checkout reads v0.0.0.
        $this->assertStringContainsString("fetch-depth: 0\n", $cut);
    }

    /**
     * The notes are free text written by whoever dispatched the run. An
     * input interpolated into a script is that text executed.
     */
    public function testNoInputOfTheCutWorkflowIsInterpolatedIntoAShell(): void
    {
        $this->assertStringNotContainsString('${{', self::runBlocks(self::CUT));
        $this->assertStringContainsString('NOTES: ${{ inputs.notes }}', self::read(self::CUT));
        $this->assertStringContainsString('"${RUNNER_TEMP}/release-notes.md"', self::runBlocks(self::CUT), 'a notes file inside the checkout is an untracked change, which the CI gate refuses');
    }

    public function testTheCutWorkflowHoldsThePermissionsTheGatesNeedAndNoOthers(): void
    {
        $cut = self::read(self::CUT);

        $this->assertStringContainsString("\npermissions:\n  contents: read\n", $cut, 'the workflow default is not read-only');
        // One per job: the release, and the tag recovery.
        $this->assertSame(2, substr_count($cut, "\n      contents: write\n"));
        // Dispatching release.yml on the tag.
        $this->assertSame(1, substr_count($cut, "\n      actions: write\n"));
        // What makes this the full security gate rather than the degraded
        // one a session gets: both alert sources actually read.
        $this->assertStringContainsString("      security-events: read\n", $cut);
        $this->assertStringContainsString("      vulnerability-alerts: read\n", $cut);
        $this->assertStringContainsString("      checks: read\n", $cut);
        $this->assertStringContainsString('SONAR_TOKEN: ${{ secrets.SONAR_TOKEN }}', $cut, 'the SonarQube gate fails closed without its token');
        foreach (['issues: write', 'pull-requests: write', 'security-events: write', 'id-token: write', 'packages: write', 'PROJECTS_TOKEN', 'CLAUDE_CODE_OAUTH_TOKEN'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $cut, $forbidden . ' has no business in the cut workflow');
        }
    }

    /**
     * Every bypass the script accepts can be asked of the workflow, and
     * the workflow passes nothing the script does not accept. Read out of
     * the script, so a ninth gate makes this red until it has its input.
     */
    public function testEveryBypassFlagOfTheScriptHasItsInputAndNoOther(): void
    {
        preg_match_all('/^\s*(--skip-[a-z-]+)\)\s*SKIP_/m', self::read(self::RELEASE_SCRIPT), $accepted);
        $this->assertNotSame([], $accepted[1]);
        $cut = self::read(self::CUT);
        $runs = self::runBlocks(self::CUT);

        foreach ($accepted[1] as $flag) {
            $input = str_replace('-', '_', substr($flag, 2));
            $this->assertStringContainsString("\n      " . $input . ":\n", $cut, 'no input for ' . $flag);
            $this->assertStringContainsString(
                'if [ "${' . strtoupper($input) . '}" = "true" ]; then args+=(' . $flag . '); fi',
                $runs,
                $flag . ' is not passed when its input is set'
            );
        }

        preg_match_all('/args\+=\((--[a-z-]+)/', $runs, $passed);
        $known = array_merge($accepted[1], ['--minor', '--major', '--gates-only', '--notes-file']);
        $this->assertSame([], array_values(array_diff($passed[1], $known)), 'the workflow passes a flag the script does not have');
    }

    /**
     * The recovery from a red Release workflow deletes a tag. It must be
     * unable to delete one that anything was released from.
     */
    public function testTheTagRecoveryRefusesATagThatHasARelease(): void
    {
        $cut = self::read(self::CUT);
        $start = strpos($cut, "\n  discard-tag:\n");
        $end = strpos($cut, "\n  cut:\n");
        $this->assertNotFalse($start, 'release-cut.yml no longer has its discard-tag job');
        $this->assertNotFalse($end, 'release-cut.yml no longer has its cut job after the recovery one');
        $job = substr($cut, $start, $end - $start);

        $this->assertStringContainsString("if: \${{ inputs.discard_tag != '' }}", $job);
        $this->assertStringContainsString("if: \${{ inputs.discard_tag == '' }}", substr($cut, $end), 'a dispatch that discards a tag would also cut a release');
        $this->assertStringContainsString('=~ ^v[0-9]+\.[0-9]+\.[0-9]+$', $job, 'any ref could be deleted, dev-latest included');
        // The list endpoint: releases/tags/<tag> does not see a draft.
        $this->assertStringContainsString('releases?per_page=100&page=${page}', $job, 'only the first hundred releases are read');
        $guard = 'if grep -qxF -- "${TAG}" <<< "${released}"; then';
        $this->assertStringContainsString($guard, $job);
        $deleteAt = strpos($job, 'gh api -X DELETE');
        $this->assertNotFalse($deleteAt);
        $this->assertGreaterThan(strpos($job, $guard), $deleteAt, 'the tag is deleted before the check that protects a Release');
        $this->assertStringNotContainsString('actions: write', $job);
    }

    /**
     * The guard's real shell, run against a `gh` that answers a release
     * list of any length, a page at a time.
     *
     * @param list<string> $releasedTags newest first, as GitHub lists them
     * @return array{int, string, string} exit code, output, what `gh` was asked
     */
    private static function runTagRecovery(string $tag, array $releasedTags): array
    {
        $cut = self::read(self::CUT);
        $start = strpos($cut, "\n  discard-tag:\n");
        self::assertNotFalse($start);
        $run = strpos($cut, "        run: |\n", $start);
        self::assertNotFalse($run);
        $lines = [];
        foreach (explode("\n", substr($cut, $run + strlen("        run: |\n"))) as $line) {
            if ($line !== '' && !str_starts_with($line, '          ')) {
                break;
            }
            $lines[] = substr($line, 10);
        }

        $directory = sys_get_temp_dir() . '/release_discard_' . uniqid();
        mkdir($directory . '/bin', 0700, true);
        file_put_contents($directory . '/recovery.sh', implode("\n", $lines) . "\n");
        file_put_contents($directory . '/tags', $releasedTags === [] ? '' : implode("\n", $releasedTags) . "\n");
        // One hundred tag names per page, like the endpoint; a DELETE is
        // recorded and nothing else.
        file_put_contents($directory . '/bin/gh', <<<'GH'
            #!/usr/bin/env bash
            here="$(cd "$(dirname "$0")/.." && pwd)"
            printf '%s\n' "$*" >> "${here}/calls"
            if [[ "$*" == *"-X DELETE"* ]]; then exit 0; fi
            page="$(sed -n 's/.*[?&]page=\([0-9]*\).*/\1/p' <<< "$*")"
            page="${page:-1}"
            sed -n "$(( (page - 1) * 100 + 1 )),$(( page * 100 ))p" "${here}/tags"
            GH);
        chmod($directory . '/bin/gh', 0700);

        $output = [];
        $code = 0;
        exec(
            'cd ' . escapeshellarg($directory) . ' && PATH=' . escapeshellarg($directory . '/bin') . ':"$PATH" GH_REPO=o/r TAG='
            . escapeshellarg($tag) . ' bash recovery.sh 2>&1',
            $output,
            $code
        );
        $calls = is_file($directory . '/calls') ? (string) file_get_contents($directory . '/calls') : '';

        foreach (['recovery.sh', 'tags', 'calls', 'bin/gh'] as $file) {
            if (is_file($directory . '/' . $file)) {
                unlink($directory . '/' . $file);
            }
        }
        rmdir($directory . '/bin');
        rmdir($directory);

        return [$code, implode("\n", $output), $calls];
    }

    public function testTheTagRecoveryDeletesATagNothingWasReleasedFrom(): void
    {
        [$code, $output, $calls] = self::runTagRecovery('v1.2.1', ['v1.2.0', 'v1.1.0']);

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('-X DELETE repos/o/r/git/refs/tags/v1.2.1', $calls);
    }

    /**
     * The hundred-and-fiftieth release back is on the second page. A guard
     * that read one page reported « no Release » for it and deleted the tag
     * of a version sites had installed.
     */
    public function testTheTagRecoveryFindsAReleaseBeyondTheFirstHundred(): void
    {
        $tags = [];
        for ($patch = 250; $patch >= 1; $patch--) {
            $tags[] = 'v1.0.' . $patch;
        }

        foreach (['v1.0.250', 'v1.0.101', 'v1.0.1'] as $released) {
            [$code, $output, $calls] = self::runTagRecovery($released, $tags);

            $this->assertSame(1, $code, $released . ' has a Release and was not refused: ' . $output);
            $this->assertStringContainsString('has a Release', $output);
            $this->assertStringNotContainsString('DELETE', $calls, $released . ' was deleted');
        }
    }

    public function testTheTagRecoveryRefusesAnythingThatIsNotAReleaseTag(): void
    {
        foreach (['dev-latest', 'main', 'v1.2', 'v1.2.3-rc1', 'v1.2.3 v1.2.4'] as $notATag) {
            [$code, $output, $calls] = self::runTagRecovery($notATag, []);

            $this->assertSame(1, $code, $notATag . ' was accepted: ' . $output);
            $this->assertSame('', $calls, 'GitHub was asked about ' . $notATag);
        }
    }

    /**
     * Who may start a release is decided by the reviewers of the
     * `release` environment. A job that changes something outside it
     * would be a release nobody approved.
     */
    public function testEveryJobThatChangesSomethingRunsInTheReleaseEnvironment(): void
    {
        $cut = self::read(self::CUT);
        $start = strpos($cut, "\n  discard-tag:\n");
        $end = strpos($cut, "\n  cut:\n");
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);

        $this->assertStringContainsString("\n    environment: release\n", substr($cut, $start, $end - $start), 'a tag can be deleted without approval');
        // Only the rehearsal, which releases nothing, is outside it.
        $this->assertStringContainsString(
            "\n    environment: \${{ !inputs.gates_only && 'release' || '' }}\n",
            substr($cut, $end),
            'a release can be cut without approval'
        );
        // `a && b || c` yields c whenever b is falsy, and '' is falsy: this
        // spelling is 'release' for a rehearsal too, which then waits for an
        // approval nobody was meant to give.
        $this->assertStringNotContainsString("&& '' ||", $cut, 'an expression whose middle operand is empty always yields its last one');
        $this->assertSame(['discard-tag', 'cut'], self::jobIds(self::CUT), 'a new job in release-cut.yml needs its environment decided here');
        // The run's name is what the approver is shown. A tag deletion
        // titled « Cut release (patch) » asks for a yes to something else.
        $this->assertStringContainsString(
            "inputs.discard_tag != '' && format('Discard tag ({0})', inputs.discard_tag) ||",
            $cut,
            'a discard_tag run is not named for what it does'
        );
        $this->assertStringContainsString('Settings → Environments', self::read('docs/quality-pipeline.md'), 'the map no longer says where the approval is configured');
    }

    /**
     * The two answers to what a workflow token cannot do, in the order
     * that makes them answers: the VERSION check before the first gate,
     * the dispatch after the tag push and before the wait.
     */
    public function testTheScriptAnswersTheTwoLimitsOfAWorkflowToken(): void
    {
        $script = self::read(self::RELEASE_SCRIPT);

        $versionCheck = strpos($script, 'if [[ "${ON_RUNNER}" -eq 1 && "${GATES_ONLY}" -eq 0 ]]; then');
        $firstGate = strpos($script, "\n    run_gate deployment ");
        $this->assertNotFalse($versionCheck, 'the VERSION check of --on-runner is gone');
        $this->assertNotFalse($firstGate);
        $this->assertLessThan($firstGate, $versionCheck, 'an unbumped VERSION is only noticed after the gates');

        $tagPush = strpos($script, 'git push origin "${TAG}"');
        $dispatch = strpos($script, 'gh workflow run release.yml --ref "${TAG}"');
        $wait = strpos($script, 'gh run list --workflow=release.yml --branch "${TAG}"');
        $this->assertNotFalse($tagPush);
        $this->assertNotFalse($dispatch, 'on a runner nothing starts the Release workflow');
        $this->assertNotFalse($wait);
        $this->assertLessThan($dispatch, $tagPush);
        $this->assertLessThan($wait, $dispatch);

        // The rehearsal stops before the first thing that changes anything.
        $gatesOnlyExit = strpos($script, '--gates-only: stopping here');
        $versionWrite = strpos($script, 'echo "${NEW_VERSION}" > VERSION');
        $this->assertNotFalse($gatesOnlyExit);
        $this->assertNotFalse($versionWrite);
        $this->assertLessThan($versionWrite, $gatesOnlyExit, '--gates-only writes VERSION before stopping');
    }

    // ── The script that finishes the draft ───────────────────────────────

    /**
     * The gates the script keeps are the ones the runner does not have —
     * production's state, `npm audit`, dependency freshness, and the two
     * refusals that must happen before a commit or a tag exists. The ones
     * it dropped are the ones the runner does better. Both halves are
     * asserted in tests/Core/System/ReleaseGatesTest; what matters here
     * is that the boundary is written down where somebody editing the
     * pipeline will read it.
     */
    public function testTheScriptSaysWhyTheTestsAreNotAmongItsGates(): void
    {
        $script = self::read(self::RELEASE_SCRIPT);

        $this->assertStringContainsString('# WHY THE TESTS ARE NOT IN THAT LIST', $script);
        $this->assertStringContainsString('check_ci_gate', $script);
        // The map carries the same boundary for a reader who never opens
        // the script (AGENTS.md § Pipeline documentation maintenance).
        $this->assertStringContainsString(
            'All checks',
            self::read('docs/quality-pipeline.md'),
            'the map no longer names the check the release gate reads'
        );
    }

    /**
     * The two things a release no longer waits for (2026-12-08): a newer
     * dependency released less than a day ago, and the pipeline of a commit
     * that only bumps VERSION. Each is a refusal removed, so each is pinned
     * where the next person editing the gate will read it: that the window
     * is a named constant defaulting to 24, that an unreadable date counts
     * as old, that the borrowed verdict is the first parent's and only for
     * VERSION alone — and that the rule is written in AGENTS.md with both
     * numbers, which is what an agent preparing a release reads.
     * `scripts/release.test.sh` runs the behaviour; this keeps the wiring.
     */
    public function testTheGateToleratesAYoungVersionAndReadsTheParentOfAVersionBump(): void
    {
        $script = self::read(self::RELEASE_SCRIPT);

        $this->assertStringContainsString('DEPENDENCY_GRACE_HOURS="${DEPENDENCY_GRACE_HOURS:-24}"', $script);
        $this->assertStringContainsString('latest-release-date', $script, 'the Composer release date is no longer read');
        $this->assertStringContainsString('published_at', $script, 'a vendored library\'s release date is no longer read');
        $this->assertStringContainsString(
            '$young = $t !== false && max(0, time() - $t) < $grace;',
            $script,
            'an unreadable or missing date is no longer counted as old'
        );

        $ci = self::sliceFrom(self::RELEASE_SCRIPT, 'check_ci_gate() {');
        $this->assertStringContainsString('git rev-parse --verify --quiet "${sha}^"', $ci, 'the verdict is no longer the first parent\'s');
        $this->assertStringContainsString(
            'git diff --name-only "${parent}" "${sha}")" == "VERSION" ]]',
            $ci,
            'the borrowed verdict is no longer limited to a commit that changes VERSION and nothing else'
        );

        $agents = self::read('AGENTS.md');
        $this->assertStringContainsString('**more than 6 hours ago**', $agents, 'the preparation\'s window is no longer written down');
        $this->assertStringContainsString('**less than 24 hours ago**', $agents, 'the gate\'s window is no longer written down');
        $this->assertStringContainsString('`DEPENDENCY_GRACE_HOURS`', $agents);
        $this->assertStringContainsString('### The CI gate and a VERSION-only commit', $agents);
        $this->assertStringContainsString(
            'DEPENDENCY_GRACE_HOURS',
            self::read('docs/quality-pipeline.md'),
            'the map does not say the freshness gate has a window'
        );
    }

    public function testTheScriptWaitsForTheWorkflowAndPublishesTheDraft(): void
    {
        $script = self::read(self::RELEASE_SCRIPT);

        $this->assertStringContainsString('gh run list --workflow=release.yml --branch "${TAG}"', $script);
        $this->assertStringContainsString('!= "success"', $script, 'the workflow conclusion is not checked');
        $this->assertStringNotContainsString('gh release create', $script, 'release.sh creates a Release of its own — it would collide with the workflow\'s draft');
        $this->assertStringContainsString('gh release upload "${TAG}" "${ARTIFACT}" "bootstrap/bootstrap.php"', $script);
        $this->assertStringContainsString('gh release edit "${TAG}" --draft=false --latest', $script);
        // The guard that stands between a second .zip and every installed site.
        $this->assertStringContainsString('if [[ "${ZIP_COUNT}" -ne 1 ]]', $script);
        $this->assertStringContainsString('grep -qx "${EVIDENCE_ASSET}"', $script, 'the script publishes without checking the evidence pack is attached');
    }

    public function testTheNotesCarryTheGatesTheEvidenceAndTheInventory(): void
    {
        $notes = self::sliceFrom(self::RELEASE_SCRIPT, '## Vérifications effectuées pour cette release');

        $this->assertStringContainsString('printf \'%s\' "${GATE_REPORT}"', $notes);
        $this->assertStringContainsString('gh release view "${TAG}" --json body -q .body', $notes, 'the workflow\'s description of the pack is dropped from the notes');
        $this->assertStringContainsString('dependency-inventory.php', $notes, 'the dependency inventory no longer reaches the notes');
        $this->assertStringContainsString('## Dépendances livrées', self::read('scripts/dependency-inventory.php'));
        // Issue #841: the last release date of every dependency, from the
        // dependency age gate, beside the inventory it dates.
        $this->assertStringContainsString(
            '"${DEPENDENCY_AGE_SECTION}"',
            $notes,
            'the dependency age table no longer reaches the notes'
        );
        $this->assertStringContainsString(
            'DEPENDENCY_AGE_SECTION="$(cat "${GATE_TMP_DIR}/dependency_age.md"',
            self::read(self::RELEASE_SCRIPT),
            'the dependency age table is not read before the gates\' directory is removed'
        );
        $this->assertStringContainsString(
            '--markdown "${GATE_TMP_DIR}/dependency_age.md"',
            self::read(self::RELEASE_SCRIPT)
        );
    }

    /**
     * Issue #1768. A rehearsal lists every refusal instead of stopping at the
     * first, and a pull request is asked the SonarQube questions a release
     * asks. Both were found missing the hard way: a gate near the end of the
     * order hid its refusals behind the earlier ones, and a pull request
     * passed findings the release then refused.
     */
    public function testARehearsalListsEveryRefusalAndAPullRequestFacesTheReleaseSonarGate(): void
    {
        $script = self::read(self::RELEASE_SCRIPT);
        $this->assertStringContainsString('GATE_REFUSALS+=("${label}")', $script, 'a rehearsal no longer remembers the gates that refused');
        $this->assertStringContainsString('if [[ "${GATES_ONLY}" -eq 1 ]]; then', $script);
        $this->assertStringContainsString('gate(s) refused:', $script, 'the end of the gates no longer names every refusal');
        $this->assertStringContainsString('release blocked by the ${label} gate (above)', $script, 'a real release no longer stops at the first refusal');

        $gate = self::read('scripts/check-sonar-release.sh');
        $this->assertStringContainsString('SONAR_PULL_REQUEST', $gate);
        $this->assertStringContainsString('SCOPE_Q="pullRequest=${SONAR_PULL_REQUEST}"', $gate, 'pull request mode no longer queries the pull request');

        $sonar = self::sliceFrom(self::CHECKS, "\n  sonarqube:\n");
        $this->assertStringContainsString('scripts/check-sonar-release.sh', $sonar, 'the sonarqube job no longer runs the release gate on a pull request');
        $this->assertStringContainsString('SONAR_PULL_REQUEST: ${{ github.event.pull_request.number }}', $sonar);
        $this->assertStringContainsString("github.event_name == 'pull_request'", $sonar, 'the release gate step would run on a push, where there is no pull request');

        $agents = self::read('AGENTS.md');
        $this->assertStringContainsString('**A pull request is asked the same questions.**', $agents, 'AGENTS.md no longer says a pull request faces the release SonarQube gate');
        $this->assertStringContainsString('ends by listing every refusal together', $agents);
        $this->assertStringContainsString('(issue #1768)', self::read('docs/quality-pipeline.md'));
    }

    public function testARerunAfterARedWorkflowDoesNotDieOnAnUnchangedVersionFile(): void
    {
        $script = self::read(self::RELEASE_SCRIPT);

        $this->assertStringContainsString('if git diff --quiet -- VERSION; then', $script);
        $this->assertStringContainsString('is unreadable after the retry budget', $script, 'an unreadable Release verdict is reported as a red gate, whose remedy (delete the tag) is wrong when a draft exists');
        $this->assertStringContainsString('git push --delete origin ${TAG} && git tag -d ${TAG}', $script, 'the recovery from a red workflow is no longer written where the failure is printed');
    }

    /**
     * The doc that carries the ruleset state and the reproduction table
     * both name the jobs as a pull request shows them. A renamed job here
     * is a stale table there (AGENTS.md § Pipeline documentation
     * maintenance).
     */
    public function testTheDocumentationNamesTheChecksAsGitHubDisplaysThem(): void
    {
        foreach (['docs/quality-pipeline.md', '.claude/skills/steward/SKILL.md'] as $file) {
            $contents = self::read($file);
            foreach (['Checks / PHP syntax and PHPStan', 'Checks / test (1/4)', 'Checks / test report', 'Checks / database-mariadb (ubuntu-24.04, 1/4)', 'Checks / database-mariadb report (ubuntu-24.04)', 'Checks / database-mariadb report (ubuntu-26.04)', 'Checks / End-to-end (browser) (confidence 1/3)', 'Checks / End-to-end report', 'Checks / Dynamic scan (passive)', 'All checks'] as $name) {
                $this->assertStringContainsString('`' . $name . '`', $contents, $file . ' does not name the check ' . $name);
            }
            $this->assertStringNotContainsString('`Checks / database-mariadb`', $contents, $file . ' still names the old check without its runner image');
        }

        $map = self::read('docs/quality-pipeline.md');
        $this->assertStringContainsString('gh attestation verify', $map, 'the map no longer says how the evidence pack is verified');
        $this->assertStringContainsString('never be a `.zip`', $map, 'the map no longer records why the evidence pack is a tarball');
    }
    /**
     * Issue #1938: every published archive — release and development channel
     * alike, both built by scripts/build-artifact.sh — carries
     * core/files.manifest, and the build refuses to finish without it.
     */
    public function testTheArtifactBuildWritesAndRequiresTheFileManifest(): void
    {
        $build = self::read('scripts/build-artifact.sh');
        $this->assertStringContainsString('scripts/build-file-manifest.php', $build);
        $this->assertStringContainsString('core/files.manifest', $build);
        $this->assertMatchesRegularExpression(
            '/missing core\/files\.manifest[^\n]*\n\s*rm -f "\$\{ARTIFACT\}"\n\s*exit 1/',
            $build,
            'the build no longer fails when the manifest is missing from the archive'
        );
        $this->assertStringContainsString('build-artifact.sh', self::read(self::RELEASE_SCRIPT));
    }

    /**
     * scripts/build-artifact.test.sh builds real archives from a fixture
     * tree and checks each refusal of the build. Nothing ran it, and it
     * had quietly stopped passing when the build began writing the file
     * manifest (issue #1938); this runs it, which is also what proves the
     * refusal of a PHP file at the archive's root (issue #2044).
     */
    public function testTheArtifactBuildsOwnOfflineTestPasses(): void
    {
        foreach (['zip', 'unzip'] as $tool) {
            exec('command -v ' . $tool, $unused, $found);
            $this->assertSame(0, $found, $tool . ' is required by the artifact build and its test; install it.');
        }

        $output = [];
        $code = -1;
        $test = dirname(__DIR__, 2) . '/scripts/build-artifact.test.sh';
        exec('bash ' . escapeshellarg($test) . ' 2>&1', $output, $code);
        $this->assertSame(0, $code, "build-artifact.test.sh failed:\n" . implode("\n", $output));
    }

    public function testTheManifestScriptDescribesExactlyTheTreeItIsGiven(): void
    {
        $dir = sys_get_temp_dir() . '/manifest_script_' . uniqid();
        mkdir($dir . '/core', 0755, true);
        mkdir($dir . '/storage', 0755, true);
        file_put_contents($dir . '/core/App.php', 'a');
        file_put_contents($dir . '/storage/secret', 's');
        file_put_contents($dir . '/VERSION', '1.0.0');

        exec('php ' . escapeshellarg(dirname(__DIR__, 2) . '/scripts/build-file-manifest.php') . ' ' . escapeshellarg($dir), $out, $code);
        $manifest = file_get_contents($dir . '/core/files.manifest');

        $this->assertSame(0, $code);
        $this->assertSame("scoutmagic-files-v1\n" . hash('sha256', 'a') . "  core/App.php\n", $manifest);

        foreach (['core/files.manifest', 'core/App.php', 'storage/secret', 'VERSION'] as $f) {
            unlink($dir . '/' . $f);
        }
        rmdir($dir . '/core');
        rmdir($dir . '/storage');
        rmdir($dir);
    }
}
