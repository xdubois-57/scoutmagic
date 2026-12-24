<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\DataMigration\Service;

use Core\Archive\ArchiveLimits;
use Core\Config\ScoutYearService;
use Core\File\ChunkedUploadStore;
use Core\File\DataMigrationDeposits;
use Core\File\UploadException;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Security\EncryptionService;
use Modules\DataMigration\Importer\SourceItem;
use Modules\DataMigration\Manifest\ManifestReader;
use Modules\DataMigration\Repository\ItemMappingRepository;
use Modules\DataMigration\Repository\Run;
use Modules\DataMigration\Repository\RunRepository;
use Modules\DataMigration\Service\ImportEngine;
use Modules\DataMigration\Service\MissingScoutYears;
use Modules\DataMigration\Service\RunService;
use Modules\DataMigration\Service\UploadPurger;
use Modules\DataMigration\Service\UploadStorage;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Modules\DataMigration\Support\TestArchive;
use Tests\Modules\DataMigration\Support\TestImporter;
use Tests\Support\ZipDamage;
use Tests\UsesProductionEngine;

/**
 * The shared machinery of the data migration module, end to end, on the
 * engine production runs: deposit, verification, analysis, confirmation,
 * execution in slices, interruption and resumption, re-run, rejection of a
 * malicious or inconsistent archive, and the purge.
 *
 * On MariaDB/MySQL rather than SQLite because three things here are the
 * engine's to decide: the correspondence table's unique key over VARBINARY
 * columns (byte comparison: `A-1` is not `a-1`, `007` is not `7`), the
 * named lock a slice takes, and the per-item transaction that must roll
 * back what an import wrote when it fails.
 *
 * The slice budget is zero seconds, so every slice handles exactly one
 * step: interruption between any two items is then something a test can
 * ask for rather than hope for.
 */
#[Group('database')]
final class RunServiceOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;
    private string $storage;
    private TestImporter $importer;
    private RunRepository $runs;
    private EncryptionService $encryption;
    private RunService $service;
    private UploadStorage $uploads;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->storage = sys_get_temp_dir() . '/dm_storage_' . bin2hex(random_bytes(6));
        mkdir($this->storage, 0700, true);
        $this->now = new \DateTimeImmutable();

        $this->importer = new TestImporter($this->pdo);
        $this->pdo->exec('DELETE FROM test_written');

        $this->encryption = new EncryptionService(random_bytes(32), random_bytes(32));
        $this->runs = new RunRepository($this->pdo, $this->encryption);
        $this->uploads = new UploadStorage($this->storage);
        $this->service = $this->serviceOn($this->runs);
    }

    private function serviceOn(RunRepository $runs): RunService
    {
        $journal = new JournalService(new JournalRepository($this->pdo));
        $clock = fn (): \DateTimeImmutable => $this->now;
        $years = new MissingScoutYears(new ScoutYearService($this->pdo), $clock);

        return new RunService(
            $runs,
            new ImportEngine(
                $this->pdo,
                $runs,
                new ItemMappingRepository($this->pdo),
                $years,
                $this->uploads,
                new ManifestReader(),
                $journal,
                0.0,
                $clock
            ),
            $years,
            $this->uploads,
            new ChunkedUploadStore($this->storage),
            $journal,
            $clock
        );
    }

    protected function tearDown(): void
    {
        self::removeTree($this->storage);
    }

    public function testAValidArchiveIsAnalysedWithoutWritingAnything(): void
    {
        $run = $this->deposit(TestArchive::items([
            ['id' => '1', 'name' => 'Un'],
            ['id' => '2', 'name' => ''],
            'pas du JSON',
            ['id' => 3, 'name' => 'identifiant numérique'],
            ['id' => '4', 'name' => 'Quatre', 'ambiguous' => true],
        ]));

        $this->assertSame(Run::UPLOADED, $run->state);
        $this->assertSame('ancien-site', $run->installationId);
        $this->assertSame('1.2.0', $run->formatVersion);

        $run = $this->drive($run);

        $this->assertSame(Run::ANALYSED, $run->state);
        $this->assertSame(5, $run->analysis['total']);
        $this->assertSame(1, $run->analysis['to_import']);
        $this->assertSame(1, $run->analysis['ambiguous']);
        $this->assertSame(1, $run->analysis['ignored']['Sans nom']);
        $this->assertSame(1, $run->analysis['ignored']['Ligne illisible']);
        $this->assertSame(
            1,
            $run->analysis['ignored']['Identifiant d\'origine absent ou qui n\'est pas une chaîne de caractères']
        );
        $this->assertSame(1, $run->analysis['tags']['named']);
        $this->assertSame(0, $this->writtenCount(), 'The analysis wrote something.');
        $this->assertSame(0, $this->mappingCount());
    }

    public function testTheExecutionWritesEachItemOnceWithItsCorrespondence(): void
    {
        $run = $this->analysed(TestArchive::items([
            ['id' => '1', 'name' => 'Un'],
            ['id' => '2', 'name' => 'Deux'],
            ['id' => '2', 'kind' => 'form', 'name' => 'Formulaire de deux'],
        ]));

        $run = $this->drive($this->service->confirm($run, []) ?? $this->fail('Not confirmed.'));

        $this->assertSame(Run::DONE, $run->state);
        $this->assertSame(3, $run->report['imported']);
        $this->assertSame(3, $this->writtenCount());
        // An article and its form may share an id: the kind is part of the key.
        $this->assertSame(3, $this->mappingCount());
    }

    /**
     * The scenario the module exists for: the page closes in the middle,
     * the run is reopened and resumed, and nothing is written twice.
     */
    public function testAnInterruptedImportResumesWithoutDuplicates(): void
    {
        $run = $this->analysed(TestArchive::items(array_map(
            static fn (int $i): array => ['id' => 'e-' . $i, 'name' => 'Élément ' . $i],
            range(1, 6)
        )));
        $run = $this->service->confirm($run, []) ?? $this->fail('Not confirmed.');

        $run = $this->service->advance($this->importer, $run);
        $run = $this->service->advance($this->importer, $run);
        $this->assertSame(Run::RUNNING, $run->state);
        $this->assertSame(2, $this->writtenCount());

        // The page closed: eleven minutes without a slice.
        $this->now = $this->now->add(new \DateInterval('PT11M'));
        $run = $this->service->current($this->importer) ?? $this->fail('No run.');
        $this->assertSame(Run::INTERRUPTED, $run->state);

        // A poll still in flight does not restart it.
        $this->assertSame(Run::INTERRUPTED, $this->service->advance($this->importer, $run)->state);

        $run = $this->drive($this->service->resume($run));

        $this->assertSame(Run::DONE, $run->state);
        $this->assertSame(6, $run->report['imported']);
        $this->assertSame(6, $this->writtenCount());
        $this->assertSame(6, $this->mappingCount());
    }

    public function testARerunOfTheSameFileFindsEverythingAlreadyPresent(): void
    {
        $run = $this->analysed(TestArchive::items([['id' => '1', 'name' => 'Un'], ['id' => '2', 'name' => 'Deux']]));
        $run = $this->drive($this->service->confirm($run, []) ?? $this->fail('Not confirmed.'));
        $this->assertSame(2, $run->report['imported']);

        $again = $this->service->restart($this->importer, $run, null) ?? $this->fail('No restart.');
        $again = $this->drive($again);
        $this->assertSame(2, $again->analysis['present']);
        $again = $this->drive($this->service->confirm($again, []) ?? $this->fail('Not confirmed.'));

        $this->assertSame(0, $again->report['imported']);
        $this->assertSame(2, $again->report['present']);
        $this->assertSame(2, $this->writtenCount());
    }

    /**
     * Issue #2078: « Relancer » gives the file to the new run in the same
     * transaction as it creates it. A creation that fails leaves the
     * finished run holding its file, still able to be re-run.
     */
    public function testAReRunThatFailsLeavesTheFinishedRunItsFile(): void
    {
        $run = $this->analysed(TestArchive::items([['id' => '1', 'name' => 'Un']]));
        $run = $this->drive($this->service->confirm($run, []) ?? $this->fail('Not confirmed.'));
        $failing = new class ($this->pdo, $this->encryption) extends RunRepository {
            public function create(string $importerKey, array $fields, ?int $createdBy, string $now): int
            {
                throw new \RuntimeException('The new run cannot be written.');
            }
        };

        try {
            $this->serviceOn($failing)->restart($this->importer, $run, null);
            $this->fail('The failure went unnoticed.');
        } catch (\RuntimeException $e) {
            $this->assertSame('The new run cannot be written.', $e->getMessage());
        }

        $stored = $this->runs->find($run->id) ?? $this->fail('Run vanished.');
        $this->assertSame($run->filePath, $stored->filePath);
        $this->assertNotNull($this->service->restart($this->importer, $stored, null));
    }

    /** Two « Relancer » of the same finished run create one new run, not two. */
    public function testARunAlreadyReRunIsNotReRunAgain(): void
    {
        $run = $this->analysed(TestArchive::items([['id' => '1', 'name' => 'Un']]));
        $run = $this->drive($this->service->confirm($run, []) ?? $this->fail('Not confirmed.'));

        $again = $this->service->restart($this->importer, $run, null) ?? $this->fail('No restart.');

        // The second request read the finished run before the first one wrote.
        $this->assertNull($this->service->restart($this->importer, $run, null));
        $this->assertSame($again->id, $this->runs->latestFor($this->importer->key())?->id);
    }

    /**
     * Each item is its own transaction: what the import wrote before it
     * failed is rolled back with the correspondence it never got, the
     * failure is counted, and the run goes on.
     */
    public function testATechnicalErrorRollsBackItsItemAndTheImportCarriesOn(): void
    {
        $this->importer->failingIds = ['2'];
        $run = $this->analysed(TestArchive::items([
            ['id' => '1', 'name' => 'Un'],
            ['id' => '2', 'name' => 'Deux'],
            ['id' => '3', 'name' => 'Trois'],
        ]));

        $run = $this->drive($this->service->confirm($run, []) ?? $this->fail('Not confirmed.'));

        $this->assertSame(Run::DONE, $run->state);
        $this->assertSame(2, $run->report['imported']);
        $this->assertSame(1, $run->report['errors']);
        $this->assertSame('2', $run->report['error_samples'][0]['reference']);
        $this->assertSame(2, $this->writtenCount(), 'The failed item left a partial write behind.');

        // Only the failed item is tried again.
        $this->importer->failingIds = [];
        $again = $this->drive($this->service->restart($this->importer, $run, null) ?? $this->fail('No restart.'));
        $again = $this->drive($this->service->confirm($again, []) ?? $this->fail('Not confirmed.'));
        $this->assertSame(1, $again->report['imported']);
        $this->assertSame(2, $again->report['present']);
    }

    public function testSourceIdentifiersAreComparedByteForByte(): void
    {
        $run = $this->analysed(TestArchive::items([
            ['id' => 'A-1', 'name' => 'Majuscule'],
            ['id' => 'a-1', 'name' => 'Minuscule'],
            ['id' => '007', 'name' => 'Zéros'],
            ['id' => '7', 'name' => 'Sans zéros'],
        ]));

        $run = $this->drive($this->service->confirm($run, []) ?? $this->fail('Not confirmed.'));

        $this->assertSame(4, $run->report['imported']);
        $this->assertSame(4, $this->mappingCount());
    }

    /**
     * D5: missing PAST years are offered; only the ticked ones are created;
     * the items of the others are ignored; the current and future years are
     * never offered.
     */
    public function testOnlyTheTickedPastYearsAreCreated(): void
    {
        $current = ScoutYearService::labelForDate($this->now);
        $start = (int) substr($current, 0, 4);
        $past = sprintf('%d-%d', $start - 8, $start - 7);
        $otherPast = sprintf('%d-%d', $start - 9, $start - 8);
        $future = sprintf('%d-%d', $start + 2, $start + 3);

        $run = $this->analysed(TestArchive::items([
            ['id' => '1', 'name' => 'Un', 'year' => $past],
            ['id' => '2', 'name' => 'Deux', 'year' => $otherPast],
            ['id' => '3', 'name' => 'Trois', 'year' => $future],
        ]));

        $this->assertSame([$past => 1, $otherPast => 1], $run->analysis['missing_years']);
        $this->assertSame(1, $run->analysis['ignored']['Année scoute en cours ou à venir, absente du site']);

        $run = $this->drive($this->service->confirm($run, [$past, $future]) ?? $this->fail('Not confirmed.'));

        $this->assertSame([$past], $run->chosenYears);
        $this->assertNotNull((new ScoutYearService($this->pdo))->findByLabel($past));
        $this->assertNull((new ScoutYearService($this->pdo))->findByLabel($otherPast));
        $this->assertNull((new ScoutYearService($this->pdo))->findByLabel($future));
        $this->assertSame(1, $run->report['imported']);
        $this->assertSame(1, $run->report['ignored']['Année scoute non créée']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function malformedArchives(): array
    {
        return [
            'wrong fingerprint' => ['fingerprint', 'empreinte SHA-256'],
            'unknown major version' => ['major', 'version 2.0.0'],
            'incomplete version' => ['semver', 'version complète'],
            'numeric installation id' => ['numeric', 'source.installation_id'],
            'another format' => ['format', 'attend le format'],
            'member missing from the inventory' => ['unlisted', 'ne cite pas'],
            'inventory naming an absent member' => ['absent', 'absent de l\'archive'],
            'path traversal' => ['traversal', 'chemin refusé'],
            'symbolic link' => ['symlink', 'lien symbolique'],
            'decompression bomb' => ['bomb', 'taille'],
            'no manifest' => ['no-manifest', 'manifest.json'],
        ];
    }

    /**
     * A malicious or inconsistent archive is rejected as a whole, before
     * anything is written, with its reason; and its file is deleted.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('malformedArchives')]
    public function testAMalformedArchiveIsRejectedBeforeAnyWrite(string $case, string $expected): void
    {
        $run = $this->drive($this->deposit(self::malformed($case)));

        $this->assertSame(Run::ABANDONED, $run->state);
        $this->assertStringContainsString($expected, (string) $run->rejectionReason);
        $this->assertNull($run->filePath);
        $this->assertSame([], glob($this->storage . '/' . UploadStorage::DIR . '/*') ?: []);
        $this->assertSame(0, $this->writtenCount());
    }

    public function testAbandoningKeepsWhatIsImportedAndDeletesTheFile(): void
    {
        $run = $this->analysed(TestArchive::items([['id' => '1', 'name' => 'Un'], ['id' => '2', 'name' => 'Deux']]));
        $run = $this->service->advance($this->importer, $this->service->confirm($run, []) ?? $this->fail('Not confirmed.'));
        $run = $this->service->pause($run);
        $file = $this->uploads->absolute((string) $run->filePath);
        $this->assertFileExists($file);

        $run = $this->service->abandon($run);

        $this->assertSame(Run::ABANDONED, $run->state);
        $this->assertFileDoesNotExist($file);
        $this->assertSame(1, $this->writtenCount());
        $this->assertSame(1, $this->mappingCount());
    }

    /**
     * A run row whose file path does not lie in the module's directory (a
     * row altered by hand, say) is still abandoned, and the deletion that
     * follows touches nothing outside that directory.
     */
    public function testAbandoningARunWhosePathLeavesTheDirectoryDeletesNothingOutsideIt(): void
    {
        $run = $this->deposit(TestArchive::items([['id' => '1', 'name' => 'Un']]));
        $archive = $this->uploads->absolute((string) $run->filePath);
        $outside = $this->storage . '/garder.txt';
        file_put_contents($outside, 'à garder');
        $this->pdo->prepare('UPDATE data_migration_runs SET file_path = ? WHERE id = ?')
            ->execute([UploadStorage::DIR . '/../../garder.txt', $run->id]);

        $run = $this->service->abandon($this->runs->find($run->id) ?? $this->fail('The run is gone.'));

        $this->assertSame(Run::ABANDONED, $run->state);
        $this->assertNull($run->filePath);
        $this->assertFileExists($outside);
        $this->assertSame('à garder', file_get_contents($outside));
        $this->assertFileExists($archive, 'the archive the row no longer names is the purge\'s, not this delete\'s');
    }

    /**
     * The purge: 24 hours after the last movement, whatever the idle state;
     * never the file of a run that is moving.
     */
    public function testThePurgeDeletesIdleFilesAndNeverAMovingOne(): void
    {
        $idle = $this->analysed(TestArchive::items([['id' => '1', 'name' => 'Un']]));
        $idleFile = $this->uploads->absolute((string) $idle->filePath);

        $this->now = $this->now->add(new \DateInterval('PT23H'));
        $other = new TestImporter($this->pdo, 'autre');
        $moving = $this->depositFor($other, TestArchive::items([['id' => '9', 'name' => 'Neuf']]));
        $movingFile = $this->uploads->absolute((string) $moving->filePath);

        $this->now = $this->now->add(new \DateInterval('PT2H'));
        $result = (new UploadPurger($this->runs, $this->uploads, fn (): \DateTimeImmutable => $this->now))->purge();

        $this->assertSame(1, $result['files']);
        $this->assertFileDoesNotExist($idleFile);
        $this->assertFileExists($movingFile);
        $purged = $this->runs->find($idle->id) ?? $this->fail('Run vanished.');
        $this->assertSame(Run::ABANDONED, $purged->state);
        $this->assertNull($purged->filePath);
    }

    /**
     * Issue #1259: the core sweeps the same directory from the disk alone,
     * on each entry's modification time. Every movement of the run stamps
     * its file, so a run that keeps moving — for days, through a
     * confirmation, a pause, a resumption and « Relancer » — never loses it
     * to that sweep, and a run that stops loses it a day later, as with the
     * module's own purge.
     */
    public function testTheCoreSweepNeverTakesTheFileOfARunThatMoves(): void
    {
        $deposits = new DataMigrationDeposits($this->storage);
        $later = function (): void {
            $this->now = $this->now->add(new \DateInterval('PT23H'));
        };
        $run = $this->analysed(TestArchive::items([['id' => '1', 'name' => 'Un'], ['id' => '2', 'name' => 'Deux']]));
        $file = $this->uploads->absolute((string) $run->filePath);

        $later();
        $run = $this->service->confirm($run, []) ?? $this->fail('Not confirmed.');
        $this->assertSame(0, $deposits->sweep($this->now->getTimestamp()));
        $later();
        $run = $this->service->pause($run);
        $this->assertSame(0, $deposits->sweep($this->now->getTimestamp()));
        $later();
        $run = $this->drive($this->service->resume($run));
        $this->assertSame(Run::DONE, $run->state);
        $this->assertSame(0, $deposits->sweep($this->now->getTimestamp()));
        $later();
        $again = $this->service->restart($this->importer, $run, null) ?? $this->fail('No restart.');
        $this->assertSame(0, $deposits->sweep($this->now->getTimestamp()));
        $this->assertSame(Run::ANALYSED, $this->drive($again)->state, 'four days on, the file still reads');
        $this->assertFileExists($file);

        $this->now = $this->now->add(new \DateInterval('PT25H'));
        $this->assertSame(1, $deposits->sweep($this->now->getTimestamp()));
        $this->assertFileDoesNotExist($file);
    }

    public function testANewDepositIsRefusedWhileAnImportOfTheSameKindIsMoving(): void
    {
        $run = $this->analysed(TestArchive::items([['id' => '1', 'name' => 'Un'], ['id' => '2', 'name' => 'Deux']]));
        $this->service->advance($this->importer, $this->service->confirm($run, []) ?? $this->fail('Not confirmed.'));

        $this->expectException(UploadException::class);
        $this->deposit(TestArchive::items([['id' => '3', 'name' => 'Trois']]));
    }

    /**
     * The visitor abandons while an analysis slice is running: the slice,
     * which works from the row it read when it started, must not write the
     * run back to `uploaded` — nor bring back a file that is gone.
     */
    public function testAnAbandonDuringASliceIsNotOverwrittenByIt(): void
    {
        $run = $this->deposit(TestArchive::items([['id' => '1', 'name' => 'Un'], ['id' => '2', 'name' => 'Deux']]));
        $run = $this->service->advance($this->importer, $run);
        $this->assertSame(ImportEngine::PHASE_ANALYSE, $run->phase());
        $file = $this->uploads->absolute((string) $run->filePath);

        $this->importer->onInspect = function () use ($run): void {
            $this->importer->onInspect = null;
            $this->service->abandon($this->runs->find($run->id) ?? $run);
        };
        $after = $this->service->advance($this->importer, $run);

        $this->assertSame(Run::ABANDONED, $after->state);
        $stored = $this->runs->find($run->id) ?? $this->fail('Run vanished.');
        $this->assertSame(Run::ABANDONED, $stored->state);
        $this->assertNull($stored->filePath);
        $this->assertFileDoesNotExist($file);
    }

    /**
     * A pause from another request while an item is being written: that
     * item is rolled back with the cursor it would have moved, the slice
     * stops, the run stays interrupted, and a resumption writes it once.
     */
    public function testAPauseDuringAWriteRollsTheItemBackAndStopsTheSlice(): void
    {
        $run = $this->analysed(TestArchive::items([['id' => '1', 'name' => 'Un'], ['id' => '2', 'name' => 'Deux']]));
        $run = $this->service->confirm($run, []) ?? $this->fail('Not confirmed.');

        $other = self::productionEngineConnection((string) $this->pdo->query('SELECT DATABASE()')->fetchColumn())->getPdo();
        $this->importer->onWrite = function () use ($other, $run): void {
            $this->importer->onWrite = null;
            $other->prepare("UPDATE data_migration_runs SET state = 'interrupted' WHERE id = ?")->execute([$run->id]);
        };

        $after = $this->service->advance($this->importer, $run);

        $this->assertSame(Run::INTERRUPTED, $after->state);
        $this->assertSame(0, $this->writtenCount());
        $this->assertSame(0, $this->mappingCount());

        $done = $this->drive($this->service->resume($after));
        $this->assertSame(Run::DONE, $done->state);
        $this->assertSame(2, $this->writtenCount());
        $this->assertSame(2, $done->report['imported']);
    }

    /**
     * The decompressed total carried from one verification slice to the
     * next counts the members once — not the manifest every slice re-reads
     * to open the archive, which used to push a valid archive verified in
     * many slices past its ceiling.
     */
    public function testTheVerificationCountsTheManifestOnceAndNotOncePerSlice(): void
    {
        $this->importer = new TestImporter(
            $this->pdo,
            'essai',
            null,
            new \Core\Archive\ArchiveLimits(30, 1048576, 6000, ['json', 'jsonl'])
        );
        $files = [];
        for ($i = 0; $i < 12; $i++) {
            $files['part-' . $i . '.json'] = str_repeat('a', 100);
        }
        $files['items.jsonl'] = '{"id":"1","name":"Un"}' . "\n";

        $run = $this->drive($this->deposit(TestArchive::build($files)));

        $this->assertSame(Run::ANALYSED, $run->state, (string) $run->rejectionReason);
    }

    /**
     * An item whose classification throws is counted, and the slice still
     * stops at its deadline: a failing connection must not make one poll
     * walk the whole source (and be killed before saving its cursor).
     */
    public function testAFailingClassificationStillStopsTheSliceAtItsDeadline(): void
    {
        $run = $this->analysed(TestArchive::items([
            ['id' => '1', 'name' => 'Un'], ['id' => '2', 'name' => 'Deux'], ['id' => '3', 'name' => 'Trois'],
        ]));
        $run = $this->service->confirm($run, []) ?? $this->fail('Not confirmed.');
        $this->importer->onInspect = static function (): void {
            throw new \RuntimeException('Simulated lost connection.');
        };

        $run = $this->service->advance($this->importer, $run);

        $this->assertSame(Run::RUNNING, $run->state);
        $this->assertSame(1, $run->position());
        $this->assertSame(1, $run->report['errors']);
    }

    /**
     * The file disappears during the execution: the run stops, what was
     * imported stays and is still counted, and the journal does not claim
     * that nothing was written.
     */
    public function testAFileLostDuringTheExecutionKeepsWhatWasImported(): void
    {
        $run = $this->analysed(TestArchive::items([['id' => '1', 'name' => 'Un'], ['id' => '2', 'name' => 'Deux']]));
        $run = $this->service->advance($this->importer, $this->service->confirm($run, []) ?? $this->fail('Not confirmed.'));
        $this->assertSame(1, $run->report['imported']);

        unlink($this->uploads->absolute((string) $run->filePath));
        $run = $this->service->advance($this->importer, $run);

        $this->assertSame(Run::ABANDONED, $run->state);
        $this->assertNotNull($run->rejectionReason);
        $this->assertSame(1, $run->report['imported']);
        $this->assertSame(
            'import_stopped',
            $this->pdo->query("SELECT event_type FROM event_log WHERE category = 'data_migration' ORDER BY id DESC LIMIT 1")->fetchColumn()
        );
    }

    /**
     * The stored file disappears before its verification starts: the run
     * is rejected with the reason — the server lost it, the file is not
     * said to be damaged (#1238) — nothing is written, and no file is left.
     */
    public function testAFileLostBeforeItsVerificationRejectsTheRun(): void
    {
        $run = $this->deposit(TestArchive::items([['id' => '1', 'name' => 'Un']]));
        $this->assertSame(ImportEngine::PHASE_VERIFY, $run->phase());

        unlink($this->uploads->absolute((string) $run->filePath));
        $run = $this->service->advance($this->importer, $run);

        $this->assertSame(Run::ABANDONED, $run->state);
        $this->assertSame('Le fichier déposé n\'est plus sur le serveur. Déposez-le à nouveau.', $run->rejectionReason);
        $this->assertNull($run->filePath);
        $this->assertSame(0, $this->writtenCount());
    }

    /**
     * Verified, then lost before the analysis reads it: rejected the same
     * way, before any item is counted.
     */
    public function testAFileLostBeforeItsAnalysisRejectsTheRun(): void
    {
        $run = $this->deposit(TestArchive::items([['id' => '1', 'name' => 'Un']]));
        for ($i = 0; $i < 20 && $run->phase() === ImportEngine::PHASE_VERIFY; $i++) {
            $run = $this->service->advance($this->importer, $run);
        }
        $this->assertSame(ImportEngine::PHASE_ANALYSE, $run->phase());

        unlink($this->uploads->absolute((string) $run->filePath));
        $run = $this->service->advance($this->importer, $run);

        $this->assertSame(Run::ABANDONED, $run->state);
        $this->assertSame('Le fichier déposé n\'est plus sur le serveur. Déposez-le à nouveau.', $run->rejectionReason);
        $this->assertSame(0, (int) ($run->analysis['total'] ?? 0));
        $this->assertSame(0, $this->writtenCount());
    }

    /**
     * An item whose classification throws during the analysis is counted
     * as an error, sampled by its reference and journalled by the class of
     * what failed alone; the analysis goes on with the next item.
     */
    public function testAFailingClassificationDuringTheAnalysisIsCountedAndTheAnalysisGoesOn(): void
    {
        $this->importer->onInspect = static function (SourceItem $item): void {
            if ($item->sourceId === '2') {
                throw new \RuntimeException('Simulated lost connection to « Deux ».');
            }
        };

        $run = $this->analysed(TestArchive::items([
            ['id' => '1', 'name' => 'Un'], ['id' => '2', 'name' => 'Deux'], ['id' => '3', 'name' => 'Trois'],
        ]));

        $this->assertSame(3, $run->analysis['total']);
        $this->assertSame(2, $run->analysis['to_import']);
        $this->assertSame(1, $run->analysis['errors']);
        $this->assertSame([['reference' => '2', 'reason' => null]], $run->analysis['error_samples']);
        $context = json_decode((string) $this->pdo->query(
            "SELECT context FROM event_log WHERE event_type = 'item_failed'"
        )->fetchColumn(), true);
        $this->assertSame('analyse', $context['phase']);
        $this->assertSame(\RuntimeException::class, $context['exception']);
        $this->assertStringNotContainsString('Deux', (string) json_encode($context));
        $this->assertSame(0, $this->writtenCount());
    }

    /**
     * An archive damaged after its verification — changed on the server
     * since — stops the execution once the damaged member is read to its
     * end (#1238): it used to end « done », short of lines, without a word.
     * The run is abandoned with the reason, what was written stays, and the
     * file is not kept. (The verification, which digests every member, is
     * what keeps a damaged archive from being imported at all.)
     */
    public function testAnArchiveDamagedAfterItsVerificationStopsTheRunAndKeepsWhatWasImported(): void
    {
        $items = [];
        for ($i = 1; $i <= 40; $i++) {
            $items[] = ['id' => (string) $i, 'name' => 'Élément ' . $i . ' ' . md5((string) $i)];
        }
        $run = $this->deposit(TestArchive::items($items));
        for ($i = 0; $i < 200 && $run->state === Run::UPLOADED; $i++) {
            $run = $this->service->advance($this->importer, $run);
        }
        $this->assertSame(Run::ANALYSED, $run->state, (string) $run->rejectionReason);
        ZipDamage::flipByteInMember($this->uploads->absolute((string) $run->filePath), 'items.jsonl');

        $run = $this->service->confirm($run, []) ?? $this->fail('Not confirmed.');
        for ($i = 0; $i < 200 && in_array($run->state, [Run::CONFIRMED, Run::RUNNING], true); $i++) {
            $run = $this->service->advance($this->importer, $run);
        }

        $this->assertSame(Run::ABANDONED, $run->state);
        $this->assertMatchesRegularExpression('/« items\.jsonl » de l\'archive est (abîmé|illisible)/', (string) $run->rejectionReason);
        $this->assertSame($run->report['imported'], $this->writtenCount());
        $this->assertSame($run->report['imported'], $this->mappingCount());
        $this->assertNull($run->filePath);
        $this->assertSame(
            'import_stopped',
            $this->pdo->query(
                "SELECT event_type FROM event_log WHERE category = 'data_migration' ORDER BY id DESC LIMIT 1"
            )->fetchColumn()
        );
    }

    /**
     * The archive's budget counts each member once (#1238): three items that
     * each read the same 1.5 MB member while writing do not spend a 4 MB
     * budget three times. It used to: an archive the verification accepted
     * was stopped half imported.
     */
    public function testAMemberReadAgainWhileWritingDoesNotSpendTheBudgetTwice(): void
    {
        $importer = new TestImporter(
            $this->pdo,
            'essai',
            null,
            new ArchiveLimits(20, 2097152, 4194304, ['json', 'jsonl'])
        );
        $importer->readOnWrite = 'media.json';
        $service = $this->serviceWithSlicesOf(60.0);
        $zip = TestArchive::build([
            'items.jsonl' => implode("\n", array_map(
                static fn (string $id): string => (string) json_encode(['id' => $id, 'name' => 'Élément ' . $id]),
                ['1', '2', '3']
            )) . "\n",
            'media.json' => '"' . str_repeat('a', 1572864) . '"',
        ]);
        $run = $this->depositFor($importer, $zip);
        for ($i = 0; $i < 20 && $run->state === Run::UPLOADED; $i++) {
            $run = $service->advance($importer, $run);
        }
        $this->assertSame(Run::ANALYSED, $run->state, (string) $run->rejectionReason);

        $run = $service->advance($importer, $service->confirm($run, []) ?? $this->fail('Not confirmed.'));

        $this->assertSame(Run::DONE, $run->state, (string) $run->rejectionReason);
        $this->assertSame(3, $run->report['imported']);
        $this->assertSame(3, $this->writtenCount());
        $this->assertSame(3, $this->mappingCount());
    }

    /** The service of setUp(), with slices of $seconds instead of one step each. */
    private function serviceWithSlicesOf(float $seconds): RunService
    {
        $encryption = new EncryptionService(random_bytes(32), random_bytes(32));
        $journal = new JournalService(new JournalRepository($this->pdo));
        $clock = fn (): \DateTimeImmutable => $this->now;
        $runs = new RunRepository($this->pdo, $encryption);
        $years = new MissingScoutYears(new ScoutYearService($this->pdo), $clock);

        return new RunService(
            $runs,
            new ImportEngine(
                $this->pdo,
                $runs,
                new ItemMappingRepository($this->pdo),
                $years,
                $this->uploads,
                new ManifestReader(),
                $journal,
                $seconds,
                $clock
            ),
            $years,
            $this->uploads,
            new ChunkedUploadStore($this->storage),
            $journal,
            $clock
        );
    }

    /**
     * A deposit completed while an import of the same kind started moving
     * is refused AND discarded at once: no complete archive left in the
     * chunk store for 24 hours, and nothing a retry would trip over.
     */
    public function testADepositRefusedOnItsLastFragmentIsDiscarded(): void
    {
        $run = $this->analysed(TestArchive::items([['id' => '1', 'name' => 'Un'], ['id' => '2', 'name' => 'Deux']]));

        $zip = TestArchive::items([['id' => '3', 'name' => 'Trois']]);
        $bytes = (string) file_get_contents($zip);
        @unlink($zip);
        $half = intdiv(strlen($bytes), 2);
        $uploadId = bin2hex(random_bytes(16));
        $first = sys_get_temp_dir() . '/dm_part1_' . bin2hex(random_bytes(4));
        $second = sys_get_temp_dir() . '/dm_part2_' . bin2hex(random_bytes(4));
        file_put_contents($first, substr($bytes, 0, $half));
        file_put_contents($second, substr($bytes, $half));

        try {
            $this->service->receiveChunk($this->importer, $uploadId, 'test-session', 0, $first, false, 'export.zip', null);
            $this->service->advance($this->importer, $this->service->confirm($run, []) ?? $this->fail('Not confirmed.'));

            try {
                $this->service->receiveChunk($this->importer, $uploadId, 'test-session', $half, $second, true, 'export.zip', null);
                $this->fail('A deposit was accepted while an import was moving.');
            } catch (UploadException) {
                $this->assertSame(0, $this->service->receivedBytes($uploadId, 'test-session'));
            }
        } finally {
            @unlink($first);
            @unlink($second);
        }
    }

    // --- harness --------------------------------------------------------

    private function deposit(string $zip): Run
    {
        return $this->depositFor($this->importer, $zip);
    }

    private function depositFor(TestImporter $importer, string $zip): Run
    {
        $chunk = sys_get_temp_dir() . '/dm_chunk_' . bin2hex(random_bytes(6));
        rename($zip, $chunk);

        $result = $this->service->receiveChunk(
            $importer,
            bin2hex(random_bytes(16)),
            'test-session',
            0,
            $chunk,
            true,
            'export.zip',
            null
        );
        @unlink($chunk);

        return $result['run'] ?? $this->fail('The last fragment created no run.');
    }

    private function analysed(string $zip): Run
    {
        $run = $this->drive($this->deposit($zip));
        $this->assertSame(Run::ANALYSED, $run->state, (string) $run->rejectionReason);

        return $run;
    }

    private function drive(Run $run): Run
    {
        for ($i = 0; $i < 200 && in_array($run->state, [Run::UPLOADED, Run::CONFIRMED, Run::RUNNING], true); $i++) {
            $run = $this->service->advance($this->importer, $run);
        }

        return $run;
    }

    private function writtenCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM test_written')->fetchColumn();
    }

    private function mappingCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM data_migration_items')->fetchColumn();
    }

    private static function malformed(string $case): string
    {
        $items = ['items.jsonl' => '{"id":"1","name":"Un"}' . "\n"];

        switch ($case) {
            case 'fingerprint':
                $path = TestArchive::build($items);
                $zip = new \ZipArchive();
                $zip->open($path);
                $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
                $manifest['files'][0]['sha256'] = str_repeat('0', 64);
                $zip->addFromString('manifest.json', (string) json_encode($manifest));
                $zip->close();

                return $path;
            case 'major':
                return TestArchive::build($items, ['format_version' => '2.0.0']);
            case 'semver':
                return TestArchive::build($items, ['format_version' => '1.0']);
            case 'numeric':
                return TestArchive::build($items, ['source' => ['installation_id' => 12]]);
            case 'format':
                return TestArchive::build($items, ['format' => 'un-autre-format']);
            case 'unlisted':
                return TestArchive::build($items, [], ['extra.json' => '{}']);
            case 'absent':
                return TestArchive::build($items, ['files' => [
                    ['path' => 'items.jsonl', 'sha256' => hash('sha256', $items['items.jsonl'])],
                    ['path' => 'ailleurs.jsonl', 'sha256' => str_repeat('a', 64)],
                ]]);
            case 'traversal':
                return self::rawZip(static function (\ZipArchive $zip): void {
                    $zip->addFromString('../../config/app.json', '{}');
                });
            case 'symlink':
                return self::rawZip(static function (\ZipArchive $zip): void {
                    $zip->addFromString('lien.json', '/etc/passwd');
                    $zip->setExternalAttributesName('lien.json', \ZipArchive::OPSYS_UNIX, 0120777 << 16);
                });
            case 'bomb':
                // A member whose declared size was forged down to 100
                // bytes: only the bounded READ can catch it.
                $bytes = str_repeat("\0", 3 * 1048576);
                $path = TestArchive::build(['items.jsonl' => $bytes]);
                $raw = (string) file_get_contents($path);
                $local = strpos($raw, "PK\x03\x04");
                $central = strpos($raw, "PK\x01\x02");
                $raw = substr_replace($raw, pack('V', 100), (int) $local + 22, 4);
                $raw = substr_replace($raw, pack('V', 100), (int) $central + 24, 4);
                file_put_contents($path, $raw);

                return $path;
            default:
                return self::rawZip(static function (\ZipArchive $zip): void {
                    $zip->addFromString('items.jsonl', '{}');
                });
        }
    }

    /**
     * @param callable(\ZipArchive): void $fill
     */
    private static function rawZip(callable $fill): string
    {
        $path = sys_get_temp_dir() . '/dm_raw_' . bin2hex(random_bytes(6)) . '.zip';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        $fill($zip);
        $zip->close();

        return $path;
    }

    private static function removeTree(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $entry) {
            $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
        @rmdir($directory);
    }
}
