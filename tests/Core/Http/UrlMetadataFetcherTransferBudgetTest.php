<?php

declare(strict_types=1);

namespace Tests\Core\Http;

use Core\Http\UrlMetadataFetcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The budget bounds the whole transfer, not each read (issue #1529).
 *
 * Every test here goes through the REAL performRawRequest() — the cURL
 * transfer itself — against Tests\Core\Http\SlowHttpServer on 127.0.0.1.
 * The fetcher under test changes three things only: the name resolves to
 * that address (resolveValidatedIp()), the connection goes to the
 * server's unprivileged port instead of 80 (connectPort()), and the
 * budgets are a second or so rather than 8 and 15, so the suite does not
 * wait for them. The URL, its validation, the Host header and the pinning
 * are the production ones: `pages.example` resolves nowhere, so a page
 * that answers at all was reached through the pinned address.
 *
 * Each slow case asserts both bounds: under the budget plus one second,
 * which is the issue's acceptance criterion, and above most of the budget,
 * which proves the server really held the call — a refused connection
 * returning null at once would otherwise pass for a deadline honoured.
 */
class UrlMetadataFetcherTransferBudgetTest extends TestCase
{
    private const PAGE_BUDGET = 1.0;
    private const CALENDAR_BUDGET = 1.5;

    private static ?SlowHttpServer $server = null;

    public static function setUpBeforeClass(): void
    {
        self::$server = SlowHttpServer::start();
    }

    public static function tearDownAfterClass(): void
    {
        self::$server?->stop();
        self::$server = null;
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: float}>
     */
    public static function slowAnswers(): array
    {
        return [
            'fetch(), a body sent one byte at a time' => ['fetch', '/drip-body', self::PAGE_BUDGET],
            'fetch(), headers sent one byte at a time' => ['fetch', '/drip-headers', self::PAGE_BUDGET],
            'fetchImageBytes(), a body sent one byte at a time' => [
                'fetchImageBytes', '/drip-body?type=image/png', self::PAGE_BUDGET,
            ],
            'fetchImageBytes(), headers sent one byte at a time' => [
                'fetchImageBytes', '/drip-headers', self::PAGE_BUDGET,
            ],
            'fetchCalendar(), a body sent one byte at a time' => [
                'fetchCalendar', '/drip-body?type=text/calendar', self::CALENDAR_BUDGET,
            ],
            'fetchCalendar(), headers sent one byte at a time' => [
                'fetchCalendar', '/drip-headers', self::CALENDAR_BUDGET,
            ],
        ];
    }

    #[DataProvider('slowAnswers')]
    public function testASlowServerIsLeftWithinTheBudget(string $method, string $path, float $budget): void
    {
        $fetcher = $this->fetcher();

        $started = microtime(true);
        $result = $fetcher->{$method}('http://pages.example' . $path);
        $elapsed = microtime(true) - $started;

        $this->assertNull($result, 'A transfer the deadline cut short is a failure, never a truncated success.');
        $this->assertLessThan($budget + 1.0, $elapsed, 'The call must return within its budget, body included.');
        $this->assertGreaterThan(
            $budget * 0.8,
            $elapsed,
            'Returning long before the budget means the server was never reached, which proves nothing.'
        );
    }

    /**
     * A normal page is read as before, and through the pinned address:
     * the name in the URL resolves nowhere, and it is still the name the
     * server received as the Host header.
     */
    public function testANormalPageIsReadThroughThePinnedAddressUnderItsOwnName(): void
    {
        $metadata = $this->fetcher()->fetch('http://pages.example/page');

        $this->assertNotNull($metadata);
        $this->assertSame('pages.example', $metadata->ogTitle);
        $this->assertSame('Page', $metadata->htmlTitle);
    }

    public function testARealRedirectIsFollowedByTheFetcherItself(): void
    {
        $metadata = $this->fetcher()->fetch('http://pages.example/redirect');

        $this->assertNotNull($metadata);
        $this->assertSame('pages.example', $metadata->ogTitle);
    }

    /**
     * Past the 2 MiB cap the first bytes are kept and the transfer is
     * stopped — the page's tags are at the top, so the page still reads.
     */
    public function testAPageLargerThanTheCapIsReadFromItsFirstBytes(): void
    {
        $metadata = $this->fetcher()->fetch('http://pages.example/large');

        $this->assertNotNull($metadata);
        $this->assertSame('Grande page', $metadata->ogTitle);
    }

    /**
     * A name that takes longer to resolve than the whole budget, on the
     * second hop of a chain: the time it took is spent, so the call gives
     * up before connecting instead of granting the transfer what was left
     * before the lookup (review of #1577).
     */
    public function testALookupLongerThanTheBudgetEndsTheCallBeforeConnecting(): void
    {
        $fetcher = $this->slowLookupFetcher(self::PAGE_BUDGET + 0.3);

        $started = microtime(true);
        $result = $fetcher->fetch('http://pages.example/redirect?to=http://slow-dns.example/drip-body');
        $elapsed = microtime(true) - $started;

        $this->assertNull($result);
        $this->assertSame(
            ['pages.example'],
            $fetcher->connectedTo,
            'Nothing is connected to once the budget is spent.'
        );
        $this->assertLessThan(self::PAGE_BUDGET + 1.0, $elapsed, 'The lookup must not add a whole transfer.');
    }

    /**
     * A lookup that takes part of the budget leaves the transfer only the
     * rest of it: the dripping body is cut at the call's deadline, not at
     * the lookup's end plus what remained before it.
     */
    public function testASlowLookupIsCountedInTheTransferBudget(): void
    {
        $lookup = self::PAGE_BUDGET * 0.6;
        $fetcher = $this->slowLookupFetcher($lookup);

        $started = microtime(true);
        $result = $fetcher->fetch('http://pages.example/redirect?to=http://slow-dns.example/drip-body');
        $elapsed = microtime(true) - $started;

        $this->assertNull($result);
        $this->assertSame(['pages.example', 'slow-dns.example'], $fetcher->connectedTo);
        $this->assertCount(2, $fetcher->budgets);
        $this->assertLessThanOrEqual(
            self::PAGE_BUDGET - $lookup,
            $fetcher->budgets[1],
            'The second transfer gets what is left after its lookup.'
        );
        $this->assertLessThan(self::PAGE_BUDGET + 1.0, $elapsed);
    }

    /**
     * The usual fetcher, plus a second name, `slow-dns.example`, whose
     * lookup sleeps $lookupSeconds before resolving to the same server;
     * it records every host connected to and the budget each transfer got.
     */
    private function slowLookupFetcher(float $lookupSeconds): UrlMetadataFetcher
    {
        $server = self::$server;
        $this->assertNotNull($server);

        return new class ($server->port, self::PAGE_BUDGET, $lookupSeconds) extends UrlMetadataFetcher {
            /** @var list<string> */
            public array $connectedTo = [];
            /** @var list<float> */
            public array $budgets = [];

            public function __construct(
                private int $port,
                private float $pageBudget,
                private float $lookupSeconds
            ) {
            }

            protected function resolveValidatedIp(string $host): ?string
            {
                if ($host === 'slow-dns.example') {
                    usleep((int) ($this->lookupSeconds * 1_000_000));
                    return '127.0.0.1';
                }
                return $host === 'pages.example' ? '127.0.0.1' : null;
            }

            protected function performRawRequest(
                string $scheme,
                string $host,
                string $ip,
                string $pathAndQuery,
                int $maxBytes,
                float $timeoutSeconds
            ): array {
                $this->connectedTo[] = $host;
                $this->budgets[] = $timeoutSeconds;
                return parent::performRawRequest($scheme, $host, $ip, $pathAndQuery, $maxBytes, $timeoutSeconds);
            }

            protected function connectPort(int $defaultPort): int
            {
                return $this->port;
            }

            protected function pageBudgetSeconds(): float
            {
                return $this->pageBudget;
            }
        };
    }

    private function fetcher(): UrlMetadataFetcher
    {
        $server = self::$server;
        $this->assertNotNull($server);
        $port = $server->port;

        return new class ($port, self::PAGE_BUDGET, self::CALENDAR_BUDGET) extends UrlMetadataFetcher {
            public function __construct(
                private int $port,
                private float $pageBudget,
                private float $calendarBudget
            ) {
            }

            protected function resolveValidatedIp(string $host): ?string
            {
                return $host === 'pages.example' ? '127.0.0.1' : null;
            }

            protected function connectPort(int $defaultPort): int
            {
                return $this->port;
            }

            protected function pageBudgetSeconds(): float
            {
                return $this->pageBudget;
            }

            protected function calendarBudgetSeconds(): float
            {
                return $this->calendarBudget;
            }
        };
    }
}
