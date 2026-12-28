<?php

declare(strict_types=1);

namespace Tests\Modules\Registration\Controller;

use Core\Badge\MemberBadgeRepository;
use Core\Config\ScoutYearService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Http\Request;
use Core\Import\MemberYearRepository;
use Core\Member\MemberService;
use Core\Member\SectionService;
use Core\ScoutYear\ScoutYearResolver;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\EncryptionService;
use Core\Security\RbacGuard;
use Core\Security\Role;
use Core\View\TwigFactory;
use Modules\Registration\Controller\ReenrollmentController;
use Modules\Registration\Repository\AgeBracketRepository;
use Modules\Registration\Repository\ReenrollmentRepository;
use Modules\Registration\Repository\RegistrationRequestRepository;
use Modules\Registration\Repository\SectionTransferRepository;
use Modules\Registration\Service\PassageService;
use Modules\Registration\Service\ReenrollmentCampaignService;
use Modules\Registration\Service\ReenrollmentFormService;
use Modules\Registration\Service\ReenrollmentMenuHookService;
use Modules\Registration\Service\ReenrollmentService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Registration\RegistrationTestHelper;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;

/**
 * « Réinscription » — the page a parent answers on (spec §11).
 *
 * Two properties carry the whole thing, and both are about who a request
 * is allowed to speak for:
 *
 * - **The account decides which children, and nothing else does.** There
 *   is no member id in the URL, and the one in the body is not trusted:
 *   a save re-derives the account's own linked animés and refuses
 *   anything else. That is checked with a forged request, because a
 *   hidden field is not a boundary.
 * - **A question is only asked where there is a choice.** A child who
 *   stays in their section, or moves into a branch with one visible
 *   section, gets no section picker and no friend fields — asking would
 *   be asking a question with one answer, and the friend fields in
 *   particular exist only to place somebody.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class ReenrollmentControllerTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private ReenrollmentController $controller;
    /** @var \Closure(ReenrollmentRepository): ReenrollmentController */
    private \Closure $buildController;
    private ReenrollmentRepository $repository;
    private SettingService $settingService;
    private ReenrollmentCampaignService $campaign;
    private ReenrollmentFormService $formService;
    private ScoutYearResolver $scoutYearResolver;
    private int $currentYearId;
    private int $targetYearId;
    private int $louveteauxA;
    private int $louveteauxB;
    private int $eclaireursA;
    private int $pionniersA;

    private const PARENT_EMAIL = 'parent@example.be';
    private const OTHER_EMAIL = 'ailleurs@example.be';

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RegistrationTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        $this->currentYearId = RegistrationTestHelper::insertScoutYear($this->pdo, '2026-2027', '2026-09-01', '2027-08-31');
        $this->targetYearId = RegistrationTestHelper::insertScoutYear($this->pdo, '2027-2028', '2027-09-01', '2028-08-31');

        $louveteaux = RegistrationTestHelper::insertAgeBranch($this->pdo, 'LOUV', 'Louveteaux', 20);
        $eclaireurs = RegistrationTestHelper::insertAgeBranch($this->pdo, 'ECLA', 'Éclaireurs', 30);
        $pionniers = RegistrationTestHelper::insertAgeBranch($this->pdo, 'PION', 'Pionniers', 40);
        $baladins = RegistrationTestHelper::insertAgeBranch($this->pdo, 'BALA', 'Baladins', 10);

        $this->louveteauxA = $this->createSection('LOUV1', $louveteaux, 'Louveteaux A');
        $this->louveteauxB = $this->createSection('LOUV2', $louveteaux, 'Louveteaux B');
        // Éclaireurs has ONE visible section: the branch a Louveteau of
        // the last rank moves into, and therefore the branch where no
        // question is worth asking.
        $this->eclaireursA = $this->createSection('ECLA1', $eclaireurs, 'Éclaireurs A');
        $this->pionniersA = $this->createSection('PION1', $pionniers, 'Pionniers A');
        $this->createSection('BALA1', $baladins, 'Baladins A');

        // No bracket rows to seed: AgeBracketRepository derives the entry
        // age and the duration from the branch's own sort order
        // (MemberYearService::branchForSortOrder()), so declaring the
        // branches above is declaring the age ranges.

        $this->settingService = new SettingService(new SettingRepository($this->pdo));
        RegistrationTestHelper::registerManifestSettings($this->settingService);
        $this->settingService->setInternal(ReenrollmentService::SETTING_FRIEND_WISH_LIMIT, '3', 'registration');
        $this->settingService->register(
            ScoutYearResolver::SETTING_PUBLIC_YEAR,
            (string) $this->currentYearId,
            'text',
            'Année publique',
            'Test.'
        );
        $this->settingService->set(ScoutYearResolver::SETTING_PUBLIC_YEAR, (string) $this->currentYearId);

        $connection = Connection::withPdo($this->pdo);
        $sectionService = new SectionService(
    new SectionRepository($connection),
    new MemberProfileRepository($connection, $this->encryption, new MemberBadgeRepository($this->pdo))
);
        $memberService = new MemberService(
    new MemberYearRepository($this->pdo),
    new MemberProfileRepository($connection, $this->encryption)
);
        $scoutYearService = new ScoutYearService($this->pdo);
        $scoutYearResolver = new ScoutYearResolver(
            $scoutYearService,
            $this->settingService,
            new MemberYearRepository($this->pdo)
        );

        $passageService = new PassageService(
            new \Modules\Registration\Repository\PassageRosterRepository($this->pdo, $this->encryption),
            $this->encryption,
            $sectionService,
            new SectionTransferRepository($this->pdo),
            new RegistrationRequestRepository($this->pdo, $this->encryption),
            new AgeBracketRepository($this->pdo)
        );

        $this->repository = new ReenrollmentRepository($this->pdo, $this->encryption);
        $reenrollmentService = new ReenrollmentService(
            $this->repository,
            $this->settingService,
            $memberService,
            RegistrationTestHelper::departureLink($this->pdo, $this->encryption, $this->settingService),
            RegistrationTestHelper::projectedPopulation($this->pdo, $this->encryption),
            $sectionService
        );

        $twig = TwigFactory::create(
            dirname(__DIR__, 4) . '/core/View/templates',
            false,
            ['registration' => dirname(__DIR__, 4) . '/modules/registration/views']
        );
        $twig->addGlobal('site_name', 'Unité Test');
        $twig->addGlobal('is_authenticated', true);
        $twig->addGlobal('current_user_role', 'identified');
        $twig->addGlobal('config_mode', false);
        $twig->addGlobal('cookie_consent_given', true);
        $twig->addGlobal('menus', null);
        $twig->addGlobal('current_path', '/reinscription');
        $twig->addGlobal('csp_nonce', 'test-nonce');

        // IT-15 — the campaign window. Opened in the fixture, because
        // every test in this class is about what a family sees and does
        // while it IS open; the closed state has its own tests below.
        $this->campaign = new ReenrollmentCampaignService(
            $this->settingService,
            $scoutYearResolver,
            $scoutYearService,
            $this->repository,
            $passageService
        );
        $this->settingService->setInternal(ReenrollmentCampaignService::SETTING_OPEN_AT, '03-01', 'registration');
        $this->settingService->setInternal(ReenrollmentCampaignService::SETTING_CLOSE_AT, '05-15', 'registration');
        $this->campaign->open();

        $this->formService = new ReenrollmentFormService($memberService, $passageService, $reenrollmentService);
        $this->buildController = function (ReenrollmentRepository $repository) use (
            $twig,
            $memberService,
            $passageService,
            $scoutYearResolver,
            $scoutYearService,
            $sectionService
        ): ReenrollmentController {
            $service = new ReenrollmentService(
                $repository,
                $this->settingService,
                $memberService,
                RegistrationTestHelper::departureLink($this->pdo, $this->encryption, $this->settingService),
                RegistrationTestHelper::projectedPopulation($this->pdo, $this->encryption),
                $sectionService
            );
            $form = new ReenrollmentFormService($memberService, $passageService, $service);

            return new ReenrollmentController(
                $twig,
                $form,
                new \Modules\Registration\Service\ReenrollmentSubmissionService($form, $service),
                $scoutYearResolver,
                $scoutYearService,
                $this->campaign
            );
        };
        $this->scoutYearResolver = $scoutYearResolver;
        $this->controller = ($this->buildController)($this->repository);

        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }
        $_SESSION = [];
        $_POST = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        $_POST = [];
    }

    // ── whose children ────────────────────────────────────────────────

    public function testAnAccountLinkedToThreeAnimesSeesThreeCards(): void
    {
        $this->createAnime('Alix', '2017-06-01', $this->louveteauxA, self::PARENT_EMAIL);
        $this->createAnime('Bo', '2016-06-01', $this->louveteauxA, self::PARENT_EMAIL);
        $this->createAnime('Cléo', '2015-06-01', $this->louveteauxB, self::PARENT_EMAIL);

        $body = $this->page();

        $this->assertStringContainsString('Alix', $body);
        $this->assertStringContainsString('Bo', $body);
        $this->assertStringContainsString('Cléo', $body);
        $this->assertSame(3, substr_count($body, 'class="reenrollment-child"'));
        $this->assertSame(1, substr_count($body, 'class="reenrollment-form"'), 'one form for all of them');
        $this->assertSame(1, substr_count($body, 'type="submit"'));
        $this->assertStringContainsString('Enregistrer mes réponses', $body);
    }

    public function testAnAccountLinkedToNobodyGetsAnExplicitEmptyPage(): void
    {
        $body = $this->page();

        $this->assertStringNotContainsString('reenrollment-form', $body);
        // Twig escapes the apostrophe, so the assertion matches the part
        // that survives escaping rather than the sentence as written.
        $this->assertStringContainsString('Aucun animé', $body);
        $this->assertStringContainsString('rattaché à votre adresse', $body);
    }

    public function testAParentWhoIsAlsoAnAnimateurSeesNoCardForThemselves(): void
    {
        $this->createAnime('Alix', '2017-06-01', $this->louveteauxA, self::PARENT_EMAIL);
        $this->createStaff('Akéla', '1990-06-01', $this->louveteauxA, self::PARENT_EMAIL);

        $body = $this->page();

        $this->assertStringContainsString('Alix', $body);
        $this->assertSame(
            1,
            substr_count($body, 'class="reenrollment-child"'),
            'An animateur has nothing to answer about themselves.'
        );
    }

    public function testAnAccountCanNeverAnswerForAChildItIsNotLinkedTo(): void
    {
        $mine = $this->createAnime('Alix', '2017-06-01', $this->louveteauxA, self::PARENT_EMAIL);
        $theirs = $this->createAnime('Zoé', '2017-06-01', $this->louveteauxA, self::OTHER_EMAIL);

        AuthSession::login(1, self::PARENT_EMAIL, 'identified');
        $response = $this->controller->save($this->post(['member_id' => (string) $theirs, 'decision' => 'reenrolled']), []);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertNull(
            $this->repository->findAnswer($theirs, $this->targetYearId),
            'A forged member id is refused on the account\'s own list, never on a hidden field.'
        );
        $this->assertNull($this->repository->findAnswer($mine, $this->targetYearId));
    }

    public function testAnAccountCannotAnswerForAnAnimateurEitherEvenTheirOwn(): void
    {
        $staffId = $this->createStaff('Akéla', '1990-06-01', $this->louveteauxA, self::PARENT_EMAIL);

        AuthSession::login(1, self::PARENT_EMAIL, 'identified');
        $response = $this->controller->save($this->post(['member_id' => (string) $staffId, 'decision' => 'reenrolled']), []);

        $this->assertSame(403, $response->getStatusCode());
    }

    // ── which questions ───────────────────────────────────────────────

    public function testAChildWhoStaysInTheirSectionIsAskedNeitherASectionNorFriends(): void
    {
        // Second-rank Louveteau: mid-branch, so no move at all.
        $this->createAnime('Alix', '2017-06-01', $this->louveteauxA, self::PARENT_EMAIL);

        $body = $this->page();

        $this->assertStringContainsString('reste dans sa section', $body);
        $this->assertStringNotContainsString('Section souhaitée', $body);
        $this->assertStringNotContainsString('[friend_names][]"', $body);
    }

    public function testABranchWithOneVisibleSectionIsAnnouncedRatherThanAsked(): void
    {
        // Last-rank Louveteau moving into Éclaireurs, which has one section.
        $this->createAnime('Cléo', '2015-06-01', $this->louveteauxA, self::PARENT_EMAIL);

        $body = $this->page();

        $this->assertStringContainsString('change de branche', $body);
        $this->assertStringContainsString("c'est la seule", $body);
        $this->assertStringNotContainsString('Section souhaitée', $body);
        $this->assertStringNotContainsString('[friend_names][]"', $body);
    }

    public function testABranchWithSeveralVisibleSectionsAsksBoth(): void
    {
        // A hidden second Éclaireurs section is NOT a choice a family can
        // make, so it must not turn the question back on.
        $this->createSection('ECLA2', $this->branchIdOf($this->eclaireursA), 'Éclaireurs B', visible: false);
        $this->createAnime('Cléo', '2015-06-01', $this->louveteauxA, self::PARENT_EMAIL);
        $this->assertStringNotContainsString('Section souhaitée', $this->page());

        // Made visible, the same child now has a real choice.
        $this->pdo->exec("UPDATE sections SET is_visible = 1 WHERE desk_code = 'ECLA2'");

        $body = $this->page();
        $this->assertStringContainsString('Section souhaitée', $body);
        $this->assertSame(3, substr_count($body, '[friend_names][]"'));
    }

    public function testTheNumberOfFriendFieldsFollowsTheSetting(): void
    {
        $this->createSection('ECLA2', $this->branchIdOf($this->eclaireursA), 'Éclaireurs B');
        $this->createAnime('Cléo', '2015-06-01', $this->louveteauxA, self::PARENT_EMAIL);

        $this->settingService->set(ReenrollmentService::SETTING_FRIEND_WISH_LIMIT, '1', 'registration');
        $this->assertSame(1, substr_count($this->page(), '[friend_names][]"'));

        $this->settingService->set(ReenrollmentService::SETTING_FRIEND_WISH_LIMIT, '5', 'registration');
        $this->assertSame(5, substr_count($this->page(), '[friend_names][]"'));
    }

    // ── one button for every child (#2153) ────────────────────────────

    /** @return array{0: int, 1: int, 2: int} Alix, Bo and Cléo */
    private function threeChildren(): array
    {
        $ids = [
            $this->createAnime('Alix', '2017-06-01', $this->louveteauxA, self::PARENT_EMAIL),
            $this->createAnime('Bo', '2016-06-01', $this->louveteauxA, self::PARENT_EMAIL),
            $this->createAnime('Cléo', '2015-06-01', $this->louveteauxB, self::PARENT_EMAIL),
        ];
        AuthSession::login(1, self::PARENT_EMAIL, 'identified');

        return $ids;
    }

    /** @param array<int, array<string, mixed>> $children */
    private function submit(array $children): \Core\Http\Response
    {
        return $this->controller->save($this->post(['children' => $children]), []);
    }

    private function answerCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM registration_reenrollments')->fetchColumn();
    }

    public function testThreeChildrenAreAnsweredAtOnce(): void
    {
        [$alix, $bo, $cleo] = $this->threeChildren();

        $response = $this->submit([
            $alix => ['decision' => 'reenrolled'],
            $bo => ['decision' => 'leaving', 'family_comment' => 'Nous déménageons.'],
            $cleo => ['decision' => 'reenrolled'],
        ]);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(3, $this->answerCount());
        $this->assertFalse($this->repository->findAnswer($bo, $this->targetYearId)?->isReenrolled());
        $message = \Core\Http\FlashMessage::get()['message'] ?? '';
        $this->assertStringContainsString('Réponses enregistrées pour Alix', $message);
        $this->assertStringContainsString(' et Cléo', $message);
        $this->assertStringEndsWith('Merci !', $message);
    }

    public function testAChildLeftBlankStaysUnansweredAndIsNamed(): void
    {
        [$alix, $bo, $cleo] = $this->threeChildren();

        $this->submit([
            $alix => ['decision' => 'reenrolled'],
            $bo => ['decision' => 'reenrolled'],
            $cleo => ['preferred_section_id' => '0', 'family_comment' => '  ', 'friend_names' => ['', '']],
        ]);

        $this->assertSame(2, $this->answerCount());
        $this->assertNull($this->repository->findAnswer($cleo, $this->targetYearId));
        $flash = \Core\Http\FlashMessage::get();
        $this->assertStringContainsString('Il manque encore la réponse pour Cléo', $flash['message'] ?? '');
    }

    public function testOnlyTheChangedChildIsWrittenAndJournaledAgain(): void
    {
        [$alix, $bo, $cleo] = $this->threeChildren();
        $same = ['decision' => 'reenrolled', 'family_comment' => "Ligne 1\r\nLigne 2"];
        $this->submit([$alix => $same, $bo => ['decision' => 'leaving'], $cleo => $same]);
        $this->pdo->exec("UPDATE registration_reenrollments SET answered_at = '2000-01-01 00:00:00'");
        $journal = fn(): int => (int) $this->pdo->query('SELECT COUNT(*) FROM event_log WHERE event_type LIKE \'member_leaving_%\'')->fetchColumn();
        $before = $journal();

        $this->submit([$alix => $same, $bo => ['decision' => 'leaving'], $cleo => ['decision' => 'leaving']]);

        $answeredAt = fn(int $id): string => (string) $this->pdo->query(
            'SELECT answered_at FROM registration_reenrollments WHERE member_id = ' . $id
        )->fetchColumn();
        $this->assertStringStartsWith('2000-', $answeredAt($alix));
        $this->assertStringStartsWith('2000-', $answeredAt($bo));
        $this->assertStringStartsNotWith('2000-', $answeredAt($cleo));
        $this->assertSame($before + 1, $journal(), 'one departure, the changed one');
        $this->assertStringContainsString('Réponse enregistrée pour Cléo', \Core\Http\FlashMessage::get()['message'] ?? '');
    }

    public function testSendingTheSameAnswersAgainSaysNothingChanged(): void
    {
        $this->createSection('ECLA2', $this->branchIdOf($this->eclaireursA), 'Éclaireurs B');
        $cleo = $this->createAnime('Cléo', '2015-06-01', $this->louveteauxA, self::PARENT_EMAIL);
        AuthSession::login(1, self::PARENT_EMAIL, 'identified');
        $answer = [
            'decision' => 'reenrolled',
            'preferred_section_id' => (string) $this->eclaireursA,
            'friend_names' => ['Zoé Dupont', '', ''],
        ];

        $this->submit([$cleo => $answer]);
        \Core\Http\FlashMessage::get();
        $this->submit([$cleo => $answer]);

        $this->assertSame("Aucune réponse n'a changé.", \Core\Http\FlashMessage::get()['message'] ?? '');
        $this->submit([$cleo => ['friend_names' => ['Max']] + $answer]);
        $this->assertSame(['Max'], array_column(
            $this->repository->findAnswer($cleo, $this->targetYearId)?->friendWishes ?? [],
            'rawName'
        ));
    }

    public function testAnErrorOnOneChildWritesNothingAndKeepsEverythingTyped(): void
    {
        [$alix, $bo, $cleo] = $this->threeChildren();

        $response = $this->submit([
            $alix => ['decision' => 'reenrolled', 'family_comment' => 'Mot pour Alix'],
            $bo => ['family_comment' => 'Mot sans réponse'],
            $cleo => ['decision' => 'leaving', 'family_comment' => str_repeat('z', 1001)],
        ]);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(0, $this->answerCount());
        $body = $response->getBody();
        $this->assertStringContainsString("Rien n'a été enregistré", $body);
        $this->assertStringContainsString('Choisissez une réponse pour Bo', $body);
        $this->assertStringContainsString('Le commentaire ne peut pas dépasser', $body);
        $this->assertStringContainsString('Mot pour Alix', $body);
        $this->assertStringContainsString('Mot sans réponse', $body);
        $this->assertStringContainsString(str_repeat('z', 1001), $body);
        $this->assertMatchesRegularExpression('/id="decision-in-' . $alix . '"\s+checked/', $body);
        $this->assertMatchesRegularExpression('/id="decision-out-' . $cleo . '"\s+checked/', $body);
    }

    /** The same page over a repository whose answer locks are all taken. */
    private function useLockedRepository(): void
    {
        $this->controller = ($this->buildController)(
            new class ($this->pdo, $this->encryption) extends ReenrollmentRepository {
                public function withAnswersLocked(array $memberIds, callable $work): ?object
                {
                    return null;
                }
            }
        );
    }

    /** @return array<int, string> the `seen` of each card of the page, by member id */
    private function drawn(): array
    {
        preg_match_all('/name="children\[(\d+)\]\[seen\]" value="([0-9a-f]{64})"/', $this->page(), $found);

        return array_combine(array_map('intval', $found[1]), $found[2]);
    }

    public function testAnUntouchedChildNeverOverwritesAnotherGuardiansAnswer(): void
    {
        [$alix, $bo] = $this->threeChildren();
        $this->submit([$alix => ['decision' => 'reenrolled'], $bo => ['decision' => 'reenrolled']]);
        $seen = $this->drawn();

        // The other guardian, meanwhile.
        $this->submit([$alix => ['decision' => 'leaving', 'seen' => $seen[$alix]]]);
        $response = $this->submit([
            $alix => ['decision' => 'reenrolled', 'seen' => $seen[$alix]],
            $bo => ['decision' => 'leaving', 'seen' => $seen[$bo]],
        ]);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertFalse($this->repository->findAnswer($alix, $this->targetYearId)?->isReenrolled());
        $this->assertFalse($this->repository->findAnswer($bo, $this->targetYearId)?->isReenrolled());
    }

    public function testAnErrorThatIsNoConflictKeepsWhatTheCardWasDrawnWith(): void
    {
        [$alix] = $this->threeChildren();
        $seen = $this->drawn();

        // A word without an answer, while the other guardian answers.
        $this->submit([$alix => ['decision' => 'leaving', 'seen' => $seen[$alix]]]);
        $refused = $this->submit([$alix => ['family_comment' => 'Nous hésitons', 'seen' => $seen[$alix]]]);
        preg_match('/name="children\[' . $alix . '\]\[seen\]" value="([0-9a-f]{64})"/', $refused->getBody(), $kept);

        $this->assertSame(422, $refused->getStatusCode());
        $this->assertSame($seen[$alix], $kept[1] ?? null);
        $second = $this->submit([$alix => ['decision' => 'reenrolled', 'seen' => (string) ($kept[1] ?? '')]]);
        $this->assertSame(422, $second->getStatusCode());
        $this->assertFalse($this->repository->findAnswer($alix, $this->targetYearId)?->isReenrolled());
    }

    public function testAChildEditedOnBothSidesIsReportedThenReplacedOnTheSecondPress(): void
    {
        [$alix] = $this->threeChildren();
        $this->submit([$alix => ['decision' => 'reenrolled']]);
        $seen = $this->drawn();
        $this->submit([$alix => ['decision' => 'leaving', 'seen' => $seen[$alix]]]);

        $mine = ['decision' => 'reenrolled', 'family_comment' => 'Elle reste', 'seen' => $seen[$alix]];
        $response = $this->submit([$alix => $mine]);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('Une autre réponse pour', $response->getBody());
        $this->assertFalse($this->repository->findAnswer($alix, $this->targetYearId)?->isReenrolled());
        preg_match('/name="children\[' . $alix . '\]\[seen\]" value="([0-9a-f]{64})"/', $response->getBody(), $fresh);

        $this->assertSame(302, $this->submit([$alix => ['seen' => $fresh[1]] + $mine])->getStatusCode());
        $this->assertTrue($this->repository->findAnswer($alix, $this->targetYearId)?->isReenrolled());
    }

    public function testASubmissionHeldUpByAnotherKeepsEverythingTypedAndWritesNothing(): void
    {
        [$alix] = $this->threeChildren();
        $this->useLockedRepository();

        $response = $this->submit([$alix => ['decision' => 'reenrolled', 'family_comment' => 'Un mot gardé']]);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString("en cours d'enregistrement", $response->getBody());
        $this->assertStringContainsString('Un mot gardé', $response->getBody());
        $this->assertSame(0, $this->answerCount());
    }

    public function testADepartureInABatchTicksTheBoxOnceTheAnswersAreIn(): void
    {
        [$alix, $bo] = $this->threeChildren();

        $this->submit([$alix => ['decision' => 'leaving'], $bo => ['decision' => 'reenrolled']]);

        $leaving = fn(int $id): int => (int) $this->pdo->query(
            'SELECT leaving FROM member_years WHERE member_id = ' . $id . ' AND scout_year_id = ' . $this->currentYearId
        )->fetchColumn();
        $this->assertSame(1, $leaving($alix));
        $this->assertSame(0, $leaving($bo));
        $this->assertTrue($this->repository->findAnswer($alix, $this->targetYearId)?->appliedLeaving);
    }

    public function testAFormWithoutChildrenSavesNothingAndSaysSo(): void
    {
        $this->threeChildren();

        $response = $this->controller->save($this->post(['decision' => 'leaving']), []);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(0, $this->answerCount());
        $this->assertStringContainsString("Rien n'a été enregistré", \Core\Http\FlashMessage::get()['message'] ?? '');
    }

    public function testOneForeignChildAmongOnesOwnRefusesEverything(): void
    {
        [$alix] = $this->threeChildren();
        $theirs = $this->createAnime('Zoé', '2017-06-01', $this->louveteauxA, self::OTHER_EMAIL);

        $response = $this->submit([
            $alix => ['decision' => 'reenrolled'],
            $theirs => ['decision' => 'leaving'],
        ]);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(0, $this->answerCount());
    }

    // ── answering ─────────────────────────────────────────────────────

    public function testAnAnswerIsStoredAndShownBackOnTheNextVisit(): void
    {
        $memberId = $this->createAnime('Alix', '2017-06-01', $this->louveteauxA, self::PARENT_EMAIL);

        AuthSession::login(1, self::PARENT_EMAIL, 'identified');
        $response = $this->controller->save($this->post([
            'member_id' => (string) $memberId,
            'decision' => 'reenrolled',
            'family_comment' => 'Alix a hâte.',
        ]), []);

        $this->assertSame(302, $response->getStatusCode());
        $answer = $this->repository->findAnswer($memberId, $this->targetYearId);
        $this->assertNotNull($answer);
        $this->assertTrue($answer->isReenrolled());
        $this->assertSame('Alix a hâte.', $answer->familyComment);

        $body = $this->page();
        $this->assertStringContainsString('Alix a hâte.', $body);
        $this->assertStringContainsString('Réinscrit', $body);
    }

    /**
     * Only a section the card offered this child is kept as their
     * preference (#1274, SECURITY.md § 3); anything else — a section of
     * another branch, one that does not exist, or a choice the card never
     * asked for — is saved as « Peu importe », without an error.
     */
    public function testOnlyASectionTheCardOfferedIsKeptAsThePreference(): void
    {
        $eclaireursB = $this->createSection('ECLA2', $this->branchIdOf($this->eclaireursA), 'Éclaireurs B');
        $memberId = $this->createAnime('Cléo', '2015-06-01', $this->louveteauxA, self::PARENT_EMAIL);
        AuthSession::login(1, self::PARENT_EMAIL, 'identified');

        $preferenceAfter = function (int $sectionId) use ($memberId): ?int {
            $response = $this->controller->save($this->post([
                'member_id' => (string) $memberId,
                'decision' => 'reenrolled',
                'preferred_section_id' => (string) $sectionId,
            ]), []);
            $this->assertSame(302, $response->getStatusCode());
            $answer = $this->repository->findAnswer($memberId, $this->targetYearId);
            $this->assertNotNull($answer, 'the answer itself is saved');

            return $answer->preferredSectionId;
        };

        $this->assertSame($eclaireursB, $preferenceAfter($eclaireursB), 'offered: kept');
        $this->assertNull($preferenceAfter($this->louveteauxA), 'a section of the branch the child leaves');
        $this->assertNull($preferenceAfter(999999), 'a section that does not exist');
        $this->assertSame($this->eclaireursA, $preferenceAfter($this->eclaireursA));
    }

    /** One arrival section only: the card asks nothing, so nothing is kept. */
    public function testNoPreferenceIsKeptWhereTheCardAskedForNone(): void
    {
        $memberId = $this->createAnime('Alix', '2015-06-01', $this->louveteauxA, self::PARENT_EMAIL);
        AuthSession::login(1, self::PARENT_EMAIL, 'identified');

        $response = $this->controller->save($this->post([
            'member_id' => (string) $memberId,
            'decision' => 'reenrolled',
            'preferred_section_id' => (string) $this->eclaireursA,
        ]), []);

        $this->assertSame(302, $response->getStatusCode());
        $answer = $this->repository->findAnswer($memberId, $this->targetYearId);
        $this->assertNotNull($answer, 'the answer itself is saved');
        $this->assertNull($answer->preferredSectionId);
    }

    public function testAFamilyMayChangeTheirMind(): void
    {
        $memberId = $this->createAnime('Alix', '2017-06-01', $this->louveteauxA, self::PARENT_EMAIL);
        AuthSession::login(1, self::PARENT_EMAIL, 'identified');

        $this->controller->save($this->post(['member_id' => (string) $memberId, 'decision' => 'reenrolled']), []);
        $this->controller->save($this->post(['member_id' => (string) $memberId, 'decision' => 'leaving', 'family_comment' => 'Nous déménageons.']), []);

        $answer = $this->repository->findAnswer($memberId, $this->targetYearId);
        $this->assertNotNull($answer);
        $this->assertFalse($answer->isReenrolled());
        $this->assertSame(
            1,
            (int) $this->pdo->query('SELECT COUNT(*) FROM registration_reenrollments')->fetchColumn()
        );
    }

    /**
     * IT-16 ticks the departure box from a « quitte » answer, and
     * PassageService::getAnimeMemberYears() excludes leaving animés. Read
     * naively that combination makes a family's card VANISH the instant
     * they answer — they would be told « aucun animé n'est rattaché à
     * votre adresse » about the child they had just answered for, with no
     * way back to the answer they may still change.
     */
    public function testAFamilySayingTheirChildLeavesStillSeesTheirOwnAnswer(): void
    {
        $memberId = $this->createAnime('Alix', '2017-06-01', $this->louveteauxA, self::PARENT_EMAIL);

        AuthSession::login(1, self::PARENT_EMAIL, 'identified');
        $this->controller->save($this->post([
            'member_id' => (string) $memberId,
            'decision' => 'leaving',
            'family_comment' => 'Nous déménageons.',
        ]), []);

        $body = $this->page();

        $this->assertStringContainsString('Alix', $body);
        $this->assertStringContainsString('Nous déménageons.', $body);
        $this->assertStringNotContainsString("Aucun animé n'est rattaché", $body);
    }

    public function testSuchAFamilyMayStillChangeTheirMindBack(): void
    {
        $memberId = $this->createAnime('Alix', '2017-06-01', $this->louveteauxA, self::PARENT_EMAIL);
        AuthSession::login(1, self::PARENT_EMAIL, 'identified');

        $this->controller->save($this->post(['member_id' => (string) $memberId, 'decision' => 'leaving']), []);
        $response = $this->controller->save($this->post([
            'member_id' => (string) $memberId,
            'decision' => 'reenrolled',
        ]), []);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertTrue($this->repository->findAnswer($memberId, $this->targetYearId)?->isReenrolled());
    }

    public function testFriendNamesAreStoredWithoutTellingTheFamilyAnything(): void
    {
        $this->createSection('ECLA2', $this->branchIdOf($this->eclaireursA), 'Éclaireurs B');
        $memberId = $this->createAnime('Cléo', '2015-06-01', $this->louveteauxA, self::PARENT_EMAIL);
        $this->createAnime('Zoé', '2015-06-01', $this->louveteauxB, self::OTHER_EMAIL);

        AuthSession::login(1, self::PARENT_EMAIL, 'identified');
        $this->controller->save($this->post([
            'member_id' => (string) $memberId,
            'decision' => 'reenrolled',
            'friend_names' => ['Zoé Dupont', 'Personne Du Tout'],
        ]), []);

        $answer = $this->repository->findAnswer($memberId, $this->targetYearId);
        $this->assertNotNull($answer);
        $this->assertSame(['Zoé Dupont', 'Personne Du Tout'], array_column($answer->friendWishes, 'rawName'));

        // The page shows the names back — they are the family's own words —
        // and says nothing whatsoever about whether either was recognised.
        $body = $this->page();
        $this->assertStringContainsString('Zoé Dupont', $body);
        $this->assertStringContainsString('Personne Du Tout', $body);
        foreach (['reconnu', 'introuvable', 'trouvé', 'ambigu'] as $leak) {
            $this->assertStringNotContainsString($leak, $body);
        }
    }

    /**
     * Issue #1544: the limits are the server's. A comment past 1 000
     * characters or a friend's name past 150 is refused in French and
     * nothing is recorded — never cut behind the family's back.
     */
    public function testATooLongCommentOrFriendNameIsRefusedAndNothingIsRecorded(): void
    {
        $memberId = $this->createAnime('Cléo', '2015-06-01', $this->louveteauxA, self::PARENT_EMAIL);
        AuthSession::login(1, self::PARENT_EMAIL, 'identified');

        foreach ([
            ['family_comment' => str_repeat('a', 1001)],
            ['friend_names' => ['Zoé', str_repeat('b', 151)]],
        ] as $tooLong) {
            $response = $this->controller->save($this->post([
                'member_id' => (string) $memberId,
                'decision' => 'reenrolled',
            ] + $tooLong), []);
            $this->assertSame(422, $response->getStatusCode());

            $this->assertStringContainsString('ne peut pas dépasser', $response->getBody());
            $this->assertNull($this->repository->findAnswer($memberId, $this->targetYearId));
        }

        $this->controller->save($this->post([
            'member_id' => (string) $memberId,
            'decision' => 'reenrolled',
            'family_comment' => str_repeat('a', 1000),
            'friend_names' => [str_repeat('b', 150)],
        ]), []);
        $this->assertNotNull(
            $this->repository->findAnswer($memberId, $this->targetYearId),
            'exactly at the limits is kept'
        );
    }

    // ── the campaign window ───────────────────────────────────────────

    public function testACampaignNotYetOpenHasItsOwnMessageAndKeepsThePageReadOnly(): void
    {
        $year = (int) \Core\Config\AppClock::now()->format('Y') + 2;
        $this->useCampaignForYear($year);
        $this->campaign->close();
        $this->createAnime('Alix', ($year - 10) . '-06-01', $this->louveteauxA, self::PARENT_EMAIL);

        $body = $this->page();

        $this->assertStringContainsString("La campagne de réinscription n'est pas encore ouverte.", $body);
        $this->assertStringContainsString('Alix', $body);
        $this->assertStringNotContainsString('clôturée', $body);
        $this->assertStringNotContainsString('class="reenrollment-form"', $body);
        $this->assertStringNotContainsString('Enregistrer ma réponse', $body);
    }

    public function testACampaignNotYetOpenRefusesAWriteWithTheCorrectMessage(): void
    {
        $year = (int) \Core\Config\AppClock::now()->format('Y') + 2;
        $this->useCampaignForYear($year);
        $this->campaign->close();
        $memberId = $this->createAnime('Alix', ($year - 10) . '-06-01', $this->louveteauxA, self::PARENT_EMAIL);
        AuthSession::login(1, self::PARENT_EMAIL, 'identified');

        $response = $this->controller->save($this->post([
            'member_id' => (string) $memberId,
            'decision' => 'reenrolled',
        ]), []);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertNull($this->repository->findAnswer($memberId, $this->targetYearId));
        $this->assertSame([
            'type' => 'error',
            'message' => "La campagne de réinscription n'est pas encore ouverte.",
        ], \Core\Http\FlashMessage::get());
    }

    public function testAClosedCampaignLeavesThePageReadableAndTheAnswerVisible(): void
    {
        $year = (int) \Core\Config\AppClock::now()->format('Y') - 1;
        $this->useCampaignForYear($year);
        // Opened for THIS target year: the fixture's opening was for the
        // year before the public year moved, and opens nothing now (#1435).
        $this->campaign->open();
        $memberId = $this->createAnime('Alix', ($year - 10) . '-06-01', $this->louveteauxA, self::PARENT_EMAIL);
        AuthSession::login(1, self::PARENT_EMAIL, 'identified');
        $this->controller->save($this->post([
            'member_id' => (string) $memberId,
            'decision' => 'reenrolled',
            'family_comment' => 'Alix a hâte.',
        ]), []);

        $this->campaign->close();
        $body = $this->page();

        // The page stays: making it disappear would tell a family who had
        // answered that their answer went with it.
        $this->assertStringContainsString('Alix', $body);
        $this->assertStringContainsString('Alix a hâte.', $body);
        $this->assertStringContainsString('campagne de réinscription est clôturée', $body);
        $this->assertStringNotContainsString("n'est pas encore ouverte", $body);
        $this->assertStringNotContainsString('class="reenrollment-form"', $body);
        $this->assertStringNotContainsString('Enregistrer ma réponse', $body);
    }

    public function testAClosedCampaignRefusesAWriteEvenFromAFormLeftOpenInATab(): void
    {
        $year = (int) \Core\Config\AppClock::now()->format('Y') - 1;
        $this->useCampaignForYear($year);
        $memberId = $this->createAnime('Alix', ($year - 10) . '-06-01', $this->louveteauxA, self::PARENT_EMAIL);
        $this->campaign->close();

        AuthSession::login(1, self::PARENT_EMAIL, 'identified');
        $response = $this->controller->save($this->post([
            'member_id' => (string) $memberId,
            'decision' => 'leaving',
        ]), []);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertNull(
            $this->repository->findAnswer($memberId, $this->targetYearId),
            'The window is enforced on the server, not by the absence of a button.'
        );
        $this->assertStringContainsString('est clôturée', \Core\Http\FlashMessage::get()['message']);
    }

    public function testAManualCampaignWithoutEmailsKeepsItsClosedMessageAndAnswer(): void
    {
        $year = (int) \Core\Config\AppClock::now()->format('Y') + 2;
        $this->useCampaignForYear($year);
        $this->campaign->close();
        $this->settingService->setInternal(ReenrollmentCampaignService::SETTING_EMAILS_ENABLED, '0', 'registration');
        $this->campaign->open();
        $memberId = $this->createAnime('Alix', ($year - 10) . '-06-01', $this->louveteauxA, self::PARENT_EMAIL);
        AuthSession::login(1, self::PARENT_EMAIL, 'identified');
        $this->controller->save($this->post([
            'member_id' => (string) $memberId,
            'decision' => 'reenrolled',
            'family_comment' => 'Alix a hâte.',
        ]), []);
        $this->campaign->close();

        $body = $this->page();

        $this->assertSame([true, true, false, false, true], [
            str_contains($body, 'campagne de réinscription est clôturée'),
            str_contains($body, 'Alix a hâte.'),
            str_contains($body, "n'est pas encore ouverte"),
            str_contains($body, 'class="reenrollment-form"'),
            $this->repository->findAnswer($memberId, $this->targetYearId)?->isReenrolled(),
        ]);
    }

    public function testAManualCampaignWithoutEmailsRefusesAnotherWriteAsClosed(): void
    {
        $year = (int) \Core\Config\AppClock::now()->format('Y') + 2;
        $this->useCampaignForYear($year);
        $this->campaign->close();
        $this->settingService->setInternal(ReenrollmentCampaignService::SETTING_EMAILS_ENABLED, '0', 'registration');
        $this->campaign->open();
        $memberId = $this->createAnime('Alix', ($year - 10) . '-06-01', $this->louveteauxA, self::PARENT_EMAIL);
        AuthSession::login(1, self::PARENT_EMAIL, 'identified');
        $this->controller->save($this->post([
            'member_id' => (string) $memberId,
            'decision' => 'reenrolled',
        ]), []);
        $this->campaign->close();

        $response = $this->controller->save($this->post([
            'member_id' => (string) $memberId,
            'decision' => 'leaving',
        ]), []);

        $this->assertSame([302, true, [
            'type' => 'error',
            'message' => "La campagne de réinscription est clôturée. Contactez le Staff d'U pour toute modification.",
        ]], [
            $response->getStatusCode(),
            $this->repository->findAnswer($memberId, $this->targetYearId)?->isReenrolled(),
            \Core\Http\FlashMessage::get(),
        ]);
    }

    /**
     * Issue #1435. The switch was turned on for 2027-2028, and the public
     * year then became 2027-2028 while it was still on — a campaign reopened
     * for a late family, or a close the hourly pass missed. Nobody opened
     * 2028-2029's campaign: the page offers no form, the save is refused,
     * and the « il ne revient pas » never reaches the departure box of the
     * year that has just started.
     */
    public function testASwitchLeftOnAcrossTheYearChangeOpensNothingForTheNextYear(): void
    {
        $this->assertTrue($this->campaign->isOpen(), 'the fixture opened 2027-2028');
        $this->useCampaignForYear(2028);
        $memberId = $this->createAnime('Alix', '2018-06-01', $this->louveteauxA, self::PARENT_EMAIL);
        AuthSession::login(1, self::PARENT_EMAIL, 'identified');

        $body = $this->page();
        $response = $this->controller->save($this->post([
            'member_id' => (string) $memberId,
            'decision' => 'leaving',
        ]), []);
        $leaving = $this->pdo->query(
            'SELECT leaving FROM member_years WHERE member_id = ' . $memberId . ' AND scout_year_id = ' . $this->currentYearId
        )->fetchColumn();

        $this->assertSame([false, false, 302, null, 0, 'error'], [
            $this->campaign->isOpen(),
            str_contains($body, 'class="reenrollment-form"'),
            $response->getStatusCode(),
            $this->repository->findAnswer($memberId, $this->targetYearId),
            (int) $leaving,
            \Core\Http\FlashMessage::get()['type'] ?? null,
        ]);
    }

    /**
     * Issue #1435, the menu. The same switch left on across the year
     * change: with no dates set there is no campaign at all and no entry;
     * with dates, the entry leads to the read-only page and asks for no
     * answer.
     */
    public function testASwitchLeftOnAcrossTheYearChangeOffersNothingInTheMenu(): void
    {
        $this->useCampaignForYear(2028);
        $this->createAnime('Alix', '2018-06-01', $this->louveteauxA, self::PARENT_EMAIL);
        $menu = new ReenrollmentMenuHookService(
            $this->formService,
            $this->scoutYearResolver,
            new ScoutYearService($this->pdo),
            $this->campaign
        );

        $withDates = $menu->getMenuEntries(self::PARENT_EMAIL);
        $this->settingService->setInternal(ReenrollmentCampaignService::SETTING_OPEN_AT, '', 'registration');

        $this->assertSame(['Campagne clôturée', []], [
            $withDates[0]->subtitle ?? null,
            $menu->getMenuEntries(self::PARENT_EMAIL),
        ]);
    }

    private function useCampaignForYear(int $year): void
    {
        $years = new ScoutYearService($this->pdo);
        $this->currentYearId = $years->ensureYear(($year - 1) . '-' . $year);
        $this->targetYearId = $years->ensureYear($year . '-' . ($year + 1));
        $this->settingService->setInternal(ScoutYearResolver::SETTING_PUBLIC_YEAR, (string) $this->currentYearId);
    }

    // ── the RBAC floor ────────────────────────────────────────────────

    public function testThePageIsDeclaredIdentifiedAndRefusesThePublic(): void
    {
        $roleMin = $this->declaredRoleMin('/reinscription', 'GET');
        $this->assertSame('identified', $roleMin);

        $this->startSession();
        AuthSession::logout();
        $this->assertNotNull(
            (new RbacGuard())->enforce(Role::fromString($roleMin)),
            'A visitor who is not signed in has no children to answer for.'
        );

        AuthSession::login(1, self::PARENT_EMAIL, 'identified');
        $this->assertNull((new RbacGuard())->enforce(Role::fromString($roleMin)));
    }

    public function testTheSaveCarriesTheSameFloor(): void
    {
        $this->assertSame('identified', $this->declaredRoleMin('/reinscription', 'POST'));
    }

    // ── fixture ───────────────────────────────────────────────────────

    private function page(): string
    {
        $this->startSession();
        AuthSession::login(1, self::PARENT_EMAIL, 'identified');

        return $this->controller->index(new Request('GET', '/reinscription', [], [], [], []), [])->getBody();
    }

    /**
     * One child's fields (`member_id` and the rest) or a whole `children` map.
     *
     * @param array<string, mixed> $fields
     */
    private function post(array $fields): Request
    {
        if (isset($fields['member_id'])) {
            $memberId = (string) $fields['member_id'];
            unset($fields['member_id']);
            $fields = ['children' => [$memberId => $fields]];
        }
        $this->startSession();
        $token = CsrfGuard::generateToken();
        $_POST['_csrf_token'] = $token;

        return new Request('POST', '/reinscription', [], $fields + ['_csrf_token' => $token], [], []);
    }

    private function startSession(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }
    }

    private function declaredRoleMin(string $path, string $method): string
    {
        $manifest = json_decode(
            (string) file_get_contents(dirname(__DIR__, 4) . '/modules/registration/module.json'),
            true
        );
        $this->assertIsArray($manifest);

        foreach ($manifest['routes'] as $route) {
            if ($route['path'] === $path && $route['method'] === $method) {
                return (string) $route['role_min'];
            }
        }

        $this->fail("{$method} {$path} is not declared in module.json.");
    }

    private function branchIdOf(int $sectionId): int
    {
        return (int) $this->pdo->query('SELECT age_branch_id FROM sections WHERE id = ' . $sectionId)->fetchColumn();
    }

    private function createSection(string $deskCode, int $branchId, string $name, bool $visible = true): int
    {
        $stmt = $this->pdo->prepare('INSERT INTO sections (desk_code, age_branch_id, name, is_visible) VALUES (?, ?, ?, ?)');
        $stmt->execute([$deskCode, $branchId, $name, $visible ? 1 : 0]);

        return (int) $this->pdo->lastInsertId();
    }

    private function createAnime(string $firstName, string $birthDate, int $sectionId, string $email): int
    {
        return $this->createMember($firstName, $birthDate, $sectionId, $email, 'identified');
    }

    private function createStaff(string $firstName, string $birthDate, int $sectionId, string $email): int
    {
        return $this->createMember($firstName, $birthDate, $sectionId, $email, 'chief');
    }

    private function createMember(string $firstName, string $birthDate, int $sectionId, string $email, string $role): int
    {
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('DESK_" . uniqid() . "')");
        $memberId = (int) $this->pdo->lastInsertId();

        $stmt = $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, birth_date_encrypted, gender_encrypted, email_encrypted, email_blind_index, leaving, scout_year_offset)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, 0)'
        );
        $stmt->execute([
            $memberId,
            $this->currentYearId,
            $this->encryption->encrypt($firstName, 'member_years.first_name'),
            $this->encryption->encrypt('Dupont', 'member_years.last_name'),
            $this->encryption->encrypt($birthDate, 'member_years.birth_date'),
            $this->encryption->encrypt('H', 'member_years.gender'),
            $this->encryption->encrypt($email, 'member_years.email'),
            $this->encryption->blindIndex($email, 'email'),
        ]);
        $memberYearId = (int) $this->pdo->lastInsertId();

        $this->pdo->exec("INSERT OR IGNORE INTO functions (desk_code, label, role) VALUES ('{$role}', 'Fn {$role}', '{$role}')");
        $functionId = (int) $this->pdo->query("SELECT id FROM functions WHERE desk_code = '{$role}'")->fetchColumn();

        $stmt = $this->pdo->prepare(
            'INSERT INTO member_functions (member_year_id, function_id, section_id, age_branch_id, is_main_function) VALUES (?, ?, ?, ?, 1)'
        );
        $stmt->execute([$memberYearId, $functionId, $sectionId, $this->branchIdOf($sectionId)]);

        return $memberId;
    }
}
