<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Presences\Service;

use Modules\Presences\Repository\FamilyNote;

/**
 * What the family said about one animé at one meeting (#1713), as the
 * staff's screens show it: the note itself, and the names of whoever gave
 * the excuse and wrote the word (D8) — resolved once by
 * FamilySideReader, so a template never looks an account up.
 *
 * Only ever built for a screen the section's staff is already allowed
 * through (the sheet, an animé's page): the word it carries is never
 * shown anywhere else (D15).
 */
final class FamilySide
{
    public function __construct(
        public readonly FamilyNote $note,
        /** Null when the account has no name, or was erased since. */
        public readonly ?string $excusedByName,
        public readonly ?string $commentByName
    ) {
    }
}
