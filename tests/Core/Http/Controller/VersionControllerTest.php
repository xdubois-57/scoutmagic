<?php

declare(strict_types=1);

namespace Tests\Core\Http\Controller;

use Core\Config\AppConfig;
use Core\Http\Controller\VersionController;
use Core\Http\FrontController;
use Core\Http\Request;
use Core\Http\Router;
use Core\Maintenance\VersionCommitThrottle;
use Core\Maintenance\VersionFile;
use Core\Security\EncryptionService;
use Core\Security\HumanCheck\HumanCheckRateLimitRepository;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

#[\PHPUnit\Framework\Attributes\Group('database')]
class VersionControllerTest extends TestCase
{
    private string $basePath;
    private string $storagePath;
    private \PDO $pdo;

    protected function setUp(): void
    {
        $this->basePath = sys_get_temp_dir() . '/version_controller_test_' . uniqid();
        mkdir($this->basePath);
        $this->storagePath = $this->basePath . '/storage';
        mkdir($this->storagePath);
        $this->pdo = DatabaseTestHelper::createTestDatabase();
    }

    protected function tearDown(): void
    {
        @unlink($this->basePath . '/VERSION');
        @rmdir($this->storagePath);
        @rmdir($this->basePath);
    }

    private function buildController(): VersionController
    {
        return new VersionController(
            new Environment(new ArrayLoader([])),
            $this->storagePath,
            new VersionCommitThrottle(
                new HumanCheckRateLimitRepository($this->pdo),
                new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
            )
        );
    }

    public function testReturnsStableVersionWithNoCommit(): void
    {
        VersionFile::write($this->basePath, '1.0.24');

        $response = $this->buildController()->index(new Request('GET', '/api/version', [], [], [], []), []);
        $data = json_decode($response->getBody(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/json', $response->getHeaders()['Content-Type']);
        $this->assertSame('1.0.24', $data['version']);
        $this->assertArrayNotHasKey('commit', $data);
    }

    public function testReturnsBareDevWithoutDisclosingTheCommitSha(): void
    {
        VersionFile::write($this->basePath, 'dev-abc1234');

        $response = $this->buildController()->index(new Request('GET', '/api/version', [], [], [], []), []);
        $data = json_decode($response->getBody(), true);

        $this->assertSame(200, $response->getStatusCode());
        // A dev build reports a bare "dev" — the exact commit sha is never
        // disclosed publicly (audit hardening).
        $this->assertSame('dev', $data['version']);
        $this->assertArrayNotHasKey('commit', $data);
        $this->assertStringNotContainsString('abc1234', $response->getBody());
    }

    // --- scripts/release.sh's own "has this dev build caught up?" check ---

    public function testDevBuildConfirmsAMatchingCommitWithoutEverEchoingItBack(): void
    {
        VersionFile::write($this->basePath, 'dev-abc1234');

        $response = $this->buildController()->index(
            new Request('GET', '/api/version', ['commit' => 'abc1234'], [], [], []),
            []
        );
        $data = json_decode($response->getBody(), true);

        $this->assertSame('dev', $data['version']);
        $this->assertTrue($data['matches']);
        $this->assertStringNotContainsString('abc1234', $response->getBody());
    }

    public function testDevBuildDeniesAGuessRatherThanRevealingTheRealCommit(): void
    {
        VersionFile::write($this->basePath, 'dev-abc1234');

        $response = $this->buildController()->index(
            new Request('GET', '/api/version', ['commit' => 'ffffff0'], [], [], []),
            []
        );
        $data = json_decode($response->getBody(), true);

        $this->assertFalse($data['matches']);
    }

    public function testCommitQueryParamIsIgnoredOnAStableRelease(): void
    {
        VersionFile::write($this->basePath, '1.0.24');

        $response = $this->buildController()->index(
            new Request('GET', '/api/version', ['commit' => 'abc1234'], [], [], []),
            []
        );
        $data = json_decode($response->getBody(), true);

        $this->assertSame('1.0.24', $data['version']);
        $this->assertArrayNotHasKey('matches', $data);
    }

    public function testMalformedCommitQueryParamIsIgnoredRatherThanErroring(): void
    {
        VersionFile::write($this->basePath, 'dev-abc1234');

        $response = $this->buildController()->index(
            new Request('GET', '/api/version', ['commit' => ['not' => 'a string']], [], [], []),
            []
        );
        $data = json_decode($response->getBody(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertArrayNotHasKey('matches', $data);
    }

    private function askFrom(string $address, string $commit): string
    {
        return $this->buildController()->index(
            new Request('GET', '/api/version', ['commit' => $commit], [], [], ['REMOTE_ADDR' => $address]),
            []
        )->getBody();
    }

    /**
     * The commits of `main` are public: trying them one after the other
     * must not say which one this site runs (issue #1919).
     */
    public function testPastTheHourlyLimitTheAnswerIsTheOneWithoutTheParameter(): void
    {
        VersionFile::write($this->basePath, 'dev-abc1234');
        for ($i = 1; $i < VersionCommitThrottle::MAX_PER_HOUR; $i++) {
            $this->assertStringContainsString('"matches":false', $this->askFrom('192.0.2.1', 'ffffff' . $i));
        }
        // Still exact on the last answer of the hour.
        $this->assertStringContainsString('"matches":true', $this->askFrom('192.0.2.1', 'abc1234'));

        $plain = $this->buildController()->index(new Request('GET', '/api/version', [], [], [], []), []);

        $this->assertSame($plain->getBody(), $this->askFrom('192.0.2.1', 'abc1234'));
        $this->assertStringContainsString('"matches":true', $this->askFrom('192.0.2.2', 'abc1234'));
    }

    public function testNothingIsCountedWhenNothingIsCompared(): void
    {
        VersionFile::write($this->basePath, '1.0.24');
        $this->askFrom('192.0.2.1', 'abc1234');
        VersionFile::write($this->basePath, 'dev-abc1234');
        $this->askFrom('192.0.2.1', 'pas un commit');

        $this->assertSame(
            0,
            (int) $this->pdo->query('SELECT COUNT(*) FROM human_check_rate_limits')->fetchColumn()
        );
    }

    // --- RBAC boundary ---

    private function buildFrontController(): FrontController
    {
        $router = new Router();
        $router->addRoute('GET', '/api/version', VersionController::class, 'index', 'public');

        $configFile = sys_get_temp_dir() . '/test_version_config_' . uniqid() . '.php';
        file_put_contents($configFile, "<?php\nreturn ['site_name' => 'Test', 'debug' => false];");
        $config = new AppConfig($configFile);

        $fc = new FrontController($router, new Environment(new ArrayLoader([])), $config);
        $fc->registerController(VersionController::class, $this->buildController());

        return $fc;
    }

    public function testPublicRoleIsAllowedThroughWithoutASession(): void
    {
        VersionFile::write($this->basePath, '1.0.24');

        $response = $this->buildFrontController()->handle(new Request('GET', '/api/version', [], [], [], []));

        $this->assertSame(200, $response->getStatusCode());
    }
}
