<?php

declare(strict_types=1);

namespace Tests\Modules\Finance\Parser;

use Modules\Finance\Parser\BankStatementParserFactory;
use Modules\Finance\Parser\BnpParser;
use Modules\Finance\Parser\UnimportedLine;
use Modules\Finance\Api\FinanceException;
use PHPUnit\Framework\TestCase;

class BnpParserTest extends TestCase
{
    private const DUTCH_HEADER = [
        'Volgnummer', 'Uitvoeringsdatum', 'Valutadatum', 'Bedrag', 'Valuta rekening', 'Rekeningnummer',
        'Type verrichting', 'Tegenpartij', 'Naam van de tegenpartij', 'Mededeling', 'Details', 'Status',
        'Reden van weigering',
    ];

    private string $fixturePath;
    private BnpParser $parser;

    protected function setUp(): void
    {
        $this->fixturePath = dirname(__DIR__, 3) . '/fixtures/finance/bnp_statement_sample.csv';
        $this->parser = new BnpParser();
    }

    public function testAFileCoversExactlyTheOneAccountItsRowsName(): void
    {
        $this->assertSame(['BE00000000000001'], $this->parser->extractAccountIbans($this->fixturePath));
    }

    public function testExtractAccountIbansThrowsWhenFileMissing(): void
    {
        $this->expectException(FinanceException::class);
        $this->parser->extractAccountIbans('/nonexistent/path.csv');
    }

    /**
     * Every line knows its account (StatementLine::$accountIban), and it is
     * the holder's own — column 5 — never the counterparty two columns on.
     */
    public function testEveryLineCarriesTheHoldersIbanNotTheCounterpartys(): void
    {
        $path = $this->writeCsv([
            ['2026-', '01/09/2026', '01/09/2026', '-35,98', 'EUR', 'BE00 0000 0000 0001', 'Virement', 'BE00000000000009', 'Jean Dupont', 'Test', 'REFERENCE BANQUE : 1', 'Accepté', ''],
        ]);

        $lines = (new BnpParser())->parse($path);

        $this->assertSame('BE00000000000001', $lines[0]->accountIban);
        $this->assertSame('BE00000000000009', $lines[0]->counterpartyAccount);

        unlink($path);
    }

    public function testParseSkipsRefusedLines(): void
    {
        $lines = $this->parser->parse($this->fixturePath);

        // Fixture has 4 data rows, one with status "Refusé" — expect 3.
        $this->assertCount(3, $lines);
        foreach ($lines as $line) {
            $this->assertNotSame('2609030000000003', $line->bankReference);
        }
    }

    public function testParseExtractsBankReferenceFromDetails(): void
    {
        $lines = $this->parser->parse($this->fixturePath);

        $this->assertSame('2609010000000001', $lines[0]->bankReference);
        $this->assertSame('2609020000000002', $lines[1]->bankReference);
    }

    public function testParseHandlesCommaDecimalAmounts(): void
    {
        $lines = $this->parser->parse($this->fixturePath);

        $this->assertSame(-35.98, $lines[0]->amount);
        $this->assertSame(93.0, $lines[1]->amount);
    }

    public function testParseHandlesThousandsSeparator(): void
    {
        $lines = $this->parser->parse($this->fixturePath);

        // Fourth data row (index 2 after skipping the refused one): "1.234,56"
        $this->assertSame(1234.56, $lines[2]->amount);
    }

    public function testParseUsesCommunicationAsLabelWhenPresent(): void
    {
        $lines = $this->parser->parse($this->fixturePath);

        $this->assertSame('Cotisation', $lines[0]->label);
    }

    public function testParseFallsBackToDetailsWhenCommunicationEmpty(): void
    {
        $lines = $this->parser->parse($this->fixturePath);

        // Fourth data row has an empty "Communication" column.
        $this->assertStringContainsString('VIREMENT SANS COMMUNICATION', $lines[2]->label);
    }

    public function testParseExtractsCounterpartyAccount(): void
    {
        $lines = $this->parser->parse($this->fixturePath);

        $this->assertSame('BE00000000000002', $lines[0]->counterpartyAccount);
    }

    public function testParseExtractsCounterpartyName(): void
    {
        $lines = $this->parser->parse($this->fixturePath);

        $this->assertSame('Jean Dupont', $lines[0]->counterpartyName);
        $this->assertSame('Marie Martin', $lines[1]->counterpartyName);
    }

    public function testParseConcatenatesUnmappedColumnsIntoExtraDetails(): void
    {
        $lines = $this->parser->parse($this->fixturePath);

        // "Date valeur" equals "Date d'exécution" in the fixture, so it's
        // omitted as noise — only "Type de transaction" shows up.
        $this->assertSame('Type : Virement en euros', $lines[0]->extraDetails);
        $this->assertSame('Type : Virement instantané en euros', $lines[1]->extraDetails);
    }

    public function testParseExtractsExecutionDate(): void
    {
        $lines = $this->parser->parse($this->fixturePath);

        $this->assertSame('2026-09-01', $lines[0]->transactionDate->format('Y-m-d'));
    }

    public function testParseThrowsOnMissingFile(): void
    {
        $this->expectException(FinanceException::class);
        $this->parser->parse('/nonexistent/path.csv');
    }

    public function testParseIgnoresTrailingBlankLine(): void
    {
        // The fixture ends with a blank CRLF line — must not become a
        // bogus StatementLine.
        $lines = $this->parser->parse($this->fixturePath);
        $this->assertCount(3, $lines);
    }
    /**
     * Regression: the account IBAN was only trimmed, while the account's
     * own IBAN is stored normalized — Service\ImportService looks accounts
     * up by blind index, so a formatted value here once aborted every
     * import of the right file with a misleading "IBAN mismatch".
     */
    public function testExtractAccountIbansNormalizesAFormattedValue(): void
    {
        $path = $this->writeCsv([
            ['2026-', '01/09/2026', '01/09/2026', '-35,98', 'EUR', 'BE00 0000 0000 0001', 'Virement', '', '', 'Test', 'REFERENCE BANQUE : 1', 'Accepté', ''],
        ]);

        $this->assertSame(['BE00000000000001'], (new BnpParser())->extractAccountIbans($path));

        unlink($path);
    }

    /**
     * Regression: "." was stripped unconditionally as a thousands
     * separator, so a dot-decimal amount was silently multiplied by 100 —
     * no error, just a wrong movement and a wrong balance checkpoint.
     *
     * @dataProvider amountFormats
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('amountFormats')]
    public function testParseAmountReadsBothDecimalConventions(string $raw, float $expected): void
    {
        $path = $this->writeCsv([
            ['2026-', '01/09/2026', '01/09/2026', $raw, 'EUR', 'BE00000000000001', 'Virement', '', '', 'Test', 'REFERENCE BANQUE : 1', 'Accepté', ''],
        ]);

        $lines = (new BnpParser())->parse($path);

        $this->assertSame($expected, $lines[0]->amount, $raw);

        unlink($path);
    }

    /**
     * @return array<string, array{string, float}>
     */
    public static function amountFormats(): array
    {
        return [
            'belgian decimal comma' => ['35,98', 35.98],
            'belgian negative' => ['-35,98', -35.98],
            'belgian thousands and decimals' => ['1.234,56', 1234.56],
            'belgian millions' => ['1.234.567,89', 1234567.89],
            'dot decimal' => ['35.98', 35.98],
            'dot decimal negative' => ['-35.98', -35.98],
            'plain integer' => ['100', 100.0],
            'multiple dots without comma' => ['1.234.567', 1234567.0],
        ];
    }

    public function testParseRejectsAnUnparseableAmount(): void
    {
        $path = $this->writeCsv([
            ['2026-', '01/09/2026', '01/09/2026', 'beaucoup', 'EUR', 'BE00000000000001', 'Virement', '', '', 'Test', 'REFERENCE BANQUE : 1', 'Accepté', ''],
        ]);

        $this->expectException(FinanceException::class);
        try {
            (new BnpParser())->parse($path);
        } finally {
            unlink($path);
        }
    }

    /**
     * An unreadable amount refuses the file by naming its line, never by
     * echoing the value: no amount leaves the import, not even in an error
     * message (specifications.md §48.3).
     */
    public function testAnUnreadableAmountIsRefusedWithoutEchoingIt(): void
    {
        $path = $this->writeCsv([
            ['2026-', '01/09/2026', '01/09/2026', '12,50', 'EUR', 'BE00000000000001', 'Virement', '', '', 'Bon', 'REFERENCE BANQUE : 1', 'Accepté', ''],
            ['2026-', '02/09/2026', '02/09/2026', '1x84,37', 'EUR', 'BE00000000000001', 'Virement', '', '', 'Illisible', 'REFERENCE BANQUE : 2', 'Accepté', ''],
        ]);

        try {
            (new BnpParser())->parse($path);
            $this->fail('An unreadable amount must refuse the file.');
        } catch (FinanceException $e) {
            $this->assertSame('Montant invalide dans le relevé BNP (ligne 3).', $e->getMessage());
            $this->assertStringNotContainsString('84,37', $e->getMessage());
        } finally {
            unlink($path);
        }
    }

    /**
     * The payer's communication comes before the bank's reference in
     * « Détails »: a payer who writes "REFERENCE BANQUE : <a reference
     * already on the account>" must not give their line that key, or the
     * import sets their payment aside as a duplicate (#2038).
     */
    public function testAReferenceWrittenByThePayerIsNotTheDuplicateKey(): void
    {
        $path = $this->writeCsv([
            ['2026-', '01/12/2026', '01/12/2026', '95,00', 'EUR', 'BE00000000000001', 'Virement', 'BE00000000000002',
             'Léa', 'Cotisation',
             'VIREMENT COMMUNICATION : COTISATION REFERENCE BANQUE : 2612010000001 DATE VALEUR : 01/12/2026',
             'Accepté', ''],
            ['2026-', '02/12/2026', '02/12/2026', '150,00', 'EUR', 'BE00000000000001', 'Virement', 'BE00000000000003',
             'Payeur', 'CAMP REFERENCE BANQUE : 2612010000001',
             'VIREMENT COMMUNICATION : CAMP REFERENCE BANQUE : 2612010000001 REFERENCE BANQUE : 2612020000002'
                 . ' DATE VALEUR : 02/12/2026',
             'Accepté', ''],
        ]);

        $lines = (new BnpParser())->parse($path);

        $this->assertSame('2612010000001', $lines[0]->bankReference);
        $this->assertSame('2612020000002', $lines[1]->bankReference);

        unlink($path);
    }

    /**
     * A payer who writes the bare label « REFERENCE BANQUE : » in their
     * communication must not turn the next word into a key shared by every
     * such payer: the bank's own number is still the key.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('payerWrittenLabels')]
    public function testABareLabelWrittenByThePayerDoesNotHideTheBanksReference(string $communication): void
    {
        $path = $this->writeCsv([
            ['2026-', '02/12/2026', '02/12/2026', '150,00', 'EUR', 'BE00000000000001', 'Virement', '', 'Payeur',
             $communication,
             'VIREMENT COMMUNICATION : ' . $communication
                 . ' REFERENCE BANQUE : 2612020000002 DATE VALEUR : 02/12/2026',
             'Accepté', ''],
        ]);

        $this->assertSame('2612020000002', (new BnpParser())->parse($path)[0]->bankReference);

        unlink($path);
    }

    /**
     * On a row where the bank wrote no reference, the only one in
     * « Détails » is the payer's: it must not become the key, or a payer
     * repeating a reference already on the account is set aside as a
     * duplicate. The row has no reference, and is handed back unimported.
     */
    public function testAReferenceOnlyThePayerWroteLeavesTheLineOut(): void
    {
        $path = $this->writeCsv([
            ['2026-', '02/12/2026', '02/12/2026', '150,00', 'EUR', 'BE00000000000001', 'Virement', '', 'Payeur',
             'CAMP REFERENCE BANQUE : 2612010000001',
             'VIREMENT COMMUNICATION : CAMP REFERENCE BANQUE : 2612010000001',
             'Accepté', ''],
        ]);

        $this->assertSame([], (new BnpParser())->parse($path));
        $this->assertCount(1, (new BnpParser())->unimportedLines($path));

        unlink($path);
    }

    /**
     * Two payments the bank gave no reference, with the same text: neither is
     * imported under a key made up from it, and both are named (#2073).
     */
    public function testLinesWithoutReferenceAreHandedBackWithTheirLineDateAndAmount(): void
    {
        $noReference = ['2026-', '02/12/2026', '02/12/2026', '95,00', 'EUR', 'BE00 0000 0000 0001', 'Virement', '',
            'Payeur', 'COTISATION', 'VIREMENT COMMUNICATION : COTISATION', 'Accepté', ''];
        $path = $this->writeCsv([
            $noReference,
            ['2026-', '03/12/2026', '03/12/2026', '10,00', 'EUR', 'BE00000000000001', 'Virement', '', '', 'A',
             'REFERENCE BANQUE : 1', 'Accepté', ''],
            $noReference,
        ]);
        $parser = new BnpParser();

        $this->assertSame(['1'], array_column($parser->parse($path), 'bankReference'));
        $unimported = $parser->unimportedLines($path);
        $this->assertSame([2, 4], array_column($unimported, 'line'));
        foreach ($unimported as $line) {
            $this->assertSame(UnimportedLine::REASON_NO_REFERENCE, $line->reason);
            $this->assertSame('BE00000000000001', $line->accountIban);
            $this->assertSame('2026-12-02', $line->date?->format('Y-m-d'));
            $this->assertSame(95.0, $line->amount);
            $this->assertNull($line->status);
        }

        unlink($path);
    }

    /** What the bank refused is counted by its status, and never read. */
    public function testALineTheBankRefusedIsHandedBackWithItsStatusOnly(): void
    {
        $path = $this->writeCsv([
            ['2026-', 'illisible', '', 'illisible', 'EUR', 'BE00000000000001', 'Virement', '', '', 'A',
             'sans référence', 'Refusé', 'Fonds insuffisants'],
        ]);

        $this->assertSame([], (new BnpParser())->parse($path));
        $unimported = (new BnpParser())->unimportedLines($path);
        $this->assertCount(1, $unimported);
        $this->assertSame(UnimportedLine::REASON_STATUS, $unimported[0]->reason);
        $this->assertSame('Refusé', $unimported[0]->status);
        $this->assertNull($unimported[0]->date);
        $this->assertNull($unimported[0]->amount);

        unlink($path);
    }

    /** A line of the day: no sequence number, but its reference (#2073). */
    public function testALineWithoutSequenceNumberKeepsTheBanksReference(): void
    {
        $path = $this->writeCsv([
            ['2026-', '02/12/2026', '01/12/2026', '95,00', 'EUR', 'BE00000000000001', 'Virement', '', 'Payeur', 'A',
             'VIREMENT EXECUTE LE 01/12 REFERENCE BANQUE : 2612010000000042 DATE VALEUR : 01/12/2026', 'Accepté', ''],
        ]);

        $this->assertSame('2612010000000042', (new BnpParser())->parse($path)[0]->bankReference);
        $this->assertSame([], (new BnpParser())->unimportedLines($path));

        unlink($path);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function payerWrittenLabels(): array
    {
        return [
            'bare label' => ['REFERENCE BANQUE :'],
            'label and a word' => ['REFERENCE BANQUE : CAMP'],
            'label twice' => ['REFERENCE BANQUE : REFERENCE BANQUE :'],
            'label and digits' => ['REFERENCE BANQUE : 2612010000001'],
        ];
    }

    /**
     * A file whose rows name two accounts is refused: taking the first
     * filed the second account's movements under it, with the importer's
     * right checked on the first only (#2038).
     */
    public function testAFileNamingTwoAccountsIsRefused(): void
    {
        $path = $this->writeCsv([
            ['2026-', '01/12/2026', '01/12/2026', '95,00', 'EUR', 'BE00000000000001', 'Virement', '', '', 'A',
             'REFERENCE BANQUE : 1', 'Accepté', ''],
            ['2026-', '02/12/2026', '02/12/2026', '-420,50', 'EUR', 'BE00 0000 0000 0001', 'Virement', '', '', 'B',
             'REFERENCE BANQUE : 2', 'Accepté', ''],
            ['2026-', '03/12/2026', '03/12/2026', '-420,50', 'EUR', 'BE00000000000009', 'Virement', '', '', 'C',
             'REFERENCE BANQUE : 3', 'Accepté', ''],
        ]);

        foreach (['parse', 'extractAccountIbans'] as $method) {
            try {
                (new BnpParser())->{$method}($path);
                $this->fail($method . ' must refuse a file naming two accounts.');
            } catch (FinanceException $e) {
                $this->assertSame(
                    'Le relevé BNP porte plusieurs comptes (ligne 4) : importez un fichier par compte.',
                    $e->getMessage()
                );
            }
        }

        unlink($path);
    }

    /**
     * A value that is not a plain decimal refuses the file with its line,
     * rather than being read as a number it may not be (#2038).
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('ambiguousAmounts')]
    public function testAnAmountThatIsNotAPlainDecimalIsRefused(string $raw): void
    {
        $path = $this->writeCsv([
            ['2026-', '01/09/2026', '01/09/2026', $raw, 'EUR', 'BE00000000000001', 'Virement', '', '', 'Test',
             'REFERENCE BANQUE : 1', 'Accepté', ''],
        ]);

        try {
            (new BnpParser())->parse($path);
            $this->fail('"' . $raw . '" must refuse the file.');
        } catch (FinanceException $e) {
            $this->assertSame('Montant invalide dans le relevé BNP (ligne 2).', $e->getMessage());
        } finally {
            unlink($path);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function ambiguousAmounts(): array
    {
        return [
            'exponent' => ['1e3'],
            'dot with three decimals' => ['1.234'],
            'hexadecimal' => ['0x1A'],
            'misplaced thousands' => ['12.34,50'],
            'three decimals after a comma' => ['12,345'],
            'two commas' => ['1,234,56'],
            'leading plus' => ['+12,50'],
            'empty' => [''],
            'beyond the column' => ['10.000.000.000,00'],
            'far beyond the column' => [str_repeat('9', 400)],
        ];
    }

    /**
     * A day the calendar does not have refuses the file with its line;
     * PHP alone rolls "31/02/2026" over to the 3rd of March (#2038).
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('impossibleDates')]
    public function testADateThatDoesNotExistIsRefused(string $executionDate, string $valueDate): void
    {
        $path = $this->writeCsv([
            ['2026-', '01/09/2026', '01/09/2026', '10,00', 'EUR', 'BE00000000000001', 'Virement', '', '', 'Bon',
             'REFERENCE BANQUE : 1', 'Accepté', ''],
            ['2026-', $executionDate, $valueDate, '10,00', 'EUR', 'BE00000000000001', 'Virement', '', '', 'Test',
             'REFERENCE BANQUE : 2', 'Accepté', ''],
        ]);

        try {
            (new BnpParser())->parse($path);
            $this->fail($executionDate . ' / ' . $valueDate . ' must refuse the file.');
        } catch (FinanceException $e) {
            $this->assertSame('Date invalide dans le relevé BNP (ligne 3).', $e->getMessage());
        } finally {
            unlink($path);
        }
    }

    public function testAnImpossibleValueDateRefusesTheFileEvenWithoutAReference(): void
    {
        $path = $this->writeCsv([
            ['2026-', '01/09/2026', '31/09/2026', '10,00', 'EUR', 'BE00000000000001', 'Virement', '', '', 'Bon',
             'VIREMENT', 'Accepté', ''],
        ]);

        try {
            (new BnpParser())->unimportedLines($path);
            $this->fail('An impossible value date must refuse the file.');
        } catch (FinanceException $e) {
            $this->assertSame('Date invalide dans le relevé BNP (ligne 2).', $e->getMessage());
        } finally {
            unlink($path);
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function impossibleDates(): array
    {
        return [
            'february 31st' => ['31/02/2026', '31/02/2026'],
            'month 13' => ['01/13/2026', '01/13/2026'],
            'day zero' => ['00/09/2026', '00/09/2026'],
            'two-digit year' => ['01/09/26', '01/09/26'],
            'impossible value date' => ['01/09/2026', '31/09/2026'],
        ];
    }

    /**
     * A refusal names the line a person finds in the file: blank lines the
     * reader skips before it still count.
     */
    public function testARefusalNamesTheLineOfTheFileEvenAfterABlankLine(): void
    {
        $header = "Nº de séquence;Date d'exécution;Date valeur;Montant;Devise du compte;Numéro de compte;"
            . 'Type de transaction;Contrepartie;Nom de la contrepartie;Communication;Détails;Statut;Motif du refus';
        $good = '2026-;01/09/2026;01/09/2026;10,00;EUR;BE00000000000001;Virement;;;Bon;REFERENCE BANQUE : 1;Accepté;';
        $cases = [
            'Date invalide dans le relevé BNP (ligne 4).'
                => '2026-;31/02/2026;31/02/2026;10,00;EUR;BE00000000000001;Virement;;;X;REFERENCE BANQUE : 2;Accepté;',
            'Le relevé BNP porte plusieurs comptes (ligne 4) : importez un fichier par compte.'
                => '2026-;02/09/2026;02/09/2026;10,00;EUR;BE00000000000009;Virement;;;X;REFERENCE BANQUE : 2;Accepté;',
        ];
        foreach ($cases as $expected => $faulty) {
            $path = tempnam(sys_get_temp_dir(), 'bnp_test_') . '.csv';
            file_put_contents($path, "\xEF\xBB\xBF" . implode("\n", [$header, $good, '', $faulty]) . "\n");
            try {
                (new BnpParser())->parse($path);
                $this->fail($expected);
            } catch (FinanceException $e) {
                $this->assertSame($expected, $e->getMessage());
            } finally {
                unlink($path);
            }
        }
    }

    /**
     * Issue #2159 — a communication of digits is text in the bank's CSV, and
     * stays exactly that: twelve digits bare, leading zeros included, a long
     * number never turned into a float.
     */
    public function testANumericCommunicationIsKeptAsWrittenLeadingZerosIncluded(): void
    {
        $path = $this->writeCsv([
            ['2026-', '01/09/2026', '01/09/2026', '10,00', 'EUR', 'BE00000000000001', 'Virement', '', '', '012345678901',
             'REFERENCE BANQUE : 1', 'Accepté', ''],
            ['2026-', '02/09/2026', '02/09/2026', '10,00', 'EUR', 'BE00000000000001', 'Virement', '', '', '103195123456789012',
             'REFERENCE BANQUE : 2', 'Accepté', ''],
        ]);

        $lines = (new BnpParser())->parse($path);
        unlink($path);

        $this->assertSame('012345678901', $lines[0]->label);
        $this->assertSame('103195123456789012', $lines[1]->label);
    }

    /**
     * Issue #2159 — « 1,03195E+11 » is what a spreadsheet leaves of a
     * communication after rounding it: the digits are lost, so the file is
     * refused whole, its line named, and the bank's original is asked for.
     */
    public function testACommunicationRoundedByASpreadsheetRefusesTheFile(): void
    {
        foreach (['1,03195E+11', '1.03195e+011'] as $rounded) {
            $path = $this->writeCsv([
                ['2026-', '01/09/2026', '01/09/2026', '10,00', 'EUR', 'BE00000000000001', 'Virement', '', '', 'Bon',
                 'REFERENCE BANQUE : 1', 'Accepté', ''],
                ['2026-', '02/09/2026', '02/09/2026', '10,00', 'EUR', 'BE00000000000001', 'Virement', '', '', $rounded,
                 'REFERENCE BANQUE : 2', 'Accepté', ''],
            ]);
            try {
                (new BnpParser())->parse($path);
                $this->fail($rounded . ' was imported');
            } catch (FinanceException $e) {
                $this->assertStringStartsWith('Ligne 3 : la communication est écrite comme un nombre arrondi', $e->getMessage());
                $this->assertStringContainsString('Téléchargez de nouveau l\'extrait depuis la banque', $e->getMessage());
            } finally {
                unlink($path);
            }
        }
    }

    /**
     * The communication is the payer's text: one that only looks like a
     * number in scientific notation, which a spreadsheet would have written
     * whole, is imported as written and never refuses the bank's file.
     */
    public function testAPayersTextShapedLikeANumberIsImportedAsWritten(): void
    {
        foreach (['1E5', '-2E+5', '1,5E+3', '1,03195E+10'] as $typed) {
            $path = $this->writeCsv([
                ['2026-', '02/09/2026', '02/09/2026', '10,00', 'EUR', 'BE00000000000001', 'Virement', '', '', $typed,
                 'REFERENCE BANQUE : 2', 'Accepté', ''],
            ]);
            try {
                $lines = (new BnpParser())->parse($path);
                $this->assertCount(1, $lines, $typed);
                $this->assertStringContainsString($typed, $lines[0]->label, $typed);
            } finally {
                unlink($path);
            }
        }
    }

    /** A day written without its leading zero is still that day. */
    public function testADayWithoutItsLeadingZeroIsStillRead(): void
    {
        $path = $this->writeCsv([
            ['2026-', '1/9/2026', '3/9/2026', '10,00', 'EUR', 'BE00000000000001', 'Virement', '', '', 'Test',
             'REFERENCE BANQUE : 1', 'Accepté', ''],
        ]);

        $line = (new BnpParser())->parse($path)[0];

        $this->assertSame('2026-09-01', $line->transactionDate->format('Y-m-d'));
        $this->assertSame('Date valeur : 3/9/2026 ; Type : Virement', $line->extraDetails);

        unlink($path);
    }

    /** Issue #2197: the export of the Dutch interface, same columns, its own headers and status. */
    public function testADutchExportIsRecognizedAndReadFieldByField(): void
    {
        $path = $this->writeRaw(
            implode(';', self::DUTCH_HEADER) . "\n"
            . '2026-00398;25/12/2026;26/12/2026;22,00;EUR;BE00000000000001;Instantoverschrijving in euro;'
            . 'BE00000000000002;PAYEUR TEST;+++000/0000/00101+++;VIREMENT INSTANTANE EN EUROS COMMUNICATION : '
            . "000000000101 REFERENCE BANQUE : 2612250000000001 DATE VALEUR : 26/12/2026;Geaccepteerd;\n"
        );

        $parser = new BnpParser();
        $this->assertTrue($parser->recognizes($path));
        $this->assertSame('bnp', (new BankStatementParserFactory())->detect($path));
        $this->assertSame(['BE00000000000001'], $parser->extractAccountIbans($path));
        $lines = $parser->parse($path);

        $this->assertSame([], $parser->unimportedLines($path));
        $this->assertCount(1, $lines);
        $this->assertSame('2612250000000001', $lines[0]->bankReference);
        $this->assertSame('2026-12-25', $lines[0]->transactionDate->format('Y-m-d'));
        $this->assertSame(22.0, $lines[0]->amount);
        $this->assertSame('+++000/0000/00101+++', $lines[0]->label);
        $this->assertSame('BE00000000000002', $lines[0]->counterpartyAccount);
        $this->assertSame('PAYEUR TEST', $lines[0]->counterpartyName);
        $this->assertSame(
            'Date valeur : 26/12/2026 ; Type : Instantoverschrijving in euro',
            $lines[0]->extraDetails
        );
        unlink($path);
    }

    /** A status the parser does not know is never taken for an executed payment. */
    public function testADutchLineWithAnotherStatusIsReportedAndNotImported(): void
    {
        $row = ['2026-1', '25/12/2026', '25/12/2026', '22,00', 'EUR', 'BE00000000000001', 'Overschrijving', '', '',
            '', 'REFERENCE BANQUE : 1', 'Geweigerd', ''];
        $path = $this->writeRaw(implode(';', self::DUTCH_HEADER) . "\n" . implode(';', $row) . "\n");

        $this->assertSame([], (new BnpParser())->parse($path));
        $unimported = (new BnpParser())->unimportedLines($path);

        $this->assertCount(1, $unimported);
        $this->assertSame(UnimportedLine::REASON_STATUS, $unimported[0]->reason);
        $this->assertSame('Geweigerd', $unimported[0]->status);
        unlink($path);
    }

    /**
     * The fields are read by position: a header that is neither language's set,
     * each name in its place, is not read at all.
     *
     * @param list<string> $header
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('foreignHeaders')]
    public function testAHeaderThatIsNeitherBnpSetIsRefused(array $header, string $separator): void
    {
        $path = $this->writeRaw(implode($separator, $header) . "\n");

        $this->assertFalse((new BnpParser())->recognizes($path));
        try {
            (new BnpParser())->parse($path);
            $this->fail('A file with foreign columns was read.');
        } catch (FinanceException $refused) {
            $this->assertStringContainsString('en français ou en néerlandais', $refused->getMessage());
        }
        unlink($path);
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function foreignHeaders(): iterable
    {
        $swapped = self::DUTCH_HEADER;
        [$swapped[5], $swapped[7]] = [$swapped[7], $swapped[5]];
        yield 'account and counterparty swapped' => [$swapped, ';'];

        $mixed = self::DUTCH_HEADER;
        $mixed[9] = 'Communication';
        yield 'the two languages mixed' => [$mixed, ';'];

        yield 'another bank' => [['Rekeningnummer', 'Uitvoeringsdatum', 'Bedrag'], ';'];
        yield 'tabulated' => [self::DUTCH_HEADER, "\t"];
    }

    private function writeRaw(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'bnp_test_') . '.csv';
        file_put_contents($path, "\xEF\xBB\xBF" . $content);

        return $path;
    }

    /**
     * @param array<int, array<int, string>> $rows
     */
    private function writeCsv(array $rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'bnp_test_') . '.csv';
        $handle = fopen($path, 'w');
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv(
            $handle,
            ['Nº de séquence', "Date d'exécution", 'Date valeur', 'Montant', 'Devise du compte', 'Numéro de compte',
             'Type de transaction', 'Contrepartie', 'Nom de la contrepartie', 'Communication', 'Détails', 'Statut', 'Motif du refus'],
            ';', '"', '\\'
        );
        foreach ($rows as $row) {
            fputcsv($handle, $row, ';', '"', '\\');
        }
        fclose($handle);

        return $path;
    }

}
