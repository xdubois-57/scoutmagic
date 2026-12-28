<?php

declare(strict_types=1);

namespace Tests\Core\Storage\Location;

use Aws\MockHandler;
use Aws\Result;
use Aws\S3\S3Client;
use Core\Storage\Location\Backend\LocalStorageBackend;
use Core\Storage\Location\Backend\ObjectStorageBackend;
use Core\Storage\Location\Backend\WebDav\WebDavClient;
use Core\Storage\Location\Backend\WebDavBackend;
use Core\Storage\Location\Config\WebDavLocationConfig;
use Core\Storage\Location\FileTransfer;
use PHPUnit\Framework\TestCase;
use Tests\Core\Storage\Location\Backend\WebDav\FakeWebDavServer;

/**
 * Moving a file between this server's disk and a storage without holding
 * it in memory (#2148): every storage type, written and read back.
 */
final class FileTransferTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/file_transfer_test_' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/storage', 0700, true);
    }

    protected function tearDown(): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir((string) $item) : unlink((string) $item);
        }
        rmdir($this->dir);
    }

    private function localFile(string $contents): string
    {
        $path = $this->dir . '/source-' . bin2hex(random_bytes(4));
        file_put_contents($path, $contents);

        return $path;
    }

    /**
     * The local disk is written in slices beside the name and renamed into
     * place: the file is replaced whole, and nothing is left beside it.
     */
    public function testTheLocalDiskIsReplacedWholeWithNothingLeftBeside(): void
    {
        $backend = new LocalStorageBackend($this->dir . '/storage');
        $backend->put('12/med_3.mp4', 'old', 'video/mp4');
        // What an interrupted earlier write left must not end up in front.
        $backend->appendToPartial('12/med_3.mp4', 'stale bytes');
        $contents = str_repeat('x', FileTransfer::CHUNK_BYTES + 5);

        FileTransfer::upload($backend, '12/med_3.mp4', $this->localFile($contents), 'video/mp4');

        $this->assertSame($contents, $backend->get('12/med_3.mp4'));
        $this->assertSame(['med_3.mp4'], array_values(array_diff(scandir($this->dir . '/storage/12'), ['.', '..'])));
        $this->assertSame(md5($contents), FileTransfer::md5($backend, '12/med_3.mp4'));
    }

    public function testAnEmptyFileIsStoredToo(): void
    {
        $backend = new LocalStorageBackend($this->dir . '/storage');

        FileTransfer::upload($backend, '12/empty.jpg', $this->localFile(''), 'image/jpeg');

        $this->assertSame('', $backend->get('12/empty.jpg'));
    }

    /** WebDAV gets the file as a stream, and is read back in slices. */
    public function testWebDavIsSentAStreamAndReadBackInSlices(): void
    {
        $share = new FakeWebDavServer();
        $backend = new WebDavBackend(
            new WebDavClient($share->transport()),
            new WebDavLocationConfig($share->baseUrl, 'unite'),
            'mot-de-passe'
        );
        $contents = random_bytes(1000) . str_repeat('y', FileTransfer::CHUNK_BYTES);

        FileTransfer::upload($backend, '12/lg_3.mp4', $this->localFile($contents), 'video/mp4');

        $this->assertSame(1, $share->streamedPuts);
        $this->assertSame(md5($contents), FileTransfer::md5($backend, '12/lg_3.mp4'));
        $ranged = array_filter($share->calls, static fn(array $call): bool => $call['method'] === 'GET');
        $this->assertCount(2, $ranged, 'read in two slices, never whole');

        $copy = $this->dir . '/copy.mp4';
        $this->assertSame(strlen($contents), FileTransfer::download($backend, '12/lg_3.mp4', $copy));
        $this->assertSame($contents, file_get_contents($copy));
        $this->assertSame([], glob($copy . '.partial-*') ?: []);
    }

    /** S3 gets the file as a stream, with its length. */
    public function testObjectStorageIsSentAStream(): void
    {
        $sent = [];
        $mock = new MockHandler();
        $mock->append(function ($command) use (&$sent) {
            $body = $command['Body'];
            $sent = [
                'is_stream' => !is_string($body),
                'body' => is_resource($body) ? (string) stream_get_contents($body) : (string) $body,
                'length' => $command['ContentLength'],
            ];

            return new Result([]);
        });
        $client = new S3Client([
            'version' => 'latest',
            'region' => 'us-east-1',
            'credentials' => ['key' => 'access', 'secret' => 'secret'],
            'handler' => $mock,
        ]);
        $backend = new ObjectStorageBackend(
            'https://s3.example.org', 'us-east-1', 'scoutmagic', 'access', 'secret', null, $client
        );

        FileTransfer::upload($backend, '12/lg_3.mp4', $this->localFile('le film'), 'video/mp4');

        $this->assertSame(['is_stream' => true, 'body' => 'le film', 'length' => 7], $sent);
    }

    /**
     * A file larger than the memory limit allows, copied, hashed and read
     * back by a process held to 128 MB — the shared hosting this runs on.
     */
    public function testAFileLargerThanMemoryGoesThroughA128MegabyteProcess(): void
    {
        $big = $this->dir . '/big.mp4';
        $handle = fopen($big, 'wb');
        $this->assertNotFalse($handle);
        // Sparse: 160 MB announced, a few bytes written, nothing slow.
        fseek($handle, 160 * 1024 * 1024 - 1);
        fwrite($handle, 'z');
        fclose($handle);

        $script = __DIR__ . '/fixtures/file_transfer_under_128m.php';
        $command = escapeshellarg(PHP_BINARY) . ' -d memory_limit=128M ' . escapeshellarg($script) . ' '
            . escapeshellarg(dirname(__DIR__, 4) . '/vendor/autoload.php') . ' '
            . escapeshellarg($big) . ' ' . escapeshellarg($this->dir . '/storage');
        exec($command . ' 2>&1', $output, $status);

        $this->assertSame(0, $status, implode("\n", $output));
        $this->assertSame([md5_file($big), md5_file($big), (string) filesize($big)], $output);
    }
}
