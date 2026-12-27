<?php

declare(strict_types=1);

namespace Tests\Modules\Attestations\Service;

use Core\Database\Connection;
use Core\File\EncryptedFileStorageService;
use Core\File\FileRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Member\MemberDocumentRepository;
use Core\Scheduler\SchedulerService;
use Modules\Attestations\Repository\BatchLineRepository;
use Modules\Attestations\Repository\BatchRepository;
use Modules\Attestations\Service\AttestationsException;
use Modules\Attestations\Service\BatchDepositService;
use Modules\Attestations\Service\BatchPublicationService;
use Modules\Attestations\Service\BatchVerificationService;
use Modules\Attestations\Value\AttestationCategory;
use Modules\Attestations\Value\BatchStatus;
use Modules\Attestations\Value\LineCheck;
use Modules\Attestations\Value\MatchState;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Attestations\AttestationsTestHelper;

/**
 * Publishing a batch, and asking for it to go out.
 *
 * Two gestures and deliberately not one: a certificate has a short window
 * of use, so the screen says « familles non prévenues » until somebody
 * presses — and the send itself never happens inside the request that asked
 * for it.
 */
#[Group('database')]
class BatchPublicationServiceTest extends TestCase
{
    private \PDO $pdo;
    private string $storageRoot;
    private BatchPublicationService $service;
    private BatchRepository $batches;
    private BatchLineRepository $lines;
    private MemberDocumentRepository $documents;
    private int $scoutYearId;
    private int $batchId;

    /** @var array<string, int> */
    private array $memberIds = [];

    /** @var array<string, int> */
    private array $lineIds = [];

    private FileRepository $files;

    private EncryptedFileStorageService $fileStorage;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        AttestationsTestHelper::createTables($this->pdo);
        $this->storageRoot = AttestationsTestHelper::createStorageRoot();
        $this->scoutYearId = AttestationsTestHelper::createScoutYear($this->pdo);

        $connection = Connection::withPdo($this->pdo);
        $encryption = AttestationsTestHelper::encryption();
        $files = $this->files = new FileRepository($this->pdo);
        $fileStorage = new EncryptedFileStorageService($files, $encryption, $this->storageRoot);
        $journal = new JournalService(new JournalRepository($this->pdo));

        $this->batches = new BatchRepository($connection);
        $this->lines = new BatchLineRepository($connection, $encryption);
        $this->documents = new MemberDocumentRepository($this->pdo);

        $this->service = new BatchPublicationService(
            $connection,
            $this->batches,
            $this->lines,
            new BatchVerificationService(
                $connection,
                $this->batches,
                $this->lines,
                $files,
                $fileStorage,
                $journal,
                AttestationsTestHelper::functionResolver($this->pdo)
            ),
            $this->documents,
            SchedulerService::forPdo($this->pdo),
            $journal
        );

        $this->fileStorage = $fileStorage;
        $this->seedBatch($fileStorage);
    }

    protected function tearDown(): void
    {
        AttestationsTestHelper::removeDirectory($this->storageRoot);
    }

    private function seedBatch(EncryptedFileStorageService $fileStorage): void
    {
        $this->memberIds['margaux'] = AttestationsTestHelper::createMember(
            $this->pdo, $this->scoutYearId, 'Margaux', 'Vandenbrande'
        );
        $this->memberIds['sacha'] = AttestationsTestHelper::createMember(
            $this->pdo, $this->scoutYearId, 'Sacha', 'Meunier'
        );

        $this->batchId = $this->batches->create(
            $this->scoutYearId, AttestationCategory::Tax, 'Attestation fiscale 2025', 6, 2, 3, 1
        );

        $store = fn(?int $owner): int => $fileStorage->store(
            '%PDF-1.4 fake',
            'application/pdf',
            'attestation.pdf',
            'attestations/documents',
            'admin',
            'attestations',
            null,
            $owner
        );

        $this->lineIds['margaux'] = $this->lines->create(
            $this->batchId, 1, 1, 2, 'VANDENBRANDE Margaux',
            $this->memberIds['margaux'], MatchState::Matched, $store($this->memberIds['margaux'])
        );
        $this->lineIds['sacha'] = $this->lines->create(
            $this->batchId, 2, 3, 4, 'MEUNIER Sacha',
            $this->memberIds['sacha'], MatchState::Matched, $store($this->memberIds['sacha'])
        );
        $this->lineIds['unmatched'] = $this->lines->create(
            $this->batchId, 3, 5, 6, 'DELACROIX Camille',
            null, MatchState::Unmatched, $store(null)
        );
    }

    // --- publishing -----------------------------------------------------

    public function testPublishingPutsOneDocumentOnEachKeptMembersPage(): void
    {
        $result = $this->service->publish(
            $this->batchId,
            [$this->lineIds['margaux'], $this->lineIds['sacha']],
            9
        );

        $this->assertSame(['published' => 2, 'discarded' => 1, 'filesKept' => 0], $result);

        foreach (['margaux', 'sacha'] as $key) {
            $documents = $this->documents->findByMemberAndYear($this->memberIds[$key], $this->scoutYearId);
            $this->assertCount(1, $documents, $key);
            $this->assertSame('Attestation fiscale 2025', $documents[0]->title);
        }
    }

    /**
     * A line held back for a check is stored with no owner; publishing it,
     * after a person ticked it, hands it to its member (issue #2036).
     */
    public function testPublishingAHeldBackLineHandsItsCertificateToTheMember(): void
    {
        $fileId = $this->fileStorage->store(
            '%PDF-1.4 fake',
            'application/pdf',
            'attestation.pdf',
            'attestations/documents',
            'admin',
            'attestations',
            null,
            null
        );
        $lineId = $this->lines->create(
            $this->batchId,
            4,
            7,
            8,
            'MEUNIER Sacha',
            $this->memberIds['sacha'],
            MatchState::Matched,
            $fileId,
            [],
            LineCheck::UnreadablePage,
            8
        );
        $this->assertNull($this->files->findById($fileId)?->ownerMemberId);

        $this->service->publish($this->batchId, [$lineId], null);

        $file = $this->files->findById($fileId);
        $this->assertSame($this->memberIds['sacha'], $file?->ownerMemberId);
        $this->assertSame(BatchDepositService::FILE_ROLE_MIN_OWNED, $file?->roleMin);

        // The journal says which held-back line a person chose to publish.
        $row = $this->pdo->query(
            "SELECT description, context FROM event_log WHERE event_type = 'attestation_batch_published'"
        )->fetch(\PDO::FETCH_ASSOC);
        $this->assertStringContainsString('« à vérifier » : ligne(s) 4.', (string) $row['description']);
        $this->assertSame([4], json_decode((string) $row['context'], true)['held_back_published_lines']);
    }

    /**
     * The document points at the certificate that was already cut and
     * already owner-scoped — publication creates no second file.
     */
    public function testTheDocumentPointsAtTheCertificateThatAlreadyExisted(): void
    {
        $lineBefore = $this->lines->findById($this->lineIds['margaux']);
        $this->assertNotNull($lineBefore);

        $this->service->publish($this->batchId, [$this->lineIds['margaux']], null);

        $documents = $this->documents->findByMemberAndYear($this->memberIds['margaux'], $this->scoutYearId);
        $this->assertSame($lineBefore->fileId, $documents[0]->fileId);
    }

    /**
     * The line remembers what it created, which is what makes the batch
     * reversible: taking it back deletes exactly these rows and nothing
     * else.
     */
    public function testEachLineRemembersTheDocumentItProduced(): void
    {
        $this->service->publish($this->batchId, [$this->lineIds['margaux']], null);

        $line = $this->lines->findById($this->lineIds['margaux']);
        $this->assertNotNull($line);
        $this->assertNotNull($line->memberDocumentId);
        $this->assertTrue($line->isPublished());
    }

    public function testPublishingMarksTheBatchAndStampsTheMoment(): void
    {
        $this->service->publish($this->batchId, [$this->lineIds['margaux']], null);

        $batch = $this->batches->findById($this->batchId);
        $this->assertNotNull($batch);
        $this->assertSame(BatchStatus::Published, $batch->status);
        $this->assertNotNull($batch->publishedAt);
        $this->assertTrue($batch->awaitsDistribution());
    }

    /** The unchecked lines are gone before anything is published. */
    public function testTheUncheckedLinesAreGone(): void
    {
        $this->service->publish($this->batchId, [$this->lineIds['margaux']], null);

        $remaining = $this->lines->findByBatch($this->batchId);
        $this->assertCount(1, $remaining);
        $this->assertSame($this->lineIds['margaux'], $remaining[0]->id);
    }

    /**
     * The second member's document is refused: the first one goes with it,
     * the batch stays a draft that can be published again, and nothing is
     * journalled as published.
     */
    public function testARefusedDocumentPublishesNobody(): void
    {
        $this->pdo->exec(
            "CREATE TRIGGER refuse_second_document BEFORE INSERT ON member_documents
             WHEN (SELECT COUNT(*) FROM member_documents) >= 1
             BEGIN SELECT RAISE(ABORT, 'document refusé'); END"
        );

        try {
            $this->service->publish($this->batchId, [$this->lineIds['margaux'], $this->lineIds['sacha']], 9);
            $this->fail('the refused document must reach the caller');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('document refusé', $e->getMessage());
        }

        $this->assertFalse($this->pdo->inTransaction());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM member_documents')->fetchColumn());
        $this->assertSame(BatchStatus::Draft, $this->batches->findById($this->batchId)?->status);
        foreach ($this->lines->findByBatch($this->batchId) as $line) {
            $this->assertNull($line->memberDocumentId, 'no line points at a document that was rolled back');
        }
        $this->assertSame(
            0,
            (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'attestation_batch_published'")
                ->fetchColumn()
        );
    }

    public function testAPublishedBatchCannotBePublishedAgain(): void
    {
        $this->service->publish($this->batchId, [$this->lineIds['margaux']], null);

        $this->expectException(AttestationsException::class);
        $this->service->publish($this->batchId, [$this->lineIds['margaux']], null);
    }

    // --- asking for the send --------------------------------------------

    /**
     * Never automatic, and never inside the request: a batch of two hundred
     * is two hundred SMTP round trips.
     */
    public function testAskingForTheSendQueuesAScheduledTaskCarryingTheBatch(): void
    {
        $this->service->publish($this->batchId, [$this->lineIds['margaux']], null);
        $this->service->startDistribution($this->batchId, 7);

        $row = $this->pdo->query(
            "SELECT module_id, task_key, payload, reference FROM scheduled_actions"
        )->fetch(\PDO::FETCH_ASSOC);

        $this->assertIsArray($row);
        $this->assertSame('attestations', $row['module_id']);
        $this->assertSame('send_batch', $row['task_key']);
        $this->assertSame((string) $this->batchId, (string) $row['reference']);
        $this->assertSame(['batch_id' => $this->batchId], json_decode((string) $row['payload'], true));
    }

    /**
     * The stamp goes on when the gesture is made, not when the last message
     * leaves — otherwise the screen keeps saying « familles non prévenues »
     * and somebody presses again, and the families get two copies.
     */
    public function testTheScreenStopsAskingAsSoonAsTheGestureIsMade(): void
    {
        $this->service->publish($this->batchId, [$this->lineIds['margaux']], null);
        $this->service->startDistribution($this->batchId, null);

        $batch = $this->batches->findById($this->batchId);
        $this->assertNotNull($batch);
        $this->assertFalse($batch->awaitsDistribution());
        $this->assertTrue($batch->isDistributing());
    }

    public function testAskingTwiceIsRefused(): void
    {
        $this->service->publish($this->batchId, [$this->lineIds['margaux']], null);
        $this->service->startDistribution($this->batchId, null);

        try {
            $this->service->startDistribution($this->batchId, null);
            $this->fail('A second send must be refused.');
        } catch (AttestationsException $e) {
            $this->assertStringContainsString('déjà été lancé', $e->getMessage());
        }

        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM scheduled_actions')->fetchColumn());
    }

    public function testABatchThatWasNeverPublishedHasNothingToSend(): void
    {
        $this->expectException(AttestationsException::class);
        $this->service->startDistribution($this->batchId, null);
    }

    public function testTheJournalRecordsCountsAndNoName(): void
    {
        $this->service->publish($this->batchId, [$this->lineIds['margaux'], $this->lineIds['sacha']], null);

        $row = $this->pdo->query(
            "SELECT description, context FROM event_log WHERE event_type = 'attestation_batch_published'"
        )->fetch(\PDO::FETCH_ASSOC);

        $this->assertIsArray($row);
        $this->assertStringContainsString('2 attestations publiées, 1 écartées', (string) $row['description']);
        $this->assertStringNotContainsString('Vandenbrande', (string) $row['context']);
        $this->assertStringNotContainsString('Margaux', (string) $row['description']);
    }

    // --- resuming a stopped send (issue #1447) ---------------------------

    /** Published, asked for, and the chain's only row failed. */
    private function stopTheSend(): void
    {
        $this->service->publish($this->batchId, [$this->lineIds['margaux'], $this->lineIds['sacha']], null);
        $this->service->startDistribution($this->batchId, null);
        $this->pdo->exec("UPDATE scheduled_actions SET status = 'failed'");
    }

    private function batch(): \Modules\Attestations\Repository\Batch
    {
        $batch = $this->batches->findById($this->batchId);
        $this->assertNotNull($batch);

        return $batch;
    }

    public function testAStoppedSendIsResumableWithWhatIsStillPending(): void
    {
        $this->stopTheSend();
        $this->lines->recordDelivery($this->lineIds['margaux'], \Modules\Attestations\Value\DeliveryState::Sent, null);

        $this->assertSame(1, $this->service->resumableRemaining($this->batch()));
    }

    /** A queued or running slice is a send in progress, not a stopped one. */
    public function testASendWithALiveRunIsNotResumable(): void
    {
        $this->service->publish($this->batchId, [$this->lineIds['margaux']], null);
        $this->service->startDistribution($this->batchId, null);
        $this->assertNull($this->service->resumableRemaining($this->batch()));

        $this->pdo->exec("UPDATE scheduled_actions SET status = 'processing'");
        $this->assertNull($this->service->resumableRemaining($this->batch()));

        $this->expectException(AttestationsException::class);
        $this->service->resumeDistribution($this->batchId, 7);
    }

    public function testABatchNeverSentOrAlreadyFinishedHasNothingToResume(): void
    {
        $this->assertNull($this->service->resumableRemaining($this->batch()));
        try {
            $this->service->resumeDistribution($this->batchId, 7);
            $this->fail('A draft has no send to resume.');
        } catch (AttestationsException $e) {
            $this->assertStringContainsString('rien à reprendre', $e->getMessage());
        }

        $this->stopTheSend();
        $this->batches->claimNotification($this->batchId);
        $this->assertNull($this->service->resumableRemaining($this->batch()));
        $this->expectException(AttestationsException::class);
        $this->service->resumeDistribution($this->batchId, 7);
    }

    /**
     * One fresh run carrying the batch and no failure count — a resume is
     * somebody deciding the cause is fixed — and a journal line naming who
     * asked, with counts only.
     */
    public function testResumingQueuesOneFreshRunAndJournalsWhoAsked(): void
    {
        $this->stopTheSend();

        $this->assertSame(2, $this->service->resumeDistribution($this->batchId, 7));

        $rows = $this->pdo->query(
            "SELECT payload, reference FROM scheduled_actions WHERE status = 'pending'"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $rows);
        $this->assertSame((string) $this->batchId, (string) $rows[0]['reference']);
        $this->assertSame(['batch_id' => $this->batchId], json_decode((string) $rows[0]['payload'], true));

        $row = $this->pdo->query(
            "SELECT * FROM event_log WHERE event_type = 'certificates_distribution_resumed'"
        )->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        $this->assertSame('attestations', $row['category']);
        $this->assertSame('info', $row['level']);
        $this->assertSame(7, (int) $row['user_account_id']);
        $this->assertSame(
            ['batch_id' => $this->batchId, 'pending' => 2],
            json_decode((string) $row['context'], true)
        );
        $this->assertNull($this->service->resumableRemaining($this->batch()));
    }

    public function testResumingTwiceQueuesOneRun(): void
    {
        $this->stopTheSend();
        $this->service->resumeDistribution($this->batchId, 7);

        try {
            $this->service->resumeDistribution($this->batchId, 7);
            $this->fail('The second resume must be refused.');
        } catch (AttestationsException $e) {
            $this->assertStringContainsString('déjà en cours', $e->getMessage());
        }

        $this->assertSame(
            1,
            (int) $this->pdo->query("SELECT COUNT(*) FROM scheduled_actions WHERE status = 'pending'")->fetchColumn()
        );
        $this->assertSame(
            1,
            (int) $this->pdo->query(
                "SELECT COUNT(*) FROM event_log WHERE event_type = 'certificates_distribution_resumed'"
            )->fetchColumn()
        );
    }

    /**
     * Production's scheduler caches the live rows: `public/index.php`
     * builds it with `cachePendingRearms`, and the snapshot is taken once
     * per request, at bootstrap. Two overlapping « Reprendre l'envoi »
     * each hold a snapshot taken before either inserted, and the second
     * must still see the first one's run (#1605 review).
     */
    public function testTwoOverlappingResumesWithCachedSnapshotsQueueOneRun(): void
    {
        $this->stopTheSend();
        $this->pdo->exec(
            "INSERT INTO scheduled_actions (module_id, task_key, run_at, reference, status)
             VALUES ('core', 'snapshot_probe', '2030-01-01 00:00:00', 'probe', 'pending')"
        );

        $first = $this->serviceWithCachingScheduler();
        $second = $this->serviceWithCachingScheduler();

        $first->resumeDistribution($this->batchId, 7);
        try {
            $second->resumeDistribution($this->batchId, 8);
            $this->fail('The second resume must see the first one\'s run, whatever its snapshot says.');
        } catch (AttestationsException $e) {
            $this->assertStringContainsString('déjà en cours', $e->getMessage());
        }

        $this->assertSame(
            1,
            (int) $this->pdo->query(
                "SELECT COUNT(*) FROM scheduled_actions WHERE task_key = 'send_batch' AND status = 'pending'"
            )->fetchColumn()
        );
    }

    /**
     * A publication service over a scheduler built as the composition root
     * builds it, whose snapshot of live rows is taken now — as at the
     * bootstrap of a request — by a seed of a chain already queued.
     */
    private function serviceWithCachingScheduler(): BatchPublicationService
    {
        $scheduler = new SchedulerService(new \Core\Scheduler\SchedulerRepository($this->pdo), cachePendingRearms: true);
        $this->assertFalse($scheduler->seed('core', 'snapshot_probe', 'probe', '+1 hour'));

        $connection = Connection::withPdo($this->pdo);
        $encryption = AttestationsTestHelper::encryption();
        $files = new FileRepository($this->pdo);
        $journal = new JournalService(new JournalRepository($this->pdo));

        return new BatchPublicationService(
            $connection,
            $this->batches,
            $this->lines,
            new BatchVerificationService(
                $connection,
                $this->batches,
                $this->lines,
                $files,
                new EncryptedFileStorageService($files, $encryption, $this->storageRoot),
                $journal,
                AttestationsTestHelper::functionResolver($this->pdo)
            ),
            $this->documents,
            $scheduler,
            $journal
        );
    }
}
