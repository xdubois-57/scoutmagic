<?php

declare(strict_types=1);

namespace Tests\Modules\Attestations\Service;

use Core\Database\Connection;
use Core\File\EncryptedFileStorageService;
use Core\File\FileRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Modules\Attestations\Repository\BatchLineRepository;
use Modules\Attestations\Repository\BatchRepository;
use Modules\Attestations\Repository\MemberNameRepository;
use Modules\Attestations\Service\AttestationPdfReader;
use Modules\Attestations\Service\AttestationPdfSplitter;
use Modules\Attestations\Service\BatchDepositService;
use Modules\Attestations\Service\AttestationsException;
use Modules\Attestations\Value\AttestationCategory;
use Modules\Attestations\Value\LineCheck;
use Modules\Attestations\Value\MatchState;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Smalot\PdfParser\Parser;
use Tests\DatabaseTestHelper;
use Tests\Modules\Attestations\AttestationsTestHelper;
use Tests\Support\StubbornEncryptedFileStorage;

/**
 * Depositing the golden fixture, end to end: read, cut, store, write.
 *
 * The properties asserted here are the ones a batch cannot be wrong about.
 * Each piece holds ITS pages; a piece with a member is owner-scoped from the
 * moment it exists; a refusal leaves nothing at all behind.
 */
#[Group('database')]
class BatchDepositServiceTest extends TestCase
{
    private \PDO $pdo;
    private string $storageRoot;
    private BatchDepositService $service;
    private BatchRepository $batches;
    private BatchLineRepository $lines;
    private FileRepository $files;
    private EncryptedFileStorageService $fileStorage;
    private int $scoutYearId;

    /** @var array<string, int> surname => members.id */
    private array $memberIds = [];

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        AttestationsTestHelper::createTables($this->pdo);
        $this->storageRoot = AttestationsTestHelper::createStorageRoot();
        $this->scoutYearId = AttestationsTestHelper::createScoutYear($this->pdo);

        $connection = Connection::withPdo($this->pdo);
        $encryption = AttestationsTestHelper::encryption();

        $this->files = new FileRepository($this->pdo);
        $this->fileStorage = new EncryptedFileStorageService($this->files, $encryption, $this->storageRoot);
        $this->batches = new BatchRepository($connection);
        $this->lines = new BatchLineRepository($connection, $encryption);

        $this->service = new BatchDepositService(
            $connection,
            $this->batches,
            $this->lines,
            new MemberNameRepository($connection, $encryption),
            new AttestationPdfReader(),
            new AttestationPdfSplitter(),
            $this->fileStorage,
            new JournalService(new JournalRepository($this->pdo)),
            AttestationsTestHelper::functionResolver($this->pdo)
        );

        $this->seedRoster();
    }

    protected function tearDown(): void
    {
        AttestationsTestHelper::removeDirectory($this->storageRoot);
    }

    /** The unit the golden fixture assumes: four names known, one to two people. */
    private function seedRoster(): void
    {
        $scout = AttestationsTestHelper::createFunction($this->pdo, 'SCOUT', 'Scout');
        $leader = AttestationsTestHelper::createFunction($this->pdo, 'ANIM', 'Animateur', 'chief');

        $this->memberIds['vandenbrande'] = AttestationsTestHelper::createMemberWithFunction(
            $this->pdo, $this->scoutYearId, 'Margaux', 'Vandenbrande', $scout
        );
        $this->memberIds['meunier'] = AttestationsTestHelper::createMemberWithFunction(
            $this->pdo, $this->scoutYearId, 'Sacha', 'Meunier', $scout
        );
        $this->memberIds['roskam'] = AttestationsTestHelper::createMemberWithFunction(
            $this->pdo, $this->scoutYearId, 'Timéo', 'Roskam', $leader
        );
        $this->memberIds['herremans_a'] = AttestationsTestHelper::createMemberWithFunction(
            $this->pdo, $this->scoutYearId, 'Zoé', 'Herremans', $scout
        );
        $this->memberIds['herremans_b'] = AttestationsTestHelper::createMemberWithFunction(
            $this->pdo, $this->scoutYearId, 'Zoé', 'Herremans', $scout
        );
        // « Camille Delacroix » is deliberately unknown to the site.
    }

    private function deposit(?string $path = null, ?BatchDepositService $service = null): int
    {
        return ($service ?? $this->service)->deposit(
            $path ?? AttestationsTestHelper::goldenFixturePath(),
            $this->scoutYearId,
            AttestationCategory::Tax,
            'Attestation fiscale 2025',
            7
        );
    }

    public function testTheBatchRecordsWhatWasReadOffTheFile(): void
    {
        $batch = $this->batches->findById($this->deposit());

        $this->assertNotNull($batch);
        $this->assertSame(10, $batch->pageCount);
        $this->assertSame(2, $batch->pagesPerDocument);
        $this->assertSame(5, $batch->documentCount);
        $this->assertSame(AttestationCategory::Tax, $batch->category);
        $this->assertSame(7, $batch->createdBy);
    }

    public function testOneLinePerCertificateInPageOrder(): void
    {
        $lines = $this->lines->findByBatch($this->deposit());

        $this->assertCount(5, $lines);
        $this->assertSame([1, 2, 3, 4, 5], array_map(static fn($l): int => $l->position, $lines));
        $this->assertSame(
            ['1–2', '3–4', '5–6', '7–8', '9–10'],
            array_map(static fn($l): string => $l->pageRangeLabel(), $lines)
        );
    }

    public function testEachLineCarriesTheNameAsPrinted(): void
    {
        $lines = $this->lines->findByBatch($this->deposit());

        $this->assertSame('VANDENBRANDE Margaux', $lines[0]->readName);
        $this->assertSame('Camille DELACROIX', $lines[4]->readName);
    }

    /**
     * The name is a natural person's and is stored as a BLOB, decrypted
     * only in the repository (SECURITY.md §5). Reading the column directly
     * must therefore never give the name back.
     */
    public function testThePrintedNameIsEncryptedAtRest(): void
    {
        $this->deposit();

        $stored = $this->pdo->query('SELECT read_name_encrypted FROM attestation_batch_lines')
            ->fetchAll(\PDO::FETCH_COLUMN);

        foreach ($stored as $value) {
            $this->assertIsString($value);
            $this->assertStringNotContainsString('VANDENBRANDE', $value);
            $this->assertStringNotContainsString('Margaux', $value);
        }
    }

    public function testTheThreeMatchStatesAreRecorded(): void
    {
        $lines = $this->lines->findByBatch($this->deposit());

        $this->assertSame(MatchState::Matched, $lines[0]->state);
        $this->assertSame($this->memberIds['vandenbrande'], $lines[0]->memberId);

        $this->assertSame(MatchState::Ambiguous, $lines[3]->state);
        $this->assertNull($lines[3]->memberId);
        $this->assertSame(
            [$this->memberIds['herremans_a'], $this->memberIds['herremans_b']],
            $lines[3]->candidateMemberIds
        );

        $this->assertSame(MatchState::Unmatched, $lines[4]->state);
        $this->assertNull($lines[4]->memberId);
        $this->assertSame([], $lines[4]->candidateMemberIds);
    }

    /**
     * Issue #1931 from the outside: certificates of unequal length are stored
     * each with its own pages, the one whose pages name two members is a
     * conflict that keeps both candidates and is not ticked, and the batch
     * records the usual length. The first one's annex names nobody, so it is
     * not ticked either (issue #2036).
     */
    public function testCertificatesOfUnequalLengthAreStoredWholeAndAConflictIsNotTicked(): void
    {
        $path = AttestationsTestHelper::writeTemporaryPdf([
            ['ATTESTATION FISCALE', 'VANDENBRANDE Margaux'],
            ['ANNEXE', 'suite'],
            ['ATTESTATION FISCALE', 'Sacha MEUNIER'],
            ['ATTESTATION FISCALE', 'Timéo ROSKAM'],
            ['ANNEXE', 'Sacha MEUNIER'],
        ]);

        try {
            $batchId = $this->deposit($path);
            $lines = $this->lines->findByBatch($batchId);
            $batch = $this->batches->findById($batchId);

            $this->assertNotNull($batch);
            $this->assertSame(5, $batch->pageCount);
            $this->assertSame(2, $batch->pagesPerDocument);
            $this->assertSame(['1–2', '3', '4–5'], array_map(
                static fn($line): string => $line->pageRangeLabel(),
                $lines
            ));

            $this->assertSame(MatchState::Matched, $lines[0]->state);
            $this->assertFalse($lines[0]->isSelected);
            $this->assertSame(LineCheck::UnnamedPage, $lines[0]->check);
            $this->assertSame(2, $lines[0]->checkPage);
            $this->assertSame(MatchState::Matched, $lines[1]->state);
            $this->assertTrue($lines[1]->isSelected);
            $this->assertNull($lines[1]->check);

            $this->assertSame(MatchState::Conflict, $lines[2]->state);
            $this->assertNull($lines[2]->memberId);
            $this->assertFalse($lines[2]->isSelected);
            $this->assertSame(
                [$this->memberIds['meunier'], $this->memberIds['roskam']],
                $lines[2]->candidateMemberIds
            );
            $this->assertSame('Timéo ROSKAM / Sacha MEUNIER', $lines[2]->readName);
        } finally {
            @unlink($path);
        }
    }

    /**
     * The shapes of issue #2036: a page that opens no certificate and names
     * nobody the site knows is swallowed by the one before it. The line keeps
     * its member, says which page to look at, and is not ticked.
     *
     * @param list<list<string>|null> $pages
     */
    #[DataProvider('swallowedPages')]
    public function testALineThatSwallowedAPageIsNotTicked(array $pages, LineCheck $check, ?int $checkPage): void
    {
        $path = AttestationsTestHelper::writeTemporaryPdf($pages);

        try {
            $line = $this->lines->findByBatch($this->deposit($path))[0];
        } finally {
            @unlink($path);
        }

        $this->assertNotNull($line->memberId);
        $this->assertFalse($line->isSelected);
        $this->assertSame($check, $line->check);
        $this->assertSame($checkPage, $line->checkPage);
        // Nobody's until a person has kept it: the pages may be another
        // family's, and the member's own must not be able to open them.
        $this->assertSame([null, 'admin'], $this->ownerAndFloor($line->fileId));

        // Ticked by hand after looking at it: the screen allows it.
        $this->lines->applySelection($line->batchId, [$line->id]);
        $this->assertTrue($this->lines->findByBatch($line->batchId)[0]->isSelected);
    }

    /**
     * Issue #2157: a page naming nobody between two that name the member. The
     * line is whole, so it is its owner's and ticked like any other animé's.
     */
    public function testALineItsFirstAndLastPagesNameIsTickedAndOwned(): void
    {
        $path = AttestationsTestHelper::writeTemporaryPdf([
            ['ATTESTATION FISCALE', 'VANDENBRANDE Margaux'],
            ['Une annexe propre à ce membre'],
            ['Nom : VANDENBRANDE', 'Prénom : Margaux'],
            ['ATTESTATION FISCALE', 'Timéo ROSKAM'],
        ]);

        try {
            $line = $this->lines->findByBatch($this->deposit($path))[0];
        } finally {
            @unlink($path);
        }

        $this->assertSame('1–3', $line->pageRangeLabel());
        $this->assertNull($line->check);
        $this->assertTrue($line->isSelected);
        $this->assertSame([$line->memberId, 'identified'], $this->ownerAndFloor($line->fileId));
    }

    /** @return array<string, array{0: list<list<string>|null>, 1: LineCheck, 2: int|null}> */
    public static function swallowedPages(): array
    {
        $first = ['ATTESTATION FISCALE', 'VANDENBRANDE Margaux'];
        $last = ['ATTESTATION FISCALE', 'Timéo ROSKAM'];

        return [
            'an unknown person, no marker' => [
                [$first, ['Attestation', 'MARTIN Alice'], $last],
                LineCheck::UnnamedPage,
                2,
            ],
            'a page without text' => [[$first, null, $last], LineCheck::UnreadablePage, 2],
            'a name inside a sentence' => [
                [$first, ['Nous certifions que Sacha Meunier a participé au camp.'], $last],
                LineCheck::UnnamedPage,
                2,
            ],
            'a second name the site does not know' => [
                [$first, ['VANDENBRANDE Margaux', 'MARTIN Alice'], $last],
                LineCheck::SeveralNames,
                2,
            ],
            // The mirror shape: the next certificate lost its marker, so the
            // swallowed page OPENS the line and the member is named later.
            'an unknown person on the first page' => [
                [['ATTESTATION FISCALE', 'MARTIN Alice'], ['Duplicata', ...$first], $last],
                LineCheck::UnnamedPage,
                1,
            ],
            'a first page naming nobody where the others do' => [
                [
                    ['ATTESTATION FISCALE', 'Nous certifions que Zoé a participé au camp.'],
                    ['Duplicata', ...$first],
                    $last,
                ],
                LineCheck::UnnamedPage,
                1,
            ],
            'a cover letter before the first certificate' => [
                [['Chers parents,', 'Les Scouts'], $first, ['ATTESTATION FISCALE', 'MARTIN Alice']],
                LineCheck::SingleDocument,
                null,
            ],
        ];
    }

    /**
     * Issue #2126 from the outside: a page every certificate carries holds
     * nobody back. The lines are ticked, each certificate belongs to its
     * member at once, and the common page is still in every cut, in its place.
     */
    public function testCertificatesSharingACommonPageAreReadyAndKeepIt(): void
    {
        $pages = [];
        foreach (['VANDENBRANDE Margaux', 'Sacha MEUNIER', 'Timéo ROSKAM'] as $name) {
            array_push($pages, ['Chers parents,', $name], ['Cadre I', 'Organisme'], ['Cadre II', $name]);
        }
        $path = AttestationsTestHelper::writeTemporaryPdf($pages);

        try {
            $lines = $this->lines->findByBatch($this->deposit($path));
        } finally {
            @unlink($path);
        }

        $this->assertCount(3, $lines);
        // The third is an animateur's: ready, and not ticked in advance.
        $this->assertSame([true, true, false], array_map(static fn($line): bool => $line->isSelected, $lines));
        foreach ($lines as $line) {
            $this->assertNull($line->check);
            $this->assertSame([$line->memberId, 'identified'], $this->ownerAndFloor($line->fileId));
        }

        $cut = (new Parser())->parseContent($this->fileStorage->retrieve((int) $lines[1]->fileId));
        $this->assertSame(
            ['Chers parents,', 'Cadre I', 'Cadre II'],
            array_map(static fn($page): string => $page->getTextArray()[0], $cut->getPages())
        );

        $context = $this->pdo->query(
            "SELECT context FROM event_log WHERE event_type = 'attestation_batch_created'"
        )->fetchColumn();
        $this->assertSame(3, json_decode((string) $context, true)['common_pages']);
    }

    /** A member assigned by hand to a held-back line does not tick it. */
    public function testAssigningAMemberDoesNotTickAHeldBackLine(): void
    {
        $path = AttestationsTestHelper::writeTemporaryPdf([
            ['ATTESTATION FISCALE', 'MARTIN Alice'],
            null,
            ['ATTESTATION FISCALE', 'Timéo ROSKAM'],
        ]);

        try {
            $batchId = $this->deposit($path);
        } finally {
            @unlink($path);
        }

        $line = $this->lines->findByBatch($batchId)[0];
        $this->assertNull($line->memberId);
        $this->lines->assignMember($line->id, $this->memberIds['meunier'], true);

        $assigned = $this->lines->findByBatch($batchId)[0];
        $this->assertSame($this->memberIds['meunier'], $assigned->memberId);
        $this->assertFalse($assigned->isSelected);
    }

    /** A line with no destination is never offered as one that will be distributed. */
    public function testALineWithNoMemberIsNotSelected(): void
    {
        $lines = $this->lines->findByBatch($this->deposit());

        $this->assertTrue($lines[0]->isSelected);
        $this->assertFalse($lines[3]->isSelected);
        $this->assertFalse($lines[4]->isSelected);
    }

    /**
     * The property this whole module exists for: each stored piece holds
     * ITS pages and nobody else's.
     */
    public function testEachStoredCertificateHoldsOnlyItsOwnPages(): void
    {
        $lines = $this->lines->findByBatch($this->deposit());
        $surnames = ['VANDENBRANDE', 'MEUNIER', 'ROSKAM', 'HERREMANS', 'DELACROIX'];

        foreach ($lines as $index => $line) {
            $text = (new Parser())->parseContent($this->fileStorage->retrieve($line->fileId))->getText();

            $this->assertStringContainsString($surnames[$index], $text);
            foreach ($surnames as $otherIndex => $other) {
                if ($otherIndex !== $index) {
                    $this->assertStringNotContainsString($other, $text);
                }
            }
        }
    }

    /**
     * Owner-scoped from the instant it exists, not from the instant
     * somebody publishes it. A piece with no member yet is owned by nobody,
     * which the fail-closed guard reads as "reachable by nobody"
     * (ARCHITECTURE.md §8.3) — the safe direction while a decision is
     * pending.
     */
    public function testAMatchedCertificateIsOwnerScopedAndAnUnresolvedOneIsNot(): void
    {
        $lines = $this->lines->findByBatch($this->deposit());

        $matched = $this->files->findById($lines[0]->fileId);
        $this->assertNotNull($matched);
        $this->assertSame($this->memberIds['vandenbrande'], $matched->ownerMemberId);
        $this->assertTrue($matched->encrypted);
        // `identified`, not `admin`: the guard wants the role floor AND
        // the ownership match, so an admin floor would lock out the family
        // the certificate belongs to and grant the staff nothing.
        $this->assertSame('identified', $matched->roleMin);

        $ambiguous = $this->files->findById($lines[3]->fileId);
        $this->assertNotNull($ambiguous);
        $this->assertNull($ambiguous->ownerMemberId);
    }

    /** Never written to disk in plaintext — these are the most nominative documents the site holds. */
    public function testTheStoredBytesAreNotAReadablePdf(): void
    {
        $lines = $this->lines->findByBatch($this->deposit());
        $record = $this->files->findById($lines[0]->fileId);

        $this->assertNotNull($record);
        $onDisk = (string) file_get_contents($this->storageRoot . '/' . $record->relativePath);

        $this->assertStringStartsNotWith('%PDF', $onDisk);
        $this->assertStringNotContainsString('VANDENBRANDE', $onDisk);
    }

    /** The file name travels; it carries the batch's label and nobody's name. */
    public function testTheStoredFileNameNamesNobody(): void
    {
        $lines = $this->lines->findByBatch($this->deposit());
        $record = $this->files->findById($lines[0]->fileId);

        $this->assertNotNull($record);
        $this->assertSame('attestation-fiscale-2025-1.pdf', $record->originalName);
    }

    /**
     * The guard rail, from the outside: a refusal produces no batch, no
     * line and — the one that would be invisible — no orphan file on disk.
     */
    public function testARefusedFileLeavesNothingBehind(): void
    {
        $path = sys_get_temp_dir() . '/attestations_not_pdf_' . bin2hex(random_bytes(4)) . '.pdf';
        file_put_contents($path, 'Ceci n\'est pas un PDF.');

        try {
            $this->expectException(AttestationsException::class);
            $this->deposit($path);
        } finally {
            @unlink($path);

            $this->assertSame([], $this->batches->findRecent());
            $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM files')->fetchColumn());
            $this->assertSame([], glob($this->storageRoot . '/attestations/documents/*') ?: []);
        }
    }

    /**
     * The failure that would otherwise be invisible: the cut succeeded, the
     * pieces are on disk, and the database write then failed. The batch and
     * its lines go with the transaction — the certificates must go too, or
     * the disk keeps nominative documents nothing points at.
     *
     * The line table is dropped to make the write fail deterministically,
     * which is what a schema half-migrated, a full disk or a lost
     * connection would do at that exact point.
     */
    public function testAFailedDatabaseWriteTakesTheAlreadyCutCertificatesWithIt(): void
    {
        $this->pdo->exec('DROP TABLE attestation_batch_lines');

        try {
            $this->deposit();
            $this->fail('The deposit must fail once its lines cannot be written.');
        } catch (\Throwable) {
            // The exception itself is the database's; what matters is what
            // it left behind.
        }

        $this->assertSame([], $this->batches->findRecent());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM files')->fetchColumn());
        $this->assertSame([], glob($this->storageRoot . '/attestations/documents/*') ?: []);
    }

    /**
     * The cleanup after a failed write is itself refused for one
     * certificate: that refusal must not replace the failure the caller is
     * owed, and the other certificates are still taken away.
     */
    public function testACertificateThatCannotBeDiscardedDoesNotMaskTheFailureOrStopTheCleanup(): void
    {
        $this->pdo->exec('DROP TABLE attestation_batch_lines');
        $this->pdo->exec(
            "CREATE TRIGGER keep_first_file BEFORE DELETE ON files
             WHEN OLD.id = (SELECT MIN(id) FROM files)
             BEGIN SELECT RAISE(ABORT, 'suppression refusée'); END"
        );

        try {
            $this->deposit();
            $this->fail('The deposit must fail once its lines cannot be written.');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('attestation_batch_lines', $e->getMessage());
            $this->assertStringNotContainsString('suppression refusée', $e->getMessage());
        }

        $this->assertSame([], $this->batches->findRecent());
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM files')->fetchColumn());
        $this->assertSame([], glob($this->storageRoot . '/attestations/documents/*') ?: []);
    }

    /**
     * The disk refuses to remove the certificates the failed write left
     * behind (issue #1705): the caller still gets the database's failure,
     * the `files` records are kept so the bytes stay findable, and none of
     * them can be downloaded by the family they were scoped to.
     */
    public function testCertificatesTheDiskKeepsAfterAFailedWriteAreLockedNotServed(): void
    {
        $connection = Connection::withPdo($this->pdo);
        $encryption = AttestationsTestHelper::encryption();
        $service = new BatchDepositService(
            $connection,
            $this->batches,
            $this->lines,
            new MemberNameRepository($connection, $encryption),
            new AttestationPdfReader(),
            new AttestationPdfSplitter(),
            new StubbornEncryptedFileStorage($this->files, $encryption, $this->storageRoot),
            new JournalService(new JournalRepository($this->pdo)),
            AttestationsTestHelper::functionResolver($this->pdo)
        );
        $this->pdo->exec('DROP TABLE attestation_batch_lines');

        try {
            $this->deposit(null, $service);
            $this->fail('The deposit must fail once its lines cannot be written.');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('attestation_batch_lines', $e->getMessage());
        }

        $roles = $this->pdo->query('SELECT DISTINCT role_min FROM files')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(['superadmin'], $roles);
    }

    /** Counters, never names: the journal must not become a copy of the roster. */
    public function testTheJournalEntryCarriesCountsAndNoName(): void
    {
        $this->deposit();

        $row = $this->pdo->query(
            "SELECT description, context FROM event_log WHERE event_type = 'attestation_batch_created'"
        )->fetch(\PDO::FETCH_ASSOC);

        $this->assertIsArray($row);
        $this->assertStringContainsString('5 attestations', (string) $row['description']);
        $this->assertStringNotContainsString('Vandenbrande', (string) $row['description']);
        $this->assertStringNotContainsString('Vandenbrande', (string) $row['context']);
        $this->assertStringNotContainsString('Margaux', (string) $row['context']);
    }

    /** @return array{0: int|null, 1: string} */
    private function ownerAndFloor(int $fileId): array
    {
        $stmt = $this->pdo->prepare('SELECT owner_member_id, role_min FROM files WHERE id = ?');
        $stmt->execute([$fileId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return [$row['owner_member_id'] === null ? null : (int) $row['owner_member_id'], (string) $row['role_min']];
    }

    // --- what is ticked in advance (issue #2156) --------------------------

    /** Animés only: the golden fixture's third certificate is an animateur's. */
    public function testOnlyTheCertificatesOfAnimesAreTicked(): void
    {
        $batchId = $this->deposit();

        $this->assertSame(
            [true, true, false, false, false],
            array_map(static fn($line): bool => $line->isSelected, $this->lines->findByBatch($batchId))
        );
        $this->assertTrue($this->batches->findById($batchId)?->onlyAnimesTicked);
    }

    /** A role the site only guessed so far is not trusted with a tick. */
    public function testAFunctionWhoseRoleIsNotConfirmedIsNotTicked(): void
    {
        $this->pdo->exec("UPDATE functions SET confirmed = 0 WHERE desk_code = 'SCOUT'");

        foreach ($this->lines->findByBatch($this->deposit()) as $line) {
            $this->assertFalse($line->isSelected);
        }
    }

    /**
     * The same member twice, in two sections: each certificate follows the
     * section it names, so one is ticked and the other is not.
     */
    public function testEachCertificateFollowsTheSectionItNames(): void
    {
        $sectionA = AttestationsTestHelper::createSection($this->pdo, 'SV025E1', 'Troupe A');
        $sectionB = AttestationsTestHelper::createSection($this->pdo, 'SV025L1');
        $scout = (int) $this->pdo->query("SELECT id FROM functions WHERE desk_code = 'SCOUT'")->fetchColumn();
        $helper = AttestationsTestHelper::createFunction($this->pdo, 'CINT', 'Candidat intendant', 'intendant');
        $member = $this->memberIds['roskam'];
        AttestationsTestHelper::attachFunction($this->pdo, $member, $this->scoutYearId, $scout, $sectionA);
        AttestationsTestHelper::attachFunction($this->pdo, $member, $this->scoutYearId, $helper, $sectionB);

        $path = AttestationsTestHelper::writeTemporaryPdf([
            ['ATTESTATION FISCALE', 'Timéo ROSKAM', 'Section : SV025E1'],
            ['ATTESTATION FISCALE', 'Timéo ROSKAM', 'Section : SV025L1'],
            ['ATTESTATION FISCALE', 'Timéo ROSKAM'],
            ['ATTESTATION FISCALE', 'Sacha MEUNIER', 'Section : SV025B9'],
        ]);
        try {
            $lines = $this->lines->findByBatch($this->deposit($path));
        } finally {
            @unlink($path);
        }

        $this->assertSame(
            ['SV025E1', 'SV025L1', null, 'SV025B9'],
            array_map(static fn($line): ?string => $line->section()->code, $lines)
        );
        $this->assertSame(
            [true, false, false, false],
            array_map(static fn($line): bool => $line->isSelected, $lines)
        );
        // The section decides nothing about the person or the file.
        $this->assertSame([$this->memberIds['meunier'], 'identified'], $this->ownerAndFloor($lines[3]->fileId));
    }
}
