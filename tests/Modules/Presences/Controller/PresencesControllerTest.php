<?php

declare(strict_types=1);

namespace Tests\Modules\Presences\Controller;

use Core\Config\AppConfig;
use Core\Http\FrontController;
use Core\Http\Request;
use Tests\RequestWithInput;
use Core\Http\Router;
use Core\ScoutYear\EffectiveScoutYear;
use Core\ScoutYear\ScoutYearResolver;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\EncryptionService;
use Core\Security\Role;
use Modules\Presences\Controller\PresencesController;
use Modules\Presences\Repository\PresenceRepository;
use Modules\Presences\Service\PresenceRegisterService;
use Modules\Presences\Value\PresenceStatus;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Presences\PresencesTestHelper;
use Tests\TestTwig;
use Twig\Environment;

/**
 * The routes, end to end: the RBAC floor the router enforces
 * (`role_min: chief`), and the section boundary the controller adds on
 * top of it — which is the one the hierarchy cannot express.
 *
 * The write endpoint is here too, because that is where an over-trusting
 * page would do its damage: the event id AND the animé id are re-derived
 * server-side on every call, and neither is taken from the page the
 * request came from.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class PresencesControllerTest extends TestCase
{
    /** A family's word a test can find anywhere: ASCII, so no encoding hides it. */
    private const PRIVATE_WORD = 'PrivateFamilyWord1713';

    private \PDO $pdo;
    private EncryptionService $encryption;
    private Environment $twig;
    private AppConfig $config;
    private string $configFile = '';
    private int $scoutYearId;
    private int $sectionA;
    private int $sectionB;
    private int $eventA;
    private int $eventB;
    private int $animeA;
    private int $animeB;
    private ?int $familyAccount = null;

    protected function setUp(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $_SESSION = [];

        $this->twig = TestTwig::create(['presences'], ['param' => static fn (string $key, $default = '') => 'Test']);
        $this->twig->addGlobal('site_name', 'Test');
        $this->twig->addGlobal('is_authenticated', true);
        $this->twig->addGlobal('current_user_email', 'akela@test.be');
        $this->twig->addGlobal('current_user_role', 'chief');
        $this->twig->addGlobal('config_mode', false);
        $this->twig->addGlobal('cookie_consent_given', true);
        $this->twig->addGlobal('menus', null);
        $this->twig->addGlobal('csp_nonce', 'n');

        $configFile = sys_get_temp_dir() . '/test_presences_config_' . uniqid() . '.php';
        $this->configFile = $configFile;
        file_put_contents($configFile, "<?php\nreturn ['site_name' => 'Test', 'debug' => false];");
        $this->config = new AppConfig($configFile);

        $this->pdo = DatabaseTestHelper::createTestDatabase();
        PresencesTestHelper::createTables($this->pdo);
        $this->encryption = PresencesTestHelper::encryption();

        [$label, $start, $end] = DatabaseTestHelper::scoutYear();
        $this->scoutYearId = PresencesTestHelper::createScoutYear($this->pdo, $label, $start, $end);
        $year = substr($start, 0, 4);

        $branch = PresencesTestHelper::createBranch($this->pdo, 'LOU', 'Louveteaux', 20);
        $this->sectionA = PresencesTestHelper::createSection($this->pdo, $branch, 'LOU1', 'Louveteaux 1');
        $this->sectionB = PresencesTestHelper::createSection($this->pdo, $branch, 'LOU2', 'Louveteaux 2');

        $this->eventA = PresencesTestHelper::createEvent(
            $this->pdo,
            PresencesTestHelper::createSectionCalendar($this->pdo, $this->sectionA),
            'Réunion',
            $year . '-09-13'
        );
        $this->eventB = PresencesTestHelper::createEvent(
            $this->pdo,
            PresencesTestHelper::createSectionCalendar($this->pdo, $this->sectionB),
            'Réunion',
            $year . '-09-13'
        );

        PresencesTestHelper::createMember(
            $this->pdo, $this->encryption, $this->scoutYearId,
            'Akéla', 'Dupont', 'chief', $this->sectionA, 'akela@test.be'
        );
        $this->animeA = PresencesTestHelper::createMember(
            $this->pdo, $this->encryption, $this->scoutYearId,
            'Basile', 'Hargot', 'animated', $this->sectionA
        )['memberId'];
        $this->animeB = PresencesTestHelper::createMember(
            $this->pdo, $this->encryption, $this->scoutYearId,
            'Jeanne', 'Vanloqueren', 'animated', $this->sectionB
        )['memberId'];
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        // One file per test method, 24 of them per run, in the system
        // temp directory — left behind until somebody noticed.
        if (is_file($this->configFile)) {
            unlink($this->configFile);
        }
    }

    public function testAnAnimateurSeesTheirOwnSectionsSheet(): void
    {
        $this->signIn('akela@test.be', 'chief');

        $response = $this->handle(new Request('GET', '/chefs/presences/feuille/' . $this->eventA, [], [], [], []));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Hargot', $response->getBody());
        $this->assertStringContainsString('Une connexion est nécessaire.', $response->getBody());
    }

    /**
     * The banner has to be ABOVE the list: discovering that nothing was
     * saved after pointing twenty-five names is the worst moment for it.
     */
    public function testTheConnectionWarningComesBeforeTheList(): void
    {
        $this->signIn('akela@test.be', 'chief');

        $body = $this->handle(
            new Request('GET', '/chefs/presences/feuille/' . $this->eventA, [], [], [], [])
        )->getBody();

        // Asserted present before asserting ordered: strpos() answers
        // false for an absent needle and PHP compares false as 0, so the
        // ordering alone would pass on a page that lost the warning.
        $this->assertStringContainsString('Une connexion est nécessaire.', $body);
        $this->assertStringContainsString('id="presences-lines"', $body);
        $this->assertLessThan(
            strpos($body, 'id="presences-lines"'),
            strpos($body, 'Une connexion est nécessaire.')
        );
    }

    public function testAnotherSectionsSheetIsNotFound(): void
    {
        $this->signIn('akela@test.be', 'chief');

        $response = $this->handle(new Request('GET', '/chefs/presences/feuille/' . $this->eventB, [], [], [], []));

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testAnIntendantIsRefusedByTheRouter(): void
    {
        $this->signIn('intendant@test.be', 'intendant');

        $this->assertSame(403, $this->handle(
            new Request('GET', '/chefs/presences', [], [], [], [])
        )->getStatusCode());
    }

    /**
     * The register's own page was the only route with this assertion, and
     * `role_min` is declared route by route in `module.json` — so it is
     * route by route that a missing one has to be caught. The JSON search,
     * the export and the write endpoint are the ones that would hurt: they
     * answer with data or take it, without a page to look wrong first.
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function chiefOnlyRoutes(): array
    {
        return [
            'le registre' => ['GET', '/chefs/presences'],
            'la recherche' => ['GET', '/chefs/presences/recherche'],
            'l\'export' => ['GET', '/chefs/presences/export'],
            'la page d\'un animé' => ['GET', '/chefs/presences/anime/1'],
            'une feuille' => ['GET', '/chefs/presences/feuille/1'],
            'une écriture' => ['POST', '/chefs/presences/feuille/1/enregistrer'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('chiefOnlyRoutes')]
    public function testEveryRouteRefusesAnIntendant(string $method, string $path): void
    {
        $this->signIn('intendant@test.be', 'intendant');

        $this->assertSame(403, $this->handle(
            new Request($method, $path, [], [], [], [])
        )->getStatusCode());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('chiefOnlyRoutes')]
    public function testEveryRouteRefusesAnIdentifiedVisitor(string $method, string $path): void
    {
        $this->signIn('parent@test.be', 'identified');

        $this->assertSame(403, $this->handle(
            new Request($method, $path, [], [], [], [])
        )->getStatusCode());
    }

    public function testAnIdentifiedVisitorIsRefusedByTheRouter(): void
    {
        $this->signIn('parent@test.be', 'identified');

        $this->assertSame(403, $this->handle(
            new Request('GET', '/chefs/presences', [], [], [], [])
        )->getStatusCode());
    }

    public function testTheRegisterListsTheSectionsEveningsAndNobodyElses(): void
    {
        $this->signIn('akela@test.be', 'chief');

        $body = $this->handle(new Request('GET', '/chefs/presences', [], [], [], []))->getBody();

        $this->assertStringContainsString('/chefs/presences/feuille/' . $this->eventA, $body);
        $this->assertStringNotContainsString('/chefs/presences/feuille/' . $this->eventB, $body);
    }

    /**
     * Like the trombinoscope: an animateur of one section has nothing to
     * choose, so the picker is not drawn at all.
     */
    public function testTheSectionPickerIsDrawnOnlyWhenThereIsSomethingToChoose(): void
    {
        $this->signIn('akela@test.be', 'chief');
        $this->assertStringNotContainsString(
            'section-picker',
            $this->handle(new Request('GET', '/chefs/presences', [], [], [], []))->getBody()
        );

        $this->signIn('cu@test.be', 'admin');
        $this->assertStringContainsString(
            'section-picker',
            $this->handle(new Request('GET', '/chefs/presences', [], [], [], []))->getBody()
        );
    }

    /**
     * The most frequent gesture of the module is at the top of the page,
     * not at the end of a click into a graph: somebody opening this on a
     * Saturday at 14:00 wants to point.
     */
    public function testTheShortcutToTheDaysEveningIsAboveTheFigures(): void
    {
        $this->signIn('akela@test.be', 'chief');

        $body = $this->handle(new Request('GET', '/chefs/presences', [], [], [], []))->getBody();

        $this->assertStringContainsString('Prochain évènement', $body);
        $this->assertLessThan(strpos($body, 'Participation par date'), strpos($body, 'Prochain évènement'));
    }

    public function testTheSearchAnswersForOnesOwnSection(): void
    {
        $this->signIn('akela@test.be', 'chief');

        $response = $this->handle(new Request(
            'GET', '/chefs/presences/recherche', ['section' => (string) $this->sectionA, 'q' => ''], [], [], []
        ));

        $this->assertSame(200, $response->getStatusCode());
        $payload = json_decode($response->getBody(), true);
        $this->assertTrue($payload['success']);
        $this->assertSame('/chefs/presences/feuille/' . $this->eventA, $payload['events'][0]['url']);
        $this->assertSame('Hargot, Basile', $payload['animes'][0]['name']);
    }

    /**
     * A JSON route is a route: the section is re-checked here exactly as
     * it is on a page, so the search cannot be aimed at somebody else's
     * animés by editing a query string.
     */
    public function testTheSearchRefusesASectionTheAccountDoesNotStaff(): void
    {
        $this->signIn('akela@test.be', 'chief');

        $response = $this->handle(new Request(
            'GET', '/chefs/presences/recherche', ['section' => (string) $this->sectionB, 'q' => ''], [], [], []
        ));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertStringNotContainsString('Vanloqueren', $response->getBody());
    }

    public function testTheSearchRefusesAMissingSectionRatherThanAnsweringForAll(): void
    {
        $this->signIn('cu@test.be', 'admin');

        $this->assertSame(403, $this->handle(new Request(
            'GET', '/chefs/presences/recherche', ['q' => ''], [], [], []
        ))->getStatusCode());
    }

    public function testAnAnimesPageShowsTheirRateBesideTheSectionsAverage(): void
    {
        $this->signIn('akela@test.be', 'chief');

        $response = $this->handle(new Request(
            'GET', '/chefs/presences/anime/' . $this->animeA, [], [], [], []
        ));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Moyenne de la section', $response->getBody());
        $this->assertStringContainsString(
            "Cette page n'est jamais visible par la famille",
            $response->getBody()
        );
    }

    /**
     * The animé's page is not a read-only report: « je veux aussi être
     * capable de changer ses présences par date et mettre un commentaire ».
     * The controls are the sheet's own partial, so what is asserted here is
     * that the page draws them at all — the four states, the comment field,
     * and the endpoint each date writes to.
     */
    public function testAnAnimesPageIsEditableDateByDate(): void
    {
        $this->signIn('akela@test.be', 'chief');

        $body = $this->handle(new Request(
            'GET', '/chefs/presences/anime/' . $this->animeA, [], [], [], []
        ))->getBody();

        $this->assertStringContainsString('class="card presence-line"', $body);
        // The date still names its evening and still leads to its sheet:
        // the row's heading is the one thing the two screens do not share,
        // so it is the one thing an embed can silently drop.
        $this->assertStringContainsString('Réunion', $body);
        $this->assertStringContainsString('/chefs/presences/feuille/' . $this->eventA . '"', $body);
        $this->assertStringContainsString('presence-state', $body);
        $this->assertStringContainsString('presence-comment', $body);
        $this->assertStringContainsString('Ajouter un commentaire', $body);
        foreach (['Présent', 'Excusé', 'Absent', 'Non renseigné'] as $label) {
            $this->assertStringContainsString($label, $body);
        }
    }

    /**
     * The one that ties the page to the write path: the endpoint the page
     * puts on a date is READ BACK OUT OF THE PAGE and posted to, so a
     * template that starts writing somewhere else fails here rather than
     * in a browser. Both screens share `record()` on purpose — one write
     * path, one authorization check.
     */
    public function testADateChangedOnAnAnimesPageIsRecordedThroughTheSheetsEndpoint(): void
    {
        $this->signIn('akela@test.be', 'chief');

        $body = $this->handle(new Request(
            'GET', '/chefs/presences/anime/' . $this->animeA, [], [], [], []
        ))->getBody();
        $this->assertSame(1, preg_match('/data-endpoint="([^"]+)"/', $body, $matches));
        $this->assertSame('/chefs/presences/feuille/' . $this->eventA . '/enregistrer', $matches[1]);

        $response = $this->handle($this->jsonPostTo($matches[1], [
            'member_id' => $this->animeA,
            'status' => 'excused',
            '_csrf_token' => CsrfGuard::generateToken(),
        ]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(
            PresenceStatus::EXCUSED,
            (new PresenceRepository($this->pdo, $this->encryption))->find($this->eventA, $this->animeA)?->status
        );
    }

    /**
     * What is already stored comes back INTO the controls rather than
     * beside them, so a correction starts from what is there.
     */
    public function testAnAnimesPageOpensOnWhatWasAlreadyRecorded(): void
    {
        $this->signIn('akela@test.be', 'chief');
        $repository = new PresenceRepository($this->pdo, $this->encryption);
        $repository->saveStatus($this->eventA, $this->animeA, PresenceStatus::ABSENT, null);
        $repository->saveComment($this->eventA, $this->animeA, 'Sa maman a prévenu.', null);

        $body = $this->handle(new Request(
            'GET', '/chefs/presences/anime/' . $this->animeA, [], [], [], []
        ))->getBody();

        $this->assertStringContainsString('data-status="absent"', $body);
        $this->assertStringContainsString('Sa maman a prévenu.', $body);
    }

    public function testAnAnimeOfAnotherSectionIsNotFound(): void
    {
        $this->signIn('akela@test.be', 'chief');

        $this->assertSame(404, $this->handle(new Request(
            'GET', '/chefs/presences/anime/' . $this->animeB, [], [], [], []
        ))->getStatusCode());
    }

    public function testTheExportDownloadsTheSectionsWholeYear(): void
    {
        $this->signIn('akela@test.be', 'chief');

        $response = $this->handle(new Request(
            'GET', '/chefs/presences/export', ['section' => (string) $this->sectionA], [], [], []
        ));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $response->getHeaders()['Content-Type'] ?? null
        );
        $this->assertStringContainsString('presences-Louveteaux-1', $response->getHeaders()['Content-Disposition']);
    }

    public function testTheExportOfAnotherSectionIsRefused(): void
    {
        $this->signIn('akela@test.be', 'chief');

        $this->assertSame(404, $this->handle(new Request(
            'GET', '/chefs/presences/export', ['section' => (string) $this->sectionB], [], [], []
        ))->getStatusCode());
    }

    /**
     * The file carries names and the comments written about minors, so
     * what the journal records is that an export happened and how big it
     * was — never who is in it (AGENTS.md § Security checklist).
     */
    public function testTheExportIsJournaledWithCountersAndNoName(): void
    {
        $this->signIn('akela@test.be', 'chief');

        $this->handle(new Request(
            'GET', '/chefs/presences/export', ['section' => (string) $this->sectionA], [], [], []
        ));

        $row = $this->pdo->query(
            "SELECT * FROM event_log WHERE event_type = 'presences_export'"
        )->fetch(\PDO::FETCH_ASSOC);

        $this->assertNotFalse($row);
        $this->assertSame('presences', $row['category']);
        $this->assertStringNotContainsString('Hargot', (string) $row['description'] . (string) $row['context']);
        $this->assertStringNotContainsString('Basile', (string) $row['description'] . (string) $row['context']);
        $context = json_decode((string) $row['context'], true);
        $this->assertSame(1, $context['animes']);
        $this->assertSame(1, $context['events']);
    }

    public function testATapIsRecordedOnTheSpot(): void
    {
        $this->signIn('akela@test.be', 'chief');

        $response = $this->handle($this->jsonPost($this->eventA, [
            'member_id' => $this->animeA,
            'status' => 'present',
            '_csrf_token' => CsrfGuard::generateToken(),
        ]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(
            PresenceStatus::PRESENT,
            (new PresenceRepository($this->pdo, $this->encryption))->find($this->eventA, $this->animeA)?->status
        );
    }

    /**
     * A tap answers with the family's excuse as it stands now (#1713): a
     * sheet left open while the family withdrew must not keep counting
     * the row as excused.
     */
    public function testATapAnswersWithTheFamilysExcuseAsItStandsNow(): void
    {
        $this->signIn('akela@test.be', 'chief');
        $tap = fn(): array => json_decode($this->handle($this->jsonPost($this->eventA, [
            'member_id' => $this->animeA,
            'status' => 'unset',
            '_csrf_token' => CsrfGuard::generateToken(),
        ]))->getBody(), true);

        $this->familySays($this->eventA, $this->animeA, true, null);
        $this->assertSame(['success' => true, 'status' => 'unset', 'family_excused' => true], $tap());

        $this->familySays($this->eventA, $this->animeA, false, null);
        $this->assertSame(['success' => true, 'status' => 'unset', 'family_excused' => false], $tap());
    }

    /**
     * The one that matters: an event of a section this account staffs,
     * and an animé of a section it does not. Neither id alone would be
     * refused — the pair has to be.
     */
    public function testAnAnimeOfAnotherSectionCannotBeWrittenOntoOnesOwnSheet(): void
    {
        $this->signIn('akela@test.be', 'chief');

        $response = $this->handle($this->jsonPost($this->eventA, [
            'member_id' => $this->animeB,
            'status' => 'present',
            '_csrf_token' => CsrfGuard::generateToken(),
        ]));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertNull(
            (new PresenceRepository($this->pdo, $this->encryption))->find($this->eventA, $this->animeB)
        );
    }

    public function testAnotherSectionsSheetCannotBeWrittenTo(): void
    {
        $this->signIn('akela@test.be', 'chief');

        $response = $this->handle($this->jsonPost($this->eventB, [
            'member_id' => $this->animeB,
            'status' => 'present',
            '_csrf_token' => CsrfGuard::generateToken(),
        ]));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertStringContainsString(
            "n'est pas la vôtre",
            (string) (json_decode($response->getBody(), true)['error'] ?? '')
        );
    }

    /**
     * Both refusals say exactly the same thing: a message that told them
     * apart would answer « does this event exist » for free.
     */
    public function testEveryRefusalOfAWriteIsWordedIdentically(): void
    {
        $this->signIn('akela@test.be', 'chief');
        $token = CsrfGuard::generateToken();

        $bodies = array_map(fn (array $payload): string => $this->handle(
            $this->jsonPost($payload['event'], [
                'member_id' => $payload['member'],
                'status' => 'present',
                '_csrf_token' => $token,
            ])
        )->getBody(), [
            ['event' => $this->eventB, 'member' => $this->animeB],
            ['event' => $this->eventA, 'member' => $this->animeB],
            ['event' => 999_999, 'member' => $this->animeA],
        ]);

        $this->assertCount(1, array_unique($bodies));
    }

    public function testAnUnknownStateIsRefusedRatherThanStored(): void
    {
        $this->signIn('akela@test.be', 'chief');

        $response = $this->handle($this->jsonPost($this->eventA, [
            'member_id' => $this->animeA,
            'status' => 'peut-être',
            '_csrf_token' => CsrfGuard::generateToken(),
        ]));

        $this->assertSame(400, $response->getStatusCode());
        $this->assertNull(
            (new PresenceRepository($this->pdo, $this->encryption))->find($this->eventA, $this->animeA)
        );
    }

    public function testAWriteWithoutAValidTokenIsRefused(): void
    {
        $this->signIn('akela@test.be', 'chief');

        $response = $this->handle($this->jsonPost($this->eventA, [
            'member_id' => $this->animeA,
            'status' => 'present',
            '_csrf_token' => 'not-the-token',
        ]));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertStringContainsString(
            'session a expiré',
            (string) (json_decode($response->getBody(), true)['error'] ?? '')
        );
    }

    public function testACommentIsSavedWithoutTouchingTheState(): void
    {
        $this->signIn('akela@test.be', 'chief');
        $repository = new PresenceRepository($this->pdo, $this->encryption);
        $repository->saveStatus($this->eventA, $this->animeA, PresenceStatus::EXCUSED, null);

        $this->handle($this->jsonPost($this->eventA, [
            'member_id' => $this->animeA,
            'comment' => 'Prévenu jeudi.',
            '_csrf_token' => CsrfGuard::generateToken(),
        ]));

        $record = $repository->find($this->eventA, $this->animeA);
        $this->assertSame('Prévenu jeudi.', $record?->comment);
        $this->assertSame(PresenceStatus::EXCUSED, $record?->status);
    }

    public function testAStateIsSavedWithoutErasingTheCommentBesideIt(): void
    {
        $this->signIn('akela@test.be', 'chief');
        $repository = new PresenceRepository($this->pdo, $this->encryption);
        $repository->saveStatus($this->eventA, $this->animeA, PresenceStatus::UNSET, null);
        $repository->saveComment($this->eventA, $this->animeA, 'Sa maman a prévenu.', null);

        $this->handle($this->jsonPost($this->eventA, [
            'member_id' => $this->animeA,
            'status' => 'absent',
            '_csrf_token' => CsrfGuard::generateToken(),
        ]));

        $record = $repository->find($this->eventA, $this->animeA);
        $this->assertSame('Sa maman a prévenu.', $record?->comment);
        $this->assertSame(PresenceStatus::ABSENT, $record?->status);
    }

    /**
     * #1713, lot C — the family excused the animé and nobody pointed them:
     * the sheet counts them « Excusé » (data-status), draws the dashed
     * button rather than a pressed one, and shows the family's word apart
     * from the staff's comment, signed with its author and date (D8).
     */
    public function testTheSheetShowsTheFamilysExcuseAndWordToTheSectionsStaff(): void
    {
        $this->signIn('akela@test.be', 'chief');
        $this->familySays($this->eventA, $this->animeA, true, 'Fièvre depuis ce matin.');
        (new PresenceRepository($this->pdo, $this->encryption))
            ->saveComment($this->eventA, $this->animeA, 'Note interne du staff.', null);

        $body = $this->handle(new Request('GET', '/chefs/presences/feuille/' . $this->eventA, [], [], [], []))
            ->getBody();

        $this->assertStringContainsString('data-staff-status="unset"', $body);
        $this->assertStringContainsString('data-status="excused"', $body);
        $this->assertStringContainsString('data-family-excused="1"', $body);
        $this->assertStringContainsString('presence-family-badge">Excusé par la famille', $body, 'the badge is shown');
        $this->assertStringContainsString('presence-family-ghost', $body);
        $this->assertStringContainsString('Mot de la famille', $body);
        $this->assertStringContainsString('Fièvre depuis ce matin.', $body);
        $this->assertStringContainsString('Écrit par Marie Dupont le', $body);
        // The staff's own comment is still its own field.
        $this->assertStringContainsString('Note interne du staff.</textarea>', $body);
        $this->assertStringContainsString('Le mot de la famille et le commentaire du staff', $body);
    }

    public function testOnTheSheetTheStaffsPointingWinsAndSaysWhoHadExcused(): void
    {
        $this->signIn('akela@test.be', 'chief');
        $this->familySays($this->eventA, $this->animeA, true, null);
        (new PresenceRepository($this->pdo, $this->encryption))
            ->saveStatus($this->eventA, $this->animeA, PresenceStatus::PRESENT, null);

        $body = $this->handle(new Request('GET', '/chefs/presences/feuille/' . $this->eventA, [], [], [], []))
            ->getBody();

        $this->assertStringContainsString('data-status="present"', $body);
        $this->assertStringNotContainsString('presence-family-ghost"', $body);
        $this->assertSame(1, preg_match(
            '/<p class="[^"]*presence-family-overridden"[^>]*>\s*La famille l\'avait excusé \(Marie Dupont, '
                . '\d{2}\/\d{2}\/\d{4} à \d{2}:\d{2}\) ;\s+le pointage du staff l\'emporte\./u',
            $body
        ), 'the line is shown, not hidden, and names who excused and when');
    }

    public function testAWithdrawnExcuseLeavesTheSheetAsTheStaffLeftIt(): void
    {
        $this->signIn('akela@test.be', 'chief');
        $this->familySays($this->eventA, $this->animeA, true, null);
        $this->familySays($this->eventA, $this->animeA, false, null);

        $body = $this->handle(new Request('GET', '/chefs/presences/feuille/' . $this->eventA, [], [], [], []))
            ->getBody();

        $this->assertStringContainsString('data-status="unset"', $body);
        // The badge is drawn on every row for the script to show after a
        // save, but hidden here: the excuse no longer stands.
        $this->assertStringContainsString('presence-family-badge d-none"', $body);
        $this->assertStringNotContainsString('presence-family-badge"', $body);
        $this->assertStringNotContainsString('data-family-excused', $body);
    }

    public function testAnAnimesPageShowsTheFamilysExcuseAndWord(): void
    {
        $this->signIn('akela@test.be', 'chief');
        $this->familySays($this->eventA, $this->animeA, true, 'Rendez-vous chez le dentiste.');

        $body = $this->handle(new Request('GET', '/chefs/presences/anime/' . $this->animeA, [], [], [], []))
            ->getBody();

        $this->assertStringContainsString('data-status="excused"', $body);
        $this->assertStringContainsString('presence-family-badge">Excusé par la famille', $body, 'the badge is shown');
        $this->assertStringContainsString('Rendez-vous chez le dentiste.', $body);
        $this->assertStringContainsString('Écrit par Marie Dupont le', $body);
    }

    /**
     * D15: the word reaches the section's staff and nobody else — not the
     * chief of another section through any of the module's screens, and
     * not the journal.
     */
    public function testTheFamilysWordNeverReachesAnotherSectionsChiefNorTheJournal(): void
    {
        $this->familySays($this->eventA, $this->animeA, true, self::PRIVATE_WORD);
        PresencesTestHelper::createMember(
            $this->pdo, $this->encryption, $this->scoutYearId,
            'Raksha', 'Martin', 'chief', $this->sectionB, 'raksha@test.be'
        );
        $this->signIn('raksha@test.be', 'chief');

        foreach (
            [
                ['/chefs/presences/feuille/' . $this->eventA, []],
                ['/chefs/presences/anime/' . $this->animeA, []],
                ['/chefs/presences/export', ['section' => (string) $this->sectionA]],
            ] as [$path, $query]
        ) {
            $response = $this->handle(new Request('GET', $path, $query, [], [], []));
            $this->assertSame(404, $response->getStatusCode(), $path);
            $this->assertStringNotContainsString(self::PRIVATE_WORD, $response->getBody(), $path);
        }
        $ownSheet = $this->handle(new Request('GET', '/chefs/presences/feuille/' . $this->eventB, [], [], [], []));
        $this->assertSame(200, $ownSheet->getStatusCode());
        $this->assertStringNotContainsString(self::PRIVATE_WORD, $ownSheet->getBody());

        $this->signIn('akela@test.be', 'chief');
        $this->handle(new Request('GET', '/chefs/presences/feuille/' . $this->eventA, [], [], [], []));
        $this->handle(new Request(
            'GET', '/chefs/presences/export', ['section' => (string) $this->sectionA], [], [], []
        ));
        // Read as stored, without re-encoding: json_encode() would turn an
        // accent into \u00e8 and pass whatever the journal held. The
        // sentinel is plain ASCII for the same reason.
        $journal = $this->pdo->query('SELECT description, context FROM event_log')->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertNotSame([], $journal);
        foreach ($journal as $row) {
            $this->assertStringNotContainsString(self::PRIVATE_WORD, (string) $row['description']);
            $this->assertStringNotContainsString(self::PRIVATE_WORD, (string) $row['context']);
        }
    }

    /**
     * What a parent writes on their own page, stored through the lot A
     * repository, by an account named « Marie Dupont ».
     */
    private function familySays(int $eventId, int $memberId, bool $excused, ?string $word): void
    {
        $this->familyAccount ??= PresencesTestHelper::createAccount($this->pdo, $this->encryption, 'Marie', 'Dupont');
        $account = $this->familyAccount;
        $notes = new \Modules\Presences\Repository\FamilyNoteRepository($this->pdo, $this->encryption);
        $notes->saveExcused($eventId, $memberId, $excused, $account);
        if ($word !== null) {
            $notes->saveComment($eventId, $memberId, $word, $account);
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function jsonPost(int $eventId, array $payload): Request
    {
        return $this->jsonPostTo('/chefs/presences/feuille/' . $eventId . '/enregistrer', $payload);
    }

    /**
     * The same write, aimed at a path taken from somewhere else — a page
     * that says where it writes, rather than a path this file spells.
     *
     * @param array<string, mixed> $payload
     */
    private function jsonPostTo(string $path, array $payload): Request
    {
        $request = new RequestWithInput('POST', $path, [], [], [], [], (string) json_encode($payload));

        return $request;
    }

    private function handle(Request $request): \Core\Http\Response
    {
        return $this->buildFrontController()->handle($request);
    }

    private function buildFrontController(): FrontController
    {
        $router = new Router();
        // Mirrors modules/presences/module.json.
        $router->addRoute('GET', '/chefs/presences', PresencesController::class, 'index', 'chief');
        $router->addRoute('GET', '/chefs/presences/recherche', PresencesController::class, 'search', 'chief');
        $router->addRoute('GET', '/chefs/presences/export', PresencesController::class, 'export', 'chief');
        $router->addRoute(
            'GET', '/chefs/presences/anime/{memberId}', PresencesController::class, 'anime', 'chief'
        );
        $router->addRoute(
            'GET', '/chefs/presences/feuille/{eventId}', PresencesController::class, 'sheet', 'chief'
        );
        $router->addRoute(
            'POST', '/chefs/presences/feuille/{eventId}/enregistrer', PresencesController::class, 'record', 'chief'
        );

        $calendar = PresencesTestHelper::calendarService($this->pdo, $this->encryption);
        $sectionService = PresencesTestHelper::sectionService($this->pdo, $this->encryption);
        $repository = new PresenceRepository($this->pdo, $this->encryption);
        $authorization = PresencesTestHelper::authorization($this->pdo, $this->encryption);
        $sheetService = PresencesTestHelper::sheetService($this->pdo, $this->encryption, $calendar);
        $registerService = new PresenceRegisterService(
            $calendar,
            new \Core\Config\ScoutYearService($this->pdo),
            $sectionService,
            $repository,
            PresencesTestHelper::familyNotes($this->pdo, $this->encryption)
        );
        $controller = new PresencesController(
            $this->twig,
            $authorization,
            $sheetService,
            $registerService,
            new \Modules\Presences\Service\PresenceAnimeService(
                $authorization,
                $sheetService,
                $registerService,
                $repository,
                PresencesTestHelper::familySides($this->pdo, $this->encryption)
            ),
            new \Modules\Presences\Service\PresenceExportService(
                $registerService,
                $sectionService,
                $repository,
                PresencesTestHelper::familyNotes($this->pdo, $this->encryption)
            ),
            new \Core\Member\MemberService(
    new \Core\Import\MemberYearRepository($this->pdo, $this->encryption),
    new \Core\Member\Repository\MemberProfileRepository(\Core\Database\Connection::withPdo($this->pdo), $this->encryption)
),
            $this->stubResolver(),
            new \Core\Journal\JournalService(new \Core\Journal\JournalRepository($this->pdo))
        );

        $frontController = new FrontController($router, $this->twig, $this->config);
        $frontController->registerController(PresencesController::class, $controller);

        return $frontController;
    }

    private function stubResolver(): ScoutYearResolver
    {
        $scoutYearId = $this->scoutYearId;

        return new class ($scoutYearId) extends ScoutYearResolver {
            public function __construct(private int $scoutYearId)
            {
                // No settings table in this test.
            }

            public function getEffectiveYear(
                ?int $sessionOverrideId,
                Role $role,
                ?callable $staffYearEligibility = null
            ): EffectiveScoutYear {
                return new EffectiveScoutYear($this->scoutYearId, '2026-2027', null);
            }
        };
    }

    private function signIn(string $email, string $role): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            ini_set('session.use_cookies', '0');
            ini_set('session.cache_limiter', '');
            session_start();
        }
        AuthSession::login(1, $email, $role);
    }
}
