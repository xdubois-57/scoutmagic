<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Finance\Service;

use Core\Config\ScoutYearService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Security\EncryptionService;
use Modules\Finance\Parser\BankStatementParserFactory;
use Modules\Finance\Repository\Account;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\AiCategorySuggestionRepository;
use Modules\Finance\Repository\AttachmentRepository;
use Modules\Finance\Repository\BalanceCheckpoint;
use Modules\Finance\Repository\BalanceCheckpointRepository;
use Modules\Finance\Repository\CategoryRepository;
use Modules\Finance\Repository\CategoryRuleRepository;
use Modules\Finance\Repository\FiscalYearRepository;
use Modules\Finance\Repository\StatementImportRepository;
use Modules\Finance\Repository\TransactionAttachmentRepository;
use Modules\Finance\Repository\TransactionRepository;
use Modules\Finance\Service\AccountImportOutcome;
use Modules\Finance\Service\AiCategorizationService;
use Modules\Finance\Service\BalanceService;
use Modules\Finance\Service\BulkCategorizationService;
use Modules\Finance\Service\CategoryRuleEngine;
use Modules\Finance\Service\FinanceJournal;
use Modules\Finance\Service\ImportService;
use Modules\Finance\Service\ReceiptMatchingService;
use Modules\Finance\Service\StatementImportRefused;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Finance\FinanceTestHelper;

/**
 * The balance of an account fed by BNP files, which state none (issue
 * #2113): typed at any import, and never falsified by the order of the
 * imports. Real parser, real ledger, fictitious files.
 */
#[Group('database')]
final class BnpStatementBalanceTest extends TestCase
{
    private const IBAN = 'BE00000000000001';

    /** The account's real life: 1000.00 before the first of these. */
    private const OLD = [['1', '05/09/2026', '200,00'], ['2', '20/09/2026', '-50,00'], ['3', '10/10/2026', '-30,00']];
    private const RECENT = [['3', '10/10/2026', '-30,00'], ['4', '02/11/2026', '80,00'], ['5', '10/11/2026', '-100,00']];
    private const BALANCE_AFTER_OLD = 1120.0;
    private const BALANCE_AFTER_RECENT = 1100.0;

    private \PDO $pdo;
    private ImportService $service;
    private BalanceCheckpointRepository $checkpoints;
    private TransactionRepository $transactions;
    private Account $account;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        FinanceTestHelper::createTables($this->pdo);
        FinanceTestHelper::createScoutYear($this->pdo, '2026-2027', '2026-09-01', '2027-08-31');

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $accounts = new AccountRepository($this->pdo, $encryption);
        $this->transactions = new TransactionRepository($this->pdo, $encryption);
        $this->checkpoints = new BalanceCheckpointRepository($this->pdo);
        $settings = new SettingService(new SettingRepository($this->pdo));
        $settings->register('finance_retention_years', '100', 'number', 'Durée de conservation', 'Test', 'finance');
        $journal = new JournalService(new JournalRepository($this->pdo));
        $rules = new CategoryRuleEngine($this->transactions, new CategoryRuleRepository($this->pdo));

        $this->service = new ImportService(
            $this->pdo,
            $encryption,
            new BankStatementParserFactory(),
            $accounts,
            $this->transactions,
            $this->checkpoints,
            new StatementImportRepository($this->pdo),
            new FiscalYearRepository($this->pdo, new ScoutYearService($this->pdo)),
            $rules,
            new BalanceService($this->checkpoints, $this->transactions),
            new ReceiptMatchingService(
                new AttachmentRepository($this->pdo, $encryption),
                $this->transactions,
                new TransactionAttachmentRepository($this->pdo),
                $journal
            ),
            new BulkCategorizationService(
                $this->transactions,
                $rules,
                new AiCategorizationService(
                    null,
                    new CategoryRepository($this->pdo),
                    new AiCategorySuggestionRepository($this->pdo),
                    $journal
                ),
                $settings,
                new SchedulerService(new SchedulerRepository($this->pdo))
            ),
            FinanceTestHelper::allocationService($this->pdo, $encryption),
            $settings,
            new FinanceJournal($journal),
            new \DateTimeImmutable('2026-11-15')
        );

        $id = $accounts->create('Compte', Account::TYPE_BANK, null, self::IBAN, 'Titulaire', 'intendant');
        $this->pdo->prepare("UPDATE finance_accounts SET status = 'active' WHERE id = ?")->execute([$id]);
        $account = $accounts->findById($id);
        \assert($account !== null);
        $this->account = $account;
    }

    /**
     * Point 2 of the ticket: today's balance already held, but every day
     * before the typed balance stayed unknown once its movements were in.
     */
    public function testAnOlderStatementImportedAfterwardsLeavesEveryBalanceRight(): void
    {
        $this->import(self::RECENT, self::BALANCE_AFTER_RECENT);
        $this->assertSame(1100.0, $this->balanceAt('2026-12-26'), 'the premise');

        $this->import(self::OLD, null);

        $this->assertBalances([
            '2026-09-05' => 1200.0,
            '2026-09-30' => 1150.0,
            '2026-10-10' => 1120.0,
            '2026-11-05' => 1200.0,
            '2026-11-10' => 1100.0,
            '2026-12-26' => 1100.0,
        ]);
    }

    /** D4: the older balance answers for its own days, the recent one goes on for the others. */
    public function testAnOlderStatementWithItsOwnBalanceBecomesTheReferenceOfItsOwnDate(): void
    {
        $this->import(self::RECENT, self::BALANCE_AFTER_RECENT);

        $this->assertNull($this->import(self::OLD, self::BALANCE_AFTER_OLD)->balanceDiscrepancy);

        $this->assertBalances(['2026-09-30' => 1150.0, '2026-11-05' => 1200.0, '2026-12-26' => 1100.0]);
        $this->assertSame(
            [['2026-10-10', 1120.0, 'typed'], ['2026-11-10', 1100.0, 'typed']],
            $this->checkpointsNow()
        );
    }

    /** A movement missing between the two shows, and today's balance holds all the same. */
    public function testAnOlderBalanceThatDoesNotLeadToTheRecentOneShowsTheGap(): void
    {
        $this->import(self::RECENT, self::BALANCE_AFTER_RECENT);

        $this->assertSame(-20.0, $this->import(self::OLD, 1100.0)->balanceDiscrepancy);

        $this->assertBalances(['2026-10-10' => 1100.0, '2026-11-05' => 1180.0, '2026-12-26' => 1100.0]);
    }

    public function testTheOrderOfTheImportsDoesNotMatter(): void
    {
        $this->import(self::OLD, self::BALANCE_AFTER_OLD);
        $this->import(self::RECENT, null);

        $this->assertBalances([
            '2026-09-05' => 1200.0,
            '2026-10-10' => 1120.0,
            '2026-11-05' => 1200.0,
            '2026-12-26' => 1100.0,
        ]);
    }

    /** Before the oldest movement nothing is on record: unknown, not guessed. */
    public function testNoBalanceIsMadeUpBeforeTheOldestMovement(): void
    {
        $this->import(self::RECENT, self::BALANCE_AFTER_RECENT);

        $this->assertBalances(['2026-10-09' => null, '2026-10-10' => 1120.0, '2026-11-10' => 1100.0]);
    }

    /** The other movements of the typed balance's own day are part of it. */
    public function testOlderLinesOfTheTypedBalancesOwnDayDoNotMoveIt(): void
    {
        $this->import(self::RECENT, self::BALANCE_AFTER_RECENT);
        $this->import([...self::OLD, ['9', '10/11/2026', '-5,00']], null);

        $this->assertSame(1100.0, $this->balanceAt('2026-12-26'));
    }

    public function testTheFirstImportStillNeedsABalance(): void
    {
        try {
            $this->import(self::RECENT, null);
            $this->fail('Imported without a balance.');
        } catch (StatementImportRefused $e) {
            $this->assertSame(StatementImportRefused::REASON_MISSING_OPENING_BALANCE, $e->reason);
        }
        $this->assertSame([], $this->transactions->findByAccountId($this->account->id));
    }

    /** D1 and D2: typed at a later import, it is the reference from there on. */
    public function testALaterTypedBalanceIsTheReferenceAndItsGapIsShownAndJournaled(): void
    {
        $this->import(self::OLD, self::BALANCE_AFTER_OLD);

        $this->assertSame(-7.55, $this->import(self::RECENT, 1092.45)->balanceDiscrepancy);

        $this->assertSame(1092.45, $this->balanceAt('2026-12-26'));
        $this->assertSame(1120.0, $this->balanceAt('2026-10-31'), 'the days before it are left alone');
        $context = json_decode((string) $this->pdo->query(
            "SELECT context FROM event_log WHERE event_type = 'statement_imported' ORDER BY id DESC LIMIT 1"
        )->fetchColumn(), true);
        $this->assertSame([$this->account->id => -755], $context['balance_gap_cents']);
    }

    /** D3: the way to correct a balance. */
    public function testTheSameFileWithAnotherBalanceReplacesTheReferenceOfThatDate(): void
    {
        $this->import(self::RECENT, 1000.0);

        $this->assertSame(100.0, $this->import(self::RECENT, 1100.0)->balanceDiscrepancy);
        $this->assertSame([['2026-11-10', 1100.0, 'typed']], $this->checkpointsNow());
        $this->assertSame(1100.0, $this->balanceAt('2026-12-26'));

        $this->assertNull($this->import(self::RECENT, 1100.0)->balanceDiscrepancy, 'the same balance again');
        $this->assertCount(1, $this->checkpointsNow());
    }

    /** An installation of before the 'typed' source: its opening balance is corrected the same way. */
    public function testABalanceTypedBeforeTheUpdateIsReplacedToo(): void
    {
        $this->import(self::RECENT, 1000.0);
        $this->pdo->exec("UPDATE finance_balance_checkpoints SET source = 'import'");

        $this->import(self::RECENT, 1100.0);

        $this->assertSame([['2026-11-10', 1100.0, 'typed']], $this->checkpointsNow());
    }

    /** A line without a reference happened: the balance is dated from it when it is the last one. */
    public function testALaterTypedBalanceIsDatedFromALineLeftOut(): void
    {
        $this->import(self::OLD, self::BALANCE_AFTER_OLD);
        $this->import([...self::RECENT, ['', '12/11/2026', '-1,00']], 1099.0);

        $this->assertSame(['2026-11-12', 1099.0, 'typed'], $this->checkpointsNow()[1]);
    }

    /**
     * #2073 with several typed balances: each one a date crosses takes the
     * amount, the others do not, and today's balance never moves.
     */
    public function testADateCrossingALaterTypedBalanceMovesOnlyThatOne(): void
    {
        $this->import(self::OLD, self::BALANCE_AFTER_OLD);
        $this->import(self::RECENT, self::BALANCE_AFTER_RECENT);
        $this->import([['6', '11/11/2026', '40,00']], null);
        $this->assertSame(1140.0, $this->balanceAt('2026-12-26'), 'the premise');

        $outcome = $this->import([['6', '10/11/2026', '40,00']], null);

        $this->assertSame([['date' => '2026-11-10', 'amount' => 40.0]], $outcome->typedAdjustments);
        $this->assertBalances(['2026-10-10' => 1120.0, '2026-11-10' => 1140.0, '2026-12-26' => 1140.0]);

        $outcome = $this->import([['6', '05/10/2026', '40,00']], null);

        $this->assertSame([['date' => '2026-10-10', 'amount' => 40.0]], $outcome->typedAdjustments);
        $this->assertBalances(['2026-10-10' => 1160.0, '2026-11-10' => 1140.0, '2026-12-26' => 1140.0]);
    }

    /** The balance typed with the very file that moves a date is taken as it is. */
    public function testABalanceTypedWithAChangedDateIsNotAdjusted(): void
    {
        $this->import(self::RECENT, self::BALANCE_AFTER_RECENT);
        $this->import([['6', '11/11/2026', '40,00']], null);

        $outcome = $this->import([...self::RECENT, ['6', '10/11/2026', '40,00']], 1150.0);

        $this->assertSame(1, $outcome->linesRedated);
        $this->assertSame([], $outcome->typedAdjustments);
        $this->assertSame(10.0, $outcome->balanceDiscrepancy);
        $this->assertSame([['2026-11-10', 1150.0, 'typed']], $this->checkpointsNow());
    }

    /** « Solde le plus bas » covers the older statement, and starts again from each typed balance. */
    public function testTheLowestBalanceCountsTheOlderStatementAndEveryTypedBalance(): void
    {
        $lowest = fn (): ?float => (new BalanceService($this->checkpoints, $this->transactions))
            ->getLowestBalanceSince($this->account, new \DateTimeImmutable('2025-06-01'));

        $this->import([['5', '10/11/2026', '-100,00']], 1100.0);
        $this->import([['1', '05/09/2026', '-900,00'], ['2', '20/09/2026', '950,00']], null);
        $this->assertSame(250.0, $lowest());

        $this->import([['5', '10/11/2026', '-100,00']], 90.0);
        $this->import([['7', '12/11/2026', '-20,00']], null);
        $this->assertSame(-760.0, $lowest(), 'the older days follow the corrected balance');

        $this->import([['2', '20/09/2026', '950,00']], 1200.0);
        $this->assertSame(70.0, $lowest(), '90 − 20: from the typed balance, not from 1200 − 100 − 20');
    }

    /** Dated ahead by the bank's file: not a balance the account has reached. */
    public function testALowerBalanceAfterTodayIsNotTheLowestReached(): void
    {
        $tomorrow = new \DateTimeImmutable('tomorrow');
        $this->import([['1', date('d/m/Y'), '-10,00']], 1000.0);
        $this->import([['2', $tomorrow->format('d/m/Y'), '-500,00']], 500.0);

        $lowest = (new BalanceService($this->checkpoints, $this->transactions))
            ->getLowestBalanceSince($this->account, new \DateTimeImmutable('-18 months'));

        $this->assertSame(1000.0, $lowest);
    }

    public function testAnAccountKnownOnlyFromTomorrowHasNoLowestBalance(): void
    {
        $tomorrow = (new \DateTimeImmutable('tomorrow'))->format('d/m/Y');
        $this->import([['1', $tomorrow, '-10,00']], 500.0);

        $this->assertNull((new BalanceService($this->checkpoints, $this->transactions))
            ->getLowestBalanceSince($this->account, new \DateTimeImmutable('-18 months')));
    }

    /** Only refused lines: the balance would have no date, and today's could be another's. */
    public function testALaterBalanceNeedsADatedLine(): void
    {
        $this->import(self::RECENT, self::BALANCE_AFTER_RECENT);

        try {
            $this->import([['9', '12/11/2026', '-5,00', 'Refusé']], 5.0);
            $this->fail('A balance without a date was taken.');
        } catch (StatementImportRefused $e) {
            $this->assertSame(StatementImportRefused::REASON_UNEXPECTED_BALANCE, $e->reason);
        }
        $this->assertCount(1, $this->checkpointsNow());
    }

    /** @return list<array{string, float, string}> */
    private function checkpointsNow(): array
    {
        return array_values(array_map(
            static fn (BalanceCheckpoint $c): array => [$c->checkpointDate, $c->balance, $c->source],
            $this->checkpoints->findByAccountId($this->account->id)
        ));
    }

    /**
     * @param list<array{0: string, 1: string, 2: string, 3?: string}> $rows reference (empty for none), date, amount
     */
    private function import(array $rows, ?float $balance): AccountImportOutcome
    {
        $path = tempnam(sys_get_temp_dir(), 'finance_bnp_');
        $handle = fopen($path, 'w');
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, [
            'Nº de séquence', "Date d'exécution", 'Date valeur', 'Montant', 'Devise du compte', 'Numéro de compte',
            'Type de transaction', 'Contrepartie', 'Nom de la contrepartie', 'Communication', 'Détails', 'Statut',
            'Motif du refus',
        ], ';', '"', '\\');
        foreach ($rows as $row) {
            [$reference, $date, $amount] = $row;
            $details = 'VIREMENT' . ($reference !== '' ? ' REFERENCE BANQUE : ' . $reference : '');
            fputcsv($handle, [
                '2026-', $date, $date, $amount, 'EUR', self::IBAN, 'Virement', '', '', 'Test', $details, $row[3] ?? 'Accepté', '',
            ], ';', '"', '\\');
        }
        fclose($handle);

        return $this->service->import(null, $path, 'releve.csv', $balance, 1, static fn (): bool => true)->accounts[0];
    }

    private function balanceAt(string $date): ?float
    {
        return (new BalanceService($this->checkpoints, $this->transactions))
            ->getBalanceAt($this->account, new \DateTimeImmutable($date));
    }

    /** @param array<string, ?float> $expected by date, asked one by one and all at once */
    private function assertBalances(array $expected): void
    {
        $dates = array_map(static fn (string $date) => new \DateTimeImmutable($date), array_keys($expected));
        $atOnce = (new BalanceService($this->checkpoints, $this->transactions))->getBalancesAt($this->account, $dates);

        $this->assertSame($expected, $atOnce);
        foreach ($expected as $date => $balance) {
            $this->assertSame($balance, $this->balanceAt($date), $date);
        }
    }
}
