<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Finance\Service;

use Core\Security\EncryptionService;
use Modules\Finance\Api\CarryingMovement;
use Modules\Finance\Api\CommunicationAlreadyIssued;
use Modules\Finance\Api\FinanceException;
use Modules\Finance\Api\ImposedCommunication;
use Modules\Finance\Api\ImposedCommunicationRefused;
use Modules\Finance\Api\ImposedReceivable;
use Modules\Finance\Service\StructuredCommunicationService;
use Modules\Finance\Repository\Account;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\ExpectedReceivableRepository;
use Modules\Finance\Repository\Transaction;
use Modules\Finance\Repository\TransactionRepository;
use Modules\Finance\Service\ExpectedReceivableService;
use Modules\Finance\Service\ImposedCommunicationService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Finance\FinanceTestHelper;
use Tests\UsesProductionEngine;

/**
 * One communication, one receivable, for the whole life of the
 * installation (issue #2201) — and what the bank already knows of it. On
 * the production engine: the registry's key and the index's foreign key are
 * what is being tested.
 */
#[Group('database')]
final class IssuedCommunicationTest extends TestCase
{
    use UsesProductionEngine;

    private const COMMUNICATION = '+++123/4567/89002+++';
    private const OTHER = '+++100/0000/00034+++';

    private \PDO $pdo;
    private EncryptionService $encryption;
    private ExpectedReceivableRepository $receivables;
    private TransactionRepository $transactions;
    private ExpectedReceivableService $service;
    private int $yearId;
    private int $accountId;
    private int $otherAccountId;
    private int $categoryId;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->receivables = new ExpectedReceivableRepository($this->pdo, $this->encryption);
        $this->transactions = new TransactionRepository($this->pdo, $this->encryption);
        $this->service = FinanceTestHelper::receivableService($this->pdo, $this->encryption, $this->receivables);
        $this->yearId = FinanceTestHelper::createScoutYear($this->pdo, '2026-2027', '2026-09-01', '2027-08-31');
        $this->accountId = $this->account('Unité', 'BE00000000000001');
        $this->otherAccountId = $this->account('Camps', 'BE00000000000002');
        $this->categoryId = FinanceTestHelper::createCategory($this->pdo);
    }

    // --- one receivable, for ever ---

    public function testACommunicationIsRefusedToASecondReceivableWhateverItsModuleItsAccountOrItsSpelling(): void
    {
        $this->raise('news', $this->accountId, self::COMMUNICATION);

        $this->expectException(CommunicationAlreadyIssued::class);
        $this->raise('rental', $this->otherAccountId, '123 4567 89002');
    }

    public function testADeletedReceivableKeepsItsCommunication(): void
    {
        $this->raise('news', $this->accountId, self::COMMUNICATION);
        $this->assertSame(1, $this->receivables->deleteBySource('news', 1));

        $this->assertTrue($this->receivables->communicationExists(self::COMMUNICATION));
        $this->expectException(CommunicationAlreadyIssued::class);
        $this->raise('news', $this->accountId, self::COMMUNICATION);
    }

    public function testDeletingAReceivableOlderThanTheRegistryEntersItsCommunicationFirst(): void
    {
        $this->raise('news', $this->accountId, self::COMMUNICATION);
        $this->pdo->exec('DELETE FROM finance_issued_communications');

        $this->receivables->deleteBySource('news', 1);

        $this->assertTrue($this->receivables->communicationExists(self::COMMUNICATION));
    }

    public function testAReceivableOlderThanTheRegistryAlreadyHoldsItsCommunication(): void
    {
        $this->raise('news', $this->accountId, self::COMMUNICATION);
        $this->pdo->exec('DELETE FROM finance_issued_communications');

        $this->expectException(CommunicationAlreadyIssued::class);
        $this->raise('news', $this->accountId, self::COMMUNICATION);
    }

    public function testACreationThatFailsReservesNothing(): void
    {
        try {
            $this->receivables->create('news', 1, 999999, 2500, self::COMMUNICATION, null);
            $this->fail('A receivable was created on an account that does not exist.');
        } catch (\PDOException) {
            $this->assertFalse($this->receivables->communicationExists(self::COMMUNICATION));
        }
    }

    /** The one that comes second waits for the first, then is refused: no shared communication, no deadlock. */
    public function testTwoCreationsAtOnceNeverShareACommunication(): void
    {
        $database = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        $other = self::productionEngineConnection($database)->getPdo();
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $theirs = new ExpectedReceivableRepository($other, $this->encryption);

        $this->pdo->beginTransaction();
        $this->receivables->create('news', 1, $this->accountId, 2500, self::COMMUNICATION, null);
        $waited = false;
        try {
            $theirs->create('news', 2, $this->accountId, 2500, self::COMMUNICATION, null);
        } catch (\PDOException) {
            $waited = true;
        }
        $this->pdo->commit();
        $this->assertTrue($waited, 'the second creation did not wait for the first');

        try {
            $theirs->create('news', 2, $this->accountId, 2500, self::COMMUNICATION, null);
            $this->fail('Two receivables share a communication.');
        } catch (CommunicationAlreadyIssued) {
            $this->assertSame(1, $this->rowsIn('finance_expected_receivables'));
        }
    }

    // --- a communication the site makes up ---

    public function testAGeneratedCommunicationTakenMeanwhileIsReplacedByAnother(): void
    {
        $this->raise('news', $this->accountId, self::COMMUNICATION);
        $communications = $this->communicationsProposing(self::COMMUNICATION, self::OTHER);

        [$used, $id] = $communications->issue(
            fn (string $communication): int => $this->raise('news', $this->accountId, $communication)
        );

        $this->assertSame(self::OTHER, $used);
        $this->assertSame(self::OTHER, $this->receivables->findById($id)?->communication);
    }

    public function testTheRetryIsBoundedAndForThatRefusalOnly(): void
    {
        $communications = $this->communicationsProposing(...array_fill(0, 6, self::COMMUNICATION));
        foreach ([[new CommunicationAlreadyIssued('prise'), 5], [new FinanceException('autre'), 1]] as [$refusal, $times]) {
            $tries = 0;
            try {
                $communications->issue(static function () use (&$tries, $refusal): never {
                    $tries++;
                    throw $refusal;
                });
                $this->fail('The refusal was swallowed.');
            } catch (FinanceException $e) {
                $this->assertSame($refusal, $e);
            }
            $this->assertSame($times, $tries);
        }
    }

    /** The real service, whose proposals are these, in this order. */
    private function communicationsProposing(string ...$proposals): StructuredCommunicationService
    {
        return new class ($this->receivables, array_values($proposals)) extends StructuredCommunicationService {
            /** @param list<string> $proposals */
            public function __construct(ExpectedReceivableRepository $repository, private array $proposals)
            {
                parent::__construct($repository);
            }

            public function generate(): string
            {
                return array_shift($this->proposals) ?? throw new \LogicException('asked for one more');
            }
        };
    }

    /** @return iterable<string, array{0: float, 1: string, 2: ?string, 3: ?string, 4: ?string, 5: bool}> */
    public static function carriers(): iterable
    {
        yield 'a credit, in the field of its own' => [40.0, 'x', null, null, self::COMMUNICATION, false];
        yield 'a debit' => [-40.0, 'x', null, null, self::COMMUNICATION, false];
        yield 'another account' => [40.0, 'x', null, null, self::COMMUNICATION, true];
        yield 'in the label' => [40.0, 'VIREMENT 123/4567/89002 MERCI', null, null, null, false];
        yield 'in the comment' => [40.0, 'x', 'voir +++123/4567/89002+++', null, null, false];
        yield 'in the details' => [40.0, 'x', null, 'COMMUNICATION : 123456789002', null, false];
    }

    #[DataProvider('carriers')]
    public function testACommunicationSeenAtTheBankIsNeverMadeUp(
        float $amount,
        string $label,
        ?string $comment,
        ?string $details,
        ?string $structured,
        bool $otherAccount
    ): void {
        $this->assertTrue($this->receivables->mayBeGenerated(self::COMMUNICATION), 'the premise');

        $account = $otherAccount ? $this->otherAccountId : $this->accountId;
        $this->movement($account, $amount, $label, $comment, $details, $structured);

        $this->assertFalse($this->receivables->mayBeGenerated(self::COMMUNICATION));
        $this->assertTrue($this->receivables->mayBeGenerated(self::OTHER));
        $this->assertFalse($this->receivables->communicationExists(self::COMMUNICATION), 'seen is not issued');
    }

    // --- the index follows the movement ---

    public function testTheIndexFollowsTheLabelAndTheCommentAndGoesWithTheMovement(): void
    {
        $id = $this->movement($this->accountId, 40.0, 'VIREMENT 123/4567/89002');

        $this->transactions->repairLabel($id, 'VIREMENT 100/0000/00034');
        $this->assertSame([], $this->carrying(self::COMMUNICATION));
        $this->assertSame([$id], $this->carrying(self::OTHER));

        $this->transactions->updateEditableFields($id, null, 'pour 123/4567/89002', $this->yearId);
        $this->assertSame([$id], $this->carrying(self::COMMUNICATION));
        $this->transactions->updateEditableFields($id, null, null, $this->yearId);
        $this->assertSame([], $this->carrying(self::COMMUNICATION));

        $this->transactions->delete($id);
        $this->assertSame(0, $this->rowsIn('finance_movement_communications'));
    }

    public function testTheIndexHoldsNoReadableCommunication(): void
    {
        $this->movement($this->accountId, 40.0, 'x', null, null, self::COMMUNICATION);

        $stored = (string) $this->pdo->query('SELECT communication_index FROM finance_movement_communications')
            ->fetchColumn();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $stored);
        $this->assertStringNotContainsString('123456789002', $stored);
    }

    // --- a communication given elsewhere ---

    /** @return iterable<string, array{0: string}> */
    public static function invalid(): iterable
    {
        yield 'nothing' => [''];
        yield 'eleven digits' => ['+++123/4567/8900+++'];
        yield 'thirteen digits' => ['1234567890021'];
        yield 'wrong check digits' => ['+++123/4567/89003+++'];
        yield 'no digit' => ['Cotisation de Camille'];
    }

    #[DataProvider('invalid')]
    public function testACommunicationThatIsNotOneIsInvalid(string $typed): void
    {
        $found = $this->imposed()->check($typed, $this->accountId);

        $this->assertSame(ImposedCommunication::STATUS_INVALID, $found->status);
        $this->assertNull($found->communication);
        $this->assertFalse($found->isFree());
    }

    /** @return iterable<string, array{0: string}> */
    public static function spellings(): iterable
    {
        yield 'canonical' => [self::COMMUNICATION];
        yield 'stars' => ['***123/4567/89002***'];
        yield 'digits' => ['123456789002'];
        yield 'spaces' => [' 123 4567 89002 '];
        yield 'dots' => ['123.4567.89002'];
    }

    #[DataProvider('spellings')]
    public function testEverySpellingIsTheSameCommunication(string $typed): void
    {
        $free = $this->imposed()->check($typed, $this->accountId);
        $this->assertTrue($free->isFree());
        $this->assertSame(self::COMMUNICATION, $free->communication);
        $this->assertSame([], $free->movements);
        $this->assertTrue($free->historyComplete);

        $this->raise('news', $this->accountId, self::COMMUNICATION);
        $taken = $this->imposed()->check($typed, $this->accountId);
        $this->assertSame(ImposedCommunication::STATUS_TAKEN, $taken->status);
        $this->assertSame(self::COMMUNICATION, $taken->communication);
    }

    public function testEveryMovementThatCarriesItIsListedWithWhatCanBeDoneOfIt(): void
    {
        $carry = fn (int $account, float $amount): int
            => $this->movement($account, $amount, 'x', null, null, self::COMMUNICATION);
        $free = $carry($this->accountId, 40.0);
        $debit = $carry($this->accountId, -15.5);
        $elsewhere = $carry($this->otherAccountId, 20.0);
        $notOne = $carry($this->accountId, 7.0);
        $this->pdo->exec("UPDATE finance_transactions SET not_a_receivable_at = '2026-10-02 10:00:00' WHERE id = {$notOne}");
        $partly = $carry($this->accountId, 30.0);
        $used = $carry($this->accountId, 12.0);
        $this->movement($this->accountId, 99.0, 'sans rapport');
        $receivable = $this->raise('rental', $this->accountId, self::OTHER);
        $insert = $this->pdo->prepare('INSERT INTO finance_receivable_allocations
            (receivable_id, transaction_id, amount_cents, source) VALUES (?, ?, ?, ?)');
        $insert->execute([$receivable, $partly, 1000, 'manual']);
        $insert->execute([$receivable, $used, 1200, 'manual']);

        $found = $this->imposed()->check(self::COMMUNICATION, $this->accountId);

        $this->assertTrue($found->isFree());
        $this->assertSame(
            [
                [$free, 4000, 'Unité', CarryingMovement::STATE_ATTACHABLE, 4000],
                [$debit, -1550, 'Unité', CarryingMovement::STATE_DEBIT, 0],
                [$elsewhere, 2000, 'Camps', CarryingMovement::STATE_OTHER_ACCOUNT, 0],
                [$notOne, 700, 'Unité', CarryingMovement::STATE_NOT_A_PAYMENT, 0],
                [$partly, 3000, 'Unité', CarryingMovement::STATE_ATTACHABLE, 2000],
                [$used, 1200, 'Unité', CarryingMovement::STATE_FULLY_ALLOCATED, 0],
            ],
            array_map(static fn (CarryingMovement $m): array => [
                $m->transactionId, $m->amountCents, $m->accountName, $m->state, $m->availableCents,
            ], $found->movements)
        );
        $this->assertTrue($found->movements[0]->isAttachable());
        $this->assertFalse($found->movements[1]->isAttachable());
        $this->assertSame('2026-10-01', $found->movements[0]->date);
    }

    public function testAnUnfinishedIndexIsSaid(): void
    {
        $id = $this->movement($this->accountId, 40.0, 'x', null, null, self::COMMUNICATION);
        $this->pdo->exec("UPDATE finance_transactions SET communications_indexed = 0 WHERE id = {$id}");

        $this->assertFalse($this->imposed()->check(self::COMMUNICATION, $this->accountId)->historyComplete);
    }

    // --- raising a receivable under it, with the movements chosen ---

    public function testAnOldTransferTickedPaysTheReceivableWhateverItsAge(): void
    {
        $old = $this->movement($this->accountId, 25.0, 'x', null, null, self::COMMUNICATION, '2024-03-01');

        [$communication, $id] = $this->choose([$old]);

        $this->assertSame(self::COMMUNICATION, $communication);
        $this->assertSame([[$old, 2500, 'manual']], $this->allocationsOf($id));
        $this->assertSame('paid', $this->service->getReceivableStatus($id)['status']);
    }

    public function testSeveralTransfersAreAttachedUpToWhatIsDueAndTheRestIsATropPercu(): void
    {
        $first = $this->movement($this->accountId, 10.0, 'x', null, null, self::COMMUNICATION, '2024-03-01');
        $second = $this->movement($this->accountId, 40.0, 'x', null, null, self::COMMUNICATION, '2024-04-01');

        [, $id] = $this->choose([$first, $second]);

        $this->assertSame([[$first, 1000, 'manual'], [$second, 1500, 'manual']], $this->allocationsOf($id));
        $receivable = $this->receivables->findById($id);
        $this->assertNotNull($receivable);
        $settlement = FinanceTestHelper::allocationService($this->pdo, $this->encryption, $this->receivables)
            ->settlementsFor([$receivable])[$id];
        $this->assertSame(2500, $settlement->amountOverpaidCents);
    }

    /** Paid twice on the old site: the second transfer is not lost from sight. */
    public function testAnOldTransferTickedWithNothingLeftToPayIsStillATropPercu(): void
    {
        $first = $this->movement($this->accountId, 25.0, 'x', null, null, self::COMMUNICATION, '2024-03-01');
        $second = $this->movement($this->accountId, 40.0, 'x', null, null, self::COMMUNICATION, '2024-04-01');

        [, $id] = $this->choose([$first, $second]);

        $this->assertSame([[$first, 2499, 'manual'], [$second, 1, 'manual']], $this->allocationsOf($id));
        $receivable = $this->receivables->findById($id);
        $this->assertNotNull($receivable);
        $settlement = FinanceTestHelper::allocationService($this->pdo, $this->encryption, $this->receivables)
            ->settlementsFor([$receivable])[$id];
        $this->assertSame(2500, $settlement->amountAllocatedCents);
        $this->assertSame(4000, $settlement->amountOverpaidCents);
    }

    public function testAPartialPaymentLeavesTheRestDue(): void
    {
        $paid = $this->movement($this->accountId, 10.0, 'x', null, null, self::COMMUNICATION, '2024-03-01');

        [, $id] = $this->choose([$paid]);

        $status = $this->service->getReceivableStatus($id);
        $this->assertSame(1000, $status['amount_received']);
        $this->assertSame('partial', $status['status']);
    }

    /** Recent enough for the pass to have attached it by itself. */
    public function testARecentTransferLeftUntickedIsNeverAttachedByThePass(): void
    {
        $recent = $this->movement($this->accountId, 25.0, 'x', null, null, self::COMMUNICATION, date('Y-m-d'));

        [, $id] = $this->choose([]);
        FinanceTestHelper::allocationService($this->pdo, $this->encryption, $this->receivables)
            ->reconcileAccount($this->accountId);

        $this->assertSame([[$recent, 0, 'manual']], $this->allocationsOf($id));
        $this->assertSame(0, $this->service->getReceivableStatus($id)['amount_received']);
    }

    public function testALaterTransferIsAttachedByThePassAsAnyOther(): void
    {
        [, $id] = $this->choose([]);
        $later = $this->movement($this->accountId, 25.0, 'x', null, null, self::COMMUNICATION, date('Y-m-d'));

        FinanceTestHelper::allocationService($this->pdo, $this->encryption, $this->receivables)
            ->reconcileAccount($this->accountId);

        $this->assertSame([[$later, 2500, 'auto']], $this->allocationsOf($id));
    }

    public function testAMovementThatCannotPayIsRefusedAndNothingIsWritten(): void
    {
        $debit = $this->movement($this->accountId, -25.0, 'x', null, null, self::COMMUNICATION);
        $elsewhere = $this->movement($this->otherAccountId, 25.0, 'x', null, null, self::COMMUNICATION);

        foreach ([$debit, $elsewhere] as $movement) {
            try {
                $this->choose([$movement]);
                $this->fail('A movement that cannot pay was attached.');
            } catch (ImposedCommunicationRefused) {
                $this->assertSame(0, $this->rowsIn('finance_expected_receivables'));
                $this->assertFalse($this->receivables->communicationExists(self::COMMUNICATION));
            }
        }
    }

    public function testAMovementArrivedSinceTheCheckRefusesTheChoice(): void
    {
        $fingerprint = $this->imposed()->check(self::COMMUNICATION, $this->accountId)->fingerprint();
        $this->movement($this->accountId, 25.0, 'x', null, null, self::COMMUNICATION);

        try {
            $this->choose([], $fingerprint);
            $this->fail('A list that had changed was accepted.');
        } catch (ImposedCommunicationRefused $e) {
            $this->assertStringContainsString('ont changé depuis la vérification', $e->getMessage());
            $this->assertSame(0, $this->rowsIn('finance_expected_receivables'));
        }
    }

    public function testACommunicationGivenSinceTheCheckIsSaidTakenRatherThanChanged(): void
    {
        $this->movement($this->accountId, 25.0, 'x', null, null, self::COMMUNICATION);
        $fingerprint = $this->imposed()->check(self::COMMUNICATION, $this->accountId)->fingerprint();
        $this->raise('rental', $this->otherAccountId, self::COMMUNICATION);

        $this->expectException(CommunicationAlreadyIssued::class);
        $this->choose([], $fingerprint);
    }

    public function testAnInvalidCommunicationRaisesNothing(): void
    {
        $this->expectException(ImposedCommunicationRefused::class);
        $this->choose([], '', '+++123/4567/89003+++');
    }

    /** The caller's transaction is the one that counts. */
    public function testWhatTheCallerRollsBackLeavesNothing(): void
    {
        $paid = $this->movement($this->accountId, 25.0, 'x', null, null, self::COMMUNICATION);

        $this->pdo->beginTransaction();
        $this->choose([$paid]);
        $this->pdo->rollBack();

        $this->assertSame(0, $this->rowsIn('finance_expected_receivables'));
        $this->assertSame(0, $this->rowsIn('finance_receivable_allocations'));
        $this->assertFalse($this->receivables->communicationExists(self::COMMUNICATION));
    }

    /**
     * @param list<int> $attach
     * @return array{0: string, 1: int}
     */
    private function choose(array $attach, ?string $fingerprint = null, string $typed = '123 4567 89002'): array
    {
        return $this->imposed()->raise(new ImposedReceivable(
            'news',
            1,
            $this->accountId,
            2500,
            $typed,
            null,
            $this->categoryId,
            $attach,
            $fingerprint ?? $this->imposed()->check($typed, $this->accountId)->fingerprint(),
            null
        ));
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

    /** The last movement indexed between the two reads: missing from the list, so the list is not complete. */
    public function testAHistoryIndexedDuringTheCheckIsNotSaidToBeComplete(): void
    {
        $unindexed = true;
        $transactions = $this->createStub(TransactionRepository::class);
        $transactions->method('findCarrying')->willReturnCallback(static function () use (&$unindexed): array {
            $unindexed = false;

            return [];
        });
        $transactions->method('hasUnindexedCommunications')->willReturnCallback(
            static function () use (&$unindexed): bool {
                return $unindexed;
            }
        );
        $this->transactions = $transactions;

        $this->assertFalse($this->imposed()->check(self::COMMUNICATION, $this->accountId)->historyComplete);
    }

    private function imposed(): ImposedCommunicationService
    {
        return new ImposedCommunicationService(
            $this->receivables,
            $this->transactions,
            new AccountRepository($this->pdo, $this->encryption),
            FinanceTestHelper::allocationService($this->pdo, $this->encryption, $this->receivables),
            $this->service
        );
    }

    private function raise(string $module, int $accountId, string $communication): int
    {
        return $this->service->createReceivable($module, 1, $accountId, 2500, $communication, null, $this->categoryId);
    }

    private function account(string $name, string $number): int
    {
        $accounts = new AccountRepository($this->pdo, $this->encryption);
        $id = $accounts->create($name, Account::TYPE_BANK, null, $number, 'Unité', 'intendant');
        $accounts->updateStatus($id, Account::STATUS_ACTIVE);

        return $id;
    }

    private function movement(
        int $accountId,
        float $amount,
        string $label,
        ?string $comment = null,
        ?string $details = null,
        ?string $structured = null,
        string $date = '2026-10-01'
    ): int {
        return $this->transactions->create(
            $accountId,
            $this->yearId,
            uniqid('ref-', true),
            $date,
            $label,
            $amount,
            null,
            $comment,
            Transaction::SOURCE_IMPORT,
            '2026-10-01 10:00:00',
            extraDetails: $details,
            structuredCommunication: $structured
        );
    }

    /** @return list<int> */
    private function carrying(string $communication): array
    {
        return array_values(array_map(
            static fn (Transaction $t): int => $t->id,
            $this->transactions->findCarrying($communication)
        ));
    }

    private function rowsIn(string $table): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
    }
}
