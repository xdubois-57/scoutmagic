<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Request\Copy;

/**
 * A copy whose archive was not written, nothing of it kept (chantier RGPD,
 * IT-11). Its {@see $failure} is one of {@see PrivacyExport::FAILURES}' codes —
 * what the copy records and its page says; the message is internal and
 * names no person, no path and no value.
 */
final class PrivacyExportBuildException extends \RuntimeException
{
    public function __construct(public readonly string $failure, ?\Throwable $previous = null)
    {
        if (!isset(PrivacyExport::FAILURES[$failure])) {
            throw new \InvalidArgumentException('Unknown copy failure: ' . $failure);
        }
        parent::__construct('The copy could not be built: ' . $failure . '.', 0, $previous);
    }
}
