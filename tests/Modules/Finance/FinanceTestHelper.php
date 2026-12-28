<?php

declare(strict_types=1);

namespace Tests\Modules\Finance;

use Core\Config\ScoutYearService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Scheduler\SchedulerRepository;
use Core\Scheduler\SchedulerService;
use Core\Security\EncryptionService;
use Modules\Finance\Parser\BankStatementParserFactory;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\AiCategorySuggestionRepository;
use Modules\Finance\Repository\AttachmentRepository;
use Modules\Finance\Repository\BalanceCheckpointRepository;
use Modules\Finance\Repository\CategoryRepository;
use Modules\Finance\Repository\CategoryRuleRepository;
use Modules\Finance\Repository\FiscalYearRepository;
use Modules\Finance\Repository\StatementImportRepository;
use Modules\Finance\Repository\TransactionAttachmentRepository;
use Modules\Finance\Repository\TransactionRepository;
use Modules\Finance\Service\AiCategorizationService;
use Modules\Finance\Service\BalanceService;
use Modules\Finance\Service\BulkCategorizationService;
use Modules\Finance\Service\CategoryRuleEngine;
use Modules\Finance\Service\FinanceJournal;
use Modules\Finance\Service\ImportService;
use Modules\Finance\Service\ReceiptMatchingService;

/**
 * Creates the finance module's SQLite test tables (mirrors
 * modules/finance/schema.sql) on top of the shared core test database —
 * same convention as Tests\Modules\Calendar\CalendarTestHelper.
 */
class FinanceTestHelper
{
    public static function createTables(\PDO $pdo): void
    {
        // No finance_fiscal_years table — a fiscal year is a scout year
        // (the shared core `scout_years` table, already created by
        // Tests\DatabaseTestHelper::createTestDatabase()).

        $pdo->exec('CREATE TABLE finance_accounts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            account_type TEXT NOT NULL,
            section_id INTEGER,
            iban BLOB,
            iban_blind_index TEXT,
            holder_name BLOB,
            role_min_view TEXT NOT NULL DEFAULT \'intendant\',
            status TEXT NOT NULL DEFAULT \'draft\',
            is_default INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (section_id) REFERENCES sections(id)
        )');

        $pdo->exec('CREATE TABLE finance_categories (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            description TEXT NOT NULL DEFAULT \'\',
            is_active INTEGER NOT NULL DEFAULT 1,
            is_default INTEGER NOT NULL DEFAULT 0,
            sort_order INTEGER NOT NULL DEFAULT 0,
            account_id INTEGER,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (account_id) REFERENCES finance_accounts(id)
        )');

        $pdo->exec('CREATE TABLE finance_category_rules (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            category_id INTEGER NOT NULL,
            priority INTEGER NOT NULL DEFAULT 0,
            keyword_pattern TEXT,
            counterparty_account_pattern TEXT,
            amount_range TEXT,
            is_active INTEGER NOT NULL DEFAULT 1,
            is_system INTEGER NOT NULL DEFAULT 0,
            is_default INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (category_id) REFERENCES finance_categories(id)
        )');

        $pdo->exec('CREATE TABLE finance_transactions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            account_id INTEGER NOT NULL,
            fiscal_year_id INTEGER NOT NULL,
            fiscal_year_by_hand INTEGER NOT NULL DEFAULT 0,
            bank_reference TEXT,
            transaction_date TEXT NOT NULL,
            label BLOB NOT NULL,
            amount REAL NOT NULL,
            category_id INTEGER,
            category_source TEXT,
            comment TEXT,
            counterparty_name TEXT,
            counterparty_account TEXT,
            extra_details TEXT,
            structured_communication TEXT,
            communications_indexed INTEGER NOT NULL DEFAULT 0,
            not_a_receivable_at TEXT,
            not_a_receivable_by INTEGER,
            source TEXT NOT NULL,
            imported_at TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE(account_id, bank_reference),
            FOREIGN KEY (account_id) REFERENCES finance_accounts(id),
            FOREIGN KEY (fiscal_year_id) REFERENCES scout_years(id),
            FOREIGN KEY (category_id) REFERENCES finance_categories(id)
        )');

        $pdo->exec('CREATE TABLE finance_movement_communications (
            transaction_id INTEGER NOT NULL,
            communication_index TEXT NOT NULL,
            PRIMARY KEY (transaction_id, communication_index),
            FOREIGN KEY (transaction_id) REFERENCES finance_transactions(id) ON DELETE CASCADE
        )');

        $pdo->exec('CREATE TABLE finance_issued_communications (
            communication TEXT NOT NULL PRIMARY KEY,
            first_issued_at TEXT NOT NULL
        )');

        $pdo->exec('CREATE TABLE finance_balance_checkpoints (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            account_id INTEGER NOT NULL,
            checkpoint_date TEXT NOT NULL,
            balance REAL NOT NULL,
            source TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (account_id) REFERENCES finance_accounts(id)
        )');

        $pdo->exec('CREATE TABLE finance_statement_imports (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            account_id INTEGER NOT NULL,
            bank_code TEXT NOT NULL,
            original_filename TEXT NOT NULL,
            lines_total INTEGER NOT NULL DEFAULT 0,
            lines_new INTEGER NOT NULL DEFAULT 0,
            lines_duplicate INTEGER NOT NULL DEFAULT 0,
            imported_by INTEGER,
            imported_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            upload_id TEXT,
            FOREIGN KEY (account_id) REFERENCES finance_accounts(id)
        )');

        $pdo->exec('CREATE TABLE finance_attachments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            account_id INTEGER,
            file_id INTEGER NOT NULL,
            mime_type TEXT NOT NULL,
            original_filename TEXT NOT NULL,
            suggested_amount REAL,
            suggested_date TEXT,
            suggested_label TEXT,
            suggested_description TEXT,
            suggested_source TEXT,
            matching_ai_attempted_at TEXT,
            extraction_attempted_at TEXT,
            status TEXT NOT NULL DEFAULT \'active\',
            parent_attachment_id INTEGER,
            uploaded_by INTEGER,
            uploaded_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            content_hash TEXT,
            match_requires_confirmation INTEGER NOT NULL DEFAULT 0,
            purge_failed_at TEXT,
            FOREIGN KEY (account_id) REFERENCES finance_accounts(id),
            FOREIGN KEY (file_id) REFERENCES files(id),
            FOREIGN KEY (parent_attachment_id) REFERENCES finance_attachments(id)
        )');

        $pdo->exec('CREATE TABLE finance_receipt_mail_sources (
            inbound_attachment_id INTEGER NOT NULL PRIMARY KEY,
            inbound_message_id INTEGER NOT NULL,
            attachment_id INTEGER,
            reason TEXT NOT NULL,
            attempts INTEGER NOT NULL DEFAULT 1,
            recorded_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (attachment_id) REFERENCES finance_attachments(id) ON DELETE SET NULL
        )');

        $pdo->exec('CREATE TABLE finance_transaction_attachments (
            transaction_id INTEGER NOT NULL,
            attachment_id INTEGER NOT NULL,
            PRIMARY KEY (transaction_id, attachment_id),
            FOREIGN KEY (transaction_id) REFERENCES finance_transactions(id),
            FOREIGN KEY (attachment_id) REFERENCES finance_attachments(id)
        )');

        $pdo->exec('CREATE TABLE finance_receipt_match_proposals (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            attachment_id INTEGER NOT NULL,
            transaction_id INTEGER NOT NULL,
            method TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT \'proposed\',
            proposed_at TEXT NOT NULL,
            decided_at TEXT,
            decided_by INTEGER,
            UNIQUE (attachment_id, transaction_id),
            FOREIGN KEY (attachment_id) REFERENCES finance_attachments(id) ON DELETE CASCADE,
            FOREIGN KEY (transaction_id) REFERENCES finance_transactions(id) ON DELETE CASCADE
        )');

        $pdo->exec('CREATE TABLE finance_ai_category_suggestions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            suggested_name TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )');

        // Raised on 1 September 2025 unless a test says otherwise: the tests'
        // movements carry fixed dates, and a receivable born « today » is not
        // settled by a movement much older than itself (issue #2019).
        $pdo->exec('CREATE TABLE finance_expected_receivables (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            source_module TEXT NOT NULL,
            source_reference_id INTEGER NOT NULL,
            account_id INTEGER NOT NULL,
            amount_due_cents INTEGER NOT NULL,
            communication TEXT NOT NULL,
            label_encrypted BLOB NULL,
            member_id INTEGER NULL,
            category_id INTEGER NULL,
            waived_at TEXT NULL,
            waived_by INTEGER NULL,
            refund_requested_at TEXT NULL,
            refund_requested_by INTEGER NULL,
            purged_allocated_cents INTEGER NOT NULL DEFAULT 0,
            purged_surplus_cents INTEGER NOT NULL DEFAULT 0,
            purged_held_surplus_cents INTEGER NOT NULL DEFAULT 0,
            purged_refunded_cents INTEGER NOT NULL DEFAULT 0,
            purged_unvouched_cents INTEGER NULL DEFAULT NULL,
            created_at TEXT NOT NULL DEFAULT \'2025-09-01 12:00:00\',
            FOREIGN KEY (account_id) REFERENCES finance_accounts(id)
        )');

        $pdo->exec('CREATE TABLE finance_receivable_allocations (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            transaction_id INTEGER NOT NULL,
            receivable_id INTEGER NOT NULL,
            amount_cents INTEGER NOT NULL,
            source TEXT NOT NULL,
            by_treasurer INTEGER NOT NULL DEFAULT 0,
            created_by INTEGER NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE (transaction_id, receivable_id),
            FOREIGN KEY (transaction_id) REFERENCES finance_transactions(id),
            FOREIGN KEY (receivable_id) REFERENCES finance_expected_receivables(id)
        )');

        $pdo->exec('CREATE TABLE finance_campaigns (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            label TEXT NOT NULL,
            scout_year_id INTEGER NOT NULL,
            account_id INTEGER NOT NULL,
            status TEXT NOT NULL DEFAULT \'open\',
            source_file_id INTEGER NULL,
            source_filename TEXT NOT NULL DEFAULT \'\',
            merge_columns TEXT NULL,
            notified_at TEXT NULL,
            notified_by INTEGER NULL,
            closed_at TEXT NULL,
            created_by INTEGER NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (scout_year_id) REFERENCES scout_years(id),
            FOREIGN KEY (account_id) REFERENCES finance_accounts(id)
        )');

        $pdo->exec('CREATE TABLE finance_campaign_rows (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            campaign_id INTEGER NOT NULL,
            member_id INTEGER NULL,
            amount_cents INTEGER NOT NULL,
            source_line INTEGER NOT NULL DEFAULT 0,
            merge_data BLOB NULL,
            note BLOB NULL,
            note_author_id INTEGER NULL,
            note_updated_at TEXT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (campaign_id) REFERENCES finance_campaigns(id),
            FOREIGN KEY (member_id) REFERENCES members(id)
        )');
    }

    /**
     * The allocation service, wired the way the composition root wires
     * it, with the treasurer partition disabled — a test fixture assigns
     * no « Trésorier » badge, so the rule is off and the module behaves
     * exactly as it did before the partition existed.
     *
     * Here rather than repeated in eight test files because every
     * receivable status in the application now reads through it: a test
     * that built its own subtly different one would be asserting against
     * something the application never runs.
     */
    public static function allocationService(
        \PDO $pdo,
        \Core\Security\EncryptionService $encryption,
        ?\Modules\Finance\Repository\ExpectedReceivableRepository $receivableRepository = null
    ): \Modules\Finance\Service\ReceivableAllocationService {
        return new \Modules\Finance\Service\ReceivableAllocationService(
            $receivableRepository ?? new \Modules\Finance\Repository\ExpectedReceivableRepository($pdo, $encryption),
            new \Modules\Finance\Repository\ReceivableAllocationRepository($pdo),
            new \Modules\Finance\Repository\TransactionRepository($pdo, $encryption),
            new \Modules\Finance\Repository\AccountRepository($pdo, $encryption),
            new \Modules\Finance\Service\AccountVisibility(\Modules\Finance\Service\TreasurerScope::systemCaller())
        );
    }

    /**
     * Modules\Finance\Service\ExpectedReceivableService, wired onto the
     * allocation service above.
     */
    /**
     * The movement description service wired on this database (issue
     * #838), with no source describer: a receivable is named by its module
     * id and reference, as with no module enabled.
     *
     * @param (\Closure(): \DateTimeImmutable)|null $today
     */
    public static function movementDescriptions(
        \PDO $pdo,
        \Core\Security\EncryptionService $encryption,
        array $describers = [],
        ?\Closure $today = null
    ): \Modules\Finance\Service\MovementDescriptionService {
        $receivables = new \Modules\Finance\Repository\ExpectedReceivableRepository($pdo, $encryption);
        $accounts = new \Modules\Finance\Repository\AccountRepository($pdo, $encryption);
        $visibility = new \Modules\Finance\Service\AccountVisibility(\Modules\Finance\Service\TreasurerScope::systemCaller());

        return new \Modules\Finance\Service\MovementDescriptionService(
            new \Modules\Finance\Service\FirstReceiptResolver(
                new \Modules\Finance\Repository\TransactionAttachmentRepository($pdo),
                new \Modules\Finance\Repository\AttachmentRepository($pdo, $encryption)
            ),
            new \Modules\Finance\Repository\CategoryRepository($pdo),
            new \Modules\Finance\Repository\ReceivableAllocationRepository($pdo),
            $receivables,
            new \Modules\Finance\Service\ReceivablesOverviewService(
                $receivables,
                self::receivableService($pdo, $encryption, $receivables),
                $accounts,
                $visibility,
                $describers
            ),
            new \Modules\Finance\Repository\TransactionRepository($pdo, $encryption),
            $today
        );
    }

    public static function receivableService(
        \PDO $pdo,
        \Core\Security\EncryptionService $encryption,
        ?\Modules\Finance\Repository\ExpectedReceivableRepository $receivableRepository = null
    ): \Modules\Finance\Service\ExpectedReceivableService {
        $receivableRepository ??= new \Modules\Finance\Repository\ExpectedReceivableRepository($pdo, $encryption);

        return new \Modules\Finance\Service\ExpectedReceivableService(
            $receivableRepository,
            self::allocationService($pdo, $encryption, $receivableRepository),
            new \Modules\Finance\Repository\CategoryRepository($pdo),
            new \Modules\Finance\Service\FinanceJournal(
                new \Core\Journal\JournalService(new \Core\Journal\JournalRepository($pdo))
            )
        );
    }

    /**
     * An active Finance category — every receivable names one (issue #838).
     */
    public static function createCategory(\PDO $pdo, string $name = 'Divers'): int
    {
        $pdo->prepare('INSERT INTO finance_categories (name) VALUES (?)')->execute([$name]);

        return (int) $pdo->lastInsertId();
    }

    /**
     * The same on a MariaDB connection, whose column default is the server's
     * clock: every receivable this session raises from here on is born on
     * 1 September 2025 (issue #2019).
     */
    public static function raiseReceivablesInAFixedYear(\PDO $pdo): void
    {
        $pdo->exec("SET @@timestamp = UNIX_TIMESTAMP('2025-09-01 12:00:00')");
    }

    /**
     * A fiscal year is a scout year — tests that need one seed
     * `scout_years` directly (a raw insert, not
     * Core\Config\ScoutYearService::ensureYear(), so tests can use
     * arbitrary historical/future date ranges under any label).
     */
    public static function createScoutYear(\PDO $pdo, string $label, string $startDate, string $endDate, bool $isCurrent = false): int
    {
        $stmt = $pdo->prepare('INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES (?, ?, ?, ?)');
        $stmt->execute([$label, $startDate, $endDate, $isCurrent ? 1 : 0]);
        return (int) $pdo->lastInsertId();
    }

    /** The import as it runs, on real repositories and the real parsers, « today » being 15/11/2026. */
    public static function bnpImportService(\PDO $pdo, EncryptionService $encryption): ImportService
    {
        $transactions = new TransactionRepository($pdo, $encryption);
        $checkpoints = new BalanceCheckpointRepository($pdo);
        $settings = new SettingService(new SettingRepository($pdo));
        $settings->register('finance_retention_years', '100', 'number', 'Durée de conservation', 'Test', 'finance');
        $journal = new JournalService(new JournalRepository($pdo));
        $rules = new CategoryRuleEngine($transactions, new CategoryRuleRepository($pdo));

        return new ImportService(
            $pdo,
            $encryption,
            new BankStatementParserFactory(),
            new AccountRepository($pdo, $encryption),
            $transactions,
            $checkpoints,
            new StatementImportRepository($pdo),
            new FiscalYearRepository($pdo, new ScoutYearService($pdo)),
            $rules,
            new BalanceService($checkpoints, $transactions),
            new ReceiptMatchingService(
                new AttachmentRepository($pdo, $encryption),
                $transactions,
                new TransactionAttachmentRepository($pdo),
                $journal
            ),
            new BulkCategorizationService(
                $transactions,
                $rules,
                new AiCategorizationService(
                    null,
                    new CategoryRepository($pdo),
                    new AiCategorySuggestionRepository($pdo),
                    $journal
                ),
                $settings,
                new SchedulerService(new SchedulerRepository($pdo))
            ),
            FinanceTestHelper::allocationService($pdo, $encryption),
            $settings,
            new FinanceJournal($journal),
            new \DateTimeImmutable('2026-11-15')
        );
    }
}
