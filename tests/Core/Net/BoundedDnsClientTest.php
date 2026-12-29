<?php

declare(strict_types=1);

namespace Tests\Core\Net;

use Core\Net\BoundedDnsClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * One DNS question with a deadline that holds, against a server of ours on
 * 127.0.0.1 (`tests/fixtures/dns-server.php`): no name leaves the machine.
 */
final class BoundedDnsClientTest extends TestCase
{
    /** @var resource|null */
    private static $server = null;

    /** @var array<int, resource> */
    private static array $pipes = [];

    private static string $address = '';

    public static function setUpBeforeClass(): void
    {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/fixtures/dns-server.php'],
            [['pipe', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']],
            self::$pipes
        );
        self::assertIsResource($process);
        self::$server = $process;
        $port = trim((string) fgets(self::$pipes[1]));
        // Without a port every question fails, and the cases expecting
        // « no answer » would pass for the wrong reason.
        self::assertTrue(ctype_digit($port), 'The fake DNS server gave no port: it could not open its sockets.');
        self::$address = '127.0.0.1:' . $port;
    }

    public static function tearDownAfterClass(): void
    {
        // Its standard input closing is what ends the server.
        array_map('fclose', self::$pipes);
        if (self::$server !== null) {
            proc_close(self::$server);
        }
        self::$server = null;
        self::$pipes = [];
    }

    /**
     * @param array<int, array<string, mixed>>|false $expected
     */
    #[DataProvider('answers')]
    public function testAnAnswerIsReadAsPhpWouldGiveIt(string $host, int $type, array|false $expected): void
    {
        $this->assertSame($expected, $this->ask($host, $type));
    }

    /** @return iterable<string, array{string, int, array<int, array<string, mixed>>|false}> */
    public static function answers(): iterable
    {
        yield 'an address, its alias left out' => [
            'address.example.be', DNS_A, [['type' => 'A', 'ip' => '192.0.2.10', 'ttl' => 300]],
        ];
        yield 'an IPv6 address' => [
            'address6.example.be', DNS_AAAA, [['type' => 'AAAA', 'ipv6' => '2001:db8::1', 'ttl' => 300]],
        ];
        yield 'an alias' => [
            'alias.example.be', DNS_CNAME, [['type' => 'CNAME', 'target' => 'www.example.be', 'ttl' => 300]],
        ];
        yield 'mail servers, one of them the « no mail here » root' => [
            'mail.example.be', DNS_MX, [
                ['type' => 'MX', 'pri' => 10, 'target' => 'mx.example.be', 'ttl' => 300],
                ['type' => 'MX', 'pri' => 0, 'target' => '.', 'ttl' => 300],
            ],
        ];
        yield 'name servers' => [
            'servers.example.be', DNS_NS, [['type' => 'NS', 'target' => 'ns1.example.be', 'ttl' => 300]],
        ];
        yield 'the authority, its serial unsigned' => [
            'authority.example.be', DNS_SOA, [[
                'type' => 'SOA',
                'mname' => 'ns.example.be',
                'rname' => 'admin.example.be',
                'serial' => 4000000000,
                'ttl' => 300,
            ]],
        ];
        yield 'a text that tries to forge a line of the report' => [
            'forged.example.be', DNS_TXT,
            [['type' => 'TXT', 'txt' => 'ok\010--- MX ---\010\255', 'ttl' => 300]],
        ];
        yield 'an answer too big for a datagram, read over TCP' => [
            'big.example.be', DNS_TXT, [['type' => 'TXT', 'txt' => str_repeat('k', 3000), 'ttl' => 300]],
        ];
        yield 'a reverse name' => [
            '10.2.0.192.in-addr.arpa', DNS_PTR, [['type' => 'PTR', 'target' => 'mail.example.be', 'ttl' => 300]],
        ];
        yield 'nothing of this type' => ['empty.example.be', DNS_MX, []];
        yield 'a name that does not exist' => ['missing.example.be', DNS_A, []];
        yield 'a server that failed' => ['broken.example.be', DNS_A, false];
        yield 'an answer with another id' => ['spoofed.example.be', DNS_A, false];
        yield 'an answer to another question' => ['other.example.be', DNS_A, false];
        yield 'a name pointing at itself' => ['pointer.example.be', DNS_CNAME, false];
        yield 'names that go through thousands of pointers' => ['chained.example.be', DNS_A, false];
        yield 'a record cut short' => ['short.example.be', DNS_A, false];
        yield 'an authority without its timers' => ['halfauthority.example.be', DNS_SOA, false];
        yield 'an answer still cut short over TCP' => ['cut.example.be', DNS_TXT, false];
        yield 'a text longer than its record' => ['overrun.example.be', DNS_TXT, false];
    }

    /**
     * Issue #2040: whoever names the zone chooses whether it answers — by
     * datagram, or once the answer has moved to TCP, where
     * `dns_get_record()` waits without limit.
     */
    #[DataProvider('silences')]
    public function testTheDeadlineHoldsWhenNobodyAnswers(string $host): void
    {
        $started = microtime(true);

        $this->assertFalse($this->ask($host, DNS_TXT, 0.3));
        $this->assertLessThan(1.5, microtime(true) - $started);
    }

    /** @return iterable<string, array{string}> */
    public static function silences(): iterable
    {
        yield 'no datagram back' => ['silent.example.be'];
        yield 'a TCP answer that stops after one byte' => ['stalled.example.be'];
    }

    /** The answer came in time; it is the reading of it that is long. */
    public function testTheDeadlineHoldsWhileTheAnswerIsRead(): void
    {
        $this->assertFalse($this->ask('labelled.example.be', DNS_A, 0.15));
    }

    public function testTheNextServerIsAskedWhenOneFails(): void
    {
        // Port 9 of the local machine: nobody there.
        $client = new BoundedDnsClient(['127.0.0.1:9', self::$address]);

        $this->assertCount(1, (array) $client->query('address.example.be', DNS_A, microtime(true) + 5));
    }

    public function testNothingIsAskedAboutANameThatIsNotOne(): void
    {
        $this->assertFalse($this->ask("address.example.be\r\n", DNS_A));
        $this->assertFalse($this->ask('address.example.be', DNS_ANY));
    }

    public function testTheResolversAreTheOnesTheHostIsConfiguredWith(): void
    {
        $this->assertSame(
            ['192.0.2.1:53', '[2001:db8::53]:53', '192.0.2.2:53'],
            BoundedDnsClient::nameserversIn(
                "# nameserver 198.51.100.1\nsearch example.be\nnameserver 192.0.2.1\nnameserver not-an-address\n"
                . "  nameserver\t2001:db8::53\nnameserver 192.0.2.2 # office\nnameserver 192.0.2.3\n"
            )
        );
        // The C library's own default: never a public resolver.
        $this->assertSame(['127.0.0.1:53'], BoundedDnsClient::nameserversIn(''));
    }

    /** @return array<int, array<string, mixed>>|false */
    private function ask(string $host, int $type, float $seconds = 5.0): array|false
    {
        return (new BoundedDnsClient([self::$address]))->query($host, $type, microtime(true) + $seconds);
    }

    /** Issue #2080: the number picked for UDP is sometimes taken in TCP. */
    public function testTheFakeServerDrawsAnotherPortWhenTcpHasTheNumber(): void
    {
        require_once dirname(__DIR__, 2) . '/fixtures/dns-server-sockets.php';
        $taken = [];
        $asked = [];

        $sockets = dnsServerSockets(static function (string $address) use (&$taken, &$asked) {
            $asked[] = $address;
            if (count($asked) < 3) {
                // Somebody else listens there first: the real refusal. It
                // may fail, the number being already taken: same refusal.
                $taken[] = @stream_socket_server($address);
            }

            return @stream_socket_server($address);
        });

        $this->assertNotNull($sockets);
        // More than three when a number was really taken meanwhile.
        $this->assertGreaterThanOrEqual(3, count($asked));
        $this->assertSame($asked, array_unique($asked), 'a refused number was drawn again');
        $this->assertSame('tcp://127.0.0.1:' . $sockets[2], $asked[count($asked) - 1]);
        $this->assertSame('127.0.0.1:' . $sockets[2], stream_socket_get_name($sockets[0], false));
        $this->assertSame('127.0.0.1:' . $sockets[2], stream_socket_get_name($sockets[1], false));
    }

    public function testTheFakeServerGivesUpWhenNoPortOpens(): void
    {
        require_once dirname(__DIR__, 2) . '/fixtures/dns-server-sockets.php';

        $asked = 0;

        $sockets = dnsServerSockets(static function () use (&$asked): bool {
            $asked++;

            return false;
        }, 3);

        $this->assertNull($sockets);
        $this->assertSame(3, $asked);
    }
}
