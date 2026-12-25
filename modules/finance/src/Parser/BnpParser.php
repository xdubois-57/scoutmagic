<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Parser;

use Core\Service\DateInput;
use Modules\Finance\Api\FinanceException;
use Modules\Finance\Service\IbanNormalizer;

/**
 * BNP Paribas Fortis CSV export parser — semicolon-delimited, UTF-8 with
 * BOM, amounts with comma decimal separator, one row per transaction with
 * the account's own IBAN repeated on every row (column "Numéro de
 * compte" — there is no dedicated header row for it). Columns confirmed
 * against a real export: "Nº de séquence;Date d'exécution;Date
 * valeur;Montant;Devise du compte;Numéro de compte;Type de
 * transaction;Contrepartie;Nom de la contrepartie;Communication;
 * Détails;Statut;Motif du refus".
 *
 * "Nº de séquence" is not usable as a dedup key — BNP Fortis exports it
 * identically ("2026-") on every row. The bank's true unique per-line
 * reference is embedded inside "Détails" as "REFERENCE BANQUE : <digits>",
 * and it is the only identifier of a line (#2073): a line without one is not
 * imported but handed back by unimportedLines(), so the report names it. A
 * key made up from the row's text gave two payments of the same payer with
 * the same communication one key, and the second vanished as a duplicate.
 *
 * It refuses rather than guesses (#2038): a file naming more than one
 * account, an amount that is not a plain decimal and a date that does not
 * exist each refuse the whole file, naming the line. A guess there files
 * a payment under the wrong account, for the wrong amount or on the wrong
 * day, and nothing in this format — it states no balance — would show it.
 *
 * **Changing anything here changes the reference dataset too.**
 * `tests/fixtures/reference-dataset/` holds six committed statements built to
 * this exact shape, deliberately containing the cases this parser exists to
 * survive: a `Refusé` line, a thousands separator, a dot-decimal, a line with
 * no communication, a line with no bank reference, a transfer between two of
 * the unit's own accounts, and the tail of each year repeated at the head of the next so the REFERENCE BANQUE
 * deduplication is exercised. Its README is the manual, AGENTS.md § Reference
 * dataset says what to check, and `Tests\Integration\ReferenceDatasetFormatTest`
 * fails on the pull request that breaks it.
 */
final class BnpParser implements BankStatementParserInterface
{
    /**
     * The largest amount `finance_transactions.amount` holds — DECIMAL(12, 2)
     * in modules/finance/schema.sql. Beyond it the insert failed in the
     * database, with no line named, or was clamped where the server is not
     * strict.
     */
    private const MAX_AMOUNT = 9999999999.99;

    private const COL_EXECUTION_DATE = 1;
    private const COL_VALUE_DATE = 2;
    private const COL_AMOUNT = 3;
    private const COL_ACCOUNT_NUMBER = 5;
    private const COL_TRANSACTION_TYPE = 6;
    private const COL_COUNTERPARTY_ACCOUNT = 7;
    private const COL_COUNTERPARTY_NAME = 8;
    private const COL_COMMUNICATION = 9;
    private const COL_DETAILS = 10;
    private const COL_STATUS = 11;

    /**
     * The header row this export always starts with (after its BOM) — the
     * column names are BNP Fortis's, and nothing else writes them.
     */
    public function recognizes(string $filePath): bool
    {
        $handle = @fopen($filePath, 'r');
        if ($handle === false) {
            return false;
        }
        $first = (string) fgets($handle, 4096);
        fclose($handle);

        if (str_starts_with($first, "\xEF\xBB\xBF")) {
            $first = substr($first, 3);
        }

        return str_contains($first, ';') && str_contains($first, 'Numéro de compte')
            && str_contains($first, "Date d'exécution");
    }

    /**
     * A BNP CSV states no balance: the first import of an account needs one
     * typed by hand.
     */
    public function closingBalances(string $filePath): array
    {
        return [];
    }

    /**
     * A BNP export covers one account: its IBAN is repeated on every row,
     * and a file whose rows name two is refused (findAccountIban()).
     *
     * Normalized (uppercase, no spaces or punctuation), because
     * Service\ImportService looks the account up by the blind index of
     * the IBAN Service\IbanNormalizer stored in exactly that form. A trim()
     * alone was enough only as long as this column happens to arrive
     * unformatted; the "Détails" column of the same export does write
     * IBANs as "BE00 0000 0000 0002", and a space-separated value here
     * once failed every import of the right file with a misleading "IBAN
     * mismatch".
     */
    public function extractAccountIbans(string $filePath): array
    {
        $iban = $this->findAccountIban($this->readRows($filePath));
        if ($iban === null) {
            throw new FinanceException("Impossible de trouver l'IBAN du compte dans le fichier BNP.");
        }

        return [$iban];
    }

    public function parse(string $filePath): array
    {
        return $this->read($filePath)[0];
    }

    public function statesBalances(): bool
    {
        return false;
    }

    public function unimportedLines(string $filePath): array
    {
        return $this->read($filePath)[1];
    }

    /**
     * @return array{0: list<StatementLine>, 1: list<UnimportedLine>} what is
     *         imported, and what is not
     */
    private function read(string $filePath): array
    {
        $rows = $this->readRows($filePath);
        $accountIban = $this->findAccountIban($rows);
        if ($accountIban === null) {
            throw new FinanceException("Impossible de trouver l'IBAN du compte dans le fichier BNP.");
        }

        $lines = [];
        $unimported = [];

        foreach ($rows as $line => $row) {
            $status = trim($row[self::COL_STATUS] ?? '');
            if ($status !== '' && $status !== 'Accepté') {
                // Refused/pending lines never happened on the account.
                $unimported[] = UnimportedLine::withStatus($accountIban, $line, $status);
                continue;
            }

            $date = $this->parseDate(trim($row[self::COL_EXECUTION_DATE] ?? ''), $line);
            $amount = $this->parseAmount((string) ($row[self::COL_AMOUNT] ?? ''), $line);

            // Before the reference is looked for: an impossible value date
            // refuses the file, with or without one.
            $extraDetails = $this->buildExtraDetails($row, $date->format('Y-m-d'), $line);

            $communication = trim($row[self::COL_COMMUNICATION] ?? '');
            $bankReference = $this->extractBankReference((string) ($row[self::COL_DETAILS] ?? ''), $communication);
            if ($bankReference === null) {
                $unimported[] = UnimportedLine::withoutReference($accountIban, $line, $date, $amount);
                continue;
            }

            $label = $communication !== '' ? $communication : trim($row[self::COL_DETAILS] ?? '');

            $counterpartyAccount = trim($row[self::COL_COUNTERPARTY_ACCOUNT] ?? '');
            $counterpartyName = trim($row[self::COL_COUNTERPARTY_NAME] ?? '');

            $lines[] = new StatementLine(
                accountIban: $accountIban,
                bankReference: $bankReference,
                transactionDate: $date,
                amount: $amount,
                label: $label,
                counterpartyAccount: $counterpartyAccount !== '' ? $counterpartyAccount : null,
                counterpartyName: $counterpartyName !== '' ? $counterpartyName : null,
                extraDetails: $extraDetails
            );
        }

        return [$lines, $unimported];
    }

    /**
     * Every column BNP's export provides that doesn't get its own
     * dedicated StatementLine field, concatenated into one string —
     * "Date valeur" only when it actually differs from the execution
     * date (it's usually identical, and repeating it would be noise),
     * plus "Type de transaction".
     *
     * @param array<int, string> $row
     */
    private function buildExtraDetails(array $row, string $executionDateStr, int $line): ?string
    {
        $parts = [];

        $valueDateRaw = trim($row[self::COL_VALUE_DATE] ?? '');
        if ($valueDateRaw !== '') {
            $valueDate = $this->parseDate($valueDateRaw, $line);
            if ($valueDate->format('Y-m-d') !== $executionDateStr) {
                $parts[] = 'Date valeur : ' . $valueDateRaw;
            }
        }

        $transactionType = trim($row[self::COL_TRANSACTION_TYPE] ?? '');
        if ($transactionType !== '') {
            $parts[] = 'Type : ' . $transactionType;
        }

        return $parts !== [] ? implode(' ; ', $parts) : null;
    }

    /**
     * Belgian/French formatting: "." as thousands separator, "," as
     * decimal separator (e.g. "1.234,56" or plain "35,98").
     *
     * Only the shapes a bank writes are read, and anything else refuses
     * the file (#2038), because each other reading is a guess:
     *
     *  - with a decimal comma, the dots are thousands separators, in groups
     *    of three ("1.234,56");
     *  - without one, a single "." followed by one or two digits is the
     *    decimal point ("35.98" — stripping it once turned that into
     *    3598,00 €), and several dots in groups of three are thousands
     *    separators ("1.234.567");
     *  - "1.234" is refused: a decimal point with three digits after it is
     *    1,234 € or 1 234 €, and nothing in the file says which. So are
     *    "1e3", "0x1A", " 12" and the like, which is_numeric() accepted;
     *  - and so is an amount beyond MAX_AMOUNT, which the column cannot hold.
     *
     * The refusal names the line, never the value: no amount leaves the
     * import, not even in an error message (specifications.md §48.3).
     */
    private function parseAmount(string $raw, int $line): float
    {
        $raw = trim($raw);

        if (preg_match('/^-?(?:\d{1,3}(?:\.\d{3})+|\d+),\d{1,2}$/', $raw) === 1) {
            $normalized = str_replace(['.', ','], ['', '.'], $raw);
        } elseif (preg_match('/^-?\d+(?:\.\d{1,2})?$/', $raw) === 1) {
            $normalized = $raw;
        } elseif (preg_match('/^-?\d{1,3}(?:\.\d{3}){2,}$/', $raw) === 1) {
            $normalized = str_replace('.', '', $raw);
        } else {
            throw new FinanceException("Montant invalide dans le relevé BNP (ligne {$line}).");
        }

        $amount = (float) $normalized;
        if (abs($amount) > self::MAX_AMOUNT) {
            throw new FinanceException("Montant invalide dans le relevé BNP (ligne {$line}).");
        }

        return $amount;
    }

    /**
     * A day the calendar has, as d/m/Y. A day written without its leading
     * zero is still that day — the shape of the bank's own CSV is BNP's
     * decision, not this project's —, but a day that does not exist
     * ("31/02/2026", which PHP rolls over to the 3rd of March) refuses the
     * file with its line, rather than filing the payment on another day.
     */
    private function parseDate(string $raw, int $line): \DateTimeImmutable
    {
        if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $raw, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[1], (int) $parts[3])
        ) {
            // Zero-padded once checkdate() vouched for it, so the strict,
            // round-tripping reading accepts exactly this day.
            $date = DateInput::parse('!Y-m-d', sprintf('%04d-%02d-%02d', $parts[3], $parts[2], $parts[1]));
            if ($date !== null) {
                return $date;
            }
        }

        throw new FinanceException("Date invalide dans le relevé BNP (ligne {$line}).");
    }

    /**
     * The one "Numéro de compte" the file's rows name — the column the
     * counterparty columns (COL_COUNTERPARTY_ACCOUNT, COL_COUNTERPARTY_NAME)
     * sit next to and must never be confused with.
     *
     * A file whose rows name two accounts is refused (#2038). Taking the
     * first filed every movement of the second under it, and
     * ImportService::resolveAccount() checked the importer's right on that
     * first account only. Unlike CODA, whose statements each carry their
     * account, this format has nothing to split the file by but the column
     * itself: one export per account, as the bank produces them.
     *
     * @param array<int, array<int, string>> $rows
     */
    private function findAccountIban(array $rows): ?string
    {
        $found = null;
        foreach ($rows as $line => $row) {
            $iban = IbanNormalizer::normalize($row[self::COL_ACCOUNT_NUMBER] ?? '');
            if ($iban === '') {
                continue;
            }
            if ($found !== null && $iban !== $found) {
                throw new FinanceException(
                    "Le relevé BNP porte plusieurs comptes (ligne {$line}) : importez un fichier par compte."
                );
            }
            $found = $iban;
        }

        return $found;
    }

    /**
     * The LAST "REFERENCE BANQUE :" of « Détails » (#2038). The payer's own
     * communication comes before the bank's reference in that field, so a
     * payer who writes "REFERENCE BANQUE : <a reference already on the
     * account>" made the first occurrence theirs — and insertOrSkip() then
     * set their payment aside as a duplicate, without a trace.
     *
     * Digits only, as the bank writes it. With `\S+`, a payer who wrote the
     * bare label « REFERENCE BANQUE : » made the scan capture the next
     * word — « REFERENCE », the start of the bank's own marker — and step
     * over that marker, so every such payer got the same constant key.
     *
     * The bank wrote a reference only if « Détails » holds more of these
     * labels than the payer's own « Communication » does: on a row where
     * the bank wrote none, the last one is the payer's, and the row has no
     * reference: null, and it is not imported (#2073).
     */
    private function extractBankReference(string $details, string $communication): ?string
    {
        $labels = '/REFERENCE\s*BANQUE/iu';
        $writtenByBank = preg_match_all($labels, $details) > preg_match_all($labels, $communication);
        if ($writtenByBank && preg_match_all('/REFERENCE BANQUE\s*:\s*(\d+)/u', $details, $matches) > 0) {
            return $matches[1][array_key_last($matches[1])];
        }

        return null;
    }

    /**
     * The file's records, each keyed by its line in the file — the header is
     * line 1 —, so that a refusal names the line a person finds in the file
     * even when blank lines were skipped before it. A record whose quoted
     * field spans several lines counts as one.
     *
     * @return array<int, array<int, string>>
     */
    private function readRows(string $filePath): array
    {
        $handle = @fopen($filePath, 'r');
        if ($handle === false) {
            throw new FinanceException('Impossible de lire le fichier de relevé.');
        }

        $bom = fread($handle, 3);
        if ($bom !== "\xEF\xBB\xBF") {
            rewind($handle);
        }

        $header = fgetcsv($handle, 0, ';', '"', '\\');
        if ($header === false) {
            fclose($handle);
            throw new FinanceException('Le fichier de relevé est vide ou illisible.');
        }

        $rows = [];
        $line = 1;
        while (($row = fgetcsv($handle, 0, ';', '"', '\\')) !== false) {
            $line++;
            if (count($row) === 1 && trim((string) $row[0]) === '') {
                continue;
            }
            $rows[$line] = $row;
        }
        fclose($handle);

        return $rows;
    }
}
