<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Http\Controller;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Database\MigrationRunner;
use Core\Database\SchemaComparator;
use Core\Database\SchemaIntrospector;
use Core\Database\SqlParser;
use Core\File\ChunkedUploadStore;
use Core\Http\Controller\SetupController;
use Core\Http\Request;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\DkimManager;
use Core\Mail\MailService;
use Core\Maintenance\BackupPasswords;
use Core\Maintenance\BackupService;
use Core\Maintenance\Portable\DepositedArchive;
use Core\Maintenance\Task\FullResetHandler;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\SecretManager;
use Core\Security\SetupTokenAttempts;
use Core\Security\UserAccountRepository;
use Core\Statistics\InstallationIdentityService;
use Core\View\TwigFactory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Tests\UsesProductionEngine;
use Tests\Support\PortableHints;

/**
 * Who may reach the wizard's portable restore, and who may not.
 *
 * **This is the most dangerous pair of endpoints in the application**, and
 * saying so plainly is the point of this class. `POST /setup/restore-portable`
 * takes an uploaded file and replaces the database with it. It is reachable
 * without logging in — it has to be, because it exists for the moment when
 * there is no account to log into and no site to log into it with. What
 * stands in its place is the installation token, the same gate that guards
 * the wizard itself, plus the fact that the whole route block disappears the
 * instant the site is initialised.
 *
 * So the two refusals below are not paperwork. Each of them is the only
 * thing between a stranger who found `/setup` and a database of members'
 * addresses, dates of birth and telephone numbers.
 */
final class SetupPortableRestoreTest extends TestCase
{
    use UsesProductionEngine;

    private const PASSPHRASE = 'quatre mots parfaitement ordinaires';
    private const ORIGIN_ID = 'aaaabbbbccccddddeeeeffff00001111';
    private const ORIGIN_ENCRYPTION_KEY = 'la-clef-de-colonne-de-l-origine=';

    private string $tempDir;

    /**
     * The install root the controller is pointed at.
     *
     * A real temporary directory with a `public/` inside, never the
     * repository: `SetupController` derives the install root from its
     * `publicDir`, and a restore run against the checkout would write the
     * archive's `storage/` over the working tree.
     */
    private string $installRoot;

    /** @var string[] archives and dumps to remove afterwards */
    private array $cleanupPaths = [];

    private SecretManager $secretManager;
    private DkimManager $dkimManager;
    private Environment $twig;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/setup_portable_test_' . uniqid();
        $this->installRoot = $this->tempDir . '/site';
        mkdir($this->installRoot . '/public', 0755, true);
        mkdir($this->installRoot . '/storage/keys', 0700, true);
        mkdir($this->installRoot . '/storage/config', 0700, true);

        $this->secretManager = new SecretManager(
            $this->installRoot . '/storage/keys/master.key',
            $this->installRoot . '/storage/config/secrets.enc'
        );
        $this->dkimManager = new DkimManager($this->installRoot . '/storage/keys');
        $this->twig = TwigFactory::create(dirname(__DIR__, 4) . '/core/View/templates', true);

        if (session_status() !== PHP_SESSION_ACTIVE) {
            @session_start();
        }
        $_SESSION = [];
        $_POST = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        $_POST = [];
        $_FILES = [];
        foreach ($this->cleanupPaths as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->removeDirectory($this->tempDir);
    }

    private function controller(): SetupController
    {
        return new SetupController(
            $this->twig,
            $this->secretManager,
            $this->dkimManager,
            dirname(__DIR__, 4) . '/schema/core.sql',
            $this->installRoot . '/public'
        );
    }

    /**
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function call(string $method, string $path): array
    {
        $response = $this->controller()->{$method}(new Request('POST', $path, [], [], [], []), []);
        $decoded = json_decode($response->getBody(), true);

        return [$response->getStatusCode(), is_array($decoded) ? $decoded : []];
    }

    /**
     * **Without the installation token, nothing.**
     *
     * The token file is what proves whoever is at `/setup` has filesystem
     * access to the server — the only credential that exists before the
     * site does. Without it this endpoint would let anybody who reached an
     * uninstalled ScoutMagic upload a database and own the result.
     */
    public function testTheRestoreIsRefusedWithoutAVerifiedInstallationToken(): void
    {
        unset($_SESSION['setup_token_verified']);

        [$status, $body] = $this->call('restorePortable', '/setup/restore-portable');

        $this->assertSame(403, $status);
        $this->assertFalse($body['success']);
        $this->assertStringContainsString('Jeton', (string) ($body['message'] ?? ''));
    }

    /**
     * And the upload endpoint too, which is the half people forget.
     *
     * Gating only the restore would leave a route that writes attacker-chosen
     * bytes to the server's disk, in chunks, to a path derived from an id
     * they choose — protected by nothing at all.
     */
    public function testTheChunkedUploadIsRefusedWithoutAVerifiedInstallationTokenEither(): void
    {
        unset($_SESSION['setup_token_verified']);

        [$status, $body] = $this->call('restorePortableChunk', '/setup/restore-portable-chunk');

        $this->assertSame(403, $status);
        $this->assertFalse($body['success']);
    }

    /**
     * **Once the site is configured, this way in closes.**
     *
     * From that moment a restore belongs to Configuration > Maintenance,
     * behind a login and a role. The wizard's token is long gone, and
     * `denyUnlessTokenVerified()` deliberately stops refusing anything —
     * so if this second check were missing, the endpoint would go from
     * token-gated to completely open on the day the site started working.
     */
    public function testTheRestoreIsRefusedOnceTheSiteIsConfigured(): void
    {
        $_SESSION['setup_token_verified'] = true;
        $this->initialiseTheSite();

        [$status, $body] = $this->call('restorePortable', '/setup/restore-portable');

        $this->assertSame(403, $status);
        $this->assertFalse($body['success']);
        $this->assertStringContainsString('déjà configuré', (string) ($body['message'] ?? ''));
    }

    public function testTheChunkedUploadIsRefusedOnceTheSiteIsConfiguredToo(): void
    {
        $_SESSION['setup_token_verified'] = true;
        $this->initialiseTheSite();

        [$status, $body] = $this->call('restorePortableChunk', '/setup/restore-portable-chunk');

        $this->assertSame(403, $status);
        $this->assertFalse($body['success']);
    }

    /**
     * With the token but without a valid CSRF token, still nothing — and
     * this is what says the order of the two gates is deliberate.
     */
    public function testAValidTokenStillNeedsAValidCsrfToken(): void
    {
        $_SESSION['setup_token_verified'] = true;

        [$status, $body] = $this->call('restorePortable', '/setup/restore-portable');

        $this->assertSame(403, $status);
        $this->assertFalse($body['success']);
        $this->assertStringNotContainsString('Jeton d\'installation', (string) ($body['message'] ?? ''));
    }

    /**
     * **The wizard's restore, end to end, on a real database.**
     *
     * The roadmap's headline case: « restauration sur une base vide depuis
     * l'assistant ». Everything real except the browser — the archive is
     * assembled through the same chunk store the page uploads to, the
     * request carries the credentials the operator just typed, and the
     * endpoint does the rest.
     *
     * What it proves beyond the parts already covered elsewhere is the
     * wiring: that the credentials in the REQUEST are the ones that
     * survive, that the schema is migrated afterwards, and that the
     * restored site stops answering with the identity of the one it came
     * from.
     */
    #[Group('database')]
    public function testTheWizardRestoresAnArchiveOntoAFreshInstallation(): void
    {
        $connection = $this->realDbConnection();
        $origin = $this->buildOriginArchive($connection);

        // **The state the wizard actually hands this endpoint**, which is
        // not the same as "an empty database": the operator has just
        // clicked « Installer la base de données », so the schema exists
        // and holds no data. Dropping the tables and stopping there would
        // model a state the interface can never produce — and an earlier
        // version of this test did exactly that, which is how a guard that
        // refused every real attempt passed its own suite.
        $this->emptyDatabase($connection->getPdo());
        $this->migrate($connection);

        $_SESSION['setup_token_verified'] = true;
        // Layout A: token.php sits beside index.php, in public/ (#1582).
        $tokenDir = $this->plantTokenWithAFailedAttempt($this->installRoot . '/public');
        $uploadId = $this->assembleUpload($origin['zipPath']);

        $body = $this->targetCredentials() + [
            '_csrf_token' => $this->issueCsrfToken(),
            'upload_id' => $uploadId,
            'passphrase' => self::PASSPHRASE,
        ];

        $response = $this->controller()->restorePortable(
            new Request('POST', '/setup/restore-portable', [], $body, [], ['HTTP_HOST' => 'nouveau.example']),
            []
        );
        $decoded = json_decode($response->getBody(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($decoded['success'] ?? false, (string) ($decoded['message'] ?? 'no message'));
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/D',
            (string) $this->readSetting($connection->getPdo(), \Core\Security\SessionGeneration::SETTING));
        $this->assertFalse(\Core\Security\AuthSession::isAuthenticated());

        // The origin's data arrived.
        $this->assertFileExists($this->installRoot . '/storage/uploads/tresorerie.pdf');
        $this->assertSame(
            $origin['masterKey'],
            file_get_contents($this->installRoot . '/storage/keys/master.key')
        );

        // The credentials the operator typed survived the archive (D5).
        $restored = (new SecretManager(
            $this->installRoot . '/storage/keys/master.key',
            $this->installRoot . '/storage/config/secrets.enc'
        ))->readSecrets();
        // The request's own credentials, and emphatically not the archive's
        // `ancienne_base` — which is the whole of D5.
        $this->assertSame($this->targetCredentials()['db_name'], $restored['db_name'] ?? null);
        $this->assertSame($this->targetCredentials()['db_host'], $restored['db_host'] ?? null);
        $this->assertNotSame('ancienne_base', $restored['db_name'] ?? null);
        $this->assertNotSame('ancien-hebergeur.example', $restored['db_host'] ?? null);
        // And the origin's column key did arrive, or none of that matters.
        $this->assertSame(self::ORIGIN_ENCRYPTION_KEY, $restored['encryption_key'] ?? null);

        // Restored: the copy of the unit's data does not stay behind (#719).
        $this->assertFalse((new DepositedArchive($this->installRoot))->exists());
        // Nor the token, nor its count (#1582): the wizard is finished.
        $this->assertTokenAndItsCountAreGone($tokenDir, $decoded);

        // And the restored site is a new installation, not a second copy of
        // the old one (D6).
        $identity = $this->readSetting($connection->getPdo(), InstallationIdentityService::INSTALLATION_ID_SETTING);
        $this->assertNotSame(self::ORIGIN_ID, $identity);
        $this->assertSame(
            self::ORIGIN_ID,
            $this->readSetting($connection->getPdo(), InstallationIdentityService::RESTORED_FROM_SETTING)
        );
    }

    /**
     * **The upload endpoint doing its job**, which nothing else here
     * covers: the refusal tests above stop at the gate, and the end-to-end
     * test reaches the chunk store directly rather than through HTTP.
     *
     * What is asserted is the contract the shared uploader depends on —
     * `public/assets/js/chunked-upload.js` sends `file`, `chunk_offset`
     * and `last`, and reads `received` back to know where it is. A server
     * that accepted fragments and reported the wrong total would produce a
     * client that resumes from the wrong place, which shows up as a
     * corrupt archive rather than as an upload error.
     */
    public function testAFragmentIsStoredAndTheTotalHeldIsReportedBack(): void
    {
        $_SESSION['setup_token_verified'] = true;
        $uploadId = bin2hex(random_bytes(16));
        $csrf = $this->issueCsrfToken();

        [$status, $body] = $this->postChunk($uploadId, $csrf, 'les premiers octets', 0, false);

        $this->assertSame(200, $status);
        $this->assertTrue($body['success'] ?? false);
        $this->assertSame(strlen('les premiers octets'), $body['received'] ?? null);

        [$status, $body] = $this->postChunk($uploadId, $csrf, ' et la suite', strlen('les premiers octets'), true);

        $this->assertSame(200, $status);
        $this->assertSame(strlen('les premiers octets et la suite'), $body['received'] ?? null);
    }

    /**
     * A fragment that does not continue where the file ends is refused
     * with the real size, not with a bare error.
     *
     * That number is the whole point of answering 409 rather than 400: it
     * is what lets an interrupted upload resume from the right offset
     * instead of starting a multi-hundred-megabyte archive again.
     */
    public function testAFragmentOutOfSequenceIsRefusedWithTheSizeActuallyHeld(): void
    {
        $_SESSION['setup_token_verified'] = true;
        $uploadId = bin2hex(random_bytes(16));
        $csrf = $this->issueCsrfToken();

        $this->postChunk($uploadId, $csrf, 'les premiers octets', 0, false);

        [$status, $body] = $this->postChunk($uploadId, $csrf, 'la suite, mais trop loin', 9_999, false);

        $this->assertSame(409, $status);
        $this->assertFalse($body['success'] ?? true);
        $this->assertSame(strlen('les premiers octets'), $body['received'] ?? null);
    }

    /**
     * And when even the identifier is unusable, the answer is still the
     * shape the uploader expects.
     *
     * Asking the store how much it holds fails for the same reason the
     * append did — there is no such upload — so `received` is zero rather
     * than the request dying on a second exception nobody catches.
     */
    public function testAnUnusableUploadIdentifierIsRefusedWithNothingReceived(): void
    {
        $_SESSION['setup_token_verified'] = true;

        [$status, $body] = $this->postChunk('pas-un-identifiant', $this->issueCsrfToken(), 'des octets', 0, false);

        $this->assertSame(409, $status);
        $this->assertFalse($body['success'] ?? true);
        $this->assertSame(0, $body['received'] ?? null);
    }

    /** A request with no file at all is a bad request, not a conflict. */
    public function testARequestCarryingNoFragmentIsRefused(): void
    {
        $_SESSION['setup_token_verified'] = true;
        $csrf = $this->issueCsrfToken();

        $response = $this->controller()->restorePortableChunk(
            new Request('POST', '/setup/restore-portable-chunk', [], [
                '_csrf_token' => $csrf,
                'upload_id' => bin2hex(random_bytes(16)),
            ], [], []),
            []
        );
        $body = json_decode($response->getBody(), true);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertIsArray($body);
        $this->assertFalse($body['success'] ?? true);
    }

    /**
     * One fragment, through the endpoint, the way the browser sends it.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function postChunk(
        string $uploadId,
        string $csrf,
        string $contents,
        int $offset,
        bool $isLast
    ): array {
        $tmp = $this->tempDir . '/fragment_' . bin2hex(random_bytes(4)) . '.bin';
        file_put_contents($tmp, $contents);
        $_FILES['file'] = [
            'name' => 'sauvegarde.zip',
            'tmp_name' => $tmp,
            'error' => UPLOAD_ERR_OK,
            'size' => strlen($contents),
            'type' => 'application/zip',
        ];

        try {
            $response = $this->controller()->restorePortableChunk(
                new Request('POST', '/setup/restore-portable-chunk', [], [
                    '_csrf_token' => $csrf,
                    'upload_id' => $uploadId,
                    'chunk_offset' => (string) $offset,
                    'last' => $isLast ? '1' : '0',
                ], [], []),
                []
            );
        } finally {
            unset($_FILES['file']);
            @unlink($tmp);
        }

        $decoded = json_decode($response->getBody(), true);

        return [$response->getStatusCode(), is_array($decoded) ? $decoded : []];
    }

    /**
     * **A refusal leaves the wizard usable**, which is the half that is
     * easy to get wrong.
     *
     * A mistyped passphrase is the ordinary failure here, and it must cost
     * one retry, not the installation. What would make it cost the
     * installation is the archive's keys being left on disk: from that
     * moment `SecretManager::isInitialized()` answers true and the next
     * attempt is refused as "already configured" — on a site with no
     * database, no account and no way forward.
     */
    #[Group('database')]
    public function testAWrongPassphraseIsRefusedAndLeavesTheWizardAbleToTryAgain(): void
    {
        $connection = $this->realDbConnection();
        $origin = $this->buildOriginArchive($connection);
        $this->emptyDatabase($connection->getPdo());
        $this->migrate($connection);

        $_SESSION['setup_token_verified'] = true;
        $body = $this->targetCredentials() + [
            '_csrf_token' => $this->issueCsrfToken(),
            'upload_id' => $this->assembleUpload($origin['zipPath']),
            'passphrase' => 'une phrase tout à fait différente',
        ];

        $response = $this->controller()->restorePortable(
            new Request('POST', '/setup/restore-portable', [], $body, [], ['HTTP_HOST' => 'nouveau.example']),
            []
        );
        $decoded = json_decode($response->getBody(), true);

        $this->assertIsArray($decoded);
        $this->assertFalse($decoded['success'] ?? true);
        $this->assertStringContainsString('phrase de passe', (string) ($decoded['message'] ?? ''));

        // Nothing of the archive stayed behind — and in particular the
        // site is not now pretending to be configured.
        $this->assertFileDoesNotExist($this->installRoot . '/storage/keys/master.key');
        $this->assertFileDoesNotExist($this->installRoot . '/storage/uploads/tresorerie.pdf');
        $this->assertFalse($this->secretManager->isInitialized());

        // **Except the archive itself** (#719): a wrong passphrase costs a
        // retype, not a second upload of two gigabytes.
        $this->assertTrue($decoded['kept'] ?? false);
        $this->assertTrue((new DepositedArchive($this->installRoot))->exists());
    }

    /**
     * The archive the bootstrap deposited (or a previous upload left, or
     * FTP put there) is restored without being sent again (#719, C).
     */
    #[Group('database')]
    public function testADepositedArchiveIsRestoredWithoutBeingSentAgain(): void
    {
        $connection = $this->realDbConnection();
        $origin = $this->buildOriginArchive($connection);
        $this->emptyDatabase($connection->getPdo());
        $this->migrate($connection);
        $deposit = $this->deposit($origin['zipPath']);

        $_SESSION['setup_token_verified'] = true;
        // Layout B: token.php sits at the root, one level above public/ (#1582).
        $tokenDir = $this->plantTokenWithAFailedAttempt($this->installRoot);
        $body = $this->targetCredentials() + [
            '_csrf_token' => $this->issueCsrfToken(),
            'source' => 'deposited',
            'passphrase' => self::PASSPHRASE,
        ];

        $response = $this->controller()->restorePortable(
            new Request('POST', '/setup/restore-portable', [], $body, [], ['HTTP_HOST' => 'nouveau.example']),
            []
        );
        $decoded = json_decode($response->getBody(), true);

        $this->assertTrue($decoded['success'] ?? false, (string) ($decoded['message'] ?? 'no message'));
        $this->assertFileExists($this->installRoot . '/storage/uploads/tresorerie.pdf');
        $this->assertFalse($deposit->exists());
        $this->assertTokenAndItsCountAreGone($tokenDir, $decoded);
    }

    /**
     * A token.php where the bootstrap writes it, and one wrong guess
     * counted beside it — the state a restore inherits.
     */
    private function plantTokenWithAFailedAttempt(string $dir): string
    {
        $token = str_repeat('b', 64);
        file_put_contents($dir . '/token.php', "<?php /* TOKEN: {$token} */\n");
        $attempt = (new SetupTokenAttempts($dir))->verify(str_repeat('0', 64), $token, time());
        $this->assertFalse($attempt['ok']);
        $this->assertFileExists($dir . '/' . SetupTokenAttempts::ACCESS_FILE);

        return $dir;
    }

    /**
     * A restore finishes the wizard, so it deletes token.php and the count
     * as « Installer » does (#1582): left behind, the token would open the
     * gate again the day a full reset removes secrets.enc.
     *
     * @param array<string, mixed>|null $decoded
     */
    private function assertTokenAndItsCountAreGone(string $dir, ?array $decoded): void
    {
        $this->assertFileDoesNotExist($dir . '/token.php');
        $this->assertFileDoesNotExist($dir . '/' . SetupTokenAttempts::ACCESS_FILE);
        $this->assertFileDoesNotExist($dir . '/' . SetupTokenAttempts::LOCK_FILE);
        $this->assertTrue($decoded['token_deleted'] ?? false);
    }

    /**
     * The passphrase first, checked at once (#719, C): the archive is
     * opened and its encrypted manifest read, and nothing is written —
     * neither on success nor on a wrong phrase, which keeps the archive.
     */
    #[Group('database')]
    public function testCheckingThePassphraseSaysWhatTheArchiveReallyIsAndWritesNothing(): void
    {
        $connection = $this->realDbConnection();
        $origin = $this->buildOriginArchive($connection);
        $deposit = $this->deposit($origin['zipPath']);
        $_SESSION['setup_token_verified'] = true;

        $wrong = $this->controller()->checkDepositedArchive(new Request('POST', '/setup/restore-deposited/check', [], [
            '_csrf_token' => $this->issueCsrfToken(),
            'passphrase' => 'une phrase tout à fait différente',
        ], [], []), []);
        $wrongBody = json_decode($wrong->getBody(), true);

        $this->assertFalse($wrongBody['success'] ?? true);
        $this->assertStringContainsString('phrase de passe', (string) ($wrongBody['message'] ?? ''));
        $this->assertTrue($deposit->exists());

        $right = $this->controller()->checkDepositedArchive(new Request('POST', '/setup/restore-deposited/check', [], [
            '_csrf_token' => $this->issueCsrfToken(),
            'passphrase' => self::PASSPHRASE,
        ], [], []), []);
        $rightBody = json_decode($right->getBody(), true);

        $this->assertTrue($rightBody['success'] ?? false, (string) ($rightBody['message'] ?? ''));
        $this->assertSame('0.0.1', $rightBody['version'] ?? null);
        $this->assertTrue($deposit->exists());
        $this->assertFileDoesNotExist($this->installRoot . '/storage/keys/master.key');
        $this->assertFalse($this->secretManager->isInitialized());
    }

    /**
     * An archive newer than the code installed here is refused at the
     * passphrase check, with the two versions named and what to do; the
     * deposit is kept for after the update, and nothing is written.
     */
    #[Group('database')]
    public function testCheckingAnArchiveNewerThanThisInstallationSaysToUpdateFirst(): void
    {
        $connection = $this->realDbConnection();
        $origin = $this->buildOriginArchive($connection, '2.1.0');
        $deposit = $this->deposit($origin['zipPath']);
        file_put_contents($this->installRoot . '/VERSION', "2.0.3\n");
        $_SESSION['setup_token_verified'] = true;

        $response = $this->controller()->checkDepositedArchive(new Request(
            'POST',
            '/setup/restore-deposited/check',
            [],
            ['_csrf_token' => $this->issueCsrfToken(), 'passphrase' => self::PASSPHRASE],
            [],
            []
        ), []);

        $this->assertSame(
            [
                'success' => false,
                'message' => 'Cette sauvegarde a été faite avec une version plus récente de ScoutMagic (2.1.0) que '
                    . 'celle installée ici (2.0.3). Mettez ce site à jour, puis recommencez la restauration.',
            ],
            json_decode($response->getBody(), true)
        );
        $this->assertTrue($deposit->exists());
        $this->assertFalse($this->secretManager->isInitialized());
    }

    /**
     * An upload the server cannot keep as the deposit — something already
     * stands where the archive goes and cannot be replaced: the wizard is
     * told so, the upload is not left lying in the temp store, and nothing
     * is restored.
     */
    #[Group('database')]
    public function testAnUploadThatCannotBeKeptAsTheDepositIsRefusedAndRemoved(): void
    {
        $this->realDbConnection();
        $zip = $this->tempDir . '/anything.zip';
        file_put_contents($zip, 'PK');
        $uploadId = $this->assembleUpload($zip);
        $blocking = (new DepositedArchive($this->installRoot))->path();
        mkdir($blocking, 0755, true);
        file_put_contents($blocking . '/occupe', 'x');
        $_SESSION['setup_token_verified'] = true;

        $body = $this->targetCredentials() + [
            '_csrf_token' => $this->issueCsrfToken(),
            'upload_id' => $uploadId,
            'passphrase' => self::PASSPHRASE,
        ];
        $response = $this->controller()->restorePortable(
            new Request('POST', '/setup/restore-portable', [], $body, [], ['HTTP_HOST' => 'nouveau.example']),
            []
        );

        $this->assertSame(
            ['success' => false, 'message' => 'L\'archive envoyée n\'a pas pu être conservée sur le serveur.'],
            json_decode($response->getBody(), true)
        );
        $this->assertSame([], glob($this->installRoot . '/storage/temp/chunked_uploads/*.part') ?: []);
        $this->assertFalse($this->secretManager->isInitialized());
    }

    public function testAbandoningTheDepositedArchiveRemovesIt(): void
    {
        $zip = $this->tempDir . '/anything.zip';
        file_put_contents($zip, 'PK');
        $deposit = $this->deposit($zip);
        $_SESSION['setup_token_verified'] = true;

        $response = $this->controller()->discardDepositedArchive(
            new Request('POST', '/setup/restore-deposited/discard', [], ['_csrf_token' => $this->issueCsrfToken()], [], []),
            []
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertFalse($deposit->exists());
    }

    /** The token gate holds for both new actions, like for the restore. */
    public function testTheDepositedArchiveActionsNeedAVerifiedTokenAndACsrfToken(): void
    {
        $zip = $this->tempDir . '/anything.zip';
        file_put_contents($zip, 'PK');
        $deposit = $this->deposit($zip);

        [$status] = $this->call('discardDepositedArchive', '/setup/restore-deposited/discard');
        $this->assertSame(403, $status);

        $_SESSION['setup_token_verified'] = true;
        $_POST['_csrf_token'] = 'forged';
        $_SESSION['_csrf_token'] = 'the-real-one';
        [$status] = $this->call('discardDepositedArchive', '/setup/restore-deposited/discard');
        $this->assertSame(403, $status);

        [$status] = $this->call('checkDepositedArchive', '/setup/restore-deposited/check');
        $this->assertSame(403, $status);
        $this->assertTrue($deposit->exists());
    }

    /**
     * The archive the page was showing is gone — purged, or removed by FTP
     * meanwhile: both actions say so, in JSON, rather than failing. The
     * check needs no database, so it is not tied to one either.
     */
    public function testWithoutADepositedArchiveTheCheckSaysSoInJson(): void
    {
        $_SESSION['setup_token_verified'] = true;

        $check = $this->controller()->checkDepositedArchive(new Request('POST', '/setup/restore-deposited/check', [], [
            '_csrf_token' => $this->issueCsrfToken(),
            'passphrase' => self::PASSPHRASE,
        ], [], []), []);
        $this->assertSame(400, $check->getStatusCode());
        $this->assertStringContainsString(
            'Aucune sauvegarde déposée',
            (string) (json_decode($check->getBody(), true)['message'] ?? '')
        );
    }

    /** The restore tests its target database first, so this half needs one. */
    #[Group('database')]
    public function testWithoutADepositedArchiveTheRestoreSaysSoInJson(): void
    {
        $this->realDbConnection();
        $_SESSION['setup_token_verified'] = true;

        $restore = $this->controller()->restorePortable(new Request('POST', '/setup/restore-portable', [], $this->targetCredentials() + [
            '_csrf_token' => $this->issueCsrfToken(),
            'source' => 'deposited',
            'passphrase' => self::PASSPHRASE,
        ], [], ['HTTP_HOST' => 'nouveau.example']), []);
        $this->assertSame(400, $restore->getStatusCode());
        $this->assertStringContainsString(
            'Aucune sauvegarde déposée',
            (string) (json_decode($restore->getBody(), true)['message'] ?? '')
        );
    }

    /** A copy of an archive, placed where the bootstrap deposits one. */
    private function deposit(string $zipPath): DepositedArchive
    {
        $copy = $this->tempDir . '/deposit-' . uniqid() . '.zip';
        copy($zipPath, $copy);
        $deposit = new DepositedArchive($this->installRoot);
        $deposit->adopt($copy);

        return $deposit;
    }

    /**
     * **A database that belongs to somebody is refused**, even though the
     * wizard would never offer one.
     *
     * The interface only enables this button after « Installer la base de
     * données » has succeeded, so through the UI the credentials are the
     * ones just tested. But this endpoint takes them from the request:
     * nothing stops a second attempt from naming a different database, and
     * a dump laid over a live site's data is a merge nobody asked for.
     *
     * The guard asks whether anyone LIVES there, not whether tables exist
     * — the wizard's own install step has just created some forty of them.
     */
    #[Group('database')]
    public function testADatabaseThatAlreadyHoldsASiteIsRefused(): void
    {
        $connection = $this->realDbConnection();
        $origin = $this->buildOriginArchive($connection);
        $this->emptyDatabase($connection->getPdo());
        $this->migrate($connection);

        // One account is enough: somebody lives here.
        $connection->getPdo()
            ->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)')
            ->execute(['enc', hash('sha256', 'setup-portable-occupied-' . uniqid())]);

        $_SESSION['setup_token_verified'] = true;
        $body = $this->targetCredentials() + [
            '_csrf_token' => $this->issueCsrfToken(),
            'upload_id' => $this->assembleUpload($origin['zipPath']),
            'passphrase' => self::PASSPHRASE,
        ];

        $response = $this->controller()->restorePortable(
            new Request('POST', '/setup/restore-portable', [], $body, [], ['HTTP_HOST' => 'nouveau.example']),
            []
        );
        $decoded = json_decode($response->getBody(), true);

        $this->assertIsArray($decoded);
        $this->assertFalse($decoded['success'] ?? true);
        $this->assertStringContainsString('contient déjà les données', (string) ($decoded['message'] ?? ''));
        $this->assertFileDoesNotExist($this->installRoot . '/storage/uploads/tresorerie.pdf');
    }

    /**
     * An upload identifier the store will not accept is answered in JSON,
     * like every other failure on this endpoint.
     *
     * The uploader reads JSON and nothing else, so an exception escaping
     * to the front controller here would hand it an HTML error page — a
     * page it can only report as an unexplained failure, and a spurious
     * "uncaught error" in the journal besides. An identifier that names no
     * upload is the same fact as an upload that is not there, and gets the
     * same answer.
     */
    #[Group('database')]
    public function testAnUnusableUploadIdentifierIsAnsweredAsAMissingArchive(): void
    {
        $this->realDbConnection();
        $_SESSION['setup_token_verified'] = true;

        $body = $this->targetCredentials() + [
            '_csrf_token' => $this->issueCsrfToken(),
            'upload_id' => '../../etc/passwd',
            'passphrase' => self::PASSPHRASE,
        ];

        $response = $this->controller()->restorePortable(
            new Request('POST', '/setup/restore-portable', [], $body, [], ['HTTP_HOST' => 'nouveau.example']),
            []
        );
        $decoded = json_decode($response->getBody(), true);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertIsArray($decoded);
        $this->assertFalse($decoded['success'] ?? true);
        $this->assertStringContainsString('Archive introuvable', (string) ($decoded['message'] ?? ''));
    }

    /**
     * Issue #2138, the whole way round: a site is reset from Maintenance,
     * its empty database is taken over by the wizard, and the copy the reset
     * left is restored with the password that page showed. The old account
     * then opens, and a member has a name again — which nothing could give
     * back while the copy lacked the keys the reset erases.
     */
    #[Group('database')]
    public function testTheCopyOfAFullResetBringsTheSiteBackWithItsAccountsAndItsNames(): void
    {
        $connection = $this->realDbConnection();
        $pdo = $connection->getPdo();
        $this->emptyDatabase($pdo);
        $this->migrate($connection);
        $storage = $this->installRoot . '/storage';
        if (!(new BackupService($connection, $storage, $this->installRoot))->supportsZipEncryption()) {
            $this->markTestSkipped('This PHP build has no AES zip encryption: a reset leaves no copy there.');
        }

        // The site as it was.
        $keys = [random_bytes(32), random_bytes(32)];
        $this->secretManager->generateMasterKey();
        $this->secretManager->writeSecrets($this->targetCredentials() + [
            'encryption_key' => base64_encode($keys[0]),
            'blind_index_key' => base64_encode($keys[1]),
        ]);
        $encryption = new EncryptionService(...$keys);
        $accounts = new UserAccountRepository($pdo, $encryption);
        $accounts->create('chef@example.be', true);
        $pdo->exec("INSERT INTO scout_years (label, start_date, end_date, is_current)
                    VALUES ('2026-2027', '2026-09-01', '2027-08-31', 1)");
        $yearId = $pdo->lastInsertId();
        $pdo->exec("INSERT INTO members (desk_id) VALUES ('D-1')");
        $memberId = $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted)
                       VALUES (?, ?, ?, ?)')->execute([
            $memberId,
            $yearId,
            $encryption->encrypt('Akela', 'member_years.first_name'),
            $encryption->encrypt('Dupont', 'member_years.last_name'),
        ]);
        $settings = new SettingService(new SettingRepository($pdo));
        $notedPassword = BackupPasswords::forStorage($storage)->fullResetPassword();

        (new FullResetHandler())->handle([], new TaskContext(
            $connection,
            $encryption,
            $this->createStub(MailService::class),
            new JournalService(new JournalRepository($pdo)),
            $settings,
            $accounts,
            $storage
        ));

        $this->assertSame('0', (string) $pdo->query('SELECT COUNT(*) FROM user_accounts')->fetchColumn());
        $this->assertFalse($this->secretManager->isInitialized());
        $copies = glob($storage . '/maintenance/*') ?: [];
        $this->assertCount(1, $copies);
        // Fetched by FTP, as the page says, then given to the wizard.
        $downloaded = $this->tempDir . '/copie.zip';
        copy($copies[0], $downloaded);

        $_SESSION['setup_token_verified'] = true;
        $installed = $this->postToTheWizard('installDatabase', []);
        $this->assertFalse($installed['has_existing_tables'] ?? true, 'the emptied schema is taken over');
        $restored = $this->postToTheWizard('restorePortable', [
            'upload_id' => $this->assembleUpload($downloaded),
            'passphrase' => $notedPassword,
        ]);
        $this->assertTrue($restored['success'] ?? false, (string) ($restored['message'] ?? ''));

        $secrets = (new SecretManager(
            $storage . '/keys/master.key',
            $storage . '/config/secrets.enc'
        ))->readSecrets();
        $back = EncryptionService::fromEncodedKeys($secrets['encryption_key'], $secrets['blind_index_key']);
        $account = (new UserAccountRepository($pdo, $back))->findByEmail('chef@example.be');
        $this->assertNotNull($account, 'the old account no longer opens');
        $this->assertTrue($account->isSuperAdmin);
        $this->assertSame('Akela', $back->decrypt(
            (string) $pdo->query('SELECT first_name_encrypted FROM member_years')->fetchColumn(),
            'member_years.first_name'
        ));
        $this->emptyDatabase($pdo);
    }

    /**
     * @param array<string, string> $fields over the database's
     * @return array<string, mixed>
     */
    private function postToTheWizard(string $action, array $fields): array
    {
        $body = $fields + $this->targetCredentials() + ['_csrf_token' => $this->issueCsrfToken()];
        $request = new Request('POST', '/setup', [], $body, [], ['HTTP_HOST' => 'nouveau.example']);

        return (array) json_decode($this->controller()->{$action}($request, [])->getBody(), true);
    }

    /** What « Installer la base de données » does: the schema, and no data. */
    private function migrate(Connection $connection): void
    {
        (new MigrationRunner(
            $connection,
            new SchemaIntrospector($connection->getPdo()),
            new SchemaComparator(),
            new SqlParser()
        ))->migrate([dirname(__DIR__, 4) . '/schema/core.sql']);
    }

    /** Drops every table, foreign keys included. */
    private function emptyDatabase(\PDO $pdo): void
    {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ((new SchemaIntrospector($pdo))->getTables() as $table) {
            $pdo->exec('DROP TABLE IF EXISTS `' . $table . '`');
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    /**
     * The database fields of the wizard's form, pointing at the `TEST_DB_*`
     * server — the target the archive is restored into.
     *
     * @return array<string, string>
     */
    private function targetCredentials(): array
    {
        $credentials = self::productionEngineCredentials();

        return [
            'db_host' => $credentials['host'],
            'db_port' => (string) $credentials['port'],
            'db_name' => $credentials['dbName'],
            'db_user' => $credentials['user'],
            'db_password' => $credentials['password'],
        ];
    }

    /**
     * A real portable archive, from an install root that is not the target.
     *
     * @return array{zipPath: string, masterKey: string}
     */
    private function buildOriginArchive(Connection $connection, string $version = '0.0.1'): array
    {
        $originBase = $this->tempDir . '/origin';
        $masterKey = random_bytes(32);

        foreach ([
            'core/App.php' => '<?php // origin',
            'public/index.php' => '<?php // origin',
            'storage/uploads/tresorerie.pdf' => 'les comptes de l\'unite',
        ] as $relative => $content) {
            @mkdir(dirname($originBase . '/' . $relative), 0755, true);
            file_put_contents($originBase . '/' . $relative, $content);
        }
        @mkdir($originBase . '/storage/keys', 0700, true);
        file_put_contents($originBase . '/storage/keys/master.key', $masterKey);
        (new SecretManager(
            $originBase . '/storage/keys/master.key',
            $originBase . '/storage/config/secrets.enc'
        ))->writeSecrets([
            'db_host' => 'ancien-hebergeur.example',
            'db_name' => 'ancienne_base',
            'encryption_key' => self::ORIGIN_ENCRYPTION_KEY,
        ]);

        $service = new BackupService($connection, $originBase . '/storage', $originBase);
        if (!$service->supportsZipEncryption()) {
            $this->markTestSkipped('This PHP build has no AES zip encryption, which this feature refuses without.');
        }

        $this->seedSetting($connection->getPdo(), InstallationIdentityService::INSTALLATION_ID_SETTING, self::ORIGIN_ID);
        $this->seedSetting($connection->getPdo(), InstallationIdentityService::RESTORED_FROM_SETTING, '');

        $result = $service->createPortableBackup(self::PASSPHRASE, PortableHints::sample($version), self::ORIGIN_ID);
        $this->cleanupPaths[] = $result['dbDumpPath'];
        $this->cleanupPaths[] = $result['zipPath'];

        return ['zipPath' => $result['zipPath'], 'masterKey' => $masterKey];
    }

    /** Puts the archive through the same store the page uploads to. */
    private function assembleUpload(string $zipPath): string
    {
        $uploadId = bin2hex(random_bytes(16));
        $copy = $this->tempDir . '/chunk.bin';
        copy($zipPath, $copy);

        (new ChunkedUploadStore($this->installRoot . '/storage'))
            ->appendChunk($uploadId, session_id(), 0, $copy, true, 2 * 1024 * 1024 * 1024);

        return $uploadId;
    }

    private function issueCsrfToken(): string
    {
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;
        $_POST['_csrf_token'] = $token;

        return $token;
    }

    private function seedSetting(\PDO $pdo, string $key, string $value): void
    {
        $pdo->prepare('DELETE FROM settings WHERE setting_key = ?')->execute([$key]);
        $pdo->prepare(
            'INSERT INTO settings (setting_key, setting_value, setting_type, label, description) VALUES (?, ?, ?, ?, ?)'
        )->execute([$key, $value, 'text', $key, '']);
    }

    private function readSetting(\PDO $pdo, string $key): ?string
    {
        $statement = $pdo->prepare('SELECT setting_value FROM settings WHERE setting_key = ?');
        $statement->execute([$key]);
        $value = $statement->fetchColumn();

        return $value === false ? null : (string) $value;
    }

    /**
     * The `TEST_DB_*` database, with the core schema migrated into it. That
     * database rather than `productionEngine()`'s: it is the one the
     * wizard's form (`targetCredentials()`) sends the restore to.
     */
    private function realDbConnection(): Connection
    {
        $connection = self::productionEngineConnection();

        (new MigrationRunner(
            $connection,
            new SchemaIntrospector($connection->getPdo()),
            new SchemaComparator(),
            new SqlParser()
        ))->migrate([dirname(__DIR__, 4) . '/schema/core.sql']);

        return $connection;
    }

    /** The cheapest thing that makes SecretManager::isInitialized() true. */
    private function initialiseTheSite(): void
    {
        file_put_contents($this->installRoot . '/storage/keys/master.key', random_bytes(32));
        $this->secretManager->writeSecrets(['db_host' => 'localhost']);
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if ($item instanceof \SplFileInfo) {
                $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }
}
