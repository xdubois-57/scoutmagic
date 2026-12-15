<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy\Request;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\AdvisoryLock;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Privacy\ModulePrivacySource;
use Core\Privacy\PrivacySubjectRepository;
use Core\Privacy\PrivacySubjectResolver;
use Core\Privacy\Request\Copy\PersonalDataFingerprint;
use Core\Privacy\Request\Copy\PrivacyExportArchive;
use Core\Privacy\Request\Copy\PrivacyExportException;
use Core\Privacy\Request\Copy\PrivacyExportRepository;
use Core\Privacy\Request\Copy\PrivacyExportReview;
use Core\Privacy\Request\Copy\PrivacyExportService;
use Core\Privacy\Request\Copy\PrivacyExportStaleException;
use Core\Privacy\Request\Copy\PrivacyExportStatus;
use Core\Privacy\Request\Copy\Task\BuildPrivacyExportHandler;
use Core\Privacy\Request\Copy\Task\PurgePrivacyExportsHandler;
use Core\Privacy\Request\PrivacyRequest;
use Core\Privacy\Request\PrivacyRequestErasureException;
use Core\Privacy\Request\PrivacyRequestErasureService;
use Core\Privacy\Request\PrivacyRequestRepository;
use Core\Privacy\Request\PrivacyRequestService;
use Core\Privacy\Request\PrivacyRequestSubjects;
use Core\Scheduler\SchedulerService;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Privacy\ModulePrivacyTestCase;

/**
 * Answering a data-subject request (chantier RGPD, IT-11) on the engine
 * production runs: the copy — reviewed, prepared under lock, built by its
 * task into an encrypted archive, downloaded once by the account that
 * prepared it, gone when the request closes or the copy expires — and the
 * erasure — exactly the preview confirmed, once, recorded on the request in
 * the engine's own transaction.
 */
#[Group('database')]
final class PrivacyRequestAnswerOnMysqlTest extends ModulePrivacyTestCase
{
    private const NOTE = 'Allergique aux arachides, vu avec Paul Martin';

    private string $storage;

    private TaskContext $answerContext;

    private PrivacyRequestService $requests;

    private PrivacyExportService $exports;

    private PrivacyRequestErasureService $erasure;

    private int $superadmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir() . '/privacy-answer-' . bin2hex(random_bytes(6));
        mkdir($this->storage . '/members', 0777, true);
        $this->answerContext = new TaskContext(
            Connection::withPdo($this->pdo),
            $this->encryption,
            $this->createStub(MailService::class),
            new JournalService(new JournalRepository($this->pdo)),
            new SettingService(new SettingRepository($this->pdo)),
            new UserAccountRepository($this->pdo, $this->encryption),
            $this->storage,
            privacySource: new class () implements ModulePrivacySource {
                public function modulePrivacyEntries(): array
                {
                    return [];
                }
            }
        );
        $this->requests = new PrivacyRequestService(
            new PrivacyRequestRepository($this->pdo, $this->encryption),
            new PrivacySubjectRepository($this->pdo, $this->encryption),
            new UserAccountRepository($this->pdo, $this->encryption),
            null,
            new PrivacyExportRepository($this->pdo, $this->encryption),
            new PrivacyExportArchive($this->storage, $this->encryption)
        );
        $this->exports = PrivacyExportService::fromContext($this->answerContext);
        $this->erasure = PrivacyRequestErasureService::fromContext($this->answerContext);
        $this->superadmin = $this->account('superadmin@example.org');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->storage));
    }

    // ── The copy ──────────────────────────────────────────────────────

    public function testACopyIsBuiltEncryptedDownloadedOnceAndLeavesNothingBehind(): void
    {
        if (!PrivacyExportArchive::probe()) {
            self::markTestSkipped('This host\'s libzip cannot encrypt.');
        }
        $lea = $this->member('DESK-1', 'Dupont', 'Léa');
        $this->note($lea, self::NOTE);
        $request = $this->filed('access', $lea);

        $password = $this->prepare($request, ['masks' => 'Paul Martin']);

        $this->assertGreaterThanOrEqual(30, strlen($password));
        $row = $this->exportRow($request->id);
        $this->assertSame('pending', $row['status']);
        $this->assertNotNull($row['password_encrypted']);
        $this->assertStringNotContainsString($password, (string) $row['password_encrypted']);
        $this->assertStringNotContainsString('Allergique', (string) $row['copy_encrypted'], 'The reviewed copy holds the person\'s data: encrypted.');
        $task = $this->pdo->query("SELECT payload, reference, requested_by_user_account_id FROM scheduled_actions WHERE task_key = 'privacy_export_build'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($task);
        $this->assertSame(['export_id' => (int) $row['id']], json_decode((string) $task['payload'], true), 'Only the id travels.');
        $this->assertSame($this->superadmin, (int) $task['requested_by_user_account_id']);

        (new BuildPrivacyExportHandler())->handle(['export_id' => (int) $row['id']], $this->answerContext);

        $row = $this->exportRow($request->id);
        $this->assertSame('ready', $row['status']);
        $this->assertNull($row['password_encrypted'], 'The password is not kept once the archive is written.');
        $this->assertNull($row['copy_encrypted']);
        $prepared = $this->journal('privacy_export_prepared');
        $this->assertSame('security', $prepared['level']);
        $this->assertSame($request->id, $prepared['context']['request_id']);
        $this->assertSame($this->superadmin, $prepared['user']);
        $this->assertTrue($prepared['context']['altered']);
        $this->assertStringNotContainsString('Léa', json_encode($prepared, JSON_UNESCAPED_UNICODE) ?: '');
        $this->assertSame(PrivacyExportStatus::Ready->label(), $this->exports->status($request->id, $this->superadmin, self::now())['label']);
        $this->assertTrue($this->exports->status($request->id, $this->superadmin, self::now())['ready']);

        $path = $this->exports->download($request->id, $this->superadmin, self::now());

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path));
        $zip->setPassword($password);
        $json = (string) $zip->getFromName('donnees.json');
        $zip->close();
        unlink($path);
        $this->assertStringContainsString('Allergique aux arachides', $json, 'The staff note is in the copy (decided).');
        $this->assertStringNotContainsString('Paul Martin', $json, 'The masked passage is not.');
        $downloaded = $this->journal('privacy_export_downloaded');
        $this->assertSame('security', $downloaded['level']);
        $this->assertSame($request->id, $downloaded['context']['request_id']);
        $this->assertSame($this->superadmin, $downloaded['user']);
        $this->assertSame('downloaded', $this->exportRow($request->id)['status']);
        $this->assertNull($this->exportRow($request->id)['archive_name']);
        $this->assertSame([], $this->filesLeft(), 'Nothing of the copy is left on the server.');
        $this->assertCount(2, $this->requests->notes($request->id), 'Prepared, then downloaded.');

        $this->expectException(PrivacyExportException::class);
        $this->exports->download($request->id, $this->superadmin, self::now());
    }

    public function testOnlyTheAccountThatPreparedTheCopyMayDownloadIt(): void
    {
        $request = $this->builtCopy();

        try {
            $this->exports->download($request->id, $this->account('autre@example.org'), self::now());
            self::fail('Another superadmin downloaded the copy.');
        } catch (PrivacyExportException) {
        }

        $this->assertSame('ready', $this->exportRow($request->id)['status']);
        $this->assertCount(1, $this->filesLeft());
    }

    public function testAReviewOfOtherDataIsRefusedAndNothingIsQueued(): void
    {
        $lea = $this->member('DESK-1');
        $request = $this->filed('access', $lea);
        $fingerprint = $this->fingerprint($request);
        $this->note($lea, 'Ajoutée après la relecture');

        try {
            $this->exports->prepare($request->id, $fingerprint, [], $this->superadmin, self::now());
            self::fail('A copy was prepared from data the review never showed.');
        } catch (PrivacyExportStaleException) {
        }

        $this->assertSame(0, $this->countWhere('privacy_exports', '1 = 1'));
        $this->assertSame(0, $this->countWhere('scheduled_actions', "task_key = 'privacy_export_build'"));
    }

    public function testAJournalThatFailsNeitherUndoesAReadyCopyNorSpendsADownload(): void
    {
        if (!PrivacyExportArchive::probe()) {
            self::markTestSkipped('This host\'s libzip cannot encrypt.');
        }
        $request = $this->filed('access', $this->member('DESK-1'));
        $this->prepare($request);
        $exportId = (int) $this->exportRow($request->id)['id'];

        // The build, two hours late: its line cannot be written.
        $this->exportsJournaling('privacy_export_prepared')->build($exportId, self::now()->modify('+2 hours'));

        $row = $this->exportRow($request->id);
        $this->assertSame('ready', $row['status'], 'The copy written stays ready.');
        $this->assertSame([(string) $row['archive_name']], $this->filesLeft(), 'And its file stays with it.');
        $this->assertSame(0, $this->countWhere('event_log', "event_type = 'privacy_export_failed'"));
        $expiresAt = new \DateTimeImmutable((string) $row['expires_at']);
        $this->assertStringContainsString(
            'jusqu\'au ' . $expiresAt->format('d/m/Y à H:i') . '.',
            $this->requests->notes($request->id)[0]->text,
            'The note gives the deadline the copy has, not one counted from the build.'
        );

        // The download whose line cannot be written is not spent.
        try {
            $this->exportsJournaling('privacy_export_downloaded')->download($request->id, $this->superadmin, self::now());
            self::fail('The journal did not fail.');
        } catch (\RuntimeException $e) {
            $this->assertSame('journal down', $e->getMessage());
        }
        $this->assertSame('ready', $this->exportRow($request->id)['status']);
        $this->assertSame([(string) $row['archive_name']], $this->filesLeft());
        $this->assertCount(1, $this->requests->notes($request->id));

        $path = $this->exports->download($request->id, $this->superadmin, self::now());
        $this->assertFileExists($path);
        unlink($path);
    }

    public function testAClaimedDownloadOfAnOldArchiveIsSparedByThePurge(): void
    {
        $request = $this->builtCopy();
        $archive = $this->storage . '/' . PrivacyExportArchive::DIRECTORY . '/' . $this->exportRow($request->id)['archive_name'];
        touch($archive, time() - 2 * 3600);

        $path = $this->exports->download($request->id, $this->superadmin, self::now());
        $this->exports->purge(self::now());

        $this->assertFileExists($path, 'Not yet sent: the purge leaves it to the download.');
        unlink($path);
    }

    public function testAnArchiveThatCannotBeDatedIsNotClaimed(): void
    {
        $request = $this->builtCopy();
        $name = (string) $this->exportRow($request->id)['archive_name'];
        $archive = $this->storage . '/' . PrivacyExportArchive::DIRECTORY . '/' . $name;
        rename($archive, $archive . '.aside');

        try {
            $this->exports->download($request->id, $this->superadmin, self::now());
            self::fail('A download was claimed on a file that could not be dated.');
        } catch (PrivacyExportException $e) {
            $this->assertStringContainsString('rien n\'a été téléchargé', $e->getMessage());
        }
        $this->assertSame('ready', $this->exportRow($request->id)['status'], 'Not spent.');
        $this->assertSame($name, $this->exportRow($request->id)['archive_name']);
        $this->assertCount(1, $this->requests->notes($request->id));

        // Back in place, the same copy downloads.
        rename($archive . '.aside', $archive);
        $path = $this->exports->download($request->id, $this->superadmin, self::now());
        $this->assertFileExists($path);
        unlink($path);
    }

    /**
     * Issue #1748: clearing a download spends nothing. The archive stays
     * where it is, named by the copy, until claim() — which spends it once.
     */
    public function testBeginningADownloadSpendsNothingUntilItIsClaimed(): void
    {
        $request = $this->builtCopy();
        $name = (string) $this->exportRow($request->id)['archive_name'];

        $download = $this->exports->beginDownload($request->id, $this->superadmin, self::now());

        $this->assertSame($this->storage . '/' . PrivacyExportArchive::DIRECTORY . '/' . $name, $download->path());
        $this->assertFileExists($download->path());
        $this->assertSame('ready', $this->exportRow($request->id)['status']);
        $this->assertSame($name, $this->exportRow($request->id)['archive_name']);
        $this->assertCount(1, $this->requests->notes($request->id), 'No « downloaded » note yet.');
        $lines = $this->pdo->prepare("SELECT COUNT(*) FROM event_log WHERE event_type = 'privacy_export_downloaded'");
        $lines->execute();
        $this->assertSame(0, (int) $lines->fetchColumn(), 'Nor a journal line.');

        // A refused transfer drops the download: the same copy clears again.
        unset($download);
        $again = $this->exports->beginDownload($request->id, $this->superadmin, self::now());
        $path = $again->claim();

        $this->assertFileExists($path);
        $this->assertSame('downloaded', $this->exportRow($request->id)['status']);
        $this->assertNull($this->exportRow($request->id)['archive_name']);
        unlink($path);
    }

    public function testADownloadIsClaimedOnceAndAClearedOneLosesToAClaimedCopy(): void
    {
        $request = $this->builtCopy();
        $first = $this->exports->beginDownload($request->id, $this->superadmin, self::now());
        $second = $this->exports->beginDownload($request->id, $this->superadmin, self::now());

        $path = $first->claim();
        try {
            $second->claim();
            self::fail('A copy was spent twice.');
        } catch (PrivacyExportException $e) {
            $this->assertStringContainsString('qu\'une fois', $e->getMessage());
        }
        try {
            $first->claim();
            self::fail('A claim ran twice.');
        } catch (PrivacyExportException $e) {
            $this->assertStringContainsString('qu\'une fois', $e->getMessage());
        }
        $this->assertSame('downloaded', $this->exportRow($request->id)['status']);
        unlink($path);
    }

    public function testAnAccountReplacedForTheAddressSinceThePreviewWasShownIsRefused(): void
    {
        $address = 'personne@example.org';
        $first = $this->account($address);
        $request = $this->filedFor('erasure', ['subject_kind' => 'email', 'subject_email' => $address]);
        $shown = $this->erasure->preview($request, self::now());
        $this->assertNotNull($shown);

        // Another account for the same address: the same counts, another person's account.
        $this->pdo->prepare('DELETE FROM user_accounts WHERE id = ?')->execute([$first]);
        $second = $this->account($address);
        $now = $this->erasure->preview($request, self::now());
        $this->assertNotNull($now);
        $this->assertSame($shown->report->fingerprint(), $now->report->fingerprint(), 'The counts alone do not tell.');
        $this->assertNotSame($shown->token, $now->token);

        try {
            $this->erasure->execute($request->id, $request->revision, $shown->token, PrivacyRequestErasureService::expectedConfirmation($shown), '1', $this->superadmin, self::now());
            self::fail('An erasure ran on an account the preview did not show.');
        } catch (PrivacyRequestErasureException $e) {
            $this->assertTrue($e->stale);
        }
        $this->assertSame(1, $this->countWhere('user_accounts', 'id = ?', [$second]));
        $this->assertSame([], $this->requests->notes($request->id));
    }

    public function testABuildAbandonedByItsRunFailsWhenTheSchedulerHandsItBack(): void
    {
        $request = $this->filed('access', $this->member('DESK-1'));
        $this->prepare($request);
        $exportId = (int) $this->exportRow($request->id)['id'];
        $this->pdo->prepare("UPDATE privacy_exports SET status = 'building' WHERE id = ?")->execute([$exportId]);

        // A run under way elsewhere: left to it.
        $this->exports->build($exportId, self::now());
        $this->assertSame('building', $this->exportRow($request->id)['status']);

        // Still being written seven hours on: nobody is writing it.
        $this->pdo->prepare('UPDATE privacy_exports SET created_at = ? WHERE id = ?')
            ->execute([self::now()->modify('-7 hours')->format('Y-m-d H:i:s'), $exportId]);
        $this->exports->build($exportId, self::now());

        $row = $this->exportRow($request->id);
        $this->assertSame('failed', $row['status']);
        $this->assertSame('error', $row['failure']);
        $this->assertFalse($this->exports->status($request->id, $this->superadmin, self::now())['under_way']);
    }

    public function testAnAbandonedCopyThatCouldNotBeRecordedFailedNeitherWaitsNorBlocks(): void
    {
        $request = $this->filed('access', $this->member('DESK-1'));
        $this->prepare($request);
        $exportId = (int) $this->exportRow($request->id)['id'];
        $this->pdo->prepare("UPDATE privacy_exports SET status = 'building', created_at = ? WHERE id = ?")
            ->execute([self::now()->modify('-7 hours')->format('Y-m-d H:i:s'), $exportId]);
        // Every UPDATE recording the failure is refused: the task the
        // scheduler handed back returns, and is marked done or failed by
        // it — never run again.
        $exports = new class ($this->pdo, $this->encryption) extends PrivacyExportRepository {
            public function markFailed(int $id, string $failure, \DateTimeImmutable $at): void
            {
                throw new \RuntimeException('database down');
            }
        };
        $context = $this->answerContext;
        $service = new PrivacyExportService(
            $this->pdo,
            $context->privacy(),
            new PrivacyRequestRepository($this->pdo, $this->encryption),
            $exports,
            new PrivacyExportArchive($this->storage, $this->encryption),
            new PrivacyRequestSubjects(new PrivacySubjectResolver(new PrivacySubjectRepository($this->pdo, $this->encryption))),
            $context->journal,
            SchedulerService::forPdo($this->pdo),
            'Unité'
        );

        $service->build($exportId, self::now());
        $this->assertSame('building', $this->exportRow($request->id)['status']);

        // The page reads it as failed and stops waiting for it…
        $status = $this->exports->status($request->id, $this->superadmin, self::now());
        $this->assertSame('failed', $status['status']);
        $this->assertFalse($status['under_way']);
        $this->assertNotNull($status['failure']);

        // …and a new preparation replaces it.
        $this->prepare($request);
        $row = $this->exportRow($request->id);
        $this->assertNotSame($exportId, (int) $row['id']);
        $this->assertSame('pending', $row['status']);
    }

    public function testARecentCopyBeingWrittenStillBlocksANewPreparation(): void
    {
        $request = $this->filed('access', $this->member('DESK-1'));
        $this->prepare($request);
        $this->pdo->prepare("UPDATE privacy_exports SET status = 'building', created_at = ? WHERE request_id = ?")
            ->execute([self::now()->modify('-5 hours')->format('Y-m-d H:i:s'), $request->id]);

        $this->assertTrue($this->exports->status($request->id, $this->superadmin, self::now())['under_way']);
        $this->expectException(PrivacyExportException::class);
        $this->expectExceptionMessage('déjà en préparation');
        $this->prepare($request);
    }

    public function testAReviewCutShortIsRefusedAndNothingIsQueued(): void
    {
        $lea = $this->member('DESK-1');
        $this->note($lea, self::NOTE);
        $request = $this->filed('access', $lea);

        // What PHP leaves of a form cut at max_input_vars: the fingerprint,
        // the first fields — and not the last one, nor the passages.
        try {
            $this->exports->prepare($request->id, $this->fingerprint($request), ['discard_block' => []], $this->superadmin, self::now());
            self::fail('A review cut short was taken for « nothing to discard ».');
        } catch (PrivacyExportException $e) {
            $this->assertStringContainsString('max_input_vars', $e->getMessage());
        }

        $this->assertSame(0, $this->countWhere('privacy_exports', '1 = 1'));
        $this->assertSame(0, $this->countWhere('scheduled_actions', "task_key = 'privacy_export_build'"));
    }

    public function testTheArchiveHoldsWhatWasReviewedAndNothingThatArrivedBeforeTheBuild(): void
    {
        if (!PrivacyExportArchive::probe()) {
            self::markTestSkipped('This host\'s libzip cannot encrypt.');
        }
        $lea = $this->member('DESK-1');
        $this->note($lea, self::NOTE);
        $request = $this->filed('access', $lea);
        $password = $this->prepare($request, ['masks' => 'Paul Martin']);
        // A staff member writes about Léa, naming somebody else, while the
        // copy waits for the scheduler: the review never showed it.
        $this->note($lea, 'Ajoutée pendant la préparation, au sujet de Paul Martin');

        $this->exports->build((int) $this->exportRow($request->id)['id'], self::now());

        $this->assertSame('ready', $this->exportRow($request->id)['status'], 'A change since the review does not fail the copy.');
        $path = $this->exports->download($request->id, $this->superadmin, self::now());
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path));
        $zip->setPassword($password);
        $json = (string) $zip->getFromName('donnees.json');
        $zip->close();
        unlink($path);
        $this->assertStringContainsString('Allergique aux arachides', $json);
        $this->assertStringNotContainsString('Ajoutée pendant la préparation', $json, 'Nothing unreviewed is sent.');
        $this->assertStringNotContainsString('Paul Martin', $json);
    }

    public function testACopyWhoseStoredDataCannotBeReadFailsAndKeepsNothing(): void
    {
        $request = $this->filed('access', $this->member('DESK-1'));
        $this->prepare($request);
        $id = (int) $this->exportRow($request->id)['id'];
        $this->pdo->prepare('UPDATE privacy_exports SET copy_encrypted = ? WHERE id = ?')
            ->execute([$this->encryption->encrypt('{"modules": "autre chose"}', 'privacy_exports.copy'), $id]);

        $this->exports->build($id, self::now());

        $row = $this->exportRow($request->id);
        $this->assertSame('failed', $row['status']);
        $this->assertSame('error', $row['failure']);
        $this->assertNull($row['password_encrypted']);
        $this->assertNull($row['copy_encrypted']);
        $this->assertSame([], $this->filesLeft());
        $failed = $this->journal('privacy_export_failed');
        $this->assertSame('error', $failed['level']);
        $this->assertSame(\UnexpectedValueException::class, $failed['context']['error_class']);
    }

    public function testAHostThatCannotEncryptIsRefusedBeforeAnythingIsKept(): void
    {
        $request = $this->filed('access', $this->member('DESK-1'));
        $service = new PrivacyExportService(
            $this->pdo,
            $this->answerContext->privacy(),
            new PrivacyRequestRepository($this->pdo, $this->encryption),
            new PrivacyExportRepository($this->pdo, $this->encryption),
            new PrivacyExportArchive($this->storage, $this->encryption, static fn (): bool => false),
            new PrivacyRequestSubjects(new PrivacySubjectResolver(new PrivacySubjectRepository($this->pdo, $this->encryption))),
            $this->answerContext->journal,
            SchedulerService::forPdo($this->pdo),
            'Unité'
        );

        try {
            $service->prepare($request->id, $this->fingerprint($request), [], $this->superadmin, self::now());
            self::fail('A copy was queued on a host that cannot encrypt it.');
        } catch (PrivacyExportException $e) {
            $this->assertStringContainsString('jamais produite sans chiffrement', $e->getMessage());
        }

        $this->assertSame(0, $this->countWhere('privacy_exports', '1 = 1'));
    }

    public function testASecondPreparationWhileOneIsUnderWayOrLockedIsRefused(): void
    {
        $request = $this->filed('access', $this->member('DESK-1'));
        $this->prepare($request);

        try {
            $this->prepare($request);
            self::fail('Two copies under way for one request.');
        } catch (PrivacyExportException $e) {
            $this->assertStringContainsString('déjà en préparation', $e->getMessage());
        }

        $this->exports->discard($request->id, $this->superadmin);
        $other = $this->secondConnection();
        $this->assertTrue(AdvisoryLock::acquire($other, 'privacy_export:' . $request->id));
        try {
            $this->prepare($request);
            self::fail('A preparation went through while another held the lock.');
        } catch (PrivacyExportException $e) {
            $this->assertStringContainsString('Une autre préparation', $e->getMessage());
        } finally {
            AdvisoryLock::release($other, 'privacy_export:' . $request->id);
        }
        $this->assertSame(0, $this->countWhere('privacy_exports', '1 = 1'));
    }

    public function testClosingTheRequestDeletesItsCopyAndItsArchive(): void
    {
        $request = $this->builtCopy();
        $this->assertCount(1, $this->filesLeft());

        $this->requests->update($request->id, $request->revision, [
            'type' => 'access',
            'status' => 'completed',
            'received_on' => $request->receivedOn->format('Y-m-d'),
            'extension_notified_on' => '',
            'requester' => '',
            'details' => '',
        ], self::now());

        $this->assertSame(0, $this->countWhere('privacy_exports', '1 = 1'));
        $this->assertSame([], $this->filesLeft());
    }

    public function testThePurgeDeletesAnExpiredCopyAndAFileNoCopyNames(): void
    {
        $request = $this->builtCopy();
        $this->pdo->prepare('UPDATE privacy_exports SET expires_at = ? WHERE request_id = ?')
            ->execute([self::now()->modify('-1 minute')->format('Y-m-d H:i:s'), $request->id]);
        $stray = $this->storage . '/' . PrivacyExportArchive::DIRECTORY . '/' . str_repeat('a', 32) . '.zip';
        file_put_contents($stray, 'x');
        touch($stray, time() - PrivacyExportArchive::SWEEP_AFTER_SECONDS - 5);

        (new PurgePrivacyExportsHandler())->handle([], $this->answerContext);

        $this->assertSame(0, $this->countWhere('privacy_exports', '1 = 1'));
        $this->assertSame([], $this->filesLeft());
        // by key: MySQL 8 hands a JSON column back in its own key order
        $context = $this->journal('privacy_exports_purged')['context'];
        ksort($context);
        $this->assertSame(['deleted' => 1, 'files' => 1], $context);
        $this->assertSame(1, $this->countWhere('scheduled_actions', "task_key = 'privacy_export_purge' AND status = 'pending'"), 'Re-armed.');
    }

    public function testAParentsCopyHoldsNoneOfTheirChildsRecords(): void
    {
        $parent = $this->account('parent@example.org');
        $child = $this->member('DESK-9', 'Dupont', 'Zoé');
        $this->pdo->prepare('UPDATE member_years SET email_encrypted = ?, email_blind_index = ? WHERE member_id = ?')->execute([
            $this->encryption->encrypt('parent@example.org', 'member_years.email'),
            $this->encryption->blindIndex('parent@example.org', 'email'),
            $child,
        ]);
        $this->note($child, 'Note sur Zoé');
        $request = $this->filedFor('access', ['subject_kind' => 'account', 'subject_email' => 'parent@example.org']);
        $this->assertSame($parent, $request->subjectUserAccountId);

        $report = $this->exports->report($request);

        $this->assertNotNull($report);
        $everything = (string) json_encode($report->modules, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('Zoé', $everything);
        $this->assertStringNotContainsString('DESK-9', $everything);
        $this->assertStringNotContainsString('Note sur Zoé', $everything);
    }

    public function testACopyIsNotPreparedForAnotherTypeOfRequestOrAClosedOne(): void
    {
        $request = $this->filed('erasure', $this->member('DESK-1'));

        $this->expectException(PrivacyExportException::class);
        $this->expectExceptionMessage('ne se prépare que pour une demande d\'accès ou de portabilité');
        $this->exports->prepare($request->id, str_repeat('0', 64), [], $this->superadmin, self::now());
    }

    // ── The erasure ───────────────────────────────────────────────────

    public function testTheConfirmedPreviewIsErasedAndRecordedOnTheRequestInTheSameTransaction(): void
    {
        $lea = $this->member('DESK-1');
        $this->note($lea, self::NOTE);
        $request = $this->filed('erasure', $lea);
        $preview = $this->erasure->preview($request, self::now());
        $this->assertNotNull($preview);
        $this->assertTrue($preview->activeMember, 'In a scout year not yet ended: the page warns the next import recreates her.');
        $this->assertGreaterThan(0, $preview->deleted);

        $outcome = $this->erasure->execute(
            $request->id,
            $request->revision,
            $preview->token,
            PrivacyRequestErasureService::expectedConfirmation($preview),
            '1',
            $this->superadmin,
            self::now()
        );

        $this->assertSame($preview->deleted, $outcome->deleted());
        $this->assertSame(0, $this->countWhere('members', 'id = ?', [$lea]));
        $after = $this->requests->request($request->id);
        $this->assertNotNull($after, 'The request stays: it proves the answer.');
        $this->assertSame($request->revision + 1, $after->revision);
        $this->assertTrue($after->isOpen(), 'The status is left to the superadmin.');
        $notes = $this->requests->notes($request->id);
        $this->assertCount(1, $notes);
        $this->assertStringContainsString('Effacement exécuté', $notes[0]->text);
        $done = $this->journal('privacy_erasure_done');
        $this->assertSame('request', $done['context']['origin']);
        $this->assertSame($request->id, $done['context']['request_id']);
        $this->assertSame($this->superadmin, $done['user']);
        $this->assertStringNotContainsString('Dupont', json_encode($done, JSON_UNESCAPED_UNICODE) ?: '');
    }

    public function testTheSameConfirmationTwiceInARowIsRefusedTheSecondTime(): void
    {
        $lea = $this->member('DESK-1');
        $other = $this->member('DESK-2', 'Martin', 'Tom');
        $request = $this->filed('erasure', $lea);
        $preview = $this->erasure->preview($request, self::now());
        $this->assertNotNull($preview);
        $confirm = fn () => $this->erasure->execute(
            $request->id,
            $request->revision,
            $preview->token,
            PrivacyRequestErasureService::expectedConfirmation($preview),
            '1',
            $this->superadmin,
            self::now()
        );
        $confirm();

        try {
            $confirm();
            self::fail('The same confirmation ran twice.');
        } catch (PrivacyRequestErasureException $e) {
            $this->assertTrue($e->stale);
        }

        $this->assertCount(1, $this->requests->notes($request->id));
        $this->assertSame(1, $this->countWhere('members', 'id = ?', [$other]));
    }

    public function testAPreviewThatNoLongerMatchesIsRefusedAndNothingIsErased(): void
    {
        $lea = $this->member('DESK-1');
        $request = $this->filed('erasure', $lea);
        $preview = $this->erasure->preview($request, self::now());
        $this->assertNotNull($preview);
        $this->note($lea, 'Écrite après l\'aperçu');

        try {
            $this->erasure->execute($request->id, $request->revision, $preview->token, PrivacyRequestErasureService::expectedConfirmation($preview), '1', $this->superadmin, self::now());
            self::fail('An erasure ran on a preview nobody saw.');
        } catch (PrivacyRequestErasureException $e) {
            $this->assertTrue($e->stale);
        }

        $this->assertSame(1, $this->countWhere('members', 'id = ?', [$lea]));
        $this->assertSame([], $this->requests->notes($request->id));
    }

    public function testAMissingOrWrongConfirmationErasesNothing(): void
    {
        $lea = $this->member('DESK-1');
        $request = $this->filed('erasure', $lea);
        $preview = $this->erasure->preview($request, self::now());
        $this->assertNotNull($preview);

        foreach ([['EFFACER', '1'], [PrivacyRequestErasureService::expectedConfirmation($preview), ''], ['effacer ' . $preview->deleted, '1']] as [$typed, $ticked]) {
            try {
                $this->erasure->execute($request->id, $request->revision, $preview->token, $typed, $ticked, $this->superadmin, self::now());
                self::fail("Erased with « {$typed} » and the box « {$ticked} ».");
            } catch (PrivacyRequestErasureException $e) {
                $this->assertFalse($e->stale);
                $this->assertStringContainsString('tapez exactement', $e->getMessage());
            }
        }
        $this->assertSame(1, $this->countWhere('members', 'id = ?', [$lea]));
    }

    public function testAConcurrentConfirmationStandsDown(): void
    {
        $lea = $this->member('DESK-1');
        $request = $this->filed('erasure', $lea);
        $preview = $this->erasure->preview($request, self::now());
        $this->assertNotNull($preview);
        $other = $this->secondConnection();
        $this->assertTrue(AdvisoryLock::acquire($other, 'privacy_request_erasure:' . $request->id));

        try {
            $this->erasure->execute($request->id, $request->revision, $preview->token, PrivacyRequestErasureService::expectedConfirmation($preview), '1', $this->superadmin, self::now());
            self::fail('Two erasures of one request ran at once.');
        } catch (PrivacyRequestErasureException $e) {
            $this->assertStringContainsString('déjà en cours', $e->getMessage());
        } finally {
            AdvisoryLock::release($other, 'privacy_request_erasure:' . $request->id);
        }

        $this->assertSame(1, $this->countWhere('members', 'id = ?', [$lea]));
    }

    public function testARequestChangedUnderTheEnginesLockIsRefused(): void
    {
        $lea = $this->member('DESK-1');
        $request = $this->filed('erasure', $lea);
        $preview = $this->erasure->preview($request, self::now());
        $this->assertNotNull($preview);
        // Closed between the page and the confirmation.
        $this->requests->update($request->id, $request->revision, [
            'type' => 'erasure', 'status' => 'refused', 'received_on' => $request->receivedOn->format('Y-m-d'),
            'extension_notified_on' => '', 'requester' => '', 'details' => '',
        ], self::now());

        $this->expectException(PrivacyRequestErasureException::class);
        try {
            $this->erasure->execute($request->id, $request->revision, $preview->token, PrivacyRequestErasureService::expectedConfirmation($preview), '1', $this->superadmin, self::now());
        } finally {
            $this->assertSame(1, $this->countWhere('members', 'id = ?', [$lea]));
        }
    }

    public function testAnAccountOpenedForTheAddressDuringTheConfirmationIsRefused(): void
    {
        $address = 'personne@example.org';
        $request = $this->filedFor('erasure', ['subject_kind' => 'email', 'subject_email' => $address]);
        $preview = $this->erasure->preview($request, self::now());
        $this->assertNotNull($preview);
        $this->assertSame([], $this->idsOfAccount($address));

        // The account is opened from another connection at the last moment
        // it can be: after the confirmation resolved the person, once the
        // engine's transaction has begun and before it reads them again.
        $other = $this->secondConnection();
        $encryption = $this->encryption;
        $lookups = 0;
        $subjects = new class ($this->pdo, $this->encryption, static function () use (&$lookups, $other, $encryption, $address): void {
            if (++$lookups === 2) {
                $other->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)')->execute([
                    $encryption->encrypt($address, 'user_accounts.email'),
                    $encryption->blindIndex($address, 'email'),
                ]);
            }
        }) extends PrivacySubjectRepository {
            public function __construct(\PDO $pdo, EncryptionService $encryption, private readonly \Closure $before)
            {
                parent::__construct($pdo, $encryption);
            }

            public function accountIdsForEmail(string $normalizedEmail): array
            {
                ($this->before)();

                return parent::accountIdsForEmail($normalizedEmail);
            }
        };
        $erasure = new PrivacyRequestErasureService(
            $this->pdo,
            $this->answerContext->privacy(),
            new PrivacyRequestRepository($this->pdo, $this->encryption),
            new PrivacyRequestSubjects(new PrivacySubjectResolver($subjects))
        );

        try {
            $erasure->execute($request->id, $request->revision, $preview->token, PrivacyRequestErasureService::expectedConfirmation($preview), '1', $this->superadmin, self::now());
            self::fail('An erasure ran on a person the preview did not show.');
        } catch (PrivacyRequestErasureException $e) {
            $this->assertTrue($e->stale);
        }

        $this->assertSame(2, $lookups, 'The person is resolved again inside the transaction.');
        $this->assertCount(1, $this->idsOfAccount($address));
        $this->assertSame([], $this->requests->notes($request->id));
        $this->assertSame($request->revision, $this->requests->request($request->id)?->revision);
    }

    // ── Helpers ───────────────────────────────────────────────────────

    /** The copy service, on a journal that refuses the lines of type $failing. */
    private function exportsJournaling(string $failing): PrivacyExportService
    {
        $journal = new JournalService(new class ($this->pdo, $failing) extends JournalRepository {
            public function __construct(\PDO $pdo, private readonly string $failing)
            {
                parent::__construct($pdo);
            }

            public function insert(
                string $category,
                string $type,
                string $level,
                string $description,
                ?string $contextJson,
                ?int $userId,
                ?string $ipAddress = null
            ): void {
                if ($type === $this->failing) {
                    throw new \RuntimeException('journal down');
                }
                parent::insert($category, $type, $level, $description, $contextJson, $userId, $ipAddress);
            }
        });

        return PrivacyExportService::fromContext(new TaskContext(
            Connection::withPdo($this->pdo),
            $this->encryption,
            $this->createStub(MailService::class),
            $journal,
            new SettingService(new SettingRepository($this->pdo)),
            new UserAccountRepository($this->pdo, $this->encryption),
            $this->storage,
            privacySource: new class () implements ModulePrivacySource {
                public function modulePrivacyEntries(): array
                {
                    return [];
                }
            }
        ));
    }

    /** @return list<int> */
    private function idsOfAccount(string $address): array
    {
        return (new PrivacySubjectRepository($this->pdo, $this->encryption))->accountIdsForEmail($address);
    }

    private function filed(string $type, int $memberId): PrivacyRequest
    {
        return $this->filedFor($type, ['subject_kind' => 'member', 'subject_member_id' => (string) $memberId]);
    }

    /** @param array<string, string> $subject */
    private function filedFor(string $type, array $subject): PrivacyRequest
    {
        $change = $this->requests->create($subject + [
            'type' => $type,
            'subject_member_id' => '',
            'subject_email' => '',
            'requester' => '',
            'details' => '',
            'received_on' => self::now()->format('Y-m-d'),
            'extension_notified_on' => '',
        ], self::now());

        return $this->requests->request($change->requestId) ?? throw new \LogicException('Not filed.');
    }

    private function fingerprint(PrivacyRequest $request): string
    {
        $report = $this->exports->report($request);
        $this->assertNotNull($report);

        return PersonalDataFingerprint::of($request->id, $report);
    }

    /** @param array<string, mixed> $form */
    private function prepare(PrivacyRequest $request, array $form = []): string
    {
        return $this->exports->prepare(
            $request->id,
            $this->fingerprint($request),
            $form + [PrivacyExportReview::COMPLETE_FIELD => '1'],
            $this->superadmin,
            self::now()
        );
    }

    private function builtCopy(): PrivacyRequest
    {
        if (!PrivacyExportArchive::probe()) {
            self::markTestSkipped('This host\'s libzip cannot encrypt.');
        }
        $request = $this->filed('access', $this->member('DESK-1'));
        $this->prepare($request);
        $this->exports->build((int) $this->exportRow($request->id)['id'], self::now());
        $this->assertSame('ready', $this->exportRow($request->id)['status']);

        return $this->requests->request($request->id) ?? throw new \LogicException('Gone.');
    }

    /** @return array<string, mixed> */
    private function exportRow(int $requestId): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM privacy_exports WHERE request_id = ?');
        $statement->execute([$requestId]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row);

        return $row;
    }

    /** @return list<string> */
    private function filesLeft(): array
    {
        $directory = $this->storage . '/' . PrivacyExportArchive::DIRECTORY;

        return is_dir($directory) ? array_values(array_diff((array) scandir($directory), ['.', '..'])) : [];
    }

    private function note(int $memberId, string $body): void
    {
        $this->pdo->prepare('INSERT INTO member_notes (member_id, body) VALUES (?, ?)')
            ->execute([$memberId, $this->encryption->encrypt($body, 'member_notes.body')]);
    }

    /** @return array{level: string, context: array<string, mixed>, user: int|null} the latest line of $type */
    private function journal(string $type): array
    {
        $statement = $this->pdo->prepare(
            "SELECT level, context, user_account_id FROM event_log WHERE category = 'core' AND event_type = ? ORDER BY id DESC LIMIT 1"
        );
        $statement->execute([$type]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row, "No journal line {$type}.");
        $context = json_decode((string) $row['context'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($context);

        return [
            'level' => (string) $row['level'],
            'context' => $context,
            'user' => $row['user_account_id'] === null ? null : (int) $row['user_account_id'],
        ];
    }

    private function secondConnection(): \PDO
    {
        $database = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();

        return self::productionEngineConnection($database)->getPdo();
    }

    private static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable();
    }
}
