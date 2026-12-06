<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Storage\Location\Protection\Task;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Scheduler\TaskContext;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use Core\Storage\Location\Config\LocalLocationConfig;
use Core\Storage\Location\Protection\StorageProtection;
use Core\Storage\Location\Protection\StorageProtectionRepository;
use Core\Storage\Location\Protection\Task\RunStorageProtectionsHandler;
use Core\Storage\Location\StorageLocationRepository;
use Core\Storage\Location\StorageLocationType;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * The nightly chain: what it works, what it writes down, and how it
 * re-arms.
 *
 * A scheduled task that copies and deletes on its own must not arrive with
 * no test at all — `Tests\Architecture\ScheduledTasksAreTestedTest` says so
 * for modules, and a core handler that purges files is no different.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class RunStorageProtectionsHandlerTest extends TestCase
{
    private \PDO $pdo;
    private string $storagePath;
    private TaskContext $context;
    private StorageLocationRepository $locations;
    private StorageProtectionRepository $protections;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        $this->storagePath = sys_get_temp_dir() . '/protection_handler_' . uniqid();
        mkdir($this->storagePath, 0755, true);

        $this->locations = new StorageLocationRepository($this->pdo, $encryption);
        $this->protections = new StorageProtectionRepository($this->pdo);

        $this->context = new TaskContext(
            Connection::withPdo($this->pdo),
            $encryption,
            $this->createStub(MailService::class),
            new JournalService(new JournalRepository($this->pdo)),
            new SettingService(new SettingRepository($this->pdo)),
            new UserAccountRepository($this->pdo, $encryption),
            $this->storagePath
        );
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->storagePath);
    }

    private function declareLocal(string $label, string $path): int
    {
        return $this->locations->create(
            StorageLocationType::Local,
            $label,
            new LocalLocationConfig($path),
            null
        );
    }

    private function chainRows(): array
    {
        return $this->pdo->query(
            "SELECT * FROM scheduled_actions WHERE task_key = '" . RunStorageProtectionsHandler::TASK_KEY . "'"
        )->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function testARelationThatIsDueIsWorkedAndItsPassRecordedAsCompleted(): void
    {
        $source = $this->declareLocal('Galerie', 'gallery');
        $destination = $this->declareLocal('NAS', 'nas');
        mkdir($this->storagePath . '/gallery/12', 0755, true);
        file_put_contents($this->storagePath . '/gallery/12/a.jpg', 'aaa');
        $this->protections->save($source, $destination, 30, 24, true);

        (new RunStorageProtectionsHandler())->handle([], $this->context);

        $this->assertFileExists($this->storagePath . '/nas/12/a.jpg', 'the file was not carried to the copy');
        $protection = $this->protections->findBySourceId($source);
        $this->assertNotNull($protection);
        $this->assertNotNull($protection->lastCompletedPassAt);
        $this->assertFalse($protection->isPassInProgress());
    }

    /**
     * **Counts, never keys.** A journal entry is carried by a support
     * package that leaves the installation, and an object key is a path —
     * which on a local location is a path somebody chose and may carry a
     * person's name.
     */
    public function testTheJournalSaysHowMuchMovedAndNamesNoFile(): void
    {
        $source = $this->declareLocal('Galerie', 'gallery');
        $destination = $this->declareLocal('NAS', 'nas');
        mkdir($this->storagePath . '/gallery/12', 0755, true);
        file_put_contents($this->storagePath . '/gallery/12/marie-dupont.jpg', 'aaa');
        $this->protections->save($source, $destination, 30, 24, true);

        (new RunStorageProtectionsHandler())->handle([], $this->context);

        $rows = $this->pdo->query('SELECT * FROM event_log')->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertNotSame([], $rows);
        $entry = (string) $rows[0]['description'];
        $this->assertStringContainsString('1 fichier(s) copié(s)', $entry);
        $this->assertStringNotContainsString('marie-dupont', $entry, 'a file name reached the journal');
    }

    /** A relation whose cadence has not elapsed is left alone. */
    public function testARelationThatIsNotDueIsSkipped(): void
    {
        $source = $this->declareLocal('Galerie', 'gallery');
        $destination = $this->declareLocal('NAS', 'nas');
        mkdir($this->storagePath . '/gallery/12', 0755, true);
        file_put_contents($this->storagePath . '/gallery/12/a.jpg', 'aaa');
        $id = $this->protections->save($source, $destination, 30, 24, true);
        $this->protections->recordPassCompleted($id);

        (new RunStorageProtectionsHandler())->handle([], $this->context);

        $this->assertFileDoesNotExist($this->storagePath . '/nas/12/a.jpg');
    }

    /** A disabled relation is never worked, however overdue it looks. */
    public function testADisabledRelationIsNeverWorked(): void
    {
        $source = $this->declareLocal('Galerie', 'gallery');
        $destination = $this->declareLocal('NAS', 'nas');
        mkdir($this->storagePath . '/gallery/12', 0755, true);
        file_put_contents($this->storagePath . '/gallery/12/a.jpg', 'aaa');
        $this->protections->save($source, $destination, 30, 24, false);

        (new RunStorageProtectionsHandler())->handle([], $this->context);

        $this->assertFileDoesNotExist($this->storagePath . '/nas/12/a.jpg');
    }

    /**
     * **The chain keeps ticking with nothing declared.** Arming it only
     * when a protection exists would mean it never starts on the request
     * that declares the first one.
     */
    public function testTheChainReArmsEvenWithNoProtectionDeclaredAtAll(): void
    {
        (new RunStorageProtectionsHandler())->handle([], $this->context);

        $this->assertCount(1, $this->chainRows(), 'exactly one chain, never a second row per run');
    }

    /** Two runs leave one chain, not two — `rearmAfter()` is the guarded twin. */
    public function testTwoRunsLeaveOneChainRatherThanTwo(): void
    {
        $handler = new RunStorageProtectionsHandler();
        $handler->handle([], $this->context);
        $handler->handle([], $this->context);

        $this->assertCount(1, $this->chainRows());
    }

    /**
     * A pass that threw clears the working state, and D15 is why: a run
     * that died mid-listing holds a cursor into a listing it can no
     * longer trust, and resuming from it would carry that blindness into
     * the next run.
     */
    public function testAPassThatThrewClearsTheWorkingStateAndJournalsIt(): void
    {
        $source = $this->declareLocal('Galerie', 'gallery');
        $destination = $this->declareLocal('NAS', 'nas');
        $id = $this->protections->save($source, $destination, 30, 24, true);
        $this->protections->recordPassProgress(
            $id,
            StorageProtection::PHASE_INVENTORY,
            'page-2',
            '12/a.jpg',
            17,
            '2026-09-01 02:00:00'
        );

        $throwing = new class (
            new \Core\Storage\Location\Protection\StorageInventoryStore(),
            new \Core\Storage\Location\Protection\ProtectedCopier()
        ) extends \Core\Storage\Location\Protection\ProtectionPass {
            public function run(
                StorageProtection $protection,
                \Core\Storage\Location\Backend\StorageBackendInterface $source,
                \Core\Storage\Location\Backend\StorageBackendInterface $destination,
                string $sourceLabel,
                callable $hasTimeLeft
            ): \Core\Storage\Location\Protection\ProtectionPassResult {
                throw new \RuntimeException('la source a cessé de répondre');
            }
        };

        (new RunStorageProtectionsHandler($throwing))->handle([], $this->context);

        $protection = $this->protections->findBySourceId($source);
        $this->assertNotNull($protection);
        $this->assertFalse(
            $protection->isPassInProgress(),
            'a cursor into an untrustworthy listing must not survive the failure'
        );
        $this->assertNotNull($protection->lastError);

        $rows = $this->pdo->query("SELECT * FROM event_log WHERE event_type = 'storage_protection_failed'")
            ->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $rows);
    }

    /**
     * A pass that needs two runs must not conclude that its own first
     * run's files have disappeared from the source.
     *
     * **The seam is the stamp**, and it is only visible end to end. Run 1
     * writes its start into every entry it meets and, when it pauses,
     * hands that same string to the row. Run 2 reads the row back,
     * stamps its own entries with it, and the sweep then asks which
     * entries were NOT seen by this pass — exact string equality
     * ({@see \Core\Storage\Location\Protection\InventoryEntry::seenBy()}).
     * Persisting a moment computed at write time instead — a whole time
     * budget later than the one the entries carry — made run 1's files
     * unmatchable, so the sweep marked every one of them absent and
     * started the deletion countdown on files that were sitting in the
     * source all along.
     *
     * Neither half of this shows up on its own: the pass is right about
     * the stamp it used, the row is right about being written, and only
     * the round trip is wrong.
     */
    public function testAPassSpreadOverTwoRunsDoesNotConcludeItsOwnFilesVanished(): void
    {
        $source = $this->declareLocal('Galerie', 'gallery');
        $destination = $this->declareLocal('NAS', 'nas');
        mkdir($this->storagePath . '/gallery/12', 0755, true);
        foreach (['a', 'b', 'c', 'd'] as $name) {
            file_put_contents($this->storagePath . '/gallery/12/' . $name . '.jpg', 'photo-' . $name);
        }
        $this->protections->save($source, $destination, 30, 24, true);

        // The budget is keyed on what actually ARRIVED rather than on a
        // count of calls: the copier consumes the same budget, so a
        // call-counting closure stops at an unpredictable point.
        $copyPath = $this->storagePath . '/nas/12/';
        $stopAfterTwo = static function () use ($copyPath): bool {
            $arrived = 0;
            foreach (['a', 'b', 'c', 'd'] as $name) {
                if (is_file($copyPath . $name . '.jpg')) {
                    $arrived++;
                }
            }

            return $arrived < 2;
        };

        $budgeted = new class ($stopAfterTwo) extends \Core\Storage\Location\Protection\ProtectionPass {
            public function __construct(private readonly \Closure $budget)
            {
                parent::__construct(
                    new \Core\Storage\Location\Protection\StorageInventoryStore(),
                    new \Core\Storage\Location\Protection\ProtectedCopier()
                );
            }

            public function run(
                StorageProtection $protection,
                \Core\Storage\Location\Backend\StorageBackendInterface $source,
                \Core\Storage\Location\Backend\StorageBackendInterface $destination,
                string $sourceLabel,
                callable $hasTimeLeft
            ): \Core\Storage\Location\Protection\ProtectionPassResult {
                return parent::run($protection, $source, $destination, $sourceLabel, $this->budget);
            }
        };

        (new RunStorageProtectionsHandler($budgeted))->handle([], $this->context);

        $paused = $this->protections->findBySourceId($source);
        $this->assertNotNull($paused);
        $this->assertTrue($paused->isPassInProgress(), 'the first run was expected to stop on its budget');

        // The next tick, on the real pass and with time to finish.
        (new RunStorageProtectionsHandler())->handle([], $this->context);

        $completed = $this->protections->findBySourceId($source);
        $this->assertNotNull($completed);
        $this->assertNotNull($completed->lastCompletedPassAt);

        $inventory = (new \Core\Storage\Location\Protection\StorageInventoryStore())->load(
            new \Core\Storage\Location\Backend\LocalStorageBackend($this->storagePath . '/nas'),
            $source,
            'Galerie',
            $destination
        );

        $this->assertSame(4, $inventory->count(), 'every file of the source belongs to the copy');
        foreach (['a', 'b', 'c', 'd'] as $name) {
            $entry = $inventory->get('12/' . $name . '.jpg');
            $this->assertNotNull($entry, "12/{$name}.jpg is missing from the inventory");
            $this->assertNull(
                $entry->absentFromSourceSince,
                "12/{$name}.jpg is still in the source and must not be counting down to deletion"
            );
        }
    }

    /**
     * What an administrator reads in « last_error » is never the
     * exception's own words.
     *
     * A backend's \RuntimeException names a raw storage key; an
     * AwsException names a bucket, a host and sometimes a request id. This
     * column is written by a background task and rendered by a template
     * much later, so AGENTS.md's rule applies at the WRITE site — it uses
     * a `last_error` column as its own example of why.
     */
    public function testTheRecordedErrorIsAFrenchSentenceAndNotTheDriversWords(): void
    {
        $source = $this->declareLocal('Galerie', 'gallery');
        $destination = $this->declareLocal('NAS', 'nas');
        mkdir($this->storagePath . '/gallery', 0755, true);
        $this->protections->save($source, $destination, 30, 24, true);

        $throwing = new class extends \Core\Storage\Location\Protection\ProtectionPass {
            public function __construct()
            {
                parent::__construct(
                    new \Core\Storage\Location\Protection\StorageInventoryStore(),
                    new \Core\Storage\Location\Protection\ProtectedCopier()
                );
            }

            public function run(
                StorageProtection $protection,
                \Core\Storage\Location\Backend\StorageBackendInterface $source,
                \Core\Storage\Location\Backend\StorageBackendInterface $destination,
                string $sourceLabel,
                callable $hasTimeLeft
            ): \Core\Storage\Location\Protection\ProtectionPassResult {
                throw new \RuntimeException(
                    'S3 AccessDenied for bucket scoutmagic-prod at /var/www/storage/gallery/12/marie.jpg'
                );
            }
        };

        (new RunStorageProtectionsHandler($throwing))->handle([], $this->context);

        $protection = $this->protections->findBySourceId($source);
        $this->assertNotNull($protection);
        $this->assertNotNull($protection->lastError);
        $this->assertStringNotContainsString('scoutmagic-prod', $protection->lastError);
        $this->assertStringNotContainsString('/var/www', $protection->lastError);
        $this->assertStringNotContainsString('marie.jpg', $protection->lastError);
        $this->assertStringContainsString('copie de secours', $protection->lastError);
    }

    /**
     * **The line that closes a pass says what the WHOLE pass did** (issue
     * #1457). Each run of twenty seconds starts its counters at zero; the
     * journal used to carry the last run's, so a pass that had copied twelve
     * files in three runs said « 4 fichier(s) copié(s) ».
     */
    public function testThePassLineSumsEverySliceOfThePass(): void
    {
        $source = $this->declareLocal('Galerie', 'gallery');
        $destination = $this->declareLocal('NAS', 'nas');
        mkdir($this->storagePath . '/gallery/12', 0755, true);
        $names = ['a', 'b', 'c', 'd', 'e', 'f'];
        foreach ($names as $name) {
            file_put_contents($this->storagePath . '/gallery/12/' . $name . '.jpg', 'photo-' . $name);
        }
        $this->protections->save($source, $destination, 30, 24, true);

        // Two files per run, counted on what has actually ARRIVED.
        $copyPath = $this->storagePath . '/nas/12/';
        $budgeted = new class ($copyPath, $names) extends \Core\Storage\Location\Protection\ProtectionPass {
            public int $limit = 2;

            /** @param string[] $names */
            public function __construct(private readonly string $copyPath, private readonly array $names)
            {
                parent::__construct(
                    new \Core\Storage\Location\Protection\StorageInventoryStore(),
                    new \Core\Storage\Location\Protection\ProtectedCopier()
                );
            }

            public function run(
                StorageProtection $protection,
                \Core\Storage\Location\Backend\StorageBackendInterface $source,
                \Core\Storage\Location\Backend\StorageBackendInterface $destination,
                string $sourceLabel,
                callable $hasTimeLeft
            ): \Core\Storage\Location\Protection\ProtectionPassResult {
                return parent::run($protection, $source, $destination, $sourceLabel, function (): bool {
                    $arrived = 0;
                    foreach ($this->names as $name) {
                        if (is_file($this->copyPath . $name . '.jpg')) {
                            $arrived++;
                        }
                    }

                    return $arrived < $this->limit;
                });
            }
        };

        $handler = new RunStorageProtectionsHandler($budgeted);
        $runs = 0;
        do {
            $handler->handle([], $this->context);
            $runs++;
            $budgeted->limit += 2;
            $row = $this->protections->findBySourceId($source);
            $this->assertNotNull($row);
        } while ($row->isPassInProgress() && $runs < 10);

        $this->assertGreaterThan(1, $runs, 'the pass was expected to take several runs');
        $rows = $this->pdo->query("SELECT * FROM event_log WHERE event_type = 'storage_protection_pass'")
            ->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $rows, 'one line for the whole pass, not one per run');
        $this->assertSame('info', $rows[0]['level']);
        $this->assertStringContainsString('6 fichier(s) copié(s)', (string) $rows[0]['description']);

        $context = json_decode((string) $rows[0]['context'], true);
        $this->assertSame(6, $context['copied']);
        $this->assertSame(0, $context['failed']);
        $this->assertGreaterThanOrEqual(2, $context['slices']);

        $this->assertNull(
            $this->protections->findBySourceId($source)?->passTotals,
            'the running sum is working state and goes with the pass'
        );
    }

    /**
     * **A file that could not be copied makes the line a warning**, counts
     * its reason under a code — never its name — and leaves the figure on the
     * protection for the location's page.
     */
    public function testARefusedFileMakesThePassLineAWarningAndIsCountedByReason(): void
    {
        $source = $this->declareLocal('Galerie', 'gallery');
        $destination = $this->declareLocal('NAS', 'nas');
        mkdir($this->storagePath . '/gallery/12', 0755, true);
        file_put_contents($this->storagePath . '/gallery/12/marie-dupont.jpg', 'aaa');
        file_put_contents($this->storagePath . '/gallery/12/b.jpg', 'bbb');
        $this->protections->save($source, $destination, 30, 24, true);

        $refusing = $this->refusingCopier('marie-dupont');
        $pass = new \Core\Storage\Location\Protection\ProtectionPass(
            new \Core\Storage\Location\Protection\StorageInventoryStore(),
            $refusing
        );

        (new RunStorageProtectionsHandler($pass))->handle([], $this->context);

        $rows = $this->pdo->query("SELECT * FROM event_log WHERE event_type = 'storage_protection_pass'")
            ->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $rows);
        $this->assertSame('warning', $rows[0]['level']);
        $this->assertStringContainsString('1 fichier(s) copié(s)', (string) $rows[0]['description']);
        $this->assertStringContainsString('1 fichier n\'a pas pu être copié', (string) $rows[0]['description']);
        $this->assertStringNotContainsString('marie-dupont', (string) $rows[0]['description']);
        $this->assertStringNotContainsString('marie-dupont', (string) $rows[0]['context']);

        $context = json_decode((string) $rows[0]['context'], true);
        $this->assertSame(1, $context['failed']);
        $this->assertSame(['too_large_for_destination' => 1], $context['failure_reasons']);

        $protection = $this->protections->findBySourceId($source);
        $this->assertNotNull($protection);
        $this->assertSame(1, $protection->lastPassFailedCount);
    }

    /** A copier that refuses every key containing $needle, as a destination too small for it would. */
    private function refusingCopier(string $needle): \Core\Storage\Location\Protection\ProtectedCopier
    {
        return new class ($needle) extends \Core\Storage\Location\Protection\ProtectedCopier {
            public function __construct(private readonly string $needle)
            {
            }

            public function copy(
                \Core\Storage\Location\Backend\StorageBackendInterface $source,
                \Core\Storage\Location\Backend\StorageBackendInterface $destination,
                string $key,
                int $expectedSizeBytes,
                string $mimeType,
                callable $hasTimeLeft
            ): \Core\Storage\Location\Protection\CopyOutcome {
                if (str_contains($key, $this->needle)) {
                    return \Core\Storage\Location\Protection\CopyOutcome::refused(
                        'Ce fichier est trop volumineux pour cet emplacement.',
                        \Core\Storage\Location\Protection\CopyOutcome::CODE_TOO_LARGE_FOR_DESTINATION
                    );
                }

                return parent::copy($source, $destination, $key, $expectedSizeBytes, $mimeType, $hasTimeLeft);
            }
        };
    }

    /** Two refused files read in the plural, one in the singular. */
    public function testSeveralRefusedFilesAreSaidInThePlural(): void
    {
        $source = $this->declareLocal('Galerie', 'gallery');
        $destination = $this->declareLocal('NAS', 'nas');
        mkdir($this->storagePath . '/gallery/12', 0755, true);
        file_put_contents($this->storagePath . '/gallery/12/big-1.jpg', 'aaa');
        file_put_contents($this->storagePath . '/gallery/12/big-2.jpg', 'bbb');
        $this->protections->save($source, $destination, 30, 24, true);

        $pass = new \Core\Storage\Location\Protection\ProtectionPass(
            new \Core\Storage\Location\Protection\StorageInventoryStore(),
            $this->refusingCopier('big-')
        );
        (new RunStorageProtectionsHandler($pass))->handle([], $this->context);

        $description = (string) $this->pdo->query(
            "SELECT description FROM event_log WHERE event_type = 'storage_protection_pass'"
        )->fetchColumn();
        $this->assertStringContainsString('2 fichiers n\'ont pas pu être copiés', $description);
        $this->assertStringContainsString('ils seront retentés', $description);
    }

    /**
     * **A refused sweep is a warning that still says what the pass did**
     * (issue #1457): the refusal is sticky over the slices of a pass, and a
     * line that dropped the figures would contradict the context beside it.
     */
    public function testAMassDisappearanceIsAWarningThatKeepsTheFigures(): void
    {
        $source = $this->declareLocal('Galerie', 'gallery');
        $destination = $this->declareLocal('NAS', 'nas');
        mkdir($this->storagePath . '/gallery/12', 0755, true);
        for ($i = 0; $i < 40; $i++) {
            file_put_contents($this->storagePath . "/gallery/12/{$i}.jpg", "content-{$i}");
        }
        $this->protections->save($source, $destination, 30, 24, true);
        (new RunStorageProtectionsHandler())->handle([], $this->context);

        // A pass stamps what it sees with its own start, to the second: the
        // next one has to start on another second to tell what it saw.
        sleep(1);

        // Half the source goes at once — the shape of expired credentials.
        for ($i = 0; $i < 20; $i++) {
            unlink($this->storagePath . "/gallery/12/{$i}.jpg");
        }
        $this->pdo->exec('UPDATE storage_protections SET last_completed_pass_at = NULL');
        (new RunStorageProtectionsHandler())->handle([], $this->context);

        $rows = $this->pdo->query("SELECT * FROM event_log WHERE event_type = 'storage_protection_pass' ORDER BY id")
            ->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(2, $rows);
        $this->assertSame('info', $rows[0]['level']);
        $this->assertSame('warning', $rows[1]['level']);
        $this->assertStringContainsString('0 marqué(s) absent(s)', (string) $rows[1]['description']);
        $this->assertStringContainsString('a refusé de les marquer', (string) $rows[1]['description']);
        $context = json_decode((string) $rows[1]['context'], true);
        $this->assertTrue($context['refused_mass_disappearance']);
        $this->assertSame(0, $context['marked_absent']);
    }

    /** A pass with nothing refused records a zero, which is what clears the alert on the page. */
    public function testACleanPassRecordsNoFailedFile(): void
    {
        $source = $this->declareLocal('Galerie', 'gallery');
        $destination = $this->declareLocal('NAS', 'nas');
        mkdir($this->storagePath . '/gallery/12', 0755, true);
        file_put_contents($this->storagePath . '/gallery/12/a.jpg', 'aaa');
        $id = $this->protections->save($source, $destination, 30, 24, true);
        $this->protections->recordPassCompleted($id, 4);

        $this->pdo->exec('UPDATE storage_protections SET last_completed_pass_at = NULL');
        (new RunStorageProtectionsHandler())->handle([], $this->context);

        $this->assertSame(0, $this->protections->findBySourceId($source)?->lastPassFailedCount);
    }

    /**
     * **A pass that dies says why in the journal**, since the page only ever
     * shows the generic sentence — but the object key our backends append
     * after the colon is cut, because it may carry a person's name.
     */
    public function testAFailedPassJournalsItsTechnicalCauseWithoutTheObjectKey(): void
    {
        $source = $this->declareLocal('Galerie', 'gallery');
        $destination = $this->declareLocal('NAS', 'nas');
        $id = $this->protections->save($source, $destination, 30, 24, true);

        $throwing = new class extends \Core\Storage\Location\Protection\ProtectionPass {
            public function __construct()
            {
                parent::__construct(
                    new \Core\Storage\Location\Protection\StorageInventoryStore(),
                    new \Core\Storage\Location\Protection\ProtectedCopier()
                );
            }

            public function run(
                StorageProtection $protection,
                \Core\Storage\Location\Backend\StorageBackendInterface $source,
                \Core\Storage\Location\Backend\StorageBackendInterface $destination,
                string $sourceLabel,
                callable $hasTimeLeft
            ): \Core\Storage\Location\Protection\ProtectionPassResult {
                throw new \RuntimeException('Stored file not found: 12/marie-dupont.jpg');
            }
        };

        (new RunStorageProtectionsHandler($throwing))->handle([], $this->context);

        $rows = $this->pdo->query("SELECT * FROM event_log WHERE event_type = 'storage_protection_failed'")
            ->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $rows);
        $context = json_decode((string) $rows[0]['context'], true);
        $this->assertSame($id, $context['protection_id']);
        $this->assertSame(\RuntimeException::class, $context['error_class']);
        $this->assertSame('Stored file not found', $context['error']);
        $this->assertStringNotContainsString('marie-dupont', (string) $rows[0]['context']);
        $this->assertStringNotContainsString('marie-dupont', (string) $rows[0]['description']);
    }

    /**
     * The provider's diagnostic is the PREVIOUS exception of the one the page
     * shows (`DriveAccessException`), so it is the one worth journaling — cut
     * at its colon like the rest, since a body can carry a name.
     */
    public function testTheTechnicalCauseIncludesWhatTheExceptionWraps(): void
    {
        $cause = \Core\Storage\Location\Backend\Drive\DriveAccessException::of(
            'Google Drive a refusé la requête',
            new \RuntimeException('Google responded 401: {"error":"marie-dupont.jpg"}')
        );

        $text = RunStorageProtectionsHandler::technicalCause($cause);

        $this->assertSame('Google Drive a refusé la requête — Google responded 401', $text);
        $this->assertStringNotContainsString('marie-dupont', $text);
    }

    /**
     * A colon inside the fixed French sentence of an access exception is
     * punctuation, not an appended key: cutting it would drop the detail
     * (« format inattendu ») that tells the operator what went wrong.
     */
    public function testAnAccessExceptionKeepsItsSentenceWholeEvenWithAColon(): void
    {
        $text = RunStorageProtectionsHandler::technicalCause(
            \Core\Storage\Location\Backend\WebDav\WebDavAccessException::of(
                'La réponse du partage n\'a pas pu être lue : format inattendu.',
                new \RuntimeException('SSL certificate problem — unable to get local issuer certificate')
            )
        );

        $this->assertSame(
            'La réponse du partage n\'a pas pu être lue : format inattendu. — '
            . 'SSL certificate problem — unable to get local issuer certificate',
            $text
        );
    }

    /**
     * The SDK's own sentence names the object (`on "https://host/bucket/<key>"`)
     * and its first colon is the scheme's: the cause is built from the
     * operation, the provider's code and the HTTP status instead.
     */
    public function testAnS3RefusalIsSummarisedWithoutTheObjectKey(): void
    {
        $e = new \Aws\Exception\AwsException(
            'Error executing "PutObject" on "https://s3.example.org/bucket/marie-dupont.jpg"; AccessDenied',
            new \Aws\Command('PutObject'),
            ['code' => 'AccessDenied', 'response' => new \GuzzleHttp\Psr7\Response(403)]
        );

        $text = RunStorageProtectionsHandler::technicalCause($e);

        $this->assertSame('S3 PutObject — AccessDenied (HTTP 403)', $text);
        $this->assertStringNotContainsString('marie-dupont', $text);
    }

    public function testAnS3RequestWithoutAnAnswerSaysSoAndKeepsItsTransportCause(): void
    {
        $e = new \Aws\Exception\AwsException(
            'Error executing "HeadBucket" on "https://s3.example.org/bucket/x.jpg"; AWS HTTP error',
            new \Aws\Command('HeadBucket'),
            [],
            new \RuntimeException('cURL error 6: Could not resolve host: s3.example.org for https://s3.example.org/bucket/x.jpg')
        );

        $this->assertSame(
            'S3 HeadBucket — no error code (no response) — cURL error 6',
            RunStorageProtectionsHandler::technicalCause($e)
        );
    }

    public function testTheTechnicalCauseIsBoundedAndKeptWholeWhenThereIsNoColon(): void
    {
        $this->assertSame(
            'La source ne répond plus',
            RunStorageProtectionsHandler::technicalCause(new \RuntimeException('  La source ne répond plus '))
        );
        $this->assertLessThanOrEqual(
            250,
            mb_strlen(RunStorageProtectionsHandler::technicalCause(new \RuntimeException(str_repeat('x', 900))))
        );
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir((string) $item) : unlink((string) $item);
        }
        rmdir($dir);
    }
}
