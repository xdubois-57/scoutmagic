<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Finance\Service;

use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Security\EncryptionService;
use Modules\Finance\Api\CommunicationAlreadyIssued;
use Modules\Finance\Api\FinanceException;
use Modules\Finance\Api\ImportedCampaign;
use Modules\Finance\Api\ImportedCampaignRow;
use Modules\Finance\Repository\Account;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\CampaignRepository;
use Modules\Finance\Repository\CampaignRowRepository;
use Modules\Finance\Repository\CategoryRepository;
use Modules\Finance\Repository\ExpectedReceivable;
use Modules\Finance\Repository\ExpectedReceivableRepository;
use Modules\Finance\Repository\MemberLookupRepository;
use Modules\Finance\Repository\Transaction;
use Modules\Finance\Repository\TransactionRepository;
use Modules\Finance\Service\CampaignImportService;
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
 * The finance side of « Campagnes de paiement » (issue #2273,
 * Api\CampaignImportInterface), on the production engine: the
 * communication's registry, the carrying movements' index and the foreign
 * keys decide here.
 */
#[Group('database')]
final class CampaignImportOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private const COMMUNICATION = '+++123/4567/89002+++';
    private const FROM = '2026-10-01';

    private \PDO $pdo;
    private EncryptionService $encryption;
    private ExpectedReceivableRepository $receivables;
    private TransactionRepository $transactions;
    private CampaignRepository $campaigns;
    private CampaignRowRepository $rows;
    private ReceivableAllocationService $allocations;
    private CampaignImportWriter $writer;
    private int $yearId;
    private int $accountId;
    private int $categoryId;
    private int $memberId;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->receivables = new ExpectedReceivableRepository($this->pdo, $this->encryption);
        $this->transactions = new TransactionRepository($this->pdo, $this->encryption);
        $this->campaigns = new CampaignRepository($this->pdo);
        $this->rows = new CampaignRowRepository($this->pdo, $this->encryption);
        $this->allocations = FinanceTestHelper::allocationService($this->pdo, $this->encryption, $this->receivables);
        $accounts = new AccountRepository($this->pdo, $this->encryption);
        $journal = new JournalService(new JournalRepository($this->pdo));
        $gestures = new FinanceJournal($journal);
        $this->writer = new CampaignImportWriter(
            $this->pdo,
            $this->campaigns,
            $this->rows,
            new MemberLookupRepository($this->pdo),
            $this->receivables,
            new ImposedCommunicationService(
                $this->receivables,
                $this->transactions,
                $accounts,
                $this->allocations,
                FinanceTestHelper::receivableService($this->pdo, $this->encryption, $this->receivables),
                $gestures
            ),
            $this->allocations,
            $gestures,
            $accounts,
            new CategoryRepository($this->pdo),
            $this->encryption,
            $journal
        );
        $this->yearId = FinanceTestHelper::createScoutYear($this->pdo, '2026-2027', '2026-09-01', '2027-08-31');
        $this->accountId = $accounts->create('Unité', Account::TYPE_BANK, null, 'BE00000000000001', 'Unité', 'intendant');
        $this->categoryId = FinanceTestHelper::createCategory($this->pdo, 'Cotisations');
        $this->memberId = $this->member('D-100');
    }

    public function testAnImportedCampaignIsOpenWithoutAWorkbookAndNobodyWasNotified(): void
    {
        $id = $this->campaign(['Section']);

        $campaign = $this->campaigns->findById($id);
        $this->assertNotNull($campaign);
        $this->assertTrue($campaign->isOpen());
        $this->assertSame('Cotisations 2026-2027', $campaign->label);
        $this->assertNull($campaign->sourceFileId);
        $this->assertSame('', $campaign->sourceFilename);
        $this->assertNull($campaign->notifiedAt);
        $this->assertSame(['Section'], $campaign->mergeColumns);
        $this->assertSame($this->accountId, $this->writer->accountIdOf($id));
        $this->assertNull($this->writer->accountIdOf(999999));
        $this->assertSame(1, $this->journalled('campaign_imported'));
        $this->assertSame(0, $this->journalled('campaign_created'));
    }

    public function testALineIsAskedUnderTheCommunicationTheFamilyHasAndNamesItsMember(): void
    {
        $rowId = $this->writer->addRow($this->campaign(), $this->row(
            communication: '123 4567 89002',
            note: 'Paie en deux fois',
            mergeFields: ['Totem' => 'Bagheera'],
            sourceLine: 12
        ));

        $receivable = $this->receivableOf($rowId);
        $this->assertSame(self::COMMUNICATION, $receivable->communication);
        $this->assertSame(4500, $receivable->amountDueCents);
        $this->assertSame($this->memberId, $receivable->memberId, 'the family finds it by the member');
        $this->assertSame($this->categoryId, $receivable->categoryId);
        $this->assertFalse($receivable->isWaived());

        $row = $this->rows->findById($rowId);
        $this->assertSame('Paie en deux fois', $row?->note);
        $this->assertSame(['Totem' => 'Bagheera'], $row?->mergeData);
        $this->assertSame(12, $row?->sourceLine);
        $raw = $this->pdo->query('SELECT note, merge_data FROM finance_campaign_rows')->fetch(\PDO::FETCH_NUM);
        $this->assertStringNotContainsString('deux fois', (string) $raw[0]);
        $this->assertStringNotContainsString('Bagheera', (string) $raw[1]);
    }

    /** The purge of a past season finds what to forget by the campaign's columns. */
    public function testAFieldNoColumnAnnouncedIsAddedToThem(): void
    {
        $id = $this->campaign(['Section']);

        $this->writer->addRow($id, $this->row(mergeFields: ['Section' => 'Louveteaux', 'Totem' => 'Bagheera']));

        $this->assertSame(['Section', 'Totem'], $this->campaigns->findById($id)?->mergeColumns);
    }

    /** The column holding them is a TEXT: cut short, the purge would no longer find the campaign. */
    public function testALineWhoseNewColumnsNoLongerFitIsRefused(): void
    {
        $id = $this->campaign([str_repeat('a', 40000)]);

        try {
            $this->writer->addRow($id, $this->row(mergeFields: [str_repeat('b', 30000) => 'x']));
            $this->fail('The line was written.');
        } catch (FinanceException) {
            $this->assertCount(1, $this->campaigns->findById($id)->mergeColumns ?? []);
            $this->assertSame(0, $this->rows->countByCampaignId($id));
        }
    }

    public function testAMovementOfTheCampaignPaysAndAnEarlierOneNeverDoes(): void
    {
        $earlier = $this->movement('2026-09-30');
        $paid = $this->movement(self::FROM);

        $rowId = $this->writer->addRow($this->campaign(), $this->row(amountCents: 9000));

        $receivable = $this->receivableOf($rowId);
        $wanted = [[$earlier, 0, 'manual'], [$paid, 4500, 'manual']];
        $this->assertSame($wanted, $this->allocationsOf($receivable->id));

        // What runs after a bank import, and every night.
        $later = $this->movement('2026-11-15', 10.0);
        $this->allocations->reconcileAccount($this->accountId);
        $this->allocations->reconcileAccount($this->accountId);

        $this->assertSame([...$wanted, [$later, 1000, 'auto']], $this->allocationsOf($receivable->id));
        $settlement = $this->allocations->settlementFor($receivable);
        $this->assertSame(5500, $settlement->amountDesignatedCents);
        $this->assertSame(0, $settlement->amountOverpaidCents);
    }

    public function testALineClosedByHandIsAbandonedAndSaysSoInTheJournal(): void
    {
        $rowId = $this->writer->addRow($this->campaign(), $this->row(waived: true));

        $this->assertTrue($this->receivableOf($rowId)->isWaived());
        $context = $this->pdo->query("SELECT context FROM event_log WHERE event_type = 'allocation_changed'")
            ->fetchColumn();
        $this->assertStringContainsString('waive', (string) $context);
    }

    /** One line that cannot be written leaves nothing behind, and the others land. */
    public function testALineRefusedLeavesTheOthersAlone(): void
    {
        $id = $this->campaign();
        try {
            $this->writer->addRow($id, $this->row(memberId: 999999));
            $this->fail('A line was written for a member who does not exist.');
        } catch (FinanceException) {
            $this->assertSame(0, $this->rows->countByCampaignId($id));
        }

        $this->writer->addRow($id, $this->row());

        $this->assertSame(1, $this->rows->countByCampaignId($id));
    }

    public function testACommunicationAlreadyGivenLeavesNoLine(): void
    {
        $id = $this->campaign();
        $this->writer->addRow($id, $this->row());
        $this->assertTrue($this->writer->communicationStanding(self::COMMUNICATION, $this->accountId)->isTaken());

        try {
            $this->writer->addRow($id, $this->row(memberId: $this->member('D-200')));
            $this->fail('Two lines share a communication.');
        } catch (CommunicationAlreadyIssued) {
            $this->assertSame(1, $this->rows->countByCampaignId($id));
        }
    }

    /** The migration writes a line with its own correspondence: both go, or neither. */
    public function testALineLeavesWithTheTransactionOfItsCaller(): void
    {
        $id = $this->campaign();
        $this->pdo->beginTransaction();
        $this->writer->addRow($id, $this->row());
        $this->assertTrue($this->pdo->inTransaction());
        $this->pdo->rollBack();

        $this->assertSame(0, $this->rows->countByCampaignId($id));
        $this->assertFalse($this->writer->communicationStanding(self::COMMUNICATION, $this->accountId)->isTaken());
    }

    public function testAMergedMemberIsReplacedByTheOneTheyBecame(): void
    {
        $old = $this->member('D-099');
        $this->pdo->prepare('UPDATE members SET merged_into_member_id = ? WHERE id = ?')
            ->execute([$this->memberId, $old]);

        $rowId = $this->writer->addRow($this->campaign(), $this->row(memberId: $old));

        $this->assertSame($this->memberId, $this->rows->findById($rowId)?->memberId);
        $this->assertSame($this->memberId, $this->receivableOf($rowId)->memberId);
    }

    public function testTheStandingWritesNothing(): void
    {
        $this->movement(self::FROM);

        $standing = $this->writer->communicationStanding(self::COMMUNICATION, $this->accountId);

        $this->assertCount(1, $standing->paying(self::FROM));
        $this->assertFalse($standing->isTaken());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM finance_issued_communications')->fetchColumn());
        $this->assertFalse($this->writer->communicationStanding('123/4567/89003', $this->accountId)->isValid());
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function unusableLines(): iterable
    {
        yield 'nothing to pay' => [['amountCents' => 0]];
        yield 'a negative amount' => [['amountCents' => -4500]];
        yield 'above the ceiling' => [['amountCents' => CampaignImportService::MAX_AMOUNT_CENTS + 1]];
        yield 'a date that is none' => [['reconcileFrom' => '2026-02-30']];
        yield 'an invalid communication' => [['communication' => '+++123/4567/89003+++']];
        yield 'a category that is none' => [['categoryId' => 999999]];
    }

    /** @param array<string, mixed> $changed */
    #[DataProvider('unusableLines')]
    public function testAnUnusableLineIsRefusedAndLeavesNothing(array $changed): void
    {
        $id = $this->campaign();
        try {
            $this->writer->addRow($id, $this->row(...$changed));
            $this->fail('An unusable line was written.');
        } catch (FinanceException) {
            $this->assertSame(0, $this->rows->countByCampaignId($id));
        }
    }

    public function testALineOfNoCampaignIsRefused(): void
    {
        $this->expectException(FinanceException::class);
        $this->writer->addRow(999999, $this->row());
    }

    public function testACampaignNeedsAUsableNameAndAnAccount(): void
    {
        foreach ([[' ', $this->accountId], [str_repeat('é', 151), $this->accountId], ['Camp', 999999]] as [$label, $account]) {
            try {
                $this->writer->createCampaign(new ImportedCampaign($label, $this->yearId, $account, [], null));
                $this->fail('An unusable campaign was created.');
            } catch (FinanceException) {
                $this->assertSame([], $this->campaigns->findAll());
            }
        }
    }

    /** The accounts and categories are found as the movements' notes find them (Service\ImportTargets). */
    public function testAnAccountAndACategoryAreFoundByWhatTheFormerSiteCallsThem(): void
    {
        $this->assertSame([$this->accountId], $this->writer->accountIdsForIban('be00 0000 0000 0001'));
        $this->assertSame($this->categoryId, $this->writer->categoryIdByName('cotisations'));
        $this->assertTrue($this->writer->canCreateCategory('Camps'));
        $this->assertSame($this->writer->createCategory('Camps', null), $this->writer->categoryIdByName('CAMPS'));
    }

    /** @param list<string> $mergeColumns */
    private function campaign(array $mergeColumns = []): int
    {
        return $this->writer->createCampaign(
            new ImportedCampaign(' Cotisations 2026-2027 ', $this->yearId, $this->accountId, $mergeColumns, null)
        );
    }

    /** @param array<string, string> $mergeFields */
    private function row(
        ?int $memberId = null,
        int $amountCents = 4500,
        string $communication = self::COMMUNICATION,
        ?int $categoryId = null,
        string $reconcileFrom = self::FROM,
        bool $waived = false,
        ?string $note = null,
        array $mergeFields = [],
        ?int $sourceLine = null
    ): ImportedCampaignRow {
        return new ImportedCampaignRow(
            $memberId ?? $this->memberId,
            $amountCents,
            $communication,
            $categoryId ?? $this->categoryId,
            $reconcileFrom,
            $waived,
            $note,
            $mergeFields,
            $sourceLine,
            null
        );
    }

    private function member(string $deskId): int
    {
        $this->pdo->prepare('INSERT INTO members (desk_id) VALUES (?)')->execute([$deskId]);

        return (int) $this->pdo->lastInsertId();
    }

    private function receivableOf(int $rowId): ExpectedReceivable
    {
        $found = $this->receivables->findBySource('finance', $rowId);
        $this->assertCount(1, $found, 'one receivable per line');

        return $found[0];
    }

    private function journalled(string $type): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM event_log WHERE event_type = ?');
        $stmt->execute([$type]);

        return (int) $stmt->fetchColumn();
    }

    /** @return list<array{0: int, 1: int, 2: string}> */
    private function allocationsOf(int $receivableId): array
    {
        $stmt = $this->pdo->prepare('SELECT transaction_id, amount_cents, source
            FROM finance_receivable_allocations WHERE receivable_id = ? ORDER BY transaction_id');
        $stmt->execute([$receivableId]);

        return array_map(
            static fn (array $row): array => [(int) $row[0], (int) $row[1], (string) $row[2]],
            $stmt->fetchAll(\PDO::FETCH_NUM)
        );
    }

    /** A credit carrying the communication. */
    private function movement(string $date, float $amount = 45.0): int
    {
        return $this->transactions->create(
            $this->accountId,
            $this->yearId,
            uniqid('ref-', true),
            $date,
            'VIREMENT ' . self::COMMUNICATION,
            $amount,
            null,
            null,
            Transaction::SOURCE_IMPORT,
            '2026-10-01 10:00:00'
        );
    }
}
