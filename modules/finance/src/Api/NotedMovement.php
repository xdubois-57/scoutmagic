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
        public readonly ?string $comment,
        /**
         * Whether that category is a person's choice (`category_source =
         * manual`) — an import makes it one, so a category set by a rule,
         * the AI or a receivable is not yet « what the file says » even when
         * its id is the same.
         */
        public readonly bool $categoryIsManual = false,
        /** What the bank's statement keys it by (`finance_transactions.bank_reference`), or null. */
        public readonly ?string $bankReference = null,
        /** Its signed amount in cents, or null when the caller did not read it. */
        public readonly ?int $amountCents = null
    ) {
    }
}
