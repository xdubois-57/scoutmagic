<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Service;

use Modules\Finance\Parser\UnimportedLine;
use Modules\Finance\Repository\Account;
use Modules\Finance\Repository\StatementImport;

/**
 * One site account's share of an imported file.
 *
 * $balanceDiscrepancy is the difference (provided balance minus the
 * balance calculated from the previous checkpoint + transactions, before
 * this import's new checkpoint was created) — null when no balance was
 * provided, or when nothing on record says what it was on that day (the
 * account's first import).
 *
 * $unimported holds the account's lines the file carries and the import did
 * not write (issue #2073), in the file's order.
 *
 * $linesRedated counts the lines already known whose date the file changed,
 * and $typedAdjustments what that moved into (or out of) each balance typed
 * by hand, with its date — empty when nothing crossed one. $redatedLines
 * names each of those lines, with its date before and after (issue #2101).
 *
 * $labelsRepaired counts the lines already known whose label a spreadsheet
 * had rounded and the file gave back exactly; $labelsToCheck the ones still
 * rounded because the file's label does not round to it (issue #2159).
 */
final class AccountImportOutcome
{
    /**
     * @param list<UnimportedLine> $unimported
     * @param list<array{date: string, amount: float}> $typedAdjustments
     * @param list<array{id: int, from: string, to: string, amount: float}> $redatedLines
     */
    public function __construct(
        public readonly Account $account,
        public readonly StatementImport $statementImport,
        public readonly ?float $balanceDiscrepancy = null,
        public readonly array $unimported = [],
        public readonly int $linesRedated = 0,
        public readonly array $typedAdjustments = [],
        public readonly array $redatedLines = [],
        public readonly int $labelsRepaired = 0,
        public readonly int $labelsToCheck = 0
    ) {
    }

    /**
     * The lines the bank gave no « REFERENCE BANQUE »: nothing identifies
     * them, so each is named to the treasurer.
     *
     * @return list<UnimportedLine>
     */
    public function linesWithoutReference(): array
    {
        return array_values(array_filter(
            $this->unimported,
            static fn (UnimportedLine $line): bool => $line->reason === UnimportedLine::REASON_NO_REFERENCE
        ));
    }

    /**
     * How many lines each status other than « Accepté » left out.
     *
     * @return list<array{status: string, lines: int}> in the file's order
     */
    public function linesByRefusedStatus(): array
    {
        $byStatus = [];
        foreach ($this->unimported as $line) {
            if ($line->status !== null) {
                $byStatus[$line->status] = ($byStatus[$line->status] ?? 0) + 1;
            }
        }

        $counts = [];
        foreach ($byStatus as $status => $lines) {
            $counts[] = ['status' => (string) $status, 'lines' => $lines];
        }

        return $counts;
    }

    /**
     * Not one line the bank accepted could be identified — which is not the
     * same news as « tout était déjà importé ». A line it refused could not
     * have been imported anyway.
     */
    public function isEntirelyWithoutReference(): bool
    {
        $withoutReference = count($this->linesWithoutReference());

        return $withoutReference > 0
            && $withoutReference + array_sum(array_column($this->linesByRefusedStatus(), 'lines'))
                === $this->statementImport->linesTotal;
    }
}
