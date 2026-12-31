<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\DataMigration\Service;

use Core\Config\ScoutYearService;
use Core\File\ChunkedUploadStore;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Security\EncryptionService;
use Core\Security\Role;
use Modules\Calendar\Service\CalendarImportWriter;
use Modules\DataMigration\Importer\IcsCalendarImporter;
use Modules\DataMigration\Manifest\ManifestReader;
use Modules\DataMigration\Repository\ItemMappingRepository;
use Modules\DataMigration\Repository\Run;
use Modules\DataMigration\Repository\RunRepository;
use Modules\DataMigration\Service\ImportEngine;
use Modules\DataMigration\Service\MissingScoutYears;
use Modules\DataMigration\Service\RunService;
use Modules\DataMigration\Service\UploadStorage;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Modules\DataMigration\Support\IcsCalendarStack;
use Tests\UsesProductionEngine;

/**
 * The ICS import end to end, on the engine production runs: the form,
 * the download, the analysis, the confirmation, the execution in slices
 * through the calendar module's real write contract, the re-run, and the
 * importing account's rights resolved for real from its account.
 *
 * On MariaDB/MySQL because the deduplication key is the correspondence
 * table's VARBINARY unique key (a UID compared byte for byte), and every
 * event is written in the module's own transaction together with its
 * correspondence row.
 */
#[Group('database')]
final class IcsCalendarImportOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private const ADDRESS = IcsCalendarStack::ADDRESS;

    private \PDO $pdo;
    private string $storage;
    private RunService $service;
    private IcsCalendarStack $stack;
    private IcsCalendarImporter $importer;
    private CalendarImportWriter $writer;
    private int $calendarId;
    private int $adminId;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $this->storage = sys_get_temp_dir() . '/dm_ics_' . bin2hex(random_bytes(6));
        mkdir($this->storage, 0700, true);

        $encryption = new EncryptionService(random_bytes(32), random_bytes(32));
        $this->stack = new IcsCalendarStack($this->pdo, $this->productionEngineSchemaConnection(), $encryption);
        $this->importer = $this->stack->importer;
        $this->writer = $this->stack->writer;
        $this->calendarId = $this->stack->calendarId;
        $this->adminId = $this->stack->adminId;
        $scoutYears = new ScoutYearService($this->pdo);

        $runs = new RunRepository($this->pdo, $encryption);
        $journal = new JournalService(new JournalRepository($this->pdo));
        $uploads = new UploadStorage($this->storage);
        $years = new MissingScoutYears($scoutYears);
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
                0.0
            ),
            $years,
            $uploads,
            new ChunkedUploadStore($this->storage),
            $journal
        );
    }

    protected function tearDown(): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->storage, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->storage);
    }

    public function testACalendarIsCopiedOnceInBrusselsTimeWithoutAnyNotification(): void
    {
        $run = $this->drive($this->accept(self::ADDRESS));

        $this->assertSame(Run::ANALYSED, $run->state);
        $this->assertSame(8, $run->analysis['total']);
        $this->assertSame(7, $run->analysis['to_import']);
        $this->assertSame(['Antérieur au 11/11/2024 (date minimale)' => 1], $run->analysis['ignored']);
        $this->assertSame(0, $this->eventCount(), 'The analysis wrote an event.');

        $run = $this->drive($this->service->confirm($run, []) ?? $this->fail('Not confirmed.'));

        $this->assertSame(Run::DONE, $run->state);
        $this->assertSame(7, $run->report['imported']);
        $this->assertSame(7, $this->eventCount());
        $this->assertSame(
            ['2025-06-20', null, '20:00:00', '22:00:00'],
            $this->when('Conseil d\'unité (heure UTC)')
        );
        $this->assertSame(['2025-07-20', '2025-07-30', null, null], $this->when('Grand camp'));
        $this->assertSame(
            [],
            $this->stack->dispatched->getArrayCopy(),
            'An imported event was announced to the members.'
        );
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn());
        // Every event of the fixture is past: no reminder at all.
        $this->assertSame(0, $this->countRows("SELECT COUNT(*) FROM scheduled_actions WHERE module_id = 'calendar'"));
        $this->assertSame(0, $this->countRows('SELECT COUNT(*) FROM calendar_events WHERE auto_create_retro = 1'));
        $this->assertSame(
            [hash('sha256', self::ADDRESS), 'ics', 'event', 'calendar_event'],
            array_values($this->pdo->query(
                'SELECT installation_id, format, source_kind, target_type FROM data_migration_items LIMIT 1'
            )->fetch(\PDO::FETCH_ASSOC) ?: [])
        );
        // Kept without limit and free of personal data (§49.4): a hash of
        // each UID, never the UID, which may be an address.
        $sourceIds = $this->pdo->query('SELECT source_id FROM data_migration_items')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(
            [7, []],
            [
                count($sourceIds),
                array_values(array_filter(
                    $sourceIds,
                    static fn (mixed $id): bool => preg_match('/^sha256:[0-9a-f]{64}$/', (string) $id) !== 1
                )),
            ]
        );
    }

    /**
     * Read again from the same address — typed as webcal:// this time —
     * nothing is created twice: every event is « déjà présent ».
     */
    public function testTheSameAddressImportedAgainCreatesNothing(): void
    {
        $this->importAll(self::ADDRESS);

        $again = $this->drive($this->accept('webcal://agenda.exemple.test/private-abc/basic.ics'));
        $this->assertSame(7, $again->analysis['present']);
        $this->assertSame(0, $again->analysis['to_import']);
        $again = $this->drive($this->service->confirm($again, []) ?? $this->fail('Not confirmed.'));

        $this->assertSame(0, $again->report['imported']);
        $this->assertSame(7, $again->report['present']);
        $this->assertSame(7, $this->eventCount());
    }

    /** Issue #2112: a calendar emptied to start again can be filled by the same address. */
    public function testAnEmptiedCalendarIsFilledAgainByTheSameAddress(): void
    {
        $this->importAll(self::ADDRESS);
        // A correspondence of another kind with the same target id, and one
        // of an event elsewhere: neither is the emptied calendar's.
        $id = (string) $this->pdo->query('SELECT MIN(id) FROM calendar_events')->fetchColumn();
        $keep = $this->pdo->prepare(
            "INSERT INTO data_migration_items
                (installation_id, format, source_kind, source_id, target_type, target_id)
             VALUES ('autre', 'f', 'k', ?, ?, ?)"
        );
        $keep->execute(['a', 'news_article', $id]);
        $keep->execute(['b', 'calendar_event', '999999']);

        $shown = $this->stack->emptying->contents()[$this->calendarId];
        $this->assertSame(7, $this->stack->emptying->empty($this->calendarId, $shown->fingerprint));
        $this->assertSame(0, $this->eventCount());
        $this->assertSame(2, $this->countRows('SELECT COUNT(*) FROM data_migration_items'));

        $run = $this->importAll(self::ADDRESS);

        $this->assertSame(7, $run->report['imported']);
        $this->assertSame(7, $this->eventCount());
    }

    /** …and an event deleted alone stays « déjà présent », as before. */
    public function testAnEventDeletedAloneIsNotBroughtBack(): void
    {
        $this->importAll(self::ADDRESS);
        $id = (int) $this->pdo->query('SELECT MIN(id) FROM calendar_events')->fetchColumn();
        $this->stack->eventService->deleteEvent($id, Role::SUPERADMIN);

        $run = $this->importAll(self::ADDRESS);

        $this->assertSame(0, $run->report['imported']);
        $this->assertSame(6, $this->eventCount());
    }

    public function testRestartingTheSameRunCreatesNothingEither(): void
    {
        $done = $this->importAll(self::ADDRESS);

        $restarted = $this->service->restart($this->importer, $done, $this->adminId) ?? $this->fail('No restart.');
        $again = $this->drive($restarted);
        $again = $this->drive($this->service->confirm($again, []) ?? $this->fail('Not confirmed.'));

        $this->assertSame(7, $again->report['present']);
        $this->assertSame(7, $this->eventCount());
    }

    /**
     * Purged 24 hours after the last move: « Relancer » from a page left
     * open is a rejected run with a sentence, not an error page.
     */
    public function testRestartingAfterThePurgeIsRejectedWithAReason(): void
    {
        $done = $this->importAll(self::ADDRESS);
        $this->pdo->prepare('UPDATE data_migration_runs SET file_path = NULL WHERE id = ?')
            ->execute([$done->id]);
        $purged = $this->service->current($this->importer) ?? $this->fail('No run.');

        $restarted = $this->service->restart($this->importer, $purged, $this->adminId) ?? $this->fail('No restart.');
        $again = $this->drive($restarted);

        $this->assertSame(Run::ABANDONED, $again->state);
        $this->assertStringContainsString('n\'est plus sur le serveur', (string) $again->rejectionReason);
        $this->assertSame(7, $this->eventCount());
    }

    /**
     * The report keeps the categories apart: recurring, cancelled and
     * unreadable each have their own reason, and the plain events are
     * imported.
     */
    public function testRecurringCancelledAndUnreadableEventsAreCountedApart(): void
    {
        $recurring = $this->importAll(IcsCalendarStack::RECURRENCES);
        $this->assertSame(1, $recurring->report['imported']);
        $this->assertSame(['Événement récurrent, exclu' => 4], $recurring->report['ignored']);

        $incomplete = $this->importAll(IcsCalendarStack::INCOMPLETE);
        $this->assertSame(1, $incomplete->report['imported']);
        $this->assertSame(1, $incomplete->report['ignored']['Événement annulé']);
        $this->assertSame(1, $incomplete->report['ignored']['Illisible : UID en double dans le fichier']);
        $this->assertSame(7, array_sum(array_map(
            'intval',
            array_filter(
                $incomplete->report['ignored'],
                static fn (string $r): bool => str_starts_with($r, 'Illisible : '),
                ARRAY_FILTER_USE_KEY
            )
        )));
        $this->assertSame(0, $incomplete->report['errors']);
        $this->assertSame(2, $this->eventCount());
        // D8: the report shows a day and a UID, never a title.
        $report = (string) json_encode($incomplete->report, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('Second du nom', $report);
    }

    /**
     * #2264, on the production engine: what an earlier version imported with
     * its calendar's name is cleaned from the correspondences, which stay as
     * they are, and the feeds' names get their revision.
     */
    public function testTheTitlesImportedBeforeAreCleanedFromTheCorrespondences(): void
    {
        $this->importAll(self::ADDRESS);
        $this->pdo->exec("UPDATE calendar_events SET title = CONCAT('[Animateurs] ', title)");
        $this->pdo->prepare('INSERT INTO calendar_events (calendar_id, title, start_date) VALUES (?, ?, ?)')
            ->execute([$this->calendarId, '[Animateurs] Tapé ici', '2026-01-10']);
        $mappings = $this->pdo->query('SELECT * FROM data_migration_items ORDER BY id')->fetchAll();
        $prefixed = "SELECT COUNT(*) FROM calendar_events WHERE title LIKE '[Animateurs]%'";
        $this->assertSame(8, $this->countRows($prefixed));

        $cleanup = new \Modules\Calendar\Service\ImportedTitleCleanup(
            new \Modules\Calendar\Repository\CalendarEventRepository($this->pdo),
            $this->stack->calendars,
            new \Core\Config\SettingService(new \Core\Config\SettingRepository($this->pdo)),
            new JournalService(new JournalRepository($this->pdo))
        );
        $source = new \Modules\DataMigration\Service\ImportedEventSource(
            new ItemMappingRepository($this->pdo),
            static fn (): bool => true
        );

        $this->assertSame(7, $cleanup->runOnce($source));
        $this->assertSame(1, $this->countRows($prefixed), 'Only the one typed on this site keeps it.');
        $this->assertSame(0, $cleanup->clean($source->importedEventIds()));
        $this->assertSame(
            $mappings,
            $this->pdo->query('SELECT * FROM data_migration_items ORDER BY id')->fetchAll()
        );

        $labels = new \Modules\Calendar\Service\CalendarFeedLabelService(
            $this->stack->calendars,
            new \Modules\Calendar\Repository\CalendarFeedLabelRepository($this->pdo)
        );
        $this->assertSame(1, $labels->current()->revision);
        $this->pdo->exec("UPDATE calendar_calendars SET name = 'Équipe 🦊'");
        $this->assertSame(2, $labels->current()->revision);
        $this->assertSame(2, $labels->current()->revision);
        $this->assertSame('[Équipe 🦊] Réunion', $labels->current()->summary($this->calendarId, 'Réunion'));
    }

    /**
     * The account's rights come from its account, now: a super-admin
     * writes to the calendar, an account without any function writes
     * nowhere, and a deactivated one neither.
     */
    public function testTheImportingAccountsRightsAreResolvedFromTheAccount(): void
    {
        $this->assertTrue($this->writer->canWriteTo($this->adminId, $this->calendarId));

        $nobody = $this->stack->accounts->create('parent@exemple.test')->id;
        $this->assertSame([], $this->writer->writableCalendars($nobody));
        $this->assertFalse($this->writer->canWriteTo($nobody, $this->calendarId));

        $this->stack->accounts->deactivate($this->adminId);
        $this->assertFalse($this->writer->canWriteTo($this->adminId, $this->calendarId));
    }

    /**
     * Revalidated at the moment of writing: an account that lost its
     * rights after the analysis imports nothing, each event ignored with
     * the reason — not one written, not one counted as an error.
     */
    public function testRightsLostAfterTheAnalysisStopEveryWrite(): void
    {
        $run = $this->drive($this->accept(self::ADDRESS));
        $this->stack->accounts->deactivate($this->adminId);

        $run = $this->drive($this->service->confirm($run, []) ?? $this->fail('Not confirmed.'));

        $this->assertSame(0, $run->report['imported']);
        $this->assertSame(7, $run->report['ignored']['Calendrier de destination non modifiable']);
        $this->assertSame(0, $run->report['errors']);
        $this->assertSame(0, $this->eventCount());
    }

    private function accept(string $address): Run
    {
        return $this->service->acceptForm(
            $this->importer,
            ['address' => $address, 'calendar' => (string) $this->calendarId, 'min_date' => '2024-11-11'],
            $this->adminId
        );
    }

    private function drive(Run $run): Run
    {
        for ($i = 0; $i < 200 && in_array($run->state, [Run::UPLOADED, Run::CONFIRMED, Run::RUNNING], true); $i++) {
            $run = $this->service->advance($this->importer, $run);
        }

        return $run;
    }

    /** Accepted, analysed, confirmed and executed. */
    private function importAll(string $address): Run
    {
        $analysed = $this->drive($this->accept($address));

        return $this->drive($this->service->confirm($analysed, []) ?? $this->fail('Not confirmed.'));
    }

    private function countRows(string $sql): int
    {
        return (int) $this->pdo->query($sql)->fetchColumn();
    }

    private function eventCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM calendar_events')->fetchColumn();
    }

    /**
     * @return array{0: mixed, 1: mixed, 2: mixed, 3: mixed}
     */
    private function when(string $title): array
    {
        $statement = $this->pdo->prepare(
            'SELECT start_date, end_date, start_time, end_time FROM calendar_events WHERE title = ?'
        );
        $statement->execute([$title]);
        $row = $statement->fetch(\PDO::FETCH_NUM) ?: $this->fail('No event ' . $title);

        return [$row[0], $row[1], $row[2], $row[3]];
    }
}
