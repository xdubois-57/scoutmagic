<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Documents\Task;

use Core\File\FileRepository;
use Core\Pdf\PdfCompressor;
use Core\Scheduler\TaskContext;
use Core\Scheduler\TaskHandlerInterface;
use Modules\Documents\Repository\DocumentVersionRepository;
use Modules\Documents\Service\AtomicFileReplacer;

/**
 * Background PDF compression of a shared document's file
 * (documents/compress_document, scheduled by Service\DocumentService when
 * the CRON's PHP is known to compress, #804).
 *
 * It runs in the cron's PHP, which is the point: the web PHP of a shared
 * host may be forbidden to launch any program while the cron's compresses
 * very well, and the upload used to decide in the web request.
 *
 * - **The original is served until this runs, then replaced IN PLACE**: same
 *   file id, so /documents/{slug} and /files/{id} stay valid. The shortfall
 *   against the old synchronous path — a compressed file « from the first
 *   second » — is the price of working on such a host.
 * - **The replacement is atomic**: written beside the file then renamed over
 *   it, so a download in progress receives the old file whole or the new one
 *   whole, never a truncated one.
 * - **It stops without an error** when there is nothing to do: the file is
 *   gone, is not a PDF, is a past version (compressing a version nobody can
 *   download is wasted work), no tool answers, or there is no gain. The
 *   uncompressed file is a perfectly good file.
 * - Quality is {@see PdfCompressor::QUALITY_BALANCED}, as before.
 */
class CompressDocumentHandler implements TaskHandlerInterface
{
    /**
     * Optional injectable override, same precedent as
     * Core\Member\Task\CompressSectionDocumentHandler: lets a test run this
     * handler's branching without a real Ghostscript. Production leaves it
     * null and gets a real PdfCompressor.
     */
    public function __construct(private ?PdfCompressor $compressorOverride = null)
    {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload, TaskContext $context): void
    {
        $fileId = (int) ($payload['file_id'] ?? 0);
        if ($fileId <= 0) {
            return;
        }

        $pdo = $context->connection->getPdo();
        $files = new FileRepository($pdo);
        $file = $files->findById($fileId);
        if ($file === null || $file->mimeType !== 'application/pdf') {
            return;
        }
        if ((new DocumentVersionRepository($pdo))->versionNumberOf($fileId) !== null) {
            return;
        }

        $path = $context->storagePath . '/' . $file->relativePath;
        $content = @file_get_contents($path);
        if ($content === false) {
            $this->skipped($context, $fileId, 'file_unreadable');

            return;
        }

        $compressor = $this->compressorOverride ?? new PdfCompressor($context->storagePath . '/temp');
        $backend = $compressor->detectBackend();
        if ($backend === PdfCompressor::BACKEND_NONE) {
            // The task is only queued once the cron's PHP is known to
            // compress: no tool now is a change worth finding afterwards.
            $this->skipped($context, $fileId, 'no_backend');

            return;
        }
        $compressed = $compressor->compress($content, $backend, PdfCompressor::QUALITY_BALANCED);
        // PdfCompressor::compress() answers null both when the tool fails and
        // when its output is no smaller, and the second is the ordinary case
        // of a PDF that is already compact: the original is a perfectly good
        // file, so neither is reported (a warning per incompressible PDF
        // would bury the ones that matter).
        if ($compressed === null || strlen($compressed) >= strlen($content)) {
            return;
        }
        if (!AtomicFileReplacer::replace($path, $compressed)) {
            $this->skipped($context, $fileId, 'replace_failed');

            return;
        }
        try {
            $files->updateSizeBytes($fileId, strlen($compressed));
        } catch (\Throwable $e) {
            // The disk would hold the compressed copy while the row — and the
            // ETag built from it — keeps the original size (issue #1243): the
            // original goes back, and the journal says so.
            $restored = AtomicFileReplacer::replace($path, $content);
            $context->journal->log(
                'documents',
                'document_compression_undone',
                $restored ? 'warning' : 'error',
                $restored
                    ? 'Compression d\'un document annulée : sa taille n\'a pas pu être enregistrée.'
                    : 'Compression d\'un document : sa taille n\'a pas pu être enregistrée et le fichier d\'origine '
                        . 'n\'a pas pu être remis en place.',
                ['file_id' => $fileId, 'restored' => $restored, 'cause' => $e::class]
            );

            return;
        }

        $context->journal->log(
            'documents',
            'document_compressed',
            'info',
            'Document partagé compressé',
            ['file_id' => $fileId, 'size_before' => strlen($content), 'size_after' => strlen($compressed)]
        );
    }

    /**
     * The task was asked for and did nothing for a reason somebody may have
     * to find afterwards (the twin of Core\Member\Task\
     * CompressSectionDocumentHandler's `section_document_compression_skipped`).
     * `$reason` is a closed code, never a file name or a path; the document
     * is named by its id, or null once nothing points at the file any more.
     */
    private function skipped(TaskContext $context, int $fileId, string $reason): void
    {
        $stmt = $context->connection->getPdo()->prepare('SELECT id FROM documents WHERE file_id = ?');
        $stmt->execute([$fileId]);
        $documentId = $stmt->fetchColumn();

        $context->journal->log(
            'documents',
            'document_compression_skipped',
            'warning',
            'Compression d\'un document non effectuée',
            [
                'document_id' => $documentId === false ? null : (int) $documentId,
                'file_id' => $fileId,
                'reason' => $reason,
            ]
        );
    }
}
