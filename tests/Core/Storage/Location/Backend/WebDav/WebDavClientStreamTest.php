<?php

declare(strict_types=1);

namespace Tests\Core\Storage\Location\Backend\WebDav;

use Core\Storage\Location\Backend\WebDav\WebDavClient;
use PHPUnit\Framework\TestCase;

/**
 * A streamed PUT through the real cURL transport (#2148), against PHP's
 * built-in server on this machine: sent with its length, never chunked —
 * many shares refuse a body that carries both, or store the chunk framing.
 */
final class WebDavClientStreamTest extends TestCase
{
    public function testAStreamedPutCarriesItsLengthAndIsNotChunked(): void
    {
        if (!function_exists('curl_init') || !function_exists('proc_open')) {
            $this->markTestSkipped('cURL and proc_open are needed to reach a local server.');
        }

        $record = tempnam(sys_get_temp_dir(), 'webdav_put_');
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($socket);
        $address = (string) stream_socket_get_name($socket, false);
        $port = (int) substr($address, (int) strrpos($address, ':') + 1);
        fclose($socket);

        $server = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", __DIR__ . '/fixtures/record_put.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['RECORD_TO' => $record]
        );
        $this->assertIsResource($server);

        try {
            $this->waitFor($port);
            $contents = random_bytes(300000);
            $stream = fopen('php://temp', 'w+b');
            fwrite($stream, $contents);
            rewind($stream);

            (new WebDavClient())->putStream(
                "http://127.0.0.1:{$port}/dav/film.mp4",
                'Basic dW5pdGU6bW90',
                $stream,
                strlen($contents),
                'video/mp4'
            );
            fclose($stream);

            $seen = json_decode((string) file_get_contents($record), true);
            $this->assertSame('PUT', $seen['method']);
            $this->assertNull($seen['transfer_encoding']);
            $this->assertSame((string) strlen($contents), (string) $seen['content_length']);
            $this->assertSame(strlen($contents), $seen['bytes']);
            $this->assertSame(md5($contents), $seen['md5']);
        } finally {
            proc_terminate($server);
            proc_close($server);
            @unlink($record);
        }
    }

    private function waitFor(int $port): void
    {
        for ($i = 0; $i < 50; $i++) {
            $connection = @fsockopen('127.0.0.1', $port, $errno, $error, 0.1);
            if ($connection !== false) {
                fclose($connection);

                return;
            }
            usleep(100000);
        }
        $this->fail('The local server did not start.');
    }
}
