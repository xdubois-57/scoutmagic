<?php

declare(strict_types=1);

namespace Tests\Modules\Attestations\Task;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\File\EncryptedFileStorageService;
use Core\File\FileRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\DkimManager;
use Core\Mail\MailService;
use Core\Mail\MailTransportInterface;
use Core\Member\MemberDocumentRepository;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use Modules\Attestations\Repository\BatchLineRepository;
use Modules\Attestations\Repository\BatchRepository;
use Modules\Attestations\Service\AttestationsException;
use Modules\Attestations\Service\BatchDistributionService;
use Modules\Attestations\Service\BatchPublicationService;
use Modules\Attestations\Service\BatchVerificationService;
use Modules\Attestations\Task\SendCertificatesHandler;
use Modules\Attestations\Value\AttestationCategory;
use Modules\Attestations\Value\BatchStatus;
use Modules\Attestations\Value\DeliveryState;
use Modules\Attestations\Value\MatchState;
use PHPMailer\PHPMailer\PHPMailer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Attestations\AttestationsTestHelper;

/**
 * The scheduled half of the send.
 *
 * What matters here is the chain: one slice, then a successor carrying the
 * same batch — a task that wakes up without its batch id is a distribution
 * that stops halfway, with half the families told and half not.
 *
 * The transport is a recorder, so the real `MailService` and the real
 * `MemberDocumentMailer` are exercised (the attachment is really built) and
 * nothing reaches the network.
 */
#[Group('database')]
class SendCertificatesHandlerTest extends TestCase
{
    private \PDO $pdo;
    private string $storageRoot;
    private EncryptionService $encryption;
    private BatchRepository $batches;
    private BatchLineRepository $lines;
    private EncryptedFileStorageService $fileStorage;
    private int $scoutYearId;

    /** A transport that records instead of delivering. */
    private object $transport;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        AttestationsTestHelper::createTables($this->pdo);
        $this->storageRoot = AttestationsTestHelper::createStorageRoot();
        mkdir($this->storageRoot . '/keys', 0755, true);
        $this->scoutYearId = AttestationsTestHelper::createScoutYear($this->pdo);

        $this->encryption = AttestationsTestHelper::encryption();
        $connection = Connection::withPdo($this->pdo);
        $this->batches = new BatchRepository($connection);
        $this->lines = new BatchLineRepository($connection, $this->encryption);
        $this->fileStorage = new EncryptedFileStorageService(
            new FileRepository($this->pdo),
            $this->encryption,
            $this->storageRoot
        );

        $this->transport = new class implements MailTransportInterface {
            /** @var list<PHPMailer> */
            public array $delivered = [];

            /** Run after a message is recorded as delivered, when set. */
            public ?\Closure $afterDelivery = null;

            public function deliver(PHPMailer $mail, \Core\Mail\MailPurpose $purpose): void
            {
                $this->delivered[] = $mail;
                if ($this->afterDelivery !== null) {
                    ($this->afterDelivery)();
                }
            }
        };
    }

    protected function tearDown(): void
    {
        AttestationsTestHelper::removeDirectory($this->storageRoot);
    }

    /** The notification service the next context() carries, when a test sets one. */
    private ?\Core\Notification\NotificationService $notifications = null;

    private function context(): TaskContext
    {
        return new TaskContext(
            Connection::withPdo($this->pdo),
            $this->encryption,
            new MailService(
                'local',
                'unite@exemple.be',
                'Unité',
                'EX',
                new DkimManager($this->storageRoot . '/keys'),
                's1',
                transport: $this->transport
            ),
            new JournalService(new JournalRepository($this->pdo)),
            new SettingService(new SettingRepository($this->pdo)),
            new UserAccountRepository($this->pdo, $this->encryption),
            $this->storageRoot,
            $this->notifications
        );
    }

    /**
     * A published batch whose lines all await delivery, with one member
     * (and one address) per line.
     */
    private function seedPublishedBatch(int $lineCount): int
    {
        $batchId = $this->batches->create(
            $this->scoutYearId,
            AttestationCategory::Tax,
            'Attestation fiscale 2025',
            $lineCount * 2,
            2,
            $lineCount,
            1
        );

        for ($position = 1; $position <= $lineCount; $position++) {
            $stmt = $this->pdo->prepare('INSERT INTO members (desk_id) VALUES (?)');
            $stmt->execute(['D' . $position]);
            $memberId = (int) $this->pdo->lastInsertId();

            $stmt = $this->pdo->prepare(
                'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, email_encrypted)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $memberId,
                $this->scoutYearId,
                $this->encryption->encrypt('Prenom' . $position, 'member_years.first_name'),
                $this->encryption->encrypt('NOM' . $position, 'member_years.last_name'),
                $this->encryption->encrypt('famille' . $position . '@example.org', 'member_years.email'),
            ]);

            $fileId = $this->fileStorage->store(
                '%PDF-1.4 fake',
                'application/pdf',
                'attestation.pdf',
                'attestations/documents',
                'admin',
                'attestations',
                null,
                $memberId
            );

            $this->lines->create(
                $batchId,
                $position,
                $position * 2 - 1,
                $position * 2,
                'NOM' . $position . ' Prenom' . $position,
                $memberId,
                MatchState::Matched,
                $fileId
            );
        }

        $stmt = $this->pdo->prepare(
            'UPDATE attestation_batches SET status = ?, published_at = ?, distribution_started_at = ? WHERE id = ?'
        );
        $stmt->execute([
            BatchStatus::Published->value,
            '2026-02-11 09:00:00',
            '2026-02-11 09:05:00',
            $batchId,
        ]);

        return $batchId;
    }

    /** @return list<array<string, mixed>> */
    private function pendingTasks(): array
    {
        $rows = $this->pdo
            ->query("SELECT * FROM scheduled_actions WHERE status = 'pending'")
            ->fetchAll(\PDO::FETCH_ASSOC);

        return is_array($rows) ? array_values($rows) : [];
    }

    public function testTheHandlerSendsThroughTheRealMailerWithTheCertificateAttached(): void
    {
        $batchId = $this->seedPublishedBatch(1);

        (new SendCertificatesHandler())->handle(['batch_id' => $batchId], $this->context());

        $this->assertCount(1, $this->transport->delivered);
        $mail = $this->transport->delivered[0];
        $this->assertSame('famille1@example.org', $mail->getToAddresses()[0][0]);
        // The site's short name prefixes every outgoing subject, and the
        // member the certificate belongs to closes it (issue #1096).
        $this->assertStringEndsWith('Attestation fiscale 2025 — Prenom1 Nom1', $mail->Subject);
        $this->assertCount(1, $mail->getAttachments());
    }

    /**
     * The successor carries the batch id. Without it the next slice wakes
     * up, finds nothing to do, and the families in the second half are
     * never told.
     */
    public function testAFullSliceReArmsItselfCarryingTheBatch(): void
    {
        $batchId = $this->seedPublishedBatch(BatchDistributionService::SLICE_SIZE + 3);

        (new SendCertificatesHandler())->handle(['batch_id' => $batchId], $this->context());

        $tasks = $this->pendingTasks();
        $this->assertCount(1, $tasks);
        $this->assertSame('attestations', $tasks[0]['module_id']);
        $this->assertSame('send_batch', $tasks[0]['task_key']);
        $this->assertSame((string) $batchId, (string) $tasks[0]['reference']);
        $this->assertSame(
            ['batch_id' => $batchId],
            json_decode((string) $tasks[0]['payload'], true)
        );
    }

    /** One slice is one slice: the rest waits for the successor. */
    public function testOnlyOneSliceGoesOutPerRun(): void
    {
        $batchId = $this->seedPublishedBatch(BatchDistributionService::SLICE_SIZE + 3);

        (new SendCertificatesHandler())->handle(['batch_id' => $batchId], $this->context());

        $this->assertCount(BatchDistributionService::SLICE_SIZE, $this->transport->delivered);
        $counts = $this->lines->countByDeliveryState($batchId);
        $this->assertSame(3, $counts[DeliveryState::Pending->value] ?? 0);
    }

    /**
     * The run that finds nothing left closes the batch instead of arming a
     * successor — a chain that re-arms itself on an empty slice never ends.
     */
    public function testTheChainStopsWhenNothingIsLeftToSend(): void
    {
        $batchId = $this->seedPublishedBatch(2);
        $handler = new SendCertificatesHandler();

        $handler->handle(['batch_id' => $batchId], $this->context());
        // Stand in for the scheduler having run the successor.
        $this->pdo->exec("UPDATE scheduled_actions SET status = 'done'");

        $handler->handle(['batch_id' => $batchId], $this->context());

        $this->assertSame([], $this->pendingTasks());
        $batch = $this->batches->findById($batchId);
        $this->assertNotNull($batch);
        $this->assertNotNull($batch->notifiedAt);
    }

    /**
     * A payload that lost its batch id is a bug elsewhere, not a crash
     * here: the task ends quietly rather than taking the scheduler tick
     * down with it.
     */
    public function testAPayloadWithoutABatchIdDoesNothing(): void
    {
        $this->seedPublishedBatch(1);

        (new SendCertificatesHandler())->handle([], $this->context());

        $this->assertSame([], $this->transport->delivered);
        $this->assertSame([], $this->pendingTasks());
    }

    /** The message signs off with the unit's own name, not a placeholder. */
    public function testTheMessageSignsOffWithTheSiteName(): void
    {
        $this->pdo->prepare(
            'INSERT INTO settings (module_id, setting_key, setting_value, setting_type, label, description)
             VALUES (NULL, ?, ?, ?, ?, ?)'
        )->execute(['site_name', '25e Saint-Vincent', 'text', 'Nom du site', '']);
        $batchId = $this->seedPublishedBatch(1);

        (new SendCertificatesHandler())->handle(['batch_id' => $batchId], $this->context());

        $this->assertStringContainsString('25e Saint-Vincent', $this->transport->delivered[0]->Body);
    }

    // --- a slice that fails (issue #1447) --------------------------------

    /**
     * The outage every test below stands in for: the table the slice reads
     * its addresses from is gone, so `sendSlice()` throws outside the
     * per-line try — a `\PDOException`, as a database that went away does.
     */
    private function breakTheAddressLookup(): void
    {
        $this->pdo->exec('ALTER TABLE member_years RENAME TO member_years_unavailable');
    }

    private function repairTheAddressLookup(): void
    {
        $this->pdo->exec('ALTER TABLE member_years_unavailable RENAME TO member_years');
    }

    /** @return list<array<string, mixed>> */
    private function journalLines(string $type): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM event_log WHERE event_type = ? ORDER BY id');
        $stmt->execute([$type]);

        return array_values($stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * What the cron pass does with the chain, until nothing of it is
     * queued: claim the queued row, hand its payload to the handler, mark
     * it done or failed. `run_at` is ignored — a failed slice's successor
     * waits five minutes, and the test does not.
     *
     * @return int how many runs failed
     */
    private function drainTheChain(): int
    {
        $failures = 0;
        for ($guard = 0; $guard < 50; $guard++) {
            $row = $this->pdo->query(
                "SELECT * FROM scheduled_actions WHERE status = 'pending' ORDER BY id LIMIT 1"
            )->fetch(\PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                return $failures;
            }

            $this->pdo->prepare("UPDATE scheduled_actions SET status = 'processing' WHERE id = ?")
                ->execute([$row['id']]);
            $payload = json_decode((string) $row['payload'], true);
            $payload = is_array($payload) ? $payload : [];
            $payload['scheduled_action_id'] = (int) $row['id'];

            try {
                (new SendCertificatesHandler())->handle($payload, $this->context());
                $status = 'done';
            } catch (\Throwable) {
                $status = 'failed';
                $failures++;
            }
            $this->pdo->prepare('UPDATE scheduled_actions SET status = ? WHERE id = ?')
                ->execute([$status, $row['id']]);
        }

        $this->fail('The chain never ended.');
    }

    private function publication(): BatchPublicationService
    {
        $connection = Connection::withPdo($this->pdo);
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
                $this->fileStorage,
                $journal,
                AttestationsTestHelper::functionResolver($this->pdo)
            ),
            new MemberDocumentRepository($this->pdo),
            SchedulerService::forPdo($this->pdo),
            $journal
        );
    }

    /** @return list<string> */
    private function deliveredAddresses(): array
    {
        return array_map(
            static fn(PHPMailer $mail): string => (string) $mail->getToAddresses()[0][0],
            $this->transport->delivered
        );
    }

    /**
     * The bug itself: an exception outside the per-line try used to leave
     * the chain without a successor, and the batch « Envoi en cours » for
     * ever. The slice's own exception still goes up — the scheduler marks
     * the run failed — but the next slice is queued, carrying the batch and
     * the count of failures so far, and the failure is journaled in the
     * module's own words.
     */
    public function testASliceThatThrowsStillQueuesTheNextOneAndJournalsIt(): void
    {
        $batchId = $this->seedPublishedBatch(3);
        $this->breakTheAddressLookup();

        $before = new \DateTimeImmutable();
        try {
            (new SendCertificatesHandler())->handle(
                ['batch_id' => $batchId, 'scheduled_action_id' => 41],
                $this->context()
            );
            $this->fail('The slice\'s own exception must still reach the scheduler.');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('member_years', $e->getMessage());
        }

        $tasks = $this->pendingTasks();
        $this->assertCount(1, $tasks);
        $this->assertSame((string) $batchId, (string) $tasks[0]['reference']);
        $this->assertSame(
            ['batch_id' => $batchId, 'consecutive_failures' => 1],
            json_decode((string) $tasks[0]['payload'], true)
        );
        // Not « now », which would spend the cap inside a five-minute outage.
        $this->assertGreaterThanOrEqual(
            $before->getTimestamp() + SendCertificatesHandler::RETRY_DELAY_SECONDS - 5,
            (new \DateTimeImmutable((string) $tasks[0]['run_at']))->getTimestamp()
        );

        $journal = $this->journalLines('certificates_slice_failed');
        $this->assertCount(1, $journal);
        $this->assertSame('attestations', $journal[0]['category']);
        $this->assertSame('error', $journal[0]['level']);
        $context = json_decode((string) $journal[0]['context'], true);
        $this->assertIsArray($context);
        $this->assertSame($batchId, $context['batch_id']);
        $this->assertSame(3, $context['pending']);
        $this->assertSame(\PDOException::class, $context['error_class']);
        $this->assertSame(1, $context['consecutive_failures']);
        $this->assertNull($context['rearm_error_class']);
        $this->assertStringNotContainsString('famille', (string) $journal[0]['context']);
    }

    /**
     * A failure in the final notification leaves no line pending, and the
     * batch still unfinished: the chain must come back to send it.
     */
    public function testAFailureInTheFinalNotificationStillQueuesTheNextRun(): void
    {
        $batchId = $this->seedPublishedBatch(1);
        $this->pdo->prepare('UPDATE attestation_batch_lines SET delivery_state = ? WHERE batch_id = ?')
            ->execute([DeliveryState::Sent->value, $batchId]);
        // The account resolution of the notification reads it.
        $this->breakTheAddressLookup();

        try {
            (new SendCertificatesHandler())->handle(['batch_id' => $batchId], $this->context());
            $this->fail('The notification\'s exception must still reach the scheduler.');
        } catch (\PDOException) {
        }

        $this->assertCount(1, $this->pendingTasks());
        $this->repairTheAddressLookup();
        $this->assertSame(0, $this->drainTheChain());
        $this->assertNotNull($this->batches->findById($batchId)?->notifiedAt);
    }

    /**
     * When the database refuses the re-arm as well, PHP would let the
     * second exception replace the first in a bare `finally`, and the
     * scheduler would record the wrong cause (issue #1601). The slice's
     * own exception is the one that goes up, and the re-arm's is journaled
     * beside it.
     */
    public function testAReArmThatFailsTooNeverHidesTheSlicesOwnError(): void
    {
        $batchId = $this->seedPublishedBatch(2);
        $this->breakTheAddressLookup();
        $this->pdo->exec('ALTER TABLE scheduled_actions RENAME TO scheduled_actions_unavailable');

        try {
            (new SendCertificatesHandler())->handle(['batch_id' => $batchId], $this->context());
            $this->fail('The slice\'s own exception must still reach the scheduler.');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('member_years', $e->getMessage());
            $this->assertStringNotContainsString('scheduled_actions', $e->getMessage());
        }

        $journal = $this->journalLines('certificates_slice_failed');
        $this->assertCount(1, $journal);
        $context = json_decode((string) $journal[0]['context'], true);
        $this->assertIsArray($context);
        $this->assertSame(\PDOException::class, $context['rearm_error_class']);
        $this->assertStringContainsString('Reprendre l\'envoi', (string) $journal[0]['description']);
    }

    /**
     * The pending count only feeds the journal line. When the batch's lines
     * cannot even be counted — a lock wait on the very rows the slice was
     * claiming — the next slice is still queued, and the journal says
     * « unknown » rather than costing the batch its chain.
     */
    public function testALineCountThatFailsNeverCostsTheNextSlice(): void
    {
        $batchId = $this->seedPublishedBatch(2);
        $this->pdo->exec('ALTER TABLE attestation_batch_lines RENAME TO attestation_batch_lines_unavailable');

        try {
            (new SendCertificatesHandler())->handle(['batch_id' => $batchId], $this->context());
            $this->fail('The slice\'s own exception must still reach the scheduler.');
        } catch (\PDOException) {
        }

        $tasks = $this->pendingTasks();
        $this->assertCount(1, $tasks);
        $this->assertSame((string) $batchId, (string) $tasks[0]['reference']);

        $journal = $this->journalLines('certificates_slice_failed');
        $this->assertCount(1, $journal);
        $context = json_decode((string) $journal[0]['context'], true);
        $this->assertIsArray($context);
        $this->assertNull($context['pending']);
        $this->assertNull($context['rearm_error_class']);
    }

    /**
     * A passing outage heals on its own: the slice after the failure picks
     * up exactly where the failed one stopped, and the families are each
     * written to once.
     */
    public function testAPassingOutageHealsWithoutAnybodyPressingAnything(): void
    {
        $batchId = $this->seedPublishedBatch(BatchDistributionService::SLICE_SIZE + 3);
        $this->pdo->prepare(
            "INSERT INTO scheduled_actions (module_id, task_key, run_at, payload, reference, status)
             VALUES ('attestations', 'send_batch', '2026-02-11 09:05:00', ?, ?, 'pending')"
        )->execute([json_encode(['batch_id' => $batchId]), (string) $batchId]);

        // The first slice goes out, then the outage hits the second.
        $this->transport->afterDelivery = function (): void {
            if (count($this->transport->delivered) === BatchDistributionService::SLICE_SIZE) {
                $this->transport->afterDelivery = null;
                $this->breakTheAddressLookup();
            }
        };
        $row = $this->pendingTasks()[0];
        $this->pdo->exec("UPDATE scheduled_actions SET status = 'processing'");
        (new SendCertificatesHandler())->handle(['batch_id' => $batchId], $this->context());
        $this->pdo->prepare("UPDATE scheduled_actions SET status = 'done' WHERE id = ?")->execute([$row['id']]);

        // One more run fails, then the database is back.
        $failedRow = $this->pendingTasks()[0];
        $this->pdo->prepare("UPDATE scheduled_actions SET status = 'processing' WHERE id = ?")
            ->execute([$failedRow['id']]);
        try {
            (new SendCertificatesHandler())->handle(
                (array) json_decode((string) $failedRow['payload'], true),
                $this->context()
            );
        } catch (\PDOException) {
        }
        $this->pdo->prepare("UPDATE scheduled_actions SET status = 'failed' WHERE id = ?")
            ->execute([$failedRow['id']]);
        $this->repairTheAddressLookup();

        $this->assertSame(0, $this->drainTheChain());

        $addresses = $this->deliveredAddresses();
        $this->assertCount(BatchDistributionService::SLICE_SIZE + 3, $addresses);
        $this->assertSame($addresses, array_values(array_unique($addresses)));
        $this->assertNotNull($this->batches->findById($batchId)?->notifiedAt);
    }

    /**
     * A cause that does not go away stops the chain at the cap rather than
     * failing every five minutes for ever. The screen then offers the
     * resume with the right count, and the resume sends exactly the lines
     * still pending — never the families the first slice already served —
     * through a chain that re-arms itself again until the end.
     */
    public function testPastTheCapTheChainStopsAndTheResumeSendsOnlyWhatIsLeft(): void
    {
        $batchId = $this->seedPublishedBatch(BatchDistributionService::SLICE_SIZE + 3);
        $publication = $this->publication();
        $this->pdo->prepare(
            "INSERT INTO scheduled_actions (module_id, task_key, run_at, payload, reference, status)
             VALUES ('attestations', 'send_batch', '2026-02-11 09:05:00', ?, ?, 'pending')"
        )->execute([json_encode(['batch_id' => $batchId]), (string) $batchId]);

        $this->transport->afterDelivery = function (): void {
            if (count($this->transport->delivered) === BatchDistributionService::SLICE_SIZE) {
                $this->transport->afterDelivery = null;
                $this->breakTheAddressLookup();
            }
        };

        $this->assertSame(SendCertificatesHandler::MAX_CONSECUTIVE_FAILURES, $this->drainTheChain());
        $this->assertSame([], $this->pendingTasks());
        $this->assertCount(BatchDistributionService::SLICE_SIZE, $this->transport->delivered);

        $journal = $this->journalLines('certificates_slice_failed');
        $this->assertCount(SendCertificatesHandler::MAX_CONSECUTIVE_FAILURES, $journal);
        $this->assertStringContainsString('envoi suspendu', (string) end($journal)['description']);

        $batch = $this->batches->findById($batchId);
        $this->assertNotNull($batch);
        $this->assertTrue($batch->isDistributing());
        $this->assertSame(3, $publication->resumableRemaining($batch));

        $this->repairTheAddressLookup();
        $this->assertSame(3, $publication->resumeDistribution($batchId, 1));
        $this->assertSame(0, $this->drainTheChain());

        $addresses = $this->deliveredAddresses();
        $this->assertCount(BatchDistributionService::SLICE_SIZE + 3, $addresses);
        $this->assertSame($addresses, array_values(array_unique($addresses)));
        $batch = $this->batches->findById($batchId);
        $this->assertNotNull($batch?->notifiedAt);
        $this->assertNull($publication->resumableRemaining($batch));
    }

    /**
     * Two resumes — a double click, two tabs — start one chain, and every
     * family is written to once.
     */
    public function testResumingTwiceSendsNothingTwice(): void
    {
        $batchId = $this->seedPublishedBatch(3);
        $publication = $this->publication();

        $this->assertSame(3, $publication->resumeDistribution($batchId, 1));
        try {
            $publication->resumeDistribution($batchId, 1);
            $this->fail('A second resume must be refused while the first one\'s run is queued.');
        } catch (AttestationsException $e) {
            $this->assertStringContainsString('déjà en cours', $e->getMessage());
        }
        $this->assertCount(1, $this->pendingTasks());

        $this->assertSame(0, $this->drainTheChain());
        $addresses = $this->deliveredAddresses();
        $this->assertCount(3, $addresses);
        $this->assertSame($addresses, array_values(array_unique($addresses)));
    }

    /**
     * The message left, and the database refused the write that says so —
     * then everything after. The line already reads `failed`, the state of
     * a send whose outcome is unknown, so neither the re-armed slice nor a
     * resume writes to that family a second time.
     */
    public function testALineWhoseOutcomeCouldNotBeWrittenIsNeverSentAgain(): void
    {
        $batchId = $this->seedPublishedBatch(2);
        $this->transport->afterDelivery = function (): void {
            $this->transport->afterDelivery = null;
            $this->pdo->exec('ALTER TABLE attestation_batch_lines RENAME TO attestation_batch_lines_unavailable');
        };

        try {
            (new SendCertificatesHandler())->handle(['batch_id' => $batchId], $this->context());
            $this->fail('The refused write must reach the scheduler.');
        } catch (\PDOException) {
        }
        $this->pdo->exec('ALTER TABLE attestation_batch_lines_unavailable RENAME TO attestation_batch_lines');

        // The re-arm does not depend on the lines table, so the chain is
        // already queued: the re-armed slice is what must skip that line.
        $this->assertCount(1, $this->pendingTasks());
        $this->drainTheChain();

        $addresses = $this->deliveredAddresses();
        $this->assertSame(['famille1@example.org', 'famille2@example.org'], $addresses);
        $counts = $this->lines->countByDeliveryState($batchId);
        $this->assertSame(1, $counts[DeliveryState::Failed->value] ?? 0);
        $this->assertSame(1, $counts[DeliveryState::Sent->value] ?? 0);
    }

    /**
     * A real notification service whose dispatch goes through and THEN
     * throws — standing in for anything failing between a dispatch that
     * reached every account and what follows it (the old stamp written
     * afterwards, during an outage), or for a dispatch dying halfway
     * through its recipients.
     */
    private function notificationsThatFailAfterDispatching(): \Core\Notification\NotificationService
    {
        $journal = new JournalService(new JournalRepository($this->pdo));
        $settings = new SettingService(new SettingRepository($this->pdo));
        $service = new class (
            new \Core\Notification\NotificationRepository($this->pdo, $this->encryption),
            new \Core\Notification\PushSubscriptionRepository($this->pdo, $this->encryption),
            new \Core\Notification\NotificationPreferenceRepository($this->pdo),
            null,
            $settings,
            $journal,
            SchedulerService::forPdo($this->pdo),
            new UserAccountRepository($this->pdo, $this->encryption)
        ) extends \Core\Notification\NotificationService {
            public function dispatch(
                string $typeId,
                array $recipients,
                array $payload,
                ?int $actorUserAccountId = null
            ): void {
                parent::dispatch($typeId, $recipients, $payload, $actorUserAccountId);

                throw new \RuntimeException('refused after the dispatch');
            }
        };
        $service->registerModuleTypes('attestations', [[
            'id' => BatchDistributionService::NOTIFICATION_TYPE,
            'label' => 'Attestation disponible',
            'description' => 'Un document nominatif vous a été envoyé.',
            'group' => 'Attestations',
            'role_min' => 'identified',
            'channels' => ['in_app' => 'default_on', 'push' => 'default_on', 'email' => 'off'],
        ]]);

        return $service;
    }

    /** One login per family address, findable by the address's blind index. */
    private function giveEachFamilyAnAccount(int $lineCount): void
    {
        $accounts = new UserAccountRepository($this->pdo, $this->encryption);
        for ($position = 1; $position <= $lineCount; $position++) {
            $address = 'famille' . $position . '@example.org';
            $this->pdo->prepare('UPDATE member_years SET email_blind_index = ? WHERE email_encrypted IS NOT NULL AND member_id = (SELECT id FROM members WHERE desk_id = ?)')
                ->execute([$this->encryption->blindIndex($address, 'email'), 'D' . $position]);
            $accounts->create($address);
        }
    }

    /**
     * « One notification per account » holds through a failure (issue
     * #1447 review): the notification is claimed before it is dispatched,
     * so a dispatch that went through and then failed is journaled and
     * never sent again — neither by the re-armed slice nor by « Reprendre
     * l'envoi », which the screen does not offer for a closed send.
     */
    public function testANotificationThatFailedAfterDispatchingIsNeverSentAgain(): void
    {
        $batchId = $this->seedPublishedBatch(2);
        $this->giveEachFamilyAnAccount(2);
        $this->notifications = $this->notificationsThatFailAfterDispatching();
        $this->pdo->prepare(
            "INSERT INTO scheduled_actions (module_id, task_key, run_at, payload, reference, status)
             VALUES ('attestations', 'send_batch', '2026-02-11 09:05:00', ?, ?, 'pending')"
        )->execute([json_encode(['batch_id' => $batchId]), (string) $batchId]);

        $this->drainTheChain();

        $countNotifications = fn(): int => (int) $this->pdo
            ->query("SELECT COUNT(*) FROM notifications WHERE type_id = 'attestations.published'")
            ->fetchColumn();
        $this->assertSame(2, $countNotifications(), 'one notification per account, once');

        $batch = $this->batches->findById($batchId);
        $this->assertNotNull($batch);
        $this->assertNull($this->publication()->resumableRemaining($batch));
        try {
            $this->publication()->resumeDistribution($batchId, 1);
        } catch (AttestationsException) {
        }
        $this->drainTheChain();

        $this->assertSame(2, $countNotifications());
        $this->assertSame([], $this->pendingTasks());
        $journal = $this->journalLines('certificates_notification_failed');
        $this->assertCount(1, $journal);
        $this->assertSame('error', $journal[0]['level']);
        $this->assertStringNotContainsString('famille', (string) $journal[0]['context']);
    }
}
