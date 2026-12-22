<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Pdf;

/**
 * Best-effort, server-side-only PDF compression — no external API, ever.
 * Detects an available system binary at runtime (Ghostscript first, then
 * qpdf, then pdftocairo — in the spirit of a pluggable-backend interface
 * like Modules\SosStaff\Api\PhoneProviderInterface, though this
 * stays a single class since there's nothing to configure per backend).
 * Every process runs with a hard timeout and is killed if it overruns — the
 * program itself, started with `exec` so no shell stands between it and the
 * signal (#1913); paths are always shell-escaped; temp files live under a random name in
 * the caller-provided temp directory and are removed in a finally block.
 */
class PdfCompressor
{
    public const BACKEND_GHOSTSCRIPT = 'ghostscript';
    public const BACKEND_QPDF = 'qpdf';
    public const BACKEND_PDFTOCAIRO = 'pdftocairo';
    public const BACKEND_NONE = 'none';

    public const QUALITY_MIN_SIZE = 'Taille minimale';
    public const QUALITY_BALANCED = 'Équilibré';
    public const QUALITY_HIGH = 'Haute qualité';

    private const TIMEOUT_SECONDS = 60;

    /**
     * What Ghostscript prints when it wrote something that is not the
     * document: the input could not be opened, and no page was processed.
     * Both appear together on an unreadable file; either is enough.
     */
    private const REWRITE_FAILURE_MARKERS = [
        'No pages will be processed',
        "Couldn't initialise file",
    ];

    /** SIGKILL, without requiring the pcntl constants. */
    private const KILL_SIGNAL = 9;

    /** Whether the last rewriteForImport() ran out of time. */
    private bool $rewriteTimedOut = false;

    private bool $lastRunTimedOut = false;

    public function __construct(private string $tempDirectory, private int $timeoutSeconds = self::TIMEOUT_SECONDS)
    {
    }

    /**
     * Whether the last rewriteForImport() answered null because Ghostscript
     * ran past its time limit: running it again on the same file would cost
     * as much for the same result.
     */
    public function rewriteTimedOut(): bool
    {
        return $this->rewriteTimedOut;
    }

    /**
     * Which backend (if any) is usable on this server right now — checks
     * proc_open is callable and not disabled, then that the binary
     * actually answers, never assumes from PATH alone.
     */
    public function detectBackend(): string
    {
        if (!$this->canUseProcOpen()) {
            return self::BACKEND_NONE;
        }
        if ($this->binaryAnswers('gs', ['-version'])) {
            return self::BACKEND_GHOSTSCRIPT;
        }
        if ($this->binaryAnswers('qpdf', ['--version'])) {
            return self::BACKEND_QPDF;
        }
        if ($this->binaryAnswers('pdftocairo', ['-v'])) {
            return self::BACKEND_PDFTOCAIRO;
        }

        return self::BACKEND_NONE;
    }

    /**
     * Returns the compressed content, or null when compression isn't
     * possible/beneficial: no backend, the process failed or timed out,
     * the output isn't a valid non-empty PDF, or it isn't actually
     * smaller than the input (Ghostscript can grow a text-heavy PDF) —
     * callers must keep the original in every null case.
     */
    public function compress(string $content, string $backend, string $quality): ?string
    {
        if ($backend === self::BACKEND_NONE) {
            return null;
        }

        if (!is_dir($this->tempDirectory)) {
            mkdir($this->tempDirectory, 0755, true);
        }
        $inputPath = $this->tempDirectory . '/' . bin2hex(random_bytes(16)) . '.pdf';
        $outputPath = $this->tempDirectory . '/' . bin2hex(random_bytes(16)) . '.pdf';

        try {
            if (file_put_contents($inputPath, $content) === false) {
                return null;
            }

            $success = $this->executeBackend($backend, $inputPath, $outputPath, $quality);

            if (!$success || !is_file($outputPath)) {
                return null;
            }

            $output = file_get_contents($outputPath);
            if ($output === false || $output === '' || !str_starts_with($output, '%PDF-')) {
                return null;
            }
            if (strlen($output) >= strlen($content)) {
                return null;
            }

            return $output;
        } finally {
            @unlink($inputPath);
            @unlink($outputPath);
        }
    }

    /**
     * The same document rewritten as a classic PDF 1.4 — cross-reference
     * table, no object streams — which is what FPDI's free parser reads,
     * **with what a screen shows drawn into its pages** (#1532).
     *
     * FPDI imports a page's content and resources, and nothing else: an
     * annotation (a signature placed by a « fill and sign » tool, a text
     * box, a stamp) and a filled form field are not content, and vanished
     * from the contract « signed by both parties » while the manager's
     * browser had shown them — a signature gone, or a price covered by a
     * box that said another. So Ghostscript draws them in:
     * `-dPreserveAnnots=false` makes pdfwrite render every annotation's
     * appearance into the page instead of copying the annotation over,
     * `-dShowAnnots` and `-dShowAcroForm` draw the annotations and the
     * form fields (an appearance is synthesised for a field that has none),
     * and `-dPrinted=false` picks what a SCREEN shows rather than what a
     * printer would: pdfwrite, writing to a file, otherwise behaves as a
     * printer and drops an annotation not flagged for printing — which a
     * browser does show — and takes optional content's print state. With
     * it, a hidden annotation stays hidden and optional content follows
     * the document's default view. What comes out has no annotation, no
     * form and no optional content left: every reader shows it the same
     * way. Measured on Ghostscript 10.02.1.
     *
     * A phone's scanner or a word processor writes PDF 1.5+ with compressed
     * cross-references more often than not, and FPDI refuses those. Only
     * Ghostscript rewrites a file that way, so this is null without it, on
     * a failure, when the output is not a PDF, or when Ghostscript says it
     * carried no page over: callers then say the file could not be read,
     * never that it was.
     *
     * That last case is not an error to Ghostscript. Handed a file that
     * starts with `%PDF-` but cannot be read, it prints « Couldn't
     * initialise file » and « No pages will be processed », EXITS 0 and
     * writes a valid PDF of one blank page — which a caller that checks the
     * exit code and the header would pass on as the document. So what it
     * printed is read as well (REWRITE_FAILURE_MARKERS), and a log that
     * cannot be read is a doubt, which is a refusal.
     */
    public function rewriteForImport(string $content): ?string
    {
        $this->rewriteTimedOut = false;
        if (!$this->ghostscriptAvailable()) {
            return null;
        }

        if (!is_dir($this->tempDirectory)) {
            mkdir($this->tempDirectory, 0755, true);
        }
        $inputPath = $this->tempDirectory . '/' . bin2hex(random_bytes(16)) . '.pdf';
        $outputPath = $this->tempDirectory . '/' . bin2hex(random_bytes(16)) . '.pdf';
        $logPath = $this->tempDirectory . '/' . bin2hex(random_bytes(16)) . '.log';

        try {
            if (file_put_contents($inputPath, $content) === false) {
                return null;
            }

            // What Ghostscript says goes to a file rather than a pipe: a
            // chatty failure cannot fill a pipe nobody is reading and stall
            // it until the timeout.
            $ran = $this->runWithTimeout(sprintf(
                'gs -dSAFER -dBATCH -dNOPAUSE -dQUIET -sDEVICE=pdfwrite -dCompatibilityLevel=1.4 '
                    . '-dPreserveAnnots=false -dShowAnnots=true -dShowAcroForm=true -dPrinted=false '
                    . '-sOutputFile=%s %s > %s 2>&1',
                escapeshellarg($outputPath),
                escapeshellarg($inputPath),
                escapeshellarg($logPath)
            ));
            $this->rewriteTimedOut = $this->lastRunTimedOut;
            if (!$ran || !is_file($outputPath) || !$this->carriedADocumentOver($logPath)) {
                return null;
            }

            $output = file_get_contents($outputPath);

            return is_string($output) && str_starts_with($output, '%PDF-') ? $output : null;
        } finally {
            @unlink($inputPath);
            @unlink($outputPath);
            @unlink($logPath);
        }
    }

    /**
     * Whether Ghostscript's own account of the run says it read the input.
     * An unreadable log is a doubt, and a doubt is a no.
     */
    private function carriedADocumentOver(string $logPath): bool
    {
        $log = @file_get_contents($logPath);
        if ($log === false) {
            return false;
        }
        foreach (self::REWRITE_FAILURE_MARKERS as $marker) {
            if (str_contains($log, $marker)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Dispatches to the concrete backend command — a single overridable
     * seam (rather than each run*() method individually) so a test can
     * inject a fake outcome (e.g. "produced a bigger file", "produced
     * nothing") without a real Ghostscript/qpdf/pdftocairo binary,
     * exactly like this codebase's other "inject a fake instead of a
     * real network/process call" test doubles.
     */
    protected function executeBackend(string $backend, string $inputPath, string $outputPath, string $quality): bool
    {
        return match ($backend) {
            self::BACKEND_GHOSTSCRIPT => $this->runGhostscript($inputPath, $outputPath, $quality),
            self::BACKEND_QPDF => $this->runQpdf($inputPath, $outputPath),
            self::BACKEND_PDFTOCAIRO => $this->runPdftocairo($inputPath, $outputPath),
            default => false,
        };
    }

    private function runGhostscript(string $input, string $output, string $quality): bool
    {
        $pdfSettings = match ($quality) {
            self::QUALITY_MIN_SIZE => '/screen',
            self::QUALITY_HIGH => '/printer',
            default => '/ebook',
        };

        $cmd = sprintf(
            'gs -dSAFER -dBATCH -dNOPAUSE -dQUIET -sDEVICE=pdfwrite -dCompatibilityLevel=1.5 -dPDFSETTINGS=%s '
                . '-sOutputFile=%s %s',
            escapeshellarg($pdfSettings),
            escapeshellarg($output),
            escapeshellarg($input)
        );

        return $this->runWithTimeout($cmd);
    }

    private function runQpdf(string $input, string $output): bool
    {
        $cmd = sprintf(
            'qpdf --compress-streams=y --recompress-flate --optimize-images %s %s',
            escapeshellarg($input),
            escapeshellarg($output)
        );

        return $this->runWithTimeout($cmd);
    }

    private function runPdftocairo(string $input, string $output): bool
    {
        // pdftocairo writes to {output}.pdf's basename minus extension by
        // convention when given -pdf — pass the full desired path minus
        // '.pdf' via a wrapper name, then confirm the real file exists.
        $cmd = sprintf('pdftocairo -pdf %s %s', escapeshellarg($input), escapeshellarg($output));

        return $this->runWithTimeout($cmd);
    }

    /**
     * Whether Ghostscript answers to THIS PHP — `proc_open` allowed and
     * `gs -version` run. The precondition of `rewriteForImport()`, public
     * so a caller can tell a file Ghostscript could not read from a host
     * without it (#1532), and Santé de l'hébergement can say so of the
     * site's own PHP, which may differ from the cron's.
     */
    public function ghostscriptAvailable(): bool
    {
        return $this->canUseProcOpen() && $this->binaryAnswers('gs', ['-version']);
    }

    /**
     * Whether `proc_open` may be called at all — the first step of
     * {@see detectBackend()}, public so Santé de l'hébergement can tell
     * « disabled » from « no tool found » (#700).
     */
    public function canUseProcOpen(): bool
    {
        if (!function_exists('proc_open')) {
            return false;
        }
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));

        return !in_array('proc_open', $disabled, true);
    }

    /**
     * @param string[] $args
     */
    private function binaryAnswers(string $binary, array $args): bool
    {
        $cmd = escapeshellcmd($binary) . ' ' . implode(' ', array_map('escapeshellarg', $args));

        return $this->runWithTimeout($cmd, 5);
    }

    /**
     * Runs one program, never a pipeline: `exec` replaces the shell
     * proc_open() starts by the program, so the kill reaches it. Without it
     * only the shell died and Ghostscript ran on at full CPU (#1913).
     */
    protected function runWithTimeout(string $cmd, ?int $timeoutSeconds = null): bool
    {
        $this->lastRunTimedOut = false;
        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = @proc_open('exec ' . $cmd, $descriptors, $pipes);
        if (!is_resource($process)) {
            return false;
        }
        fclose($pipes[1]);
        fclose($pipes[2]);

        $deadline = microtime(true) + ($timeoutSeconds ?? $this->timeoutSeconds);
        do {
            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }
            usleep(100000);
        } while (microtime(true) < $deadline);

        // Asked once more: a program that finished during the last wait did
        // not run out of time.
        if ($status['running']) {
            $status = proc_get_status($process);
        }
        if (!$status['running']) {
            proc_close($process);

            return $status['exitcode'] === 0;
        }

        $this->lastRunTimedOut = true;
        proc_terminate($process, self::KILL_SIGNAL);
        proc_close($process);

        return false;
    }
}
