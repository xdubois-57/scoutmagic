<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Finance\Service;

use Core\Security\EncryptionService;
use Modules\Finance\Repository\Account;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\Transaction;
use Modules\Finance\Repository\TransactionRepository;
use Modules\Finance\Service\AccountImportOutcome;
use Modules\Finance\Service\ImportService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Finance\FinanceTestHelper;

/**
 * The same operations exported by the French and by the Dutch interface of
 * BNP are the same movements (issue #2197): one account, one bank reference,
 * and nothing done on a movement is lost by importing the other export. Real
 * parser, real ledger, fictitious files.
 */
#[Group('database')]
final class BnpTwoLanguagesImportTest extends TestCase
{
    private const IBAN = 'BE00000000000001';

    private const HEADERS = [
        'fr' => ['Nº de séquence', "Date d'exécution", 'Date valeur', 'Montant', 'Devise du compte',
            'Numéro de compte', 'Type de transaction', 'Contrepartie', 'Nom de la contrepartie', 'Communication',
            'Détails', 'Statut', 'Motif du refus'],
        'nl' => ['Volgnummer', 'Uitvoeringsdatum', 'Valutadatum', 'Bedrag', 'Valuta rekening', 'Rekeningnummer',
            'Type verrichting', 'Tegenpartij', 'Naam van de tegenpartij', 'Mededeling', 'Details', 'Status',
            'Reden van weigering'],
    ];

    private const WORDS = [
        'fr' => ['status' => 'Accepté', 'type' => 'Virement instantané en euros'],
        'nl' => ['status' => 'Geaccepteerd', 'type' => 'Instantoverschrijving in euro'],
    ];

    private \PDO $pdo;
    private ImportService $service;
    private TransactionRepository $transactions;
    private int $accountId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        FinanceTestHelper::createTables($this->pdo);
        FinanceTestHelper::createScoutYear($this->pdo, '2026-2027', '2026-09-01', '2027-08-31');

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $accounts = new AccountRepository($this->pdo, $encryption);
        $this->transactions = new TransactionRepository($this->pdo, $encryption);
        $this->service = FinanceTestHelper::bnpImportService($this->pdo, $encryption);

        $this->accountId = $accounts->create('Compte', Account::TYPE_BANK, null, self::IBAN, 'Titulaire', 'intendant');
        $this->pdo->prepare("UPDATE finance_accounts SET status = 'active' WHERE id = ?")
            ->execute([$this->accountId]);
    }

    /** @return iterable<string, array{string, string}> */
    public static function orders(): iterable
    {
        yield 'French then Dutch' => ['fr', 'nl'];
        yield 'Dutch then French' => ['nl', 'fr'];
    }

    #[DataProvider('orders')]
    public function testTheOtherLanguageAddsNothingAndLosesNothing(string $first, string $second): void
    {
        $this->assertSame(1, $this->import($first, ['2612250000000001'])->statementImport->linesNew);
        $movement = $this->movements()[0];
        $this->transactions->updateEditableFields($movement->id, null, 'Acompte du camp', $movement->fiscalYearId);
        $before = $this->movements();

        $again = $this->import($second, ['2612250000000001']);

        $this->assertSame(0, $again->statementImport->linesNew);
        $this->assertSame(1, $again->statementImport->linesDuplicate);
        $this->assertEquals($before, $this->movements(), 'the comment and the first export stay as they were');

        // The same payment made again has another reference: a second movement.
        $this->assertSame(1, $this->import($second, ['2612250000000001', '2612250000000002'])->statementImport->linesNew);
        $this->assertCount(2, $this->movements());
    }

    /** @param list<string> $references */
    private function import(string $language, array $references): AccountImportOutcome
    {
        $path = tempnam(sys_get_temp_dir(), 'finance_bnp_');
        $handle = fopen($path, 'w');
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, self::HEADERS[$language], ';', '"', '\\');
        foreach ($references as $reference) {
            fputcsv($handle, [
                '2026-', '25/12/2026', '25/12/2026', '22,00', 'EUR', self::IBAN, self::WORDS[$language]['type'],
                'BE00000000000002', 'PAYEUR TEST', '+++000/0000/00101+++', 'VIREMENT REFERENCE BANQUE : ' . $reference,
                self::WORDS[$language]['status'], '',
            ], ';', '"', '\\');
        }
        fclose($handle);

        return $this->service->import(null, $path, 'releve.csv', 100.0, 1, static fn (): bool => true)->accounts[0];
    }

    /** @return list<Transaction> */
    private function movements(): array
    {
        return array_values($this->transactions->findByAccountId($this->accountId));
    }
}
