<?php

declare(strict_types=1);

namespace Tests\Core\Http;

/**
 * A raw-socket HTTP server in a child process that answers as slowly as a
 * test asks it to (issue #1529).
 *
 * `php -S` cannot do this: it writes the status line and the headers
 * itself, so a router can drip the body but never the headers — and the
 * header phase is where a per-read timeout is most easily held open, since
 * PHP's own stream wrapper reads every header line inside fopen(). This
 * one writes every byte itself, one connection at a time:
 *
 * - `/echo`: the request's method, a newline, then the body it carried;
 * - `/status`: answers `?code=` (500 by default) with a small JSON body;
 * - `/page`: a small HTML page whose og:title is the Host header received,
 *   so a test sees which name the client sent;
 * - `/large`: an HTML page of 3 MiB, og:title first, sent at full speed;
 * - `/redirect`: a 302 to `/page`, or to `?to=` when given;
 * - `/drip-body`: announces Content-Length 1000000, then one byte per tick;
 * - `/drip-headers`: the status line, then a header one byte per tick.
 *
 * `?type=` sets the Content-Type of `/drip-body` (text/html by default).
 *
 * The child exits when its standard input closes, which happens when the
 * test process stops it or dies, and after two minutes in any case — an
 * interrupted suite must not leave a process listening behind it.
 */
final class SlowHttpServer
{
    private const TICK_MICROSECONDS = 100_000;

    /** @var resource|null */
    private $process;

    /** @var resource|null */
    private $stdin;

    /**
     * @param resource $process
     * @param resource $stdin
     */
    private function __construct($process, $stdin, public readonly int $port)
    {
        $this->process = $process;
        $this->stdin = $stdin;
    }

    public static function start(): self
    {
        $script = sys_get_temp_dir() . '/scoutmagic-slow-http-' . bin2hex(random_bytes(6)) . '.php';
        file_put_contents($script, self::SERVER);

        $process = proc_open(
            [PHP_BINARY, '-n', $script, (string) self::TICK_MICROSECONDS],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'a']],
            $pipes
        );
        if (!is_resource($process)) {
            @unlink($script);
            throw new \RuntimeException('Could not start the slow HTTP server.');
        }

        // The child prints its port once it listens; 5 s is far more than
        // it ever takes and keeps a loaded CI runner from failing for it.
        $read = [$pipes[1]];
        $write = null;
        $except = null;
        $ready = stream_select($read, $write, $except, 5);
        $line = $ready === 1 ? fgets($pipes[1]) : false;
        @unlink($script);
        $port = is_string($line) ? (int) trim($line) : 0;
        if ($port <= 0) {
            proc_terminate($process);
            proc_close($process);
            throw new \RuntimeException('The slow HTTP server did not report a port.');
        }
        fclose($pipes[1]);

        return new self($process, $pipes[0], $port);
    }

    public function stop(): void
    {
        if (is_resource($this->stdin)) {
            fclose($this->stdin);
        }
        $this->stdin = null;
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        $this->process = null;
    }

    private const SERVER = <<<'PHP'
        <?php
        $tick = (int) ($argv[1] ?? 100000);
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($server === false) {
            exit(1);
        }
        $name = (string) stream_socket_get_name($server, false);
        echo substr($name, (int) strrpos($name, ':') + 1), "\n";
        $stopAt = microtime(true) + 120;
        stream_set_blocking(STDIN, false);

        $parentGone = static function (): bool {
            return feof(STDIN) || fread(STDIN, 1) === false;
        };

        while (microtime(true) < $stopAt) {
            $read = [$server, STDIN];
            $write = null;
            $except = null;
            if (@stream_select($read, $write, $except, 1) === false) {
                break;
            }
            if (in_array(STDIN, $read, true) && $parentGone()) {
                break;
            }
            if (!in_array($server, $read, true)) {
                continue;
            }
            $client = @stream_socket_accept($server, 1);
            if ($client === false) {
                continue;
            }

            stream_set_timeout($client, 5);
            $request = '';
            while (!str_contains($request, "\r\n\r\n") && !feof($client) && strlen($request) < 65536) {
                $chunk = fread($client, 8192);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $request .= $chunk;
            }
            preg_match('#^([A-Z]+) (\S+)#', $request, $m);
            $method = $m[1] ?? 'GET';
            $target = $m[2] ?? '/';
            $headerEnd = strpos($request, "\r\n\r\n");
            $received = $headerEnd === false ? '' : substr($request, $headerEnd + 4);
            $declared = preg_match('/^Content-Length:\s*(\d+)/mi', $request, $cl) === 1 ? (int) $cl[1] : 0;
            while (strlen($received) < $declared && !feof($client)) {
                $chunk = fread($client, 8192);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $received .= $chunk;
            }
            $path = (string) parse_url($target, PHP_URL_PATH);
            parse_str((string) parse_url($target, PHP_URL_QUERY), $query);
            preg_match('/^Host:\s*(\S+)/mi', $request, $h);
            $host = $h[1] ?? '';

            $send = static function (string $bytes) use ($client): bool {
                return @fwrite($client, $bytes) === strlen($bytes);
            };
            $drip = static function (string $byte) use ($send, $tick, $parentGone): void {
                $until = microtime(true) + 60;
                while (microtime(true) < $until && !$parentGone() && $send($byte)) {
                    usleep($tick);
                }
            };

            if ($path === '/page') {
                $body = '<html><head><meta property="og:title" content="' . htmlspecialchars($host) . '">'
                    . '<title>Page</title></head><body>ok</body></html>';
                $send("HTTP/1.1 200 OK\r\nContent-Type: text/html; charset=utf-8\r\nContent-Length: "
                    . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
            } elseif ($path === '/echo') {
                $body = $method . "\n" . $received;
                $send("HTTP/1.1 200 OK\r\nContent-Type: text/plain\r\nContent-Length: " . strlen($body)
                    . "\r\nConnection: close\r\n\r\n" . $body);
            } elseif ($path === '/status') {
                $code = (int) ($query['code'] ?? 500);
                $body = '{"error":"status ' . $code . '"}';
                $send("HTTP/1.1 {$code} Status\r\nContent-Type: application/json\r\nContent-Length: "
                    . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
            } elseif ($path === '/large') {
                $body = '<html><head><meta property="og:title" content="Grande page"></head><body>'
                    . str_repeat('x', 3 * 1024 * 1024) . '</body></html>';
                $send("HTTP/1.1 200 OK\r\nContent-Type: text/html\r\nContent-Length: " . strlen($body)
                    . "\r\nConnection: close\r\n\r\n" . $body);
            } elseif ($path === '/redirect') {
                $to = is_string($query['to'] ?? null) ? $query['to'] : '/page';
                $send("HTTP/1.1 302 Found\r\nLocation: {$to}\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
            } elseif ($path === '/drip-body') {
                $type = is_string($query['type'] ?? null) ? $query['type'] : 'text/html';
                if ($send("HTTP/1.1 200 OK\r\nContent-Type: {$type}\r\nContent-Length: 1000000\r\n\r\n")) {
                    $drip('x');
                }
            } elseif ($path === '/drip-headers') {
                if ($send("HTTP/1.1 200 OK\r\nX-Slow: ")) {
                    $drip('a');
                }
            } else {
                $send("HTTP/1.1 404 Not Found\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
            }
            @fclose($client);
        }
        PHP;
}
