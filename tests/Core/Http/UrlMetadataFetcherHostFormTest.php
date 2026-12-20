<?php

declare(strict_types=1);

namespace Tests\Core\Http;

use Core\Http\UrlMetadataFetcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A host cURL reads differently from PHP never gets a connection (issue
 * #1900).
 *
 * cURL decodes the host of a URL (`%31%32%37.0.0.1` is `127.0.0.1` to it,
 * `%61.evil.test` is `a.evil.test`) and applies a `CURLOPT_CONNECT_TO` pin
 * only to a host it reads the same way PHP did. With the two readings apart
 * the pin matched nothing and cURL went wherever its own reading led: past
 * the address that had been validated. The fetcher here is the real one —
 * the real cURL, the real validation of the host — against two local
 * servers: `SlowHttpServer`, which a pinned connection reaches, and « the
 * internal one », a `php -S` on 127.0.0.1:80 that logs every request it
 * gets. Only the name resolution is replaced, as it must be offline, and it
 * is replaced by the worst case: every name is accepted as public and
 * pinned to the first server.
 *
 * Port 80 is the port a connection that is not pinned goes to, and binding
 * it takes privileges a runner may not have: the tests that need it skip.
 */
class UrlMetadataFetcherHostFormTest extends TestCase
{
    /** Decodes to 127.0.0.1 in cURL; a literal needs no DNS to be reached. */
    private const ESCAPED_LOOPBACK = '%31%32%37.0.0.1';

    private static ?SlowHttpServer $pinned = null;

    /** @var resource|null */
    private static $internalProcess = null;

    private static ?string $directory = null;

    private static ?string $log = null;

    public static function setUpBeforeClass(): void
    {
        self::$pinned = SlowHttpServer::start();
        self::startInternalServer();
    }

    public static function tearDownAfterClass(): void
    {
        self::$pinned?->stop();
        self::$pinned = null;
        if (is_resource(self::$internalProcess)) {
            proc_terminate(self::$internalProcess);
            proc_close(self::$internalProcess);
        }
        self::$internalProcess = null;
        if (self::$directory !== null) {
            @unlink(self::$directory . '/router.php');
            @unlink(self::$directory . '/requests.log');
            @rmdir(self::$directory);
        }
    }

    protected function setUp(): void
    {
        if (self::$internalProcess === null) {
            $this->markTestSkipped('Port 80 on 127.0.0.1 cannot be bound here.');
        }
        file_put_contents((string) self::$log, '');
    }

    /** @return array<string, array{string}> */
    public static function spellings(): array
    {
        return [
            'percent-escaped literal' => [self::ESCAPED_LOOPBACK],
            'percent-escaped name' => ['%61.evil.test'],
            'circled letter' => ['ⓐ.evil.test'],
            'ideographic full stop' => ['a。evil.test'],
        ];
    }

    #[DataProvider('spellings')]
    public function testASpellingCurlWouldDecodeIsNeverConnectedTo(string $host): void
    {
        $fetcher = $this->fetcher();

        $this->assertNull($fetcher->fetch('http://' . $host . '/'));
        $this->assertNull($fetcher->fetchImageBytes('http://' . $host . '/image.png'));
        $this->assertSame(0, $fetcher->transfers, 'refused before any transfer was made');
        $this->assertSame([], $this->internalRequests());
    }

    /**
     * The redirect target is the page's author's word, and the same check
     * stands on every hop: the first page is read, the second never is.
     */
    public function testARedirectToASpellingCurlWouldDecodeEndsTheChain(): void
    {
        $fetcher = $this->fetcher();

        // The target is encoded once more: the server must send the escape as it is.
        $target = rawurlencode('http://' . self::ESCAPED_LOOPBACK . '/admin');
        $result = $fetcher->fetch('http://pages.example/redirect?to=' . $target);

        $this->assertNull($result);
        $this->assertSame(1, $fetcher->transfers, 'only the first hop was fetched');
        $this->assertSame([], $this->internalRequests());
    }

    /** A page is still read as before, through the pinned address. */
    public function testAnOrdinaryPageIsStillReadThroughThePinnedAddress(): void
    {
        $metadata = $this->fetcher()->fetch('http://pages.example/page');

        $this->assertNotNull($metadata);
        $this->assertSame('pages.example', $metadata->ogTitle);
        $this->assertSame([], $this->internalRequests());
    }

    /**
     * **The belt.** Past the check on the host, were a spelling to get
     * through, the answer is dropped unless cURL connected to the address
     * that was validated. Shown here by going round the check: the host
     * reaches performRawRequest() directly, pinned to an address nothing
     * listens on while cURL, which does not match the pin to the host it
     * decoded, connects to 127.0.0.1:80 — and what that server answers is
     * not returned.
     */
    public function testAnAnswerFromAnAddressOtherThanTheValidatedOneIsDropped(): void
    {
        $result = $this->fetcher()->rawRequest(
            'http',
            self::ESCAPED_LOOPBACK,
            '192.88.99.1',
            '/admin',
            65536,
            2.0
        );

        $this->assertSame(['status' => null, 'headers' => [], 'body' => null], $result);
        $this->assertNotSame(
            [],
            $this->internalRequests(),
            'cURL did go to the internal server — the pin was ignored — and nothing of its answer survives'
        );
    }

    /** And the same request, pinned to the address cURL does connect to, is answered. */
    public function testTheSameRequestPinnedToTheAddressItReachesIsAnswered(): void
    {
        $result = $this->fetcher()->rawRequest('http', 'internal.example', '127.0.0.1', '/page', 65536, 2.0, 80);

        $this->assertSame(200, $result['status']);
        $this->assertStringContainsString('INTERNAL', (string) $result['body']);
    }

    /** @return list<string> the lines the internal server logged */
    private function internalRequests(): array
    {
        $lines = file((string) self::$log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        return $lines === false ? [] : $lines;
    }

    private function fetcher(): object
    {
        $pinned = self::$pinned;
        $this->assertNotNull($pinned);

        return new class ($pinned->port) extends UrlMetadataFetcher {
            public int $transfers = 0;

            public function __construct(private int $port, private int $overridePort = 0)
            {
            }

            /** The worst case: every name is accepted as public, and pinned to the first server. */
            protected function resolveValidatedIp(string $host): ?string
            {
                unset($host);

                return '127.0.0.1';
            }

            protected function connectPort(int $defaultPort): int
            {
                return $this->overridePort !== 0 ? $this->overridePort : $this->port;
            }

            protected function pageBudgetSeconds(): float
            {
                return 2.0;
            }

            protected function performRawRequest(
                string $scheme,
                string $host,
                string $ip,
                string $pathAndQuery,
                int $maxBytes,
                float $timeoutSeconds
            ): array {
                $this->transfers++;

                return parent::performRawRequest($scheme, $host, $ip, $pathAndQuery, $maxBytes, $timeoutSeconds);
            }

            /** performRawRequest() with no validation in front of it, optionally on another port. */
            public function rawRequest(
                string $scheme,
                string $host,
                string $ip,
                string $pathAndQuery,
                int $maxBytes,
                float $timeoutSeconds,
                int $port = 0
            ): array {
                $this->overridePort = $port;

                return parent::performRawRequest($scheme, $host, $ip, $pathAndQuery, $maxBytes, $timeoutSeconds);
            }
        };
    }

    /**
     * A `php -S` on 127.0.0.1:80 that logs every request, started once.
     * Left null when the port cannot be bound.
     */
    private static function startInternalServer(): void
    {
        $directory = sys_get_temp_dir() . '/scoutmagic-internal-' . bin2hex(random_bytes(6));
        if (!mkdir($directory, 0700) && !is_dir($directory)) {
            return;
        }
        self::$directory = $directory;
        self::$log = $directory . '/requests.log';
        file_put_contents(self::$log, '');
        file_put_contents(
            $directory . '/router.php',
            '<?php file_put_contents(' . var_export(self::$log, true)
            . ', ($_SERVER[\'REQUEST_METHOD\'] ?? \'GET\') . " " . ($_SERVER[\'REQUEST_URI\'] ?? \'/\') . " "'
            . ' . ($_SERVER[\'HTTP_HOST\'] ?? \'\') . "\n", FILE_APPEND);'
            . ' header(\'Content-Type: text/html\');'
            . ' echo \'<html><head><title>INTERNAL</title></head><body>INTERNAL</body></html>\';'
        );

        $process = proc_open(
            [PHP_BINARY, '-n', '-S', '127.0.0.1:80', $directory . '/router.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']],
            $pipes
        );
        if (!is_resource($process)) {
            return;
        }

        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline) {
            $socket = @fsockopen('127.0.0.1', 80, $errno, $errstr, 0.2);
            if (is_resource($socket)) {
                fclose($socket);
                // The probe is a request too; start the tests from nothing.
                usleep(100_000);
                file_put_contents(self::$log, '');
                self::$internalProcess = $process;

                return;
            }
            if (!proc_get_status($process)['running']) {
                break;
            }
            usleep(100_000);
        }

        proc_terminate($process);
        proc_close($process);
    }
}
