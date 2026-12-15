<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Request\Copy;

/**
 * A copy cleared for download but not yet spent (issue #1748).
 *
 * `PrivacyExportService::beginDownload()` has checked that the copy can be
 * downloaded and dated its archive, and hands the archive's path where it
 * lies — the copy still names it, nothing is claimed. {@see claim()} is the
 * single-use step: it marks the copy downloaded, forgets the archive's name
 * and moves the file aside for sending. It is called once the transfer is
 * certain to leave, so a transfer that the installed application refuses
 * (Core\File\Held\InstalledAppFileInterceptor) spends nothing.
 */
final class PrivacyExportDownload
{
    private bool $claimed = false;

    /**
     * @param \Closure(): string $claim the service's claim: the path to send, or a PrivacyExportException
     */
    public function __construct(private readonly string $path, private readonly \Closure $claim)
    {
    }

    /** The archive where it lies, for its size: not the file to stream. */
    public function path(): string
    {
        return $this->path;
    }

    /**
     * Spends the copy: the path of the archive moved aside, for the caller
     * to send and delete.
     *
     * @throws PrivacyExportException when the copy was spent or deleted meanwhile
     */
    public function claim(): string
    {
        if ($this->claimed) {
            throw new PrivacyExportException(
                'Cette copie vient d\'être téléchargée ou supprimée : elle ne peut l\'être qu\'une fois. '
                    . 'Préparez-en une nouvelle si nécessaire.'
            );
        }
        $this->claimed = true;

        return ($this->claim)();
    }
}
