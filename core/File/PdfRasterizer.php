<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\File;

use Core\Journal\JournalService;
use Core\System\ExecutableLocator;
use Core\System\ShellExecutor;

/**
 * Renders a PDF's first page as a JPEG — the fallback for a PDF with no
 * embedded text layer (PdfTextExtractor returned null: a scanned or
 * photographed receipt saved as PDF), so it can go through the same
 * image-based OCR path as a real photo upload. Requires the imagick
 * extension and Ghostscript; a missing/failed setup degrades to null like
 * any other extraction failure — a caller such as
 * Modules\Finance\Task\ExtractReceiptDataHandler never blocks a
 * receipt's normal (manual) use on this succeeding.
 *
 * **The page is drawn by Ghostscript run on its own, under a time limit**
 * (issue #1901), never by ImageMagick's PDF delegate. The PDF arrives by
 * e-mail from anybody, and a 9 KB file whose objects draw each other twice
 * over forty levels keeps Ghostscript busy for longer than anyone waits:
 * the delegate runs inside the PHP process that asked, with no limit, so
 * the scheduler pass — which holds the « one pass at a time » lock — stood
 * still with it. `Core\System\ShellExecutor` runs the command under
 * `timeout`, which stops the whole process group, Ghostscript included; a
 * PDF that overruns is refused (null, journalled), never waited for.
 * ImageMagick only reads back the PNG Ghostscript wrote, under an explicit
 * `png:` prefix so no delegate is ever consulted for it.
 *
 * **Where the limit cannot be had** — no working `timeout`, no way to run a
 * command, no Ghostscript — nothing is rasterized: a render that cannot be
 * stopped is worse than no thumbnail. {@see isBounded()} is what Santé de
 * l'hébergement reports.
 */
class PdfRasterizer
{
    private const RESOLUTION_DPI = 150;
    private const JPEG_QUALITY = 80;

    /**
     * How long Ghostscript may draw one page. The first page of a receipt
     * takes well under a second; a few seconds is a generous ceiling, and
     * the caller may be a web request (the thumbnail of a PDF).
     */
    public const TIMEOUT_SECONDS = 10;

    /**
     * What Ghostscript may write: the `ulimit -f` of its shell, in blocks
     * of 512 bytes (128 MB). A page declared huge and nearly blank still
     * ends, with a refused file and not a full disk.
     */
    private const MAX_OUTPUT_BLOCKS = 262144;

    public function __construct(
        private ?JournalService $journal = null,
        /** How long Ghostscript may run; shorter only in tests. */
        private int $timeoutSeconds = self::TIMEOUT_SECONDS
    ) {
    }

    /**
     * Whether this host can rasterize a PDF at all, with the time limit:
     * the imagick extension, a command that can be stopped, and Ghostscript.
     */
    public function isBounded(): bool
    {
        return class_exists(\Imagick::class)
            && ShellExecutor::isBounded()
            && ExecutableLocator::find('gs') !== null;
    }

    /**
     * @param array<string, int|string> $context identifiers for the journal
     *        line of a PDF that overran its limit — a message and an
     *        attachment id, never its content
     * @return string|null the JPEG, or null when the PDF cannot be drawn
     *         (malformed, too heavy, or no way to draw it here)
     */
    public function firstPageToJpeg(string $pdfContent, array $context = []): ?string
    {
        if (!$this->isBounded()) {
            return null;
        }
        $ghostscript = ExecutableLocator::find('gs');
        if ($ghostscript === null) {
            return null;
        }

        $tmpPath = tempnam(sys_get_temp_dir(), 'pdf_rasterize_');
        $pngPath = tempnam(sys_get_temp_dir(), 'pdf_rasterize_');
        if ($tmpPath === false || $pngPath === false) {
            $this->discard($tmpPath, $pngPath);

            return null;
        }

        try {
            if (file_put_contents($tmpPath, $pdfContent) === false) {
                return null;
            }

            $drawn = $this->draw($ghostscript, $tmpPath, $pngPath, strlen($pdfContent), $context);
            if (!$drawn) {
                return null;
            }

            return $this->toJpeg($pngPath);
        } catch (\Throwable) {
            return null;
        } finally {
            $this->discard($tmpPath, $pngPath);
        }
    }

    /**
     * Ghostscript, once, on the first page, under the limit. False when it
     * did not leave a picture: malformed input, an overrun (journalled) or
     * a refusal to write that much.
     *
     * @param array<string, int|string> $context
     */
    private function draw(string $ghostscript, string $pdfPath, string $pngPath, int $bytes, array $context): bool
    {
        // `ulimit -f` first, in the same shell: a shell that refuses it
        // does not stop the render, only the cap on what it writes. SAFER
        // keeps the document from reading or writing anything else, and
        // png16m draws on white (a page with a transparent background came
        // out black through JPEG, #1342).
        $command = 'ulimit -f ' . self::MAX_OUTPUT_BLOCKS . ' 2>/dev/null; '
            . escapeshellarg($ghostscript)
            . ' -dSAFER -dBATCH -dNOPAUSE -dQUIET -dFirstPage=1 -dLastPage=1'
            . ' -sDEVICE=png16m -dTextAlphaBits=4 -dGraphicsAlphaBits=4'
            . ' -r' . self::RESOLUTION_DPI
            . ' ' . escapeshellarg('-sOutputFile=' . $pngPath)
            . ' ' . escapeshellarg($pdfPath) . ' 2>&1';

        $result = ShellExecutor::run($command, $this->timeoutSeconds);

        if ($result['returnCode'] === ShellExecutor::TIMED_OUT_RETURN_CODE) {
            $this->refused($bytes, $context);

            return false;
        }

        return $result['returnCode'] === 0 && (int) @filesize($pngPath) > 0;
    }

    /**
     * Onto white FIRST, then JPEG (#1342) — the PNG is already opaque, the
     * flattening stays as the guarantee. Read under the same ceilings as
     * ever: a page declared huge is refused here, as a thrown limit.
     */
    private function toJpeg(string $pngPath): string
    {
        $imagick = new \Imagick();

        // Bound what the picture may consume once read (audit M7/M8). These
        // are size limits, so re-setting them per call is idempotent —
        // deliberately NOT RESOURCETYPE_TIME, which ImageMagick tracks
        // cumulatively for the whole process and would eventually abort
        // every rasterization in a long-running worker (the time is
        // bounded where it matters, around Ghostscript).
        $imagick->setResourceLimit(\Imagick::RESOURCETYPE_MEMORY, 256 * 1024 * 1024);
        $imagick->setResourceLimit(\Imagick::RESOURCETYPE_MAP, 512 * 1024 * 1024);
        $imagick->setResourceLimit(\Imagick::RESOURCETYPE_DISK, 1024 * 1024 * 1024);
        $imagick->setResourceLimit(\Imagick::RESOURCETYPE_WIDTH, 20000);
        $imagick->setResourceLimit(\Imagick::RESOURCETYPE_HEIGHT, 20000);

        $imagick->readImage('png:' . $pngPath);

        // A page whose background is transparent — a scan or photo exported
        // with a mask — has its transparent pixels stored as black, and JPEG
        // keeps no alpha: flatten onto white before converting.
        $imagick->setImageBackgroundColor('white');
        $page = $imagick->mergeImageLayers(\Imagick::LAYERMETHOD_FLATTEN);
        $page->setImageAlphaChannel(\Imagick::ALPHACHANNEL_REMOVE);
        $page->setImageFormat('jpeg');
        $page->setImageCompressionQuality(self::JPEG_QUALITY);

        return $page->getImageBlob();
    }

    /**
     * One `warning` line for a PDF that overran its limit: the limit, the
     * size and the caller's identifiers. Never the content.
     *
     * @param array<string, int|string> $context
     */
    private function refused(int $bytes, array $context): void
    {
        if ($this->journal === null) {
            return;
        }

        try {
            $this->journal->log(
                'core',
                'pdf_rasterization_refused',
                'warning',
                'Un PDF n\'a pas pu être transformé en image : son rendu a été arrêté (fichier piégé ou trop '
                    . 'lourd à dessiner).',
                ['seconds' => $this->timeoutSeconds, 'bytes' => $bytes] + $context
            );
        } catch (\Throwable) {
            // A journal that cannot be written must not turn a refused PDF
            // into a failed pass — which is what this class exists to stop.
        }
    }

    private function discard(string|false $first, string|false $second): void
    {
        foreach ([$first, $second] as $path) {
            if ($path !== false) {
                @unlink($path);
            }
        }
    }
}
