<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Storage\Location\Backend;

/**
 * A backend that can be handed an open file rather than a string (#2148).
 *
 * `put()` takes the whole object as a string, which is a fatal for a film
 * on a 128 MB `memory_limit`. A storage that cannot be appended to
 * ({@see ResumableUploadBackend}) can still read from a stream: the S3
 * client and a WebDAV `PUT` both send what they read as they read it.
 * Callers never use this directly: {@see \Core\Storage\Location\FileTransfer::upload()}
 * picks the way each storage is written to.
 */
interface StreamWritableBackend extends StorageBackendInterface
{
    /**
     * Stores the $sizeBytes bytes read from $stream under $key, replacing
     * what was there. The stream is read from its current position and is
     * not closed.
     *
     * @param resource $stream
     */
    public function putStream(string $key, $stream, int $sizeBytes, string $mimeType): void;
}
