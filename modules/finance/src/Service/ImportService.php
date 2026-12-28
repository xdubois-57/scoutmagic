<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Service;

use Core\Config\ScoutYearService;
use Core\Config\SettingService;
use Core\Security\EncryptionService;
use Core\Service\DateInput;
use Modules\Finance\Api\FinanceException;
use Modules\Finance\Parser\BankStatementParserFactory;
use Modules\Finance\Parser\ClosingBalance;
use Modules\Finance\Parser\SpreadsheetRounding;
use Modules\Finance\Parser\StatementLine;
use Modules\Finance\Parser\UnimportedLine;
use Modules\Finance\Repository\Account;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\BalanceCheckpoint;
use Modules\Finance\Repository\BalanceCheckpointRepository;
use Modules\Finance\Repository\FiscalYear;
use Modules\Finance\Repository\FiscalYearRepository;
use Modules\Finance\Repository\StatementImport;
use Modules\Finance\Repository\StatementImportRepository;
use Modules\Finance\Repository\KnownMovement;
use Modules\Finance\Repository\TransactionRepository;

/**
 * Bank statement import — one uploaded file, split across the site's
 * accounts by the IBANs the file itself carries (issue #511, IT-01). There
 * is no account to choose: each line joins the account whose IBAN it was
 * booked on, looked up via blind index, so a wrong destination is not
 * caught any more — it cannot happen.
 *
 * An IBAN no site account carries is set aside and named in the result,
 * never the occasion to create an account; so is one whose account the
 * uploader may not use, or that is not active. Everything else is
 * all-or-nothing: the per-line loop over EVERY account runs inside a single
 * DB transaction (same precedent as Core\Import\DeskImportService::import()),
 * because a file half-spread across three accounts could not be untangled,
 * and every check that can refuse the file — a date no scout year covers, a
 * missing opening balance — runs before the first write.
 *
 * The format is detected from the file itself unless the uploader chose
 * one, which the screen only offers after detection failed.
 *
 * Per account: auto-categorization per line, deduplication, a balance
 * checkpoint when a balance is known, and one statement import bookkeeping
 * row, the rows of one file sharing its upload id. The balance comes from
 * the file whenever the format states it (CODA) — a file covering three
 * accounts could never ask a form for three — and is typed by hand for a
 * format that does not (the BNP CSV): required on an account's first import,
 * optional afterwards, where it corrects the balance (issue #2113) — save for
 * a file bringing new lines dated on or before the latest reference balance,
 * which needs it (issue #2147).
 *
 * What follows the commit — matching the new credits to receivables and to
 * pending receipts, scheduling the categorization pass — is protected step
 * by step (issue #1455): the statement is in, and a failure there is a
 * warning on the result page and a journal line, never an error page that
 * tells the treasurer the import failed when it did not.
 */
class ImportService
{
    /** The steps after the commit, as the result page and the journal name them. */
    public const STEP_RECONCILE = 'reconcile';
    public const STEP_RECEIPT_MATCHING = 'receipt_matching';
    public const STEP_CATEGORIZATION = 'categorization';

    public function __construct(
        private \PDO $pdo,
        private EncryptionService $encryption,
        private BankStatementParserFactory $parserFactory,
        private AccountRepository $accountRepository,
        private TransactionRepository $transactionRepository,
        private BalanceCheckpointRepository $checkpointRepository,
        private StatementImportRepository $statementImportRepository,
        private FiscalYearRepository $fiscalYearRepository,
        private CategoryRuleEngine $categoryRuleEngine,
        private BalanceService $balanceService,
        private ReceiptMatchingService $receiptMatchingService,
        private BulkCategorizationService $bulkCategorizationService,
        private ReceivableAllocationService $allocationService,
        private SettingService $settings,
        private FinanceJournal $journal = new FinanceJournal(),
        /** The day the re-dating bound is judged from; the real one unless a test fixes it. */
        private ?\DateTimeImmutable $today = null
    ) {
    }

    /**
     * Every import of one account, newest first — the « Historique des
     * imports » screen. The caller has settled that the account is one the
     * session may see; this reads nothing else.
     *
     * @return StatementImport[]
     */
    public function historyForAccount(int $accountId): array
    {
        return $this->statementImportRepository->findByAccountId($accountId);
    }

    /**
     * $mayImportInto answers "may this upload write into that account" —
     * the caller's own visibility rule (the controller passes the finance
     * account visibility of the signed-in role). An account it refuses is
     * skipped, like an unknown IBAN.
     *
     * $bankCode null detects the format from the file.
     *
     * $balance is a balance typed by hand, accepted only for a format that
     * states none, for the single account the file covers. The account's
     * first import needs one, and so does a file bringing new lines dated on
     * or before its latest reference balance (issue #2147).
     *
     * Every refusal is journaled (`statement_import_refused`, its reason
     * code only), and so is every import that went through
     * (`statement_imported`), by the uploader's account.
     *
     * @param \Closure(Account): bool $mayImportInto
     * @throws StatementFormatNotRecognized when detection finds no format
     * @throws FinanceException on a malformed file, a date no scout year
     *                           covers, a missing balance, or a typed balance
     *                           the file does not need
     */
    public function import(
        ?string $bankCode,
        string $filePath,
        string $originalFilename,
        ?float $balance,
        ?int $importedBy,
        \Closure $mayImportInto
    ): ImportResult {
        try {
            $bankCode ??= $this->parserFactory->detect($filePath) ?? throw new StatementFormatNotRecognized();
            $parser = $this->parserFactory->create($bankCode);

            $fileIbans = $parser->extractAccountIbans($filePath);
            $lines = $parser->parse($filePath);
            $unimportedLines = $parser->unimportedLines($filePath);
            $fileBalances = $parser->closingBalances($filePath);

            /** @var array<string, StatementLine[]> $linesByIban */
            $linesByIban = array_fill_keys($fileIbans, []);
            foreach ($lines as $line) {
                self::assertDeclared($line->accountIban, $linesByIban);
                $linesByIban[$line->accountIban][] = $line;
            }

            /** @var array<string, list<UnimportedLine>> $unimportedByIban */
            $unimportedByIban = array_fill_keys($fileIbans, []);
            foreach ($unimportedLines as $line) {
                self::assertDeclared($line->accountIban, $unimportedByIban);
                $unimportedByIban[$line->accountIban][] = $line;
            }

            /** @var array<string, Account> $targets */
            $targets = [];
            $skipped = [];
            foreach ($linesByIban as $iban => $accountLines) {
                [$account, $reason] = $this->resolveAccount((string) $iban, $mayImportInto);
                if ($account === null) {
                    $lineCount = count($accountLines) + count($unimportedByIban[$iban]);
                    $skipped[] = new SkippedAccount((string) $iban, $reason, $lineCount);
                    continue;
                }
                $targets[(string) $iban] = $account;
            }

            $this->assertEveryDateHasAScoutYear($targets, $linesByIban, $unimportedByIban);
            $this->assertEveryDateIsWithinRetention($targets, $linesByIban, $unimportedByIban);
            $this->assertNoMovementIsMovedTooFarBack($targets, $linesByIban);

            /** @var array<string, bool> $firstImports */
            $firstImports = [];
            foreach ($targets as $iban => $account) {
                $firstImports[$iban] = !$this->checkpointRepository->hasAnyForAccount($account->id);
            }

            $balances = $this->balancesFor($targets, $firstImports, $fileBalances, $balance);

            $uploadId = bin2hex(random_bytes(16));
            $written = [];

            $this->pdo->beginTransaction();

            try {
                // Two imports typing a balance for the same day would each
                // find none there and leave two references.
                $this->accountRepository->lockAll(
                    array_values(array_map(static fn (Account $account): int => $account->id, $targets))
                );
                if ($balance === null && !$parser->statesBalances() && count($targets) === 1) {
                    $iban = (string) array_key_first($targets);
                    $this->assertNoLateLineNeedsABalance(
                        $targets[$iban],
                        $linesByIban[$iban],
                        $unimportedByIban[$iban]
                    );
                }
                foreach ($targets as $iban => $account) {
                    $written[] = $this->importAccountLines(
                        $account,
                        $linesByIban[$iban],
                        $unimportedByIban[$iban],
                        $balances[$iban] ?? null,
                        $bankCode,
                        $originalFilename,
                        $uploadId,
                        $importedBy
                    );
                }

                $this->pdo->commit();
            } catch (\Throwable $e) {
                $this->pdo->rollBack();
                throw $e;
            }

            $outcomes = [];
            foreach ($written as [
                $account, $statementImportId, $discrepancy, $unimported, $redated, $adjustments, $repaired, $toCheck,
            ]) {
                $statementImport = $this->statementImportRepository->findById($statementImportId);
                \assert($statementImport !== null);
                $outcomes[] = new AccountImportOutcome(
                    $account,
                    $statementImport,
                    $discrepancy,
                    $unimported,
                    count($redated),
                    $adjustments,
                    $redated,
                    $repaired,
                    $toCheck
                );
            }

            $importId = $written !== [] ? $uploadId : null;
            $summary = new ImportResult($outcomes, $skipped);
            $this->journal->statementImported($importId, $summary, $importedBy);

            $failedSteps = [];
            $followUp = function (string $step, int $accountId, \Closure $work) use (
                &$failedSteps,
                $importId,
                $importedBy
            ): void {
                try {
                    $work();
                } catch (\Throwable $e) {
                    $failedSteps[$step] = true;
                    $this->journal->statementImportFollowupFailed($importId, $accountId, $step, $e, $importedBy);
                }
            };

            foreach ($outcomes as $outcome) {
                $accountId = $outcome->account->id;

                // The freshly-imported credits are matched against the
                // receivables waiting for them, and the allocations written
                // down. Deliberately after the commit and outside it: a
                // failure here must not roll back a statement that imported
                // correctly, and the nightly Task\ReconcileReceivablesHandler
                // picks up whatever a failure left undone. Idempotent, so a
                // re-imported statement — whose lines were all skipped one
                // level down — writes nothing.
                $followUp(
                    self::STEP_RECONCILE,
                    $accountId,
                    fn () => $this->allocationService->reconcileAccount($accountId)
                );

                // Newly-imported movements may complete a match for a
                // receipt that was uploaded before this statement existed —
                // re-attempt matching for every still-pending receipt on
                // this account now that they do.
                $followUp(
                    self::STEP_RECEIPT_MATCHING,
                    $accountId,
                    fn () => $this->receiptMatchingService->matchPendingReceiptsForAccount($accountId)
                );
            }

            // Regular rules already ran inline per line; this catches
            // anything they didn't (in particular the AI rule, deliberately
            // never run inline — see Service\BulkCategorizationService's own
            // doc comment) the same way the config page's "Exécuter les
            // règles" button does, without making this request wait for it.
            // Skipped when nothing new was actually inserted (e.g. a
            // re-imported, fully-duplicate statement) — and silently
            // skipped, not surfaced as an error, when a run is already in
            // progress; whichever run happens next will still pick these up.
            if ($summary->linesNew() > 0) {
                $followUp(
                    self::STEP_CATEGORIZATION,
                    $outcomes[0]->account->id,
                    fn () => $this->bulkCategorizationService->scheduleBackgroundRun()
                );
            }

            return new ImportResult($outcomes, $skipped, array_keys($failedSteps));
        } catch (FinanceException $e) {
            // Every FinanceException reaching here was thrown before the
            // commit — the steps after it are caught one by one above — so
            // nothing of the file was written.
            $this->journal->statementImportRefused(StatementImportRefused::reasonOf($e), $importedBy);
            throw $e;
        } finally {
            // The uploaded file is a temporary file holding bank data —
            // never kept around beyond the request that processes it,
            // success or failure.
            if (is_file($filePath)) {
                @unlink($filePath);
            }
        }
    }

    /**
     * @param array<string, mixed> $byIban keyed by the IBANs the file announces
     * @throws FinanceException
     */
    private static function assertDeclared(string $iban, array $byIban): void
    {
        if (!array_key_exists($iban, $byIban)) {
            // A parser contract violation, not a user error: the line
            // claims an account the file never announced.
            throw new FinanceException(
                'Le fichier de relevé est incohérent : une ligne appartient à un compte non déclaré.'
            );
        }
    }

    /**
     * Writes one account's lines, its checkpoint and its bookkeeping row.
     * Runs inside import()'s transaction.
     *
     * @param StatementLine[] $lines
     * @param list<UnimportedLine> $unimported
     * @return array{
     *     0: Account, 1: int, 2: ?float, 3: list<UnimportedLine>,
     *     4: list<array{id: int, from: string, to: string, amount: float}>,
     *     5: list<array{date: string, amount: float}>, 6: int, 7: int
     * } the account, its statement import id, its balance discrepancy, its
     *         lines left out, the known ones that changed date and what that
     *         moved in the balances typed before, the rounded labels
     *         repaired and the ones left to check (issue #2159)
     */
    private function importAccountLines(
        Account $account,
        array $lines,
        array $unimported,
        ?ImportBalance $balance,
        string $bankCode,
        string $originalFilename,
        string $uploadId,
        ?int $importedBy
    ): array {
        $linesNew = 0;
        $linesDuplicate = 0;
        $labelsRepaired = 0;
        $labelsToCheck = 0;
        /** @var list<array{id: int, from: string, to: string, amount: float}> $redated */
        $redated = [];
        $seen = [];

        $latestDate = self::latestDate($lines, $unimported);

        foreach ($lines as $line) {
            $dateStr = $line->transactionDate->format('Y-m-d');

            // Checked for every line before the transaction opened.
            $fiscalYear = $this->fiscalYearRepository->findForDate($dateStr);
            \assert($fiscalYear !== null);

            $known = $this->transactionRepository->insertOrSkip(
                $account->id,
                $fiscalYear->id,
                $line->bankReference,
                $dateStr,
                $line->label,
                $line->amount,
                $this->categoryRuleEngine->apply($line),
                $line->counterpartyName,
                $line->counterpartyAccount,
                $line->extraDetails,
                $line->structuredCommunication
            );

            if ($known === null) {
                $linesNew++;
            } else {
                $linesDuplicate++;
                // A label a spreadsheet rounded, imported before such files
                // were refused (issue #2159): the bank's original repairs it
                // when its digits round to what was kept — the same payment,
                // the first line of its reference. Any other label stays.
                if (!isset($seen[$line->bankReference]) && self::isSamePayment($known, $line)) {
                    $repair = $this->repairRoundedLabel($known->id, $line->label);
                    $labelsRepaired += (int) ($repair === true);
                    $labelsToCheck += (int) ($repair === false);
                }
                // The bank corrected its day (issue #2073). One reference
                // twice in a file answers with its first line only, or each
                // import would swing the date between the two. A different
                // amount is a different payment: older imports took for the
                // bank's a reference the payer had typed.
                if (
                    $known->transactionDate !== $dateStr
                    && !isset($seen[$line->bankReference])
                    && self::isSamePayment($known, $line)
                ) {
                    $from = $this->changeDate($known->id, $line, $fiscalYear);
                    if ($from !== null) {
                        $redated[] = [
                            'id' => $known->id, 'from' => $from, 'to' => $dateStr, 'amount' => $known->amount,
                        ];
                    }
                }
            }
            $seen[$line->bankReference] = true;
        }

        $typedAdjustments = $this->adjustTypedBalances($account->id, $bankCode, $redated);

        // Nothing dated in the file, only lines the bank refused: today would
        // be a guess, and could replace a reference already there.
        if (
            $balance !== null && $balance->date === null && $latestDate === null
            && $this->checkpointRepository->hasAnyForAccount($account->id)
        ) {
            throw new StatementImportRefused(
                'Ce relevé ne contient aucune opération acceptée : le solde saisi n\'aurait pas de date.'
                . ' Laissez le champ « Solde après ce relevé » vide, ou importez un relevé avec des opérations.',
                StatementImportRefused::REASON_UNEXPECTED_BALANCE
            );
        }

        // A balance the file states holds on its own date; a typed one, on
        // the day of the statement's last line.
        $checkpointDate = $balance !== null && $balance->date !== null
            ? $balance->date->format('Y-m-d')
            : ($latestDate ?? (new \DateTimeImmutable('today'))->format('Y-m-d'));

        $balanceDiscrepancy = null;
        if ($balance !== null) {
            // Compared as-of the new checkpoint's own date, using only what
            // was known before it — the ledger's own opinion of the balance
            // on that day, null when nothing says it yet (a first import).
            $this->balanceService->forgetAccount($account->id);
            $calculatedBalance = $this->balanceService->getBalanceAt(
                $account,
                DateInput::requireFromStorage($checkpointDate, 'import checkpoint date')
            );
            if ($calculatedBalance !== null && abs($calculatedBalance - $balance->amount) > 0.005) {
                $balanceDiscrepancy = round($balance->amount - $calculatedBalance, 2);
            }

            // The same file imported twice states the same balance on the
            // same date: one checkpoint says it, a second would only be
            // noise in the account's history.
            $existing = $this->checkpointRepository->findClosestBefore($account->id, $checkpointDate);
            $alreadyKnown = $existing !== null && $existing->checkpointDate === $checkpointDate
                && abs($existing->balance - $balance->amount) < 0.005;
            if (!$alreadyKnown && $balance->date === null) {
                $this->checkpointRepository->replaceWithTyped(
                    $account->id,
                    $checkpointDate,
                    $balance->amount,
                    $bankCode
                );
                // It says what the balance is on that day: nothing is left
                // of what a date moved in the one it takes the place of.
                $typedAdjustments = array_values(array_filter(
                    $typedAdjustments,
                    static fn (array $adjustment): bool => $adjustment['date'] !== $checkpointDate
                ));
            } elseif (!$alreadyKnown) {
                $this->checkpointRepository->create(
                    $account->id,
                    $checkpointDate,
                    $balance->amount,
                    BalanceCheckpoint::SOURCE_IMPORT
                );
            }
        }

        $statementImportId = $this->statementImportRepository->create(
            $account->id,
            $bankCode,
            $originalFilename,
            count($lines) + count($unimported),
            $linesNew,
            $linesDuplicate,
            $importedBy,
            uploadId: $uploadId
        );

        return [
            $account,
            $statementImportId,
            $balanceDiscrepancy,
            $unimported,
            $redated,
            $typedAdjustments,
            $labelsRepaired,
            $labelsToCheck,
        ];
    }

    /**
     * The day of the statement's last line, lines left out included: a line
     * without a reference is not written, but it happened — a typed balance
     * includes it, and that day may be its own. Anchored earlier, that balance
     * would count the line a second time once it comes back with its reference.
     *
     * @param StatementLine[] $lines
     * @param list<UnimportedLine> $unimported
     */
    private static function latestDate(array $lines, array $unimported): ?string
    {
        $latest = null;
        foreach ($unimported as $line) {
            $latest = max($latest, $line->date?->format('Y-m-d'));
        }
        foreach ($lines as $line) {
            $latest = max($latest, $line->transactionDate->format('Y-m-d'));
        }

        return $latest;
    }

    /**
     * A balance counts what is dated after the newest reference balance, so a
     * new line dated that day or before would show among the movements and be
     * left out of the balance, with no way to tell whether the reference
     * already counted it (issue #2147). Such a file must come with its
     * balance. An older statement, ending before that day, only completes the
     * past and needs none. To be called inside the transaction, account
     * locked, before anything is written.
     *
     * @param StatementLine[] $lines
     * @param list<UnimportedLine> $unimported
     * @throws StatementImportRefused
     */
    private function assertNoLateLineNeedsABalance(Account $account, array $lines, array $unimported): void
    {
        $reference = $this->checkpointRepository->latestDate($account->id);
        if ($reference === null || self::latestDate($lines, $unimported) < $reference) {
            return;
        }

        // One reference twice in a file is written from its first line only.
        $seen = [];
        $count = 0;
        foreach ($lines as $line) {
            if (isset($seen[$line->bankReference])) {
                continue;
            }
            $seen[$line->bankReference] = true;
            if (
                $line->transactionDate->format('Y-m-d') <= $reference
                && $this->transactionRepository->findKnown($account->id, $line->bankReference) === null
            ) {
                $count++;
            }
        }
        if ($count === 0) {
            return;
        }

        $several = $count > 1;

        throw new StatementImportRefused(
            'Ce relevé contient ' . $count
            . ($several ? ' nouvelles opérations datées' : ' nouvelle opération datée')
            . ' du ' . DateInput::requireFromStorage($reference, 'checkpoint date')->format('d/m/Y')
            . " ou d'avant, jour du dernier solde de référence du compte « {$account->name} »."
            . ' Le site ne peut pas savoir si ce solde ' . ($several ? 'les' : 'la') . ' comptait déjà.'
            . ' Choisissez de nouveau le fichier et indiquez le « Solde après ce relevé ». Rien n\'a été importé.',
            StatementImportRefused::REASON_BALANCE_REQUIRED_FOR_LATE_LINES
        );
    }

    /**
     * True when the movement's rounded label was replaced by the file's,
     * false when it is rounded but the file's does not round to it (left
     * as it is, to be checked), null when there was nothing to repair.
     */
    private function repairRoundedLabel(int $id, string $label): ?bool
    {
        $stored = $this->transactionRepository->lockLabel($id);
        if ($stored === null || !SpreadsheetRounding::isRounded($stored)) {
            return null;
        }
        if (!SpreadsheetRounding::isRoundingOf($stored, trim($label))) {
            return false;
        }
        $this->transactionRepository->repairLabel($id, trim($label));

        return true;
    }

    /**
     * The fiscal year follows the new date as it was drawn from the old one
     * — unless somebody moved the movement to another exercise by hand on
     * the movements page, which stays their decision, however many times the
     * date changes. A choice made before the ledger kept track of them shows
     * by a year that is not the date's, and is kept track of from here on.
     *
     * Decided from the row under its lock: two imports of one corrected
     * file at once would otherwise both move its amount into the balance.
     * The bound of assertNoMovementIsMovedTooFarBack() is judged again here
     * for the same reason: the row may have changed since that reading, and
     * refusing now rolls the whole file back.
     *
     * @return ?string the date it had, null when there was nothing to change
     * @throws StatementImportRefused
     */
    private function changeDate(int $id, StatementLine $line, FiscalYear $fiscalYear): ?string
    {
        $date = $line->transactionDate->format('Y-m-d');
        $known = $this->transactionRepository->lockKnown($id);
        if ($known === null || $known->transactionDate === $date) {
            return null;
        }

        $byHand = $this->isYearSetByHand($known);
        if (!$byHand && $this->isMovedTooFarBack($known, $fiscalYear)) {
            throw self::movedTooFarBack($line, $known->transactionDate);
        }

        $this->transactionRepository->changeDate(
            $known->id,
            $date,
            $byHand ? $known->fiscalYearId : $fiscalYear->id,
            $byHand
        );

        return $known->transactionDate;
    }

    private function isYearSetByHand(KnownMovement $known): bool
    {
        $dated = $this->fiscalYearRepository->findForDate($known->transactionDate);

        return $known->fiscalYearByHand || ($dated !== null && $dated->id !== $known->fiscalYearId);
    }

    private static function isSamePayment(KnownMovement $known, StatementLine $line): bool
    {
        return abs($known->amount - $line->amount) < 0.005;
    }

    /**
     * A known line takes the file's date and its fiscal year follows it, and
     * the purge goes by fiscal year: a line re-dated years back would be
     * deleted while what it settled stays paid (issue #2101). Same bound as
     * a movement edited by hand (#1533) — never back to a year older than
     * the previous one, which also keeps it after the receivables it may
     * settle (#2019). The file is refused whole, before any write.
     *
     * Only the lines changeDate() would move are judged: the first of a
     * reference in the file, the same amount, a year not set by hand.
     *
     * @param array<string, Account> $targets
     * @param array<string, StatementLine[]> $linesByIban
     * @throws FinanceException
     */
    private function assertNoMovementIsMovedTooFarBack(array $targets, array $linesByIban): void
    {
        /** @var list<array{StatementLine, string}> $tooFar each line with the date it has now */
        $tooFar = [];
        foreach ($targets as $iban => $account) {
            $seen = [];
            foreach ($linesByIban[$iban] as $line) {
                if (isset($seen[$line->bankReference])) {
                    continue;
                }
                $seen[$line->bankReference] = true;

                $known = $this->transactionRepository->findKnown($account->id, $line->bankReference);
                $date = $line->transactionDate->format('Y-m-d');
                if ($known === null || !self::isSamePayment($known, $line) || $this->isYearSetByHand($known)) {
                    continue;
                }
                $new = $this->fiscalYearRepository->findForDate($date);
                \assert($new !== null);
                if ($this->isMovedTooFarBack($known, $new)) {
                    $tooFar[] = [$line, $known->transactionDate];
                }
            }
        }

        if ($tooFar === []) {
            return;
        }

        throw self::movedTooFarBack($tooFar[0][0], $tooFar[0][1], count($tooFar) - 1);
    }

    /** Into a fiscal year older than the previous one, and older than the one it is dated in now. */
    private function isMovedTooFarBack(KnownMovement $known, FiscalYear $new): bool
    {
        $floor = ScoutYearService::previousYearStart($this->today ?? new \DateTimeImmutable());
        $current = $this->fiscalYearRepository->findForDate($known->transactionDate);

        return $new->startDate < $floor && ($current === null || $new->startDate < $current->startDate);
    }

    private static function movedTooFarBack(StatementLine $line, string $from, int $others = 0): StatementImportRefused
    {
        return new StatementImportRefused(
            'Ce fichier ferait passer le mouvement de ' . number_format($line->amount, 2, ',', ' ')
            . ' € (référence ' . $line->bankReference . ') du '
            . DateInput::requireFromStorage($from, 'movement date')->format('d/m/Y') . ' au '
            . $line->transactionDate->format('d/m/Y')
            . ($others > 0 ? " (et {$others} autre(s) ligne(s) de la même façon)" : '')
            . ' : un mouvement déjà importé ne recule pas avant l\'exercice précédent.'
            . ' Aucun mouvement n\'a été importé. Vérifiez la date dans le fichier.',
            StatementImportRefused::REASON_DATE_MOVED_TOO_FAR_BACK
        );
    }

    /**
     * A balance is the closest checkpoint plus what is dated after it, so a
     * movement whose date crosses a balance typed by hand would leave
     * today's balance, or enter it twice. Each typed balance it crosses
     * takes the difference: only the days between the two dates change
     * (issue #2073, the maintainer's decision; every typed balance since
     * #2113). A balance a file states is the bank's own and never moves: a
     * date crossing one changes today's balance, which was wrong by that
     * amount.
     *
     * @param list<array{id: int, from: string, to: string, amount: float}> $redated
     * @return list<array{date: string, amount: float}> what was added to each
     */
    private function adjustTypedBalances(int $accountId, string $bankCode, array $redated): array
    {
        if ($redated === [] || $this->parserFactory->create($bankCode)->statesBalances()) {
            return [];
        }

        $adjustments = [];
        foreach ($this->checkpointRepository->findTyped($accountId, $bankCode) as $typed) {
            $amounts = [];
            foreach ($redated as ['from' => $from, 'to' => $to, 'amount' => $amount]) {
                $isIncluded = $to <= $typed->checkpointDate;
                if (($from <= $typed->checkpointDate) !== $isIncluded) {
                    $amounts[] = $isIncluded ? $amount : -$amount;
                }
            }
            $adjustment = round(array_sum($amounts), 2);
            if (abs($adjustment) >= 0.005) {
                $this->checkpointRepository->adjust($typed->id, $adjustment);
                $adjustments[] = ['date' => $typed->checkpointDate, 'amount' => $adjustment];
            }
        }

        return $adjustments;
    }

    /**
     * The balance each target account's checkpoint records, keyed like
     * $targets.
     *
     * A format stating balances gives every account its own — and a typed
     * one is refused rather than silently ignored. A format that does not
     * takes a typed balance for the single account the file covers: required
     * on its first import, optional afterwards — without one, the balance is
     * recomputed from the movements.
     *
     * @param array<string, Account> $targets
     * @param array<string, bool> $firstImports
     * @param array<string, ClosingBalance> $fileBalances
     * @return array<string, ImportBalance>
     * @throws FinanceException
     */
    private function balancesFor(array $targets, array $firstImports, array $fileBalances, ?float $typed): array
    {
        if ($fileBalances !== []) {
            if ($typed !== null) {
                throw new StatementImportRefused(
                    'Ce fichier indique lui-même le solde de chaque compte :'
                    . ' laissez le champ « Solde après ce relevé » vide.',
                    StatementImportRefused::REASON_UNEXPECTED_BALANCE
                );
            }

            $balances = [];
            foreach (array_keys($targets) as $iban) {
                $closing = $fileBalances[$iban] ?? null;
                if ($closing !== null) {
                    $balances[$iban] = new ImportBalance($closing->amount, $closing->date);
                }
            }

            return $balances;
        }

        if ($typed !== null && count($targets) > 1) {
            throw new StatementImportRefused(
                'Ce fichier couvre plusieurs comptes : un solde saisi à la main ne peut pas être attribué.'
                . ' Laissez le champ « Solde après ce relevé » vide.',
                StatementImportRefused::REASON_UNEXPECTED_BALANCE
            );
        }

        $balances = [];
        foreach ($targets as $iban => $account) {
            if ($typed === null) {
                if (!$firstImports[$iban]) {
                    continue;
                }
                throw new StatementImportRefused(
                    "Le solde après ce relevé est obligatoire pour le premier import du compte « {$account->name} »."
                    . ' Indiquez-le dans le champ « Solde après ce relevé ».',
                    StatementImportRefused::REASON_MISSING_OPENING_BALANCE
                );
            }
            $balances[$iban] = new ImportBalance($typed, null);
        }

        return $balances;
    }

    /**
     * The site account a file's IBAN sends its lines to, or why there is
     * none.
     *
     * The blind index is computed on the IbanNormalizer form, which is the
     * form every parser answers in (BankStatementParserInterface). Nothing
     * makes an IBAN unique across accounts, so the ACTIVE one wins — an
     * archived account and its replacement may share one — and two active
     * ones are ambiguous rather than picked by chance. Visibility is judged
     * before status, so an account the uploader may not use is reported as
     * exactly that and nothing more.
     *
     * @param \Closure(Account): bool $mayImportInto
     * @return array{0: Account, 1: null}|array{0: null, 1: string}
     */
    private function resolveAccount(string $iban, \Closure $mayImportInto): array
    {
        $candidates = $this->accountRepository->findAllByIbanBlindIndex(
            $this->encryption->blindIndex($iban, 'finance_iban')
        );
        if ($candidates === []) {
            return [null, SkippedAccount::REASON_UNKNOWN];
        }

        $active = array_values(array_filter(
            $candidates,
            static fn (Account $account): bool => $account->status === Account::STATUS_ACTIVE
        ));
        if (count($active) > 1) {
            return [null, SkippedAccount::REASON_AMBIGUOUS];
        }
        if (count($active) === 1) {
            return $mayImportInto($active[0]) ? [$active[0], null] : [null, SkippedAccount::REASON_FORBIDDEN];
        }

        foreach ($candidates as $candidate) {
            if ($mayImportInto($candidate)) {
                return [null, SkippedAccount::REASON_INACTIVE];
            }
        }

        return [null, SkippedAccount::REASON_FORBIDDEN];
    }

    /**
     * The fiscal year IS the scout year, and it is never created from here:
     * scout years arrive through the four watched steps of the « Année
     * scoute » page, and a one-byte shift in a file produces plausible, wrong
     * dates that would invent a year for the whole site. So a single date
     * outside every scout year refuses the whole file, before any write,
     * naming the dates found and the year that is missing. A line left out
     * for want of a reference counts too: its date may be the one a typed
     * balance is anchored to.
     *
     * @param array<string, Account> $targets
     * @param array<string, StatementLine[]> $linesByIban
     * @param array<string, list<UnimportedLine>> $unimportedByIban
     * @throws FinanceException
     */
    private function assertEveryDateHasAScoutYear(
        array $targets,
        array $linesByIban,
        array $unimportedByIban
    ): void {
        /** @var array<string, array<string, true>> $uncoveredByYear label => Y-m-d set */
        $uncoveredByYear = [];
        foreach (array_keys($targets) as $iban) {
            foreach (self::datesOf($linesByIban[$iban], $unimportedByIban[$iban]) as $transactionDate) {
                $date = $transactionDate->format('Y-m-d');
                if ($this->fiscalYearRepository->findForDate($date) === null) {
                    $uncoveredByYear[ScoutYearService::labelForDate($transactionDate)][$date] = true;
                }
            }
        }

        if ($uncoveredByYear === []) {
            return;
        }

        $parts = [];
        foreach ($uncoveredByYear as $label => $dates) {
            $dates = array_keys($dates);
            sort($dates);
            $parts[] = self::describeDates($dates) . " (année scoute {$label})";
        }

        throw new StatementImportRefused(
            'Aucune année scoute du site ne couvre ' . implode(', ', $parts) . '.'
            . ' Aucun mouvement n\'a été importé.'
            . ' L\'année manquante se prépare depuis la page « Année scoute » ;'
            . ' si ces dates vous semblent fausses, vérifiez le fichier.',
            StatementImportRefused::REASON_DATE_OUTSIDE_SCOUT_YEAR
        );
    }

    /**
     * The days an account's lines happened on, those left out included.
     *
     * @param StatementLine[] $lines
     * @param list<UnimportedLine> $unimported
     * @return list<\DateTimeImmutable>
     */
    private static function datesOf(array $lines, array $unimported): array
    {
        return array_values(array_filter([
            ...array_map(static fn (StatementLine $line) => $line->transactionDate, $lines),
            ...array_map(static fn (UnimportedLine $line) => $line->date, $unimported),
        ]));
    }

    /**
     * A line dated in a scout year already out of retention would be
     * deleted by the next monthly purge, after the automatic pass had let
     * it settle whatever it names (issue #2019): the file is refused whole,
     * before any write, with the earliest date still accepted. Same cutoff
     * as Task\PurgeOldMovementsHandler. Runs after
     * assertEveryDateHasAScoutYear(), so every date has its year.
     *
     * A line left out counts too: a typed balance may be anchored on its
     * day, and one that old would shut the account to the next balance.
     *
     * @param array<string, Account> $targets
     * @param array<string, StatementLine[]> $linesByIban
     * @param array<string, list<UnimportedLine>> $unimportedByIban
     * @throws FinanceException
     */
    private function assertEveryDateIsWithinRetention(
        array $targets,
        array $linesByIban,
        array $unimportedByIban
    ): void {
        // An invalid setting reads as the default, as the purge reads it
        // (which is also the one that says so in the journal).
        $years = MovementRetention::configuredYears(
            $this->settings->get(MovementRetention::SETTING_KEY, 'finance')
        ) ?? MovementRetention::DEFAULT_YEARS;
        $cutoffDate = MovementRetention::cutoffDate($years, new \DateTimeImmutable());

        $expired = [];
        foreach (array_keys($targets) as $iban) {
            foreach (self::datesOf($linesByIban[$iban], $unimportedByIban[$iban]) as $transactionDate) {
                $date = $transactionDate->format('Y-m-d');
                $fiscalYear = $this->fiscalYearRepository->findForDate($date);
                \assert($fiscalYear !== null);
                if ($fiscalYear->endDate < $cutoffDate) {
                    $expired[$date] = true;
                }
            }
        }

        if ($expired === []) {
            return;
        }

        $dates = array_keys($expired);
        sort($dates);
        // The oldest scout year still kept is the one holding the cutoff.
        $cutoff = DateInput::requireFromStorage($cutoffDate, 'retention cutoff');
        $earliest = substr(ScoutYearService::labelForDate($cutoff), 0, 4) . '-09-01';

        throw new StatementImportRefused(
            'Ce fichier contient ' . self::describeDates($dates) . ' : les mouvements sont conservés ' . $years
            . ' an(s), et la purge automatique effacerait ces lignes. Les mouvements à partir du '
            . DateInput::requireFromStorage($earliest, 'retention floor')->format('d/m/Y')
            . ' sont acceptés. Aucun mouvement n\'a été importé.',
            StatementImportRefused::REASON_DATE_BEYOND_RETENTION
        );
    }

    /**
     * @param non-empty-list<string> $dates sorted Y-m-d
     */
    private static function describeDates(array $dates): string
    {
        $first = DateInput::requireFromStorage($dates[0], 'statement line date')->format('d/m/Y');
        if (count($dates) === 1) {
            return "la date du {$first}";
        }
        $last = DateInput::requireFromStorage($dates[count($dates) - 1], 'statement line date')->format('d/m/Y');

        return count($dates) . " dates, du {$first} au {$last}";
    }
}
