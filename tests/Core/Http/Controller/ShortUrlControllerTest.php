<?php

declare(strict_types=1);

namespace Tests\Core\Http\Controller;

use Core\Http\Controller\ShortUrlController;
use Core\Http\Request;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Security\EncryptionService;
use Core\Security\HumanCheck\HumanCheckRateLimitRepository;
use Core\Security\LoginRequestThrottleJournal;
use Core\Security\LoginRequestThrottleRepository;
use Core\Url\ShortUrlFailureThrottle;
use Core\Url\ShortUrlRepository;
use Core\Url\ShortUrlService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

#[\PHPUnit\Framework\Attributes\Group('database')]
class ShortUrlControllerTest extends TestCase
{
    private const SOURCE = '203.0.113.7';

    private \PDO $pdo;
    private ShortUrlController $controller;
    private EncryptionService $encryption;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $service = new ShortUrlService(new ShortUrlRepository($this->pdo, $this->encryption));
        $this->controller = new ShortUrlController(
            new Environment(new ArrayLoader([])),
            $service,
            new ShortUrlFailureThrottle(
                new HumanCheckRateLimitRepository($this->pdo),
                $this->encryption,
                new LoginRequestThrottleJournal(new LoginRequestThrottleRepository($this->pdo)),
                new JournalService(new JournalRepository($this->pdo))
            )
        );

        $stmt = $this->pdo->prepare('INSERT INTO short_urls (code, target_url_encrypted) VALUES (?, ?)');
        $stmt->execute(['abc123', $this->encryption->encrypt('/news/7', 'short_urls.target_url')]);
    }

    public function testResolveRedirectsToTheStoredTargetUrl(): void
    {
        $response = $this->resolve('abc123');

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/news/7', $response->getHeaders()['Location']);
    }

    public function testResolveReturns404ForUnknownCode(): void
    {
        $this->assertSame(404, $this->resolve('zzzzzz')->getStatusCode());
    }

    /**
     * Issue #1586: SECURITY.md says trying a short code means going through
     * a site that limits and journals it. Past the ceiling of unknown codes,
     * the source is refused, and a valid code too — « this one exists » is
     * the answer an enumeration is after.
     */
    public function testUnknownCodesPastTheCeilingAreRefusedAndAValidCodeWithThem(): void
    {
        $this->exhaust(self::SOURCE);

        $this->assertSame(429, $this->resolve('yyyyyy')->getStatusCode());
        $refused = $this->resolve('abc123');
        $this->assertSame(429, $refused->getStatusCode());
        $this->assertArrayNotHasKey('Location', $refused->getHeaders());
        $this->assertSame('3600', $refused->getHeaders()['Retry-After']);
        $this->assertSame('Trop de demandes. Veuillez réessayer dans une heure.', $refused->getBody());
    }

    /** Good links do not spend the allowance: a scout hall shares one address. */
    public function testAValidCodeStillWorksAfterManyGoodLinksAndAFewMistakes(): void
    {
        for ($i = 0; $i < ShortUrlFailureThrottle::MAX_FAILURES_PER_HOUR * 2; $i++) {
            $this->assertSame(302, $this->resolve('abc123')->getStatusCode());
        }
        for ($i = 0; $i < ShortUrlFailureThrottle::MAX_FAILURES_PER_HOUR - 1; $i++) {
            $this->resolve('zz' . $i);
        }

        $this->assertSame(302, $this->resolve('abc123')->getStatusCode());
    }

    public function testAnotherSourceIsNotHeldToIt(): void
    {
        $this->exhaust(self::SOURCE);

        $this->assertSame(302, $this->resolve('abc123', '198.51.100.9')->getStatusCode());
    }

    /**
     * One journal line per source and hour, never one per request. Its text
     * names no address: the `ip_address` column is the journal's own, as on
     * every line (SECURITY.md § 11).
     */
    public function testTheRefusalIsJournaledOnceAnHour(): void
    {
        $this->exhaust(self::SOURCE);
        for ($i = 0; $i < 5; $i++) {
            $this->resolve('xxxxx' . $i);
        }

        $rows = $this->pdo->query(
            "SELECT description, context, ip_address FROM event_log WHERE event_type = 'login_request_throttled'"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $rows);
        $this->assertStringContainsString('Liens courts refusés', (string) $rows[0]['description']);
        $this->assertStringContainsString('short_url', (string) $rows[0]['context']);
        $this->assertStringNotContainsString(self::SOURCE, (string) $rows[0]['description']);
        $this->assertStringNotContainsString(self::SOURCE, (string) $rows[0]['context']);
    }

    private function exhaust(string $source): void
    {
        for ($i = 0; $i < ShortUrlFailureThrottle::MAX_FAILURES_PER_HOUR; $i++) {
            $this->assertSame(404, $this->resolve('miss' . $i, $source)->getStatusCode());
        }
    }

    private function resolve(string $code, string $source = self::SOURCE): \Core\Http\Response
    {
        return $this->controller->resolve(
            new Request('GET', '/s/' . $code, [], [], [], ['REMOTE_ADDR' => $source]),
            ['code' => $code]
        );
    }
}
