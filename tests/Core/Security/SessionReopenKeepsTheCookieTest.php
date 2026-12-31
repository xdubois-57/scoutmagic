<?php

declare(strict_types=1);

namespace Tests\Core\Security;

use Core\Security\SessionManager;
use PHPUnit\Framework\TestCase;

/**
 * Issue #2261: reopening the session later in the same request (any write
 * after public/index.php's early close) made PHP send the cookie again with
 * the 30-day lifetime, which replaced the installed application's 90-day
 * extension sent earlier in that request. Headers exist only under a web
 * SAPI, so this runs a fixture under PHP's built-in server.
 */
final class SessionReopenKeepsTheCookieTest extends TestCase
{
    /** @var resource|null */
    private $server = null;

    private int $port = 0;

    protected function setUp(): void
    {
        $this->port = random_int(20000, 40000);
        $this->server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $this->port, '-t', __DIR__ . '/fixtures'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']],
            $pipes
        );
        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline) {
            $socket = @fsockopen('127.0.0.1', $this->port, $errno, $errstr, 0.2);
            if (is_resource($socket)) {
                fclose($socket);

                return;
            }
            usleep(50_000);
        }
        $this->markTestSkipped('The built-in server did not start.');
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
    }

    public function testAReopenKeepsTheExtendedCookieAsTheLastWord(): void
    {
        $id = $this->sessionIdFrom($this->cookies('', ''));

        $cookies = $this->cookies('extend=1&reopen=1', $id);

        $this->assertNotSame([], $cookies);
        $this->assertSame(SessionManager::INSTALLED_APP_IDLE_LIFETIME_SECONDS, $this->maxAge(end($cookies)));
    }

    public function testAReopenAloneSendsNoCookieTheBrowserAlreadyHolds(): void
    {
        $id = $this->sessionIdFrom($this->cookies('', ''));

        $this->assertSame([], $this->cookies('reopen=1', $id));
    }

    public function testAFirstVisitStillReceivesItsCookieAfterAReopen(): void
    {
        $cookies = $this->cookies('reopen=1', '');

        $this->assertCount(1, $cookies);
        $this->assertSame(SessionManager::COOKIE_LIFETIME_SECONDS, $this->maxAge($cookies[0]));
    }

    /** @return list<string> the session cookie's Set-Cookie headers, in order */
    private function cookies(string $query, string $sessionId): array
    {
        $socket = fsockopen('127.0.0.1', $this->port, $errno, $errstr, 5);
        $this->assertIsResource($socket);
        $request = "GET /session_reopen.php?$query HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n";
        if ($sessionId !== '') {
            $request .= 'Cookie: SM_SESSION=' . $sessionId . "\r\n";
        }
        fwrite($socket, $request . "\r\n");
        $response = (string) stream_get_contents($socket);
        fclose($socket);
        $head = explode("\r\n\r\n", $response, 2)[0];

        return array_values(preg_grep('/^Set-Cookie: SM_SESSION=/i', explode("\r\n", $head)) ?: []);
    }

    /** @param list<string> $cookies */
    private function sessionIdFrom(array $cookies): string
    {
        $this->assertNotSame([], $cookies);
        $this->assertSame(1, preg_match('/SM_SESSION=([^;]+)/', $cookies[0], $match));

        return $match[1];
    }

    private function maxAge(string|false $cookie): int
    {
        $this->assertIsString($cookie);
        $this->assertSame(1, preg_match('/Max-Age=(\d+)/i', $cookie, $match));

        return (int) $match[1];
    }
}
