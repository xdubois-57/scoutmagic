<?php

declare(strict_types=1);

namespace Tests\Core\Member\Controller;

use Core\Config\ScoutYearService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Import\MemberYearRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Member\Controller\MemberSearchController;
use Core\Member\DepartureRepository;
use Core\Member\DepartureService;
use Core\Member\MemberService;
use Core\Member\MemberYearService;
use Core\Member\Repository\MemberSearchRepository;
use Core\Member\Service\MemberSearchService;
use Core\Member\TemporaryMemberSession;
use Core\ScoutYear\ScoutYearResolver;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\EncryptionService;
use Core\Http\Request;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Core\Member\Repository\MemberProfileRepository;
use Tests\TestTwig;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class MemberSearchControllerTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $enc;
    private MemberSearchController $controller;
    /** Records outgoing mail instead of delivering it. */
    private object $mailTransport;
    private string $storageRoot;
    private \Core\File\EncryptedFileStorageService $fileStorage;
    private int $yearId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->enc = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $connection = Connection::withPdo($this->pdo);

        $this->storageRoot = sys_get_temp_dir() . '/member_search_' . bin2hex(random_bytes(6));
        mkdir($this->storageRoot . '/temp', 0755, true);
        $this->fileStorage = new \Core\File\EncryptedFileStorageService(
            new \Core\File\FileRepository($this->pdo),
            $this->enc,
            $this->storageRoot
        );
        $this->mailTransport = new class implements \Core\Mail\MailTransportInterface {
            /** @var list<\PHPMailer\PHPMailer\PHPMailer> */
            public array $delivered = [];
            public bool $refuse = false;

            public function deliver(\PHPMailer\PHPMailer\PHPMailer $mail, \Core\Mail\MailPurpose $purpose): void
            {
                if ($this->refuse) {
                    throw new \RuntimeException('SMTP said no.');
                }
                $this->delivered[] = $mail;
            }
        };

        $scoutYearService = new ScoutYearService($this->pdo);
        $settingService = new SettingService(new SettingRepository($this->pdo));
        $settingService->register(ScoutYearResolver::SETTING_PUBLIC_YEAR, '0', 'number', 'P', 'P', null, '^[0-9]+$', null, false);
        $settingService->register(ScoutYearResolver::SETTING_STAFF_YEAR, '0', 'number', 'S', 'S', null, '^[0-9]+$', null, false);

        $memberYearRepo = new MemberYearRepository($this->pdo);
        $resolver = new ScoutYearResolver($scoutYearService, $settingService, $memberYearRepo);
        $searchService = new MemberSearchService(new MemberSearchRepository($connection, $this->enc), $scoutYearService);
        $memberService = new MemberService(
            $memberYearRepo,
            new MemberProfileRepository($connection, $this->enc),
            null,
            new \Core\Member\MemberEmailRepository($this->pdo, $this->enc)
        );

        $this->yearId = $scoutYearService->ensureYear('2025-2026');
        // Pin the public year so the effective year is deterministic.
        $settingService->setInternal(ScoutYearResolver::SETTING_PUBLIC_YEAR, (string) $this->yearId);

        $twig = TestTwig::create([], ['param' => fn(string $k) => 'Test']);
        $twig->addGlobal('site_name', 'Test');
        $twig->addGlobal('is_authenticated', true);
        $twig->addGlobal('current_user_email', 'admin@test.be');
        $twig->addGlobal('current_user_role', 'admin');
        $twig->addGlobal('config_mode', false);
        $twig->addGlobal('temporary_member_name', null);
        $twig->addGlobal('cookie_consent_given', true);
        $twig->addGlobal('menus', null);
        $twig->addGlobal('csp_nonce', 'n');

        $departureService = new DepartureService(new DepartureRepository($this->pdo, $this->enc), new JournalService(new JournalRepository($this->pdo)));
        $sectionService = new \Core\Member\SectionService(
    new \Core\Member\Repository\SectionRepository($connection),
    new \Core\Member\Repository\MemberProfileRepository($connection, $this->enc, new \Core\Badge\MemberBadgeRepository($this->pdo))
);
        $exportRowBuilder = new \Core\Member\Export\MemberExportRowBuilder(
            new \Core\Member\SectionRosterRepository($this->pdo, $this->enc),
            $sectionService,
            $scoutYearService,
            new \Core\Member\MemberEmailRepository($this->pdo, $this->enc),
            new \Core\Member\Movement\MemberMovementClassifierService(new \Core\Member\Movement\MemberMovementRepository($this->pdo), $scoutYearService)
        );
        $this->controller = new MemberSearchController(
            $twig, $searchService, $memberService, $resolver, new MemberYearService(), $departureService,
            $exportRowBuilder, new \Core\Member\Export\MemberExportService(), new JournalService(new JournalRepository($this->pdo)),
            new \Core\Member\AdminMemberPageService(
                new \Core\Badge\MemberBadgeRepository($this->pdo),
                new \Core\Photo\MemberPhotoService(new \Core\Photo\MemberPhotoRepository($this->pdo)),
                new \Core\Member\SectionMembershipRepository($this->pdo),
                $sectionService,
                $scoutYearService,
                new \Core\Member\MemberEmailRepository($this->pdo, $this->enc),
                $documentService = new \Core\Member\MemberDocumentService(
                    new \Core\Member\MemberDocumentRepository($this->pdo)
                ),
                null,
                // Which shown address is suspended after repeated bounces
                // (issue #1497), wired as public/index.php wires it.
                new \Core\Member\MemberEmailService(
                    new \Core\Member\MemberEmailRepository($this->pdo, $this->enc),
                    $this->createStub(\Core\Mail\MailService::class),
                    \Tests\Core\Mail\Template\EmailTemplateRendererFactory::overTestDatabase(
                        $this->pdo,
                        $this->createStub(\Twig\Environment::class)
                    ),
                    $this->createStub(JournalService::class),
                    $sectionService,
                    $memberService,
                    $scoutYearService,
                    'https://example.test',
                    'Test Unité',
                    bounces: new \Core\Mail\Feedback\Bounce\BounceService(
                        new \Core\Mail\Feedback\Bounce\BounceStateRepository($this->pdo, $this->enc)
                    )
                )
            ),
            $memberYearRepo,
            new \Core\Member\MemberNoteService(
                new \Core\Member\MemberNoteRepository(
                    $this->pdo,
                    $this->enc,
                    new \Core\Security\UserAccountRepository($this->pdo, $this->enc)
                ),
                new JournalService(new JournalRepository($this->pdo))
            ),
            $documentService,
            new \Core\Member\MemberDocumentMailer(
                new \Core\Mail\MailService(
                    'local',
                    'unite@exemple.be',
                    'Unité',
                    'EX',
                    new \Core\Mail\DkimManager($this->storageRoot),
                    's1',
                    transport: $this->mailTransport,
                    // Wired here because `public/index.php` wires it: a
                    // `MailService` without it never suppresses, and a test
                    // built on one would pass whatever the suppression does.
                    sendReceipts: new \Core\Mail\Feedback\Bounce\BounceStateRepository($this->pdo, $this->enc)
                ),
                $this->fileStorage,
                $this->storageRoot
            ),
            new \Core\Config\SettingService(new \Core\Config\SettingRepository($this->pdo)),
            // « Année dans la branche » is rendered only where its write
            // would succeed, so the page needs the same predicate the
            // write asks (Core\Member\SectionStaffAuthorizationService
            // ::staffsAnimeMemberYear()). The signed-in account below is
            // an admin, which staffs every section.
            new \Core\Member\SectionStaffAuthorizationService(
    new \Core\Member\Repository\StaffedSectionRepository(\Core\Database\Connection::withPdo($this->pdo), $this->enc),
    $sectionService
)
        );

        if (session_status() !== PHP_SESSION_ACTIVE) {
            ini_set('session.use_cookies', '0');
            session_start();
        }
        AuthSession::login(1, 'admin@test.be', 'admin');
    }

    protected function tearDown(): void
    {
        if (is_dir($this->storageRoot)) {
            $entries = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->storageRoot, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($entries as $entry) {
                /** @var \SplFileInfo $entry */
                $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
            }
            @rmdir($this->storageRoot);
        }
    }

    /**
     * $asAnime gives the member an ANIMÉ function rather than the
     * `Animateur` one the other cases have always used. It matters for
     * one thing only, and that thing is real: « Année dans la branche »
     * is an animé's fact, so the card renders only for one
     * (Core\Member\SectionStaffAuthorizationService::
     * staffsAnimeMemberYear()). The default is left as it was so no
     * unrelated expectation moves.
     */
    private function seedMember(
        ?string $birthDate = null,
        string $firstName = 'jean',
        bool $active = true,
        bool $asAnime = false
    ): int {
        [$sectionId, $functionId] = $this->ensureReferenceRows();
        if ($asAnime) {
            $functionId = $this->animeFunctionId();
        }

        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('D" . uniqid() . "')");
        $memberId = (int) $this->pdo->lastInsertId();

        $stmt = $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, totem_encrypted, email_encrypted, mobile_encrypted, birth_date_encrypted, is_active)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $memberId, $this->yearId,
            $this->enc->encrypt($firstName, 'member_years.first_name'), $this->enc->encrypt('DUPONT', 'member_years.last_name'),
            $this->enc->encrypt('renard', 'member_years.totem'), $this->enc->encrypt('jean@ex.be', 'member_years.email'),
            $this->enc->encrypt('0476123456', 'member_years.mobile'),
            $birthDate !== null ? $this->enc->encrypt($birthDate, 'member_years.birth_date') : null,
            $active ? 1 : 0,
        ]);
        $memberYearId = (int) $this->pdo->lastInsertId();

        $stmt = $this->pdo->prepare(
            'INSERT INTO member_functions (member_year_id, function_id, section_id, is_main_function) VALUES (?, ?, ?, 1)'
        );
        $stmt->execute([$memberYearId, $functionId, $sectionId]);

        return $memberYearId;
    }

    /** Someone the effective year does not know at all. */
    private function seedMemberInPastYear(string $lastName = 'ANCIENNE'): int
    {
        $pastYearId = (new ScoutYearService($this->pdo))->ensureYear('2024-2025');

        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('D" . uniqid() . "')");
        $memberId = (int) $this->pdo->lastInsertId();

        $stmt = $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, is_active)
             VALUES (?, ?, ?, ?, 1)'
        );
        $stmt->execute([
            $memberId, $pastYearId,
            $this->enc->encrypt('Camille', 'member_years.first_name'),
            $this->enc->encrypt($lastName, 'member_years.last_name'),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /** A function that does NOT animate — what an animé actually carries. */
    private function animeFunctionId(): int
    {
        $id = $this->pdo->query("SELECT id FROM functions WHERE desk_code = 'MEMBRE'")->fetchColumn();
        if ($id === false) {
            $this->pdo->exec(
                "INSERT INTO functions (desk_code, label, role, confirmed) VALUES ('MEMBRE', 'Membre', 'identified', 1)"
            );
            $id = $this->pdo->lastInsertId();
        }

        return (int) $id;
    }

    /**
     * @return array{0: int, 1: int} section id, function id
     */
    private function ensureReferenceRows(): array
    {
        $sectionId = $this->pdo->query("SELECT id FROM sections WHERE desk_code = 'BAL01'")->fetchColumn();
        if ($sectionId === false) {
            $this->pdo->exec("INSERT INTO age_branches (desk_code, label, sort_order) VALUES ('BAL', 'Baladins', 1)");
            $branchId = (int) $this->pdo->lastInsertId();
            $this->pdo->exec("INSERT INTO sections (desk_code, age_branch_id, name) VALUES ('BAL01', {$branchId}, 'Ruche')");
            $sectionId = (int) $this->pdo->lastInsertId();
        }

        $functionId = $this->pdo->query("SELECT id FROM functions WHERE desk_code = 'ANIM'")->fetchColumn();
        if ($functionId === false) {
            $this->pdo->exec("INSERT INTO functions (desk_code, label, role, confirmed) VALUES ('ANIM', 'Animateur', 'chief', 1)");
            $functionId = (int) $this->pdo->lastInsertId();
        }

        return [(int) $sectionId, (int) $functionId];
    }

    private function get(array $query = []): Request
    {
        return new Request('GET', '/admin/members', $query, [], [], []);
    }

    public function testEmptyStateWhenNoQuery(): void
    {
        $response = $this->controller->index($this->get(), []);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Entrez un nom', $response->getBody());
    }

    public function testSearchRendersNormalizedResults(): void
    {
        $this->seedMember();

        $body = $this->controller->index($this->get(['q' => 'dupont']), [])->getBody();

        // Last name stored all-caps ("DUPONT"), displayed title-cased.
        $this->assertStringContainsString('Dupont', $body);
        $this->assertStringNotContainsString('DUPONT', $body);
        $this->assertStringContainsString('inscrit', $body);
        // A result row is a link to that member's own page now.
        $this->assertMatchesRegularExpression('#href="/admin/members/\d+"#', $body);
    }

    public function testNoResultsMessage(): void
    {
        $this->seedMember();
        $body = $this->controller->index($this->get(['q' => 'zzznothing']), [])->getBody();
        $this->assertStringContainsString('Aucun membre trouvé', $body);
    }

    // --- The membership filter, and the widened past-year search ---

    public function testTheSearchDefaultsToActiveMembersAndOffersTheOtherTwoScopes(): void
    {
        $this->seedMember();
        $this->seedMember(firstName: 'marie', active: false);

        $body = $this->controller->index($this->get(['q' => 'dupont']), [])->getBody();

        // The default is « actifs » — what is wanted nine times out of ten.
        $this->assertStringContainsString('Actifs', $body);
        $this->assertStringContainsString('Inactifs', $body);
        $this->assertStringContainsString('Tous', $body);
        $this->assertMatchesRegularExpression('/id="scope-active"[^>]*checked/', $body);
    }

    public function testAnInactiveMemberIsHiddenByDefaultAndShownUnderTheOtherScopes(): void
    {
        $this->seedMember(firstName: 'marie', active: false);

        $this->assertStringNotContainsString('marie', $this->controller->index($this->get(['q' => 'dupont']), [])->getBody());
        $this->assertStringContainsString('Marie', $this->controller->index($this->get(['q' => 'dupont', 'scope' => 'inactive']), [])->getBody());
        $this->assertStringContainsString('Marie', $this->controller->index($this->get(['q' => 'dupont', 'scope' => 'all']), [])->getBody());
    }

    /**
     * Non-regression on the result row: the export checkbox, the initials
     * pill, the totem after the first name, the section and function, and
     * the exact status wording — « inscrit » / « non inscrit », never
     * « actif ».
     */
    public function testTheResultRowKeepsEveryThingItAlreadyCarried(): void
    {
        $this->seedMember();

        $body = $this->controller->index($this->get(['q' => 'dupont']), [])->getBody();

        $this->assertStringContainsString('member-export-checkbox', $body);
        $this->assertStringContainsString('name="selected[]"', $body);
        $this->assertStringContainsString('JD', $body);
        $this->assertStringContainsString('Renard', $body);
        $this->assertStringContainsString('Ruche', $body);
        $this->assertStringContainsString('Animateur', $body);
        $this->assertStringContainsString('inscrit', $body);
        $this->assertStringNotContainsString('>actif<', $body);
    }

    /** The two exports coexist and are never merged into one. */
    public function testBothExportsStillExistSideBySide(): void
    {
        $this->seedMember();

        $body = $this->controller->index($this->get(['q' => 'dupont']), [])->getBody();

        $this->assertStringContainsString('Exporter les résultats', $body);
        $this->assertStringContainsString('Exporter la sélection', $body);
    }

    public function testTheExportFollowsTheMembershipScopeTheScreenIsShowing(): void
    {
        $this->seedMember();
        $body = $this->controller->index($this->get(['q' => 'dupont', 'scope' => 'all']), [])->getBody();

        $this->assertStringContainsString('scope=all', $body);
        $this->assertStringContainsString('name="scope" value="all"', $body);
    }

    /**
     * Widening is an explicit act: no box ticked in advance, nothing
     * fired on a keystroke. Every extra scout year is a whole year of
     * AES decryption in PHP.
     */
    public function testThePastYearSearchIsAButtonAndNotADefault(): void
    {
        $this->seedMember();

        $body = $this->controller->index($this->get(['q' => 'dupont']), [])->getBody();

        $this->assertStringContainsString('Chercher aussi dans les années précédentes', $body);
        $this->assertStringContainsString('annees=1', $body);
        // Not a checkbox, and certainly not a checked one.
        $this->assertStringNotContainsString('name="annees" type="checkbox"', $body);
    }

    public function testTheWidenedSearchFindsAFormerMemberAndSaysSo(): void
    {
        $this->seedMember();
        $this->seedMemberInPastYear();

        $narrow = $this->controller->index($this->get(['q' => 'ancienne']), [])->getBody();
        $this->assertStringNotContainsString('Ancienne', $narrow);

        $wide = $this->controller->index($this->get(['q' => 'ancienne', 'annees' => '1']), [])->getBody();
        $this->assertStringContainsString('Ancienne', $wide);
        $this->assertStringContainsString('ancien', $wide);
        $this->assertStringContainsString('2024-2025', $wide);
    }

    /**
     * The canonical member export is one scout year's worth of columns,
     * and a former member has no row in the effective one — so the row
     * offers no checkbox rather than one that would be dropped later.
     */
    public function testAFormerMemberRowOffersNoExportCheckbox(): void
    {
        $this->seedMemberInPastYear();

        $body = $this->controller->index($this->get(['q' => 'ancienne', 'annees' => '1']), [])->getBody();

        $this->assertStringContainsString('Ancienne', $body);
        $this->assertStringNotContainsString('member-export-checkbox', $body);
    }

    // --- GET /admin/members/{id} — the member's own page ---
    //
    // This detail used to render below the search results, reached as
    // /admin/members?q=…&member={id}. It is its own route now; every case
    // below is the one that guarded the card, moved with it. The point of
    // keeping them rather than rewriting them is that this iteration
    // MOVES a page and must lose nothing.

    /**
     * @param array<string, mixed> $query
     */
    private function showMember(int $memberYearId, array $query = []): \Core\Http\Response
    {
        return $this->controller->show($this->get($query), ['id' => (string) $memberYearId]);
    }

    public function testMemberPageOffersTheTemporaryAddButton(): void
    {
        $id = $this->seedMember();

        $body = $this->showMember($id)->getBody();

        $this->assertStringContainsString('Voir le site à sa place', $body);
        $this->assertStringContainsString("/admin/members/{$id}/temporary-access", $body);
        $this->assertStringNotContainsString('Retirer de ma liste', $body);
    }

    /**
     * The block changes the READER's session, not the member — the
     * « Votre session » label is what says so, and the full text is what
     * makes anyone dare click (ARCHITECTURE.md §8.42).
     */
    public function testTheTemporaryAccessCardKeepsItsFullExplanationAndItsSessionLabel(): void
    {
        $body = $this->showMember($this->seedMember())->getBody();

        $this->assertStringContainsString('Votre session', $body);
        $this->assertStringContainsString(
            "L'ajout lui-même n'enregistre rien",
            $body
        );
    }

    public function testMemberPageOffersRemovalForTheMemberCurrentlyAdded(): void
    {
        $id = $this->seedMember();
        TemporaryMemberSession::set($id);

        $body = $this->showMember($id)->getBody();

        $this->assertStringContainsString('Retirer de ma liste', $body);
        $this->assertStringContainsString('/admin/members/temporary-access/remove', $body);

        TemporaryMemberSession::clear();
    }

    public function testMemberPageOfAnotherMemberStillOffersTheAddButton(): void
    {
        $id = $this->seedMember();
        TemporaryMemberSession::set($id + 1000);

        $body = $this->showMember($id)->getBody();

        $this->assertStringNotContainsString('Retirer de ma liste', $body);

        TemporaryMemberSession::clear();
    }

    public function testMemberPageRendersEveryDeskFieldTheDetailCardCarried(): void
    {
        $id = $this->seedMember();

        $body = $this->showMember($id)->getBody();

        $this->assertStringContainsString('Données Desk', $body);
        $this->assertStringContainsString('jean@ex.be', $body);
        // Phone normalized for display.
        $this->assertStringContainsString('+32 476 12 34 56', $body);
        $this->assertStringContainsString('Animateur', $body);
        // The Desk half stays read-only, and says so.
        $this->assertStringContainsString('lecture seule', $body);
    }

    /**
     * The old « Données du site » heading is gone on purpose: it stopped
     * meaning anything once the page grew, since everything past the Desk
     * half is site data. The three actions are three cards now.
     */
    public function testTheThreeSiteActionsAreThreeSeparateCards(): void
    {
        $body = $this->showMember($this->seedMember(asAnime: true))->getBody();

        $this->assertStringNotContainsString('Données du site', $body);
        $this->assertStringContainsString('Année dans la branche', $body);
        $this->assertStringContainsString('Départ', $body);
        $this->assertStringContainsString('Voir le site à sa place', $body);
    }

    /**
     * « Année dans la branche » is an animé's fact, and the write behind
     * those buttons refuses anybody else. Offered on a page where every
     * click answers 403, the card is a dead end — so it is not offered.
     * « Départ » beside it is deliberately reachable for staff too (its
     * own comment in the template says so), which is why only one of the
     * two disappears here.
     */
    public function testTheOffsetCardIsNotOfferedOnAStaffMemberPage(): void
    {
        $body = $this->showMember($this->seedMember())->getBody();

        $this->assertStringNotContainsString('id="scout-year-offset-card"', $body);
        $this->assertStringNotContainsString('Année dans la branche', $body);
        $this->assertStringContainsString('Départ', $body);
    }

    public function testMemberPageShowsScoutYearOffsetControlAndBranchYearLabel(): void
    {
        // 2014-01-01 → raw age 11 in scout year 2025-2026 (reference year 2025)
        // → louveteaux, 4e année.
        $id = $this->seedMember('2014-01-01', asAnime: true);

        $body = $this->showMember($id)->getBody();

        $this->assertStringContainsString('id="scout-year-offset-card"', $body);
        $this->assertStringContainsString('data-offset="-1"', $body);
        $this->assertStringContainsString('data-offset="0"', $body);
        $this->assertStringContainsString('data-offset="1"', $body);
        $this->assertStringContainsString('4e année louveteaux', $body);
        $this->assertStringContainsString('#639922', $body);
        // No offset set yet → "Normal" is the active segment.
        $this->assertMatchesRegularExpression('/offset-btn active"\s+data-offset="0"/', $body);
    }

    public function testMemberPageShowsDepartureControl(): void
    {
        $id = $this->seedMember();

        $body = $this->showMember($id)->getBody();

        $this->assertStringContainsString('id="departure-card"', $body);
        $this->assertStringContainsString('Part l\'année prochaine', $body);
        // Not marked as leaving yet — checkbox unchecked, comment row hidden.
        $this->assertDoesNotMatchRegularExpression('/id="departure-checkbox"[^>]*checked/', $body);
        $this->assertMatchesRegularExpression('/id="departure-comment-row" style="display:none;"/', $body);
    }

    public function testMemberPageReflectsExistingDepartureMarking(): void
    {
        $id = $this->seedMember();
        $departureService = new DepartureService(new DepartureRepository($this->pdo, $this->enc), new JournalService(new JournalRepository($this->pdo)));
        $departureService->markLeaving($id, 'Déménagement');

        $body = $this->showMember($id)->getBody();

        $this->assertMatchesRegularExpression('/id="departure-checkbox"[^>]*checked/', $body);
        $this->assertStringContainsString('Déménagement', $body);
    }

    public function testMemberPageIsNotFoundForAMemberYearThatDoesNotExist(): void
    {
        $this->seedMember();

        $this->assertSame(404, $this->showMember(99999)->getStatusCode());
    }

    /**
     * The old "belongs to the effective scout year, or 404" check is
     * deliberately gone: it would 404 every former member, which is
     * exactly who the widened search exists to find.
     */
    public function testAFormerMembersPageOpensRatherThanAnsweringNotFound(): void
    {
        $memberYearId = $this->seedMemberInPastYear();

        $response = $this->showMember($memberYearId);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Camille', $response->getBody());
    }

    /**
     * Decided: the page always shows the member's LAST KNOWN year, and
     * names it. Someone looking up a former member wants their most
     * recent details — and without the year being stated a chef d'unité
     * reads them as current and phones a number that stopped working
     * years ago.
     */
    public function testAFormerMembersPageNamesTheYearItIsShowing(): void
    {
        $memberYearId = $this->seedMemberInPastYear();

        $body = $this->showMember($memberYearId)->getBody();

        $this->assertStringContainsString('2024-2025', $body);
        $this->assertStringContainsString('la dernière année', $body);
    }

    public function testAPastYearLinkNormalisesOntoTheMembersMostRecentYear(): void
    {
        // Same person, two annual rows: the older id is what an old link
        // or a widened search may carry, and the page shows the newer.
        $pastYearId = (new ScoutYearService($this->pdo))->ensureYear('2024-2025');
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('D-span')");
        $memberId = (int) $this->pdo->lastInsertId();

        $stmt = $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, totem_encrypted, is_active)
             VALUES (?, ?, ?, ?, ?, 1)'
        );
        $stmt->execute([
            $memberId, $pastYearId,
            $this->enc->encrypt('Camille', 'member_years.first_name'),
            $this->enc->encrypt('SPAN', 'member_years.last_name'),
            $this->enc->encrypt('vieuxtotem', 'member_years.totem'),
        ]);
        $oldMemberYearId = (int) $this->pdo->lastInsertId();

        $stmt->execute([
            $memberId, $this->yearId,
            $this->enc->encrypt('Camille', 'member_years.first_name'),
            $this->enc->encrypt('SPAN', 'member_years.last_name'),
            $this->enc->encrypt('totemrecent', 'member_years.totem'),
        ]);

        $body = $this->showMember($oldMemberYearId)->getBody();

        $this->assertStringContainsString('Totemrecent', $body);
        $this->assertStringNotContainsString('Vieuxtotem', $body);
        // The year it lands on IS the effective one, so no banner.
        $this->assertStringNotContainsString('la dernière année', $body);
    }

    public function testMemberPageIsNotFoundForANonPositiveId(): void
    {
        $this->assertSame(404, $this->showMember(0)->getStatusCode());
    }

    /**
     * The page lists the member's private documents — the reverse of what
     * it used to say, and deliberately (ARCHITECTURE.md §8.3, SECURITY.md
     * §6). What is pinned here is the sentence that comes with them: a
     * reader must learn from the page itself that opening one is recorded,
     * and that an animateur de section sees none of this.
     */
    public function testMemberPageListsPrivateDocumentsAndSaysWhatThatCosts(): void
    {
        $memberYearId = $this->seedMember();
        $body = $this->showMember($memberYearId)->getBody();

        $this->assertStringContainsString('Documents privés', $body);
        $this->assertStringContainsString('chaque ouverture est consignée au journal du site', $body);
        $this->assertStringContainsString('Un animateur de section n\'y a pas accès', $body);
        $this->assertStringContainsString('Aucun document privé pour ce membre', $body);
    }

    /** A document, its link and the one thing to do with it. */
    public function testEachPrivateDocumentIsOpenableAndResendable(): void
    {
        [$memberYearId, $documentId] = $this->seedMemberWithDocument();

        $body = $this->showMember($memberYearId)->getBody();

        $this->assertStringContainsString('Attestation fiscale 2025', $body);
        $this->assertStringContainsString(
            '/admin/members/' . $memberYearId . '/documents/' . $documentId . '/renvoyer',
            $body
        );
        $this->assertStringContainsString('Renvoyer par e-mail', $body);
    }

    public function testTheSearchPageNoLongerRendersTheDetailInline(): void
    {
        $id = $this->seedMember();

        $body = $this->controller->index($this->get(['q' => 'dupont']), [])->getBody();

        $this->assertStringNotContainsString('Données Desk', $body);
        // ...and each result links to the member's own page instead of
        // carrying the query along in a ?member= parameter.
        $this->assertStringContainsString('href="/admin/members/' . $id . '"', $body);
    }

    // --- Notes internes ---

    public function testANoteAddedFromThePageAppearsOnItWithItsAuthorAndDate(): void
    {
        $id = $this->seedMember();

        $this->controller->addNote($this->post($id, ['body' => 'Allergie signalée.']), ['id' => (string) $id]);

        $body = $this->showMember($id)->getBody();
        $this->assertStringContainsString('Allergie signalée.', $body);
        $this->assertStringContainsString('Notes internes', $body);
    }

    public function testTheNotesBlockSaysWhoItIsForAndWhoItIsNotFor(): void
    {
        $body = $this->showMember($this->seedMember())->getBody();

        $this->assertStringContainsString("Staff d'unité uniquement", $body);
        $this->assertStringContainsString('Jamais visible par le membre ni par ses parents', $body);
    }

    public function testAnEmptyNoteIsRefusedWithAMessageAndWritesNothing(): void
    {
        $id = $this->seedMember();

        $this->controller->addNote($this->post($id, ['body' => '  ']), ['id' => (string) $id]);

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM member_notes')->fetchColumn());
    }

    public function testANoteCanBeCorrectedAndDeletedFromThePage(): void
    {
        $id = $this->seedMember();
        $this->controller->addNote($this->post($id, ['body' => 'Première version.']), ['id' => (string) $id]);
        $noteId = (int) $this->pdo->query('SELECT id FROM member_notes')->fetchColumn();

        $this->controller->updateNote(
            $this->post($id, ['body' => 'Version corrigée.']),
            ['id' => (string) $id, 'note_id' => (string) $noteId]
        );
        $this->assertStringContainsString('Version corrigée.', $this->showMember($id)->getBody());

        $this->controller->deleteNote(
            $this->post($id, []),
            ['id' => (string) $id, 'note_id' => (string) $noteId]
        );
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM member_notes')->fetchColumn());
    }

    public function testAnEmptiedCorrectionIsRefusedAndTheNoteKeepsItsText(): void
    {
        $id = $this->seedMember();
        $this->controller->addNote($this->post($id, ['body' => 'Version d’origine.']), ['id' => (string) $id]);
        \Core\Http\FlashMessage::get();
        $noteId = (int) $this->pdo->query('SELECT id FROM member_notes')->fetchColumn();

        $response = $this->controller->updateNote(
            $this->post($id, ['body' => '   ']),
            ['id' => (string) $id, 'note_id' => (string) $noteId]
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/admin/members/' . $id, $response->getHeaders()['Location'] ?? null);
        $this->assertSame(
            ['type' => 'error', 'message' => 'Une note ne peut pas être vide.'],
            \Core\Http\FlashMessage::get()
        );
        $this->assertStringContainsString('Version d’origine.', $this->showMember($id)->getBody());
        $this->assertSame(
            0,
            (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'member_note_updated'")
                ->fetchColumn()
        );
    }

    /**
     * A note id from the URL that belongs to another member: the page of
     * the first one cannot delete it, and says it does not know it.
     */
    public function testANoteOfAnotherMemberCannotBeDeletedFromThisPage(): void
    {
        $other = $this->seedMember(firstName: 'paul');
        $this->controller->addNote($this->post($other, ['body' => 'Note sur Paul.']), ['id' => (string) $other]);
        \Core\Http\FlashMessage::get();
        $noteId = (int) $this->pdo->query('SELECT id FROM member_notes')->fetchColumn();
        $id = $this->seedMember();

        $response = $this->controller->deleteNote(
            $this->post($id, []),
            ['id' => (string) $id, 'note_id' => (string) $noteId]
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/admin/members/' . $id, $response->getHeaders()['Location'] ?? null);
        $this->assertSame(
            ['type' => 'error', 'message' => 'Cette note est introuvable.'],
            \Core\Http\FlashMessage::get()
        );
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM member_notes')->fetchColumn());
        $this->assertSame(
            0,
            (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'member_note_deleted'")
                ->fetchColumn()
        );
    }

    /**
     * Decided: /admin/members/export never gains this column, even though
     * every one of its readers is a chef d'unité. An exported file leaves
     * the site's protections — it travels by email, lands in a shared
     * folder, and survives the departure of whoever produced it.
     */
    public function testTheMemberExportNeverCarriesTheNotes(): void
    {
        $id = $this->seedMember();
        $this->controller->addNote($this->post($id, ['body' => 'Parents séparés.']), ['id' => (string) $id]);

        $rows = $this->exportToRows(['q' => 'dupont']);

        foreach ($rows as $row) {
            $this->assertStringNotContainsString('Parents séparés', implode('|', array_map('strval', $row)));
        }
        $header = implode('|', array_map('strval', $rows[0]));
        $this->assertStringNotContainsStringIgnoringCase('note', $header);
    }

    // --- POST /admin/members/{id}/documents/{document_id}/renvoyer -------

    /**
     * @return array{0: int, 1: int} member_year id, member_document id
     */
    private function seedMemberWithDocument(string $title = 'Attestation fiscale 2025', string $firstName = 'jean'): array
    {
        $memberYearId = $this->seedMember(null, $firstName);
        $memberId = (int) $this->pdo
            ->query('SELECT member_id FROM member_years WHERE id = ' . $memberYearId)
            ->fetchColumn();

        $fileId = $this->fileStorage->store(
            '%PDF-1.4 fake',
            'application/pdf',
            'attestation.pdf',
            'attestations/documents',
            'identified',
            'attestations',
            null,
            $memberId
        );
        $documentId = (new \Core\Member\MemberDocumentRepository($this->pdo))
            ->create($memberId, $this->yearId, $title, $fileId, null);

        return [$memberYearId, $documentId];
    }

    private function resend(int $memberYearId, int $documentId): \Core\Http\Response
    {
        return $this->controller->resendDocument(
            new Request(
                'POST',
                '/admin/members/' . $memberYearId . '/documents/' . $documentId . '/renvoyer',
                [],
                ['_csrf_token' => CsrfGuard::generateToken()],
                [],
                []
            ),
            ['id' => (string) $memberYearId, 'document_id' => (string) $documentId]
        );
    }

    /**
     * The gesture the Staff d'Unité bypass exists for: a family says they
     * received nothing, and the document goes out again as an attachment.
     */
    public function testAStaffResendSendsTheDocumentToTheMembersOwnAddress(): void
    {
        [$memberYearId, $documentId] = $this->seedMemberWithDocument();

        $response = $this->resend($memberYearId, $documentId);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertCount(1, $this->mailTransport->delivered);

        $mail = $this->mailTransport->delivered[0];
        $this->assertSame('jean@ex.be', $mail->getToAddresses()[0][0]);
        $this->assertStringEndsWith('Attestation fiscale 2025 — Jean Dupont', $mail->Subject);
        $this->assertCount(1, $mail->getAttachments());
    }

    /**
     * Issue #1096: the resend names the member of the sheet — whose the
     * document was just checked to be — in the subject and both bodies,
     * written as the screens write it and escaped in the HTML.
     */
    public function testAResendNamesTheMemberTheDocumentBelongsTo(): void
    {
        [$memberYearId, $documentId] = $this->seedMemberWithDocument('Attestation fiscale 2025', "zoé-lou <d'arc>");

        $this->resend($memberYearId, $documentId);

        $this->assertCount(1, $this->mailTransport->delivered);
        $mail = $this->mailTransport->delivered[0];
        $name = \Core\Service\TextNormalizerService::normalizeName("zoé-lou <d'arc> DUPONT");
        $this->assertStringEndsWith('Attestation fiscale 2025 — ' . $name, $mail->Subject);
        $this->assertStringContainsString(
            'concernant <strong>' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '</strong>',
            $mail->Body
        );
        $this->assertStringNotContainsString("<d'Arc>", $mail->Body, 'the name is escaped in the HTML');
        $this->assertStringContainsString('concernant ' . $name . '.', $mail->AltBody);
    }

    /**
     * A document id in a request body is a request, never an authority
     * (SECURITY.md §3). Without this check the route would mail any private
     * document on the site to any address reachable through a member sheet.
     */
    public function testADocumentBelongingToSomebodyElseIsRefused(): void
    {
        [$memberYearId] = $this->seedMemberWithDocument();
        [, $otherDocumentId] = $this->seedMemberWithDocument('Attestation de quelqu\'un d\'autre');

        $response = $this->resend($memberYearId, $otherDocumentId);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame([], $this->mailTransport->delivered);
    }

    public function testAResendWithoutAValidCsrfTokenSendsNothing(): void
    {
        [$memberYearId, $documentId] = $this->seedMemberWithDocument();

        $this->controller->resendDocument(
            new Request(
                'POST',
                '/admin/members/' . $memberYearId . '/documents/' . $documentId . '/renvoyer',
                [],
                ['_csrf_token' => 'invalide'],
                [],
                []
            ),
            ['id' => (string) $memberYearId, 'document_id' => (string) $documentId]
        );

        $this->assertSame([], $this->mailTransport->delivered);
    }

    /**
     * A copy of a nominative document leaving the site is worth the same
     * trace as one being read: `security` level, identifiers only.
     */
    public function testAResendIsJournaledAsASecurityEventNamingNobody(): void
    {
        [$memberYearId, $documentId] = $this->seedMemberWithDocument();

        $this->resend($memberYearId, $documentId);

        $rows = $this->pdo
            ->query("SELECT * FROM event_log WHERE event_type = 'member_document_resent'")
            ->fetchAll(\PDO::FETCH_ASSOC);

        $this->assertCount(1, $rows);
        $this->assertSame('security', $rows[0]['level']);
        $this->assertStringNotContainsString('@', (string) $rows[0]['context']);
        $this->assertStringNotContainsString('@', (string) $rows[0]['description']);
        $this->assertSame(
            $documentId,
            json_decode((string) $rows[0]['context'], true)['member_document_id']
        );
    }

    /** A refused send is said out loud, and journals no success. */
    public function testAFailedResendSaysSoAndRecordsNothing(): void
    {
        [$memberYearId, $documentId] = $this->seedMemberWithDocument();
        $this->mailTransport->refuse = true;

        $response = $this->resend($memberYearId, $documentId);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(
            0,
            (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type = 'member_document_resent'")->fetchColumn()
        );
    }

    /**
     * **The flash a chef d'unité reads has to be true**, and for a while
     * it was the opposite of true.
     *
     * Suppression returned from a `void` method, so the controller saw a
     * success, journalled `member_document_resent` and flashed « Document
     * renvoyé par e-mail » — for a message the site had deliberately not
     * sent. The generic failure message would be wrong in the other
     * direction: « Vérifiez l'adresse du membre, puis réessayez » points
     * at an address that is fine and advises a retry that will be
     * suppressed exactly the same way.
     *
     * The sentence names no address, because it reaches a screen
     * (SECURITY.md §11), and it names the member's own page as well as
     * « Rebonds »: this route floors at `admin` and « Rebonds » is
     * `superadmin`, so the obvious advice is advice half the readers
     * cannot follow.
     */
    public function testAResendToASuspendedAddressSaysWhyAndSendsNothing(): void
    {
        [$memberYearId, $documentId] = $this->seedMemberWithDocument();
        $this->suspend('jean@ex.be');

        $response = $this->resend($memberYearId, $documentId);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame([], $this->mailTransport->delivered, 'a suspended address must stop receiving.');

        $flash = \Core\Http\FlashMessage::get();
        $this->assertNotNull($flash);
        $this->assertSame('error', $flash['type'], 'a message nobody received is not a success.');
        $this->assertStringContainsString('suspendue', $flash['message']);
        $this->assertStringNotContainsString('jean@ex.be', $flash['message']);
        $this->assertStringNotContainsString('réessayez', $flash['message'], 'retrying cannot work here.');

        $this->assertSame(
            0,
            (int) $this->pdo->query(
                "SELECT COUNT(*) FROM event_log WHERE event_type = 'member_document_resent'"
            )->fetchColumn(),
            'nothing left, so nothing is journalled as having left.'
        );
    }

    /**
     * Issue #1543: the latest record decides, even empty. Desk removed the
     * address from this year's record: last year's address is the parent
     * the unit set aside, and the resend refuses rather than writing there.
     */
    public function testAResendNeverGoesToAnAddressDeskRemovedFromTheLatestRecord(): void
    {
        [$memberYearId, $documentId] = $this->seedMemberWithDocument();
        $memberId = $this->memberIdOf($memberYearId);
        $this->pdo->exec(
            "UPDATE member_years SET email_encrypted = NULL, email_blind_index = NULL WHERE id = {$memberYearId}"
        );
        $this->recordInPastYear($memberId, 'removed-parent@ex.be');

        $this->resend($memberYearId, $documentId);

        $this->assertSame([], $this->mailTransport->delivered);
        $this->assertSame('error', \Core\Http\FlashMessage::get()['type'] ?? null);
    }

    /**
     * The maintainer's decision on issue #1543: the Desk address and every
     * confirmed secondary address, one message each.
     */
    public function testAResendGoesToTheDeskAddressAndEachConfirmedSecondaryOne(): void
    {
        [$memberYearId, $documentId] = $this->seedMemberWithDocument();
        $this->secondaryAddress($this->memberIdOf($memberYearId), 'co-parent@ex.be');

        $this->resend($memberYearId, $documentId);

        $recipients = array_map(
            static fn (\PHPMailer\PHPMailer\PHPMailer $mail): array => array_column($mail->getToAddresses(), 0),
            $this->mailTransport->delivered
        );
        $this->assertSame([['jean@ex.be'], ['co-parent@ex.be']], $recipients, 'one message per address');
        $this->assertSame(
            ['type' => 'success', 'message' => 'Document renvoyé par e-mail.'],
            \Core\Http\FlashMessage::get()
        );
    }

    /** One address suspended, the other reached: said as a warning, counted in the journal. */
    public function testAResendThatReachesOnlySomeAddressesSaysSo(): void
    {
        [$memberYearId, $documentId] = $this->seedMemberWithDocument();
        $this->secondaryAddress($this->memberIdOf($memberYearId), 'co-parent@ex.be');
        $this->suspend('jean@ex.be');

        $this->resend($memberYearId, $documentId);

        $this->assertCount(1, $this->mailTransport->delivered);
        $flash = \Core\Http\FlashMessage::get();
        $this->assertSame('warning', $flash['type'] ?? null);
        $this->assertStringNotContainsString('@', (string) ($flash['message'] ?? ''));
        $context = json_decode((string) $this->pdo->query(
            "SELECT context FROM event_log WHERE event_type = 'member_document_resent'"
        )->fetchColumn(), true);
        $this->assertSame(1, $context['sent_count'] ?? null);
        $this->assertSame(1, $context['unreached_count'] ?? null);
    }

    /** Every address suspended: the suspension is said, not « réessayez » (review of #1543). */
    public function testAResendWhoseAddressesAreAllSuspendedSaysWhy(): void
    {
        [$memberYearId, $documentId] = $this->seedMemberWithDocument();
        $this->secondaryAddress($this->memberIdOf($memberYearId), 'co-parent@ex.be');
        $this->suspend('jean@ex.be');
        $this->suspend('co-parent@ex.be');

        $this->resend($memberYearId, $documentId);

        $this->assertSame([], $this->mailTransport->delivered);
        $flash = \Core\Http\FlashMessage::get();
        $this->assertSame('error', $flash['type'] ?? null);
        $this->assertStringContainsString('suspendue', (string) ($flash['message'] ?? ''));
        $this->assertStringNotContainsString('réessayez', (string) ($flash['message'] ?? ''));
    }

    private function memberIdOf(int $memberYearId): int
    {
        return (int) $this->pdo->query('SELECT member_id FROM member_years WHERE id = ' . $memberYearId)->fetchColumn();
    }

    private function recordInPastYear(int $memberId, string $email): void
    {
        $pastYearId = (new ScoutYearService($this->pdo))->ensureYear('2024-2025');
        $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted,
                                       email_encrypted, email_blind_index, is_active)
             VALUES (?, ?, ?, ?, ?, ?, 1)'
        )->execute([
            $memberId,
            $pastYearId,
            $this->enc->encrypt('jean', 'member_years.first_name'),
            $this->enc->encrypt('DUPONT', 'member_years.last_name'),
            $this->enc->encrypt($email, 'member_years.email'),
            $this->enc->blindIndex($email, 'email'),
        ]);
    }

    private function secondaryAddress(int $memberId, string $email): void
    {
        (new \Core\Member\MemberEmailRepository($this->pdo, $this->enc))->create(
            $memberId,
            $email,
            \Core\Member\MemberEmail::SOURCE_MANUAL,
            \Core\Member\MemberEmail::STATUS_VALID,
            null,
            null
        );
    }

    // --- Addresses suspended after repeated bounces (issue #1497) ---

    /**
     * « Je n'ai pas reçu mon attestation » — the page answers it: the
     * address is suspended, since when, why in plain words, and what
     * lifts it. It offers no button: lifting a block is the member's
     * gesture or a super-admin's, and the page only says where.
     */
    public function testASuspendedAddressIsSignalledWithItsDateAndReason(): void
    {
        $id = $this->seedMember();
        $this->suspend('jean@ex.be');

        $body = $this->showMember($id)->getBody();

        $this->assertStringContainsString('data-email-suspension', $body);
        $this->assertStringContainsString('Suspendue depuis le 1 mars 2026', $body);
        $this->assertStringContainsString('Raison : Adresse inexistante.', $body);
        $this->assertStringContainsString('« Réessayer cette adresse »', $body);
        $this->assertStringContainsString('Rebonds', $body);
        $this->assertStringNotContainsString('bounce-unblock', $body, 'no unblock control on this page.');
        $this->assertStringNotContainsString('/reprise', $body, 'no unblock control on this page.');
        // Never the code or the remote server's words (SECURITY.md §11).
        $this->assertStringNotContainsString('5.1.1', $body);
    }

    /** An address the site still writes to carries no mention at all. */
    public function testAnAddressThatIsNotSuspendedCarriesNoMention(): void
    {
        $body = $this->showMember($this->seedMember())->getBody();

        $this->assertStringNotContainsString('data-email-suspension', $body);
        $this->assertStringNotContainsString('Suspendue depuis', $body);
    }

    /** Once reactivated, the mention is gone. */
    public function testAReactivatedAddressIsNoLongerSignalled(): void
    {
        $id = $this->seedMember();
        $this->suspend('jean@ex.be');
        $states = new \Core\Mail\Feedback\Bounce\BounceStateRepository($this->pdo, $this->enc);
        $state = $states->find('jean@ex.be');
        self::assertNotNull($state);
        $this->assertTrue(
            (new \Core\Mail\Feedback\Bounce\BounceService($states))->unblock($state->id, true),
            'premise: the block is lifted'
        );

        $body = $this->showMember($id)->getBody();

        $this->assertStringNotContainsString('data-email-suspension', $body);
        $this->assertStringNotContainsString('Suspendue depuis', $body);
    }

    /**
     * The mention rides on the page's own route and nothing else, so it
     * takes exactly the page's floor: the real controller behind the real
     * guard answers an admin with the mention and refuses a chef de
     * section — and an identified member — before a byte of it is built.
     */
    public function testTheMentionIsBehindExactlyThePagesOwnFloor(): void
    {
        $id = $this->seedMember();
        $this->suspend('jean@ex.be');

        $router = new \Core\Http\Router();
        $router->addRoute('GET', '/admin/members/{id}', MemberSearchController::class, 'show', 'admin');
        $configFile = sys_get_temp_dir() . '/test_app_config_' . uniqid() . '.php';
        file_put_contents($configFile, "<?php\nreturn ['site_name' => 'Test', 'debug' => false];");
        $twig = TestTwig::create([], ['param' => fn(string $k) => 'Test']);
        foreach (['site_name' => 'Test', 'is_authenticated' => true, 'current_user_email' => null,
            'current_user_role' => 'chief', 'config_mode' => false, 'temporary_member_name' => null,
            'cookie_consent_given' => true, 'menus' => null, 'csp_nonce' => 'n'] as $name => $value) {
            $twig->addGlobal($name, $value);
        }
        $front = new \Core\Http\FrontController($router, $twig, new \Core\Config\AppConfig($configFile));
        $front->registerController(MemberSearchController::class, $this->controller);
        $request = new Request('GET', '/admin/members/' . $id, [], [], [], []);

        try {
            AuthSession::login(1, 'admin@test.be', 'admin');
            $allowed = $front->handle($request);
            $this->assertSame(200, $allowed->getStatusCode());
            $this->assertStringContainsString('Suspendue depuis', $allowed->getBody());

            AuthSession::login(1, 'superadmin@test.be', 'superadmin');
            $this->assertStringContainsString('Suspendue depuis', $front->handle($request)->getBody());

            foreach (['chief', 'identified'] as $role) {
                AuthSession::login(1, $role . '@test.be', $role);
                $refused = $front->handle($request);
                $this->assertSame(403, $refused->getStatusCode(), $role . ' must not reach the page.');
                $this->assertStringNotContainsString('Suspendue depuis', $refused->getBody());
                $this->assertStringNotContainsString('jean@ex.be', $refused->getBody());
            }
        } finally {
            @unlink($configFile);
            AuthSession::login(1, 'admin@test.be', 'admin');
        }
    }

    /** The address is on file, was written to, bounced twice, and is blocked. */
    private function suspend(string $email): void
    {
        $states = new \Core\Mail\Feedback\Bounce\BounceStateRepository($this->pdo, $this->enc);
        $t = new \DateTimeImmutable('2026-03-01 09:00:00');

        \Tests\DatabaseTestHelper::markAddressOnFile($this->pdo, $email);
        $states->recordSend($email, $t);
        $state = $states->record(
            $email,
            \Core\Mail\Feedback\Bounce\BounceCategory::NoSuchAddress,
            \Core\Mail\Feedback\Bounce\BounceSeverity::Permanent,
            '5.1.1',
            $t->modify('+1 minute'),
            [$states->markerFor($email, $t->modify('+1 minute'))]
        );
        self::assertNotNull($state);
        $states->block($state->id, $t->modify('+2 minutes'));
    }

    /**
     * @param array<string, mixed> $body
     */
    private function post(int $memberYearId, array $body): Request
    {
        $body['_csrf_token'] = CsrfGuard::generateToken();

        return new Request('POST', '/admin/members/' . $memberYearId . '/notes', [], $body, [], []);
    }

    // --- GET /admin/members/export (all results, or the checked selection) ---

    /**
     * @param array<string, mixed> $query
     * @return array<int, array<int, mixed>> the exported sheet as rows (header row included)
     */
    private function exportToRows(array $query): array
    {
        $response = $this->controller->export(new Request('GET', '/admin/members/export', $query, [], [], []), []);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('spreadsheetml', (string) $response->getHeaders()['Content-Type']);

        $path = tempnam(sys_get_temp_dir(), 'export_') . '.xlsx';
        file_put_contents($path, $response->getBody());
        try {
            $spreadsheet = (new \PhpOffice\PhpSpreadsheet\Reader\Xlsx())->load($path);
            return $spreadsheet->getSheet(0)->toArray(null, true, true, false);
        } finally {
            @unlink($path);
        }
    }

    /** Issue #2245: submitting the search with no text shows the whole list. */
    public function testAnEmptySearchListsEveryMemberOfTheFilter(): void
    {
        $active = $this->seedMember(firstName: 'aline');
        $inactive = $this->seedMember(firstName: 'bruno', active: false);
        $this->seedMemberInPastYear();

        $body = $this->controller->index($this->get(['q' => '  ']), [])->getBody();
        $this->assertStringContainsString('/admin/members/' . $active, $body);
        $this->assertStringNotContainsString('/admin/members/' . $inactive, $body);
        $this->assertStringNotContainsString('Entrez un nom', $body);

        $all = $this->controller->index($this->get(['q' => '', 'scope' => 'all', 'annees' => '1']), [])->getBody();
        $this->assertStringContainsString('/admin/members/' . $inactive, $all);
        // Never widened to every year without a text to look for. The row
        // shows the name as normalize_name writes it, and a widened search
        // for it does find the person.
        $this->assertStringNotContainsString('Ancienne', $all);
        $widened = $this->controller->index($this->get(['q' => 'ancienne', 'annees' => '1']), [])->getBody();
        $this->assertStringContainsString('Ancienne', $widened);
        // `download`: the page stays, so no navigation bar may start.
        $this->assertMatchesRegularExpression('/download\s+id="member-export-all-link"/', $all);
    }

    public function testTheWidenedSearchDoesNotOfferTheSelectionShortcut(): void
    {
        $this->seedMember();

        $body = $this->controller->index($this->get(['q' => 'dupont', 'annees' => '1']), [])->getBody();

        $this->assertStringContainsString('Exporter les résultats', $body);
        $this->assertStringNotContainsString('id="member-export-all-link"', $body);
    }

    public function testAnEmptySearchExportsTheWholeList(): void
    {
        $this->seedMember(firstName: 'aline');
        $this->seedMember(firstName: 'bruno', active: false);
        $this->pdo->exec("INSERT INTO fee_categories (desk_code, label) VALUES ('F_F_COTISATION FAMILLE', 'Famille')");
        $this->pdo->prepare('UPDATE member_years SET fee_category_id = ?')
            ->execute([(int) $this->pdo->lastInsertId()]);

        $rows = $this->exportToRows(['q' => '']);
        $this->assertCount(2, $rows);
        $this->assertSame('F_F_COTISATION FAMILLE', $rows[1][array_search('Tarif Desk', $rows[0], true)]);
        $this->assertCount(3, $this->exportToRows(['q' => '', 'scope' => 'all']));
    }

    public function testExportWithoutAnySearchReturns400(): void
    {
        $this->seedMember();

        $response = $this->controller->export(new Request('GET', '/admin/members/export', [], [], [], []), []);

        $this->assertSame(400, $response->getStatusCode());
    }

    public function testExportOfSearchResultsProducesTheCanonicalXlsx(): void
    {
        $this->seedMember();

        $rows = $this->exportToRows(['q' => 'dupont']);

        $this->assertCount(2, $rows); // header + one member
        // Canonical columns, mail-merge-reusable headers included.
        $this->assertContains('Identifiant Desk', $rows[0]);
        $this->assertContains('Email(s)', $rows[0]);
        $this->assertContains('jean', $rows[1]);

        // The journal records counts only — never the query text, which is
        // typically somebody's name.
        $log = $this->pdo->query("SELECT * FROM event_log WHERE event_type = 'member_search_exported'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($log);
        $this->assertStringNotContainsString('dupont', (string) $log['context']);
    }

    public function testExportOfASelectionOnlyExportsValidatedIds(): void
    {
        $id = $this->seedMember();

        // A forged/stale id alongside the real one is silently dropped.
        $rows = $this->exportToRows(['q' => 'dupont', 'selected' => [(string) $id, '99999']]);

        $this->assertCount(2, $rows); // header + the one validated member
    }

    public function testExportWithNothingToExportReturns400(): void
    {
        $this->seedMember();
        $response = $this->controller->export(new Request('GET', '/admin/members/export', ['q' => 'zzznothing'], [], [], []), []);
        $this->assertSame(400, $response->getStatusCode());
    }

    public function testSearchPageOffersTheExportControls(): void
    {
        $this->seedMember();

        $body = $this->controller->index($this->get(['q' => 'dupont']), [])->getBody();

        $this->assertStringContainsString('/admin/members/export?q=dupont', $body);
        $this->assertStringContainsString('Exporter la sélection', $body);
        $this->assertStringContainsString('name="selected[]"', $body);
        $this->assertStringContainsString('Tout sélectionner', $body);
    }
}
