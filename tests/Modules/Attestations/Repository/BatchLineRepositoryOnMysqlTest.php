<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Attestations\Repository;

use Core\Database\AdvisoryLock;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Member\MemberDocumentRepository;
use Core\Scheduler\SchedulerService;
use Modules\Attestations\Repository\BatchLineRepository;
use Modules\Attestations\Repository\BatchRepository;
use Modules\Attestations\Service\AttestationsException;
use Modules\Attestations\Service\BatchPublicationService;
use Modules\Attestations\Value\DeliveryState;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Attestations\AttestationsTestHelper;
use Tests\UsesProductionEngine;

/**
 * The two decisions of the resumable send (issue #1447) that the engine
 * takes rather than PHP, on the engine production runs.
 *
 * - `claimForDelivery()` decides on `rowCount()` after an `UPDATE`, which
 *   MySQL answers with the rows it CHANGED and SQLite with the rows it
 *   MATCHED. The statement changes what it matches, so both agree — and
 *   the premise is asserted here rather than assumed.
 * - `resumeDistribution()` decides under `GET_LOCK()`, which SQLite does
 *   not have: the suite's other tests never see a resume refused because
 *   another one holds the batch.
 * - `BatchRepository::claimNotification()` decides on `rowCount()` too,
 *   and two `finish()` on two connections must dispatch one notification.
 * - `assignMember()` decides on `rowCount()` after a conditional `UPDATE`
 *   (issue #1931): the line is taken only while it has no member.
 */
#[Group('database')]
final class BatchLineRepositoryOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;
    private BatchLineRepository $lines;
    private BatchRepository $batches;
    private int $batchId;
    private int $lineId;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $connection = Connection::withPdo($this->pdo);
        $this->lines = new BatchLineRepository($connection, AttestationsTestHelper::encryption());
        $this->batches = new BatchRepository($connection);

        $this->pdo->exec(
            "INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES ('2025-2026', '2025-09-01', '2026-08-31', 1)"
        );
        $scoutYearId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('D1')");
        $memberId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec(
            "INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min)
             VALUES ('a/b', 'x.pdf', 'application/pdf', 10, 'identified')"
        );
        $fileId = (int) $this->pdo->lastInsertId();

        $this->batchId = $this->batches->create(
            $scoutYearId,
            \Modules\Attestations\Value\AttestationCategory::Tax,
            'Attestation fiscale 2025',
            2,
            2,
            1,
            null
        );
        $this->lineId = $this->lines->create(
            $this->batchId,
            1,
            1,
            2,
            'NOM Prenom',
            $memberId,
            \Modules\Attestations\Value\MatchState::Matched,
            $fileId
        );
    }

    /** The premise the claim rests on: this engine reports changed rows. */
    public function testThisEngineReportsChangedRowsNotMatchedOnes(): void
    {
        $this->assertNotSame('sqlite', $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME));

        $stmt = $this->pdo->prepare('UPDATE attestation_batch_lines SET delivery_state = delivery_state WHERE id = ?');
        $stmt->execute([$this->lineId]);

        $this->assertSame(0, $stmt->rowCount(), 'a row matched but unchanged must count 0 on this engine');
    }

    public function testALineIsClaimedOnceAndThenReadsFailed(): void
    {
        $this->assertTrue($this->lines->claimForDelivery($this->lineId));
        $this->assertFalse($this->lines->claimForDelivery($this->lineId));

        $this->assertSame(0, $this->lines->countPendingDelivery($this->batchId));
        $this->assertSame(
            [DeliveryState::Failed->value => 1],
            $this->lines->countByDeliveryState($this->batchId)
        );
    }

    /**
     * A resume decided while another request holds the batch's lock — the
     * second tab, between its check and its insert — is refused, and
     * queues nothing.
     */
    public function testAResumeWhileAnotherOneHoldsTheBatchIsRefused(): void
    {
        $this->pdo->prepare(
            'UPDATE attestation_batches SET status = ?, published_at = NOW(), distribution_started_at = NOW() WHERE id = ?'
        )->execute(['published', $this->batchId]);

        $database = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        $other = self::productionEngineConnection($database)->getPdo();
        $lock = 'attestations_resume_distribution:' . $this->batchId;
        $this->assertTrue(AdvisoryLock::acquire($other, $lock));

        try {
            $this->service()->resumeDistribution($this->batchId, null);
            $this->fail('A resume must stand down while another one holds the batch.');
        } catch (AttestationsException $e) {
            $this->assertStringContainsString('déjà en train de reprendre', $e->getMessage());
        } finally {
            AdvisoryLock::release($other, $lock);
        }

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM scheduled_actions')->fetchColumn());

        // Released, the same resume goes through.
        $this->assertSame(1, $this->service()->resumeDistribution($this->batchId, null));
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM scheduled_actions')->fetchColumn());
    }

    /** `assignMember()` takes a line only while it has no member, and its candidates go with the decision. */
    public function testALineWithoutMemberIsAssignedOnceAndItsCandidatesGoWithIt(): void
    {
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('D2')");
        $candidateId = (int) $this->pdo->lastInsertId();
        $fileId = (int) $this->pdo->query('SELECT id FROM files LIMIT 1')->fetchColumn();
        $conflictId = $this->lines->create(
            $this->batchId,
            2,
            3,
            4,
            'NOM Prenom / AUTRE Nom',
            null,
            \Modules\Attestations\Value\MatchState::Conflict,
            $fileId,
            [$candidateId]
        );

        $this->assertTrue($this->lines->assignMember($conflictId, $candidateId, true));
        $this->assertSame($candidateId, $this->lines->findById($conflictId)?->memberId);
        $this->assertFalse($this->lines->isCandidate($conflictId, $candidateId), 'the candidates go with the decision');

        // A second resolution of the same line — another tab — loses and changes nothing.
        $this->assertFalse($this->lines->assignMember($conflictId, (int) $this->pdo->query(
            'SELECT id FROM members ORDER BY id LIMIT 1'
        )->fetchColumn(), true));
        $this->assertSame($candidateId, $this->lines->findById($conflictId)?->memberId);
    }

    public function testALineThatAlreadyHasAMemberIsNotReassigned(): void
    {
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('D3')");
        $otherId = (int) $this->pdo->lastInsertId();
        $before = $this->lines->findById($this->lineId)?->memberId;

        $this->assertFalse($this->lines->assignMember($this->lineId, $otherId, true));
        $this->assertSame($before, $this->lines->findById($this->lineId)?->memberId);
    }

    public function testTheNotificationIsClaimedOnce(): void
    {
        $this->assertTrue($this->batches->claimNotification($this->batchId));
        $this->assertFalse($this->batches->claimNotification($this->batchId));
        $this->assertNotNull($this->batches->findById($this->batchId)?->notifiedAt);
    }

    /**
     * Two `finish()` on two connections — a resume's run and a re-armed
     * slice — both past the « not notified yet » check at the top of the
     * slice; the second runs to the end from inside the first, while the
     * first resolves its accounts, the last step before its claim. One
     * notification, not two (issue #1447 review).
     */
    public function testTwoFinishesOnTwoConnectionsDispatchOneNotification(): void
    {
        $encryption = AttestationsTestHelper::encryption();
        $address = 'famille@example.org';
        $this->pdo->prepare(
            'UPDATE attestation_batches SET status = ?, published_at = NOW(), distribution_started_at = NOW() WHERE id = ?'
        )->execute(['published', $this->batchId]);
        $this->lines->recordDelivery($this->lineId, DeliveryState::Sent, null);
        $scoutYearId = (int) $this->pdo->query('SELECT id FROM scout_years LIMIT 1')->fetchColumn();
        $memberId = (int) $this->pdo->query('SELECT id FROM members LIMIT 1')->fetchColumn();
        $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, email_encrypted, email_blind_index)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            $memberId,
            $scoutYearId,
            $encryption->encrypt('Prenom', 'member_years.first_name'),
            $encryption->encrypt('NOM', 'member_years.last_name'),
            $encryption->encrypt($address, 'member_years.email'),
            $encryption->blindIndex($address, 'email'),
        ]);
        (new \Core\Security\UserAccountRepository($this->pdo, $encryption))->create($address);

        $database = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        $other = self::productionEngineConnection($database)->getPdo();
        $second = self::distribution($other, null);

        $resolver = new class (
            new \Core\Import\MemberYearRepository($this->pdo),
            new \Core\Member\MemberEmailRepository($this->pdo, $encryption),
            new \Core\Security\UserAccountRepository($this->pdo, $encryption)
        ) extends \Core\Member\MemberAccountResolver {
            public ?\Closure $beforeFirstLookup = null;

            public function accountIdsForMember(int $memberId): array
            {
                $hook = $this->beforeFirstLookup;
                $this->beforeFirstLookup = null;
                if ($hook !== null) {
                    $hook();
                }

                return parent::accountIdsForMember($memberId);
            }
        };
        $resolver->beforeFirstLookup = function () use ($second): void {
            $this->assertFalse($second->sendSlice($this->batchId, 'Unité'));
        };

        $this->assertFalse(self::distribution($this->pdo, $resolver)->sendSlice($this->batchId, 'Unité'));

        $this->assertSame(
            1,
            (int) $this->pdo->query("SELECT COUNT(*) FROM notifications WHERE type_id = 'attestations.published'")
                ->fetchColumn()
        );
    }

    /** A distribution service on that connection, with a real notification service. */
    private static function distribution(
        \PDO $pdo,
        ?\Core\Member\MemberAccountResolver $resolver
    ): \Modules\Attestations\Service\BatchDistributionService {
        $encryption = AttestationsTestHelper::encryption();
        $connection = Connection::withPdo($pdo);
        $journal = new JournalService(new JournalRepository($pdo));
        $accounts = new \Core\Security\UserAccountRepository($pdo, $encryption);
        $notifications = new \Core\Notification\NotificationService(
            new \Core\Notification\NotificationRepository($pdo, $encryption),
            new \Core\Notification\PushSubscriptionRepository($pdo, $encryption),
            new \Core\Notification\NotificationPreferenceRepository($pdo),
            null,
            new \Core\Config\SettingService(new \Core\Config\SettingRepository($pdo)),
            $journal,
            SchedulerService::forPdo($pdo),
            $accounts
        );
        $notifications->registerModuleTypes('attestations', [[
            'id' => \Modules\Attestations\Service\BatchDistributionService::NOTIFICATION_TYPE,
            'label' => 'Attestation disponible',
            'description' => 'Un document nominatif vous a été envoyé.',
            'group' => 'Attestations',
            'role_min' => 'identified',
            'channels' => ['in_app' => 'default_on', 'push' => 'default_on', 'email' => 'off'],
        ]]);

        return new \Modules\Attestations\Service\BatchDistributionService(
            new BatchRepository($connection),
            new BatchLineRepository($connection, $encryption),
            new \Modules\Attestations\Repository\MemberNameRepository($connection, $encryption),
            new \Core\Member\MemberService(
                new \Core\Import\MemberYearRepository($pdo),
                new \Core\Member\Repository\MemberProfileRepository($connection, $encryption),
                null,
                new \Core\Member\MemberEmailRepository($pdo, $encryption)
            ),
            // Never reached: every line is already settled.
            new class extends \Core\Member\MemberDocumentMailer {
                public function __construct()
                {
                }
            },
            $resolver ?? new \Core\Member\MemberAccountResolver(
                new \Core\Import\MemberYearRepository($pdo),
                new \Core\Member\MemberEmailRepository($pdo, $encryption),
                $accounts
            ),
            $journal,
            $notifications
        );
    }

    public function testTheDistributionStampIsTakenOnce(): void
    {
        $this->assertTrue($this->batches->markDistributionStarted($this->batchId));
        $this->assertFalse($this->batches->markDistributionStarted($this->batchId));
    }

    /**
     * Two overlapping « Reprendre l'envoi » on two connections, each with
     * the composition root's caching scheduler and a snapshot taken before
     * either inserted (#1605 review): one run, not two.
     */
    public function testTwoOverlappingResumesOnTwoConnectionsWithCachedSnapshotsQueueOneRun(): void
    {
        $this->pdo->prepare(
            'UPDATE attestation_batches SET status = ?, published_at = NOW(), distribution_started_at = NOW() WHERE id = ?'
        )->execute(['published', $this->batchId]);
        $this->pdo->exec(
            "INSERT INTO scheduled_actions (module_id, task_key, run_at, reference, status)
             VALUES ('core', 'snapshot_probe', '2030-01-01 00:00:00', 'probe', 'pending')"
        );

        $database = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        $other = self::productionEngineConnection($database)->getPdo();
        $first = $this->service($this->pdo, self::cachingScheduler($this->pdo));
        $second = $this->service($other, self::cachingScheduler($other));

        $first->resumeDistribution($this->batchId, null);
        try {
            $second->resumeDistribution($this->batchId, null);
            $this->fail('The second resume must see the first one\'s run.');
        } catch (AttestationsException $e) {
            $this->assertStringContainsString('déjà en cours', $e->getMessage());
        }

        $this->assertSame(
            1,
            (int) $this->pdo->query("SELECT COUNT(*) FROM scheduled_actions WHERE task_key = 'send_batch'")
                ->fetchColumn()
        );
    }

    /** As `public/index.php` builds it, its snapshot taken now. */
    private static function cachingScheduler(\PDO $pdo): SchedulerService
    {
        $scheduler = new SchedulerService(new \Core\Scheduler\SchedulerRepository($pdo), cachePendingRearms: true);
        self::assertFalse($scheduler->seed('core', 'snapshot_probe', 'probe', '+1 hour'));

        return $scheduler;
    }

    private function service(?\PDO $pdo = null, ?SchedulerService $scheduler = null): BatchPublicationService
    {
        $pdo ??= $this->pdo;
        $connection = Connection::withPdo($pdo);
        $journal = new JournalService(new JournalRepository($pdo));
        $files = new \Core\File\FileRepository($pdo);
        $storage = new \Core\File\EncryptedFileStorageService(
            $files,
            AttestationsTestHelper::encryption(),
            sys_get_temp_dir()
        );

        $batches = new BatchRepository($connection);
        $lines = new BatchLineRepository($connection, AttestationsTestHelper::encryption());

        return new BatchPublicationService(
            $connection,
            $batches,
            $lines,
            new \Modules\Attestations\Service\BatchVerificationService(
                $connection,
                $batches,
                $lines,
                $files,
                $storage,
                $journal,
                AttestationsTestHelper::functionResolver($this->pdo)
            ),
            new MemberDocumentRepository($pdo),
            $scheduler ?? SchedulerService::forPdo($pdo),
            $journal
        );
    }

    /**
     * The section named and the ticks (issue #2156), on the real columns.
     */
    public function testTheSectionAndTheTickAreStoredAsRead(): void
    {
        $line = $this->lines->findById($this->lineId);
        $this->assertNull($line?->section()->code);
        $this->assertFalse($line?->section()->several);
        $this->assertFalse($this->batches->findById($this->batchId)?->onlyAnimesTicked);

        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('D9')");
        $memberId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec(
            "INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min)
             VALUES ('a/c', 'y.pdf', 'application/pdf', 10, 'admin')"
        );
        $fileId = (int) $this->pdo->lastInsertId();
        $create = fn(int $position, \Modules\Attestations\Value\SectionMention $section): int => $this->lines->create(
            $this->batchId,
            $position,
            3,
            4,
            'AUTRE Nom',
            $memberId,
            \Modules\Attestations\Value\MatchState::Matched,
            $fileId,
            [],
            null,
            null,
            $section,
            false
        );

        $named = $this->lines->findById($create(2, \Modules\Attestations\Value\SectionMention::of(['SV025B1'])));
        $this->assertSame('SV025B1', $named?->section()->code);
        $this->assertFalse($named->isSelected);
        $several = $this->lines->findById(
            $create(3, \Modules\Attestations\Value\SectionMention::of(['SV025B1', 'SV025L1']))
        );
        $this->assertNull($several?->section()->code);
        $this->assertTrue($several?->section()->several);
    }
}
