<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\System;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Maintenance\Health\Security\RuntimeVersions;
use Core\Pdf\PdfCompressor;

/**
 * What the CRON's PHP can execute, measured by public/cron.php and read by
 * the web (#700).
 *
 * **The web PHP and the cron PHP are not the same machine, in practice.**
 * On a shared host the web SAPI is often sandboxed without a shell while
 * the CLI that runs the crontab can execute anything: a support archive
 * of such a site found `gs`, `git` and `curl` from the cron while the
 * health page, probing from the web request, said « rien ne s'exécute ».
 * Video transcoding runs in a task, so whether it can run is the cron's
 * answer, never the web's. The cron probes and stores what it found with
 * the time; the web reads it. Never probed yet means **unknown**, not
 * absent.
 *
 * Refreshed at most every {@see REFRESH_SECONDS}: a few process spawns,
 * on a pass that runs every minute, would otherwise be a settings write a
 * minute for an answer that changes when a host installs a package.
 */
final class CronExecutionFacts
{
    public const SETTING = 'cron_execution_facts';
    public const REFRESH_SECONDS = 600;
    /**
     * How long a « the cron compresses » answer is trusted: three refresh
     * periods. A cron that has stopped keeps its last facts for ever, and a
     * task queued on the strength of them would never run.
     */
    public const PDF_TRUST_SECONDS = 3 * self::REFRESH_SECONDS;

    public function __construct(
        public readonly int $probedAt,
        public readonly string $sapi,
        public readonly bool $shellDeclared,
        public readonly bool $shellWorks,
        /** The execution function {@see ShellExecutor} picked, null when none is callable. */
        public readonly ?string $shellFunction,
        /** The probe's own words: the exact error to hand a host. */
        public readonly string $shellDetail,
        public readonly ?string $ffmpegPath,
        public readonly ?string $ffprobePath,
        /**
         * `proc_open` may be called BY THE CRON'S PHP — the function
         * PdfCompressor uses, which is not `exec` (#804). Null while an
         * older measurement, taken before this field existed, is all there is.
         */
        public readonly ?bool $pdfProcOpen = null,
        /**
         * The PDF compression tool the cron's PHP found
         * ({@see PdfCompressor::BACKEND_*}, `none` when there is none), null
         * while never measured.
         */
        public readonly ?string $pdfBackend = null,
        /**
         * The exact versions of PHP, OpenSSL and cURL this cron's PHP runs
         * with (#1358) — the weekly host security check compares them, and
         * they can differ from the web's. Null while an older measurement,
         * taken before this field existed, is all there is.
         */
        public readonly ?RuntimeVersions $runtime = null,
        /**
         * Whether the cron's PHP reads a received PDF in a child process
         * ({@see \Core\File\PdfTextExtractor::isolates()}, issue #1528):
         * `proc_open` allowed AND a PHP command line seen running the
         * worker. Null while an older measurement, taken before this field
         * existed, is all there is.
         */
        public readonly ?bool $pdfTextIsolated = null,
        /**
         * Whether the cron's PHP can draw a PDF page under a time limit
         * ({@see \Core\File\PdfRasterizer::isBounded()}, issue #1901):
         * imagick, a working `timeout` and Ghostscript. Without it a PDF
         * with no text layer is not rasterized at all. Null while an older
         * measurement, taken before this field existed, is all there is.
         */
        public readonly ?bool $pdfRasterBounded = null,
        /**
         * Whether the cron's PHP can give up on a command after a time limit
         * ({@see ShellExecutor::isBounded()}: a working `timeout` utility,
         * issue #1922). Null while nothing can be run at all, or while an
         * older measurement is all there is.
         */
        public readonly ?bool $commandsBounded = null,
    ) {
    }

    /** Measures this process — meant to run in public/cron.php. */
    public static function probe(int $now): self
    {
        $shell = ShellExecutor::probe();
        // PdfCompressor spawns through proc_open, so that is what is measured
        // here, in this process, rather than inferred from the shell probe.
        $pdf = new PdfCompressor(sys_get_temp_dir());

        return new self(
            $now,
            PHP_SAPI,
            $shell['declared'],
            $shell['works'],
            $shell['function'],
            $shell['detail'],
            $shell['works'] ? ExecutableLocator::find('ffmpeg') : null,
            $shell['works'] ? ExecutableLocator::find('ffprobe') : null,
            $pdf->canUseProcOpen(),
            $pdf->detectBackend(),
            RuntimeVersions::measure(),
            (new \Core\File\PdfTextExtractor())->isolates(),
            (new \Core\File\PdfRasterizer())->isBounded(),
            $shell['works'] ? ShellExecutor::isBounded() : null,
        );
    }

    /** Video can be transcoded: the cron runs commands and finds both programs. */
    public function videoReady(): bool
    {
        return $this->shellWorks && $this->ffmpegPath !== null && $this->ffprobePath !== null;
    }

    /** The cron has measured PDF compression — facts stored before #804 did not. */
    public function pdfMeasured(): bool
    {
        return $this->pdfProcOpen !== null && $this->pdfBackend !== null;
    }

    /** PDFs can be compressed in a task: the cron may call proc_open and found a tool. */
    public function pdfReady(): bool
    {
        return $this->pdfProcOpen === true
            && $this->pdfBackend !== null
            && $this->pdfBackend !== PdfCompressor::BACKEND_NONE;
    }

    /**
     * {@see pdfReady()}, and measured recently enough to be believed at $now (#804).
     *
     * What decides whether an upload is compressed by a task rather than by
     * the upload itself: a stale « ready » from a cron that has since stopped
     * would queue work nothing will ever do, where compressing in the upload
     * at least has a chance.
     */
    public function pdfReadyAt(int $now): bool
    {
        return $this->pdfReady() && $now - $this->probedAt <= self::PDF_TRUST_SECONDS;
    }

    /**
     * The measurement in words, for a support archive: which PHP measured
     * it, when, and what it found. A report that mixes the web PHP's
     * answers with the cron's without naming which is which makes a tool
     * look missing where it is there (#804).
     *
     * @return list<string>
     */
    public function report(): array
    {
        $yesNo = static fn(?bool $value): string => $value === null ? 'pas encore mesuré' : ($value ? 'oui' : 'NON');
        $tool = !$this->pdfMeasured()
            ? 'pas encore mesuré'
            : ($this->pdfReady() ? (string) $this->pdfBackend : 'aucun');

        return [
            'Mesuré par : le PHP du cron (SAPI ' . $this->sapi . '), le '
                . gmdate('Y-m-d H:i:s', $this->probedAt) . ' UTC',
            'Exécution de commandes vérifiée (PHP du cron) : ' . ($this->shellWorks ? 'oui' : 'NON')
                . ' (' . ($this->shellFunction ?? 'aucune fonction') . ' — ' . $this->shellDetail . ')',
            'ffmpeg (PHP du cron) : ' . ($this->ffmpegPath ?? 'introuvable'),
            'ffprobe (PHP du cron) : ' . ($this->ffprobePath ?? 'introuvable'),
            'proc_open disponible (PHP du cron) : ' . $yesNo($this->pdfProcOpen),
            'Outil de compression PDF (PHP du cron) : ' . $tool,
            'PDF reçus lus dans un processus séparé (PHP du cron) : ' . $yesNo($this->pdfTextIsolated),
            'PDF sans texte transformés en image sous limite de temps (PHP du cron) : '
                . $yesNo($this->pdfRasterBounded),
            'Commandes externes limitées dans le temps (PHP du cron) : ' . $yesNo($this->commandsBounded),
            'Version de PHP (PHP du cron) : ' . ($this->runtime !== null ? $this->runtime->php : 'pas encore mesurée'),
        ];
    }

    public static function register(SettingService $settings): void
    {
        $settings->register(
            self::SETTING,
            '',
            'text',
            'Capacités d\'exécution du cron',
            'Ce que le PHP du cron sait exécuter (fonction, erreur exacte, ffmpeg, ffprobe, proc_open et outil '
                . 'de compression PDF) et ses versions de PHP, d\'OpenSSL et de cURL, en JSON, '
                . 'avec l\'heure de la mesure. Écrit par public/cron.php, lu par la '
                . 'page Santé de l\'hébergement et par la galerie. Lecture seule.',
            null,
            null,
            null,
            false,
            999
        );
    }

    /**
     * Probes and stores, unless the stored facts are younger than
     * {@see REFRESH_SECONDS}. Through the repository, like
     * {@see \Core\Scheduler\CronRunHistory::record()}, and best effort for
     * the same reason: a diagnostic must never be why a cron pass fails.
     *
     * @param (callable(int): self)|null $probe {@see probe()} unless a test says otherwise
     * @return bool whether fresh facts were stored — what the host security
     *              check's version watch waits for (issue #1632)
     */
    public static function recordIfDue(SettingRepository $repository, int $now, ?callable $probe = null): bool
    {
        try {
            $stored = $repository->findByModuleAndKey(null, self::SETTING);
            $previous = self::parse(is_array($stored) ? (string) ($stored['setting_value'] ?? '') : '');
            if ($previous !== null && $now - $previous->probedAt < self::REFRESH_SECONDS) {
                return false;
            }

            $facts = $probe !== null ? $probe($now) : self::probe($now);
            // A host's refusal message may arrive in a legacy charset: never let
            // it turn the stored facts into '' (and the throttle off with them).
            $encoded = json_encode($facts->toArray(), JSON_INVALID_UTF8_SUBSTITUTE);
            if ($encoded !== false) {
                $repository->updateValue(null, self::SETTING, $encoded);

                return true;
            }
        } catch (\Throwable) {
            // Never fatal: see the doc comment.
        }

        return false;
    }

    /** The stored facts, or null while the cron has never measured. */
    public static function read(SettingService $settings): ?self
    {
        return self::parse((string) ($settings->get(self::SETTING) ?? ''));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'probed_at' => $this->probedAt,
            'sapi' => $this->sapi,
            'shell_declared' => $this->shellDeclared,
            'shell_works' => $this->shellWorks,
            'shell_function' => $this->shellFunction,
            'shell_detail' => $this->shellDetail,
            'ffmpeg' => $this->ffmpegPath,
            'ffprobe' => $this->ffprobePath,
            'pdf_proc_open' => $this->pdfProcOpen,
            'pdf_backend' => $this->pdfBackend,
            'runtime' => $this->runtime?->toArray(),
            'pdf_text_isolated' => $this->pdfTextIsolated,
            'pdf_raster_bounded' => $this->pdfRasterBounded,
            'commands_bounded' => $this->commandsBounded,
        ];
    }

    /** A malformed row reads as « never measured » rather than throwing. */
    public static function parse(string $json): ?self
    {
        $data = json_decode($json, true);
        if (!is_array($data) || !is_int($data['probed_at'] ?? null) || $data['probed_at'] <= 0) {
            return null;
        }

        $string = static fn(mixed $value): ?string => is_string($value) && $value !== '' ? $value : null;

        return new self(
            $data['probed_at'],
            $string($data['sapi'] ?? null) ?? 'cli',
            ($data['shell_declared'] ?? false) === true,
            ($data['shell_works'] ?? false) === true,
            $string($data['shell_function'] ?? null),
            (string) ($data['shell_detail'] ?? ''),
            $string($data['ffmpeg'] ?? null),
            $string($data['ffprobe'] ?? null),
            // Absent from what was stored before #804: « not measured yet »,
            // never « proc_open is off » nor « no tool ».
            is_bool($data['pdf_proc_open'] ?? null) ? $data['pdf_proc_open'] : null,
            $string($data['pdf_backend'] ?? null),
            // Absent from what was stored before #1358: « not measured yet ».
            RuntimeVersions::fromArray($data['runtime'] ?? null),
            // Absent from what was stored before #1528: « not measured yet ».
            is_bool($data['pdf_text_isolated'] ?? null) ? $data['pdf_text_isolated'] : null,
            // Absent from what was stored before #1901: « not measured yet ».
            is_bool($data['pdf_raster_bounded'] ?? null) ? $data['pdf_raster_bounded'] : null,
            // Absent from what was stored before #1922: « not measured yet ».
            is_bool($data['commands_bounded'] ?? null) ? $data['commands_bounded'] : null,
        );
    }
}
