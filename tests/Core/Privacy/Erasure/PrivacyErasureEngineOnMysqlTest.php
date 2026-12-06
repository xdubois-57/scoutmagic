<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy\Erasure;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Privacy\Erasure\ErasedFileDeleter;
use Core\Privacy\Erasure\ErasureLog;
use Core\Privacy\Erasure\ErasureRefusedException;
use Core\Privacy\ErasureContext;
use Core\Privacy\ErasureOrigin;
use Core\Privacy\ModulePrivacyEntry;
use Core\Privacy\ModulePrivacySource;
use Core\Privacy\PrivacySubject;
use Core\Scheduler\TaskContext;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\Attributes\Group;
use Tests\Core\Privacy\Fixtures\FailingEraserDataProvider;
use Tests\Core\Privacy\Fixtures\ScribeDataProvider;
use Tests\Core\Privacy\Fixtures\ThrowingDataProvider;
use Tests\Support\Privacy\ModulePrivacyTestCase;

require_once dirname(__DIR__) . '/Fixtures/ErasureEngineDataProviders.php';
require_once dirname(__DIR__) . '/Fixtures/MisbehavingDataProviders.php';

/**
 * The erasure engine of the RGPD chantier (IT-04,
 * Core\Privacy\PrivacyOrchestrator::erase()) on the production engine:
 * all or nothing, the core last, the list and the statistics written in
 * the same transaction, the files only after it — and a file that will not
 * go is noted and tried again.
 */
#[Group('database')]
final class PrivacyErasureEngineOnMysqlTest extends ModulePrivacyTestCase
{
    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir() . '/privacy-engine-' . bin2hex(random_bytes(6));
        mkdir($this->storage . '/members', 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->storage));
    }

    public function testAMemberIsErasedEverywhereWithTheListTheStatisticsAndTheJournal(): void
    {
        $lea = $this->member('DESK-1');
        $this->note($lea);
        $path = 'members/photo-lea.jpg';
        file_put_contents($this->storage . '/' . $path, 'x');
        $this->pdo->prepare('INSERT INTO member_photos (member_id, scout_year_id, file_id) VALUES (?, ?, ?)')
            ->execute([$lea, $this->yearId, $this->file($path, $lea)]);
        $context = $this->contextWith([ScribeDataProvider::class => 'a_scribe']);

        $outcome = $context->privacy()->erase(new PrivacySubject([$lea]), self::retention());

        $this->assertSame(0, $this->countWhere('members', 'id = ?', [$lea]));
        $this->assertSame(0, $this->countWhere('member_notes', 'member_id = ?', [$lea]));
        $this->assertSame(1, $outcome->modules['a_scribe']['deleted']);
        $this->assertSame(
            ['a_scribe', 'core'],
            array_keys($outcome->modules),
            'The modules first, the core last — although the registry lists the core first.'
        );
        $this->assertFileDoesNotExist($this->storage . '/' . $path, 'The file goes once the rows are gone.');
        $this->assertSame(0, $outcome->filesPending);
        $this->assertSame(1, $this->countWhere('privacy_erasures', "subject_kind = 'member' AND subject_id = ? AND origin = 'retention'", [$lea]));
        $this->assertSame(1, $this->countWhere('privacy_statistics', "measure = 'headcount' AND settled = 0"));
        $done = $this->journal('privacy_erasure_done');
        $this->assertSame('security', $done['level']);
        $this->assertSame($lea, $done['context']['member_id']);
        $this->assertSame('retention', $done['context']['origin']);
        $this->assertStringNotContainsString('Dupont', json_encode($done, JSON_THROW_ON_ERROR));
    }

    /** Roadmap IT-04: a transaction that fails loses nothing. */
    public function testAModuleFailingWhileErasingRollsEverythingBack(): void
    {
        $lea = $this->member('DESK-1');
        $this->note($lea);
        $context = $this->contextWith([
            ScribeDataProvider::class => 'a_scribe',
            FailingEraserDataProvider::class => 'z_failing',
        ]);

        try {
            $context->privacy()->erase(new PrivacySubject([$lea]), self::retention());
            $this->fail('The erasure must be refused.');
        } catch (ErasureRefusedException $e) {
            $this->assertSame(ErasureRefusedException::PROVIDER_FAILED, $e->reason);
        }

        $this->assertSame(1, $this->countWhere('members', 'id = ?', [$lea]));
        $this->assertSame(1, $this->countWhere('member_notes', 'member_id = ?', [$lea]), 'The first module\'s delete is rolled back.');
        $this->assertSame(0, $this->countWhere('privacy_erasures', '1 = 1'));
        $this->assertSame(0, $this->countWhere('privacy_statistics', '1 = 1'));
        $failed = $this->journal('privacy_erasure_failed');
        $this->assertSame('error', $failed['level']);
        $this->assertSame('z_failing', $failed['context']['module_id']);
        $this->assertSame(\RuntimeException::class, $failed['context']['error_class']);
        $this->assertStringNotContainsString('Lilas', json_encode($failed, JSON_THROW_ON_ERROR), 'Never the exception\'s message.');
    }

    public function testAnIncompletePreviewIsRefusedBeforeAnythingIsWritten(): void
    {
        $lea = $this->member('DESK-1');
        $context = $this->contextWith([ThrowingDataProvider::class => 'broken']);

        try {
            $context->privacy()->erase(new PrivacySubject([$lea]), self::retention());
            $this->fail('An incomplete preview must be refused.');
        } catch (ErasureRefusedException $e) {
            $this->assertSame(ErasureRefusedException::INCOMPLETE, $e->reason);
        }

        $this->assertSame(1, $this->countWhere('members', 'id = ?', [$lea]));
        $this->assertSame('broken', $this->journal('privacy_erasure_failed')['context']['module_id']);
    }

    public function testAPreviewThatChangedSinceItWasApprovedIsRefused(): void
    {
        $lea = $this->member('DESK-1');
        $context = $this->contextWith([ScribeDataProvider::class => 'a_scribe']);
        $subject = new PrivacySubject([$lea]);
        $approved = $context->privacy()->erasurePreview($subject, self::retention());
        $this->note($lea);

        try {
            $context->privacy()->erase($subject, self::retention(), $approved);
            $this->fail('A note written since the preview is not what was approved.');
        } catch (ErasureRefusedException $e) {
            $this->assertSame(ErasureRefusedException::PREVIEW_CHANGED, $e->reason);
        }
        $this->assertSame(1, $this->countWhere('members', 'id = ?', [$lea]));

        $context->privacy()->erase($subject, self::retention(), $context->privacy()->erasurePreview($subject, self::retention()));
        $this->assertSame(0, $this->countWhere('members', 'id = ?', [$lea]));
    }

    /** Roadmap IT-04: a file that cannot be deleted is noted, journaled, and retried. */
    public function testAFileThatCannotBeDeletedIsNotedAndRetried(): void
    {
        $lea = $this->member('DESK-1');
        $path = 'members/stuck.jpg';
        // A directory where the file should be: unlink() refuses it.
        mkdir($this->storage . '/' . $path);
        $this->pdo->prepare('INSERT INTO member_photos (member_id, scout_year_id, file_id) VALUES (?, ?, ?)')
            ->execute([$lea, $this->yearId, $this->file($path, $lea)]);
        $context = $this->contextWith([]);

        $outcome = $context->privacy()->erase(new PrivacySubject([$lea]), self::retention());

        $this->assertSame(0, $this->countWhere('members', 'id = ?', [$lea]), 'The rows are gone all the same.');
        $this->assertSame(1, $outcome->filesPending);
        $this->assertSame(1, $this->countWhere('privacy_pending_file_deletions', 'relative_path = ?', [$path]));
        $this->assertSame('warning', $this->journal('privacy_erasure_files_pending')['level']);

        $files = new ErasedFileDeleter($this->pdo, $this->storage);
        $this->assertSame(['deleted' => 0, 'failed' => 1], $files->retryPending(new \DateTimeImmutable()));
        $this->assertSame(1, $this->countWhere('privacy_pending_file_deletions', 'attempts = 2'));

        rmdir($this->storage . '/' . $path);
        file_put_contents($this->storage . '/' . $path, 'x');
        $this->assertSame(['deleted' => 1, 'failed' => 0], $files->retryPending(new \DateTimeImmutable()));
        $this->assertFileDoesNotExist($this->storage . '/' . $path);
        $this->assertSame(0, $files->pendingCount());
    }

    /** D7: a record a restore brought back is found again; an id reused by somebody else is not. */
    public function testTheErasureListFindsARestoredRecordAndNotAnIdReusedBySomebodyElse(): void
    {
        $lea = $this->member('DESK-1');
        $created = (string) $this->pdo->query("SELECT created_at FROM members WHERE id = {$lea}")->fetchColumn();
        $this->contextWith([])->privacy()->erase(new PrivacySubject([$lea]), self::retention());
        $log = new ErasureLog($this->pdo);
        $this->assertSame(['member' => [], 'user_account' => []], $log->stillPresent());

        $this->pdo->prepare("INSERT INTO members (id, desk_id, created_at) VALUES (?, 'DESK-1', ?)")->execute([$lea, $created]);
        $this->assertSame([$lea], $log->stillPresent()['member'], 'The restored record is found.');

        $this->pdo->prepare('UPDATE members SET created_at = ? WHERE id = ?')->execute(['2031-01-01 00:00:00', $lea]);
        $this->assertSame([], $log->stillPresent()['member'], 'Another person under the same id is left alone.');
    }

    private static function retention(): ErasureContext
    {
        return new ErasureContext(ErasureOrigin::Retention, new \DateTimeImmutable('2034-09-02 03:00:00'));
    }

    private function note(int $memberId): void
    {
        $this->pdo->prepare('INSERT INTO member_notes (member_id, body) VALUES (?, ?)')
            ->execute([$memberId, $this->encryption->encrypt('Allergie', 'member_notes.body')]);
    }

    /**
     * A context like the composition roots build, its modules being the
     * fixtures given.
     *
     * @param array<class-string, string> $providers class => module id
     */
    private function contextWith(array $providers): TaskContext
    {
        $entries = [];
        foreach ($providers as $class => $moduleId) {
            $entries[] = new ModulePrivacyEntry($moduleId, ucfirst($moduleId), true, null, $class);
        }
        $source = new class ($entries) implements ModulePrivacySource {
            /** @param list<ModulePrivacyEntry> $entries */
            public function __construct(private readonly array $entries)
            {
            }

            public function modulePrivacyEntries(): array
            {
                return $this->entries;
            }
        };

        return new TaskContext(
            Connection::withPdo($this->pdo),
            $this->encryption,
            $this->createStub(MailService::class),
            new JournalService(new JournalRepository($this->pdo)),
            new SettingService(new SettingRepository($this->pdo)),
            new UserAccountRepository($this->pdo, $this->encryption),
            $this->storage,
            privacySource: $source
        );
    }

    /** @return array{level: string, context: array<string, mixed>} the latest line of $type */
    private function journal(string $type): array
    {
        $statement = $this->pdo->prepare(
            "SELECT level, context FROM event_log WHERE category = 'core' AND event_type = ? ORDER BY id DESC LIMIT 1"
        );
        $statement->execute([$type]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row, "No journal line {$type}.");
        $context = json_decode((string) $row['context'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($context);

        return ['level' => (string) $row['level'], 'context' => $context];
    }
}
