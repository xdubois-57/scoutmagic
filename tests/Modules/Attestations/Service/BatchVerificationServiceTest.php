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
use Modules\Attestations\Service\AttestationsException;
use Modules\Attestations\Service\BatchDepositService;
use Modules\Attestations\Service\BatchVerificationService;
use Modules\Attestations\Value\AttestationCategory;
use Modules\Attestations\Value\LineCheck;
use Modules\Attestations\Value\MatchState;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Attestations\AttestationsTestHelper;
use Tests\Support\StubbornEncryptedFileStorage;

/**
 * The two decisions the verification screen commits.
 *
 * Both are irreversible in the direction that matters — a discarded line
 * takes its bytes with it, and the original file is already gone — so the
 * server-side checks are the subject here, not the screen's own guards.
 */
#[Group('database')]
class BatchVerificationServiceTest extends TestCase
{
    private \PDO $pdo;
    private string $storageRoot;
    private BatchVerificationService $service;
    private BatchRepository $batches;
    private BatchLineRepository $lines;
    private FileRepository $files;
    private EncryptedFileStorageService $fileStorage;
    private int $scoutYearId;
    private int $batchId;

    /** @var array<string, int> */
    private array $memberIds = [];

    /** @var array<string, int> */
    private array $lineIds = [];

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

        $this->service = new BatchVerificationService(
            $connection,
            $this->batches,
            $this->lines,
            $this->files,
            $this->fileStorage,
            new JournalService(new JournalRepository($this->pdo)),
            AttestationsTestHelper::functionResolver($this->pdo)
        );

        $this->seedBatch();
    }

    protected function tearDown(): void
    {
        AttestationsTestHelper::removeDirectory($this->storageRoot);
    }

    /**
     * Three lines: one matched outright, one ambiguous between two
     * homonyms, one nobody carries.
     */
    private function seedBatch(): void
    {
        $this->memberIds['margaux'] = AttestationsTestHelper::createMember(
            $this->pdo, $this->scoutYearId, 'Margaux', 'Vandenbrande'
        );
        $this->memberIds['zoe_a'] = AttestationsTestHelper::createMember(
            $this->pdo, $this->scoutYearId, 'Zoé', 'Herremans'
        );
        $this->memberIds['zoe_b'] = AttestationsTestHelper::createMember(
            $this->pdo, $this->scoutYearId, 'Zoé', 'Herremans'
        );
        $this->memberIds['outsider'] = AttestationsTestHelper::createMember(
            $this->pdo, $this->scoutYearId, 'Basile', 'Herremans'
        );

        $this->batchId = $this->batches->create(
            $this->scoutYearId,
            AttestationCategory::Tax,
            'Attestation fiscale 2025',
            6,
            2,
            3,
            1
        );

        $this->lineIds['matched'] = $this->lines->create(
            $this->batchId, 1, 1, 2, 'VANDENBRANDE Margaux',
            $this->memberIds['margaux'], MatchState::Matched, $this->storeCertificate($this->memberIds['margaux'])
        );
        $this->lineIds['ambiguous'] = $this->lines->create(
            $this->batchId, 2, 3, 4, 'HERREMANS Zoé',
            null, MatchState::Ambiguous, $this->storeCertificate(null),
            [$this->memberIds['zoe_a'], $this->memberIds['zoe_b']]
        );
        $this->lineIds['unmatched'] = $this->lines->create(
            $this->batchId, 3, 5, 6, 'DELACROIX Camille',
            null, MatchState::Unmatched, $this->storeCertificate(null)
        );
    }

    private function storeCertificate(?int $ownerMemberId): int
    {
        return $this->fileStorage->store(
            '%PDF-1.4 fake',
            'application/pdf',
            'attestation.pdf',
            'attestations/documents',
            $ownerMemberId === null
                ? BatchDepositService::FILE_ROLE_MIN_UNOWNED
                : BatchDepositService::FILE_ROLE_MIN_OWNED,
            'attestations',
            null,
            $ownerMemberId
        );
    }

    // --- assigning a member ---------------------------------------------

    public function testResolvingAnAmbiguityAttachesTheMemberAndDropsTheCandidates(): void
    {
        $this->service->assignMember($this->batchId, $this->lineIds['ambiguous'], $this->memberIds['zoe_b']);

        $line = $this->lines->findById($this->lineIds['ambiguous']);

        $this->assertNotNull($line);
        $this->assertSame($this->memberIds['zoe_b'], $line->memberId);
        $this->assertSame(MatchState::Matched, $line->state);
        $this->assertSame([], $line->candidateMemberIds);
        $this->assertFalse($line->isSelected, 'no function that year: nothing says it is an animé\'s');
    }

    /** The rule of the deposit, applied to the member just chosen (issue #2156). */
    public function testAResolvedLineIsTickedForAnAnimeAndForNobodyElse(): void
    {
        $scout = AttestationsTestHelper::createFunction($this->pdo, 'SCOUT', 'Scout');
        $leader = AttestationsTestHelper::createFunction($this->pdo, 'ANIM', 'Animateur', 'chief');
        AttestationsTestHelper::attachFunction(
            $this->pdo, $this->memberIds['zoe_a'], $this->scoutYearId, $scout, null, true
        );
        AttestationsTestHelper::attachFunction(
            $this->pdo, $this->memberIds['zoe_b'], $this->scoutYearId, $leader, null, true
        );
        $second = $this->lines->create(
            $this->batchId, 4, 7, 8, 'HERREMANS Zoé',
            null, MatchState::Ambiguous, $this->storeCertificate(null),
            [$this->memberIds['zoe_a'], $this->memberIds['zoe_b']]
        );

        $this->service->assignMember($this->batchId, $this->lineIds['ambiguous'], $this->memberIds['zoe_a']);
        $this->service->assignMember($this->batchId, $second, $this->memberIds['zoe_b']);

        $this->assertTrue($this->lines->findById($this->lineIds['ambiguous'])?->isSelected);
        $this->assertFalse($this->lines->findById($second)?->isSelected);
    }

    /** Ticks are kept as given, nothing is deleted, and no member means no tick. */
    public function testSavingTheTicksKeepsEveryLine(): void
    {
        $this->service->saveSelection($this->batchId, [$this->lineIds['unmatched']]);

        $this->assertCount(3, $this->lines->findByBatch($this->batchId));
        $this->assertFalse($this->lines->findById($this->lineIds['matched'])?->isSelected);
        $this->assertFalse($this->lines->findById($this->lineIds['unmatched'])?->isSelected);

        $this->service->saveSelection($this->batchId, [$this->lineIds['matched']]);
        $this->assertTrue($this->lines->findById($this->lineIds['matched'])?->isSelected);
    }

    public function testTheTicksOfAPublishedBatchAreNotTouched(): void
    {
        $this->pdo->exec("UPDATE attestation_batches SET status = 'published'");

        try {
            $this->service->saveSelection($this->batchId, []);
            $this->fail('A published batch takes no decision.');
        } catch (AttestationsException) {
            $this->assertTrue($this->lines->findById($this->lineIds['matched'])?->isSelected);
        }
    }

    /**
     * Two requests resolving one line onto different candidates at once: both
     * passed the draft and candidate checks, only the first write may land,
     * and the second must be told so — otherwise it would go on to hand the
     * file to a member the line does not name.
     */
    public function testAResolvedLineCannotBeResolvedAgainOntoAnotherCandidate(): void
    {
        $lineId = $this->lineIds['ambiguous'];

        $this->assertTrue($this->lines->assignMember($lineId, $this->memberIds['zoe_a'], true));
        $this->assertFalse($this->lines->assignMember($lineId, $this->memberIds['zoe_b'], true));

        $this->assertSame($this->memberIds['zoe_a'], $this->lines->findById($lineId)?->memberId);
    }

    /**
     * The certificate becomes readable by its family the moment the line
     * has one — not later, at publication.
     */
    public function testResolvingALineOwnerScopesItsCertificate(): void
    {
        $line = $this->lines->findById($this->lineIds['ambiguous']);
        $this->assertNotNull($line);
        $this->assertNull($this->files->findById($line->fileId)?->ownerMemberId);

        $this->service->assignMember($this->batchId, $this->lineIds['ambiguous'], $this->memberIds['zoe_a']);

        $this->assertSame(
            $this->memberIds['zoe_a'],
            $this->files->findById($line->fileId)?->ownerMemberId
        );
    }

    /**
     * Except on a line held back for a check (issue #2036): its pages may be
     * another family's, so the certificate stays nobody's until published.
     */
    public function testResolvingAHeldBackLineLeavesItsCertificateUnowned(): void
    {
        $fileId = $this->storeCertificate(null);
        $lineId = $this->lines->create(
            $this->batchId,
            4,
            7,
            8,
            'HERREMANS Zoé',
            null,
            MatchState::Ambiguous,
            $fileId,
            [$this->memberIds['zoe_a'], $this->memberIds['zoe_b']],
            LineCheck::UnnamedPage,
            8
        );

        $this->service->assignMember($this->batchId, $lineId, $this->memberIds['zoe_a']);

        $file = $this->files->findById($fileId);
        $this->assertNull($file?->ownerMemberId);
        $this->assertSame(BatchDepositService::FILE_ROLE_MIN_UNOWNED, $file?->roleMin);
        $this->assertFalse($this->lines->findById($lineId)?->isSelected);
    }

    /**
     * And the floor comes down with it. `FileAccessGuard` checks the role
     * floor AND the ownership match independently, so a certificate left at
     * the strict floor it carried while unowned would stay unreadable by
     * the very family it has just been attached to.
     */
    public function testResolvingALineAlsoLowersTheFloorToOneAFamilyCanReach(): void
    {
        $line = $this->lines->findById($this->lineIds['ambiguous']);
        $this->assertNotNull($line);
        $this->assertSame(
            BatchDepositService::FILE_ROLE_MIN_UNOWNED,
            $this->files->findById($line->fileId)?->roleMin
        );

        $this->service->assignMember($this->batchId, $this->lineIds['ambiguous'], $this->memberIds['zoe_a']);

        $this->assertSame(
            BatchDepositService::FILE_ROLE_MIN_OWNED,
            $this->files->findById($line->fileId)?->roleMin
        );
    }

    /**
     * The check that keeps a certificate out of the wrong family's hands.
     * A member id in a request body is a request, never an authority: this
     * one is a real member, of the same surname, and was simply never
     * offered for this line.
     */
    public function testAMemberWhoWasNeverACandidateIsRefused(): void
    {
        try {
            $this->service->assignMember($this->batchId, $this->lineIds['ambiguous'], $this->memberIds['outsider']);
            $this->fail('A member who was never a candidate must be refused.');
        } catch (AttestationsException $e) {
            $this->assertStringContainsString('proposé', $e->getMessage());
        }

        $this->assertNull($this->lines->findById($this->lineIds['ambiguous'])?->memberId);
    }

    /** An unmatched line has no candidates at all, so nothing can be assigned to it. */
    public function testAnUnmatchedLineTakesNobody(): void
    {
        $this->expectException(AttestationsException::class);
        $this->service->assignMember($this->batchId, $this->lineIds['unmatched'], $this->memberIds['margaux']);
    }

    public function testALineOfAnotherBatchIsRefused(): void
    {
        $otherBatch = $this->batches->create(
            $this->scoutYearId, AttestationCategory::Other, 'Autre lot', 2, 2, 1, null
        );

        $this->expectException(AttestationsException::class);
        $this->service->assignMember($otherBatch, $this->lineIds['ambiguous'], $this->memberIds['zoe_a']);
    }

    // --- committing the selection ---------------------------------------

    public function testUncheckedLinesAreDeletedRowsAndBytesAlike(): void
    {
        $discardedLine = $this->lines->findById($this->lineIds['unmatched']);
        $this->assertNotNull($discardedLine);
        $keptRecord = $this->files->findById($discardedLine->fileId);
        $this->assertNotNull($keptRecord);
        $onDisk = $this->storageRoot . '/' . $keptRecord->relativePath;
        $this->assertFileExists($onDisk);

        $discarded = $this->service->commitSelection($this->batchId, [$this->lineIds['matched']]);

        $this->assertSame(2, $discarded);
        $this->assertCount(1, $this->lines->findByBatch($this->batchId));
        $this->assertNull($this->files->findById($discardedLine->fileId));
        $this->assertFileDoesNotExist($onDisk);
    }

    /**
     * The ticks, the deletion and the counters are one decision: a refusal
     * of the last write rolls the deletion back, and no certificate's bytes
     * are touched, since those go only once the rows are committed.
     */
    public function testARefusedSelectionDeletesNothingRowsOrBytes(): void
    {
        $discardedLine = $this->lines->findById($this->lineIds['unmatched']);
        $this->assertNotNull($discardedLine);
        $record = $this->files->findById($discardedLine->fileId);
        $this->assertNotNull($record);
        $this->pdo->exec(
            "CREATE TRIGGER refuse_selection BEFORE UPDATE ON attestation_batches
             BEGIN SELECT RAISE(ABORT, 'sélection refusée'); END"
        );

        try {
            $this->service->commitSelection($this->batchId, [$this->lineIds['matched']]);
            $this->fail('the refused write must reach the caller');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('sélection refusée', $e->getMessage());
        }

        $this->assertFalse($this->pdo->inTransaction());
        $this->assertCount(3, $this->lines->findByBatch($this->batchId));
        $this->assertNotNull($this->files->findById($discardedLine->fileId));
        $this->assertFileExists($this->storageRoot . '/' . $record->relativePath);
        $this->assertSame(
            0,
            (int) $this->pdo->query(
                "SELECT COUNT(*) FROM event_log WHERE event_type = 'attestation_batch_selection_committed'"
            )->fetchColumn()
        );
    }

    /**
     * A counter, never a list of names — that is the whole point of keeping
     * it: it answers « pourquoi 43 attestations pour 55 membres ? » without
     * keeping who the 12 were.
     */
    public function testTheBatchKeepsTheCountOfWhatWasDiscarded(): void
    {
        $this->service->commitSelection($this->batchId, [$this->lineIds['matched']]);

        $batch = $this->batches->findById($this->batchId);

        $this->assertNotNull($batch);
        $this->assertSame(1, $batch->documentCount);
        $this->assertSame(2, $batch->discardedCount);
    }

    /**
     * An unresolved line is left aside rather than blocking the whole
     * batch: a chef d'unité must not be stuck on a name Desk does not hold.
     * It goes with the rest, and the screen says so before they press.
     */
    public function testAnUnresolvedLineIsDiscardedRatherThanBlocking(): void
    {
        $discarded = $this->service->commitSelection(
            $this->batchId,
            [$this->lineIds['matched'], $this->lineIds['unmatched']]
        );

        // Two: the ambiguous one nobody ticked, and the unmatched one the
        // form tried to tick and the server refused.
        $this->assertSame(2, $discarded);

        $remaining = $this->lines->findByBatch($this->batchId);
        $this->assertCount(1, $remaining);
        $this->assertSame($this->lineIds['matched'], $remaining[0]->id);
    }

    /**
     * The browser only decides whether a box LOOKS tickable. A crafted body
     * naming an unresolved line must not make it distributable.
     */
    public function testTheServerRefusesToTickALineWithNoMember(): void
    {
        $this->lines->applySelection($this->batchId, [$this->lineIds['unmatched']]);

        $line = $this->lines->findById($this->lineIds['unmatched']);
        $this->assertNotNull($line);
        $this->assertFalse($line->isSelected);
    }

    public function testCommittingTwiceOnAnAlreadyCommittedBatchIsHarmless(): void
    {
        $this->service->commitSelection($this->batchId, [$this->lineIds['matched']]);
        $second = $this->service->commitSelection($this->batchId, [$this->lineIds['matched']]);

        $this->assertSame(0, $second);
        $this->assertCount(1, $this->lines->findByBatch($this->batchId));
    }

    public function testAnUnknownBatchIsRefused(): void
    {
        $this->expectException(AttestationsException::class);
        $this->service->commitSelection(4242, []);
    }

    public function testTheJournalRecordsCountsAndNoName(): void
    {
        $this->service->commitSelection($this->batchId, [$this->lineIds['matched']]);

        $row = $this->pdo->query(
            "SELECT description, context FROM event_log WHERE event_type = 'attestation_batch_selection_committed'"
        )->fetch(\PDO::FETCH_ASSOC);

        $this->assertIsArray($row);
        $this->assertStringContainsString('1 attestations retenues, 2 écartées', (string) $row['description']);
        $this->assertStringNotContainsString('Vandenbrande', (string) $row['context']);
    }

    /**
     * The rows are committed before the bytes go, so a discarded certificate
     * the disk will not release cannot undo the selection: its record stays
     * (issue #1705) and the journal says how many were kept, at a level
     * somebody will notice.
     */
    public function testADiscardedCertificateThatCannotBeRemovedIsKeptAndSaid(): void
    {
        $stubborn = new StubbornEncryptedFileStorage(
            $this->files, AttestationsTestHelper::encryption(), $this->storageRoot
        );
        $service = new BatchVerificationService(
            Connection::withPdo($this->pdo),
            $this->batches,
            $this->lines,
            $this->files,
            $stubborn,
            new JournalService(new JournalRepository($this->pdo)),
            AttestationsTestHelper::functionResolver($this->pdo)
        );
        $discardedLine = $this->lines->findById($this->lineIds['unmatched']);
        $this->assertNotNull($discardedLine);

        $result = $service->commitSelectionDetailed($this->batchId, [$this->lineIds['matched']]);

        $this->assertSame(['discarded' => 2, 'filesKept' => 2], $result);
        $this->assertCount(1, $this->lines->findByBatch($this->batchId));
        $record = $this->files->findById($discardedLine->fileId);
        $this->assertNotNull($record);
        $this->assertSame('superadmin', $record->roleMin, 'a discarded certificate is not served any more');
        $row = $this->pdo->query(
            "SELECT level, description, context FROM event_log
             WHERE event_type = 'attestation_batch_selection_committed'"
        )->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        $this->assertSame('warning', $row['level']);
        $this->assertStringContainsString('2 fichier(s) n\'ont pas pu être supprimés', (string) $row['description']);
        $this->assertSame(2, json_decode((string) $row['context'], true)['files_kept_count']);
    }
}
