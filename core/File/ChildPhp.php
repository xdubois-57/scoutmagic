<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\File;

/**
 * Hands one file to a worker script in a PHP of its own, which dies in the
 * caller's place: its own `memory_limit`, one deadline for its whole life,
 * an answer of a bounded size (issues #1528, #2102).
 *
 * A worker reads the file on standard input, writes its answer on standard
 * output, and ends on an empty input with exit code 0 and no output: that
 * is how a PHP command line is seen running it before it is trusted.
 */
final class ChildPhp
{
    /** @var array<string, bool> PHP binary and worker => whether it runs it */
    private static array $runs = [];

    /**
     * @param string $worker the worker script's absolute path
     * @param int $timeoutSeconds how long one run may last, start to exit
     */
    public function __construct(
        private string $worker,
        private string $memoryLimit,
        private int $timeoutSeconds,
        private int $maxOutputBytes
    ) {
    }

    /**
     * The PHP command line a child runs under, or null when none can be
     * started: `proc_open` disabled, or no command line found. Under the
     * CLI (the cron, the tests) it is this very binary; under PHP-FPM
     * `PHP_BINARY` is the FPM daemon, which runs no script, so the CLI
     * installed beside it is used when there is one. Either way it must
     * first be seen running the worker ({@see workerRuns()}).
     *
     * @param string|null $binary null finds it, '' never starts one
     */
    public function binary(?string $binary = null): ?string
    {
        if ($binary === '' || !self::canUseProcOpen()) {
            return null;
        }
        if ($binary !== null) {
            $candidate = $binary;
        } elseif (PHP_SAPI === 'cli') {
            $candidate = PHP_BINARY;
        } else {
            $beside = PHP_BINDIR . DIRECTORY_SEPARATOR . 'php';
            $candidate = is_file($beside) && is_executable($beside) ? $beside : null;
        }

        return $candidate !== null && $this->workerRuns($candidate) ? $candidate : null;
    }

    private static function canUseProcOpen(): bool
    {
        if (!function_exists('proc_open')) {
            return false;
        }
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));

        return !in_array('proc_open', $disabled, true);
    }

    /**
     * Whether $php runs the worker at all, asked once per process and per
     * binary (PR #1645 review). A PHP found beside PHP-FPM may start and
     * still not run it — another SAPI, a version `platform_check.php`
     * refuses, an `open_basedir` that forbids the autoloader — and every
     * file would then read as a refused, trapped one. An empty input must
     * end with exit code 0 and no output; anything else means no child. A
     * refusal is then only ever a child that worked.
     */
    private function workerRuns(string $php): bool
    {
        $key = $php . "\0" . $this->worker;
        if (!array_key_exists($key, self::$runs)) {
            $run = $this->run($php, '');
            // A child that could not be started at all (temporary space,
            // a fork that failed), or a trial that ran out of time on a
            // busy host, says nothing about this PHP: no child for this
            // call, and the trial is made again at the next one (PR #1645
            // review). Only what a started worker answered is remembered.
            if ($run === null || $run[1] === 'timeout') {
                return false;
            }
            self::$runs[$key] = $run[1] === null && $run[0] === '';
        }

        return self::$runs[$key];
    }

    /**
     * One run of the worker: its output, why it was cut short (null when
     * it ended by itself with exit code 0), and its exit code — or null
     * when no process could be started.
     *
     * @return array{0: string, 1: ?string, 2: int}|null
     */
    public function run(string $php, string $input): ?array
    {
        $command = [
            $php,
            '-d', 'memory_limit=' . $this->memoryLimit,
            '-d', 'max_execution_time=' . $this->timeoutSeconds,
            '-d', 'display_errors=stderr',
            '-d', 'log_errors=0',
            $this->worker,
        ];
        // The input is a private temporary file, never a pipe (PR #1645
        // review): a child that stalls before reading would block a write
        // larger than the pipe's buffer, before any clock had started —
        // and `max_execution_time` does not bound stream I/O. Handed over
        // as the child's standard input, it costs the parent no wait.
        $stdin = tmpfile();
        if ($stdin === false || fwrite($stdin, $input) !== strlen($input) || !rewind($stdin)) {
            if ($stdin !== false) {
                fclose($stdin);
            }

            return null;
        }

        // One deadline for the whole life of the child: start, output, exit.
        $deadline = microtime(true) + $this->timeoutSeconds;
        $process = @proc_open($command, [0 => $stdin, 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        fclose($stdin);
        if (!is_resource($process)) {
            return null;
        }

        [$output, $reason] = $this->collect($pipes[1], $pipes[2], $deadline);
        fclose($pipes[1]);
        fclose($pipes[2]);
        // A child that closed its output but has not exited is still held
        // to the same deadline.
        while ($reason === null && proc_get_status($process)['running']) {
            if (microtime(true) >= $deadline) {
                $reason = 'timeout';
                break;
            }
            usleep(10000);
        }
        if ($reason !== null) {
            proc_terminate($process, 9);
        }
        $exitCode = proc_close($process);

        if ($reason === null && $exitCode !== 0) {
            $reason = 'child_died';
        }

        return [$output, $reason, $exitCode];
    }

    /**
     * The child's answer, read until it closes its output, its clock runs
     * out or it says too much.
     *
     * @param resource $stdout
     * @param resource $stderr
     * @param float $deadline the child's one deadline, from before it started
     * @return array{0: string, 1: ?string} the output, and why it was cut short
     */
    private function collect($stdout, $stderr, float $deadline): array
    {
        stream_set_blocking($stdout, false);
        stream_set_blocking($stderr, false);
        $output = '';
        $open = [$stdout, $stderr];

        while ($open !== []) {
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                return [$output, 'timeout'];
            }
            $read = $open;
            $write = null;
            $except = null;
            if (@stream_select($read, $write, $except, 0, (int) min(200000, $left * 1_000_000)) === false) {
                return [$output, 'child_died'];
            }
            foreach ($read as $stream) {
                $chunk = fread($stream, 65536);
                if ($stream === $stdout && is_string($chunk)) {
                    $output .= $chunk;
                }
                if (feof($stream)) {
                    $open = array_values(array_filter($open, static fn($s) => $s !== $stream));
                }
            }
            if (strlen($output) > $this->maxOutputBytes) {
                return ['', 'too_much_output'];
            }
        }

        return [$output, null];
    }
}
