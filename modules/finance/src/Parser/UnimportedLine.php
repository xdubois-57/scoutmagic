<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Parser;

/**
 * A line of a statement the import does not write, and why — so that the
 * report can name it instead of dropping it in silence (issue #2073).
 *
 * $line is its line in the file, the header being line 1. The date and the
 * amount are only read on a line the bank accepted: a refused one never
 * happened on the account, so nothing on it is worth refusing the file for.
 */
final class UnimportedLine
{
    /** The bank wrote no « REFERENCE BANQUE », the only identifier of a line. */
    public const REASON_NO_REFERENCE = 'no_reference';

    /** The bank's own status is neither empty nor that of an accepted line (BnpParser). */
    public const REASON_STATUS = 'status';

    private function __construct(
        public readonly string $accountIban,
        public readonly string $reason,
        public readonly int $line,
        public readonly ?\DateTimeImmutable $date,
        public readonly ?float $amount,
        public readonly ?string $status
    ) {
    }

    public static function withoutReference(
        string $accountIban,
        int $line,
        \DateTimeImmutable $date,
        float $amount
    ): self {
        return new self($accountIban, self::REASON_NO_REFERENCE, $line, $date, $amount, null);
    }

    public static function withStatus(string $accountIban, int $line, string $status): self
    {
        return new self($accountIban, self::REASON_STATUS, $line, null, null, $status);
    }
}
