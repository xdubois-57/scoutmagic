<?php

declare(strict_types=1);

namespace Tests\Bootstrap;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use ZipArchive;

if (!defined('BOOTSTRAP_TEST')) {
    define('BOOTSTRAP_TEST', true);
}
require_once dirname(__DIR__, 2) . '/bootstrap/bootstrap.php';

/**
 * The installer's step machine, driven in process.
 *
 * BootstrapTest covers the pure helpers one by one, and drives the three
 * request handlers through a real `php -S` subprocess — the only way to
 * reach them, since they read php://input (which no CLI SAPI populates)
 * and answer through bootstrapSendJson(), which closes every output
 * buffer including the test runner's own.
 *
 * What sat between those two, untested, is the layer the handlers dispatch
 * to: the bootstrapStep*() functions. Each takes ($docRoot, $state) and
 * returns the next $state, touching nothing but the filesystem — so each
 * one runs here against a throwaway document root, with the state array a
 * previous step would have handed it.
 *
 * bootstrapStepResolve() is absent from this file, and deliberately: it
 * names its HTTP callable inline ('bootstrapDefaultHttpGet') rather than
 * taking it as an argument, so reaching it means reaching GitHub.
 * bootstrapStepDownload() names 'bootstrapDefaultDownloader' the same way,
 * but that one is PHP's copy(), which reads a `file://` address too: it
 * runs here against a local archive (issue #2044). The
 * functions they wrap — bootstrapFetchLatestRelease(),
 * bootstrapDownloadWithRetry(), bootstrapCheckDiskSpace() — all take their
 * callable as a parameter and are tested with a stub in BootstrapTest.
 *
 * bootstrap/bootstrap.php declares no namespace (it must run standalone,
 * before vendor/autoload.php exists) — hence the leading backslashes.
 */
class BootstrapStepsTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/bootstrap_steps_' . uniqid();
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    // -------------------------------------------------------------------
    // Fixtures
    // -------------------------------------------------------------------

    /**
     * An extracted release artifact: the three entries
     * bootstrapVerifyArtifact() requires, plus the `config/app.php.dist`
     * that a fresh install seeds `config/app.php` from.
     */
    private function artifactRoot(string $path): string
    {
        mkdir($path . '/vendor', 0755, true);
        mkdir($path . '/public', 0755, true);
        mkdir($path . '/schema', 0755, true);
        mkdir($path . '/config', 0755, true);
        file_put_contents($path . '/vendor/autoload.php', "<?php // autoload\n");
        file_put_contents($path . '/public/index.php', "<?php // front controller\n");
        file_put_contents($path . '/schema/core.sql', "-- core schema\n");
        file_put_contents($path . '/config/app.php.dist', "<?php return [];\n");
        file_put_contents($path . '/composer.lock', "{\"packages\": []}\n");

        return $path;
    }

    /**
     * A document root that has already been through steps 6 to 8: files
     * copied, storage created, VERSION written. Layout B, so the
     * application lives in the document root itself and the public
     * directory is `public/` under it.
     *
     * @return array<string, mixed> the state those steps would have left
     */
    private function installedLayoutB(): array
    {
        $source = $this->artifactRoot($this->tempDir . '/source');
        $tempDir = $this->tempDir . '/.tmp-fixture';
        mkdir($tempDir, 0755, true);

        $state = [
            'layout' => 'B',
            'layout_parent' => dirname($this->tempDir),
            'source_root' => $source,
            'temp_dir' => $tempDir,
            'version' => '9.9.9',
        ];

        $state = \bootstrapStepInstall($this->tempDir, $state);
        $state = \bootstrapStepStorage($this->tempDir, $state);
        $state = \bootstrapStepFinalize($this->tempDir, $state);

        return $state;
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) && !is_link($path) ? $this->removeDirectory($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    // -------------------------------------------------------------------
    // Extraction and verification
    // -------------------------------------------------------------------

    /**
     * The download step compares the archive with the digest the resolve
     * step kept, after that state has made the round trip between two
     * requests (issue #2044): a match goes on, a different or missing
     * digest refuses and leaves nothing of the archive on the server.
     *
     * @return array<string, array{?string, bool}>
     */
    public static function savedDigests(): array
    {
        return [
            'the digest of the archive' => ['match', true],
            'another digest' => [str_repeat('0', 64), false],
            'no digest saved' => [null, false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('savedDigests')]
    public function testStepDownloadChecksTheArchiveAgainstTheSavedDigest(?string $digest, bool $accepted): void
    {
        $archive = $this->tempDir . '/release.zip';
        $zip = new ZipArchive();
        $zip->open($archive, ZipArchive::CREATE);
        $zip->addFromString('VERSION', "1.0.0\n");
        $zip->close();
        $docRoot = $this->tempDir . '/site';
        mkdir($docRoot, 0755, true);
        $state = ['archive_url' => 'file://' . $archive, 'source_type' => 'release'];
        if ($digest !== null) {
            $state['archive_digest'] = $digest === 'match' ? hash_file('sha256', $archive) : $digest;
        }
        $state = json_decode((string) json_encode($state), true);

        try {
            $next = \bootstrapStepDownload($docRoot, $state);
            $this->assertTrue($accepted, 'an archive with another or no digest was accepted');
            $this->assertFileEquals($archive, $next['artifact_path']);
        } catch (RuntimeException $refused) {
            $this->assertFalse($accepted, 'the archive of its own digest was refused: ' . $refused->getMessage());
            $this->assertStringContainsString('empreinte', $refused->getMessage());
            $this->assertSame([], glob($docRoot . '/' . BOOTSTRAP_TEMP_DIR_PREFIX . '*') ?: []);
        }
    }

    public function testStepExtractUnpacksTheArchiveAndFindsItsRoot(): void
    {
        $tempDir = $this->tempDir . '/.tmp-extract';
        mkdir($tempDir, 0755, true);
        $zipPath = $tempDir . '/artifact.zip';

        $zip = new ZipArchive();
        $this->assertTrue($zip->open($zipPath, ZipArchive::CREATE) === true);
        $zip->addFromString('public/index.php', "<?php // front controller\n");
        $zip->addFromString('VERSION', "9.9.9\n");
        $zip->close();

        $state = \bootstrapStepExtract($this->tempDir, [
            'temp_dir' => $tempDir,
            'artifact_path' => $zipPath,
            'source_type' => 'asset',
        ]);

        $this->assertSame($tempDir . '/extracted', $state['extracted_dir']);
        // A release asset is never unwrapped: its entries are the tree.
        $this->assertSame($tempDir . '/extracted', $state['source_root']);
        $this->assertFileExists($tempDir . '/extracted/public/index.php');
        $this->assertSame('Extraction', $state['label']);
        $this->assertSame(100, $state['percent']);
    }

    public function testStepVerifyArtifactPassesOnACompleteArchive(): void
    {
        $state = \bootstrapStepVerifyArtifact($this->tempDir, [
            'source_root' => $this->artifactRoot($this->tempDir . '/source'),
        ]);

        $this->assertSame("Vérification de l'artefact", $state['label']);
    }

    public function testStepVerifyArtifactRefusesAnArchiveWithoutVendor(): void
    {
        // The one that bites: no Composer on a shared host means a
        // vendor-less artifact installs cleanly and yields a dead site.
        $source = $this->artifactRoot($this->tempDir . '/source');
        unlink($source . '/vendor/autoload.php');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/vendor\/autoload\.php/');
        \bootstrapStepVerifyArtifact($this->tempDir, ['source_root' => $source]);
    }

    public function testStepVerifyArtifactRefusesAnArchiveShippingItsOwnHtaccess(): void
    {
        // An artifact .htaccess would overwrite the one the installer
        // wrote for this layout, which is what protects storage/.
        $source = $this->artifactRoot($this->tempDir . '/source');
        file_put_contents($source . '/.htaccess', "Require all denied\n");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/\.htaccess/');
        \bootstrapStepVerifyArtifact($this->tempDir, ['source_root' => $source]);
    }

    // -------------------------------------------------------------------
    // Installation
    // -------------------------------------------------------------------

    public function testStepInstallCopiesTheArtifactAndWritesLayoutBsOwnFiles(): void
    {
        $source = $this->artifactRoot($this->tempDir . '/source');

        $state = \bootstrapStepInstall($this->tempDir, [
            'layout' => 'B',
            'layout_parent' => dirname($this->tempDir),
            'source_root' => $source,
        ]);

        $this->assertSame($this->tempDir, $state['install_target']);
        $this->assertContains('vendor', $state['installed_entries']);
        $this->assertFileExists($this->tempDir . '/vendor/autoload.php');
        $this->assertFileExists($this->tempDir . '/public/index.php');

        // Layout B keeps a single tree, so the document root needs the
        // deny rules and the stub that forwards to public/index.php.
        $this->assertFileExists($this->tempDir . '/.htaccess');
        $this->assertFileExists($this->tempDir . '/index.php');

        // config/app.php is seeded from the .dist the artifact ships;
        // the artifact never carries a real one (it is per-unit).
        $this->assertFileExists($this->tempDir . '/config/app.php');
    }

    public function testStepInstallWritesNoHtaccessNorStubInLayoutA(): void
    {
        // Layout A copies the whole artifact into the parent, `public/`
        // included: the document root IS that `public/` (issue #1599), so
        // the server already serves the front controller and the
        // application tree sits one level up, outside the web root.
        $source = $this->artifactRoot($this->tempDir . '/source');
        $parent = $this->tempDir . '/parent';
        mkdir($parent . '/public', 0755, true);

        $state = \bootstrapStepInstall($parent . '/public', [
            'layout' => 'A',
            'layout_parent' => $parent,
            'source_root' => $source,
        ]);

        $this->assertSame($parent, $state['install_target']);
        $this->assertFileExists($parent . '/vendor/autoload.php');
        $this->assertFileDoesNotExist($parent . '/public/.htaccess');
        $this->assertFileExists($parent . '/public/index.php', 'the front controller the document root serves');
    }

    /**
     * The failure of issue #1599, end to end without the network: a host
     * whose document root is `<parent>/www`. The layout is chosen the way
     * step 1 chooses it, the files are installed the way step 6 installs
     * them, and the entry-point check is made where the gate makes it
     * (bootstrapStepGatePrepare()). It used to fail on layout A — `index.php`
     * landed in `<parent>/public/`, not in `www` — and cancel the install.
     */
    public function testADocumentRootNamedWwwStillEndsWithAnEntryPointTheGateFinds(): void
    {
        $source = $this->artifactRoot($this->tempDir . '/source');
        $docRoot = $this->tempDir . '/home/www';
        mkdir($docRoot, 0755, true);

        $layout = \bootstrapSelectLayout($docRoot, static fn (string $dir): bool => true);
        \bootstrapStepInstall($docRoot, [
            'layout' => $layout['layout'],
            'layout_parent' => $layout['parent'],
            'source_root' => $source,
        ]);
        $publicDir = $layout['layout'] === 'A' ? $docRoot : $docRoot . '/public';

        $check = \bootstrapCheckS3($publicDir);

        $this->assertTrue(
            $check['ok'],
            'layout ' . $layout['layout'] . ' installed a document root named www with no index.php the gate can see'
        );
    }

    public function testADocumentRootNamedPublicStillGoesThroughLayoutAAndPassesTheGate(): void
    {
        $source = $this->artifactRoot($this->tempDir . '/source');
        $docRoot = $this->tempDir . '/home/public';
        mkdir($docRoot, 0755, true);

        $layout = \bootstrapSelectLayout($docRoot, static fn (string $dir): bool => true);
        \bootstrapStepInstall($docRoot, [
            'layout' => $layout['layout'],
            'layout_parent' => $layout['parent'],
            'source_root' => $source,
        ]);
        $publicDir = $layout['layout'] === 'A' ? $docRoot : $docRoot . '/public';

        $this->assertSame('A', $layout['layout']);
        $this->assertTrue(\bootstrapCheckS3($publicDir)['ok']);
    }

    public function testStepInstallNeverOverwritesAnExistingAppConfig(): void
    {
        $source = $this->artifactRoot($this->tempDir . '/source');
        mkdir($this->tempDir . '/config', 0755, true);
        file_put_contents($this->tempDir . '/config/app.php', "<?php return ['kept' => true];\n");

        \bootstrapStepInstall($this->tempDir, [
            'layout' => 'B',
            'layout_parent' => dirname($this->tempDir),
            'source_root' => $source,
        ]);

        $this->assertStringContainsString('kept', (string) file_get_contents($this->tempDir . '/config/app.php'));
    }

    public function testStepStorageCreatesEverySubdirectory(): void
    {
        $state = \bootstrapStepStorage($this->tempDir, ['install_target' => $this->tempDir]);

        foreach (\BOOTSTRAP_STORAGE_SUBDIRS as $sub) {
            $this->assertDirectoryExists($this->tempDir . '/storage/' . $sub);
        }
        $this->assertSame('Création du stockage', $state['label']);
    }

    public function testStepFinalizeWritesTheVersionAndRemovesTheTemporaryDirectory(): void
    {
        $tempDir = $this->tempDir . '/.tmp-finalize';
        mkdir($tempDir . '/extracted', 0755, true);
        file_put_contents($tempDir . '/artifact.zip', 'PK');

        $state = \bootstrapStepFinalize($this->tempDir, [
            'install_target' => $this->tempDir,
            'temp_dir' => $tempDir,
            'version' => '9.9.9',
        ]);

        $this->assertSame("9.9.9\n", file_get_contents($this->tempDir . '/VERSION'));
        $this->assertDirectoryDoesNotExist($tempDir);
        $this->assertSame('Finalisation', $state['label']);
    }

    // -------------------------------------------------------------------
    // The gate: preparing the probes, and reading the browser's report
    // -------------------------------------------------------------------

    public function testStepGatePrepareWritesItsProbesAndWaitsForTheBrowser(): void
    {
        $state = $this->installedLayoutB();
        $this->removeDirectory($state['temp_dir']); // S8: the temp dir is gone by now.

        $state = \bootstrapStepGatePrepare($this->tempDir, $state);

        $this->assertTrue($state['awaiting_gate_report']);
        $this->assertSame(50, $state['percent'], 'the gate is only half done until the browser reports back');
        $this->assertCount(8, $state['s_checks']);
        foreach ($state['s_checks'] as $check) {
            $this->assertTrue($check['ok'], $check['id'] . ' should pass on a complete install: ' . $check['detail']);
        }

        $ids = array_column($state['probes'], 'id');
        // B1 is the positive control, B2 the token that must execute
        // rather than be served, B3-B10 the layout-B protections (B9 and B10
        // the project's own VERSION and composer.lock, issue #1271), F1 the
        // wizard itself.
        $this->assertSame(['B1', 'B2', 'B7', 'B3', 'B4', 'B5', 'B6', 'B9', 'B10', 'B8', 'F1'], $ids);
        foreach ($state['probes'] as $probe) {
            if (!empty($probe['file'])) {
                $this->assertFileExists($probe['file'], $probe['id'] . ' must have written its canary');
            }
        }
    }

    /**
     * Regression (#719): B2 used to overwrite token.php with a placeholder,
     * which — since the token is written first and the proof cookie is
     * checked against it on every request — locked the operator out at the
     * gate report. The probe now fetches the real file, untouched.
     */
    public function testTheGateProbesTheRealTokenAndTheOperatorsProofSurvivesIt(): void
    {
        \bootstrapEnsureTokenFile($this->tempDir);
        $before = (string) file_get_contents($this->tempDir . '/token.php');
        $proof = [\BOOTSTRAP_PROOF_COOKIE => \bootstrapProofValue(\bootstrapReadTokenValue($this->tempDir), time() + 600)];
        $state = $this->installedLayoutB();
        $this->removeDirectory($state['temp_dir']);

        $state = \bootstrapStepGatePrepare($this->tempDir, $state);

        $b2 = array_values(array_filter($state['probes'], static fn (array $p): bool => $p['id'] === 'B2'))[0];
        $this->assertSame('/token.php', $b2['url']);
        $this->assertSame($before, file_get_contents($this->tempDir . '/token.php'));
        $this->assertTrue(\bootstrapIsAuthorized($this->tempDir, $proof, time()));

        // And it outlives the probes' cleanup, ready for step 10.
        \bootstrapCleanupGateProbes($state);
        $this->assertTrue(\bootstrapStepToken($this->tempDir, ['gate_passed' => true])['token_written']);
    }

    public function testStepGatePrepareRollsTheInstallBackWhenAStaticCheckFails(): void
    {
        $state = $this->installedLayoutB();
        $this->removeDirectory($state['temp_dir']);
        unlink($this->tempDir . '/schema/core.sql'); // S4 fails.

        $state = \bootstrapStepGatePrepare($this->tempDir, $state);

        $this->assertSame('S', $state['gate_aborted_at']);
        $this->assertFalse($state['gate_passed']);
        $this->assertFalse($state['awaiting_gate_report']);
        $this->assertArrayNotHasKey('probes', $state, 'no probe is written once the S checks have failed');

        // Rolled back: an install that cannot be trusted leaves nothing
        // behind, or the operator's retry meets "already installed".
        $this->assertFileDoesNotExist($this->tempDir . '/vendor/autoload.php');
        $this->assertFileDoesNotExist($this->tempDir . '/VERSION');
        $this->assertDirectoryDoesNotExist($this->tempDir . '/storage');
        $this->assertFileDoesNotExist($this->tempDir . '/.htaccess');
    }

    public function testEvaluateGateReportPassesWhenEveryProbeAnsweredAsItShould(): void
    {
        $state = $this->installedLayoutB();
        $this->removeDirectory($state['temp_dir']);
        $state = \bootstrapStepGatePrepare($this->tempDir, $state);

        $state = \bootstrapEvaluateGateReport($this->tempDir, $state, $this->passingResults($state));

        $this->assertTrue($state['gate_passed'], 'a report where every probe behaved must pass the gate');
        $this->assertFalse($state['awaiting_gate_report']);
        $this->assertTrue($state['gate_report']['passed']);
        // The canaries are removed whichever way the gate goes: they are
        // readable files under storage/ by construction.
        foreach ($state['probes'] as $probe) {
            if (!empty($probe['file']) && ($probe['id'] ?? '') !== 'B2') {
                $this->assertFileDoesNotExist($probe['file'], $probe['id'] . "'s canary must not survive the gate");
            }
        }
    }

    public function testEvaluateGateReportFailsWhenAProtectedFileWasServed(): void
    {
        $state = $this->installedLayoutB();
        $this->removeDirectory($state['temp_dir']);
        $state = \bootstrapStepGatePrepare($this->tempDir, $state);

        $results = $this->passingResults($state);
        // B3 — the canary under storage/keys/ — came back with its
        // content, which means the server serves the encryption keys.
        foreach ($results as $index => $result) {
            if ($result['id'] === 'B3') {
                $results[$index] = [
                    'id' => 'B3',
                    'status' => 200,
                    'body' => \bootstrapProbeExpected($state, 'B3'),
                ];
            }
        }

        $state = \bootstrapEvaluateGateReport($this->tempDir, $state, $results);

        $this->assertFalse($state['gate_passed']);
        $failed = array_values(array_filter($state['b_checks'], static fn (array $c): bool => !$c['ok']));
        $this->assertSame(['B3'], array_column($failed, 'id'));
        // A failed gate takes the install with it.
        $this->assertFileDoesNotExist($this->tempDir . '/vendor/autoload.php');
    }

    /**
     * Issue #1271: a host that ignores the `.htaccess` serves VERSION and
     * composer.lock — which say which build and which libraries, hence
     * which known flaws, the site runs — and the gate says so.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('projectFilesTheGateProbes')]
    public function testEvaluateGateReportFailsWhenAProjectFileInTheRootWasServed(string $probeId): void
    {
        $state = $this->installedLayoutB();
        $this->removeDirectory($state['temp_dir']);
        $state = \bootstrapStepGatePrepare($this->tempDir, $state);

        $results = $this->passingResults($state);
        foreach ($results as $index => $result) {
            if ($result['id'] === $probeId) {
                $results[$index] = ['id' => $probeId, 'status' => 200, 'body' => \bootstrapProbeExpected($state, $probeId)];
            }
        }

        $state = \bootstrapEvaluateGateReport($this->tempDir, $state, $results);

        $this->assertFalse($state['gate_passed']);
        $failed = array_values(array_filter($state['b_checks'], static fn (array $c): bool => !$c['ok']));
        $this->assertSame([$probeId], array_column($failed, 'id'));
    }

    /** @return array<string, array{string}> */
    public static function projectFilesTheGateProbes(): array
    {
        return ['VERSION' => ['B9'], 'composer.lock' => ['B10']];
    }

    public function testTheGateProbesTheRootFilesTheInstallActuallyHolds(): void
    {
        $state = $this->installedLayoutB();
        $this->removeDirectory($state['temp_dir']);
        $state = \bootstrapStepGatePrepare($this->tempDir, $state);

        $byId = array_column($state['probes'], null, 'id');
        $this->assertSame('/VERSION', $byId['B9']['url']);
        $this->assertSame((string) file_get_contents($this->tempDir . '/VERSION'), $byId['B9']['expected']);
        $this->assertSame('/composer.lock', $byId['B10']['url']);
        $this->assertSame((string) file_get_contents($this->tempDir . '/composer.lock'), $byId['B10']['expected']);
    }

    public function testEvaluateGateReportFailsWhenTheControlProbeItselfDidNotAnswer(): void
    {
        // B1 is the positive control: if the browser could not read a
        // plain file it just wrote, nothing B2-B8 reports means anything,
        // and reading their silence as "protected" would pass an install
        // whose storage/ is wide open.
        $state = $this->installedLayoutB();
        $this->removeDirectory($state['temp_dir']);
        $state = \bootstrapStepGatePrepare($this->tempDir, $state);

        $results = $this->passingResults($state);
        foreach ($results as $index => $result) {
            if ($result['id'] === 'B1') {
                $results[$index] = ['id' => 'B1', 'status' => 404, 'body' => ''];
            }
        }

        $state = \bootstrapEvaluateGateReport($this->tempDir, $state, $results);

        $this->assertFalse($state['gate_passed']);
    }

    /**
     * What a browser that behaves correctly reports back: the control and
     * the wizard are readable, every protected URL is refused, the token
     * executes as PHP, and the storage/ listing is denied.
     *
     * @param array<string, mixed> $state
     * @return array<int, array{id: string, status: int, body: string}>
     */
    private function passingResults(array $state): array
    {
        $results = [];
        foreach ($state['probes'] as $probe) {
            $results[] = match ($probe['kind']) {
                'control', 'functional' => [
                    'id' => $probe['id'],
                    'status' => 200,
                    'body' => (string) $probe['expected'],
                ],
                'php_exec' => ['id' => $probe['id'], 'status' => 200, 'body' => ''],
                default => ['id' => $probe['id'], 'status' => 403, 'body' => ''],
            };
        }

        return $results;
    }

    // -------------------------------------------------------------------
    // Token and cleanup
    // -------------------------------------------------------------------

    public function testStepTokenRefusesToGenerateOneBeforeTheGateHasPassed(): void
    {
        $this->expectException(RuntimeException::class);
        \bootstrapStepToken($this->tempDir, ['gate_passed' => false]);
    }

    /**
     * The token is written on the first load and typed before anything
     * runs (#719, B1): the step confirms it is still there, never makes a
     * new one under the operator.
     */
    public function testStepTokenConfirmsTheTokenWrittenOnTheFirstLoad(): void
    {
        \bootstrapEnsureTokenFile($this->tempDir);
        $before = (string) file_get_contents($this->tempDir . '/token.php');

        $state = \bootstrapStepToken($this->tempDir, ['gate_passed' => true]);

        $this->assertTrue($state['token_written']);
        $this->assertSame($before, file_get_contents($this->tempDir . '/token.php'));
    }

    public function testStepCleanupRemovesTheStateFileAndReportsASelfDeletionItCouldNotDo(): void
    {
        // Self-deletion is injected because the real one unlinks
        // bootstrap.php itself — including the copy this suite runs from.
        file_put_contents($this->tempDir . '/' . \BOOTSTRAP_STATE_FILE, '<?php return [];');

        $state = \bootstrapStepCleanup($this->tempDir, [], static fn (): bool => false);

        $this->assertFileDoesNotExist($this->tempDir . '/' . \BOOTSTRAP_STATE_FILE);
        $this->assertFalse($state['self_deleted']);
        $this->assertStringContainsString('supprimez-le manuellement', $state['cleanup_warning']);
        // #1582: it used to say a leftover reinstalls nothing « tant que le
        // fichier VERSION existe » — untrue in layout A, where VERSION is
        // in the parent. It names what the file refuses, in either layout.
        $this->assertStringNotContainsString('VERSION', $state['cleanup_warning']);
        $this->assertStringContainsString('ne recrée pas token.php', $state['cleanup_warning']);
        $this->assertTrue($state['done']);
    }

    public function testStepCleanupSaysNothingWhenItDeletedItself(): void
    {
        $state = \bootstrapStepCleanup($this->tempDir, [], static fn (): bool => true);

        $this->assertTrue($state['self_deleted']);
        $this->assertArrayNotHasKey('cleanup_warning', $state);
    }

    /** A token that vanished mid-install sends the operator back to the token screen. */
    public function testStepTokenRefusesWhenTheTokenFileVanished(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/token\.php/');

        \bootstrapStepToken($this->tempDir, ['gate_passed' => true]);
    }

    // -------------------------------------------------------------------
    // Recognising an installation (#1582)
    // -------------------------------------------------------------------

    public function testAnInstallationIsSeenInALayoutBDocumentRoot(): void
    {
        $this->assertFalse(\bootstrapAlreadyInstalled($this->tempDir));

        $this->installedLayoutB();

        $this->assertTrue(\bootstrapAlreadyInstalled($this->tempDir));
    }

    /**
     * Layout A, installed by the real steps: the document root is the
     * parent's public/, and VERSION, core/ and schema/ are one level up.
     * Checking the document root alone answered « not installed » here,
     * and a leftover bootstrap.php was an installer again.
     */
    public function testAnInstallationIsSeenFromTheDocumentRootOfALayoutAInstall(): void
    {
        $source = $this->artifactRoot($this->tempDir . '/source');
        mkdir($source . '/core', 0755, true);
        $parent = $this->tempDir . '/parent';
        $docRoot = $parent . '/public';
        mkdir($docRoot, 0755, true);
        $tempDir = $this->tempDir . '/.tmp-fixture';
        mkdir($tempDir, 0755, true);

        $state = \bootstrapStepInstall($docRoot, [
            'layout' => 'A',
            'layout_parent' => $parent,
            'source_root' => $source,
            'temp_dir' => $tempDir,
            'version' => '9.9.9',
        ]);
        $state = \bootstrapStepStorage($docRoot, $state);
        $this->assertFalse(\bootstrapAlreadyInstalled($docRoot), 'no VERSION yet: an install under way');
        \bootstrapStepFinalize($docRoot, $state);

        $this->assertFileDoesNotExist($docRoot . '/VERSION');
        $this->assertDirectoryDoesNotExist($docRoot . '/core');
        $this->assertTrue(\bootstrapAlreadyInstalled($docRoot));
    }

    /**
     * On a shared host the parent is the account's home: a VERSION file
     * there, or a core/ folder, may belong to anything. Only the tree
     * ScoutMagic installs — the three together — counts.
     */
    public function testAForeignVersionFileInTheParentIsNoInstallation(): void
    {
        $parent = $this->tempDir . '/home';
        $docRoot = $parent . '/www';
        mkdir($docRoot, 0755, true);
        file_put_contents($parent . '/VERSION', "1.0\n");
        mkdir($parent . '/core', 0755, true);

        $this->assertFalse(\bootstrapAlreadyInstalled($docRoot));

        mkdir($parent . '/schema', 0755, true);
        file_put_contents($parent . '/schema/core.sql', "-- core schema\n");

        $this->assertTrue(\bootstrapAlreadyInstalled($docRoot));
    }

    // -------------------------------------------------------------------
    // Preflight
    // -------------------------------------------------------------------

    /**
     * The one step that reaches outside the machine: it asks GitHub
     * whether outbound HTTPS works at all, through a callable it names
     * itself rather than takes. So the assertion follows whichever answer
     * this host actually gets — a CI runner without egress must not read
     * as a broken installer.
     */
    public function testPreflightRecordsTheLayoutItChoseOrRefusesForTheOneReasonItCannotWorkAround(): void
    {
        $scriptName = $_SERVER['SCRIPT_NAME'] ?? null;
        // bootstrapCheckLocation() reads this: under the test runner it is
        // the phpunit binary, which would read as "installed in a
        // subfolder" and refuse before anything else was tried.
        $_SERVER['SCRIPT_NAME'] = '/bootstrap.php';

        try {
            if (!\bootstrapDefaultHttpsProbe()) {
                $this->expectException(RuntimeException::class);
                $this->expectExceptionMessageMatches('/HTTPS/');
                \bootstrapStepPreflight($this->tempDir, ['site_https_verified' => true]);

                return;
            }

            // HTTPS already seen working (#719): what step 1 needs from
            // the access file, injected by its request handler.
            $state = \bootstrapStepPreflight($this->tempDir, ['site_https_verified' => true]);

            $this->assertSame($this->tempDir, $state['doc_root']);
            $this->assertContains($state['layout'], ['A', 'B']);
            $this->assertNotSame('', $state['layout_reason']);
            $this->assertSame(PHP_VERSION, $state['environment']['php_version']);
            $this->assertSame('Préflight', $state['label']);
        } finally {
            if ($scriptName === null) {
                unset($_SERVER['SCRIPT_NAME']);
            } else {
                $_SERVER['SCRIPT_NAME'] = $scriptName;
            }
        }
    }

    public function testPreflightRefusesADocumentRootThatAlreadyHoldsAnInstallation(): void
    {
        $scriptName = $_SERVER['SCRIPT_NAME'] ?? null;
        $_SERVER['SCRIPT_NAME'] = '/bootstrap.php';
        file_put_contents($this->tempDir . '/VERSION', "1.0.0\n");

        try {
            if (!\bootstrapDefaultHttpsProbe()) {
                $this->markTestSkipped('no outbound HTTPS: preflight refuses on that before reaching its own guard');
            }

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessageMatches('/déjà une installation/');
            // HTTPS verified: that refusal comes first, and is not the one under test.
            \bootstrapStepPreflight($this->tempDir, ['site_https_verified' => true]);
        } finally {
            if ($scriptName === null) {
                unset($_SERVER['SCRIPT_NAME']);
            } else {
                $_SERVER['SCRIPT_NAME'] = $scriptName;
            }
        }
    }

    // -------------------------------------------------------------------
    // The two pages the installer draws
    // -------------------------------------------------------------------

    public function testTheWizardPageDrawsItsThreeScreensAndTheInstallButton(): void
    {
        ob_start();
        \bootstrapRenderUi($this->tempDir, $this->tempDir . '/' . \BOOTSTRAP_STATE_FILE);
        $html = (string) ob_get_clean();

        $this->assertStringContainsString('<!DOCTYPE html>', $html);
        $this->assertStringContainsString('id="screen-confirm"', $html);
        $this->assertStringContainsString('id="screen-progress"', $html);
        $this->assertStringContainsString('id="screen-report"', $html);
        $this->assertStringContainsString('id="install-btn"', $html);
        // Preflight runs before anything is offered, so the page already
        // carries its verdict when it is first drawn.
        $this->assertStringContainsString('Version de PHP', $html);
    }

    public function testTheWizardPageNamesTheLayoutItWouldInstallAndWhatThatMeansForSecurity(): void
    {
        // The layout box is only drawn once every preflight check passes
        // — including the outbound-HTTPS one, so this follows the same
        // rule as the preflight tests above.
        $scriptName = $_SERVER['SCRIPT_NAME'] ?? null;
        $_SERVER['SCRIPT_NAME'] = '/bootstrap.php';

        try {
            if (!\bootstrapDefaultHttpsProbe()) {
                $this->markTestSkipped('no outbound HTTPS: the wizard draws its refusal instead of the layout box');
            }

            ob_start();
            \bootstrapRenderUi($this->tempDir, $this->tempDir . '/' . \BOOTSTRAP_STATE_FILE);
            $html = (string) ob_get_clean();

            $this->assertMatchesRegularExpression('/Option [AB] —/', $html);
            $this->assertStringContainsString('Ce que cela signifie pour la sécurité', $html);
            // Whichever layout is chosen, the operator is told where the
            // files go before anything is written.
            $this->assertStringContainsString(\bootstrapHtmlEscape($this->tempDir), $html);
        } finally {
            if ($scriptName === null) {
                unset($_SERVER['SCRIPT_NAME']);
            } else {
                $_SERVER['SCRIPT_NAME'] = $scriptName;
            }
        }
    }

    public function testTheFunctionalProbeLooksForAMarkerTheApplicationStillRenders(): void
    {
        // F1 asks the browser to fetch "/" once the files are installed
        // and to find this marker — which belongs to the APPLICATION's
        // setup page, not to the installer's own. The two live in
        // different repositories' worth of distance from each other
        // (bootstrap.php ships alone, the template ships in the archive),
        // so a rename on either side fails every install at the last gate
        // with nothing else to go on.
        $state = $this->installedLayoutB();
        $this->removeDirectory($state['temp_dir']);
        $state = \bootstrapStepGatePrepare($this->tempDir, $state);

        $expected = \bootstrapProbeExpected($state, 'F1');
        $template = dirname(__DIR__, 2) . '/core/View/templates/setup/token_gate.html.twig';

        $this->assertNotSame('', $expected);
        $this->assertStringContainsString(
            $expected,
            (string) file_get_contents($template),
            'the application\'s setup page must still carry the marker the installer\'s F1 probe looks for'
        );
    }

    public function testTheErrorPageEscapesWhatItIsGiven(): void
    {
        ob_start();
        \bootstrapRenderErrorPage('<script>alert(1)</script> & compagnie');
        $html = (string) ob_get_clean();

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringContainsString('&amp; compagnie', $html);
    }

    // -------------------------------------------------------------------
    // Rollback
    // -------------------------------------------------------------------

    public function testRollbackRemovesEverythingTheInstallWroteAndNothingElse(): void
    {
        $state = $this->installedLayoutB();
        // A file the operator had on the host before any of this started.
        file_put_contents($this->tempDir . '/notes-du-chef.txt', 'à garder');

        \bootstrapRollbackInstall($this->tempDir, $state);

        $this->assertFileDoesNotExist($this->tempDir . '/vendor/autoload.php');
        $this->assertFileDoesNotExist($this->tempDir . '/public/index.php');
        $this->assertDirectoryDoesNotExist($this->tempDir . '/storage');
        $this->assertFileDoesNotExist($this->tempDir . '/VERSION');
        $this->assertFileDoesNotExist($this->tempDir . '/.htaccess');
        $this->assertFileExists($this->tempDir . '/notes-du-chef.txt');
    }
}
