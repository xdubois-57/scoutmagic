<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Support;

/**
 * The `settings` keys that say which support package currently exists,
 * when it was produced, and with which log masking (ARCHITECTURE.md §8.48).
 *
 * Two settings rather than a table: exactly one package is ever kept, so a
 * table would hold at most one row and buy nothing. The generation stamp is
 * kept here rather than read back off `files.created_at` because the
 * retention rule is this feature's own, not the file store's.
 */
final class SupportPackageState
{
    public const FILE_ID = 'support_package_file_id';
    public const GENERATED_AT = 'support_package_generated_at';

    /**
     * The LogTokenRedaction::VERSION the package's logs were masked with,
     * written when it is stored. Absent on every package built before the
     * masking existed — which is exactly what makes such a package
     * recognisable as one that must not be transmitted.
     */
    public const LOG_REDACTION_VERSION = 'support_package_log_redaction_version';

    /**
     * Whether a package recorded with $storedVersion had its logs masked at
     * least as strictly as this version masks them. Anything unreadable —
     * absent, empty, not a number — is « no ».
     */
    public static function logsMaskedAtCurrentVersion(mixed $storedVersion): bool
    {
        if (is_int($storedVersion)) {
            $storedVersion = (string) $storedVersion;
        }

        return is_string($storedVersion)
            && ctype_digit($storedVersion)
            && (int) $storedVersion >= LogTokenRedaction::VERSION;
    }
}
