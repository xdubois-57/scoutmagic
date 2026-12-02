<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy;

/**
 * What one module on disk declares in its manifest's `privacy` section,
 * and whether it is enabled right now — one row of
 * {@see ModulePrivacySource::modulePrivacyEntries()}.
 *
 * `unreadable` is set when the manifest itself could not be read: the
 * module may well hold personal data, and nothing can ask it. That is a
 * failure to report, never a module to skip in silence.
 */
final class ModulePrivacyEntry
{
    /**
     * @param class-string|string|null $declarationsClass
     * @param class-string|string|null $dataProviderClass
     */
    public function __construct(
        public readonly string $moduleId,
        public readonly string $moduleName,
        public readonly bool $enabled,
        public readonly ?string $declarationsClass,
        public readonly ?string $dataProviderClass,
        public readonly bool $unreadable = false
    ) {
    }
}
