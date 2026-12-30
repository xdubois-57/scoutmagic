<?php

declare(strict_types=1);

namespace Tests\Modules\Attestations\Controller;

use Core\Config\AppConfig;
use Core\Config\ScoutYearService;
use Core\Database\Connection;
use Core\File\EncryptedFileStorageService;
use Core\File\FileRepository;
use Core\Http\FrontController;
use Core\Http\Request;
use Core\Http\Router;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Modules\Attestations\Controller\BatchController;
use Modules\Attestations\Repository\BatchLineRepository;
use Modules\Attestations\Repository\BatchRepository;
use Modules\Attestations\Repository\MemberNameRepository;
use Core\Scheduler\SchedulerService;
use Modules\Attestations\Service\BatchPublicationService;
use Modules\Attestations\Service\BatchVerificationService;
use Modules\Attestations\Service\DuplicateDetector;
use Modules\Attestations\Value\AttestationCategory;
use Modules\Attestations\Value\MatchState;
use Modules\Attestations\Value\SectionMention;
use Core\Http\FlashMessage;
use Modules\Attestations\Value\BatchStatus;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Attestations\AttestationsTestHelper;
use Tests\TestTwig;
use Twig\Environment;

/**
 * The verification screen, rendered.
 *
 * What is pinned here is what the screen has to say out loud, because this
 * is the reader's only chance to catch anything: the name as printed beside
 * the member it was matched to, a row that cannot be ticked when it has no
 * destination, a bulk command whose label carries the number of rows it
 * will touch, and the two counters that answer two different questions.
 */
#[Group('database')]
class BatchControllerTest extends TestCase
{
    private \PDO $pdo;
    private Environment $twig;
    private string $storageRoot;
    private int $scoutYearId;
    private int $batchId;
    private BatchLineRepository $lines;
    private BatchRepository $batches;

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
        $this->twig = $this->buildTwig();

        $connection = Connection::withPdo($this->pdo);
        $this->batches = new BatchRepository($connection);
        $this->lines = new BatchLineRepository($connection, AttestationsTestHelper::encryption());

        $this->seedBatch();

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $_SESSION = [];
        AuthSession::login(1, 'chef-unite@test.be', 'admin');
    }

    protected function tearDown(): void
    {
        AuthSession::logout();
        $_SESSION = [];
        \Core\File\FilePublicIds::useRepository(null);
        AttestationsTestHelper::removeDirectory($this->storageRoot);
    }

    private function seedBatch(): void
    {
        $scout = AttestationsTestHelper::createFunction($this->pdo, 'SCOUT', 'Scout');
        $leader = AttestationsTestHelper::createFunction($this->pdo, 'ANIMU', "Animateur d'unité", 'chief');

        $this->memberIds['margaux'] = AttestationsTestHelper::createMemberWithFunction(
            $this->pdo, $this->scoutYearId, 'Margaux', 'Vandenbrande', $scout
        );
        $this->memberIds['xavier'] = AttestationsTestHelper::createMemberWithFunction(
            $this->pdo, $this->scoutYearId, 'Xavier', 'Dubois', $leader
        );
        $this->memberIds['zoe_a'] = AttestationsTestHelper::createMemberWithFunction(
            $this->pdo, $this->scoutYearId, 'Zoé', 'Herremans', $scout
        );
        $this->memberIds['zoe_b'] = AttestationsTestHelper::createMemberWithFunction(
            $this->pdo, $this->scoutYearId, 'Zoé', 'Herremans', $scout
        );

        $this->batchId = $this->batches->create(
            $this->scoutYearId, AttestationCategory::Tax, 'Attestation fiscale 2025', 8, 2, 4, 1
        );

        $this->lineIds['margaux'] = $this->lines->create(
            $this->batchId, 1, 1, 2, 'VANDENBRANDE Margaux',
            $this->memberIds['margaux'], MatchState::Matched, $this->createFile()
        );
        $this->lineIds['xavier'] = $this->lines->create(
            $this->batchId, 2, 3, 4, 'DUBOIS Xavier',
            $this->memberIds['xavier'], MatchState::Matched, $this->createFile()
        );
        $this->lineIds['ambiguous'] = $this->lines->create(
            $this->batchId, 3, 5, 6, 'HERREMANS Zoé',
            null, MatchState::Ambiguous, $this->createFile(),
            [$this->memberIds['zoe_a'], $this->memberIds['zoe_b']]
        );
        $this->lineIds['unmatched'] = $this->lines->create(
            $this->batchId, 4, 7, 8, 'DELACROIX Camille',
            null, MatchState::Unmatched, $this->createFile()
        );
    }

    private function createFile(): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO files (relative_path, original_name, mime_type, size_bytes, role_min)
             VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute(['a/' . bin2hex(random_bytes(6)), 'x.pdf', 'application/pdf', 10, 'admin']);

        return (int) $this->pdo->lastInsertId();
    }

    private function body(): string
    {
        return (string) preg_replace('/\s+/', ' ', (string) $this->frontController()
            ->handle(new Request('GET', '/admin/attestations/' . $this->batchId, [], [], [], []))
            ->getBody());
    }

    public function testTheScreenShowsTheNameAsPrintedBesideTheMemberItMatched(): void
    {
        $body = $this->body();

        $this->assertStringContainsString('VANDENBRANDE Margaux', $body);
        $this->assertStringContainsString('nom lu dans le PDF', $body);
        $this->assertStringContainsString('Margaux Vandenbrande', $body);
        // The badge shows the batch's scout year, which is the current one
        // — so the assertion asks for that rather than for a year spelled out.
        $this->assertStringContainsString(\Tests\DatabaseTestHelper::scoutYear()[0], $body);
    }

    /** Everything is distributed unless somebody says otherwise. */
    public function testAMatchedLineIsTickedByDefault(): void
    {
        $body = $this->body();

        $this->assertMatchesRegularExpression(
            '#value="' . $this->lineIds['margaux'] . '"[^>]*checked#',
            $body
        );
    }

    /**
     * A line with no member has no destination. The screen must not offer
     * it as one that will be distributed — and the server refuses it too,
     * which is the check that actually holds.
     */
    public function testALineWithNoMemberCannotBeTicked(): void
    {
        $body = $this->body();

        foreach (['ambiguous', 'unmatched'] as $key) {
            $this->assertMatchesRegularExpression(
                '#value="' . $this->lineIds[$key] . '"[^>]*disabled#',
                $body,
                $key
            );
        }
    }

    /**
     * A row with no member has no function either, so any function filter
     * would take it away — and it is exactly the row somebody still has to
     * deal with. The flag the script reads is rendered server-side.
     */
    public function testUnresolvedRowsAreMarkedAsAlwaysVisible(): void
    {
        $body = $this->body();

        $this->assertMatchesRegularExpression(
            '#data-line-id="' . $this->lineIds['ambiguous'] . '"[^>]*data-always-visible="1"#',
            $body
        );
        $this->assertMatchesRegularExpression(
            '#data-line-id="' . $this->lineIds['margaux'] . '"[^>]*data-always-visible="0"#',
            $body
        );
    }

    public function testEachMatchedRowCarriesItsMembersFunctionForTheFilter(): void
    {
        $body = $this->body();

        // `~` as the delimiter, not `#`: the escaped apostrophe the
        // template writes is `&#039;`, whose own `#` would end the pattern.
        $this->assertMatchesRegularExpression(
            '~data-line-id="' . $this->lineIds['xavier'] . '"[^>]*data-function="Animateur d&#039;unité"~',
            $body
        );
    }

    /**
     * The filter is a select bar in `multi` mode — the component for an
     * open-ended set coming from the database (design.md §1.4) — never a
     * row of chips, and it offers only functions somebody on screen holds.
     */
    public function testTheFunctionFilterIsAMultiSelectBarOfferingOnlyFunctionsInUse(): void
    {
        $body = $this->body();

        $this->assertStringContainsString('id="attestations-function-filter"', $body);
        $this->assertStringContainsString('data-mode="multi"', $body);
        $this->assertStringContainsString('Toutes les fonctions', $body);
        $this->assertStringContainsString('Animateur d&#039;unité', $body);
        $this->assertStringContainsString('Scout', $body);
    }

    /**
     * Two counters answering two different questions, and only the second
     * decides anything: how much of the batch is on screen, and how much of
     * it will be distributed.
     */
    public function testTheTwoCountersAreBothRendered(): void
    {
        $body = $this->body();

        $this->assertStringContainsString('id="attestations-visible-count"', $body);
        $this->assertStringContainsString('4 affichées sur 4', $body);
        $this->assertMatchesRegularExpression(
            '#id="attestations-selected-count"[^>]*>2<#',
            $body
        );
        $this->assertMatchesRegularExpression(
            '#id="attestations-pending-count"[^>]*>2<#',
            $body
        );
    }

    /**
     * The classic trap of this kind of screen: « tout désélectionner » on a
     * filtered page reads as the whole batch and touches part of it. The
     * label carries the number of rows the command will touch, and both
     * wordings are rendered server-side so the script invents no French.
     */
    public function testTheBulkCommandNamesTheNumberOfRowsItWillTouch(): void
    {
        $body = $this->body();

        $this->assertStringContainsString('data-select-label="Sélectionner les {n} lignes affichées"', $body);
        $this->assertStringContainsString('data-deselect-label="Désélectionner les {n} lignes affichées"', $body);
        // When some shown rows cannot be ticked, both figures (issue #2157).
        $this->assertStringContainsString(
            'data-select-part-label="Sélectionner {n} des {m} lignes affichées"',
            $body
        );
        $this->assertStringContainsString('data-none-label="Aucune ligne affichée à sélectionner"', $body);
    }

    public function testThePublishButtonAgreesWithTheNumberOfTickedLines(): void
    {
        $label = fn(): string => preg_match('#id="attestations-publish">(.*?)</button>#s', $this->body(), $found) === 1
            ? trim((string) preg_replace('/\\s+/', ' ', strip_tags($found[1])))
            : '';

        $this->assertSame('Publier 2 attestations', $label());

        $this->pdo->prepare('UPDATE attestation_batch_lines SET is_selected = 0')->execute();
        $this->assertSame('Publier 0 attestation', $label());
    }

    public function testAnAmbiguousLineOffersItsCandidatesAndNobodyElse(): void
    {
        $body = $this->body();

        $this->assertStringContainsString('Choisir un membre…', $body);
        $this->assertStringContainsString('Zoé Herremans', $body);
        $this->assertStringContainsString('Homonymie — plusieurs membres portent ce nom.', $body);
        // The two candidates, and not the other members of the batch.
        $this->assertMatchesRegularExpression(
            '#<option value="' . $this->memberIds['zoe_a'] . '"#',
            $body
        );
        $this->assertDoesNotMatchRegularExpression(
            '#name="member_id"[^>]*>.*<option value="' . $this->memberIds['xavier'] . '"#',
            $body
        );
    }

    public function testAnUnmatchedLineSaysSoAndOffersNobody(): void
    {
        $body = $this->body();

        $this->assertStringContainsString('Non apparié — aucun membre de ce nom.', $body);
        $this->assertStringContainsString('Aucun membre correspondant', $body);
    }

    public function testTheScreenWarnsThatUncheckedLinesAreDeleted(): void
    {
        $body = $this->body();

        $this->assertStringContainsString('Les lignes non cochées seront supprimées', $body);
        // Static template text, so Twig escapes nothing here.
        $this->assertStringContainsString("C'est votre seule occasion de vérifier", $body);
        // Issue #1095: the kept certificates stay downloadable from the
        // published batch, so the warning must not claim the opposite.
        $this->assertStringContainsString('les attestations conservées restent consultables', $body);
        $this->assertStringNotContainsString('ne peut plus être rouverte', $body);
    }

    /**
     * A printed name stored under a key the site no longer holds: the row
     * is still on screen, saying no name could be read, and the rest of
     * the batch reads as before.
     */
    public function testAnUnreadablePrintedNameKeepsItsRowAndSaysSo(): void
    {
        $otherKey = new \Core\Security\EncryptionService(str_repeat('c', 32), str_repeat('d', 32));
        $this->pdo->prepare('UPDATE attestation_batch_lines SET read_name_encrypted = ? WHERE id = ?')->execute([
            $otherKey->encrypt('DELACROIX Camille', BatchLineRepository::ENCRYPTION_CONTEXT),
            $this->lineIds['unmatched'],
        ]);

        $this->assertNull($this->lines->findById($this->lineIds['unmatched'])?->readName);
        $body = $this->body();
        $this->assertStringContainsString('Aucun nom lisible', $this->rowOf('unmatched', $body));
        $this->assertStringContainsString('VANDENBRANDE Margaux', $this->rowOf('margaux', $body));
    }

    public function testAnUnknownBatchIs404(): void
    {
        $response = $this->frontController()
            ->handle(new Request('GET', '/admin/attestations/4242', [], [], [], []));

        $this->assertSame(404, $response->getStatusCode());
    }

    // --- the two decisions, through the routes ---------------------------

    public function testResolvingAnAmbiguityThroughTheRouteRedirectsBackToTheBatch(): void
    {
        $response = $this->frontController()->handle(new Request(
            'POST',
            '/admin/attestations/' . $this->batchId . '/rattacher',
            [],
            [
                'line_id' => (string) $this->lineIds['ambiguous'],
                'member_id' => [$this->lineIds['ambiguous'] => (string) $this->memberIds['zoe_b']],
                '_csrf_token' => CsrfGuard::generateToken(),
            ],
            [],
            []
        ));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(
            '/admin/attestations/' . $this->batchId,
            (string) $response->getHeaders()['Location']
        );
        $this->assertSame(
            $this->memberIds['zoe_b'],
            $this->lines->findById($this->lineIds['ambiguous'])?->memberId
        );
    }

    /**
     * A member id the screen never offered for this line is refused with
     * the service's own sentence, and the line stays unresolved.
     */
    public function testAttachingAMemberWhoWasNeverProposedSaysSoAndChangesNothing(): void
    {
        $response = $this->frontController()->handle(new Request(
            'POST',
            '/admin/attestations/' . $this->batchId . '/rattacher',
            [],
            [
                'line_id' => (string) $this->lineIds['ambiguous'],
                'member_id' => [$this->lineIds['ambiguous'] => (string) $this->memberIds['margaux']],
                '_csrf_token' => CsrfGuard::generateToken(),
            ],
            [],
            []
        ));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/admin/attestations/' . $this->batchId, (string) $response->getHeaders()['Location']);
        $this->assertSame(
            [
                'type' => 'error',
                'message' => 'Ce membre n\'était pas proposé pour cette attestation. Rechargez la page et '
                    . 'choisissez parmi les membres affichés.',
            ],
            FlashMessage::get()
        );
        $this->assertNull($this->lines->findById($this->lineIds['ambiguous'])?->memberId);
    }

    /**
     * A publication the database refuses is not the module's own sentence:
     * the screen gives the generic one, and no member page receives a
     * document.
     */
    public function testAPublicationTheDatabaseRefusesShowsTheGenericSentence(): void
    {
        $this->pdo->exec(
            "CREATE TRIGGER refuse_documents BEFORE INSERT ON member_documents
             BEGIN SELECT RAISE(ABORT, 'document refusé'); END"
        );

        $response = $this->frontController()->handle(new Request(
            'POST',
            '/admin/attestations/' . $this->batchId . '/publier',
            [],
            ['line_ids' => [(string) $this->lineIds['margaux']], '_csrf_token' => CsrfGuard::generateToken()],
            [],
            []
        ));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/admin/attestations/' . $this->batchId, (string) $response->getHeaders()['Location']);
        $this->assertSame(
            ['type' => 'error', 'message' => 'La publication a échoué. Rechargez la page et réessayez.'],
            FlashMessage::get()
        );
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM member_documents')->fetchColumn());
        $this->assertSame(BatchStatus::Draft, $this->batches->findById($this->batchId)?->status);
    }

    public function testCommittingTheSelectionThroughTheRouteDeletesWhatWasNotTicked(): void
    {
        $response = $this->frontController()->handle(new Request(
            'POST',
            '/admin/attestations/' . $this->batchId . '/publier',
            [],
            [
                'line_ids' => [(string) $this->lineIds['margaux']],
                '_csrf_token' => CsrfGuard::generateToken(),
            ],
            [],
            []
        ));

        $this->assertSame(302, $response->getStatusCode());

        $remaining = $this->lines->findByBatch($this->batchId);
        $this->assertCount(1, $remaining);
        $this->assertSame($this->lineIds['margaux'], $remaining[0]->id);

        $batch = $this->batches->findById($this->batchId);
        $this->assertNotNull($batch);
        $this->assertSame(3, $batch->discardedCount);
    }

    /**
     * All or nothing (Core\Service\IntegerInput::idList): a list where one
     * element does not parse is a selection nobody made, and applying the
     * rest would delete certificates the reader meant to keep.
     */
    public function testASelectionListWithAnUnreadableIdChangesNothing(): void
    {
        $this->frontController()->handle(new Request(
            'POST',
            '/admin/attestations/' . $this->batchId . '/publier',
            [],
            [
                'line_ids' => [(string) $this->lineIds['margaux'], '2/2'],
                '_csrf_token' => CsrfGuard::generateToken(),
            ],
            [],
            []
        ));

        $this->assertCount(4, $this->lines->findByBatch($this->batchId));
    }

    public function testCommittingWithoutAValidCsrfTokenChangesNothing(): void
    {
        $this->frontController()->handle(new Request(
            'POST',
            '/admin/attestations/' . $this->batchId . '/publier',
            [],
            ['line_ids' => [(string) $this->lineIds['margaux']], '_csrf_token' => 'invalide'],
            [],
            []
        ));

        $this->assertCount(4, $this->lines->findByBatch($this->batchId));
    }

    // --- the cut itself, one PDF per row (issue #1095) ----------------------

    /**
     * Every row of a draft links to the certificate cut for IT — matched,
     * ambiguous or unmatched alike: the name as read can be right and the
     * pages the neighbour's, and only the cut shows a shifted split.
     */
    public function testEveryRowOfADraftLinksToItsOwnCut(): void
    {
        $this->wireFileAddresses();

        $addresses = [];
        foreach (['margaux', 'xavier', 'ambiguous', 'unmatched'] as $key) {
            $address = \Core\File\FilePublicIds::urlFor($this->fileIdOf($key));
            $this->assertMatchesRegularExpression('#^/files/[A-Za-z0-9_-]{22}$#', $address, $key);
            $this->assertStringContainsString('href="' . $address . '"', $this->rowOf($key), $key);
            $addresses[] = $address;
        }
        $this->assertCount(4, array_unique($addresses), 'two rows point at the same file');

        $this->assertStringContainsString(
            'aria-label="Télécharger le PDF découpé de l&#039;attestation lue « DELACROIX Camille », p. 7–8"',
            $this->rowOf('unmatched')
        );
    }

    /**
     * A published batch keeps the link for what it kept, and has nothing to
     * offer for what it discarded: those rows and their files were deleted
     * at publication, and nothing is kept back just to be downloadable.
     */
    public function testAPublishedBatchLinksTheKeptCertificateOnly(): void
    {
        $this->wireFileAddresses();
        $discarded = [];
        foreach (['xavier', 'ambiguous', 'unmatched'] as $key) {
            $discarded[] = $this->fileIdOf($key);
        }
        $kept = \Core\File\FilePublicIds::urlFor($this->fileIdOf('margaux'));

        $this->publishMargaux();
        $this->wireFileAddresses();
        $body = $this->body();

        $this->assertStringContainsString('href="' . $kept . '"', $this->rowOf('margaux', $body));
        $this->assertSame(1, substr_count($body, 'Télécharger le PDF découpé de'));
        foreach ($discarded as $fileId) {
            $this->assertSame('', \Core\File\FilePublicIds::urlFor($fileId), 'a discarded file survived');
        }
        $this->assertStringNotContainsString('href=""', $body);
    }

    // --- publication, and the send that follows it -----------------------

    /** Publishing puts the document on the member's own page. */
    public function testPublishingThroughTheRoutePutsTheDocumentOnTheMembersPage(): void
    {
        $this->publishMargaux();

        $documents = (new \Core\Member\MemberDocumentRepository($this->pdo))
            ->findByMemberAndYear($this->memberIds['margaux'], $this->scoutYearId);

        $this->assertCount(1, $documents);
        $this->assertSame('Attestation fiscale 2025', $documents[0]->title);
    }

    /**
     * The state that has to shout: published is not sent, and a certificate
     * nobody was told about is one the family asks for in June, by e-mail,
     * to the treasurer.
     */
    public function testThePublishedScreenAsksForTheFamiliesToBeWarned(): void
    {
        $this->publishMargaux();

        $body = $this->body();

        $this->assertStringContainsString('Familles non prévenues', $body);
        $this->assertStringContainsString('/admin/attestations/' . $this->batchId . '/prevenir', $body);
        $this->assertStringContainsString('1 attestation publiée', $body);
        $this->assertStringContainsString('3 lignes non retenues', $body);
    }

    /**
     * Nothing on a published batch can be decided any more: no tick, no
     * bulk command, no publish button — only the reading of what went
     * where, and the sentence saying why nobody here can re-open it.
     */
    public function testThePublishedScreenOffersNoControls(): void
    {
        $this->publishMargaux();

        $body = $this->body();

        $this->assertStringNotContainsString('Les lignes non cochées seront supprimées', $body);
        $this->assertStringNotContainsString('id="attestations-publish-count"', $body);
        $this->assertStringNotContainsString('lignes affichées', $body);
        $this->assertMatchesRegularExpression(
            '#value="' . $this->lineIds['margaux'] . '"[^>]*disabled#',
            $body
        );
        $this->assertStringContainsString('Un lot publié ne se modifie plus', $body);
    }

    /**
     * The send is queued, never made inside the request: a batch of two
     * hundred is two hundred SMTP round trips.
     */
    public function testAskingForTheSendQueuesTheTaskAndStopsAsking(): void
    {
        $this->publishMargaux();

        $response = $this->notifyRequest(CsrfGuard::generateToken());

        $this->assertSame(302, $response->getStatusCode());

        $row = $this->pdo->query('SELECT module_id, task_key, payload FROM scheduled_actions')
            ->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        $this->assertSame('attestations', $row['module_id']);
        $this->assertSame('send_batch', $row['task_key']);
        $this->assertSame(['batch_id' => $this->batchId], json_decode((string) $row['payload'], true));

        $body = $this->body();
        $this->assertStringNotContainsString('Familles non prévenues', $body);
        $this->assertStringContainsString('Envoi en cours', $body);
    }

    /**
     * Pressing twice is how a family gets two copies of the same document,
     * and an e-mail does not come back.
     */
    public function testAskingForTheSendTwiceQueuesNothingMore(): void
    {
        $this->publishMargaux();
        $this->notifyRequest(CsrfGuard::generateToken());
        $this->notifyRequest(CsrfGuard::generateToken());

        $this->assertSame(
            1,
            (int) $this->pdo->query('SELECT COUNT(*) FROM scheduled_actions')->fetchColumn()
        );
    }

    public function testABatchThatWasNeverPublishedCannotBeSent(): void
    {
        $this->notifyRequest(CsrfGuard::generateToken());

        $this->assertSame(
            0,
            (int) $this->pdo->query('SELECT COUNT(*) FROM scheduled_actions')->fetchColumn()
        );
    }

    public function testAskingForTheSendWithoutAValidCsrfTokenQueuesNothing(): void
    {
        $this->publishMargaux();
        $this->notifyRequest('invalide');

        $this->assertSame(
            0,
            (int) $this->pdo->query('SELECT COUNT(*) FROM scheduled_actions')->fetchColumn()
        );
    }

    /**
     * Two problems with two different remedies, said out loud: a list of
     * « envoyées » read on its own looks complete.
     */
    public function testTheScreenCountsWhatCouldNotBeDeliveredAndSaysWhatItMeans(): void
    {
        $this->publishMargaux();
        $this->notifyRequest(CsrfGuard::generateToken());
        $this->pdo->prepare('UPDATE attestation_batch_lines SET delivery_state = ? WHERE batch_id = ?')
            ->execute(['no_address', $this->batchId]);

        $body = $this->body();

        $this->assertStringContainsString('Aucune adresse connue', $body);
        $this->assertStringContainsString('bien déposée sur la page du membre', $body);
    }

    // --- resuming a stopped send (issue #1447) ---------------------------

    private function resumeRequest(string $token): \Core\Http\Response
    {
        return $this->frontController()->handle(new Request(
            'POST',
            '/admin/attestations/' . $this->batchId . '/relancer-envoi',
            [],
            ['_csrf_token' => $token],
            [],
            []
        ));
    }

    /** The chain past its cap: asked for, its only row failed, nothing queued. */
    private function stopTheSend(): void
    {
        $this->publishMargaux();
        $this->notifyRequest(CsrfGuard::generateToken());
        $this->pdo->exec("UPDATE scheduled_actions SET status = 'failed'");
    }

    /** @return int how many rows of the chain are queued or running */
    private function liveRuns(): int
    {
        return (int) $this->pdo->query(
            "SELECT COUNT(*) FROM scheduled_actions WHERE status IN ('pending', 'processing')"
        )->fetchColumn();
    }

    /**
     * « Envoi en cours » would be a lie once nothing is queued to finish
     * the send: the screen says it stopped, how many are left, and offers
     * the one gesture that picks it up.
     */
    public function testAStoppedSendOffersToResumeItAndSaysHowManyRemain(): void
    {
        $this->stopTheSend();

        $body = $this->body();

        $this->assertStringContainsString('Envoi interrompu', $body);
        $this->assertStringContainsString('1 attestation</strong> reste à envoyer', $body);
        $this->assertStringContainsString('/admin/attestations/' . $this->batchId . '/relancer-envoi', $body);
        $this->assertStringContainsString("Reprendre l'envoi", $body);
        $this->assertStringNotContainsString('Envoi en cours depuis', $body);
    }

    /** While a slice is queued or running, there is nothing to resume. */
    public function testASendInProgressOffersNoResume(): void
    {
        $this->publishMargaux();
        $this->notifyRequest(CsrfGuard::generateToken());

        foreach (['pending', 'processing'] as $status) {
            $this->pdo->prepare('UPDATE scheduled_actions SET status = ?')->execute([$status]);
            $body = $this->body();
            $this->assertStringContainsString('Envoi en cours depuis', $body, $status);
            $this->assertStringNotContainsString('relancer-envoi', $body, $status);
        }
    }

    public function testResumingThroughTheRouteQueuesOneRunAndStopsOffering(): void
    {
        $this->stopTheSend();

        $response = $this->resumeRequest(CsrfGuard::generateToken());

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/admin/attestations/' . $this->batchId, $response->getHeaders()['Location'] ?? null);
        $this->assertSame(1, $this->liveRuns());
        $flash = FlashMessage::get();
        $this->assertSame('success', $flash['type'] ?? null);
        $this->assertStringContainsString('Envoi repris', $flash['message'] ?? '');

        $body = $this->body();
        $this->assertStringContainsString('Envoi en cours depuis', $body);
        $this->assertStringNotContainsString('Envoi interrompu', $body);
    }

    /** A double click, or a second tab: one chain, never two. */
    public function testResumingTwiceThroughTheRouteQueuesOneRun(): void
    {
        $this->stopTheSend();

        $this->resumeRequest(CsrfGuard::generateToken());
        $this->resumeRequest(CsrfGuard::generateToken());

        $this->assertSame(1, $this->liveRuns());
        $flash = FlashMessage::get();
        $this->assertSame('error', $flash['type'] ?? null);
        $this->assertStringContainsString('déjà en cours', $flash['message'] ?? '');
    }

    public function testResumingWithoutAValidCsrfTokenQueuesNothing(): void
    {
        $this->stopTheSend();

        $this->resumeRequest('invalide');

        $this->assertSame(0, $this->liveRuns());
        $this->assertSame(
            0,
            (int) $this->pdo->query(
                "SELECT COUNT(*) FROM event_log WHERE event_type = 'certificates_distribution_resumed'"
            )->fetchColumn()
        );
    }

    // --- taking the batch back -------------------------------------------

    private function resetRequest(string $token): \Core\Http\Response
    {
        return $this->frontController()->handle(new Request(
            'POST',
            '/admin/attestations/' . $this->batchId . '/reprendre',
            [],
            ['_csrf_token' => $token],
            [],
            []
        ));
    }

    /**
     * The way out of a shifted split, and it has to be one gesture: nobody
     * deletes forty documents by hand from forty member sheets.
     */
    public function testTakingTheBatchBackRemovesEverythingAndReturnsToTheDeposit(): void
    {
        $this->publishMargaux();

        $response = $this->resetRequest(CsrfGuard::generateToken());

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/admin/attestations', (string) $response->getHeaders()['Location']);
        $this->assertNull($this->batches->findById($this->batchId));
        $this->assertSame(
            0,
            (int) $this->pdo->query('SELECT COUNT(*) FROM member_documents')->fetchColumn()
        );
    }

    /**
     * A reset the database refuses keeps the reader on the batch, which
     * still exists, with the generic sentence; the members keep their
     * documents.
     */
    public function testATakeBackTheDatabaseRefusesStaysOnTheBatchAndSaysSo(): void
    {
        $this->publishMargaux();
        FlashMessage::get();
        $this->pdo->exec(
            "CREATE TRIGGER refuse_batch_delete BEFORE DELETE ON attestation_batches
             BEGIN SELECT RAISE(ABORT, 'reprise refusée'); END"
        );

        $response = $this->resetRequest(CsrfGuard::generateToken());

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/admin/attestations/' . $this->batchId, (string) $response->getHeaders()['Location']);
        $this->assertSame(
            ['type' => 'error', 'message' => 'La reprise a échoué. Rechargez la page et réessayez.'],
            FlashMessage::get()
        );
        $this->assertNotNull($this->batches->findById($this->batchId));
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM member_documents')->fetchColumn());
    }

    public function testTakingTheBatchBackWithoutAValidCsrfTokenChangesNothing(): void
    {
        $this->publishMargaux();

        $this->resetRequest('invalide');

        $this->assertNotNull($this->batches->findById($this->batchId));
    }

    /**
     * The sentence the confirmation has to lead with. A reader who believes
     * the reset recalls the messages will not send the correction the
     * families actually need.
     */
    public function testThePublishedScreenSaysWhatTakingTheBatchBackCannotUndo(): void
    {
        $this->publishMargaux();
        $this->notifyRequest(CsrfGuard::generateToken());

        $body = $this->body();

        $this->assertStringContainsString("En cas d'erreur", $body);
        $this->assertStringContainsString('Reprendre le lot', $body);
        $this->assertStringContainsString('un e-mail parti ne se rattrape pas', $body);
        $this->assertStringContainsString(
            '/admin/attestations/' . $this->batchId . '/reprendre',
            $body
        );
    }

    /**
     * A batch deposited and never published still has cut certificates, and
     * without this there is no way to be rid of them at all. It reads as
     * abandoning rather than taking back: nothing has left yet.
     */
    public function testADraftOffersToBeAbandonedRatherThanTakenBack(): void
    {
        $body = $this->body();

        $this->assertStringContainsString('Abandonner ce lot', $body);
        $this->assertStringNotContainsString('Reprendre le lot', $body);
    }

    /** Keeps only Margaux, which is what every published-state test needs. */
    private function wireFileAddresses(): void
    {
        \Core\File\FilePublicIds::useRepository(new FileRepository($this->pdo));
    }

    private function fileIdOf(string $key): int
    {
        foreach ($this->lines->findByBatch($this->batchId) as $line) {
            if ($line->id === $this->lineIds[$key]) {
                return $line->fileId;
            }
        }

        $this->fail("No line « {$key} » in the batch.");
    }

    /** The markup of one row, from its opening tag to the next row's. */
    private function rowOf(string $key, ?string $body = null): string
    {
        $body ??= $this->body();
        $start = strpos($body, 'data-line-id="' . $this->lineIds[$key] . '"');
        $this->assertNotFalse($start, "row « {$key} » is not on screen");
        $end = strpos($body, 'data-line-id="', $start + 1);

        return $end === false ? substr($body, $start) : substr($body, $start, $end - $start);
    }

    private function publishMargaux(): void
    {
        $this->frontController()->handle(new Request(
            'POST',
            '/admin/attestations/' . $this->batchId . '/publier',
            [],
            [
                'line_ids' => [(string) $this->lineIds['margaux']],
                '_csrf_token' => CsrfGuard::generateToken(),
            ],
            [],
            []
        ));
    }

    private function notifyRequest(string $token): \Core\Http\Response
    {
        return $this->frontController()->handle(new Request(
            'POST',
            '/admin/attestations/' . $this->batchId . '/prevenir',
            [],
            ['_csrf_token' => $token],
            [],
            []
        ));
    }

    private function frontController(): FrontController
    {
        $router = new Router();
        $router->addRoute('GET', '/admin/attestations/{id}', BatchController::class, 'show', 'admin');
        $router->addRoute('POST', '/admin/attestations/{id}/rattacher', BatchController::class, 'assign', 'admin');
        $router->addRoute('POST', '/admin/attestations/{id}/publier', BatchController::class, 'publish', 'admin');
        $router->addRoute('POST', '/admin/attestations/{id}/prevenir', BatchController::class, 'notify', 'admin');
        $router->addRoute(
            'POST',
            '/admin/attestations/{id}/relancer-envoi',
            BatchController::class,
            'resumeDistribution',
            'admin'
        );
        $router->addRoute('POST', '/admin/attestations/{id}/reprendre', BatchController::class, 'resetBatch', 'admin');

        $configFile = sys_get_temp_dir() . '/test_attestations_batch_' . uniqid() . '.php';
        file_put_contents($configFile, "<?php\nreturn ['site_name' => 'Test', 'debug' => false];");

        $frontController = new FrontController($router, $this->twig, new AppConfig($configFile));

        $connection = Connection::withPdo($this->pdo);
        $encryption = AttestationsTestHelper::encryption();
        $files = new FileRepository($this->pdo);
        $journal = new JournalService(new JournalRepository($this->pdo));

        $frontController->registerController(
            BatchController::class,
            new BatchController(
                $this->twig,
                $this->batches,
                $this->lines,
                new MemberNameRepository($connection, $encryption),
                $verification = new BatchVerificationService(
                    $connection,
                    $this->batches,
                    $this->lines,
                    $files,
                    new EncryptedFileStorageService($files, $encryption, $this->storageRoot),
                    $journal,
                    AttestationsTestHelper::functionResolver($this->pdo)
                ),
                new BatchPublicationService(
                    $connection,
                    $this->batches,
                    $this->lines,
                    $verification,
                    new \Core\Member\MemberDocumentRepository($this->pdo),
                    SchedulerService::forPdo($this->pdo),
                    $journal
                ),
                new \Modules\Attestations\Service\BatchResetService(
                    $connection,
                    $this->batches,
                    $this->lines,
                    new \Core\Member\MemberDocumentRepository($this->pdo),
                    new EncryptedFileStorageService($files, $encryption, $this->storageRoot),
                    $journal
                ),
                new DuplicateDetector($this->lines),
                new ScoutYearService($this->pdo),
                AttestationsTestHelper::functionResolver($this->pdo)
            )
        );

        return $frontController;
    }

    private function buildTwig(): Environment
    {
        $twig = TestTwig::create(['attestations']);

        $twig->addGlobal('site_name', 'Test');
        $twig->addGlobal('is_authenticated', true);
        $twig->addGlobal('current_user_email', 'test@test.be');
        $twig->addGlobal('current_user_role', 'admin');
        $twig->addGlobal('config_mode', false);
        $twig->addGlobal('cookie_consent_given', true);
        $twig->addGlobal('menus', null);
        $twig->addGlobal('current_path', '/');
        $twig->addGlobal('csp_nonce', 'test-nonce');

        return $twig;
    }

    // --- the function each certificate is about (issue #2156) -------------

    /**
     * Margaux was a Scout in the batch's year and leads since: the screen
     * reads the batch's year, everywhere.
     */
    public function testTheFunctionShownIsTheOneOfTheBatchsYear(): void
    {
        $nextYear = AttestationsTestHelper::createScoutYear(
            $this->pdo,
            ScoutYearService::nextLabel($this->yearLabel())
        );
        $yearId = AttestationsTestHelper::addMemberYear(
            $this->pdo, $this->memberIds['margaux'], $nextYear, 'Margaux', 'Vandenbrande'
        );
        $leader = (int) $this->pdo->query("SELECT id FROM functions WHERE desk_code = 'ANIMU'")->fetchColumn();
        AttestationsTestHelper::attachMainFunction($this->pdo, $yearId, $leader);

        $row = $this->rowOf('margaux');

        $this->assertStringContainsString('data-function="Scout"', $row);
        $this->assertMatchesRegularExpression('/Scout — ' . $this->yearLabel() . '\s*</', $row);
        $this->assertStringNotContainsString(ScoutYearService::nextLabel($this->yearLabel()), $row);
    }

    /** Two certificates of one person, two sections: two functions, two counts. */
    public function testTwoCertificatesOfOneMemberCanBeAboutTwoFunctions(): void
    {
        $this->giveMargauxASecondFunction();
        $this->lineIds['camp'] = $this->lineAbout('margaux', 5, SectionMention::of(['SV025L1']));

        $body = $this->body();

        $this->assertStringContainsString('data-function="Scout"', $this->rowOf('margaux', $body));
        $camp = $this->rowOf('camp', $body);
        $this->assertStringContainsString('data-function="Candidat intendant"', $camp);
        $this->assertStringContainsString('Candidat intendant — ' . $this->yearLabel() . ' · Meute Akela', $camp);
        $this->assertStringNotContainsString('data-line-doubt', $camp);
        foreach (['Candidat intendant' => 1, 'Scout' => 1] as $label => $count) {
            $this->assertMatchesRegularExpression(
                '#data-id="' . $label . '".*?<span class="badge[^"]*">' . $count . '</span>#s',
                $body
            );
        }
    }

    /** A doubt names no function, says why, stays on screen and stays tickable. */
    public function testALineWhoseFunctionIsInDoubtSaysSoAndStaysTickable(): void
    {
        $this->giveMargauxASecondFunction();
        AttestationsTestHelper::createSection($this->pdo, 'SV025P1');
        $cases = [
            'L&#039;attestation cite plusieurs sections.' => SectionMention::of(['SV025L1', 'SV025P1']),
            'que le site ne connaît pas.' => SectionMention::of(['SV025B9']),
            'cite la section SV025P1, où ce membre n&#039;a aucune fonction en ' . $this->yearLabel() . '.'
                => SectionMention::of(['SV025P1']),
        ];
        $position = 5;
        foreach ($cases as $message => $section) {
            $this->lineIds[$message] = $this->lineAbout('margaux', $position++, $section);
        }

        $body = $this->body();

        foreach (array_keys($cases) as $message) {
            $row = $this->rowOf($message, $body);
            $this->assertStringContainsString('data-function=""', $row);
            $this->assertStringContainsString('data-always-visible="1"', $row);
            $this->assertStringContainsString($message, $row);
            $this->assertStringContainsString('fonction indéterminée — ' . $this->yearLabel(), $row);
            $this->assertDoesNotMatchRegularExpression('/<input type="checkbox"[^>]*(checked|disabled)/', $row);
        }
        $this->assertStringNotContainsString('data-line-doubt', $this->rowOf('margaux', $body));
    }

    /** What was ticked in advance is said for a batch that follows the rule, and for no other. */
    public function testTheScreenSaysOnlyAnimesAreTickedWhenThatIsTrue(): void
    {
        $sentence = 'Seules les attestations reconnues d\'animés sont cochées d\'avance';
        $this->assertStringNotContainsString($sentence, $this->body());

        $this->pdo->exec('UPDATE attestation_batches SET only_animes_ticked = 1');
        $body = $this->body();
        $this->assertStringContainsString($sentence, $body);
        $this->assertStringContainsString('Les lignes décochées sont supprimées à la validation', $body);
        $this->assertStringNotContainsString('n\'est pas confirmé', $body);

        $this->pdo->exec("UPDATE functions SET confirmed = 0 WHERE desk_code = 'SCOUT'");
        $this->assertStringContainsString('Le rôle de certaines fonctions n\'est pas confirmé', $this->body());
    }

    /** « Rattacher » redraws the screen: the ticks set by hand come back with it. */
    public function testAttachingAMemberKeepsTheTicksOfTheScreen(): void
    {
        $this->post('rattacher', [
            'line_ids' => [(string) $this->lineIds['xavier']],
            'line_id' => (string) $this->lineIds['ambiguous'],
            'member_id' => [$this->lineIds['ambiguous'] => (string) $this->memberIds['zoe_a']],
        ]);

        $this->assertFalse($this->lines->findById($this->lineIds['margaux'])?->isSelected);
        $this->assertTrue($this->lines->findById($this->lineIds['xavier'])?->isSelected);
        $this->assertTrue($this->lines->findById($this->lineIds['ambiguous'])?->isSelected);
        $this->assertCount(4, $this->lines->findByBatch($this->batchId));
    }

    public function testPressingAttachWithoutChoosingAMemberStillKeepsTheTicks(): void
    {
        $this->post('rattacher', [
            'line_ids' => [(string) $this->lineIds['xavier']],
            'line_id' => (string) $this->lineIds['ambiguous'],
            'member_id' => [$this->lineIds['ambiguous'] => ''],
        ]);

        $this->assertSame(
            ['type' => 'error', 'message' => 'Choisissez un membre dans la liste proposée.'],
            FlashMessage::get()
        );
        $this->assertFalse($this->lines->findById($this->lineIds['margaux'])?->isSelected);
        $this->assertTrue($this->lines->findById($this->lineIds['xavier'])?->isSelected);
        $this->assertNull($this->lines->findById($this->lineIds['ambiguous'])?->memberId);
    }

    public function testAttachingWithAnUnreadableSelectionChangesNothing(): void
    {
        $this->post('rattacher', [
            'line_ids' => ['2/2'],
            'line_id' => (string) $this->lineIds['ambiguous'],
            'member_id' => [$this->lineIds['ambiguous'] => (string) $this->memberIds['zoe_a']],
        ]);

        $this->assertTrue($this->lines->findById($this->lineIds['margaux'])?->isSelected);
        $this->assertNull($this->lines->findById($this->lineIds['ambiguous'])?->memberId);
    }

    private function yearLabel(): string
    {
        return (string) ((new ScoutYearService($this->pdo))->findById($this->scoutYearId)['label'] ?? '');
    }

    /** @param array<string, mixed> $body */
    private function post(string $action, array $body): void
    {
        $this->frontController()->handle(new Request(
            'POST',
            '/admin/attestations/' . $this->batchId . '/' . $action,
            [],
            $body + ['_csrf_token' => CsrfGuard::generateToken()],
            [],
            []
        ));
    }

    private function giveMargauxASecondFunction(): void
    {
        AttestationsTestHelper::attachFunction(
            $this->pdo,
            $this->memberIds['margaux'],
            $this->scoutYearId,
            AttestationsTestHelper::createFunction($this->pdo, 'CINT', 'Candidat intendant', 'intendant'),
            AttestationsTestHelper::createSection($this->pdo, 'SV025L1', 'Meute Akela')
        );
    }

    private function lineAbout(string $member, int $position, SectionMention $section): int
    {
        return $this->lines->create(
            $this->batchId,
            $position,
            2 * $position - 1,
            2 * $position,
            'VANDENBRANDE Margaux',
            $this->memberIds[$member],
            MatchState::Matched,
            $this->createFile(),
            [],
            null,
            null,
            $section,
            false
        );
    }
}
