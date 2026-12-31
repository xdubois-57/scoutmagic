<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\DataMigration\Importer;

use Core\Config\ScoutYearService;
use Core\File\ChunkedUploadStore;
use Core\Import\MemberRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Security\EncryptionService;
use Modules\DataMigration\Importer\PaymentCampaignsImporter;
use Modules\DataMigration\Manifest\ManifestReader;
use Modules\DataMigration\Repository\ItemMappingRepository;
use Modules\DataMigration\Repository\Run;
use Modules\DataMigration\Repository\RunRepository;
use Modules\DataMigration\Service\ImportEngine;
use Modules\DataMigration\Service\MissingScoutYears;
use Modules\DataMigration\Service\RunService;
use Modules\DataMigration\Service\UploadStorage;
use Modules\Finance\Repository\Account;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\CampaignRepository;
use Modules\Finance\Repository\CampaignRowRepository;
use Modules\Finance\Repository\CategoryRepository;
use Modules\Finance\Repository\ExpectedReceivableRepository;
use Modules\Finance\Repository\MemberLookupRepository;
use Modules\Finance\Repository\Transaction;
use Modules\Finance\Repository\TransactionRepository;
use Modules\Finance\Service\CampaignImportWriter;
use Modules\Finance\Service\FinanceJournal;
use Modules\Finance\Service\ImposedCommunicationService;
use Modules\Finance\Service\ReceivableAllocationService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Finance\FinanceTestHelper;
use Tests\UsesProductionEngine;

/**
 * « Campagnes de paiement », end to end on the engine production runs, with
 * the committed archives of `tests/fixtures/data-migration/
 * scoutmagic-payment-campaigns/` and the finance module as it is wired: one
 * item per slice, so that everything here survives an interruption.
 */
#[Group('database')]
final class PaymentCampaignsImportOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private const FIXTURES = __DIR__ . '/../../../fixtures/data-migration/scoutmagic-payment-campaigns/';
    private const TWO_PARTS = '+++412/0000/45144+++';

    private \PDO $pdo;
    private string $storage = '';
    private TransactionRepository $transactions;
    private ReceivableAllocationService $allocations;
    private PaymentCampaignsImporter $importer;
    private RunService $service;
    private int $yearId;
    private int $accountId;
    private int $adminId;
    private int $memberId;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->storage = sys_get_temp_dir() . '/dm_campaigns_' . bin2hex(random_bytes(6));
        mkdir($this->storage, 0700, true);
        $now = new \DateTimeImmutable('2026-12-31 10:00:00');
        $clock = static fn (): \DateTimeImmutable => $now;

        $encryption = new EncryptionService(random_bytes(32), random_bytes(32));
        $journal = new JournalService(new JournalRepository($this->pdo));
        $this->yearId = FinanceTestHelper::createScoutYear($this->pdo, '2026-2027', '2026-09-01', '2027-08-31');
        $accounts = new AccountRepository($this->pdo, $encryption);
        $this->accountId = $accounts->create('Unité', Account::TYPE_BANK, null, 'BE68539007547034', 'Unité', 'intendant');
        $this->adminId = $this->member('E2E-ADMIN');
        $this->memberId = $this->member('E2E-MEMBER');

        $receivables = new ExpectedReceivableRepository($this->pdo, $encryption);
        $this->transactions = new TransactionRepository($this->pdo, $encryption);
        $this->allocations = FinanceTestHelper::allocationService($this->pdo, $encryption, $receivables);
        $gestures = new FinanceJournal($journal);
        $writer = new CampaignImportWriter(
            $this->pdo,
            new CampaignRepository($this->pdo),
            new CampaignRowRepository($this->pdo, $encryption),
            new MemberLookupRepository($this->pdo),
            $receivables,
            new ImposedCommunicationService(
                $receivables,
                $this->transactions,
                $accounts,
                $this->allocations,
                FinanceTestHelper::receivableService($this->pdo, $encryption, $receivables),
                $gestures
            ),
            $this->allocations,
            $gestures,
            $accounts,
            new CategoryRepository($this->pdo),
            $encryption,
            $journal
        );
        $this->importer = new PaymentCampaignsImporter(
            $writer,
            new MemberRepository($this->pdo),
            new ItemMappingRepository($this->pdo)
        );

        $runs = new RunRepository($this->pdo, $encryption);
        $uploads = new UploadStorage($this->storage);
        $years = new MissingScoutYears(new ScoutYearService($this->pdo), $clock);
        $this->service = new RunService(
            $runs,
            new ImportEngine(
                $this->pdo,
                $runs,
                new ItemMappingRepository($this->pdo),
                $years,
                $uploads,
                new ManifestReader(),
                $journal,
                0.0,
                $clock
            ),
            $years,
            $uploads,
            new ChunkedUploadStore($this->storage),
            $journal,
            $clock
        );
    }

    protected function tearDown(): void
    {
        if ($this->storage !== '') {
            self::removeTree($this->storage);
        }
    }

    public function testTheAnalysisAnnouncesWhatTheMovementsPayAndWritesNothing(): void
    {
        $this->movement('2025-09-20', 90.0);
        $this->movement('2026-09-20', 45.0);

        $run = $this->analysed('exemple.zip');

        $this->assertSame(5, $run->analysis['total']);
        $this->assertSame(5, $run->analysis['to_import']);
        $this->assertSame([], $run->analysis['ignored']);
        $this->assertSame(
            ['campaign' => 2, 'paid' => 1, 'too_early' => 1, 'unpaid' => 2, 'waived' => 1],
            $this->sorted($run->analysis['tags'])
        );
        foreach (['finance_campaigns', 'finance_expected_receivables', 'finance_categories', 'data_migration_items'] as $t) {
            $this->assertSame(0, $this->rowsIn($t), $t);
        }
    }

    public function testTheExampleArchiveGivesOpenCampaignsPaidByTheMovementsOnFile(): void
    {
        $lastYear = $this->movement('2025-09-20', 90.0);
        $paid = $this->movement('2026-09-20', 45.0);

        $run = $this->imported('exemple.zip');

        $this->assertSame(Run::DONE, $run->state);
        $this->assertSame([5, 0, []], [$run->report['imported'], $run->report['errors'], $run->report['ignored']]);

        $this->assertSame(
            [
                ['Cotisations 2026-2027', $this->yearId, $this->accountId, 'open', null, null, '["Section","Fratrie"]'],
                ['Camp de Pâques', $this->yearId, $this->accountId, 'open', null, null, '[]'],
            ],
            $this->select('SELECT label, scout_year_id, account_id, status, source_file_id, notified_at, merge_columns
                FROM finance_campaigns ORDER BY id')
        );
        $this->assertSame(
            [
                [self::TWO_PARTS, 9000, $this->adminId, 'Cotisations', 0],
                ['+++412/0000/77375+++', 4500, $this->memberId, 'Cotisations', 0],
                ['+++418/0000/45115+++', 4500, $this->adminId, 'Camps', 1],
            ],
            $this->select('SELECT r.communication, r.amount_due_cents, r.member_id, c.name, r.waived_at IS NOT NULL
                FROM finance_expected_receivables r
                JOIN finance_campaign_rows w ON w.id = r.source_reference_id AND w.member_id = r.member_id
                JOIN finance_categories c ON c.id = r.category_id
                WHERE r.source_module = \'finance\' ORDER BY r.id')
        );
        $wanted = [[$lastYear, 0], [$paid, 4500]];
        $this->assertSame($wanted, $this->allocated());

        // A statement imported later: the next payment is matched, and the
        // one set aside stays so.
        $rest = $this->movement('2026-12-20', 45.0);
        $this->allocations->reconcileAccount($this->accountId);
        $this->assertSame([...$wanted, [$rest, 4500]], $this->allocated());
    }

    public function testNobodyIsToldAndNothingPersonalIsKeptBesideTheCampaign(): void
    {
        $this->imported('exemple.zip');

        foreach (['notifications', 'mail_deferred_messages', 'mail_send_receipts'] as $table) {
            $this->assertSame(0, $this->rowsIn($table), $table);
        }
        $this->assertSame(
            [[2]],
            $this->select("SELECT COUNT(*) FROM event_log WHERE event_type = 'campaign_imported'")
        );
        foreach (['event_log', 'data_migration_items', 'data_migration_runs'] as $table) {
            $dump = (string) json_encode($this->select('SELECT * FROM ' . $table), JSON_UNESCAPED_SLASHES);
            foreach (['deux fois', 'Louveteaux', '412/0000', '412000045144'] as $personal) {
                $this->assertStringNotContainsString($personal, $dump, $table);
            }
        }
    }

    public function testTheSameFileRunAgainWritesNothingTwice(): void
    {
        $run = $this->imported('exemple.zip');

        $again = $this->drive($this->service->restart($this->importer, $run, null) ?? $this->fail('No restart.'));
        $this->assertSame([5, 0], [$again->analysis['present'], $again->analysis['to_import']]);
        $again = $this->drive($this->service->confirm($again, []) ?? $this->fail('Not confirmed.'));

        $this->assertSame([0, 5], [$again->report['imported'], $again->report['present']]);
        $this->assertSame([2, 3], [$this->rowsIn('finance_campaigns'), $this->rowsIn('finance_expected_receivables')]);
    }

    public function testAnImportInterruptedBetweenTwoLinesIsCompleted(): void
    {
        $run = $this->analysed('exemple.zip');
        $run = $this->service->confirm($run, []) ?? $this->fail('Not confirmed.');
        for ($i = 0; $i < 50 && $this->rowsIn('finance_campaign_rows') === 0; $i++) {
            $run = $this->service->advance($this->importer, $run);
        }
        $run = $this->service->pause($run);
        $this->assertSame([2, 1], [$this->rowsIn('finance_campaigns'), $this->rowsIn('finance_campaign_rows')]);

        $run = $this->drive($this->service->resume($run));

        $this->assertSame([Run::DONE, 5, 0], [$run->state, $run->report['imported'], $run->report['errors']]);
        $this->assertSame([2, 3], [$this->rowsIn('finance_campaigns'), $this->rowsIn('finance_campaign_rows')]);
    }

    /** The missing lines of a campaign already here are added to it. */
    public function testAMemberAddedSinceGetsTheirLineOnTheNextRun(): void
    {
        $this->pdo->prepare('DELETE FROM members WHERE id = ?')->execute([$this->memberId]);
        $run = $this->imported('exemple.zip');
        $this->assertSame([PaymentCampaignsImporter::REASON_UNKNOWN_MEMBER => 1], $run->report['ignored']);

        $this->member('E2E-MEMBER');
        $again = $this->drive($this->service->restart($this->importer, $run, null) ?? $this->fail('No restart.'));
        $again = $this->drive($this->service->confirm($again, []) ?? $this->fail('Not confirmed.'));

        $this->assertSame([1, 4], [$again->report['imported'], $again->report['present']]);
        $this->assertSame([2, 3], [$this->rowsIn('finance_campaigns'), $this->rowsIn('finance_campaign_rows')]);
    }

    public function testEachInvalidObjectHasItsReasonAndTheOthersAreImported(): void
    {
        $run = $this->analysed('elements-invalides.zip');

        $this->assertSame([18, 2, 4], [$run->analysis['total'], $run->analysis['to_import'], $run->analysis['ambiguous']]);
        $ignored = $this->sorted([
            PaymentCampaignsImporter::REASON_ACCOUNT => 1,
            PaymentCampaignsImporter::REASON_UNKNOWN_CAMPAIGN => 1,
            PaymentCampaignsImporter::REASON_UNKNOWN_MEMBER => 1,
            PaymentCampaignsImporter::REASON_INVALID_COMMUNICATION => 1,
            PaymentCampaignsImporter::REASON_AMOUNT => 1,
            PaymentCampaignsImporter::REASON_NO_AMOUNT => 1,
            PaymentCampaignsImporter::REASON_AMOUNT_TOO_HIGH => 1,
            'Ligne illisible : champ « reconcile_from » absent ou invalide' => 1,
            'Ligne illisible : champ « label » absent ou invalide' => 1,
            'Ligne illisible : champ « waived » absent ou invalide' => 1,
            'Ligne illisible : pas un objet JSON' => 1,
            'Identifiant déjà porté par une ligne précédente du fichier' => 1,
        ]);
        $this->assertSame($ignored, $this->sorted($run->analysis['ignored']));

        $run = $this->drive($this->service->confirm($run, []) ?? $this->fail('Not confirmed.'));

        $this->assertSame([2, 0], [$run->report['imported'], $run->report['errors']]);
        $this->assertSame([1, 1], [$this->rowsIn('finance_campaigns'), $this->rowsIn('finance_campaign_rows')]);
    }

    /** The year running is the site's own to create, never an import's. */
    public function testWithoutTheScoutYearRunningNothingIsImported(): void
    {
        $this->pdo->prepare("UPDATE scout_years SET label = '2025-2026' WHERE id = ?")->execute([$this->yearId]);

        $run = $this->imported('exemple.zip');

        $this->assertSame(0, $run->report['imported']);
        $this->assertSame(0, $run->report['errors']);
        $this->assertSame(0, $this->rowsIn('finance_campaigns'));
    }

    /** @return array<string, array{string, string}> */
    public static function refusedArchives(): array
    {
        return [
            'wrong fingerprint' => ['empreinte-fausse.zip', 'ne correspond pas au manifeste'],
            'unknown major version' => ['version-majeure-inconnue.zip', 'version 2.0.0'],
            'extension not accepted' => ['extension-refusee.zip', ''],
            'one file too many' => ['fichier-en-trop.zip', ''],
        ];
    }

    #[DataProvider('refusedArchives')]
    public function testABrokenArchiveIsRefusedWholeBeforeAnyWrite(string $fixture, string $expected): void
    {
        $run = $this->drive($this->deposit(self::FIXTURES . $fixture));

        $this->assertSame(Run::ABANDONED, $run->state);
        $this->assertStringContainsString($expected, (string) $run->rejectionReason);
        $this->assertSame(0, $this->rowsIn('finance_campaigns'));
    }

    /**
     * @param array<string, int> $counts
     * @return array<string, int>
     */
    private function sorted(array $counts): array
    {
        ksort($counts);

        return $counts;
    }

    private function member(string $deskId): int
    {
        $this->pdo->prepare('INSERT INTO members (desk_id) VALUES (?)')->execute([$deskId]);

        return (int) $this->pdo->lastInsertId();
    }

    /** A payment carrying the first line's communication. */
    private function movement(string $date, float $amount): int
    {
        return $this->transactions->create(
            $this->accountId,
            $this->yearId,
            uniqid('ref-', true),
            $date,
            'VIREMENT ' . self::TWO_PARTS,
            $amount,
            null,
            null,
            Transaction::SOURCE_IMPORT,
            '2026-10-01 10:00:00'
        );
    }

    /** @return list<list<mixed>> movement, cents */
    private function allocated(): array
    {
        return $this->select(
            'SELECT transaction_id, amount_cents FROM finance_receivable_allocations ORDER BY transaction_id'
        );
    }

    /** @return list<list<mixed>> */
    private function select(string $sql): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute();

        return $stmt->fetchAll(\PDO::FETCH_NUM);
    }

    private function rowsIn(string $table): int
    {
        // A table name cannot be bound, so each one has its whole statement.
        $sql = match ($table) {
            'finance_campaigns' => 'SELECT COUNT(*) FROM finance_campaigns',
            'finance_campaign_rows' => 'SELECT COUNT(*) FROM finance_campaign_rows',
            'finance_expected_receivables' => 'SELECT COUNT(*) FROM finance_expected_receivables',
            'finance_categories' => 'SELECT COUNT(*) FROM finance_categories',
            'data_migration_items' => 'SELECT COUNT(*) FROM data_migration_items',
            'notifications' => 'SELECT COUNT(*) FROM notifications',
            'mail_deferred_messages' => 'SELECT COUNT(*) FROM mail_deferred_messages',
            'mail_send_receipts' => 'SELECT COUNT(*) FROM mail_send_receipts',
            default => throw new \InvalidArgumentException('Unexpected table: ' . $table),
        };

        return (int) $this->select($sql)[0][0];
    }

    private function imported(string $fixture): Run
    {
        return $this->drive($this->service->confirm($this->analysed($fixture), []) ?? $this->fail('Not confirmed.'));
    }

    private function analysed(string $fixture): Run
    {
        // A copy: the deposit moves its fragment, and the fixture stays.
        $copy = sys_get_temp_dir() . '/dm_campaigns_fixture_' . bin2hex(random_bytes(6)) . '.zip';
        copy(self::FIXTURES . $fixture, $copy);

        return $this->analysedArchive($copy);
    }

    private function analysedArchive(string $zip): Run
    {
        $run = $this->drive($this->deposit($zip));
        $this->assertSame(Run::ANALYSED, $run->state, (string) $run->rejectionReason);

        return $run;
    }

    private function deposit(string $zip): Run
    {
        $chunk = sys_get_temp_dir() . '/dm_campaigns_chunk_' . bin2hex(random_bytes(6));
        copy($zip, $chunk);

        $result = $this->service->receiveChunk(
            $this->importer,
            bin2hex(random_bytes(16)),
            'test-session',
            0,
            $chunk,
            true,
            'campagnes.zip',
            null
        );
        @unlink($chunk);

        return $result['run'] ?? $this->fail('The last fragment created no run.');
    }

    private function drive(Run $run): Run
    {
        for ($i = 0; $i < 200 && in_array($run->state, [Run::UPLOADED, Run::CONFIRMED, Run::RUNNING], true); $i++) {
            $run = $this->service->advance($this->importer, $run);
        }

        return $run;
    }

    private static function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            @unlink($path);

            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::removeTree($path . '/' . $entry);
            }
        }
        @rmdir($path);
    }
}
