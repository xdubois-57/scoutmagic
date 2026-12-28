<?php

declare(strict_types=1);

namespace Tests\Core\Http\Controller;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Http\Controller\SetupController;
use Core\Http\Request;
use Core\Mail\DkimManager;
use Core\Photo\UnitLogoProcessor;
use Core\Photo\UnitLogoService;
use Core\Security\EncryptionService;
use Core\Security\SecretManager;
use Core\Security\UserAccountRepository;
use Core\View\TwigFactory;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\UsesProductionEngine;

#[\PHPUnit\Framework\Attributes\Group('database')]
class SetupControllerTest extends TestCase
{
    use UsesProductionEngine;

    private string $tempDir;
    private SecretManager $secretManager;
    private DkimManager $dkimManager;
    private \Twig\Environment $twig;
    private string $schemaPath;
    private \PDO $pdoForMailTests;
    private SetupController $controllerForMailTests;
    private \PDO $configuredPdo;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/setup_test_' . uniqid();
        mkdir($this->tempDir . '/keys', 0700, true);
        mkdir($this->tempDir . '/config', 0700, true);

        $this->secretManager = new SecretManager(
            $this->tempDir . '/keys/master.key',
            $this->tempDir . '/config/secrets.enc'
        );
        $this->dkimManager = new DkimManager($this->tempDir . '/keys');
        $this->schemaPath = dirname(__DIR__, 4) . '/schema/core.sql';

        $templateDir = dirname(__DIR__, 4) . '/core/View/templates';
        $this->twig = TwigFactory::create($templateDir, true);
        $this->twig->addGlobal('site_name', 'Test Unit');

        if (session_status() !== PHP_SESSION_ACTIVE) {
            @session_start();
        }

        // A known-empty session per test. session_destroy() in tearDown() ends
        // the session but does NOT clear the $_SESSION superglobal inside the
        // running process, so without this reset every test inherits whatever
        // the previous one left behind, and the file's behaviour depends on
        // execution order.
        $_SESSION = [];

        // Most tests here drive the wizard's actual work (save, test-db,
        // install-database, backup-and-empty-db, download-backup, ...), and
        // every one of those endpoints requires a verified installation token
        // while the site is uninitialized. Granting it by default is what the
        // gate tests already assume: they unset() it explicitly to assert the
        // refusal, which only means something if something set it first.
        $_SESSION['setup_token_verified'] = true;
    }

    protected function tearDown(): void
    {
        // tests/bootstrap.php runs the suite with the development exception.
        \Core\Http\RequestScheme::setHttpsRequired(false);
        $this->removeDirectory($this->tempDir);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        $_SESSION = [];
    }

    /**
     * Real UnitLogoService backed by an in-memory SQLite SettingService,
     * matching public/index.php's normal-boot wiring (setUnitLogoService()
     * is only ever called there once secrets.enc/the database exist —
     * this mirrors that state for the "is_initialized" tests below).
     */
    private function buildUnitLogoService(): UnitLogoService
    {
        $pdo = DatabaseTestHelper::createTestDatabase();
        $settingService = new SettingService(new SettingRepository($pdo));
        $settingService->register('pwa_background_color', '#ffffff', 'color', 'L', 'D');
        $settingService->register('pwa_icon_version', '1', 'number', 'L', 'D', null, null, null, false);

        $logoStoragePath = sys_get_temp_dir() . '/setup_ctrl_logo_' . uniqid();
        $defaultIconPath = sys_get_temp_dir() . '/setup_ctrl_logo_defaults_' . uniqid();
        mkdir($defaultIconPath, 0755, true);

        return new UnitLogoService(new UnitLogoProcessor(), $settingService, $logoStoragePath, $defaultIconPath);
    }

    private function solidPngBytes(int $side, int $r, int $g, int $b): string
    {
        $image = imagecreatetruecolor($side, $side);
        $color = imagecolorallocate($image, $r, $g, $b);
        imagefill($image, 0, 0, $color);
        ob_start();
        imagepng($image);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);
        return $bytes;
    }

    public function testIndexRendersSetupForm(): void
    {
        // Bypasses the token gate (bootstrap.php's token.php mechanism,
        // tested separately below) — this test is about the form itself.
        $_SESSION['setup_token_verified'] = true;

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        $request = new Request('GET', '/setup', [], [], [], []);

        $response = $controller->index($request, []);

        $body = $response->getBody();
        $this->assertStringContainsString('Installation', $body);
        $this->assertStringContainsString('db_host', $body);
        $this->assertStringContainsString('db_name', $body);
        $this->assertStringContainsString('site_name', $body);
        $this->assertStringContainsString('mail_mode', $body);
        $this->assertStringContainsString('admin_email', $body);
        $this->assertStringContainsString('_csrf_token', $body);
    }

    public function testTheFirstRunDiscardsThePreviousAuthenticatedIdentity(): void
    {
        \Core\Security\AuthSession::login(1, 'previous@example.com', 'superadmin', str_repeat('a', 64));
        \Core\Security\PendingMagicLink::remember(42);
        \Core\Security\LoginReturn::remember('/previous-account');
        \Core\ScoutYear\ScoutYearSession::setPreview(3);
        \Core\Member\TemporaryMemberSession::set(17);
        \Core\Help\Assistant\AssistantSession::remember('A previous question', 'A previous answer');
        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);

        $response = $controller->index(new Request('GET', '/setup', [], [], [], []), []);

        $this->assertSame([200, false, false], [
            $response->getStatusCode(),
            \Core\Security\AuthSession::isAuthenticated(),
            \Core\Security\PendingMagicLink::matches(42),
        ]);
        $this->assertSame(['/', null, null, []], [
            \Core\Security\LoginReturn::target(),
            \Core\ScoutYear\ScoutYearSession::getPreviewId(),
            \Core\Member\TemporaryMemberSession::get(),
            \Core\Help\Assistant\AssistantSession::history(),
        ]);
    }

    /** Issue #2021: the wizard is one of the ways out of the temporary member mode. */
    public function testDiscardingTheIdentityJournalsTheTemporaryMembersExit(): void
    {
        \Core\Security\AuthSession::login(1, 'previous@example.com', 'superadmin', str_repeat('a', 64));
        \Core\Member\TemporaryMemberSession::set(17);
        $journal = $this->createMock(\Core\Journal\JournalService::class);
        $journal->expects($this->once())->method('log')->with(
            'core',
            'temporary_member_removed',
            'security',
            $this->anything(),
            ['member_year_id' => 17, 'cause' => 'setup'],
            1
        );
        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        $controller->setJournalService($journal);

        $controller->index(new Request('GET', '/setup', [], [], [], []), []);
    }

    private function invokeCleanupFailedSetup(SetupController $controller, bool $createdThisRun): void
    {
        $method = new \ReflectionMethod(SetupController::class, 'cleanupFailedSetup');
        $method->setAccessible(true);
        $method->invoke($controller, $createdThisRun);
    }

    public function testCleanupPreservesAMasterKeyThisRunDidNotCreate(): void
    {
        // A full reset preserves storage/keys/master.key while removing
        // secrets.enc, so setup re-runs as first-time and generateMasterKey()
        // throws "refusing to overwrite" — the cleanup that follows must not
        // delete the pre-existing key, or older encrypted backups become
        // unreadable (audit M11).
        $masterKeyPath = $this->tempDir . '/keys/master.key';
        file_put_contents($masterKeyPath, str_repeat("\x01", 32));

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        $this->invokeCleanupFailedSetup($controller, false);

        $this->assertFileExists($masterKeyPath, 'a preserved master key must survive a failed re-run');
        $this->assertSame(str_repeat("\x01", 32), file_get_contents($masterKeyPath));
    }

    public function testCleanupRemovesAMasterKeyThisRunActuallyCreated(): void
    {
        $masterKeyPath = $this->tempDir . '/keys/master.key';
        file_put_contents($masterKeyPath, str_repeat("\x02", 32));

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        $this->invokeCleanupFailedSetup($controller, true);

        $this->assertFileDoesNotExist($masterKeyPath, 'a key created by the failed run itself must be cleaned up');
    }

    /**
     * The FTP-uploaded installer only ever runs where DNS/hosting already
     * point, so the base URL is knowable from the request itself — no
     * reason to make the operator type it by hand. Still an ordinary
     * editable field, just pre-filled.
     */
    public function testIndexPrefillsBaseUrlFromRequestHost(): void
    {
        $_SESSION['setup_token_verified'] = true;

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        $request = new Request('GET', '/setup', [], [], [], [
            'HTTP_HOST' => 'www.unite-exemple.be',
            'HTTPS' => 'on',
        ]);

        $response = $controller->index($request, []);

        $this->assertStringContainsString('value="https://www.unite-exemple.be"', $response->getBody());
    }

    /**
     * Behind a TLS terminator PHP sees plain HTTP on a site visitors reach
     * over HTTPS; while HTTPS is required the pre-filled URL must not be
     * downgraded by that guess (#751).
     */
    public function testIndexPrefillsAnHttpsBaseUrlBehindATlsTerminatorWhenHttpsIsRequired(): void
    {
        $_SESSION['setup_token_verified'] = true;
        \Core\Http\RequestScheme::setHttpsRequired(true);

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        $request = new Request('GET', '/setup', [], [], [], [
            'HTTP_HOST' => 'www.unite-exemple.be',
            'SERVER_PORT' => '80',
        ]);

        $response = $controller->index($request, []);

        $this->assertStringContainsString('value="https://www.unite-exemple.be"', $response->getBody());
    }

    /**
     * HTTPS is a precondition of a production install (#751): the wizard
     * refuses an http:// base URL while HTTPS is required, and accepts it
     * under the explicit development exception.
     */
    public function testSaveRefusesAnHttpBaseUrlOnlyWhileHttpsIsRequired(): void
    {
        $_SESSION['setup_token_verified'] = true;
        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        $message = 'L&#039;URL de base doit commencer par https://';
        $post = function () use ($controller): string {
            $request = new Request('POST', '/setup/save', [], [
                '_csrf_token' => \Core\Security\CsrfGuard::generateToken(),
                'base_url' => 'http://unite.example',
            ], [], []);

            return $controller->save($request, [])->getBody();
        };

        \Core\Http\RequestScheme::setHttpsRequired(true);
        $this->assertStringContainsString($message, $post());

        \Core\Http\RequestScheme::setHttpsRequired(false);
        $this->assertStringNotContainsString($message, $post());
    }

    /**
     * The cron guidance card must show the real, absolute path to
     * public/cron.php — not a placeholder — whenever the controller knows
     * where it's running from, so the operator can copy-paste the
     * crontab line directly instead of having to work out the path
     * themselves.
     */
    public function testIndexShowsCronScriptPathWhenPublicDirIsKnown(): void
    {
        $_SESSION['setup_token_verified'] = true;

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath, '/home/user/htdocs/public');
        $request = new Request('GET', '/setup', [], [], [], []);

        $response = $controller->index($request, []);

        $this->assertStringContainsString('/home/user/htdocs/public/cron.php', $response->getBody());
    }

    public function testIndexShowsTokenMissingScreenWhenNotInitializedAndNoTokenFile(): void
    {
        unset($_SESSION['setup_token_verified']);
        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath, $this->tempDir);
        $request = new Request('GET', '/setup', [], [], [], []);

        $response = $controller->index($request, []);

        $body = $response->getBody();
        $this->assertStringContainsString("Jeton d'installation requis", $body);
        $this->assertStringNotContainsString('db_host', $body);
        // The example content shown is a well-formed token.php the operator
        // can literally copy-paste — it never generates/persists a "real"
        // secret server-side.
        $this->assertMatchesRegularExpression('/TOKEN:\s*[0-9a-f]{64}/', $body);
    }

    public function testIndexShowsTokenFormWhenTokenFileExistsAndNotYetVerified(): void
    {
        unset($_SESSION['setup_token_verified']);
        file_put_contents($this->tempDir . '/token.php', "<?php /* TOKEN: " . str_repeat('a', 64) . " */\n");

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath, $this->tempDir);
        $request = new Request('GET', '/setup', [], [], [], []);

        $response = $controller->index($request, []);

        $body = $response->getBody();
        $this->assertStringContainsString('name="token"', $body);
        $this->assertStringNotContainsString('db_host', $body);
    }

    public function testVerifyTokenGrantsAccessWithCorrectTokenThenIndexShowsForm(): void
    {
        unset($_SESSION['setup_token_verified']);
        $realToken = str_repeat('b', 64);
        file_put_contents($this->tempDir . '/token.php', "<?php /* TOKEN: {$realToken} */\n");

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath, $this->tempDir);
        $csrf = $this->issueCsrfToken();
        $request = new Request('POST', '/setup/verify-token', [], ['_csrf_token' => $csrf, 'token' => $realToken], [], []);

        $verifyResponse = $controller->verifyToken($request, []);
        $this->assertSame(302, $verifyResponse->getStatusCode());
        $this->assertTrue($_SESSION['setup_token_verified'] ?? false);

        $indexResponse = $controller->index(new Request('GET', '/setup', [], [], [], []), []);
        $this->assertStringContainsString('db_host', $indexResponse->getBody());
    }

    /**
     * The bootstrap's proof (#719, B): the operator typed the token in the
     * installer, which set a cookie the wizard recomputes from token.php on
     * disk — the wizard opens without asking for the token again.
     */
    public function testABootstrapProofOpensTheWizardWithoutTypingTheToken(): void
    {
        unset($_SESSION['setup_token_verified']);
        $token = str_repeat('c', 64);
        file_put_contents($this->tempDir . '/token.php', "<?php /* TOKEN: {$token} */\n");
        $_COOKIE[\Core\Security\BootstrapHandoff::PROOF_COOKIE] = \Core\Security\BootstrapHandoff::proofValue($token, time() + 600);

        try {
            $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath, $this->tempDir);
            $body = $controller->index(new Request('GET', '/setup', [], [], [], []), [])->getBody();
        } finally {
            unset($_COOKIE[\Core\Security\BootstrapHandoff::PROOF_COOKIE]);
        }

        $this->assertStringContainsString('db_host', $body);
        $this->assertTrue($_SESSION['setup_token_verified'] ?? false);
    }

    public function testAProofForAnotherTokenLeavesTheGateClosed(): void
    {
        unset($_SESSION['setup_token_verified']);
        file_put_contents($this->tempDir . '/token.php', "<?php /* TOKEN: " . str_repeat('c', 64) . " */\n");
        $_COOKIE[\Core\Security\BootstrapHandoff::PROOF_COOKIE] = \Core\Security\BootstrapHandoff::proofValue(
            str_repeat('d', 64),
            time() + 600
        );

        try {
            $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath, $this->tempDir);
            $body = $controller->index(new Request('GET', '/setup', [], [], [], []), [])->getBody();
        } finally {
            unset($_COOKIE[\Core\Security\BootstrapHandoff::PROOF_COOKIE]);
        }

        $this->assertStringContainsString('name="token"', $body);
        $this->assertStringNotContainsString('db_host', $body);
        $this->assertArrayNotHasKey('setup_token_verified', $_SESSION);
    }

    /**
     * The restore mode (#719, C): with an archive waiting, the page shows it
     * first, what it announces as plain text, then the database — and none
     * of the cards a restore would overwrite.
     */
    public function testADepositedArchiveTurnsTheWizardIntoItsRestoreMode(): void
    {
        $this->depositArchiveWithComment([
            'format' => \Core\Maintenance\Portable\PortableManifest::FORMAT,
            'format_version' => \Core\Maintenance\Portable\PortableManifest::FORMAT_VERSION,
            'scoutmagic_version' => '1.4.2',
            'site_url' => '<a href="https://piege.example">https://ancien.example</a>',
            'created_at' => '2026-09-30T21:15:00Z',
            'kind' => 'remote',
            'passphrase_generation' => 3,
        ]);

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath, $this->publicDir());
        $body = $controller->index(new Request('GET', '/setup', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('id="deposited-archive-card"', $body);
        $this->assertStringContainsString('id="deposited-restore-card"', $body);
        $this->assertStringContainsString('data-restore-mode="1"', $body);
        $this->assertStringContainsString('db_host', $body);
        // What the archive announces, as plain text — never markup.
        $this->assertStringContainsString('1.4.2', $body);
        $this->assertStringContainsString('Automatique, hors site', $body);
        $this->assertStringContainsString('&lt;a href=&quot;https://piege.example&quot;&gt;', $body);
        $this->assertStringNotContainsString('<a href="https://piege.example">', $body);
        // Left out, not greyed.
        $this->assertStringNotContainsString('id="portable-restore-card"', $body);
        $this->assertStringNotContainsString('id="btn-save"', $body);
        $this->assertStringNotContainsString('id="site_name"', $body);
        $this->assertStringNotContainsString('id="admin_email"', $body);
    }

    public function testWithoutADepositedArchiveTheWizardIsUnchanged(): void
    {
        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath, $this->publicDir());
        $body = $controller->index(new Request('GET', '/setup', [], [], [], []), [])->getBody();

        $this->assertStringNotContainsString('id="deposited-archive-card"', $body);
        $this->assertStringContainsString('data-restore-mode="0"', $body);
        $this->assertStringContainsString('id="portable-restore-card"', $body);
        $this->assertStringContainsString('id="btn-save"', $body);
        // The plain-HTTP warning is in the page, hidden until setup.js
        // sees an insecure context.
        $this->assertMatchesRegularExpression('~class="alert alert-warning d-none" id="setup-insecure-warning"~', $body);
    }

    /** A week untouched is abandoned: purged before the page ever offers it. */
    public function testAnAbandonedDepositIsPurgedBeforeTheWizardShowsIt(): void
    {
        $path = $this->depositArchiveWithComment(['format' => \Core\Maintenance\Portable\PortableManifest::FORMAT]);
        touch($path, time() - \Core\Security\BootstrapHandoff::ABANDONED_AFTER_SECONDS - 60);

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath, $this->publicDir());
        $body = $controller->index(new Request('GET', '/setup', [], [], [], []), [])->getBody();

        $this->assertFileDoesNotExist($path);
        $this->assertStringNotContainsString('id="deposited-archive-card"', $body);
    }

    /**
     * A zip deposited where the bootstrap puts it, carrying a comment.
     *
     * @param array<string, mixed> $comment
     */
    private function depositArchiveWithComment(array $comment): string
    {
        $zipPath = $this->tempDir . '/deposit-' . uniqid() . '.zip';
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE);
        $zip->addFromString('manifest.json', '{}');
        $zip->setArchiveComment((string) json_encode($comment));
        $zip->close();

        return (new \Core\Maintenance\Portable\DepositedArchive($this->tempDir))->adopt($zipPath);
    }

    public function testVerifyTokenRejectsWrongTokenAndCountsTheAttemptOnTheServer(): void
    {
        unset($_SESSION['setup_token_verified']);
        file_put_contents($this->tempDir . '/token.php', "<?php /* TOKEN: " . str_repeat('c', 64) . " */\n");

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath, $this->tempDir);
        $csrf = $this->issueCsrfToken();
        $request = new Request('POST', '/setup/verify-token', [], ['_csrf_token' => $csrf, 'token' => 'wrong-value'], [], []);

        $controller->verifyToken($request, []);

        $this->assertNotTrue($_SESSION['setup_token_verified'] ?? false);
        $this->assertSame(1, $this->serverSideAttempts());
        $this->assertArrayNotHasKey('setup_token_attempts', $_SESSION, 'the count is no longer the session\'s');
    }

    /**
     * Hard stop at the fourth wrong guess, then the ladder climbs (issue
     * #1270: kept in the file the bootstrap uses, since there is no
     * database yet at this point — Core\Security\LoginThrottler's pattern
     * doesn't apply pre-init).
     */
    public function testVerifyTokenLocksOutAfterFourFailedAttempts(): void
    {
        unset($_SESSION['setup_token_verified']);
        file_put_contents($this->tempDir . '/token.php', "<?php /* TOKEN: " . str_repeat('d', 64) . " */\n");

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath, $this->tempDir);

        for ($i = 0; $i < 10; $i++) {
            $csrf = $this->issueCsrfToken();
            $request = new Request('POST', '/setup/verify-token', [], ['_csrf_token' => $csrf, 'token' => 'still-wrong'], [], []);
            $controller->verifyToken($request, []);
        }

        $this->assertSame(4, $this->serverSideAttempts(), 'a locked gate counts nothing more');
        $response = $controller->index(new Request('GET', '/setup', [], [], [], []), []);
        $this->assertStringContainsString('Trop de tentatives', $response->getBody());
    }

    /**
     * Issue #1270: the visitor's cookie held the count, so throwing it away
     * started again. A new session finds the gate as the last one left it.
     */
    public function testAClearedSessionDoesNotResetTheAttempts(): void
    {
        $token = str_repeat('e', 64);
        file_put_contents($this->tempDir . '/token.php', "<?php /* TOKEN: {$token} */\n");
        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath, $this->tempDir);
        for ($i = 0; $i < 4; $i++) {
            $csrf = $this->issueCsrfToken();
            $controller->verifyToken(
                new Request('POST', '/setup/verify-token', [], ['_csrf_token' => $csrf, 'token' => 'wrong'], [], []),
                []
            );
        }

        $_SESSION = [];
        $csrf = $this->issueCsrfToken();
        $response = $controller->verifyToken(
            new Request('POST', '/setup/verify-token', [], ['_csrf_token' => $csrf, 'token' => $token], [], []),
            []
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertNotTrue($_SESSION['setup_token_verified'] ?? false, 'the right token is not even read while locked');
        $index = $controller->index(new Request('GET', '/setup', [], [], [], []), []);
        $this->assertStringContainsString('Trop de tentatives', $index->getBody());
    }

    public function testTheRightTokenResetsTheServerSideCount(): void
    {
        $token = str_repeat('f', 64);
        file_put_contents($this->tempDir . '/token.php', "<?php /* TOKEN: {$token} */\n");
        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath, $this->tempDir);
        foreach (['wrong', 'wrong', $token] as $typed) {
            $csrf = $this->issueCsrfToken();
            $controller->verifyToken(
                new Request('POST', '/setup/verify-token', [], ['_csrf_token' => $csrf, 'token' => $typed], [], []),
                []
            );
        }

        $this->assertTrue($_SESSION['setup_token_verified'] ?? false);
        $this->assertSame(0, $this->serverSideAttempts());
    }

    /** Issue #1270: the bootstrap asks for exactly 64 characters, so does the wizard. */
    public function testATokenFileWithAShortTokenIsNoTokenAtAll(): void
    {
        unset($_SESSION['setup_token_verified']);
        file_put_contents($this->tempDir . '/token.php', "<?php /* TOKEN: abc123 */\n");
        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath, $this->tempDir);

        $csrf = $this->issueCsrfToken();
        $controller->verifyToken(
            new Request('POST', '/setup/verify-token', [], ['_csrf_token' => $csrf, 'token' => 'abc123'], [], []),
            []
        );

        $this->assertNotTrue($_SESSION['setup_token_verified'] ?? false);
        $body = $controller->index(new Request('GET', '/setup', [], [], [], []), [])->getBody();
        $this->assertStringContainsString('64 caractères hexadécimaux', $body);
        $this->assertStringNotContainsString('name="token"', $body, 'no form to type a token that cannot be right');
    }

    public function testDeletingTheTokenFileAlsoForgetsTheCount(): void
    {
        $access = new \Core\Security\SetupTokenAttempts($this->tempDir);
        $access->verify('wrong', str_repeat('a', 64), time());
        $this->assertFileExists($this->tempDir . '/' . \Core\Security\SetupTokenAttempts::ACCESS_FILE);

        $access->clear();

        $this->assertFileDoesNotExist($this->tempDir . '/' . \Core\Security\SetupTokenAttempts::ACCESS_FILE);
    }

    private function serverSideAttempts(): int
    {
        $raw = (string) @file_get_contents($this->tempDir . '/' . \Core\Security\SetupTokenAttempts::ACCESS_FILE);
        preg_match('/\/\*(.*)\*\//s', $raw, $matches);
        $data = json_decode(trim($matches[1] ?? ''), true);

        return (int) (is_array($data) ? ($data[\Core\Security\SetupTokenAttempts::KEY_ATTEMPTS] ?? 0) : 0);
    }

    public function testIndexShowsConfigurationWhenInitialized(): void
    {
        $this->secretManager->generateMasterKey();
        $this->secretManager->writeSecrets([
            'db_host' => 'localhost',
            'db_port' => 3306,
            'db_name' => 'test',
            'db_user' => 'root',
            'db_password' => 'pass',
            'site_name' => 'Mon Unité',
            'short_name' => '25SV',
            'base_url' => 'https://example.com',
            'mail_mode' => 'smtp',
            'smtp_host' => 'smtp.test.com',
            'smtp_port' => 587,
            'smtp_user' => 'user',
            'smtp_password' => 'pass',
            'mail_from_address' => 'a@b.com',
            'mail_from_name' => 'Test',
            'dkim_selector' => 'mail',
            'dmarc_report_email' => 'dmarc@b.com',
        ]);

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        $request = new Request('GET', '/setup', [], [], [], []);

        $response = $controller->index($request, []);

        $body = $response->getBody();
        $this->assertStringContainsString('Configuration du site', $body);
        $this->assertStringContainsString('Mon Unité', $body);

        // **What an initialised site's page no longer offers** (issue #336).
        // Each of these had a home of its own by the time this ran, and the
        // same field on two screens is the thing that ends up with two
        // values — the one that loses being whichever page the operator did
        // not open.
        //
        // This test asserted the opposite until #336: « Admin section should
        // appear with update wording ». It was right about the page as it
        // was, which is why it is rewritten rather than deleted.
        foreach (['mail_mode', 'smtp_host', 'smtp_user', 'admin_email', 'admin_password', 'regenerate_dkim'] as $gone) {
            $this->assertStringNotContainsString(
                'name="' . $gone . '"',
                $body,
                $gone . ' is still offered by the page of an initialised site'
            );
        }
        $this->assertStringNotContainsString('Tester l\'envoi d\'email', $body);
        $this->assertStringNotContainsString('Clé publique (pour l\'enregistrement DNS)', $body);

        // And each one says where it went instead, which is the half that
        // makes hiding it defensible.
        $this->assertStringContainsString('/config/courrier-sortant/fournisseurs', $body);
        $this->assertStringContainsString('/config/courrier-sortant/sonde', $body);
        $this->assertStringContainsString('/config/courrier-sortant/authentification', $body);
        $this->assertStringContainsString('/config/superadmins', $body);
    }

    /**
     * The settings table refusing the site's name — a trigger here, as an
     * engine that refuses a write: the page says the configuration could
     * not be saved, rather than « Configuration enregistrée avec succès »
     * for a name that was not, and the name on file is the old one. It
     * used to be swallowed, on the belief that the key might not be
     * registered yet; on this path it always is (public/index.php).
     */
    public function testASettingTheTableRefusesIsReportedRatherThanCalledSaved(): void
    {
        $this->initialisedSiteSecrets();
        $pdo = DatabaseTestHelper::createTestDatabase();
        $settings = new SettingService(new SettingRepository($pdo));
        $settings->register('site_name', 'Mon Unité', 'text', 'Nom', 'Nom');
        $settings->register('short_name', '25SV', 'text', 'Nom court', 'Nom court');
        $settings->register('base_url', 'https://example.com', 'url', 'URL', 'URL');
        $pdo->exec(
            "CREATE TRIGGER refuse_site_name BEFORE UPDATE ON settings WHEN NEW.setting_key = 'site_name'
             BEGIN SELECT RAISE(ABORT, 'écriture refusée'); END"
        );
        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        $controller->setSettingService($settings);

        $response = $this->postConfigUpdate($controller, 'Mon Unité renommée');

        $this->assertSame('/setup', $response->getHeaders()['Location'] ?? null);
        $this->assertSame(
            [
                'type' => 'error',
                'message' => 'Erreur lors de la sauvegarde : la configuration n\'a pas pu être enregistrée. '
                    . 'Vérifiez les paramètres de la base de données et les droits d\'écriture sur storage/, '
                    . 'puis réessayez.',
            ],
            \Core\Http\FlashMessage::get()
        );
        $settings->clearCache();
        $this->assertSame('Mon Unité', $settings->get('site_name'));
    }

    /**
     * The three names are one decision: the table refusing the SECOND of
     * them leaves the first unwritten too. Written one by one, the new
     * site name stayed on file under an error saying nothing was saved.
     */
    public function testARefusedShortNameLeavesTheNewSiteNameUnwrittenToo(): void
    {
        $this->initialisedSiteSecrets();
        $pdo = DatabaseTestHelper::createTestDatabase();
        $settings = new SettingService(new SettingRepository($pdo));
        $settings->register('site_name', 'Mon Unité', 'text', 'Nom', 'Nom');
        $settings->register('short_name', '24SV', 'text', 'Nom court', 'Nom court');
        $settings->register('base_url', 'https://old.example.com', 'url', 'URL', 'URL');
        $pdo->exec(
            "CREATE TRIGGER refuse_short_name BEFORE UPDATE ON settings WHEN NEW.setting_key = 'short_name'
             BEGIN SELECT RAISE(ABORT, 'écriture refusée'); END"
        );
        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        $controller->setSettingService($settings);

        $response = $this->postConfigUpdate($controller, 'Mon Unité renommée');

        $this->assertSame('/setup', $response->getHeaders()['Location'] ?? null);
        $this->assertSame('error', \Core\Http\FlashMessage::get()['type'] ?? null);
        $settings->clearCache();
        $this->assertSame(
            ['Mon Unité', '24SV', 'https://old.example.com'],
            [$settings->get('site_name'), $settings->get('short_name'), $settings->get('base_url')]
        );
    }

    /**
     * secrets.enc that the master key no longer opens: the save is refused
     * with the same sentence, and the file is left exactly as it was.
     */
    public function testAConfigUpdateOverUnreadableSecretsIsRefusedAndWritesNothing(): void
    {
        $this->initialisedSiteSecrets();
        $unreadable = 'plus un fichier de secrets';
        file_put_contents($this->tempDir . '/config/secrets.enc', $unreadable);
        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);

        $response = $this->postConfigUpdate($controller, 'Mon Unité renommée');

        $this->assertSame('/setup', $response->getHeaders()['Location'] ?? null);
        $flash = \Core\Http\FlashMessage::get();
        $this->assertSame('error', $flash['type'] ?? null);
        $this->assertStringStartsWith(
            'Erreur lors de la sauvegarde : la configuration',
            (string) ($flash['message'] ?? '')
        );
        $this->assertSame($unreadable, file_get_contents($this->tempDir . '/config/secrets.enc'));
    }

    /**
     * An installed site: its keys, its credentials, and a database one of
     * whose accounts those keys open — what a save checks before it writes
     * anything (issue #2138).
     *
     * @param array<string, mixed> $secrets over the defaults
     */
    private function initialisedSiteSecrets(array $secrets = []): \PDO
    {
        $pdo = $this->productionEngine();
        $encryptionKey = random_bytes(32);
        $blindIndexKey = random_bytes(32);
        $credentials = $this->engineFields($pdo);
        $this->secretManager->generateMasterKey();
        $this->secretManager->writeSecrets($secrets + ['db_port' => (int) $credentials['db_port']] + $credentials + [
            'encryption_key' => base64_encode($encryptionKey),
            'blind_index_key' => base64_encode($blindIndexKey),
        ]);
        $this->insertAccount($pdo, new EncryptionService($encryptionKey, $blindIndexKey));

        return $pdo;
    }

    private function insertAccount(\PDO $pdo, EncryptionService $encryption): void
    {
        (new UserAccountRepository($pdo, $encryption))->create('chef@example.be', true);
    }

    /**
     * The form's fields for `productionEngine()`'s database.
     *
     * @return array<string, string>
     */
    private function engineFields(\PDO $pdo): array
    {
        $credentials = self::productionEngineCredentials();

        return [
            'db_host' => $credentials['host'],
            'db_port' => (string) $credentials['port'],
            'db_name' => (string) $pdo->query('SELECT DATABASE()')->fetchColumn(),
            'db_user' => $credentials['user'],
            'db_password' => $credentials['password'],
        ];
    }

    /** @param array<string, string> $fields over the credentials on file, password left blank */
    private function postConfigUpdate(
        SetupController $controller,
        string $siteName,
        array $fields = []
    ): \Core\Http\Response {
        $this->issueCsrfToken();
        $log = (string) tempnam(sys_get_temp_dir(), 'setup_log_');
        $previousLog = ini_set('error_log', $log);
        try {
            return $controller->save(new Request('POST', '/setup/save', [], $fields + [
                'db_password' => '',
                'site_name' => $siteName,
                'short_name' => '25SV',
                'base_url' => 'https://example.com',
            ] + $this->engineFields($this->productionEngineSchemaConnection()->getPdo()), [], []), []);
        } finally {
            ini_set('error_log', (string) $previousLog);
            @unlink($log);
        }
    }

    /** @return array{0: SetupController, 1: SettingService} over a settings table of its own */
    private function configuredController(): array
    {
        $pdo = DatabaseTestHelper::createTestDatabase();
        $settings = new SettingService(new SettingRepository($pdo));
        $settings->register('site_name', 'Mon Unité', 'text', 'Nom', 'Nom');
        $settings->register('short_name', '24SV', 'text', 'Nom court', 'Nom court');
        $settings->register('base_url', 'https://old.example.com', 'url', 'URL', 'URL');
        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        $controller->setSettingService($settings);
        $controller->setJournalService(
            new \Core\Journal\JournalService(new \Core\Journal\JournalRepository($pdo))
        );
        $this->configuredPdo = $pdo;

        return [$controller, $settings];
    }

    /** @return iterable<string, array{0: array<string, string>, 1: string, 2: string}> */
    public static function refusedCredentialsProvider(): iterable
    {
        yield 'a wrong password' => [
            ['db_password' => 'mauvais'], 'unreachable', 'refusé par le serveur',
        ];
        yield 'a database that does not exist' => [
            ['db_name' => 'une_base_qui_n_existe_pas'], 'unreachable', 'n\'existe pas sur ce serveur',
        ];
        yield 'a database name that redirects the connection' => [
            ['db_name' => 'x;host=ailleurs.invalid'], 'unreachable', 'a échoué',
        ];
        yield 'another account without its password' => [
            ['db_user' => 'personne_ici'], 'password_required', 'mot de passe',
        ];
        yield 'another server without the password' => [
            ['db_host' => 'ailleurs.invalid'], 'password_required', 'mot de passe',
        ];
    }

    /**
     * Issue #2138. Wrong credentials used to be written first and tested
     * afterwards: every page then answered 500, this one included.
     *
     * @param array<string, string> $fields
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusedCredentialsProvider')]
    public function testCredentialsThatDoNotAnswerChangeNothing(array $fields, string $reason, string $said): void
    {
        $this->initialisedSiteSecrets();
        $this->assertSaveRefused($fields, $reason, $said);
    }

    /** The same database emptied, or holding another site's accounts. */
    public function testADatabaseThatIsNotThisSitesChangesNothing(): void
    {
        $pdo = $this->initialisedSiteSecrets();
        $pdo->exec('DELETE FROM user_accounts');
        $this->assertSaveRefused([], 'not_this_site', 'Copiez d\'abord la base');

        $this->insertAccount($pdo, new EncryptionService(random_bytes(32), random_bytes(32)));
        $this->assertSaveRefused([], 'not_this_site', 'Copiez d\'abord la base');
    }

    /** @param array<string, string> $fields */
    private function assertSaveRefused(array $fields, string $reason, string $said): void
    {
        $secretsFile = $this->tempDir . '/config/secrets.enc';
        $before = file_get_contents($secretsFile);
        [$controller, $settings] = $this->configuredController();

        $response = $this->postConfigUpdate($controller, 'Mon Unité renommée', $fields);

        $this->assertSame(200, $response->getStatusCode(), 'the page answers, with what was typed');
        $this->assertStringContainsString('Mon Unité renommée', $response->getBody());
        $this->assertStringContainsString($said, html_entity_decode($response->getBody(), ENT_QUOTES));
        $this->assertStringContainsString(
            'Rien n\'a été modifié.',
            html_entity_decode($response->getBody(), ENT_QUOTES)
        );
        $this->assertStringNotContainsString('mauvais', $response->getBody());
        $this->assertSame($before, file_get_contents($secretsFile));
        $settings->clearCache();
        $this->assertSame('Mon Unité', $settings->get('site_name'));
        $context = $this->configuredPdo->query(
            "SELECT context FROM event_log WHERE event_type = 'setup_database_refused'"
        )->fetchColumn();
        $this->assertSame(['reason' => $reason], json_decode((string) $context, true));
    }

    /**
     * « Tester la connexion » unlocks « Enregistrer »: with the password
     * field empty it tries the one on file, and never towards a server it
     * was not typed for.
     */
    public function testTheConnectionTestUsesTheStoredPasswordOnlyWhereItWasTypedFor(): void
    {
        $fields = ['db_password' => ''] + $this->engineFields($this->initialisedSiteSecrets());

        $this->assertTrue($this->askTheWizard('testDatabase', $fields)['success']);

        $elsewhere = $this->askTheWizard('testDatabase', ['db_host' => 'ailleurs.invalid'] + $fields);
        $this->assertFalse($elsewhere['success']);
        $this->assertSame(\Core\Security\StoredCredentialDestination::PASSWORD_REQUIRED, $elsewhere['message']);
    }

    /** An empty password field keeps the one on file, and the save goes through. */
    public function testASaveWithTheSameCredentialsKeepsTheStoredPassword(): void
    {
        $this->initialisedSiteSecrets();
        $before = $this->secretManager->readSecrets();
        [$controller, $settings] = $this->configuredController();

        $this->postConfigUpdate($controller, 'Mon Unité renommée');

        $this->assertSame('success', \Core\Http\FlashMessage::get()['type'] ?? null);
        $this->assertSame($before, $this->secretManager->readSecrets());
        $settings->clearCache();
        $this->assertSame('Mon Unité renommée', $settings->get('site_name'));
    }

    /**
     * Moving to a copy of the database: the name and the address typed on
     * the same form belong in the copy, not in the one being left.
     */
    public function testAChangedDatabaseReceivesTheNameAndTheAddress(): void
    {
        $copy = $this->initialisedSiteSecrets(['db_name' => 'la_base_quittee']);
        $inTheCopy = new SettingService(new SettingRepository($copy));
        $inTheCopy->register('site_name', 'Mon Unité', 'text', 'Nom', 'Nom');
        $inTheCopy->register('short_name', '24SV', 'text', 'Nom court', 'Nom court');
        $inTheCopy->register('base_url', 'https://old.example.com', 'url', 'URL', 'URL');
        [$controller, $settings] = $this->configuredController();

        $this->postConfigUpdate($controller, 'Mon Unité renommée');

        $this->assertSame('success', \Core\Http\FlashMessage::get()['type'] ?? null);
        $this->assertSame($this->engineFields($copy)['db_name'], $this->secretManager->readSecrets()['db_name']);
        $inTheCopy->clearCache();
        $this->assertSame(
            ['Mon Unité renommée', 'https://example.com'],
            [$inTheCopy->get('site_name'), $inTheCopy->get('base_url')]
        );
        $settings->clearCache();
        $this->assertSame('Mon Unité', $settings->get('site_name'), 'the database being left is not touched');
        $context = $copy->query("SELECT context FROM event_log WHERE event_type = 'setup_completed'")->fetchColumn();
        $this->assertSame(['database_changed' => true], json_decode((string) $context, true));
    }

    /** A copy whose structure cannot be brought up to date is not moved to. */
    public function testAChangedDatabaseThatRefusesTheMigrationIsNotMovedTo(): void
    {
        $this->initialisedSiteSecrets(['db_name' => 'la_base_quittee']);
        mkdir($this->tempDir . '/schema', 0755, true);
        file_put_contents(
            $this->tempDir . '/schema/core.sql',
            "CREATE TABLE refused_probe (\n    id INT UNSIGNED NOT NULL AUTO_INCREMENT,\n    PRIMARY KEY (id),\n"
            . "    CONSTRAINT fk_refused FOREIGN KEY (id) REFERENCES nowhere_at_all(id)\n) ENGINE=InnoDB;\n"
        );
        $before = file_get_contents($this->tempDir . '/config/secrets.enc');
        $controller = new SetupController(
            $this->twig,
            $this->secretManager,
            $this->dkimManager,
            $this->tempDir . '/schema/core.sql'
        );

        // As many times as it takes the runner to give up, and once more:
        // giving up caches the schema hash, which must not let it through.
        for ($attempt = 0; $attempt <= \Core\Database\MigrationRunner::CONVERGENCE_ATTEMPTS; $attempt++) {
            $response = $this->postConfigUpdate($controller, 'Mon Unité renommée');

            $this->assertSame(200, $response->getStatusCode(), 'attempt ' . $attempt);
            $this->assertStringContainsString('refuse la mise à jour de sa structure', $response->getBody());
        }
        $this->assertSame($before, file_get_contents($this->tempDir . '/config/secrets.enc'));
    }

    /** « Kept » is the password on file when the save writes, not when it began. */
    public function testAPasswordChangedByAnotherSaveMeanwhileIsNotPutBack(): void
    {
        $this->initialisedSiteSecrets();
        $racing = new class (
            $this->tempDir . '/keys/master.key',
            $this->tempDir . '/config/secrets.enc'
        ) extends SecretManager {
            public function updateSecrets(callable $change): void
            {
                parent::updateSecrets(static fn(array $current): array => ['db_password' => 'le-nouveau'] + $current);
                parent::updateSecrets($change);
            }
        };

        $this->postConfigUpdate(
            new SetupController($this->twig, $racing, $this->dkimManager, $this->schemaPath),
            'Mon Unité renommée'
        );

        $this->assertSame('le-nouveau', $this->secretManager->readSecrets()['db_password']);
    }

    /** The secrets that cannot be written, last: the names go back with them. */
    public function testSecretsThatCannotBeWrittenLeaveTheNamesAsTheyWere(): void
    {
        $this->initialisedSiteSecrets();
        [, $settings] = $this->configuredController();
        $refusing = new class (
            $this->tempDir . '/keys/master.key',
            $this->tempDir . '/config/secrets.enc'
        ) extends SecretManager {
            public function updateSecrets(callable $change): void
            {
                throw new \RuntimeException('disk full');
            }
        };
        $controller = new SetupController($this->twig, $refusing, $this->dkimManager, $this->schemaPath);
        $controller->setSettingService($settings);

        $this->postConfigUpdate($controller, 'Mon Unité renommée');

        $this->assertSame('error', \Core\Http\FlashMessage::get()['type'] ?? null);
        $settings->clearCache();
        $this->assertSame('Mon Unité', $settings->get('site_name'));
    }

    /**
     * **Hiding a field does not stop a POST carrying it**, and here that
     * was the whole danger rather than a theoretical one.
     *
     * With the relay fields gone from the form, `mail_mode` fell back to
     * 'smtp' and `smtp_host` to '': the validation then refused EVERY save
     * of this page (« L'hôte SMTP est requis en mode SMTP. ») and, had it
     * passed, the write would have erased the relay — those four keys are
     * the first entry of the provider chain, not a copy of it.
     */
    public function testAnInitialisedSiteSavesWithoutTheFieldsItNoLongerShows(): void
    {
        // Another database on file than the one posted below: that is what
        // proves the file was rewritten.
        $pdo = $this->initialisedSiteSecrets([
            'db_name' => 'une_autre_base',
            'site_name' => 'Mon Unité',
            'short_name' => '25SV',
            'base_url' => 'https://example.com',
            'mail_mode' => 'smtp',
            'smtp_host' => 'relais.example.be',
            'smtp_port' => 2525,
            'smtp_user' => 'envoi@example.be',
            'smtp_password' => 'le-mot-de-passe-du-relais',
        ]);

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);

        // Exactly what the page now posts: no mail_mode, no smtp_*, no
        // admin_*, no regenerate_dkim.
        //
        // The token matters here beyond ceremony: without it `save()`
        // returns the CSRF guard's 302 before reaching any of this, which
        // an « is it not a 422? » assertion accepts happily. That is how
        // the first version of this test passed while proving nothing.
        $this->issueCsrfToken();
        $response = $controller->save(new Request('POST', '/setup/save', [], [
            'db_password' => '',
            'site_name' => 'Mon Unité renommée',
            'short_name' => '25SV',
            'base_url' => 'https://example.com',
        ] + $this->engineFields($pdo), [], []), []);

        $this->assertNotSame(
            422,
            $response->getStatusCode(),
            'the page of an initialised site refused its own submission'
        );

        $after = $this->secretManager->readSecrets();

        // **The premise, asserted before anything else.** Without it the
        // test passes when the save never reached the write at all — every
        // « was erased » assertion below then holds trivially, and the
        // mutation that puts the relay write back stays green. Measured:
        // that is exactly what the first version of this test did.
        //
        // `db_name` and not `site_name`: the site's name goes to the
        // settings TABLE on this path, and only the database credentials
        // reach `secrets.enc` — so asserting the name proved nothing about
        // whether the file had been rewritten, which is the question here.
        $this->assertSame(
            $this->engineFields($pdo)['db_name'],
            $after['db_name'] ?? null,
            'the save did not reach the secrets write, so this test proves nothing about the relay'
        );
        $this->assertSame('relais.example.be', $after['smtp_host'] ?? null, 'the relay host was erased');
        $this->assertSame(2525, $after['smtp_port'] ?? null, 'the relay port was erased');
        $this->assertSame('envoi@example.be', $after['smtp_user'] ?? null, 'the relay user was erased');
        $this->assertSame(
            'le-mot-de-passe-du-relais',
            $after['smtp_password'] ?? null,
            'the relay password was erased'
        );
        $this->assertSame('smtp', $after['mail_mode'] ?? null, 'the send mode was rewritten');
    }

    /**
     * **And posted by hand, they are still ignored** — which is the half
     * that a hidden field cannot provide.
     *
     * `regenerate_dkim` would rotate the signing key from a page that says
     * nothing about the DNS record having to follow, and `admin_email` plus
     * `admin_password` would set the password of ANY address and make it a
     * superadmin, from the page whose subject is the server. Both are
     * refused at the controller rather than merely absent from the form.
     */
    public function testAHandPostedRegenerationOrAdminAccountIsIgnoredOnAnInitialisedSite(): void
    {
        $pdo = $this->initialisedSiteSecrets([
            'db_name' => 'une_autre_base',
            'site_name' => 'Mon Unité',
            'short_name' => '25SV',
            'base_url' => 'https://example.com',
        ]);
        $this->dkimManager->generateKey();
        $before = $this->dkimManager->getPublicKey();
        $this->assertNotSame('', (string) $before, 'the fixture needs a key for its rotation to be observable');

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);

        $this->issueCsrfToken();
        $controller->save(new Request('POST', '/setup/save', [], [
            // The database is DIFFERENT from the stored fixture, and that is
            // the premise assertion rather than a detail: posting the same
            // one, as this test first did, proves nothing at all — the value
            // reads back the same whether the save ran or returned on the
            // first validation error, so every assertion below would have
            // passed over a save that never happened.
            'db_password' => '',
            'site_name' => 'Mon Unité',
            'short_name' => '25SV',
            'base_url' => 'https://example.com',
            // Neither of these is on the page any more.
            'regenerate_dkim' => '1',
            'admin_email' => 'quelquun-dautre@example.be',
            'admin_password' => 'Un-mot-de-passe-long-1!',
            'admin_password_confirm' => 'Un-mot-de-passe-long-1!',
        ] + $this->engineFields($pdo), [], []), []);

        $this->assertSame(
            $this->engineFields($pdo)['db_name'],
            $this->secretManager->readSecrets()['db_name'] ?? null,
            'the save did not reach handleConfigUpdate(), so nothing below is tested'
        );

        $this->assertSame(
            $before,
            $this->dkimManager->getPublicKey(),
            'a hand-posted regenerate_dkim rotated the signing key from a page that no longer offers it'
        );

        $after = $this->secretManager->readSecrets();
        $this->assertArrayNotHasKey(
            'admin_email',
            $after,
            'a hand-posted admin_email was recorded by a page that no longer offers it'
        );

        $this->assertSame('1', (string) $pdo->query('SELECT COUNT(*) FROM user_accounts')->fetchColumn());
        // And the method that wrote one is GONE, whatever path is taken.
        $this->assertFalse(
            method_exists(SetupController::class, 'upsertAdminAccount'),
            'the page that no longer offers an administrator field has a method to write one again'
        );
    }

    /**
     * The single remaining activation point for the configuration mode
     * lives on the Espace chefs d'U page (config/general.html.twig) —
     * this page must not carry a second one anymore.
     */
    public function testIndexNoLongerShowsTheModeConfigurationCard(): void
    {
        $this->secretManager->generateMasterKey();
        $this->secretManager->writeSecrets(['site_name' => 'Mon Unité']);

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        $request = new Request('GET', '/setup', [], [], [], []);

        $response = $controller->index($request, []);

        $body = $response->getBody();
        $this->assertStringNotContainsString('Mode configuration', $body);
        $this->assertStringNotContainsString('/config-mode/', $body);
    }

    public function testIndexOrdersParametresGenerauxCardBeforeBaseDeDonnees(): void
    {
        $this->secretManager->generateMasterKey();
        $this->secretManager->writeSecrets(['site_name' => 'Mon Unité']);

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        $request = new Request('GET', '/setup', [], [], [], []);

        $body = $controller->index($request, [])->getBody();

        $generalPos = strpos($body, 'Paramètres généraux');
        $dbPos = strpos($body, 'Base de données');
        $this->assertNotFalse($generalPos);
        $this->assertNotFalse($dbPos);
        $this->assertLessThan($dbPos, $generalPos);
    }

    public function testIndexShowsLogoUploadBlockWhenInitializedAndServiceWired(): void
    {
        $this->secretManager->generateMasterKey();
        $this->secretManager->writeSecrets(['site_name' => 'Mon Unité']);

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        $controller->setUnitLogoService($this->buildUnitLogoService());
        $request = new Request('GET', '/setup', [], [], [], []);

        $body = $controller->index($request, [])->getBody();

        $this->assertStringContainsString('Logo de l\'unité', $body);
        $this->assertStringContainsString('context=unit_logo&return=/setup', $body);
        $this->assertStringNotContainsString('unit-logo-delete-btn', $body);
    }

    public function testIndexShowsDeleteAndNotifyIosButtonsOnceACustomLogoExists(): void
    {
        $this->secretManager->generateMasterKey();
        $this->secretManager->writeSecrets(['site_name' => 'Mon Unité']);

        $unitLogoService = $this->buildUnitLogoService();
        $unitLogoService->storeUploadedLogo($this->solidPngBytes(400, 1, 2, 3), 'image/png');

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        $controller->setUnitLogoService($unitLogoService);
        $request = new Request('GET', '/setup', [], [], [], []);

        $body = $controller->index($request, [])->getBody();

        $this->assertStringContainsString('unit-logo-delete-btn', $body);
        $this->assertStringContainsString('unit-logo-notify-ios-btn', $body);
    }

    /**
     * First-run safety (before secrets.enc exists): SetupController's
     * UnitLogoService is never wired in this state (public/index.php only
     * calls setUnitLogoService() from the normal-boot branch) — the logo
     * block must not render at all rather than link into an upload flow
     * that has no database/session to work against yet, and the page must
     * render without error.
     */
    public function testIndexHidesLogoUploadBlockWhenNotInitialized(): void
    {
        $_SESSION['setup_token_verified'] = true;

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        $request = new Request('GET', '/setup', [], [], [], []);

        $response = $controller->index($request, []);

        $this->assertSame(200, $response->getStatusCode());
        $body = $response->getBody();
        $this->assertStringContainsString('Installation', $body);
        $this->assertStringNotContainsString('Logo de l\'unité', $body);
        $this->assertStringNotContainsString('context=unit_logo', $body);
    }

    public function testTestDatabaseReturnsJsonErrorWithInvalidCredentials(): void
    {
        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        $request = new Request('POST', '/setup/test-db', [], [
            'db_host' => 'invalid.invalid.host',
            'db_port' => '9999',
            'db_name' => 'nonexistent',
            'db_user' => 'nobody',
            'db_password' => 'wrong',
        ], [], []);

        $response = $controller->testDatabase($request, []);

        $json = json_decode($response->getBody(), true);
        $this->assertFalse($json['success']);
        $this->assertNotEmpty($json['message']);
    }

    /**
     * The connection test's reply is displayed as-is by setup.js. It used
     * to be the PDOException's own message — the DSN, the MySQL driver's
     * English, and the account name it tried, all on the setup page. See
     * Core\Database\Connection::testConnection().
     */
    public function testTestDatabaseNeverReturnsTheDriverMessageOrTheCredentialsItTried(): void
    {
        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        $_POST['_csrf_token'] = \Core\Security\CsrfGuard::generateToken();
        $request = new Request('POST', '/setup/test-db', [], [
            'db_host' => 'invalid.invalid.host',
            'db_port' => '9999',
            'db_name' => 'nonexistent',
            'db_user' => 'nobody',
            'db_password' => 'wrong',
        ], [], []);

        $json = json_decode($controller->testDatabase($request, [])->getBody(), true);

        $this->assertFalse($json['success']);
        $this->assertStringNotContainsString('SQLSTATE', $json['message']);
        $this->assertStringNotContainsString('mysql:', $json['message']);
        $this->assertStringNotContainsString('invalid.invalid.host', $json['message']);
        $this->assertStringNotContainsString('nonexistent', $json['message']);
        $this->assertStringNotContainsString('nobody', $json['message']);
        $this->assertStringContainsString('base de données', $json['message']);
    }

    /**
     * Regression: a database left over from a prior install (files
     * replaced, database untouched) generates a brand-new encryption key
     * against old encrypted rows — a guaranteed DecryptionException down
     * the line. testDatabase() must flag this so the wizard can warn
     * before install proceeds, rather than only failing much later.
     *
     * @group database
     */
    #[\PHPUnit\Framework\Attributes\Group('database')]
    public function testTestDatabaseReportsExistingTablesOnAFreshSetup(): void
    {
        [$pdo, $params] = $this->connectToTestDatabase();
        $pdo->exec('CREATE TABLE leftover_table (id INT PRIMARY KEY)');

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        $_POST['_csrf_token'] = \Core\Security\CsrfGuard::generateToken();
        $request = new Request('POST', '/setup/test-db', [], $params, [], []);

        $json = json_decode($controller->testDatabase($request, [])->getBody(), true);

        $this->assertTrue($json['success']);
        $this->assertTrue($json['has_existing_tables']);
        $this->assertSame(1, $json['table_count']);

        $this->dropAllTables($pdo);
    }

    /**
     * @group database
     */
    #[\PHPUnit\Framework\Attributes\Group('database')]
    public function testTestDatabaseReportsNoExistingTablesOnAnEmptyDatabase(): void
    {
        [$pdo, $params] = $this->connectToTestDatabase();
        $this->dropAllTables($pdo);

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        $_POST['_csrf_token'] = \Core\Security\CsrfGuard::generateToken();
        $request = new Request('POST', '/setup/test-db', [], $params, [], []);

        $json = json_decode($controller->testDatabase($request, [])->getBody(), true);

        $this->assertTrue($json['success']);
        $this->assertFalse($json['has_existing_tables']);
        $this->assertSame(0, $json['table_count']);
    }

    /**
     * testDatabase() is also reused by the already-initialized "update
     * settings" flow, where the site's own database is never empty by
     * definition — has_existing_tables must not be reported there, or
     * every settings save would show a spurious "empty the database"
     * warning.
     */
    public function testTestDatabaseOmitsExistingTablesFlagWhenAlreadyInitialized(): void
    {
        $this->secretManager->generateMasterKey();
        $this->secretManager->writeSecrets(['db_host' => 'x', 'db_port' => 3306, 'db_name' => 'x', 'db_user' => 'x', 'db_password' => 'x']);

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        $request = new Request('POST', '/setup/test-db', [], [
            'db_host' => 'invalid.invalid.host',
            'db_port' => '9999',
            'db_name' => 'nonexistent',
            'db_user' => 'nobody',
            'db_password' => 'wrong',
        ], [], []);

        $json = json_decode($controller->testDatabase($request, [])->getBody(), true);

        $this->assertArrayNotHasKey('has_existing_tables', $json);
    }

    /**
     * @group database
     */
    #[\PHPUnit\Framework\Attributes\Group('database')]
    public function testInstallDatabaseMigratesAGenuinelyEmptyDatabase(): void
    {
        [$pdo, $params] = $this->connectToTestDatabase();

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        $token = \Core\Security\CsrfGuard::generateToken();
        $_POST['_csrf_token'] = $token;
        $request = new Request('POST', '/setup/install-database', [], array_merge($params, ['_csrf_token' => $token]), [], []);

        $json = json_decode($controller->installDatabase($request, [])->getBody(), true);

        $this->assertTrue($json['success'], $json['message'] ?? '');
        $this->assertFalse($json['has_existing_tables']);
        $this->assertTrue($json['migrated']);
        $this->assertGreaterThan(0, $json['statements_executed']);
        $this->assertGreaterThan(0, $json['table_count']);
        $this->assertContains('scout_years', $pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN));

        $this->dropAllTables($pdo);
    }

    /**
     * Issue #909: a slice that runs out of time is not an installed
     * database. The runner below gives up on its first three slices, as a
     * slow host does with the real twenty seconds — and the wizard must
     * still answer only once the whole schema is there.
     *
     * @group database
     */
    #[\PHPUnit\Framework\Attributes\Group('database')]
    public function testInstallDatabaseWaitsForTheWholeSchemaWhenASliceRunsOutOfTime(): void
    {
        [$pdo, $params] = $this->connectToTestDatabase();

        $controller = new SetupController(
            $this->twig,
            $this->secretManager,
            $this->dkimManager,
            $this->schemaPath,
            migrationRunnerFactory: $this->runnerOutOfTimeForItsFirstSlices(3)
        );
        $token = \Core\Security\CsrfGuard::generateToken();
        $_POST['_csrf_token'] = $token;
        $request = new Request('POST', '/setup/install-database', [], array_merge($params, ['_csrf_token' => $token]), [], []);

        $json = json_decode($controller->installDatabase($request, [])->getBody(), true);

        $this->assertTrue($json['success'], $json['message'] ?? '');
        $this->assertTrue($json['migrated']);
        $this->assertSame(
            '0',
            ini_get('max_execution_time'),
            'the slices may extend a limited request, never put a limit on an unlimited process'
        );
        $runner = new \Core\Database\MigrationRunner(
            self::productionEngineConnection(),
            new \Core\Database\SchemaIntrospector($pdo),
            new \Core\Database\SchemaComparator(),
            new \Core\Database\SqlParser()
        );
        $this->assertFalse(
            $runner->isPending(\Core\Database\SchemaFiles::all(dirname($this->schemaPath, 2))),
            'the schema is whole, not one slice of it'
        );
        $this->assertContains('user_accounts', $pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN));

        $this->dropAllTables($pdo);
    }

    /**
     * set_time_limit() sets the time left rather than adding to it, so the
     * slices must never hand a generous host less than it already gives:
     * a long ALTER TABLE is stopped by that limit alone (#909 review).
     *
     * @group database
     */
    #[\PHPUnit\Framework\Attributes\Group('database')]
    public function testInstallDatabaseNeverShortensAHostTimeLimitLongerThanASlice(): void
    {
        [$pdo, $params] = $this->connectToTestDatabase();
        $limitsSeen = new \ArrayObject();
        set_time_limit(300);

        try {
            $controller = new SetupController(
                $this->twig,
                $this->secretManager,
                $this->dkimManager,
                $this->schemaPath,
                migrationRunnerFactory: $this->runnerOutOfTimeForItsFirstSlices(2, $limitsSeen)
            );
            $token = \Core\Security\CsrfGuard::generateToken();
            $_POST['_csrf_token'] = $token;
            $request = new Request('POST', '/setup/install-database', [], array_merge($params, ['_csrf_token' => $token]), [], []);

            $json = json_decode($controller->installDatabase($request, [])->getBody(), true);
            $limitAfter = ini_get('max_execution_time');
        } finally {
            set_time_limit(0);
        }

        $this->assertTrue($json['success'], $json['message'] ?? '');
        $this->assertSame(['300', '300', '300'], $limitsSeen->getArrayCopy());
        $this->assertSame('300', $limitAfter, 'the host limit is put back once the schema is whole');

        $this->dropAllTables($pdo);
    }

    /**
     * A runner that gave up answers `complete` but not `converged`: done
     * asking, and still not the declared schema. The wizard must refuse it
     * as it refuses a timeout, never create the administrator on it (#909
     * review).
     *
     * @group database
     */
    #[\PHPUnit\Framework\Attributes\Group('database')]
    public function testInstallDatabaseRefusesAMigrationTheRunnerAbandoned(): void
    {
        [$pdo, $params] = $this->connectToTestDatabase();

        $controller = new SetupController(
            $this->twig,
            $this->secretManager,
            $this->dkimManager,
            $this->schemaPath,
            migrationRunnerFactory: static fn (\Core\Database\Connection $connection): \Core\Database\MigrationRunner
                => new class ($connection) extends \Core\Database\MigrationRunner {
                    public function __construct(\Core\Database\Connection $connection)
                    {
                        parent::__construct(
                            $connection,
                            new \Core\Database\SchemaIntrospector($connection->getPdo()),
                            new \Core\Database\SchemaComparator(),
                            new \Core\Database\SqlParser()
                        );
                    }

                    public function migrate(array $schemaFiles): \Core\Database\MigrationResult
                    {
                        return new \Core\Database\MigrationResult(
                            executedStatements: [],
                            warnings: ['Failed to execute: CREATE TABLE …'],
                            complete: true,
                            converged: false
                        );
                    }
                }
        );
        $token = \Core\Security\CsrfGuard::generateToken();
        $_POST['_csrf_token'] = $token;
        $request = new Request('POST', '/setup/install-database', [], array_merge($params, ['_csrf_token' => $token]), [], []);

        $json = json_decode($controller->installDatabase($request, [])->getBody(), true);

        $this->assertFalse($json['success']);
        $this->assertArrayNotHasKey('migrated', $json);
        $this->assertSame(\Core\Database\IncompleteMigrationException::ABANDONED, $json['message']);

        $this->dropAllTables($pdo);
    }

    /**
     * Issue #909, the other half: when the schema cannot be finished — here
     * another process holds the migration lock for the whole wait — the
     * answer is an explicit refusal, never `migrated: true`.
     *
     * @group database
     */
    #[\PHPUnit\Framework\Attributes\Group('database')]
    public function testInstallDatabaseRefusesInsteadOfReportingAPartialSchemaAsMigrated(): void
    {
        [$pdo, $params] = $this->connectToTestDatabase();
        $this->assertTrue(\Core\Database\AdvisoryLock::acquire($pdo, 'scoutmagic_schema_migration'));

        try {
            $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
            $token = \Core\Security\CsrfGuard::generateToken();
            $_POST['_csrf_token'] = $token;
            $request = new Request('POST', '/setup/install-database', [], array_merge($params, ['_csrf_token' => $token]), [], []);

            $json = json_decode($controller->installDatabase($request, [])->getBody(), true);
        } finally {
            \Core\Database\AdvisoryLock::release($pdo, 'scoutmagic_schema_migration');
        }

        $this->assertFalse($json['success']);
        $this->assertArrayNotHasKey('migrated', $json);
        $this->assertSame(\Core\Database\IncompleteMigrationException::TIMED_OUT, $json['message']);

        $this->dropAllTables($pdo);
    }

    /**
     * The whole point of checking emptiness first: installing straight
     * over a database with leftover data from a previous install would
     * generate a fresh encryption key against old encrypted rows.
     *
     * @group database
     */
    #[\PHPUnit\Framework\Attributes\Group('database')]
    public function testInstallDatabaseReportsExistingTablesWithoutMigrating(): void
    {
        [$pdo, $params] = $this->connectToTestDatabase();
        $pdo->exec('CREATE TABLE leftover_table (id INT PRIMARY KEY)');

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        $token = \Core\Security\CsrfGuard::generateToken();
        $_POST['_csrf_token'] = $token;
        $request = new Request('POST', '/setup/install-database', [], array_merge($params, ['_csrf_token' => $token]), [], []);

        $json = json_decode($controller->installDatabase($request, [])->getBody(), true);

        $this->assertTrue($json['success'], $json['message'] ?? '');
        $this->assertTrue($json['has_existing_tables']);
        $this->assertSame(1, $json['table_count']);
        $this->assertArrayNotHasKey('migrated', $json);
        $tables = $pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(['leftover_table'], $tables);

        $this->dropAllTables($pdo);
    }

    /**
     * Issue #2138: « Installer la base de données », then the page reloaded.
     * The schema this step created itself was then « une base qui contient
     * déjà des tables ». One account or one table of somebody else's in it,
     * and the warning is back.
     */
    #[\PHPUnit\Framework\Attributes\Group('database')]
    public function testTheSchemaTheWizardJustInstalledIsTakenOverWhileNobodyIsInIt(): void
    {
        [$pdo, $params] = $this->connectToTestDatabase();
        $this->askTheWizard('installDatabase', $params);

        $again = $this->askTheWizard('installDatabase', $params);
        $this->assertTrue($again['success'], $again['message'] ?? '');
        $this->assertFalse($again['has_existing_tables']);
        $this->assertTrue($again['migrated']);
        $this->assertSame(0, $again['statements_executed']);
        $this->assertFalse($this->askTheWizard('testDatabase', $params)['has_existing_tables']);

        $pdo->exec('CREATE TABLE wp_posts (id INT PRIMARY KEY)');
        $this->assertTrue($this->askTheWizard('installDatabase', $params)['has_existing_tables']);
        $pdo->exec('DROP TABLE wp_posts');

        $pdo->exec("INSERT INTO members (desk_id) VALUES ('D-1')");
        $this->assertTrue($this->askTheWizard('installDatabase', $params)['has_existing_tables']);
        $pdo->exec('DELETE FROM members');

        $this->insertAccount($pdo, new EncryptionService(random_bytes(32), random_bytes(32)));
        $this->assertTrue($this->askTheWizard('installDatabase', $params)['has_existing_tables']);
        $this->assertTrue($this->askTheWizard('testDatabase', $params)['has_existing_tables']);

        $this->dropAllTables($pdo);
    }

    /**
     * @param array<string, string> $params
     * @return array<string, mixed>
     */
    private function askTheWizard(string $action, array $params): array
    {
        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        $request = new Request('POST', '/setup', [], $params + ['_csrf_token' => $this->issueCsrfToken()], [], []);

        return (array) json_decode($controller->{$action}($request, [])->getBody(), true);
    }

    /** A valid master.key without secrets.enc is the one installed with. */
    #[\PHPUnit\Framework\Attributes\Group('database')]
    public function testAMasterKeyAlreadyThereIsInstalledWith(): void
    {
        [$pdo, $databaseFields] = $this->connectToTestDatabase();
        $key = random_bytes(32);
        file_put_contents($this->tempDir . '/keys/master.key', $key);

        $this->installWith($databaseFields);

        $this->assertNotSame('error', \Core\Http\FlashMessage::get()['type'] ?? null);
        $this->assertSame($key, file_get_contents($this->tempDir . '/keys/master.key'));
        $this->assertSame($databaseFields['db_name'], $this->secretManager->readSecrets()['db_name']);
        $this->assertSame('1', (string) $pdo->query('SELECT COUNT(*) FROM user_accounts')->fetchColumn());

        $this->dropAllTables($pdo);
    }

    /** And it stays when the attempt fails: this run did not create it. */
    #[\PHPUnit\Framework\Attributes\Group('database')]
    public function testAReusedMasterKeySurvivesAFailedInstallation(): void
    {
        [, $databaseFields] = $this->connectToTestDatabase();
        $key = random_bytes(32);
        file_put_contents($this->tempDir . '/keys/master.key', $key);

        $this->installWith(['db_name' => 'une_base_qui_n_existe_pas'] + $databaseFields);

        $this->assertSame('error', \Core\Http\FlashMessage::get()['type'] ?? null);
        $this->assertSame($key, file_get_contents($this->tempDir . '/keys/master.key'));
        $this->assertFileDoesNotExist($this->tempDir . '/config/secrets.enc');
    }

    /** A key that is not one is named, and the database is not blamed for it. */
    #[\PHPUnit\Framework\Attributes\Group('database')]
    public function testAnInvalidMasterKeyIsNamedInsteadOfTheDatabase(): void
    {
        [, $databaseFields] = $this->connectToTestDatabase();
        file_put_contents($this->tempDir . '/keys/master.key', 'trop court');

        $this->installWith($databaseFields);

        $message = (string) (\Core\Http\FlashMessage::get()['message'] ?? '');
        $this->assertStringContainsString('master.key', $message);
        $this->assertStringNotContainsString('base de données', $message);
        $this->assertSame('trop court', file_get_contents($this->tempDir . '/keys/master.key'));
    }

    /** @param array<string, string> $databaseFields */
    private function installWith(array $databaseFields): void
    {
        $this->writeCronHeartbeat();
        $log = (string) tempnam(sys_get_temp_dir(), 'setup_log_');
        $previousLog = ini_set('error_log', $log);
        try {
            (new SetupController(
                $this->twig,
                $this->secretManager,
                $this->dkimManager,
                $this->schemaPath,
                $this->publicDir()
            ))->save(new Request('POST', '/setup/save', [], [
                '_csrf_token' => $this->issueCsrfToken(),
                ...$databaseFields,
                'site_name' => 'Test Unité',
                'short_name' => '25SV',
                'base_url' => 'https://test.example.com',
                'mail_mode' => 'local',
                'mail_from_address' => 'unit@example.com',
                'mail_from_name' => 'Test Unité',
                'dkim_selector' => 'mail',
                'admin_email' => 'admin@example.com',
                'admin_password' => 'Motdepasse-2027!',
            ], [], []), []);
        } finally {
            ini_set('error_log', (string) $previousLog);
            @unlink($log);
        }
    }

    public function testInstallDatabaseRejectsWhenAlreadyInitialized(): void
    {
        $this->secretManager->generateMasterKey();
        $this->secretManager->writeSecrets(['db_host' => 'x', 'db_port' => 3306, 'db_name' => 'x', 'db_user' => 'x', 'db_password' => 'x']);

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        $token = \Core\Security\CsrfGuard::generateToken();
        $request = new Request('POST', '/setup/install-database', [], ['_csrf_token' => $token], [], []);

        $response = $controller->installDatabase($request, []);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertFalse(json_decode($response->getBody(), true)['success']);
    }

    /**
     * @group database
     */
    #[\PHPUnit\Framework\Attributes\Group('database')]
    public function testBackupAndEmptyDatabaseDumpsThenDropsEveryTable(): void
    {
        [$pdo, $params] = $this->connectToTestDatabase();
        $pdo->exec('CREATE TABLE leftover_table (id INT PRIMARY KEY)');
        $pdo->exec('INSERT INTO leftover_table (id) VALUES (1)');

        $publicDir = $this->tempDir . '/public';
        mkdir($publicDir, 0755, true);
        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath, $publicDir);
        $token = \Core\Security\CsrfGuard::generateToken();
        $_POST['_csrf_token'] = $token;
        $request = new Request('POST', '/setup/backup-and-empty-db', [], array_merge($params, ['_csrf_token' => $token]), [], []);

        $json = json_decode($controller->backupAndEmptyDatabase($request, [])->getBody(), true);

        $this->assertTrue($json['success'], $json['message'] ?? '');
        $this->assertSame(1, $json['table_count']);
        $this->assertSame('/setup/download-backup', $json['download_url']);
        $this->assertEmpty($pdo->query('SHOW TABLES')->fetchAll());
        $this->assertNotEmpty($_SESSION['setup_backup_download'] ?? null);

        $dumpPath = $this->tempDir . '/storage/maintenance/' . $_SESSION['setup_backup_download'];
        $this->assertFileExists($dumpPath);
        $this->assertStringContainsString('leftover_table', (string) file_get_contents($dumpPath));
    }

    /**
     * Regression: a plain .sql dump is not restorable on its own — every
     * personal-data column in it is still an encrypted BLOB, and the key
     * that produced it is about to be replaced by a fresh one later in
     * this same setup flow. If master.key/secrets.enc exist alongside the
     * database being emptied, the download must be a zip bundling all
     * three, not just the bare dump.
     *
     * @group database
     */
    #[\PHPUnit\Framework\Attributes\Group('database')]
    public function testBackupAndEmptyDatabaseBundlesTheEncryptionKeyWhenPresent(): void
    {
        [$pdo, $params] = $this->connectToTestDatabase();
        $pdo->exec('CREATE TABLE leftover_table (id INT PRIMARY KEY)');

        $publicDir = $this->tempDir . '/public';
        mkdir($publicDir, 0755, true);
        mkdir($this->tempDir . '/storage/keys', 0755, true);
        mkdir($this->tempDir . '/storage/config', 0755, true);
        file_put_contents($this->tempDir . '/storage/keys/master.key', random_bytes(32));
        file_put_contents($this->tempDir . '/storage/config/secrets.enc', 'fake-encrypted-secrets');

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath, $publicDir);
        $token = \Core\Security\CsrfGuard::generateToken();
        $_POST['_csrf_token'] = $token;
        $request = new Request('POST', '/setup/backup-and-empty-db', [], array_merge($params, ['_csrf_token' => $token]), [], []);

        $json = json_decode($controller->backupAndEmptyDatabase($request, [])->getBody(), true);

        $this->assertTrue($json['success'], $json['message'] ?? '');
        $filename = $_SESSION['setup_backup_download'];
        $this->assertStringEndsWith('.zip', $filename);

        $zip = new \ZipArchive();
        $zip->open($this->tempDir . '/storage/maintenance/' . $filename);
        $this->assertSame('fake-encrypted-secrets', $zip->getFromName('secrets.enc'));
        $this->assertNotFalse($zip->getFromName('master.key'));
        $this->assertStringContainsString('leftover_table', (string) $zip->getFromName('database.sql'));
        $zip->close();
    }

    /**
     * A database the dump cannot read — a view left pointing at a table
     * that is gone: the safety copy fails, the operator is told so with
     * the backup's own sentence, and NOTHING is dropped. Emptying without
     * a copy is the separate, confirmed action below.
     *
     * @group database
     */
    #[\PHPUnit\Framework\Attributes\Group('database')]
    public function testBackupAndEmptyDatabaseDropsNothingWhenTheSafetyCopyFails(): void
    {
        [$pdo, $params] = $this->connectToTestDatabase();
        $pdo->exec('CREATE TABLE leftover_table (id INT PRIMARY KEY)');
        $pdo->exec('CREATE TABLE gone_table (id INT PRIMARY KEY)');
        $pdo->exec('CREATE VIEW broken_view AS SELECT id FROM gone_table');
        $pdo->exec('DROP TABLE gone_table');

        $publicDir = $this->tempDir . '/public';
        mkdir($publicDir, 0755, true);
        $controller = new SetupController(
            $this->twig,
            $this->secretManager,
            $this->dkimManager,
            $this->schemaPath,
            $publicDir
        );
        $token = \Core\Security\CsrfGuard::generateToken();
        $_POST['_csrf_token'] = $token;
        $body = array_merge($params, ['_csrf_token' => $token]);
        $request = new Request('POST', '/setup/backup-and-empty-db', [], $body, [], []);

        try {
            $json = json_decode($controller->backupAndEmptyDatabase($request, [])->getBody(), true);
            $tables = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(\PDO::FETCH_COLUMN);
        } finally {
            $pdo->exec('DROP VIEW IF EXISTS broken_view');
        }

        $this->assertSame(
            [
                'success' => false,
                'backup_failed' => true,
                'message' => 'Échec de la sauvegarde : La génération du dump de la base de données a échoué. '
                    . 'Consultez le journal des événements pour le détail, puis réessayez.',
            ],
            $json
        );
        $this->assertSame(['leftover_table'], $tables, 'the tables were dropped without a safety copy');
        $this->assertArrayNotHasKey('setup_backup_download', $_SESSION);
    }

    /**
     * Regression: if the backup step fails (mysqldump unavailable, wrong
     * plugin, whatever) the operator must not be stuck unable to install
     * at all — force_without_backup=1 must always empty the database and
     * let install proceed, whether or not the backup itself succeeded.
     *
     * @group database
     */
    #[\PHPUnit\Framework\Attributes\Group('database')]
    public function testBackupAndEmptyDatabaseWithForceAlwaysEmptiesRegardlessOfBackupOutcome(): void
    {
        [$pdo, $params] = $this->connectToTestDatabase();
        $pdo->exec('CREATE TABLE leftover_table (id INT PRIMARY KEY)');

        $publicDir = $this->tempDir . '/public';
        mkdir($publicDir, 0755, true);
        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath, $publicDir);
        $token = \Core\Security\CsrfGuard::generateToken();
        $_POST['_csrf_token'] = $token;
        $request = new Request('POST', '/setup/backup-and-empty-db', [], array_merge($params, [
            '_csrf_token' => $token,
            'force_without_backup' => '1',
        ]), [], []);

        $json = json_decode($controller->backupAndEmptyDatabase($request, [])->getBody(), true);

        $this->assertTrue($json['success'], $json['message'] ?? '');
        $this->assertSame(1, $json['table_count']);
        $this->assertEmpty($pdo->query('SHOW TABLES')->fetchAll());
    }

    public function testBackupAndEmptyDatabaseRejectsWhenAlreadyInitialized(): void
    {
        $this->secretManager->generateMasterKey();
        $this->secretManager->writeSecrets(['db_host' => 'x', 'db_port' => 3306, 'db_name' => 'x', 'db_user' => 'x', 'db_password' => 'x']);

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        $token = \Core\Security\CsrfGuard::generateToken();
        $request = new Request('POST', '/setup/backup-and-empty-db', [], ['_csrf_token' => $token], [], []);

        $response = $controller->backupAndEmptyDatabase($request, []);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertFalse(json_decode($response->getBody(), true)['success']);
    }

    /**
     * @group database
     */
    #[\PHPUnit\Framework\Attributes\Group('database')]
    public function testDownloadBackupServesTheDumpThenDeletesIt(): void
    {
        [$pdo, $params] = $this->connectToTestDatabase();
        $pdo->exec('CREATE TABLE leftover_table (id INT PRIMARY KEY)');

        $publicDir = $this->tempDir . '/public';
        mkdir($publicDir, 0755, true);
        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath, $publicDir);
        $token = \Core\Security\CsrfGuard::generateToken();
        $_POST['_csrf_token'] = $token;
        $backupRequest = new Request('POST', '/setup/backup-and-empty-db', [], array_merge($params, ['_csrf_token' => $token]), [], []);
        $controller->backupAndEmptyDatabase($backupRequest, []);

        $dumpPath = $this->tempDir . '/storage/maintenance/' . $_SESSION['setup_backup_download'];

        $response = $controller->downloadBackup(new Request('GET', '/setup/download-backup', [], [], [], []), []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('leftover_table', $response->getBody());
        $this->assertFileDoesNotExist($dumpPath);
        $this->assertArrayNotHasKey('setup_backup_download', $_SESSION);
    }

    public function testDownloadBackupReturns404WithoutAPendingBackup(): void
    {
        // Past the pre-init token gate — this test is about what comes after it.
        $_SESSION['setup_token_verified'] = true;
        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);

        $response = $controller->downloadBackup(new Request('GET', '/setup/download-backup', [], [], [], []), []);

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testTheUsageStatisticsCheckboxIsOfferedCheckedOnAFirstInstall(): void
    {
        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath, $this->tempDir);
        file_put_contents($this->tempDir . '/token.php', "<?php /* TOKEN: " . str_repeat('a', 64) . " */\n");

        $body = $controller->index(new Request('GET', '/setup', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('name="statistics_enabled"', $body);
        $this->assertStringContainsString('checked', $body);
        $this->assertStringContainsString('Voir ce qui sera envoyé', $body);
        $this->assertStringContainsString('n\'est pas anonyme', $body);
    }

    /**
     * @group database
     */
    #[\PHPUnit\Framework\Attributes\Group('database')]
    public function testFirstTimeSetupRecordsTheInstallationDateTheStatisticsChoiceAndTheFirstSteps(): void
    {
        foreach ([['1', '1'], ['', '0']] as [$submitted, $expected]) {
            [$pdo, $params] = $this->connectToTestDatabase();
            $this->resetSecretsForFirstInstall();

            $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath, $this->publicDir());
            $this->writeCronHeartbeat();
            \Core\Security\AuthSession::login(1, 'previous@example.com', 'superadmin', str_repeat('c', 64));
            $oldBrowser = $_SESSION;
            $token = \Core\Security\CsrfGuard::generateToken();
            $_POST['_csrf_token'] = $token;

            $body = array_merge($params, [
                '_csrf_token' => $token,
                'site_name' => 'Unité de test',
                'short_name' => 'UT',
                'base_url' => 'https://unite-test.example',
                'mail_mode' => 'local',
                'mail_from_address' => 'unite@unite-test.example',
                'mail_from_name' => 'Unité',
                'dkim_selector' => 's2026',
                'admin_email' => 'admin@unite-test.example',
                'admin_password' => 'Motdepasse-2027!',
            ]);
            if ($submitted !== '') {
                $body['statistics_enabled'] = $submitted;
            }

            $response = $controller->save(new Request('POST', '/setup/save', [], $body, [], []), []);

            $this->assertSame(302, $response->getStatusCode());
            $this->assertSame('/', $response->getHeaders()['Location'] ?? null);

            $settings = new SettingService(new SettingRepository($pdo));
            $this->assertFalse(\Core\Security\AuthSession::isAuthenticated());
            $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/D',
                (string) $settings->get(\Core\Security\SessionGeneration::SETTING));
            $secrets = $this->secretManager->readSecrets();
            $encryption = new \Core\Security\EncryptionService(
                base64_decode($secrets['encryption_key'], true), base64_decode($secrets['blind_index_key'], true)
            );
            $generation = \Tests\SessionGenerationFixture::forPdo($pdo);
            $revalidator = new \Core\Security\SessionRevalidator(
                new \Core\Security\UserAccountRepository($pdo, $encryption),
                new \Core\Security\RoleResolver(new \Core\Import\MemberYearRepository($pdo), $encryption, $pdo),
                $generation
            );
            $_SESSION = $oldBrowser;
            $oldSurvives = $revalidator->revalidate(static fn() => new \Core\ScoutYear\AuthorizationYears(1, [1]));
            \Core\Security\AuthSession::login(1, 'admin@unite-test.example', 'superadmin', $generation->current());
            $this->assertSame([false, true, 'admin@unite-test.example', 'superadmin'], [
                $oldSurvives,
                $revalidator->revalidate(static fn() => new \Core\ScoutYear\AuthorizationYears(1, [1])),
                \Core\Security\AuthSession::getEmail(),
                \Core\Security\AuthSession::getRole(),
            ]);
            \Core\Security\AuthSession::logout();

            $this->assertSame($expected, $settings->get('statistics_enabled'));

            $installedAt = (string) $settings->get('installed_at');
            $this->assertNotSame('', $installedAt);
            $this->assertStringEndsWith('+00:00', $installedAt);

            // Issue #718 § A: the site just created owes its first
            // superadmin the « Premiers pas » band.
            $this->assertSame('1', $settings->get(\Core\Config\FirstStepsService::SETTING_KEY));

            $this->dropAllTables($pdo);
        }
    }

    /**
     * A first install needs no secrets.enc and no master key; the loop above
     * runs the whole wizard twice, so both have to be cleared between runs.
     */
    private function resetSecretsForFirstInstall(): void
    {
        foreach (['/config/secrets.enc', '/keys/master.key'] as $file) {
            if (is_file($this->tempDir . $file)) {
                unlink($this->tempDir . $file);
            }
        }
        foreach (glob($this->tempDir . '/keys/*') ?: [] as $key) {
            if (is_file($key)) {
                unlink($key);
            }
        }
    }

    /**
     * The public directory this test's fake installation is served from —
     * `storage/` is its sibling, exactly as in the "natural" hosting
     * layout, so Core\Scheduler\CronHealth resolves the heartbeat file
     * from it the way it does in production.
     */
    private function publicDir(): string
    {
        $dir = $this->tempDir . '/public';
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        return $dir;
    }

    /**
     * A real crontab having just fired, as public/cron.php records it.
     *
     * First-time setup refuses to complete while no cron has been detected
     * (SetupController::save()), so every test that drives the wizard to
     * completion has to provision one — the same thing the end-to-end
     * harness does by running the instance's own cron.php once.
     */
    private function writeCronHeartbeat(?int $at = null): void
    {
        $tempDir = $this->tempDir . '/storage/temp';
        if (!is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }
        file_put_contents($tempDir . '/cron-heartbeat', (string) ($at ?? time()));
    }

    /**
     * The `TEST_DB_*` server, emptied, and the database fields of the setup
     * form filled in to point at it — the wizard then builds the whole
     * schema there itself, which is what these tests are about, so an
     * EMPTY database rather than `productionEngine()`'s migrated one.
     *
     * @return array{0: \PDO, 1: array<string, string>}
     */
    private function connectToTestDatabase(): array
    {
        $pdo = self::productionEngineConnection()->getPdo();
        $this->dropAllTables($pdo);

        $credentials = self::productionEngineCredentials();

        return [$pdo, [
            'db_host' => $credentials['host'],
            'db_port' => (string) $credentials['port'],
            'db_name' => $credentials['dbName'],
            'db_user' => $credentials['user'],
            'db_password' => $credentials['password'],
        ]];
    }

    /**
     * The pre-init token gate has to cover the endpoints that actually DO
     * something, not just the wizard page.
     *
     * A CSRF token is no barrier to a stranger here: the gate screen itself
     * issues one to any anonymous visitor so its own form can post. Before
     * this, that was enough to walk straight past the gate into
     * /setup/save — configuring a freshly-deployed site with an attacker's
     * admin email and database, without ever knowing what is in token.php.
     */
    public function testSaveIsRefusedBeforeTheInstallationTokenIsVerified(): void
    {
        unset($_SESSION['setup_token_verified']);
        file_put_contents($this->tempDir . '/token.php', "<?php /* TOKEN: " . str_repeat('e', 64) . " */\n");

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath, $this->tempDir);

        // A CSRF token obtained exactly the way the gate page hands one out.
        $csrf = $this->issueCsrfToken();
        $request = new Request('POST', '/setup/save', [], [
            '_csrf_token' => $csrf,
            'db_host' => 'localhost',
            'db_port' => '3306',
            'db_name' => 'attacker_db',
            'db_user' => 'attacker',
            'db_password' => 'attacker',
            'site_name' => 'Pwned',
            'short_name' => 'PWN',
            'base_url' => 'https://example.com',
            'mail_mode' => 'smtp',
            'smtp_host' => 'smtp.example.com',
            'smtp_port' => '587',
            'smtp_user' => 'u',
            'smtp_password' => 'p',
            'mail_from_address' => 'attacker@example.com',
            'mail_from_name' => 'A',
            'dkim_selector' => 's2026',
            'dmarc_report_email' => '',
            'admin_email' => 'attacker@example.com',
            'admin_password' => 'Attacker-Password-1!',
        ], [], []);

        $response = $controller->save($request, []);

        $this->assertSame(403, $response->getStatusCode());
        // Nothing was installed: no master key, no secrets file.
        $this->assertFalse($this->secretManager->isInitialized());
        $this->assertFileDoesNotExist($this->tempDir . '/keys/master.key');
    }

    /**
     * @return array<int, array{0: string}>
     */
    public static function gatedSetupEndpointProvider(): array
    {
        return [
            ['testDatabase'],
            ['installDatabase'],
            ['backupAndEmptyDatabase'],
            ['downloadBackup'],
            ['checkDns'],
            ['generateDkimKey'],
            ['testEmail'],
            // The deposited archive's two actions (#719).
            ['checkDepositedArchive'],
            ['discardDepositedArchive'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('gatedSetupEndpointProvider')]
    public function testEverySetupEndpointIsRefusedBeforeTheInstallationTokenIsVerified(string $action): void
    {
        unset($_SESSION['setup_token_verified']);
        file_put_contents($this->tempDir . '/token.php', "<?php /* TOKEN: " . str_repeat('f', 64) . " */\n");

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath, $this->tempDir);
        $csrf = $this->issueCsrfToken();

        $request = new Request('POST', '/setup/' . $action, [
            'domain' => 'example.com',
            'selector' => 's2026',
        ], [
            '_csrf_token' => $csrf,
            'db_host' => '127.0.0.1',
            'db_port' => '3306',
            'db_name' => 'probe',
            'db_user' => 'probe',
            'db_password' => 'probe',
            'recipient' => 'attacker@example.com',
        ], [], []);

        $response = $controller->$action($request, []);

        $this->assertSame(403, $response->getStatusCode(), $action . ' must be gated');
        $this->assertFalse($this->secretManager->isInitialized());
    }

    /**
     * The gate is a PRE-initialization barrier only — token.php is deleted
     * once setup completes, and from then on /setup is an ordinary
     * superadmin-only page guarded by RBAC (see the routes in
     * public/index.php). It must not brick the configuration page.
     */
    public function testGatedEndpointStillWorksOnceTheSiteIsInitialized(): void
    {
        unset($_SESSION['setup_token_verified']);
        $this->secretManager->generateMasterKey();
        $this->secretManager->writeSecrets(['db_host' => 'localhost']);
        $this->assertTrue($this->secretManager->isInitialized());

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath, $this->tempDir);
        $this->issueCsrfToken();
        $request = new Request('POST', '/setup/generate-dkim-key', [], [], [], []);

        $response = $controller->generateDkimKey($request, []);

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testSaveRejectsInvalidCsrfToken(): void
    {
        // Past the pre-init token gate — this test is about what comes after it.
        $_SESSION['setup_token_verified'] = true;
        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        $request = new Request('POST', '/setup/save', [], [
            '_csrf_token' => 'invalid_token',
        ], [], []);

        $response = $controller->save($request, []);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(
            \Core\Http\Controller\AbstractController::SESSION_EXPIRED_MESSAGE,
            \Core\Http\FlashMessage::get()['message'] ?? null
        );
    }

    public function testSaveRejectsInvalidData(): void
    {
        // Past the pre-init token gate — this test is about what comes after it.
        $_SESSION['setup_token_verified'] = true;
        // Generate a valid CSRF token first
        $token = \Core\Security\CsrfGuard::generateToken();

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        $request = new Request('POST', '/setup/save', [], [
            '_csrf_token' => $token,
            'db_host' => '',
            'db_port' => '0',
            'db_name' => '',
            'db_user' => '',
            'db_password' => '',
            'site_name' => '',
            'short_name' => 'TOO_LONG_NAME',
            'base_url' => 'not a url',
            'mail_mode' => 'smtp',
            'smtp_host' => '',
            'smtp_port' => '587',
            'smtp_user' => '',
            'smtp_password' => '',
            'mail_from_address' => 'invalid',
            'mail_from_name' => '',
            'dkim_selector' => 'INVALID!',
            'dmarc_report_email' => 'invalid',
            'admin_email' => 'invalid',
            'admin_password' => 'short',
        ], [], []);

        $response = $controller->save($request, []);

        $body = $response->getBody();
        // Should show validation errors (re-render form)
        $this->assertStringContainsString('is-invalid', $body);
    }

    /**
     * Issue #909 as it was reported: the first migration stopped on its time
     * budget and createAdminAccount() then met `Table … user_accounts
     * doesn't exist`. A runner whose first slices run out of time
     * reproduces that on any machine.
     *
     * @group database
     */
    #[\PHPUnit\Framework\Attributes\Group('database')]
    public function testSaveCreatesTheAdministratorEvenWhenTheFirstMigrationSlicesRunOutOfTime(): void
    {
        [$pdo, $databaseFields] = $this->connectToTestDatabase();

        $token = \Core\Security\CsrfGuard::generateToken();
        $controller = new SetupController(
            $this->twig,
            $this->secretManager,
            $this->dkimManager,
            $this->schemaPath,
            $this->publicDir(),
            $this->runnerOutOfTimeForItsFirstSlices(3)
        );
        $this->writeCronHeartbeat();
        $request = new Request('POST', '/setup/save', [], [
            '_csrf_token' => $token,
            ...$databaseFields,
            'site_name' => 'Test Unité',
            'short_name' => '25SV',
            'base_url' => 'https://test.example.com',
            'mail_mode' => 'local',
            'smtp_host' => '',
            'smtp_port' => '587',
            'smtp_user' => '',
            'smtp_password' => '',
            'mail_from_address' => 'unit@example.com',
            'mail_from_name' => 'Test Unité',
            'dkim_selector' => 'mail',
            'dmarc_report_email' => 'dmarc@example.com',
            'admin_email' => 'admin@example.com',
            'admin_password' => 'Motdepasse-2027!',
        ], [], []);

        $response = $controller->save($request, []);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/', $response->getHeaders()['Location'] ?? null, json_encode(\Core\Http\FlashMessage::get()) ?: '');
        $this->assertSame(
            1,
            (int) $pdo->query('SELECT COUNT(*) FROM user_accounts WHERE is_super_admin = 1')->fetchColumn()
        );

        $this->dropAllTables($pdo);
    }

    /**
     * The first run failing half-way — here the DKIM key, over a file
     * that stands where its directory goes: the operator is sent back to
     * the wizard with a French sentence, the master key and secrets.enc
     * this run wrote are removed so the next attempt starts clean, no
     * administrator exists, and the reason is in the server log.
     *
     * @group database
     */
    #[\PHPUnit\Framework\Attributes\Group('database')]
    public function testAFirstRunThatFailsHalfWayUndoesWhatItWroteAndSaysSo(): void
    {
        [$pdo, $databaseFields] = $this->connectToTestDatabase();
        $controller = new SetupController(
            $this->twig,
            $this->secretManager,
            $this->dkimManager,
            $this->schemaPath,
            $this->publicDir()
        );
        $this->writeCronHeartbeat();
        file_put_contents($this->tempDir . '/keys/dkim', 'pas un dossier');
        $log = (string) tempnam(sys_get_temp_dir(), 'setup_log_');
        $previousLog = ini_set('error_log', $log);
        $request = new Request('POST', '/setup/save', [], [
            '_csrf_token' => \Core\Security\CsrfGuard::generateToken(),
            ...$databaseFields,
            'site_name' => 'Test Unité',
            'short_name' => '25SV',
            'base_url' => 'https://test.example.com',
            'mail_mode' => 'local',
            'smtp_host' => '',
            'smtp_port' => '587',
            'smtp_user' => '',
            'smtp_password' => '',
            'mail_from_address' => 'unit@example.com',
            'mail_from_name' => 'Test Unité',
            'dkim_selector' => 'mail',
            'dmarc_report_email' => 'dmarc@example.com',
            'admin_email' => 'admin@example.com',
            'admin_password' => 'Motdepasse-2027!',
        ], [], []);

        // mkdir() over the file warns before the manager throws; the
        // warning is the production log's, not this test's.
        set_error_handler(static fn(): bool => true, E_WARNING);
        try {
            $response = $controller->save($request, []);
        } finally {
            restore_error_handler();
            ini_set('error_log', (string) $previousLog);
        }
        $logged = (string) file_get_contents($log);
        @unlink($log);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/setup', $response->getHeaders()['Location'] ?? null);
        $this->assertSame(
            [
                'type' => 'error',
                'message' => 'Erreur lors de l\'installation : l\'installation n\'a pas pu être terminée. '
                    . 'Vérifiez les paramètres de la base de données et les droits d\'écriture sur storage/, '
                    . 'puis réessayez.',
            ],
            \Core\Http\FlashMessage::get()
        );
        $this->assertFileDoesNotExist($this->tempDir . '/keys/master.key');
        $this->assertFileDoesNotExist($this->tempDir . '/config/secrets.enc');
        $this->assertSame([], $pdo->query('SHOW TABLES LIKE \'user_accounts\'')->fetchAll());
        $this->assertStringContainsString('ScoutMagic setup failed: Cannot create the DKIM key directory', $logged);
    }

    /**
     * @group database
     */
    #[\PHPUnit\Framework\Attributes\Group('database')]
    public function testSaveWithValidDataCreatesAllFiles(): void
    {
        // Clean up tables from previous test runs
        [$pdo, $databaseFields] = $this->connectToTestDatabase();

        $token = \Core\Security\CsrfGuard::generateToken();

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath, $this->publicDir());
        $this->writeCronHeartbeat();
        // An archive left waiting for a restore nobody did (#719): a site
        // configured from scratch abandons it.
        $deposit = new \Core\Maintenance\Portable\DepositedArchive($this->tempDir);
        file_put_contents($this->tempDir . '/abandoned.zip', 'PK');
        $deposit->adopt($this->tempDir . '/abandoned.zip');
        $request = new Request('POST', '/setup/save', [], [
            '_csrf_token' => $token,
            ...$databaseFields,
            'site_name' => 'Test Unité',
            'short_name' => '25SV',
            'base_url' => 'https://test.example.com',
            'mail_mode' => 'local',
            'smtp_host' => '',
            'smtp_port' => '587',
            'smtp_user' => '',
            'smtp_password' => '',
            'mail_from_address' => 'unit@example.com',
            'mail_from_name' => 'Test Unité',
            'dkim_selector' => 'mail',
            'dmarc_report_email' => 'dmarc@example.com',
            'admin_email' => 'admin@example.com',
            'admin_password' => 'Motdepasse-2027!',
        ], [], []);

        $response = $controller->save($request, []);

        // Should redirect to home (302)
        $this->assertSame(302, $response->getStatusCode());

        // Check files created
        $this->assertFileExists($this->tempDir . '/keys/master.key');
        $this->assertSame(32, strlen(file_get_contents($this->tempDir . '/keys/master.key')));
        $this->assertFalse($deposit->exists(), 'the abandoned archive went with the fresh install');
        $this->assertFileExists($this->tempDir . '/config/secrets.enc');
        $this->assertFileExists($this->tempDir . '/keys/dkim/private.pem');

        // Check secrets are encrypted
        $rawSecrets = file_get_contents($this->tempDir . '/config/secrets.enc');
        $this->assertStringNotContainsString('admin@example.com', $rawSecrets);

        // VAPID keys (Web Push) generated at first-time setup, same as the
        // encryption keys.
        $secrets = $this->secretManager->readSecrets();
        $this->assertNotEmpty($secrets['vapid_public_key']);
        $this->assertNotEmpty($secrets['vapid_private_key']);

        // Check admin account exists in DB with password hash
        $stmt = $pdo->query('SELECT * FROM user_accounts WHERE is_super_admin = 1');
        $admin = $stmt->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotFalse($admin);
        $this->assertSame(1, (int) $admin['is_super_admin']);
        $this->assertNotNull($admin['password_hash']);
        $this->assertTrue(password_verify('Motdepasse-2027!', $admin['password_hash']));

        // Cleanup
        $this->dropAllTables($pdo);
    }

    /**
     * Regression: a key generated ahead of time via the "Générer
     * maintenant" button (POST /setup/generate-dkim-key) used to make the
     * final save crash with "DKIM key already exists. Delete it first to
     * regenerate." — handleFirstTimeSetup() called generateKey()
     * unconditionally, not knowing a key might already be sitting there
     * from the earlier on-demand generation.
     *
     * @group database
     */
    #[\PHPUnit\Framework\Attributes\Group('database')]
    public function testSaveSucceedsWhenDkimKeyWasAlreadyGeneratedAheadOfTime(): void
    {
        // Clean up tables from previous test runs
        [$pdo, $databaseFields] = $this->connectToTestDatabase();

        $preGeneratedPublicKey = $this->dkimManager->generateKey();

        $token = \Core\Security\CsrfGuard::generateToken();

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath, $this->publicDir());
        $this->writeCronHeartbeat();
        $request = new Request('POST', '/setup/save', [], [
            '_csrf_token' => $token,
            ...$databaseFields,
            'site_name' => 'Test Unité',
            'short_name' => '25SV',
            'base_url' => 'https://test.example.com',
            'mail_mode' => 'local',
            'smtp_host' => '',
            'smtp_port' => '587',
            'smtp_user' => '',
            'smtp_password' => '',
            'mail_from_address' => 'unit@example.com',
            'mail_from_name' => 'Test Unité',
            'dkim_selector' => 'mail',
            'dmarc_report_email' => 'dmarc@example.com',
            'admin_email' => 'admin@example.com',
            'admin_password' => 'Motdepasse-2027!',
        ], [], []);

        $response = $controller->save($request, []);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame($preGeneratedPublicKey, $this->dkimManager->getPublicKey());

        $this->dropAllTables($pdo);
    }

    /**
     * The full schema this test's migration creates has FK relationships
     * beyond user_accounts/members/scout_years (e.g. editable_contents →
     * user_accounts) — a curated DROP list drifts out of sync as core.sql
     * grows, so drop unconditionally instead. Same SHOW TABLES +
     * FK-checks-off approach as Tests\Core\Database\MigrationRunnerTest and
     * Core\Maintenance\Task\FullResetHandler::truncateAllTables().
     */
    /**
     * A runner whose first $slices migrate() calls stop before doing any
     * work, each reporting a little more progress, as one does on a host
     * too slow to finish within its time budget (#909). The call after
     * that runs the real migration. Each call records the
     * max_execution_time it ran under in $limitsSeen.
     *
     * @param \ArrayObject<int, string>|null $limitsSeen
     * @return \Closure(\Core\Database\Connection): \Core\Database\MigrationRunner
     */
    private function runnerOutOfTimeForItsFirstSlices(int $slices, ?\ArrayObject $limitsSeen = null): \Closure
    {
        $limitsSeen ??= new \ArrayObject();

        return static fn (\Core\Database\Connection $connection): \Core\Database\MigrationRunner => new class (
            $connection,
            $slices,
            $limitsSeen
        ) extends \Core\Database\MigrationRunner {
            /**
             * @param \ArrayObject<int, string> $limitsSeen max_execution_time as each slice found it
             */
            public function __construct(
                \Core\Database\Connection $connection,
                private int $slicesLeft,
                private \ArrayObject $limitsSeen
            ) {
                parent::__construct(
                    $connection,
                    new \Core\Database\SchemaIntrospector($connection->getPdo()),
                    new \Core\Database\SchemaComparator(),
                    new \Core\Database\SqlParser()
                );
            }

            public function migrate(array $schemaFiles): \Core\Database\MigrationResult
            {
                $this->limitsSeen[] = (string) ini_get('max_execution_time');
                if ($this->slicesLeft-- > 0) {
                    return new \Core\Database\MigrationResult(
                        executedStatements: [],
                        warnings: [],
                        complete: false,
                        progressFraction: 1 / ($this->slicesLeft + 2)
                    );
                }

                return parent::migrate($schemaFiles);
            }
        };
    }

    private function dropAllTables(\PDO $pdo): void
    {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $tables = $pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($tables as $table) {
            $pdo->exec('DROP TABLE IF EXISTS `' . $table . '`');
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    /**
     * Regression for the bug fixed alongside public/index.php and
     * public/cron.php: mail_from_address (and mail_from_name,
     * dkim_selector) are migrated out of secrets.enc into the settings
     * table on any install past the one-time migration — secrets.enc's
     * own copy is then permanently empty/stale. Without merging the
     * settings-table value back in before MailServiceFactory::create(),
     * PHPMailer rejects the send outright with "Invalid address: (From): ",
     * which looks like a transport/SMTP problem but never even reaches
     * the transport.
     */
    public function testTestEmailMergesMailFromAddressFromSettingsWhenSecretsCopyIsEmpty(): void
    {
        $this->secretManager->generateMasterKey();
        $this->secretManager->writeSecrets([
            'db_host' => 'localhost', 'db_port' => 3306, 'db_name' => 'test',
            'db_user' => 'root', 'db_password' => 'pass',
            'site_name' => 'Mon Unité',
            // Simulates a post-migration install: these are permanently
            // empty in secrets.enc, the settings table is now the source
            // of truth.
            'short_name' => '',
            'base_url' => 'https://example.com',
            'mail_mode' => 'local',
            'mail_from_address' => '',
            'mail_from_name' => '',
            'dkim_selector' => '',
            'dmarc_report_email' => '',
        ]);

        $pdo = \Tests\DatabaseTestHelper::createTestDatabase();
        $settingService = new \Core\Config\SettingService(new \Core\Config\SettingRepository($pdo));
        $settingService->register('short_name', '25SV', 'text', 'x', 'x');
        $settingService->register('mail_from_address', 'unit@example.com', 'email', 'x', 'x');
        $settingService->register('mail_from_name', 'Mon Unité', 'text', 'x', 'x');
        $settingService->register('dkim_selector', 'mail', 'text', 'x', 'x');

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        $controller->setSettingService($settingService);

        $token = $this->issueCsrfToken();
        $request = new Request('POST', '/setup/test-email', [], [
            '_csrf_token' => $token,
            'recipient' => 'someone@example.com',
        ], [], []);

        $response = $controller->testEmail($request, []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertNotSame(\Core\Http\Controller\AbstractController::SESSION_EXPIRED_MESSAGE, $decoded['message'] ?? null, 'test setup itself is broken, not the assertion below');
        // 'local' mode calls PHP's real mail() — whether that succeeds
        // depends on the test environment's MTA, which isn't what this
        // test cares about. What matters is that it got PAST PHPMailer's
        // own From-address validation, which throws synchronously before
        // any transport is touched — proving mail_from_address was
        // actually merged in from settings.
        $this->assertStringNotContainsString('Invalid address', (string) ($decoded['message'] ?? ''));
    }

    /**
     * Baseline proving the test above actually exercises the bug: with no
     * SettingService wired at all (pre-migration codepath, or a caller
     * that never calls setSettingService()), an empty secrets.enc
     * mail_from_address must still fail exactly the way the user's real
     * report did.
     */
    public function testTestEmailFailsWithInvalidAddressWhenNeitherSecretsNorSettingsHaveAFromAddress(): void
    {
        $this->secretManager->generateMasterKey();
        $this->secretManager->writeSecrets([
            'db_host' => 'localhost', 'db_port' => 3306, 'db_name' => 'test',
            'db_user' => 'root', 'db_password' => 'pass',
            'site_name' => 'Mon Unité', 'short_name' => '', 'base_url' => 'https://example.com',
            'mail_mode' => 'local', 'mail_from_address' => '', 'mail_from_name' => '',
            'dkim_selector' => '', 'dmarc_report_email' => '',
        ]);

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        // Deliberately no setSettingService() call.

        $token = $this->issueCsrfToken();
        $request = new Request('POST', '/setup/test-email', [], [
            '_csrf_token' => $token,
            'recipient' => 'someone@example.com',
        ], [], []);

        $response = $controller->testEmail($request, []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertFalse($decoded['success']);
        // PHPMailer answers in English ("Invalid address: (From)…"), so the
        // controller substitutes its own French sentence — see
        // Core\Exception\UserFacingMessage.
        $this->assertStringContainsString('n\'a pas pu être envoyé', (string) $decoded['message']);
        $this->assertStringNotContainsString('Invalid address', (string) $decoded['message']);
    }

    /**
     * Before this fix, testEmail() only worked once the site was already
     * initialized (it read persisted secrets, which don't exist yet
     * during first-time setup) — there was no way to test SMTP settings
     * from the setup wizard at all. It must now read straight from the
     * request body, the same "test the in-progress values, not what's
     * saved" approach as testDatabase().
     */
    public function testTestEmailUsesFormValuesDirectlyWhenNotYetInitialized(): void
    {
        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        // Deliberately not initialized — no writeSecrets() call at all.

        $token = $this->issueCsrfToken();
        $request = new Request('POST', '/setup/test-email', [], [
            '_csrf_token' => $token,
            'recipient' => 'someone@example.com',
            'mail_mode' => 'local',
            'mail_from_address' => 'unit@example.com',
            'mail_from_name' => 'Mon Unité',
            'short_name' => '25SV',
            'dkim_selector' => 's2026',
        ], [], []);

        $response = $controller->testEmail($request, []);

        $decoded = json_decode($response->getBody(), true);
        $this->assertNotSame(
            'Le site n\'est pas encore initialisé.',
            $decoded['message'] ?? null,
            'testEmail() must work before first-time setup is complete, using the values in the form'
        );
        // Same reasoning as testTestEmailMergesMailFromAddressFromSettingsWhenSecretsCopyIsEmpty:
        // getting past PHPMailer's synchronous From-address validation
        // proves mail_from_address was read from the request body.
        $this->assertStringNotContainsString('Invalid address', (string) ($decoded['message'] ?? ''));
    }

    /**
     * An already-initialised installation reads `secrets.enc` and ignored
     * the form entirely, so changing an SMTP user or password and pressing
     * « Envoyer un test » re-tested the OLD credentials — and answered
     * « Email envoyé avec succès » whenever those still worked, which is
     * the worst possible answer. The button's own caption promises the
     * opposite: « Teste les paramètres SMTP actuellement saisis ci-dessus
     * (pas encore besoin d'enregistrer) ».
     *
     * Read through the journal entry MailService writes on a failed send,
     * because it is the one place the RESOLVED settings surface. The
     * failure itself is PHPMailer's synchronous From validation, so
     * nothing here opens a socket.
     */
    public function testTestEmailPrefersTheValuesInTheFormOverTheStoredOnes(): void
    {
        $journal = $this->initialiseSmtpInstallation();

        $response = $this->postTestEmail([
            'mail_from_address' => 'pas-une-adresse',
        ]);

        $this->assertFalse(json_decode($response->getBody(), true)['success']);
        $this->assertStringContainsString('Invalid address', $this->lastMailFailure($journal)['reason']);
    }

    /**
     * The password field is the one that is NOT pre-filled, and the label
     * under it says so: empty means « keep the current one », exactly as
     * saving already behaves. `configured` is false the moment any of
     * host/user/password is missing, so it is what proves the stored
     * password was carried over rather than blanked.
     */
    public function testAnEmptyPasswordKeepsTheStoredOne(): void
    {
        $journal = $this->initialiseSmtpInstallation();

        $this->postTestEmail([
            'smtp_password' => '',
            'smtp_host' => ' SMTP.Enregistre.be ',
            'smtp_user' => 'utilisateur-enregistre',
            'mail_from_address' => 'pas-une-adresse',
        ]);

        $this->assertTrue($this->lastMailFailure($journal)['configured']);
    }

    /**
     * #1542: the stored password goes only to the relay it was typed for.
     * Another host, port or account with the field left blank is refused
     * before anything is sent.
     *
     * @return iterable<string, array{array<string, string>}>
     */
    public static function anotherRelay(): iterable
    {
        $stored = ['smtp_host' => 'smtp.enregistre.be', 'smtp_port' => '587', 'smtp_user' => 'utilisateur-enregistre'];

        yield 'another host' => [['smtp_host' => 'smtp.ailleurs.be'] + $stored];
        yield 'another port' => [['smtp_port' => '465'] + $stored];
        yield 'another account' => [['smtp_user' => 'quelqu-un-d-autre'] + $stored];
    }

    /**
     * @param array<string, string> $relay
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('anotherRelay')]
    public function testAnEmptyPasswordIsNeverSentToAnotherRelay(array $relay): void
    {
        $this->initialiseSmtpInstallation();

        $response = $this->postTestEmail(['smtp_password' => ''] + $relay);

        $body = json_decode($response->getBody(), true);
        $this->assertFalse($body['success']);
        $this->assertStringContainsString('saisissez de nouveau le mot de passe', $body['message']);
        $this->assertSame(
            0,
            (int) $this->pdoForMailTests->query("SELECT COUNT(*) FROM event_log")->fetchColumn(),
            'nothing was attempted'
        );
    }

    /**
     * Every other field IS pre-filled, so an empty one is a deliberate
     * clear and has to travel as such — otherwise the form can never test
     * anything but what is already stored.
     */
    public function testAClearedFieldIsTestedAsCleared(): void
    {
        $journal = $this->initialiseSmtpInstallation();

        $this->postTestEmail([
            'smtp_user' => '',
            'mail_from_address' => 'pas-une-adresse',
        ]);

        $this->assertFalse($this->lastMailFailure($journal)['configured']);
    }

    /**
     * A complete SMTP installation, with a journal wired so a failed send
     * says which settings it actually used.
     */
    private function initialiseSmtpInstallation(): \Core\Journal\JournalRepository
    {
        $this->secretManager->generateMasterKey();
        $this->secretManager->writeSecrets([
            'db_host' => 'localhost', 'db_port' => 3306, 'db_name' => 'test',
            'db_user' => 'root', 'db_password' => 'pass',
            'site_name' => 'Mon Unité', 'short_name' => '25SV',
            'base_url' => 'https://example.com',
            'mail_mode' => 'smtp',
            'smtp_host' => 'smtp.enregistre.be',
            'smtp_port' => '587',
            'smtp_user' => 'utilisateur-enregistre',
            'smtp_password' => 'mot-de-passe-enregistre',
            'mail_from_address' => 'unite@example.com',
            'mail_from_name' => 'Mon Unité',
            'dkim_selector' => 'mail', 'dmarc_report_email' => '',
        ]);

        $this->pdoForMailTests = DatabaseTestHelper::createTestDatabase();
        $repository = new \Core\Journal\JournalRepository($this->pdoForMailTests);

        $this->controllerForMailTests = new SetupController(
            $this->twig,
            $this->secretManager,
            $this->dkimManager,
            $this->schemaPath
        );
        $this->controllerForMailTests->setJournalService(new \Core\Journal\JournalService($repository));

        return $repository;
    }

    /**
     * @param array<string, string> $formValues what the page posts on top
     *        of the fields every test here sends unchanged
     */
    private function postTestEmail(array $formValues): \Core\Http\Response
    {
        $request = new Request('POST', '/setup/test-email', [], $formValues + [
            '_csrf_token' => $this->issueCsrfToken(),
            'recipient' => 'someone@example.com',
            'mail_mode' => 'smtp',
            'smtp_host' => 'smtp.saisi.be',
            'smtp_port' => '587',
            'smtp_user' => 'utilisateur-saisi',
            'smtp_password' => 'mot-de-passe-saisi',
            'mail_from_address' => 'unite@example.com',
            'mail_from_name' => 'Mon Unité',
            'short_name' => '25SV',
            'dkim_selector' => 'mail',
        ], [], []);

        return $this->controllerForMailTests->testEmail($request, []);
    }

    /**
     * @return array<string, mixed>
     */
    private function lastMailFailure(\Core\Journal\JournalRepository $repository): array
    {
        $row = $this->pdoForMailTests
            ->query("SELECT context FROM event_log WHERE event_type = 'mail_send_failed' ORDER BY id DESC LIMIT 1")
            ->fetch(\PDO::FETCH_ASSOC);

        $this->assertIsArray($row, 'no send failure was journalled');

        return json_decode((string) $row['context'], true);
    }

    public function testGenerateDkimKeyRejectsInvalidCsrfToken(): void
    {
        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        $request = new Request('POST', '/setup/generate-dkim-key', [], [], [], []);

        $response = $controller->generateDkimKey($request, []);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertFalse($this->dkimManager->hasKey());
    }

    public function testGenerateDkimKeyCreatesKeyWhenNoneExists(): void
    {
        // Past the pre-init token gate — this test is about what comes after it.
        $_SESSION['setup_token_verified'] = true;
        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        $this->issueCsrfToken();
        $request = new Request('POST', '/setup/generate-dkim-key', [], [], [], []);

        $response = $controller->generateDkimKey($request, []);
        $decoded = json_decode($response->getBody(), true);

        $this->assertTrue($decoded['success']);
        $this->assertNotEmpty($decoded['public_key']);
        $this->assertTrue($this->dkimManager->hasKey());
    }

    /**
     * A file where the key directory belongs — a deployment unpacked over
     * `storage/`: the wizard is told in French what to check, never
     * OpenSSL's or the filesystem's English, and the reason is journaled
     * for whoever reads the log afterwards. No key is left half-made.
     */
    public function testAKeyThatCannotBeWrittenIsReportedInFrenchAndJournaled(): void
    {
        $_SESSION['setup_token_verified'] = true;
        file_put_contents($this->tempDir . '/keys/dkim', 'pas un dossier');
        $pdo = DatabaseTestHelper::createTestDatabase();
        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        $controller->setJournalService(new \Core\Journal\JournalService(new \Core\Journal\JournalRepository($pdo)));
        $this->issueCsrfToken();

        // mkdir() over the file warns, naming the path, before the manager
        // throws; that warning is the production log's, not this test's.
        set_error_handler(static fn(): bool => true, E_WARNING);
        try {
            $response = $controller->generateDkimKey(
                new Request('POST', '/setup/generate-dkim-key', [], [], [], []),
                []
            );
        } finally {
            restore_error_handler();
        }

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame(
            [
                'success' => false,
                'message' => 'La clé DKIM n\'a pas pu être générée — vérifiez que l\'extension OpenSSL est '
                    . 'active sur le serveur et que le dossier storage/ est accessible en écriture.',
            ],
            json_decode($response->getBody(), true)
        );
        $this->assertFalse($this->dkimManager->hasKey());
        $context = $pdo->query("SELECT context FROM event_log WHERE event_type = 'setup_dkim_generation_failed'")
            ->fetchColumn();
        $this->assertStringContainsString('Cannot create the DKIM key directory', (string) $context);
        // No key until somebody fixes the directory: `error` (issue #1450).
        $this->assertSame(
            'error',
            $pdo->query("SELECT level FROM event_log WHERE event_type = 'setup_dkim_generation_failed'")->fetchColumn()
        );
    }

    /**
     * Regeneration must stay an explicit, separate action (the existing
     * "Régénérer" checkbox + full form save) — this endpoint exists so an
     * operator can get the public key early, not to silently rotate it on
     * a second click.
     */
    public function testGenerateDkimKeyIsIdempotentWhenKeyAlreadyExists(): void
    {
        // Past the pre-init token gate — this test is about what comes after it.
        $_SESSION['setup_token_verified'] = true;
        $existingPublicKey = $this->dkimManager->generateKey();

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        $this->issueCsrfToken();
        $request = new Request('POST', '/setup/generate-dkim-key', [], [], [], []);

        $response = $controller->generateDkimKey($request, []);
        $decoded = json_decode($response->getBody(), true);

        $this->assertTrue($decoded['success']);
        $this->assertSame($existingPublicKey, $decoded['public_key']);
    }

    /** The refusal is read by the person installing the site: French, like the rest of the wizard (#1512). */
    public function testCheckDnsRefusesAMissingDomainInFrench(): void
    {
        $_SESSION['setup_token_verified'] = true;
        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        $request = new Request('GET', '/setup/dns', ['domain' => '', 'selector' => ''], [], [], []);

        $response = $controller->checkDns($request, []);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(
            ['error' => 'Le domaine et le sélecteur sont obligatoires.'],
            json_decode($response->getBody(), true)
        );
    }

    public function testCheckDnsReturnsKeyMissingMarkerForDkimWhenNoKeyExists(): void
    {
        // Past the pre-init token gate — this test is about what comes after it.
        $_SESSION['setup_token_verified'] = true;
        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        $request = new Request('GET', '/setup/dns', [
            'domain' => 'example.com',
            'selector' => 's2026',
            'mode' => 'local',
        ], [], [], []);

        $response = $controller->checkDns($request, []);
        $decoded = json_decode($response->getBody(), true);

        $this->assertTrue($decoded['dkim']['key_missing']);
        $this->assertNull($decoded['dkim']['expected']);
        $this->assertFalse($decoded['dkim']['exists']);
    }

    public function testCheckDnsReturnsRealDkimExpectedValueOnceKeyExists(): void
    {
        // Past the pre-init token gate — this test is about what comes after it.
        $_SESSION['setup_token_verified'] = true;
        $publicKey = $this->dkimManager->generateKey();

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        $request = new Request('GET', '/setup/dns', [
            'domain' => 'example.com',
            'selector' => 's2026',
            'mode' => 'local',
        ], [], [], []);

        $response = $controller->checkDns($request, []);
        $decoded = json_decode($response->getBody(), true);

        $this->assertArrayNotHasKey('key_missing', $decoded['dkim']);
        $this->assertSame("v=DKIM1; k=rsa; p={$publicKey}", $decoded['dkim']['expected']);
    }

    // --- La tache cron, verifiee pendant l'installation --------------------

    /**
     * The page must show the exact line to configure, with the `php`
     * prefix — a hosting panel handed a bare script path executes nothing
     * at all, and reports nothing either. That is the failure this whole
     * section exists to prevent, and it is lived experience, not theory.
     */
    public function testTheSetupPageShowsTheExactCrontabLineWithThePhpPrefix(): void
    {
        $_SESSION['setup_token_verified'] = true;

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath, '/htdocs/public');

        $body = $controller->index(new Request('GET', '/setup', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('* * * * * php /htdocs/public/cron.php', $body);
        $this->assertStringContainsString('Tâche cron', $body);
        $this->assertStringContainsString('cron-status-chip', $body);
        // The « Adresse du script » trap, named on the page itself.
        $this->assertStringContainsString('Adresse du script', $body);
    }

    public function testCronStatusReportsNeverWhenNoCronHasEverRun(): void
    {
        $_SESSION['setup_token_verified'] = true;

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath, $this->publicDir());

        $json = json_decode($controller->cronStatus(new Request('GET', '/setup/cron-status', [], [], [], []), [])->getBody(), true);

        $this->assertSame('never', $json['state']);
        $this->assertNull($json['seconds_since_heartbeat']);
    }

    public function testCronStatusReportsActiveOnceTheHeartbeatExists(): void
    {
        $_SESSION['setup_token_verified'] = true;
        $this->writeCronHeartbeat();

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath, $this->publicDir());

        $json = json_decode($controller->cronStatus(new Request('GET', '/setup/cron-status', [], [], [], []), [])->getBody(), true);

        $this->assertSame('active', $json['state']);
        $this->assertIsInt($json['seconds_since_heartbeat']);
        $this->assertLessThan(5, $json['seconds_since_heartbeat']);
    }

    public function testCronStatusReportsStaleWhenTheHeartbeatIsOld(): void
    {
        $_SESSION['setup_token_verified'] = true;
        $this->writeCronHeartbeat(time() - 4000);

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath, $this->publicDir());

        $json = json_decode($controller->cronStatus(new Request('GET', '/setup/cron-status', [], [], [], []), [])->getBody(), true);

        $this->assertSame('stale', $json['state']);
    }

    /**
     * The access boundary for /setup/cron-status while the site is NOT yet
     * initialized is the installation token, exactly like every other
     * /setup/* endpoint — the route's own role_min (superadmin, registered
     * in public/index.php beside its siblings) only takes over once
     * token.php is gone. See denyUnlessTokenVerified().
     */
    public function testCronStatusIsRefusedBeforeTheInstallationTokenIsVerified(): void
    {
        unset($_SESSION['setup_token_verified']);
        file_put_contents($this->tempDir . '/token.php', "<?php /* TOKEN: " . str_repeat('a', 64) . " */\n");

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath, $this->tempDir);

        $response = $controller->cronStatus(new Request('GET', '/setup/cron-status', [], [], [], []), []);

        $this->assertSame(403, $response->getStatusCode());
    }

    /**
     * The gate itself. A first install completed without a real crontab is
     * an install whose backups, updates, reminders and notifications all
     * silently never happen — the reference installation ran that way for
     * days and no page said so.
     */
    public function testFirstRunSaveIsRefusedWhileNoCronHasBeenDetected(): void
    {
        $_SESSION['setup_token_verified'] = true;

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath, $this->publicDir());
        $token = \Core\Security\CsrfGuard::generateToken();
        $request = new Request('POST', '/setup/save', [], array_merge($this->validFormData(), [
            '_csrf_token' => $token,
            'admin_password_confirm' => 'Motdepasse-2027!',
        ]), [], []);

        $response = $controller->save($request, []);

        // Nothing was installed, the reason is on screen, and the operator
        // keeps what they typed — this form is far too long to throw away
        // over a prerequisite that is not met yet.
        $body = $response->getBody();
        $this->assertFalse($this->secretManager->isInitialized());
        $this->assertFileDoesNotExist($this->tempDir . '/keys/master.key');
        $this->assertStringContainsString('value="Test Unit"', $body);
        $this->assertStringContainsString('Aucune tâche cron', $body);
    }

    /**
     * And the other half: once the crontab has genuinely fired, the very
     * same submission goes through. Without this the test above would pass
     * just as happily against a save() that always refuses.
     */
    public function testFirstRunSavePassesTheCronGateOnceTheHeartbeatExists(): void
    {
        $_SESSION['setup_token_verified'] = true;
        $this->writeCronHeartbeat();

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath, $this->publicDir());
        $token = \Core\Security\CsrfGuard::generateToken();
        $request = new Request('POST', '/setup/save', [], array_merge($this->validFormData(), [
            '_csrf_token' => $token,
            'admin_password_confirm' => 'Motdepasse-2027!',
        ]), [], []);

        $response = $controller->save($request, []);

        // The form names a database that does not exist, so the install
        // fails later, on the connection — which is precisely the proof it
        // got PAST the cron gate rather than being stopped by it: a
        // refusal re-renders the form, a redirect means it went on.
        $this->assertSame(302, $response->getStatusCode());
        $this->assertStringNotContainsString(
            'Aucune tâche cron',
            (string) (\Core\Http\FlashMessage::get()['message'] ?? '')
        );
    }

    /**
     * The asymmetry, deliberately. On an already-configured site /setup is
     * « Installation & serveur », the superadmin configuration page:
     * refusing to save a database password or an SMTP host because the
     * crontab missed three minutes would break a live site's config page
     * over a transient, which is worse than the problem being prevented.
     */
    public function testAnAlreadyConfiguredSiteIsNeverBlockedByTheCronGate(): void
    {
        $this->secretManager->generateMasterKey();
        $this->secretManager->writeSecrets([
            'db_host' => 'invalid.invalid.host', 'db_port' => 3306, 'db_name' => 'x',
            'db_user' => 'x', 'db_password' => 'x',
            'encryption_key' => base64_encode(random_bytes(32)),
            'blind_index_key' => base64_encode(random_bytes(32)),
        ]);
        // Deliberately NO heartbeat: no cron is running on this site.

        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath, $this->publicDir());
        $token = \Core\Security\CsrfGuard::generateToken();
        $request = new Request('POST', '/setup/save', [], array_merge($this->validFormData(), [
            '_csrf_token' => $token,
            'db_host' => 'invalid.invalid.host',
            'admin_email' => '',
            'admin_password' => '',
        ]), [], []);

        $response = $controller->save($request, []);

        // Refused on the credentials, further on — not by the cron.
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringNotContainsString('Aucune tâche cron', $response->getBody());
        $this->assertStringContainsString('Rien n', $response->getBody());
        $this->assertStringContainsString('a été modifié.', $response->getBody());
    }

    /**
     * @return array<string, mixed>
     */
    private function validateFirstRun(string $password, string $confirmation = ''): array
    {
        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        $method = new \ReflectionMethod(SetupController::class, 'validateFormData');
        $method->setAccessible(true);

        $data = $this->validFormData();
        $data['admin_password'] = $password;
        $data['admin_password_confirm'] = $confirmation;

        return $method->invoke($controller, $data, true);
    }

    public function testTheSuperAdminsPasswordObeysTheSitesOwnPolicy(): void
    {
        // This form used to accept eight characters of ANYTHING, on the one
        // screen that creates the account with the most authority on the
        // whole install — while the account page and the password-reset page
        // both enforced Core\Security\PasswordPolicy.
        $this->assertArrayHasKey('admin_password', $this->validateFirstRun('password'));
        $this->assertArrayHasKey('admin_password', $this->validateFirstRun('motdepasse123'));
        $this->assertArrayHasKey('admin_password', $this->validateFirstRun('MOTDEPASSE123!'));
        $this->assertArrayHasKey('admin_password', $this->validateFirstRun('Motdepasse!!!'));
    }

    public function testACompliantSuperAdminPasswordIsAccepted(): void
    {
        $this->assertArrayNotHasKey('admin_password', $this->validateFirstRun('Motdepasse-2027!'));
    }

    public function testTheConfirmationIsCheckedOnTheServerToo(): void
    {
        // A confirmation only the browser enforces is a typo waiting to lock
        // somebody out of their own fresh install.
        $errors = $this->validateFirstRun('Motdepasse-2027!', 'Motdepasse-2027?');

        $this->assertArrayHasKey('admin_password', $errors);
        $this->assertStringContainsString('correspondent', $errors['admin_password']);
    }

    public function testAMatchingConfirmationPassesAndTheErrorNamesTheRuleThatFailed(): void
    {
        $this->assertArrayNotHasKey(
            'admin_password',
            $this->validateFirstRun('Motdepasse-2027!', 'Motdepasse-2027!')
        );

        // Told which rule, not just "invalid": somebody choosing a password
        // needs to know what to change.
        $this->assertStringContainsString('majuscule', $this->validateFirstRun('motdepasse-2027!')['admin_password']);
    }

    public function testValidateFormDataAllowsEmptyDmarcReportEmail(): void
    {
        $data = $this->validFormData();
        $data['dmarc_report_email'] = '';

        $this->assertArrayNotHasKey('dmarc_report_email', $this->validate($data, true));
    }

    public function testValidateFormDataStillRejectsAnInvalidNonEmptyDmarcReportEmail(): void
    {
        $data = $this->validFormData();
        $data['dmarc_report_email'] = 'not-an-email';

        $this->assertArrayHasKey('dmarc_report_email', $this->validate($data, true));
    }

    /**
     * The wizard asks for the mail identity ONCE — a site has to be able
     * to send before anybody can open a configuration page — and then
     * stops: those fields belong to « Courrier sortant ›
     * Authentification » (roadmap IT-03). The form no longer renders
     * them on an installed site, so validating them here would refuse a
     * save over fields nobody was shown.
     */
    public function testTheMailIdentityIsNoLongerValidatedOnAConfigUpdate(): void
    {
        $data = $this->validFormData();
        $data['mail_from_address'] = '';
        $data['mail_from_name'] = '';
        $data['dkim_selector'] = '';
        $data['dmarc_report_email'] = 'not-an-email';

        $errors = $this->validate($data, false);

        $this->assertArrayNotHasKey('mail_from_address', $errors);
        $this->assertArrayNotHasKey('mail_from_name', $errors);
        $this->assertArrayNotHasKey('dkim_selector', $errors);
        $this->assertArrayNotHasKey('dmarc_report_email', $errors);
    }

    public function testTheFirstRunStillRefusesToStartWithoutAnExpeditionAddress(): void
    {
        $data = $this->validFormData();
        $data['mail_from_address'] = '';

        $this->assertArrayHasKey('mail_from_address', $this->validate($data, true));
    }

    /**
     * And the refusal is not only in the template: a crafted POST must
     * not be able to edit an address the configuration page owns.
     */
    public function testAConfigUpdateNeverWritesTheMailIdentitySettings(): void
    {
        $source = file_get_contents(dirname(__DIR__, 4) . '/core/Http/Controller/SetupController.php');
        $this->assertNotFalse($source);

        $matched = preg_match('/\$nonSecretKeys = \[([^\]]*)\]/', $source, $m);
        $this->assertSame(1, $matched);

        foreach (['mail_from_address', 'mail_from_name', 'dkim_selector', 'dmarc_report_email'] as $key) {
            $this->assertStringNotContainsString($key, $m[1]);
        }
    }

    /**
     * @param array<string, string> $data
     * @return array<string, string>
     */
    private function validate(array $data, bool $isFirstRun): array
    {
        $controller = new SetupController($this->twig, $this->secretManager, $this->dkimManager, $this->schemaPath);
        $method = new \ReflectionMethod(SetupController::class, 'validateFormData');
        $method->setAccessible(true);

        /** @var array<string, string> $errors */
        $errors = $method->invoke($controller, $data, $isFirstRun);

        return $errors;
    }

    /**
     * @return array<string, string>
     */
    private function validFormData(): array
    {
        return [
            'db_host' => 'localhost', 'db_port' => '3306', 'db_name' => 'db',
            'db_user' => 'user', 'db_password' => 'pass',
            'site_name' => 'Test Unit', 'short_name' => 'TU1', 'base_url' => 'https://example.com',
            'mail_mode' => 'local', 'smtp_host' => '', 'smtp_port' => '587', 'smtp_user' => '', 'smtp_password' => '',
            'mail_from_address' => 'unit@example.com', 'mail_from_name' => 'Test Unit',
            'dkim_selector' => 's2026', 'dmarc_report_email' => 'dmarc@example.com',
            'admin_email' => 'admin@example.com', 'admin_password' => 'Motdepasse-2027!',
        ];
    }

    /**
     * CsrfGuard::validateRequest() reads the raw $_POST superglobal, not
     * the Request object's own body array — the Request constructor's
     * $body param alone (used everywhere else in this file for
     * ->getBody() reads) doesn't populate it.
     */
    /**
     * Issue #1862. The configuration page of an installed site migrates too,
     * and that migration is as likely as any to be the first to meet a
     * guarded drop (`DROP EMPTY COLUMN`) whose column still holds a value:
     * the column stays, and the wait is written in the journal — the schema
     * hash is cached afterwards, so no later pass could write it.
     *
     * @group database
     */
    #[\PHPUnit\Framework\Attributes\Group('database')]
    public function testSavingTheConfigurationOfAnInstalledSiteJournalsAGuardedDropThatWaits(): void
    {
        // The engine's own database, not TEST_DB_NAME: that is where the probe table is.
        $pdo = $this->initialisedSiteSecrets();

        // A one-table schema with a guarded drop, in a tree of its own.
        mkdir($this->tempDir . '/schema', 0755, true);
        file_put_contents(
            $this->tempDir . '/schema/core.sql',
            "CREATE TABLE drop_probe (\n    id INT UNSIGNED NOT NULL AUTO_INCREMENT,\n"
            . "    PRIMARY KEY (id)\n) ENGINE=InnoDB;\n"
        );
        file_put_contents($this->tempDir . '/schema/drops.sql', "ALTER TABLE drop_probe DROP EMPTY COLUMN legacy;\n");
        $pdo->prepare('CREATE TABLE drop_probe (id INT UNSIGNED NOT NULL AUTO_INCREMENT, '
            . 'legacy VARCHAR(50) NULL, PRIMARY KEY (id)) ENGINE=InnoDB')->execute();

        try {
            $pdo->prepare('INSERT INTO drop_probe (legacy) VALUES (?)')->execute(['valeur fictive']);

            $controller = new SetupController(
                $this->twig,
                $this->secretManager,
                $this->dkimManager,
                $this->tempDir . '/schema/core.sql'
            );
            $controller->setJournalService(
                new \Core\Journal\JournalService(new \Core\Journal\JournalRepository($pdo))
            );
            $this->issueCsrfToken();
            $controller->save(new Request('POST', '/setup/save', [], [
                'db_password' => '',
                'site_name' => 'Mon Unité',
                'short_name' => '25SV',
                'base_url' => 'https://example.com',
            ] + $this->engineFields($pdo), [], []), []);

            $row = $pdo->query("SELECT level, context FROM event_log WHERE event_type = 'schema_drop_deferred'")
                ->fetch(\PDO::FETCH_ASSOC);
            $this->assertIsArray($row, 'the migration of a configuration save wrote no journal line');
            $this->assertSame('info', $row['level']);
            $this->assertSame(
                ['table' => 'drop_probe', 'column' => 'legacy'],
                json_decode((string) $row['context'], true)
            );
            $this->assertSame('1', (string) $pdo->query('SELECT COUNT(*) FROM drop_probe')->fetchColumn());
        } finally {
            $pdo->exec('DROP TABLE IF EXISTS drop_probe');
        }
    }

    private function issueCsrfToken(): string
    {
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;
        $_POST['_csrf_token'] = $token;
        return $token;
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }
}
