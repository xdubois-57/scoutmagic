<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Api;

/**
 * One movement as Api\MovementNoteImportInterface shows it to the data
 * migration module: what tells it apart from another movement of the same
 * amount, and the two fields an import may replace.
 */
final class NotedMovement
{
    public function __construct(
        public readonly int $id,
        public readonly int $accountId,
        /** `Y-m-d` */
        public readonly string $date,
        /** The other party's IBAN, normalised (no spaces, upper case), or null. */
        public readonly ?string $counterpartyIban,
        /**
         * What the bank wrote about the movement — its label, the structured
         * communication when it has one of its own — for telling two
         * movements apart, never for display.
         */
        public readonly string $bankText,
        public readonly ?int $categoryId,
        public readonly ?string $comment
    ) {
    }
}
