<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\InboundMail\HostileMail;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * One message must not stop a collection (issue #2102): each hostile shape
 * goes through the production mail library, in a process of its own with
 * the reference host's 128 MB, followed by an ordinary message.
 *
 * `FakeMailboxClient` would prove nothing here — it has a parser of its own.
 */
#[Group('database')]
final class HostileMailCollectionTest extends TestCase
{
    /** The scheduler runs one pass at a time: past this, everything waits. */
    private const PASS_SECONDS = 30;

    /** Two passes and the start of a process: past this, it is stuck. */
    private const WORKER_SECONDS = 90;

    private string $file;

    protected function setUp(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'hostile-mail-');
    }

    protected function tearDown(): void
    {
        if (is_dir($this->file . '.storage')) {
            $entries = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->file . '.storage', \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($entries as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($this->file . '.storage');
        }
        unlink($this->file);
    }

    /** @return iterable<string, array{string, string}> */
    public static function shapes(): iterable
    {
        foreach (HostileMail::shapes() as $shape => $expected) {
            yield $shape => [$shape, $expected];
        }
    }

    #[DataProvider('shapes')]
    public function testThePassEndsAndLeavesALineForTheMessage(string $shape, string $expected): void
    {
        $result = $this->collect($shape);

        $this->assertLessThan(self::PASS_SECONDS, $result['seconds']);
        $message = $result['rows'][0] ?? null;
        $this->assertNotNull($message, 'the message has a line in the box');
        $this->assertSame([5, 'Forme hostile', 'inconnu@example.org'], [
            $message['uid'], $message['subject'], $message['from'],
        ]);
        if ($expected === 'refused') {
            $this->assertContains($message['unread_reason'], ['too_complex', 'too_large']);
        } else {
            $this->assertNull($message['unread_reason']);
        }
        if ($shape === 'many_images') {
            $this->assertContains('too_many_images', array_column($result['attachments'], 0));
        }
        $this->assertSame('Demande de location', $result['rows'][1]['subject'] ?? null, 'the next message is read');
        if (str_starts_with($shape, 'ordinary_')) {
            $this->assertSame([[null, 1]], $result['attachments'], 'the attachment is kept');
        }
    }

    /**
     * @return array{seconds: float, attachments: list<array{?string, int}>,
     *     rows: list<array{uid: int, subject: string, from: string, unread_reason: ?string}>}
     */
    private function collect(string $shape): array
    {
        file_put_contents($this->file, HostileMail::raw($shape));
        $process = proc_open(
            [
                PHP_BINARY, '-d', 'memory_limit=128M', '-d', 'pcov.enabled=0', '-d', 'display_errors=stderr',
                __DIR__ . '/collect_worker.php', $this->file,
            ],
            [1 => ['file', $this->file . '.out', 'w'], 2 => ['file', $this->file . '.err', 'w']],
            $pipes
        );
        $this->assertIsResource($process);
        $deadline = microtime(true) + self::WORKER_SECONDS;
        while (($status = proc_get_status($process))['running'] && microtime(true) < $deadline) {
            usleep(20_000);
        }
        if ($status['running']) {
            proc_terminate($process, 9);
        }
        proc_close($process);
        $output = (string) file_get_contents($this->file . '.out');
        $errors = (string) file_get_contents($this->file . '.err');
        unlink($this->file . '.out');
        unlink($this->file . '.err');
        $exit = $status['running'] ? 'stuck' : $status['exitcode'];

        $this->assertSame(0, $exit, 'the pass came to its end: ' . substr($errors, 0, 500));

        return json_decode($output, true, 16, JSON_THROW_ON_ERROR);
    }
}
