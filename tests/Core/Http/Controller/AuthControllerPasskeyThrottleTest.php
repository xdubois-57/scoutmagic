<?php

declare(strict_types=1);

namespace Tests\Core\Http\Controller;

use Core\Http\Controller\AuthController;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Security\AuthService;
use Core\Security\EncryptionService;
use Core\Security\HumanCheck\HumanCheckRateLimitRepository;
use Core\Security\LoginRequestThrottleJournal;
use Core\Security\LoginRequestThrottleRepository;
use Core\Security\PasskeyVerifyThrottle;
use Core\Security\UserAccountRepository;
use Core\Security\WebAuthnCredentialRepository;
use Core\Security\WebAuthnService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\RequestWithInput;
use Tests\SessionGenerationFixture;
use Twig\Environment;

/**
 * A flood of invalid requests on the passkey verification route grows the
 * journal by a bounded number of lines per hour (issue #1610).
 *
 * Since issue #1458 every rejected assertion writes a
 * `passkey_assertion_rejected` line; the route had no limit, so a script
 * posting unreadable bodies in a loop wrote a line per request.
 */
#[Group('database')]
class AuthControllerPasskeyThrottleTest extends TestCase
{
    private const SOURCE = '203.0.113.7';

    private AuthController $controller;
    private \PDO $pdo;

    protected function setUp(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            ini_set('session.use_cookies', '0');
            ini_set('session.cache_limiter', '');
            session_start();
        }
        $_SESSION = [];

        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $encryption = new EncryptionService(random_bytes(32), random_bytes(32));
        $journal = new JournalService(new JournalRepository($this->pdo));

        $webAuthnService = new WebAuthnService(
            new WebAuthnCredentialRepository($this->pdo),
            new UserAccountRepository($this->pdo, $encryption),
            'localhost',
            'Test Scout',
            'https://localhost'
        );
        $webAuthnService->setJournalService($journal);

        $twig = $this->createStub(Environment::class);
        $twig->method('render')->willReturn('<html></html>');

        $this->controller = new AuthController(
            $twig,
            $this->createStub(AuthService::class),
            SessionGenerationFixture::forPdo($this->pdo)
        );
        $this->controller->setWebAuthnService($webAuthnService);
        $this->controller->setPasskeyThrottle(new PasskeyVerifyThrottle(
            new HumanCheckRateLimitRepository($this->pdo),
            $encryption,
            new LoginRequestThrottleJournal(new LoginRequestThrottleRepository($this->pdo)),
            $journal
        ));
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    /** The ticket's « terminé » : a flood adds a bounded number of lines, a real rejection stays journaled. */
    public function testAFloodOfUnreadableBodiesWritesABoundedNumberOfLines(): void
    {
        $statuses = [];
        for ($request = 0; $request < PasskeyVerifyThrottle::MAX_PER_IP_PER_HOUR + 20; $request++) {
            $statuses[] = $this->controller->passkeyVerify($this->post('not json{', self::SOURCE), [])
                ->getStatusCode();
        }

        $this->assertSame(
            array_fill(0, PasskeyVerifyThrottle::MAX_PER_IP_PER_HOUR, 400),
            array_slice($statuses, 0, PasskeyVerifyThrottle::MAX_PER_IP_PER_HOUR),
            'within the ceiling: the usual « requête invalide »'
        );
        $this->assertSame(array_fill(0, 20, 429), array_slice($statuses, PasskeyVerifyThrottle::MAX_PER_IP_PER_HOUR));
        $this->assertSame(
            PasskeyVerifyThrottle::MAX_PER_IP_PER_HOUR,
            $this->journalCount('passkey_assertion_rejected'),
            'the refused requests never reach the service, so they write no rejection line'
        );
        $this->assertSame(1, $this->journalCount('login_request_throttled'), 'and the refusal is told once');
    }

    public function testARefusedRequestIsAnsweredInFrenchWithA429(): void
    {
        for ($request = 0; $request < PasskeyVerifyThrottle::MAX_PER_IP_PER_HOUR; $request++) {
            $this->controller->passkeyVerify($this->post('not json{', self::SOURCE), []);
        }

        $response = $this->controller->passkeyVerify($this->post('not json{', self::SOURCE), []);

        $this->assertSame(429, $response->getStatusCode());
        $this->assertSame(
            ['success' => false, 'error' => 'Trop de tentatives de connexion. Veuillez réessayer plus tard.'],
            json_decode($response->getBody(), true)
        );
    }

    /** Asked before the body is read: a body that is not even JSON is refused all the same. */
    public function testTheCeilingIsAskedBeforeTheBodyIsRead(): void
    {
        for ($request = 0; $request < PasskeyVerifyThrottle::MAX_PER_IP_PER_HOUR; $request++) {
            $this->controller->passkeyVerify($this->post('', self::SOURCE), []);
        }

        $this->assertSame(429, $this->controller->passkeyVerify($this->post('', self::SOURCE), [])->getStatusCode());
    }

    public function testAnotherSourceStillSignsIn(): void
    {
        for ($request = 0; $request < PasskeyVerifyThrottle::MAX_PER_IP_PER_HOUR + 5; $request++) {
            $this->controller->passkeyVerify($this->post('not json{', self::SOURCE), []);
        }

        $response = $this->controller->passkeyVerify($this->post('not json{', '198.51.100.9'), []);

        $this->assertSame(400, $response->getStatusCode(), 'its own request is read and answered as ever');
    }

    /** A controller assembled without the throttle (a degraded wiring) answers as it always did. */
    public function testWithoutAThrottleNothingIsRefused(): void
    {
        $controller = new AuthController(
            $this->createStub(Environment::class),
            $this->createStub(AuthService::class),
            SessionGenerationFixture::forPdo($this->pdo)
        );
        $webAuthn = new WebAuthnService(
            new WebAuthnCredentialRepository($this->pdo),
            new UserAccountRepository($this->pdo, new EncryptionService(random_bytes(32), random_bytes(32))),
            'localhost',
            'Test Scout',
            'https://localhost'
        );
        $controller->setWebAuthnService($webAuthn);

        for ($request = 0; $request < PasskeyVerifyThrottle::MAX_PER_IP_PER_HOUR + 5; $request++) {
            $response = $controller->passkeyVerify($this->post('not json{', self::SOURCE), []);
            $this->assertSame(400, $response->getStatusCode());
        }
    }

    private function post(string $rawBody, string $source): RequestWithInput
    {
        return new RequestWithInput(
            'POST',
            '/login/passkey/verify',
            [],
            [],
            [],
            ['REMOTE_ADDR' => $source],
            $rawBody
        );
    }

    private function journalCount(string $type): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM event_log WHERE event_type = ?');
        $statement->execute([$type]);

        return (int) $statement->fetchColumn();
    }
}
