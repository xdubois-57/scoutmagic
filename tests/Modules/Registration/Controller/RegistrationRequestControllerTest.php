<?php

declare(strict_types=1);

namespace Tests\Modules\Registration\Controller;

use Core\Config\ScoutYearService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Http\Request;
use Core\Import\FeeCategoryRepository;
use Core\Import\MemberYearRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Member\FeeEstimationRepository;
use Core\Member\FeeEstimationService;
use Core\Member\MemberEmailRepository;
use Core\Member\MemberService;
use Core\Member\SectionService;
use Core\ScoutYear\ScoutYearResolver;
use Core\Security\CsrfGuard;
use Core\Security\EncryptionService;
use Core\Mail\Template\EmailTemplateOverrideRepository;
use Core\View\TwigFactory;
use Modules\Registration\Controller\RegistrationRequestController;
use Modules\Registration\Controller\RequestDecisionEmailController;
use Modules\Registration\Repository\DecisionEmail;
use Modules\Registration\Repository\AgeBracketRepository;
use Modules\Registration\Repository\DecisionEmailRepository;
use Modules\Registration\Repository\RegistrationRequestRepository;
use Modules\Registration\Repository\RegistrationSecondaryEmailRepository;
use Modules\Registration\Service\DecisionEmailService;
use Modules\Registration\Service\FamilyEmailCopyService;
use Modules\Registration\Service\HouseholdRegistrationCountService;
use Modules\Registration\Service\MigrationService;
use Modules\Registration\Service\RequestDecisionService;
use Modules\Registration\Service\RequestEmailService;
use Modules\Registration\Service\RequestStatusService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Registration\RegistrationTestHelper;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;

/**
 * Full-stack tests through the real controller/templates for the "fiche
 * d'une demande" (module spec Deliverable 2): status transitions and their
 * rejection when inconsistent, "section prévue" restricted to the slot's
 * own branch and never shown to parents, fee suggestion including accepted
 * requests, internal notes saved without ever being journaled, and
 * manual linking (invalid/duplicate Desk numbers refused, a valid one
 * migrating through Service\MigrationService — the same path Service\
 * ReconciliationService uses).
 *
 * And the fiche's « E-mail de décision » block (issue #843, IT-08): every
 * state it renders, its three buttons through Controller\
 * RequestDecisionEmailController (« Envoyer maintenant », « Réessayer »,
 * « Renvoyer l'e-mail », the copy to the unit included), the independent
 * « Note interne », and the confirmation after a decision taken here.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class RegistrationRequestControllerTest extends TestCase
{
    private \PDO $pdo;
    private RegistrationRequestController $controller;
    private RegistrationRequestRepository $requestRepository;
    private JournalRepository $journalRepository;
    private EmailTemplateOverrideRepository $emailOverrides;
    private int $baladinsId;
    private int $louveteauxId;
    private int $baladinsSectionId;
    private int $louveteauxSectionId;
    private int $targetYearId;
    private int $publicYearId;
    private EncryptionService $encryption;
    private SettingService $settingService;
    private RequestStatusService $statusService;
    private \Core\Security\UserAccountRepository $accounts;
    private RequestEmailService $emailService;
    private RequestDecisionEmailController $emailController;
    private DecisionEmailService $decisionEmails;

    /**
     * Every e-mail the doubled MailService was handed: its recipient and
     * its copy.
     *
     * @var list<array{to: string, cc: mixed}>
     */
    private array $sentMails = [];

    /** How many of the next sends the doubled transport refuses. */
    private int $mailFailures = 0;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RegistrationTestHelper::createTables($this->pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->encryption = $encryption;

        $this->baladinsId = RegistrationTestHelper::insertAgeBranch($this->pdo, 'BALA', 'Baladins', 10);
        $this->louveteauxId = RegistrationTestHelper::insertAgeBranch($this->pdo, 'LOUV', 'Louveteaux', 20);
        $ageBracketRepository = new AgeBracketRepository($this->pdo);

        $stmt = $this->pdo->prepare('INSERT INTO sections (age_branch_id, desk_code, name) VALUES (?, ?, ?)');
        $stmt->execute([$this->baladinsId, 'BALA1', 'Baladins A']);
        $this->baladinsSectionId = (int) $this->pdo->lastInsertId();
        $stmt->execute([$this->louveteauxId, 'LOUV1', 'Louveteaux A']);
        $this->louveteauxSectionId = (int) $this->pdo->lastInsertId();

        $feeCategoryRepository = new FeeCategoryRepository($this->pdo);
        $feeCategoryRepository->create('NORM', 'Tarif normal');

        $settingService = new SettingService(new SettingRepository($this->pdo));
        $this->settingService = $settingService;
        $settingService->register('registration_threshold_yes_percent', '70', 'number', 'Oui', 'desc', 'registration');
        $settingService->register(
            'registration_threshold_maybe_percent',
            '100',
            'number',
            'Peut-être',
            'desc',
            'registration'
        );
        $settingService->register(ScoutYearResolver::SETTING_PUBLIC_YEAR, '0', 'number', 'Public', 'desc', null, '^[0-9]+$', null, false);
        $settingService->register(ScoutYearResolver::SETTING_STAFF_YEAR, '0', 'number', 'Staff', 'desc', null, '^[0-9]+$', null, false);

        $scoutYearService = new ScoutYearService($this->pdo);
        $currentYearId = $scoutYearService->ensureYear('2026-2027');
        $this->targetYearId = $scoutYearService->ensureYear('2027-2028');
        $this->publicYearId = $currentYearId;
        $settingService->setInternal(ScoutYearResolver::SETTING_PUBLIC_YEAR, (string) $currentYearId);
        $scoutYearResolver = new ScoutYearResolver($scoutYearService, $settingService, new MemberYearRepository($this->pdo));

        $this->requestRepository = new RegistrationRequestRepository($this->pdo, $encryption);
        $slotService = RegistrationTestHelper::slotService($this->pdo, $encryption, $settingService);
        $connection = Connection::withPdo($this->pdo);
        $sectionService = new SectionService(
    new SectionRepository($connection),
    new MemberProfileRepository($connection, $encryption, new \Core\Badge\MemberBadgeRepository($this->pdo))
);

        $feeEstimationRepository = new FeeEstimationRepository($this->pdo, $encryption);
        $registrationCount = new HouseholdRegistrationCountService($this->requestRepository);
        $feeEstimationService = new FeeEstimationService($feeEstimationRepository, $registrationCount);

        $this->journalRepository = new JournalRepository($this->pdo);
        $journalService = new JournalService($this->journalRepository);
        $statusService = new RequestStatusService($this->requestRepository, $journalService);
        $this->statusService = $statusService;

        // The doubled transport records what it is handed — the copy read
        // by the parameter's name — and refuses the first $mailFailures.
        $ccIndex = null;
        foreach ((new \ReflectionMethod(MailService::class, 'send'))->getParameters() as $parameter) {
            if ($parameter->getName() === 'cc') {
                $ccIndex = $parameter->getPosition();
            }
        }
        $this->assertNotNull($ccIndex, 'MailService::send() takes a cc.');
        $mailService = $this->createStub(MailService::class);
        $mailService->method('send')->willReturnCallback(function (...$arguments) use ($ccIndex): void {
            if ($this->mailFailures > 0) {
                $this->mailFailures--;
                throw new \Core\Mail\MailException('SMTP Error: Could not connect to smtp.example.com.');
            }
            $this->sentMails[] = ['to' => (string) $arguments[0], 'cc' => $arguments[$ccIndex] ?? null];
        });
        $this->emailOverrides = new EmailTemplateOverrideRepository($this->pdo);
        $module = 'registration';
        $settingService->register(FamilyEmailCopyService::SETTING_ENABLED, '1', 'boolean', 'Copie', 'desc', $module);
        $settingService->register(FamilyEmailCopyService::SETTING_ADDRESS, '', 'email', 'Adresse', 'desc', $module);
        $settingService->register(
            FamilyEmailCopyService::SETTING_UNIT_ADDRESS,
            'unite@example.com',
            'email',
            'Contact',
            'desc'
        );
        $this->decisionEmails = new DecisionEmailService(new DecisionEmailRepository($this->pdo), $journalService);
        $emailService = new RequestEmailService(
            $this->requestRepository,
            $mailService,
            RegistrationTestHelper::emailRenderer($this->pdo, $journalService),
            $journalService,
            'https://example.com',
            'Unité Test',
            $this->decisionEmails,
            new FamilyEmailCopyService($settingService, $journalService)
        );
        $this->emailService = $emailService;

        $secondaryEmailRepository = new RegistrationSecondaryEmailRepository($this->pdo, $encryption);
        $memberEmailRepository = new MemberEmailRepository($this->pdo, $encryption);
        $migrationService = new MigrationService($this->pdo, $this->requestRepository, $secondaryEmailRepository, $memberEmailRepository, $journalService);

        $memberYearRepository = new MemberYearRepository($this->pdo);
        $memberService = new MemberService(
    $memberYearRepository,
    new MemberProfileRepository($connection, $encryption)
);

        $templateDir = dirname(__DIR__, 4) . '/core/View/templates';
        $moduleViews = dirname(__DIR__, 4) . '/modules/registration/views';
        $twig = TwigFactory::create($templateDir, false, ['registration' => $moduleViews]);
        $twig->addGlobal('site_name', 'Unité Test');
        $twig->addGlobal('is_authenticated', true);
        $twig->addGlobal('current_user_role', 'admin');
        $twig->addGlobal('config_mode', false);
        $twig->addGlobal('cookie_consent_given', true);
        $twig->addGlobal('menus', null);
        $twig->addGlobal('current_path', '/config/inscriptions/demandes/1');
        $twig->addGlobal('csp_nonce', 'test-nonce');

        $decisionService = RegistrationTestHelper::decisionService(
            $this->pdo,
            $encryption,
            $settingService,
            $statusService,
            $this->requestRepository
        );
        $this->controller = new RegistrationRequestController(
            $twig, $this->requestRepository, $ageBracketRepository, $sectionService, $feeCategoryRepository,
            $feeEstimationService, $statusService, $emailService, $migrationService,
            RegistrationTestHelper::linkPreviewService($this->pdo, $encryption),
            $memberYearRepository, $scoutYearResolver, $scoutYearService, $memberService,
            $decisionService, $this->accounts = new \Core\Security\UserAccountRepository($this->pdo, $encryption),
            new \Modules\Registration\Service\ResemblingMemberFinder(
                new \Modules\Registration\Repository\ImportedMemberRepository($this->pdo, $encryption),
                $scoutYearResolver
            )
        );
        $this->emailController = new RequestDecisionEmailController(
            $twig,
            $this->requestRepository,
            $emailService,
            $scoutYearService,
            $decisionService
        );

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $_SESSION = [];
    }

    private function createRequest(string $birthDate = '2020-06-01'): int
    {
        $created = $this->requestRepository->create($this->targetYearId, [
            'parent_name' => 'Marie Dupont', 'child_last_name' => 'Dupont', 'child_first_name' => 'Léa',
            'gender' => 'F', 'birth_date' => $birthDate, 'street' => 'Rue Test', 'number' => '1',
            'postal_code' => '1000', 'city' => 'V', 'email' => 'marie@example.com',
            'phone1' => '000', 'phone2' => null, 'remarks' => null,
        ], null, []);

        return $created['id'];
    }

    private function csrfBody(array $extra = []): array
    {
        return array_merge(['_csrf_token' => CsrfGuard::generateToken()], $extra);
    }

    public function testShowRendersFiche(): void
    {
        $id = $this->createRequest();

        $response = $this->controller->show(new Request('GET', "/config/inscriptions/demandes/{$id}", [], [], [], []), ['id' => (string) $id]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Léa', $response->getBody());
        $this->assertStringContainsString('Dupont', $response->getBody());
        $this->assertStringContainsString('Baladins', $response->getBody());
        // « Créneau », named as the mock-up names it (IT-11).
        $this->assertMatchesRegularExpression(
            '#>Créneau</span><br>Baladins · \d(re|e) année\s*<#u',
            (string) $response->getBody()
        );
    }

    /** A child born outside every age bracket: « Hors des tranches d'âge ». */
    public function testTheFicheNamesARequestOutsideTheBrackets(): void
    {
        $id = $this->createRequest('1990-01-01');

        $body = (string) $this->controller->show(
            new Request('GET', "/config/inscriptions/demandes/{$id}", [], [], [], []),
            ['id' => (string) $id]
        )->getBody();

        $this->assertStringContainsString('>Créneau</span><br>Hors des tranches d&#039;âge', $body);
    }

    /**
     * A declared sibling shows by name and their projected section for the
     * request's target scout year (Louveteaux born 2018 -> 9 years old in
     * 2027 -> Louveteaux still, 2nd year), not just a bare count — staff
     * need to know WHO the siblings are and where they'll sit, not just
     * how many there are.
     */
    public function testShowDisplaysSiblingNameAndProjectedSection(): void
    {
        $memberId = RegistrationTestHelper::insertMember($this->pdo, 'SIB1');
        $stmt = $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, birth_date_encrypted, scout_year_offset)
             VALUES (?, ?, ?, ?, ?, 0)'
        );
        $stmt->execute([
            $memberId, $this->publicYearId,
            $this->encryption->encrypt('MARIE', 'member_years.first_name'), $this->encryption->encrypt('DUPONT', 'member_years.last_name'),
            $this->encryption->encrypt('2018-03-01', 'member_years.birth_date'),
        ]);

        $created = $this->requestRepository->create($this->targetYearId, [
            'parent_name' => 'Marie Dupont', 'child_last_name' => 'Dupont', 'child_first_name' => 'Léa',
            'gender' => 'F', 'birth_date' => '2020-06-01', 'street' => 'Rue Test', 'number' => '1',
            'postal_code' => '1000', 'city' => 'V', 'email' => 'marie@example.com',
            'phone1' => '000', 'phone2' => null, 'remarks' => null,
        ], null, [$memberId]);

        $response = $this->controller->show(new Request('GET', "/config/inscriptions/demandes/{$created['id']}", [], [], [], []), ['id' => (string) $created['id']]);
        $body = $response->getBody();

        $this->assertStringContainsString('Marie Dupont', $body);
        // Named as the request's own « Créneau » is (IT-11).
        $this->assertStringContainsString('Louveteaux · 2e année', $body);
        $this->assertStringNotContainsString('ᵉ année', $body);
    }

    /**
     * The fiche shows the siblings the family DECLARED, a sibling who has
     * left the unit since included — only the recommendation's « Fratrie
     * déjà dans l'unité » is restricted to the ones still in it (issue
     * #843, after IT-03): one has no active enrolment this year any more,
     * the other was never imported at all.
     */
    public function testShowStillListsADeclaredSiblingWhoHasLeftTheUnit(): void
    {
        $left = RegistrationTestHelper::insertMember($this->pdo, 'SIBLEFT');
        $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted,
                birth_date_encrypted, is_active) VALUES (?, ?, ?, ?, ?, 0)'
        )->execute([
            $left, $this->publicYearId,
            $this->encryption->encrypt('PAUL', 'member_years.first_name'),
            $this->encryption->encrypt('DUPONT', 'member_years.last_name'),
            $this->encryption->encrypt('2015-03-01', 'member_years.birth_date'),
        ]);
        $neverImported = RegistrationTestHelper::insertMember($this->pdo, 'SIBNONE');

        $created = $this->requestRepository->create($this->targetYearId, [
            'parent_name' => 'Marie Dupont', 'child_last_name' => 'Dupont', 'child_first_name' => 'Léa',
            'gender' => 'F', 'birth_date' => '2020-06-01', 'street' => 'Rue Test', 'number' => '1',
            'postal_code' => '1000', 'city' => 'V', 'email' => 'marie@example.com',
            'phone1' => '000', 'phone2' => null, 'remarks' => null,
        ], null, [$left, $neverImported]);

        $id = (string) $created['id'];
        $body = (string) $this->controller->show(
            new Request('GET', "/config/inscriptions/demandes/{$id}", [], [], [], []),
            ['id' => $id]
        )->getBody();

        $this->assertStringContainsString('Frère(s)/sœur(s) déjà membre(s) déclaré(s)', $body);
        $this->assertStringContainsString('Paul Dupont', $body);
        $this->assertStringContainsString("Membre #{$neverImported}", $body);
    }

    public function testShowReturns404ForUnknownId(): void
    {
        $response = $this->controller->show(new Request('GET', '/config/inscriptions/demandes/999', [], [], [], []), ['id' => '999']);

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testAcceptTransitionsPendingToAccepted(): void
    {
        $id = $this->createRequest();

        $this->controller->accept(new Request('POST', "/config/inscriptions/demandes/{$id}/accept", [], $this->csrfBody(), [], []), ['id' => (string) $id]);

        $this->assertSame('accepted', $this->requestRepository->findById($id)->status);
    }

    public function testAcceptRejectedWhenAlreadyEncoded(): void
    {
        $id = $this->createRequest();
        $memberId = RegistrationTestHelper::insertMember($this->pdo, 'M1');
        $this->requestRepository->updateStatus($id, 'accepted', null);
        $this->requestRepository->linkToMemberAndEncode($id, $memberId, new \DateTimeImmutable());

        $response = $this->controller->accept(new Request('POST', "/config/inscriptions/demandes/{$id}/accept", [], $this->csrfBody(), [], []), ['id' => (string) $id]);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('encoded', $this->requestRepository->findById($id)->status);
    }

    /** A request moved to the past year 2025-2026, which is consultation only (issue #1936). */
    private function pastYearRequest(string $status = 'pending'): int
    {
        $id = $this->createRequest();
        $pastYearId = (new ScoutYearService($this->pdo))->ensureYear('2025-2026');
        $this->pdo->prepare('UPDATE registration_requests SET scout_year_id = ? WHERE id = ?')
            ->execute([$pastYearId, $id]);
        if ($status !== 'pending') {
            $this->requestRepository->updateStatus($id, $status, null, $status === 'refused' ? 'other' : null);
        }

        return $id;
    }

    /**
     * Every button of the fiche of a past-year request is refused, with the
     * dialog's own message, and changes nothing (issue #1936).
     *
     * @return array<string, array{string, string}> action => [status of the request, action]
     */
    public static function pastYearActionProvider(): array
    {
        return [
            'accept' => ['pending', 'accept'],
            'refuse' => ['pending', 'refuse'],
            'withdraw' => ['pending', 'withdraw'],
            'revert an accepted request' => ['accepted', 'revert'],
            'revert a refused request' => ['refused', 'revert'],
            'refuse an accepted request' => ['accepted', 'refuse'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('pastYearActionProvider')]
    public function testAPastYearRequestCannotBeDecidedFromItsFiche(string $status, string $action): void
    {
        $id = $this->pastYearRequest($status);

        $this->controller->$action(
            new Request(
                'POST',
                "/config/inscriptions/demandes/{$id}/{$action}",
                [],
                $this->csrfBody(['refusal_reason' => 'other']),
                [],
                []
            ),
            ['id' => (string) $id]
        );

        $this->assertSame($status, $this->requestRepository->findById($id)->status);
        $flash = \Core\Http\FlashMessage::get();
        $this->assertSame('error', $flash['type'] ?? null);
        $this->assertStringContainsString('année passée', $flash['message'] ?? '');
    }

    public function testTheFicheOfAPastYearRequestOffersNoDecisionButton(): void
    {
        $id = $this->pastYearRequest();

        $body = $this->controller->show(
            new Request('GET', "/config/inscriptions/demandes/{$id}", [], [], [], []),
            ['id' => (string) $id]
        )->getBody();

        $this->assertStringContainsString('data-past-year', $body);
        $this->assertStringNotContainsString("demandes/{$id}/accept", $body);
        $this->assertStringNotContainsString("demandes/{$id}/refuse", $body);
        $this->assertStringNotContainsString("demandes/{$id}/withdraw", $body);
    }

    public function testAPastYearRequestCannotBeLinkedAndEncoded(): void
    {
        $id = $this->pastYearRequest();
        RegistrationTestHelper::insertMember($this->pdo, 'M1');

        $this->controller->link(
            new Request(
                'POST',
                "/config/inscriptions/demandes/{$id}/link",
                [],
                $this->csrfBody(['desk_id' => 'M1']),
                [],
                []
            ),
            ['id' => (string) $id]
        );

        $this->assertSame('pending', $this->requestRepository->findById($id)->status);
        $this->assertStringContainsString('année passée', \Core\Http\FlashMessage::get()['message'] ?? '');
    }

    public function testNoDecisionEmailLeavesForAPastYearRequest(): void
    {
        $id = $this->pastYearRequest('accepted');
        $this->writeBodies();

        $this->emailAction($id, 'sendNow');

        $flash = \Core\Http\FlashMessage::get();
        $this->assertSame('error', $flash['type'] ?? null);
        $this->assertStringContainsString('année passée', $flash['message'] ?? '');
        $this->assertSame([], $this->sentMails);
        $this->assertSame([], $this->states($id));
    }

    public function testTheFicheSaysWhenAnEarlierRequestOfTheChildWasRefused(): void
    {
        $first = $this->createRequest();
        $this->requestRepository->updateStatus($first, 'refused', null, 'other');
        $again = $this->createRequest();
        $this->pdo->prepare('UPDATE registration_requests SET received_at = ? WHERE id = ?')
            ->execute(['2020-01-01 10:00:00', $first]);

        $withRefusal = $this->controller->show(
            new Request('GET', "/config/inscriptions/demandes/{$again}", [], [], [], []),
            ['id' => (string) $again]
        )->getBody();
        $alone = $this->controller->show(
            new Request('GET', "/config/inscriptions/demandes/{$first}", [], [], [], []),
            ['id' => (string) $first]
        )->getBody();

        $this->assertStringContainsString('data-earlier-refusal', $withRefusal);
        // No decision date is recorded for it: the filing date is never given as the refusal's.
        $this->assertStringContainsString('a été refusée : cette demande', $withRefusal);
        $this->assertStringNotContainsString('data-earlier-refusal', $alone);
    }

    public function testTransitionRejectedWithInvalidCsrf(): void
    {
        $id = $this->createRequest();

        $this->controller->accept(new Request('POST', "/config/inscriptions/demandes/{$id}/accept", [], ['_csrf_token' => 'bad'], [], []), ['id' => (string) $id]);

        $this->assertSame('pending', $this->requestRepository->findById($id)->status);
    }

    /**
     * Issue #843 D6: a refusal from the fiche carries its reason — stored
     * with the status, and shown beside « Refusée ».
     */
    public function testARefusalFromTheFicheStoresItsReason(): void
    {
        $id = $this->createRequest();

        $this->controller->refuse(
            new Request('POST', "/config/inscriptions/demandes/{$id}/refuse", [], $this->csrfBody([
                'refusal_reason' => 'other',
            ]), [], []),
            ['id' => (string) $id]
        );

        $refused = $this->requestRepository->findById($id);
        $this->assertSame('refused', $refused->status);
        $this->assertSame('other', $refused->refusalReason);
        $body = (string) $this->controller->show(
            new Request('GET', "/config/inscriptions/demandes/{$id}", [], [], [], []),
            ['id' => (string) $id]
        )->getBody();
        $this->assertStringContainsString('<span class="small">Motif : Autre</span>', $body);
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function missingReasonProvider(): array
    {
        return [
            'no reason' => [[]],
            'empty reason' => [['refusal_reason' => '']],
            'unknown reason' => [['refusal_reason' => 'full']],
        ];
    }

    /**
     * A refusal without a valid reason changes nothing, from a pending
     * request as from an accepted one, and says why.
     *
     * @param array<string, string> $reason
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('missingReasonProvider')]
    public function testARefusalFromTheFicheWithoutAValidReasonChangesNothing(array $reason): void
    {
        $pendingId = $this->createRequest();
        $acceptedId = $this->createRequest('2020-07-01');
        $this->requestRepository->updateStatus($acceptedId, 'accepted', null);

        foreach ([$pendingId, $acceptedId] as $id) {
            $this->controller->refuse(
                new Request('POST', "/config/inscriptions/demandes/{$id}/refuse", [], $this->csrfBody($reason), [], []),
                ['id' => (string) $id]
            );
            $flash = \Core\Http\FlashMessage::get();
            $this->assertSame('error', $flash['type'] ?? null);
            $this->assertSame(RequestStatusService::MESSAGE_REFUSAL_REASON_REQUIRED, $flash['message'] ?? null);
        }

        $this->assertSame('pending', $this->requestRepository->findById($pendingId)->status);
        $this->assertSame('accepted', $this->requestRepository->findById($acceptedId)->status);
    }

    /**
     * Both « Refuser » forms of the fiche — on a pending and on an accepted
     * request — ask for the reason, and cannot be sent without one.
     */
    public function testBothRefusalFormsOfTheFicheAskForTheReason(): void
    {
        $pendingId = $this->createRequest();
        $acceptedId = $this->createRequest('2020-07-01');
        $this->requestRepository->updateStatus($acceptedId, 'accepted', null);

        foreach ([$pendingId, $acceptedId] as $id) {
            $body = (string) $this->controller->show(
                new Request('GET', "/config/inscriptions/demandes/{$id}", [], [], [], []),
                ['id' => (string) $id]
            )->getBody();
            $found = preg_match(
                '#<form method="post" action="/config/inscriptions/demandes/' . $id . '/refuse".*?</form>#s',
                $body,
                $form
            );
            $this->assertSame(1, $found, "request #{$id} can be refused from its fiche");
            $this->assertStringContainsString('data-confirm="', $form[0]);
            $this->assertMatchesRegularExpression('#<select[^>]+name="refusal_reason"[^>]* required#', $form[0]);
            // No reason chosen in advance: the empty one is selected.
            $this->assertStringContainsString('<option value="" selected>Motif du refus…</option>', $form[0]);
            $this->assertSame(1, substr_count($form[0], ' selected'));
            $this->assertStringContainsString('<option value="no_room">Pas de place</option>', $form[0]);
            $this->assertStringContainsString('<option value="other">Autre</option>', $form[0]);
        }
    }

    /**
     * The note written from the decision dialog (issue #843, IT-04) is the
     * fiche's own internal note — the same field, shown there.
     */
    public function testTheNoteWrittenFromTheDecisionDialogShowsOnTheFiche(): void
    {
        $id = $this->createRequest();
        $decisions = RegistrationTestHelper::decisionService(
            $this->pdo,
            $this->encryption,
            $this->settingService,
            $this->statusService
        );

        $decisions->decide(
            $this->requestRepository->findById($id),
            'accept',
            'Fratrie confirmée par téléphone.',
            null,
            null
        );

        $body = (string) $this->controller->show(
            new Request('GET', "/config/inscriptions/demandes/{$id}", [], [], [], []),
            ['id' => (string) $id]
        )->getBody();
        $this->assertMatchesRegularExpression(
            '#<textarea name="internal_notes"[^>]*>Fratrie confirmée par téléphone\.</textarea>#u',
            $body
        );
    }

    public function testIntendedSectionAcceptedWhenInSlotBranch(): void
    {
        $id = $this->createRequest('2020-06-01'); // falls into Baladins (entry age 6)

        $this->controller->saveIntendedSection(new Request(
            'POST', "/config/inscriptions/demandes/{$id}/intended-section", [],
            $this->csrfBody(['intended_section_id' => (string) $this->baladinsSectionId]), [], []
        ), ['id' => (string) $id]);

        $this->assertSame($this->baladinsSectionId, $this->requestRepository->findById($id)->intendedSectionId);
    }

    public function testIntendedSectionRejectedWhenOutsideSlotBranch(): void
    {
        $id = $this->createRequest('2020-06-01'); // Baladins slot

        $this->controller->saveIntendedSection(new Request(
            'POST', "/config/inscriptions/demandes/{$id}/intended-section", [],
            $this->csrfBody(['intended_section_id' => (string) $this->louveteauxSectionId]), [], []
        ), ['id' => (string) $id]);

        $this->assertNull($this->requestRepository->findById($id)->intendedSectionId);
    }

    public function testIntendedSectionNeverAppearsOnTrackingSurface(): void
    {
        // Deliverable 2's own rule: the field exists on the fiche's own
        // template only — the tracking templates never reference it at all.
        $trackingTemplate = file_get_contents(dirname(__DIR__, 4) . '/modules/registration/views/tracking_full.html.twig');
        $this->assertStringNotContainsString('intendedSection', $trackingTemplate);
        $trackingMinimal = file_get_contents(dirname(__DIR__, 4) . '/modules/registration/views/tracking_minimal.html.twig');
        $this->assertStringNotContainsString('intendedSection', $trackingMinimal);
    }

    public function testSaveFeeCategoryUpdatesRequest(): void
    {
        $id = $this->createRequest();
        $feeCategoryRepository = new FeeCategoryRepository($this->pdo);
        $categoryId = $feeCategoryRepository->findAll()[0]['id'];

        $this->controller->saveFeeCategory(new Request(
            'POST', "/config/inscriptions/demandes/{$id}/fee-category", [],
            $this->csrfBody(['fee_category_id' => (string) $categoryId]), [], []
        ), ['id' => (string) $id]);

        $this->assertSame($categoryId, $this->requestRepository->findById($id)->feeCategoryId);
    }

    public function testFeeSuggestionCountsAcceptedRequestsAtSameAddress(): void
    {
        $id1 = $this->createRequest();
        $id2 = $this->requestRepository->create($this->targetYearId, [
            'parent_name' => 'Marie Dupont', 'child_last_name' => 'Dupont', 'child_first_name' => 'Noa',
            'gender' => 'H', 'birth_date' => '2019-06-01', 'street' => 'Rue Test', 'number' => '1',
            'postal_code' => '1000', 'city' => 'V', 'email' => 'noa@example.com',
            'phone1' => '000', 'phone2' => null, 'remarks' => null,
        ], null, [])['id'];
        $this->requestRepository->updateStatus($id2, 'accepted', null);

        $response = $this->controller->show(new Request('GET', "/config/inscriptions/demandes/{$id1}", [], [], [], []), ['id' => (string) $id1]);

        // id1's own household count must include the OTHER accepted request
        // at the same address, but never count itself.
        $this->assertStringContainsString('1 personne(s)', $response->getBody());
    }

    public function testSaveNotesEncryptsAndNeverJournals(): void
    {
        $id = $this->createRequest();

        $this->controller->saveNotes(new Request(
            'POST', "/config/inscriptions/demandes/{$id}/notes", [],
            $this->csrfBody(['internal_notes' => 'Famille difficile, prévoir un appel avant refus.']), [], []
        ), ['id' => (string) $id]);

        $this->assertSame('Famille difficile, prévoir un appel avant refus.', $this->requestRepository->findById($id)->internalNotes);

        $stmt = $this->pdo->query('SELECT description, context FROM event_log');
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $this->assertStringNotContainsString('Famille difficile', (string) $row['description']);
            $this->assertStringNotContainsString('Famille difficile', (string) $row['context']);
        }
    }

    /**
     * A chief signed in under a named account (issue #1456) — what the
     * journal and « Dernière décision » must name.
     */
    private function signInAsChief(string $firstName = 'Akela', string $lastName = 'Martin'): int
    {
        $account = $this->accounts->create(strtolower($firstName) . '@example.be');
        $this->accounts->updateProfile($account->id, $firstName, $lastName);
        \Core\Security\AuthSession::login($account->id, strtolower($firstName) . '@example.be', 'admin');

        return $account->id;
    }

    /**
     * The account of every journal line of $eventType, oldest first.
     *
     * @return array<int, ?int>
     */
    private function journalAccounts(string $eventType): array
    {
        $stmt = $this->pdo->prepare('SELECT user_account_id FROM event_log WHERE event_type = ? ORDER BY id');
        $stmt->execute([$eventType]);

        return array_map(
            static fn (mixed $id): ?int => $id !== null ? (int) $id : null,
            $stmt->fetchAll(\PDO::FETCH_COLUMN)
        );
    }

    /**
     * Issue #1456: every status change taken from the fiche — accept, put
     * back in the pending list, refuse, withdraw — journals the account
     * that took it, and records it as the request's last decision.
     */
    public function testEveryStatusChangeOnTheFicheCarriesTheAccountThatTookIt(): void
    {
        $chiefId = $this->signInAsChief();
        $id = $this->createRequest();
        $params = ['id' => (string) $id];

        $this->controller->accept(new Request('POST', "/config/inscriptions/demandes/{$id}/accept", [], $this->csrfBody(), [], []), $params);
        $this->assertSame('accepted', $this->requestRepository->findById($id)->status);
        $this->controller->revert(new Request('POST', "/config/inscriptions/demandes/{$id}/revert", [], $this->csrfBody(), [], []), $params);
        $this->controller->refuse(new Request(
            'POST', "/config/inscriptions/demandes/{$id}/refuse", [],
            $this->csrfBody(['refusal_reason' => 'no_room']), [], []
        ), $params);
        $this->assertSame('refused', $this->requestRepository->findById($id)->status);
        $this->controller->revert(new Request('POST', "/config/inscriptions/demandes/{$id}/revert", [], $this->csrfBody(), [], []), $params);
        $this->controller->withdraw(new Request('POST', "/config/inscriptions/demandes/{$id}/withdraw", [], $this->csrfBody(), [], []), $params);

        $this->assertSame(
            array_fill(0, 5, $chiefId),
            $this->journalAccounts('registration_request_status_changed')
        );
        $withdrawn = $this->requestRepository->findById($id);
        $this->assertSame('withdrawn', $withdrawn->status);
        $this->assertSame($chiefId, $withdrawn->decidedByUserAccountId);
        $this->assertNotNull($withdrawn->decidedAt);
        $this->assertFalse($withdrawn->lastDecisionIsAutomatic());
    }

    /**
     * Issue #1456: the note saved on its own journals its author, and is
     * no decision — the request's last decision stays what it was.
     */
    public function testSavingTheNoteJournalsItsAuthorAndIsNoDecision(): void
    {
        $chiefId = $this->signInAsChief();
        $id = $this->createRequest();

        $this->controller->saveNotes(new Request(
            'POST', "/config/inscriptions/demandes/{$id}/notes", [],
            $this->csrfBody(['internal_notes' => 'Rappeler lundi.']), [], []
        ), ['id' => (string) $id]);

        $this->assertSame([$chiefId], $this->journalAccounts('registration_request_note_saved'));
        $saved = $this->requestRepository->findById($id);
        $this->assertNull($saved->decidedAt);
        $this->assertNull($saved->decidedByUserAccountId);
    }

    /**
     * Issue #1456: the manual Desk link journals who linked. Linking a
     * request that was not accepted makes it an acceptance, recorded as
     * the last decision; linking an accepted one carries out the
     * acceptance and leaves its author in place.
     */
    public function testTheManualLinkJournalsItsAuthorAndRecordsADecisionOnlyWhenItMakesOne(): void
    {
        $chiefId = $this->signInAsChief();
        RegistrationTestHelper::insertMember($this->pdo, 'DESK7');
        RegistrationTestHelper::insertMember($this->pdo, 'DESK8');
        $pending = $this->createRequest();
        $accepted = $this->createRequest('2020-07-01');
        $acceptedAt = new \DateTimeImmutable('2026-10-01 09:15:00');
        $this->requestRepository->updateStatus(
            $accepted,
            'accepted',
            null,
            null,
            new \Modules\Registration\Repository\DecisionAuthor(null, $acceptedAt)
        );

        foreach ([$pending => 'DESK7', $accepted => 'DESK8'] as $id => $deskId) {
            $this->confirmLink($id, $deskId, ['same_child' => '1']);
        }

        $this->assertSame([$chiefId, $chiefId], $this->journalAccounts('registration_request_migrated'));
        $linkedPending = $this->requestRepository->findById($pending);
        $this->assertSame('encoded', $linkedPending->status);
        $this->assertSame($chiefId, $linkedPending->decidedByUserAccountId);
        $this->assertNotNull($linkedPending->decidedAt);
        $linkedAccepted = $this->requestRepository->findById($accepted);
        $this->assertSame('encoded', $linkedAccepted->status);
        $this->assertNull($linkedAccepted->decidedByUserAccountId);
        $this->assertEquals($acceptedAt, $linkedAccepted->decidedAt);
    }

    /**
     * Issue #1456: « Dernière décision » names the account by its first
     * and last name, with the date and time of the decision.
     */
    public function testTheFicheShowsWhoTookTheLastDecisionAndWhen(): void
    {
        $this->signInAsChief('Akela', 'Martin');
        $id = $this->createRequest();
        $this->controller->refuse(new Request(
            'POST', "/config/inscriptions/demandes/{$id}/refuse", [],
            $this->csrfBody(['refusal_reason' => 'other']), [], []
        ), ['id' => (string) $id]);
        $decidedAt = $this->requestRepository->findById($id)->decidedAt;
        $this->assertNotNull($decidedAt);

        $this->assertMatchesRegularExpression(
            '#Dernière décision le ' . preg_quote($decidedAt->format('d/m/Y à H:i'), '#') . ',\s*par Akela Martin\s*</p>#u',
            $this->show($id)
        );
    }

    /**
     * Issue #1456: a decision the site took itself — a date, no account —
     * reads « automatique ».
     */
    public function testAnAutomaticAcceptanceReadsAutomatiqueOnTheFiche(): void
    {
        $id = $this->createRequest();
        $this->statusService->accept($this->requestRepository->findById($id), null, true);

        $accepted = $this->requestRepository->findById($id);
        $this->assertTrue($accepted->lastDecisionIsAutomatic());
        $this->assertSame([null], $this->journalAccounts('registration_request_status_changed'));
        $this->assertMatchesRegularExpression(
            '#Dernière décision le ' . preg_quote($accepted->decidedAt->format('d/m/Y à H:i'), '#')
                . ',\s*automatique\s*</p>#u',
            $this->show($id)
        );
    }

    /** Issue #1456: a request nobody decided shows no « Dernière décision ». */
    public function testARequestNeverDecidedShowsNoLastDecision(): void
    {
        $id = $this->createRequest();

        $this->assertStringNotContainsString('Dernière décision', $this->show($id));
    }

    private function show(int $id): string
    {
        return (string) $this->controller->show(
            new Request('GET', "/config/inscriptions/demandes/{$id}", [], [], [], []),
            ['id' => (string) $id]
        )->getBody();
    }

    /**
     * One of the block's three buttons, as the fiche posts it.
     */
    private function emailAction(int $id, string $action, array $body = []): \Core\Http\Response
    {
        $paths = ['sendNow' => 'envoyer', 'retry' => 'reessayer', 'resend' => 'renvoyer'];

        return $this->emailController->$action(
            new Request(
                'POST',
                "/config/inscriptions/demandes/{$id}/e-mail/{$paths[$action]}",
                [],
                $body === [] ? $this->csrfBody() : $body,
                [],
                []
            ),
            ['id' => (string) $id]
        );
    }

    /**
     * The « E-mail de décision » block alone, out of a rendered fiche.
     */
    private function emailBlock(int $id): string
    {
        $body = $this->show($id);
        $found = preg_match(
            '#<h2 class="h5 mb-3">E-mail de décision</h2>(.*?)</div>\s*</div>\s*(?:\{|<div|$)#s',
            $body,
            $m
        );
        $this->assertSame(1, $found, 'the fiche renders the « E-mail de décision » block');

        return $m[1];
    }

    private function writeBodies(): void
    {
        // Customised through the core store (issue #905), each with the link.
        $this->emailOverrides->save(
            RequestEmailService::ACCEPTED_TEMPLATE,
            "Votre demande d'inscription a été acceptée",
            '<p>Bienvenue {{prenom_enfant}} ! {{ lien_suivi }}</p>',
            null
        );
        $this->emailOverrides->save(
            RequestEmailService::REFUSED_TEMPLATE,
            "Votre demande d'inscription a été refusée",
            '<p>Désolés. {{ lien_suivi }}</p>',
            null
        );
    }

    private function acceptedRequest(): int
    {
        $id = $this->createRequest();
        $this->requestRepository->updateStatus($id, 'accepted', null);

        return $id;
    }

    /**
     * @return array<int, string>
     */
    private function states(int $id): array
    {
        return array_map(
            static fn(DecisionEmail $email): string => $email->state,
            (new DecisionEmailRepository($this->pdo))->findForRequest($id)
        );
    }

    /**
     * @return array<int, string> every journal entry's type, in order
     */
    private function eventTypes(): array
    {
        return array_map(
            'strval',
            $this->pdo->query('SELECT event_type FROM event_log ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN)
        );
    }

    /**
     * A pending request holds no decision, so there is no e-mail to speak
     * of: no block at all, like the mock-up's.
     */
    public function testAPendingRequestHasNoDecisionEmailBlock(): void
    {
        $id = $this->createRequest();
        $this->writeBodies();

        $body = $this->show($id);

        $this->assertStringNotContainsString('E-mail de décision', $body);
        $this->assertStringNotContainsString('/e-mail/', $body);
    }

    /**
     * Issue #932: no template is « à rédiger » any more, so an accepted
     * request whose texts were never touched shows the ordinary « Non
     * planifié » block with its button — the shipped text goes out.
     */
    public function testAnUntouchedTemplateNeverShowsGabaritARedigerAndKeepsItsButton(): void
    {
        $id = $this->acceptedRequest();

        $block = $this->emailBlock($id);

        $this->assertStringContainsString('E-mail d&#039;acceptation', $block);
        $this->assertStringNotContainsString('Gabarit à rédiger', $block);
        $this->assertStringNotContainsString('rien ne peut partir', $block);
        $this->assertStringContainsString('Envoyer maintenant', $block);
    }

    /**
     * « Non planifié »: the decision is taken, nothing is planned, and
     * « Envoyer maintenant » asks before it sends (design.md §7.5).
     */
    public function testNoEmailYetShowsNonPlanifieAndEnvoyerMaintenant(): void
    {
        $id = $this->acceptedRequest();
        $this->writeBodies();

        $block = $this->emailBlock($id);

        $this->assertStringContainsString('<span class="badge text-bg-secondary">Non planifié</span>', $block);
        $this->assertStringContainsString("L'envoi automatique est désactivé : l'e-mail s'envoie à la main.", $block);
        $this->assertMatchesRegularExpression(
            '#<form method="post" action="/config/inscriptions/demandes/' . $id . '/e-mail/envoyer"\s+'
                . 'data-confirm="Envoyer l\'e-mail d&\#039;acceptation à la famille de Léa Dupont \? '
                . 'Il part immédiatement et ne peut pas être rappelé\."#',
            $block
        );
        $this->assertStringContainsString('Envoyer maintenant</button>', $block);
        $this->assertStringNotContainsString('Réessayer', $block);
        $this->assertStringNotContainsString('Renvoyer', $block);
        $this->assertStringNotContainsString('Historique', $block);
    }

    /**
     * « Prévu le … » — what the automatic sending (IT-09) plans: the date
     * it is due, « Envoyer maintenant », and the planning in the history.
     */
    public function testAPlannedEmailShowsPrevuLeAndItsPlanning(): void
    {
        $id = $this->acceptedRequest();
        $this->writeBodies();
        RegistrationTestHelper::enableAutomaticDecisionEmails($this->settingService);
        $this->decisionEmails->schedule(
            $this->requestRepository->findById($id),
            new \DateTimeImmutable('2027-03-04 09:30:00')
        );

        $block = $this->emailBlock($id);

        $this->assertStringContainsString(
            '<span class="badge text-bg-warning">Prévu le 04/03/2027 à 09:30</span>',
            $block
        );
        $this->assertStringContainsString(
            "La famille voit encore « en attente ». Changer la décision d'ici là annule cet envoi.",
            $block
        );
        $this->assertStringNotContainsString('désormais désactivé', $block);
        $this->assertStringContainsString('/e-mail/envoyer"', $block);
        $this->assertStringContainsString('Planifié</span>', $block);
        $this->assertStringContainsString('pour le 04/03/2027 à 09:30', $block);
    }

    /**
     * « Envoyé le … »: the family sees the decision, « Renvoyer l'e-mail »
     * is the only button, and the send is in the history.
     */
    public function testASentEmailShowsEnvoyeLeAndRenvoyer(): void
    {
        $id = $this->acceptedRequest();
        $this->writeBodies();
        $this->emailAction($id, 'sendNow');

        $block = $this->emailBlock($id);

        $this->assertMatchesRegularExpression(
            '#<span class="badge text-bg-success">Envoyé le \d{2}/\d{2}/\d{4} à \d{2}:\d{2}</span>#',
            $block
        );
        $this->assertStringContainsString('La famille voit la décision.', $block);
        $this->assertStringContainsString('/e-mail/renvoyer"', $block);
        $this->assertStringContainsString("Renvoyer l'e-mail</button>", $block);
        $this->assertStringNotContainsString('/e-mail/envoyer"', $block);
        $this->assertStringContainsString('Envoyé</span>', $block);
    }

    /**
     * « Échec le … »: « Réessayer », and the history keeps the sentence
     * written for a chief — never the transport's own text, which names
     * the relay.
     */
    public function testAFailedEmailShowsEchecLeAndReessayerWithoutTheTechnicalError(): void
    {
        $id = $this->acceptedRequest();
        $this->writeBodies();
        $this->mailFailures = 1;
        $this->emailAction($id, 'sendNow');

        $block = $this->emailBlock($id);

        $this->assertMatchesRegularExpression(
            '#<span class="badge text-bg-danger">Échec le \d{2}/\d{2}/\d{4} à \d{2}:\d{2}</span>#',
            $block
        );
        $this->assertStringContainsString('La famille voit toujours « en attente ».', $block);
        $this->assertStringContainsString('/e-mail/reessayer"', $block);
        $this->assertStringNotContainsString('/e-mail/envoyer"', $block);
        $this->assertStringContainsString('Échec</span>', $block);
        $this->assertStringContainsString('n&#039;a pas pu être envoyé à la famille', $block);
        $this->assertStringNotContainsString('smtp.example.com', $this->show($id));
        $this->assertStringNotContainsString('SMTP', $this->show($id));
    }

    /**
     * « Annulé suite à un changement de décision »: the acceptance planned
     * for a request refused since will not leave; the refusal is sent by
     * hand, and the history says what became of the acceptance.
     */
    public function testAnEmailCancelledByAChangeOfDecisionShowsAnnule(): void
    {
        $id = $this->acceptedRequest();
        $this->writeBodies();
        $this->decisionEmails->schedule(
            $this->requestRepository->findById($id),
            new \DateTimeImmutable('+1 day')
        );
        $this->statusService->refuse($this->requestRepository->findById($id), 'other', null);

        $block = $this->emailBlock($id);

        $this->assertStringContainsString('E-mail de refus', $block);
        $this->assertStringContainsString(
            '<span class="badge text-bg-warning">Annulé suite à un changement de décision</span>',
            $block
        );
        $this->assertStringContainsString('/e-mail/envoyer"', $block);
        $this->assertStringContainsString('Annulé</span>', $block);
        $this->assertStringContainsString("e-mail d&#039;acceptation · décision changée avant l&#039;envoi", $block);
    }

    /**
     * « Envoi en cours »: a send claimed moments ago offers no button —
     * a click now would only meet the claim.
     */
    public function testASendInFlightShowsEnvoiEnCoursAndNoButton(): void
    {
        $id = $this->acceptedRequest();
        $this->writeBodies();
        $this->decisionEmails->begin($this->requestRepository->findById($id), DecisionEmail::DECISION_ACCEPTED);

        $block = $this->emailBlock($id);

        $this->assertStringContainsString('<span class="badge text-bg-warning">Envoi en cours</span>', $block);
        $this->assertStringNotContainsString('<form', $block);
    }

    /**
     * A send claimed long ago and never reported back: « Envoi interrompu »,
     * « Réessayer », and the same word in the history — never « Envoi en
     * cours » for ever.
     */
    public function testASendClaimedLongAgoShowsEnvoiInterrompuAndReessayer(): void
    {
        $id = $this->acceptedRequest();
        $this->writeBodies();
        (new DecisionEmailRepository($this->pdo))->insert(
            $id,
            DecisionEmail::DECISION_ACCEPTED,
            DecisionEmail::STATE_SENDING,
            null,
            1,
            false,
            new \DateTimeImmutable('-1 hour')
        );

        $block = $this->emailBlock($id);

        $this->assertStringContainsString('<span class="badge text-bg-danger">Envoi interrompu</span>', $block);
        $this->assertStringContainsString("il n'est pas certain que la famille ait reçu cet e-mail", $block);
        $this->assertStringContainsString('/e-mail/reessayer"', $block);
        $this->assertStringContainsString('Interrompu</span>', $block);
        $this->assertStringNotContainsString('Envoi en cours', $block);

        $this->emailAction($id, 'retry');

        $this->assertSame('success', \Core\Http\FlashMessage::get()['type'] ?? null);
        $this->assertSame(['failed', 'sent'], $this->states($id));
    }

    /**
     * Chantier #1142, D2: a request imported with a decision its old site
     * had told the family shows « Communiquée par l'ancien site », says no
     * e-mail left this site, offers no button — and refuses a send posted
     * anyway: nothing is owed, and the server, not the page, decides.
     */
    public function testADecisionCommunicatedByTheOldSiteShowsItsBadgeAndSendsNothing(): void
    {
        $id = $this->acceptedRequest();
        $this->writeBodies();
        (new DecisionEmailRepository($this->pdo))->insertCommunicatedElsewhere(
            $id,
            'accepted',
            new \DateTimeImmutable('2026-11-03 10:00:00'),
            new \DateTimeImmutable()
        );

        $block = $this->emailBlock($id);

        $this->assertStringContainsString(
            '<span class="badge text-bg-info">Communiquée par l&#039;ancien site</span>',
            $block
        );
        $this->assertStringContainsString(
            "Décision du 03/11/2026. Aucun courriel n'est parti de ScoutMagic. "
                . 'La famille voit la décision sur sa page de suivi.',
            $block
        );
        $this->assertStringNotContainsString('/e-mail/', $block);
        $this->assertStringContainsString("<span class=\"fw-semibold\">Communiquée par l'ancien site</span>", $block);

        foreach (['sendNow', 'retry', 'resend'] as $action) {
            $this->emailAction($id, $action);
            $this->assertSame('error', \Core\Http\FlashMessage::get()['type'] ?? null, $action);
        }
        $this->assertSame([], $this->sentMails);
        $this->assertSame(['communicated_elsewhere'], $this->states($id));
    }

    /**
     * « Envoyer maintenant » sends the e-mail of the current decision once,
     * in copy to the unit, and says so; a second one posted afterwards —
     * a late double click, a form sent again — is refused, never turned
     * into a resend.
     */
    public function testSendNowSendsOnceAndASecondSendNowIsRefused(): void
    {
        $id = $this->acceptedRequest();
        $this->writeBodies();

        $response = $this->emailAction($id, 'sendNow');

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame("/config/inscriptions/demandes/{$id}", $response->getHeaders()['Location'] ?? null);
        $this->assertSame(
            [
                'type' => 'success',
                'message' => "L'e-mail d'acceptation est parti : la famille voit maintenant la décision.",
            ],
            \Core\Http\FlashMessage::get()
        );
        $this->assertSame([['to' => 'marie@example.com', 'cc' => 'unite@example.com']], $this->sentMails);
        $this->assertSame(['sent'], $this->states($id));

        $this->emailAction($id, 'sendNow');

        $this->assertSame('error', \Core\Http\FlashMessage::get()['type'] ?? null);
        $this->assertCount(1, $this->sentMails);
        $this->assertSame(['sent'], $this->states($id));
    }

    /**
     * « Envoyer maintenant » on a planned e-mail sends THAT e-mail — the
     * row is claimed, not doubled.
     */
    public function testSendNowTakesThePlannedEmail(): void
    {
        $id = $this->acceptedRequest();
        $this->writeBodies();
        $this->decisionEmails->schedule(
            $this->requestRepository->findById($id),
            new \DateTimeImmutable('+1 day')
        );

        $this->emailAction($id, 'sendNow');

        $this->assertCount(1, $this->sentMails);
        $this->assertSame(['sent'], $this->states($id));
    }

    /**
     * « Réessayer » after a failure: a new attempt of its own, the failure
     * kept in the history. Without a failure, there is nothing to retry.
     */
    public function testRetryAfterAFailureIsANewAttemptAndNothingToRetryOtherwise(): void
    {
        $id = $this->acceptedRequest();
        $this->writeBodies();

        $this->emailAction($id, 'retry');
        $this->assertSame('error', \Core\Http\FlashMessage::get()['type'] ?? null);
        $this->assertSame([], $this->states($id));

        $this->mailFailures = 1;
        $this->emailAction($id, 'sendNow');
        $this->assertSame('error', \Core\Http\FlashMessage::get()['type'] ?? null);
        $this->assertSame(['failed'], $this->states($id));

        $this->emailAction($id, 'retry');

        $this->assertSame('success', \Core\Http\FlashMessage::get()['type'] ?? null);
        $this->assertSame(['failed', 'sent'], $this->states($id));
        $this->assertSame([['to' => 'marie@example.com', 'cc' => 'unite@example.com']], $this->sentMails);
    }

    /**
     * « Renvoyer l'e-mail » after a success: a second e-mail, in copy to
     * the unit too (D9, « renvois compris »), a row of its own marked as a
     * resend, and the first send's date — what the family's view reads
     * (R3) — never moved. Before any success there is nothing to resend.
     */
    public function testResendAfterASuccessCarriesTheCopyAndNeverMovesTheFirstSend(): void
    {
        $id = $this->acceptedRequest();
        $this->writeBodies();

        $this->emailAction($id, 'resend');
        $this->assertSame('error', \Core\Http\FlashMessage::get()['type'] ?? null);
        $this->assertSame([], $this->sentMails);

        $this->emailAction($id, 'sendNow');
        $firstSentAt = $this->requestRepository->findById($id)->decisionEmailSentAt;
        $this->assertNotNull($firstSentAt);

        $this->emailAction($id, 'resend');

        $this->assertSame(
            ['type' => 'success', 'message' => "L'e-mail d'acceptation a été renvoyé à la famille."],
            \Core\Http\FlashMessage::get()
        );
        $this->assertSame(
            [
                ['to' => 'marie@example.com', 'cc' => 'unite@example.com'],
                ['to' => 'marie@example.com', 'cc' => 'unite@example.com'],
            ],
            $this->sentMails
        );
        $history = (new DecisionEmailRepository($this->pdo))->findForRequest($id);
        $this->assertSame([false, true], array_map(static fn(DecisionEmail $email) => $email->isResend, $history));
        $this->assertEquals($firstSentAt, $this->requestRepository->findById($id)->decisionEmailSentAt);
        $this->assertStringContainsString('renvoi', $this->emailBlock($id));
    }

    /**
     * The refusal e-mail goes through the same buttons, for a refused
     * request — and only its own e-mail: the block of a refused request is
     * about the refusal.
     */
    public function testARefusedRequestSendsItsRefusalEmail(): void
    {
        $id = $this->createRequest();
        $this->writeBodies();
        $this->statusService->refuse($this->requestRepository->findById($id), 'no_room', null);

        $this->assertStringContainsString('E-mail de refus', $this->emailBlock($id));
        $this->emailAction($id, 'sendNow');

        $this->assertSame(
            ['type' => 'success', 'message' => "L'e-mail de refus est parti : la famille voit maintenant la décision."],
            \Core\Http\FlashMessage::get()
        );
        $history = (new DecisionEmailRepository($this->pdo))->findForRequest($id);
        $this->assertSame(['refused'], array_map(static fn(DecisionEmail $email) => $email->decision, $history));
    }

    /**
     * Every button is journaled — the request, the decision and the action,
     * never the family's address.
     */
    public function testEachEmailActionIsJournaledWithoutTheFamily(): void
    {
        $id = $this->acceptedRequest();
        $this->writeBodies();
        $this->mailFailures = 1;

        $this->emailAction($id, 'sendNow');
        $this->emailAction($id, 'retry');
        $this->emailAction($id, 'resend');

        $rows = $this->pdo->query(
            "SELECT context FROM event_log WHERE event_type = 'registration_decision_email_requested' ORDER BY id"
        )->fetchAll(\PDO::FETCH_COLUMN);
        $actions = array_map(static fn($context) => json_decode((string) $context, true)['action'] ?? null, $rows);
        $this->assertSame(['send_now', 'retry', 'resend'], $actions);
        foreach ($rows as $context) {
            $this->assertSame($id, json_decode((string) $context, true)['request_id'] ?? null);
            $this->assertStringNotContainsString('marie@example.com', (string) $context);
        }
    }

    /**
     * An expired token, or a request that does not exist, sends nothing.
     */
    public function testAnEmailActionWithAnInvalidTokenOrAnUnknownRequestSendsNothing(): void
    {
        $id = $this->acceptedRequest();
        $this->writeBodies();

        foreach (['sendNow', 'retry', 'resend'] as $action) {
            $this->emailAction($id, $action, ['_csrf_token' => 'bad']);
        }
        $missing = $this->emailController->sendNow(
            new Request('POST', '/config/inscriptions/demandes/999/e-mail/envoyer', [], $this->csrfBody(), [], []),
            ['id' => '999']
        );

        $this->assertSame(404, $missing->getStatusCode());
        $this->assertSame([], $this->sentMails);
        $this->assertSame([], $this->states($id));
    }

    /**
     * « Note interne » is saved on its own: no e-mail, no status change, no
     * decision e-mail touched — not even one planned — and only the fact
     * of the save in the journal.
     */
    public function testSavingTheNoteSendsNothingAndChangesNoStatus(): void
    {
        $id = $this->acceptedRequest();
        $this->writeBodies();
        $this->decisionEmails->schedule(
            $this->requestRepository->findById($id),
            new \DateTimeImmutable('+1 day')
        );

        $eventsBefore = $this->eventTypes();

        $response = $this->controller->saveNotes(new Request(
            'POST', "/config/inscriptions/demandes/{$id}/notes", [],
            $this->csrfBody(['internal_notes' => "Rappeler la famille.\r\nAvant samedi."]), [], []
        ), ['id' => (string) $id]);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(['type' => 'success', 'message' => 'Note enregistrée.'], \Core\Http\FlashMessage::get());
        $request = $this->requestRepository->findById($id);
        $this->assertSame("Rappeler la famille.\nAvant samedi.", $request->internalNotes);
        $this->assertSame('accepted', $request->status);
        $this->assertNull($request->decisionEmailSentAt);
        $this->assertSame([], $this->sentMails);
        $this->assertSame(['scheduled'], $this->states($id));
        $this->assertSame(
            1,
            (int) $this->pdo->query(
                "SELECT COUNT(*) FROM event_log WHERE event_type = 'registration_request_note_saved'"
            )->fetchColumn()
        );
        $this->assertSame(
            ['registration_request_note_saved'],
            array_slice($this->eventTypes(), count($eventsBefore)),
            'the save journals that a note was saved, and nothing else happened'
        );
    }

    /**
     * The note box of the mock-up: « Enregistrer la note », and the promise
     * that it never sends anything.
     */
    public function testTheNoteHasItsOwnFormAndSaysItSendsNothing(): void
    {
        $id = $this->acceptedRequest();

        $body = $this->show($id);

        $found = preg_match(
            '#<form method="post" action="/config/inscriptions/demandes/' . $id . '/notes">.*?</form>#s',
            $body,
            $form
        );
        $this->assertSame(1, $found);
        $this->assertStringContainsString('<h2 class="h5 mb-3">Note interne</h2>', $body);
        $this->assertStringContainsString('placeholder="Visible par le Staff d\'U seulement"', $form[0]);
        $this->assertStringContainsString('Enregistrer la note</button>', $form[0]);
        $this->assertStringContainsString("Enregistrer la note n'envoie jamais d'e-mail.", $form[0]);
        $this->assertStringNotContainsString('/e-mail/', $form[0]);
    }

    /**
     * A decision taken on the fiche answers « un e-mail va-t-il partir ? »:
     * no, send it from the block below, whatever the state of its template.
     */
    public function testADecisionOnTheFicheSaysWhetherAnEmailLeaves(): void
    {
        $id = $this->createRequest();

        $this->controller->accept(
            new Request('POST', "/config/inscriptions/demandes/{$id}/accept", [], $this->csrfBody(), [], []),
            ['id' => (string) $id]
        );
        $this->assertSame(
            [
                'type' => 'success',
                'message' => "Demande acceptée. Aucun e-mail n'est parti : envoyez-le avec « Envoyer maintenant », "
                    . 'ci-dessous. La famille voit « en attente » jusque-là.',
            ],
            \Core\Http\FlashMessage::get()
        );

        $this->writeBodies();
        $this->controller->refuse(
            new Request('POST', "/config/inscriptions/demandes/{$id}/refuse", [], $this->csrfBody([
                'refusal_reason' => 'no_room',
            ]), [], []),
            ['id' => (string) $id]
        );
        $this->assertSame(
            [
                'type' => 'success',
                'message' => "Demande refusée (Pas de place). Aucun e-mail n'est parti : envoyez-le avec « Envoyer "
                    . "maintenant », ci-dessous. La famille voit « en attente » jusque-là.",
            ],
            \Core\Http\FlashMessage::get()
        );
        $this->assertSame([], $this->sentMails);
    }

    /**
     * R3, still true with the block: a decision taken on the fiche stays
     * « en attente » for the family until its e-mail has really left — not
     * after the decision, not after a failed send — and shows once it has.
     */
    public function testTheFamilySeesPendingUntilTheEmailReallyLeaves(): void
    {
        $id = $this->createRequest();
        $this->writeBodies();
        $visible = fn(): string => $this->statusService->visibleStatus($this->requestRepository->findById($id));

        $this->controller->accept(
            new Request('POST', "/config/inscriptions/demandes/{$id}/accept", [], $this->csrfBody(), [], []),
            ['id' => (string) $id]
        );
        $this->assertSame('pending', $visible());

        $this->mailFailures = 1;
        $this->emailAction($id, 'sendNow');
        $this->assertSame('pending', $visible());

        $this->emailAction($id, 'retry');
        $this->assertSame('accepted', $visible());
    }

    public function testLinkRejectsUnknownDeskNumber(): void
    {
        $id = $this->createRequest();
        $this->requestRepository->updateStatus($id, 'accepted', null);

        $this->controller->link(new Request(
            'POST', "/config/inscriptions/demandes/{$id}/link", [],
            $this->csrfBody(['desk_id' => 'UNKNOWN']), [], []
        ), ['id' => (string) $id]);

        $this->assertSame('accepted', $this->requestRepository->findById($id)->status);
    }

    public function testLinkRejectsMemberAlreadyLinkedToAnotherRequest(): void
    {
        $memberId = RegistrationTestHelper::insertMember($this->pdo, 'DESK1');
        $id1 = $this->createRequest();
        $this->requestRepository->updateStatus($id1, 'accepted', null);
        $this->requestRepository->linkToMemberAndEncode($id1, $memberId, new \DateTimeImmutable());

        $id2 = $this->createRequest();
        $this->requestRepository->updateStatus($id2, 'accepted', null);

        $this->controller->link(new Request(
            'POST', "/config/inscriptions/demandes/{$id2}/link", [],
            $this->csrfBody(['desk_id' => 'DESK1']), [], []
        ), ['id' => (string) $id2]);

        $this->assertSame('accepted', $this->requestRepository->findById($id2)->status);
    }

    public function testAConfirmedLinkWithAValidDeskNumberMigratesAndEncodes(): void
    {
        $id = $this->createRequest();
        $memberId = $this->newMember('DESK2');
        $this->requestRepository->updateStatus($id, 'accepted', null);

        $this->confirmLink($id, 'DESK2');

        $updated = $this->requestRepository->findById($id);
        $this->assertSame('encoded', $updated->status);
        $this->assertSame($memberId, $updated->linkedMemberId);
        $this->assertSame(
            ['type' => 'success', 'message' => 'Demande liée au membre Desk et encodée.'],
            \Core\Http\FlashMessage::get()
        );
    }

    // ── The manual link, shown before it is made (issue #2029) ──────────

    /**
     * A Desk number alone writes nothing: it shows the member beside the
     * request's child, and the addresses that would become logins.
     */
    public function testANumberFirstShowsTheMemberAndTheAddressesAndWritesNothing(): void
    {
        $id = $this->createRequest();
        $this->oldMember('DESK2', 'Dupont', 'Lea', '2020-06-02');
        $this->confirmedAddress($id, 'autre@example.com');
        $this->pendingAddress($id, 'attente@example.com');

        $response = $this->postLink($id, 'link', ['desk_id' => ' DESK2 ']);

        $body = (string) $response->getBody();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('<td>Léa</td>', $body);
        $this->assertStringContainsString('<td>Lea</td>', $body);
        $this->assertStringContainsString('1 juin 2020', $body);
        $this->assertStringContainsString('2 juin 2020', $body);
        $this->assertStringContainsString('Membre depuis 2026-2027', $body);
        $this->assertStringContainsString('autre@example.com', $body);
        $this->assertStringNotContainsString('attente@example.com', $body);
        $this->assertNothingLinked($id);
    }

    /**
     * An accent, a birth date or a member older than the request: each one
     * alone asks for the box and leaves the addresses behind by default.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('differencesToConfirm')]
    public function testADifferenceMustBeConfirmedAndDefaultsToNoAddress(
        string $firstName,
        string $birthDate,
        bool $old
    ): void {
        $id = $this->createRequest();
        $old
            ? $this->oldMember('DESK2', 'Dupont', $firstName, $birthDate)
            : $this->newMember('DESK2', 'Dupont', $firstName, $birthDate);
        $addressId = $this->confirmedAddress($id, 'autre@example.com');

        $body = (string) $this->postLink($id, 'link', ['desk_id' => 'DESK2'])->getBody();
        $this->assertStringContainsString('data-link-warning', $body);
        $this->assertMatchesRegularExpression('/value="leave" checked/', $body);
        $this->assertDoesNotMatchRegularExpression('/value="take_over" checked/', $body);
        $this->assertMatchesRegularExpression('/name="same_child"[^>]*required/', $body);

        $refused = $this->confirmLink($id, 'DESK2', [
            'addresses' => 'take_over', 'address_ids' => [(string) $addressId],
        ]);
        $this->assertSame(200, $refused->getStatusCode());
        $this->assertStringContainsString('Rien n&#039;a été lié', (string) $refused->getBody());
        $this->assertNothingLinked($id);

        $this->confirmLink($id, 'DESK2', ['same_child' => '1', 'addresses' => 'leave']);
        $this->assertSame('encoded', $this->requestRepository->findById($id)->status);
        $this->assertSame(0, $this->memberEmailCount());
    }

    /** @return array<string, array{string, string, bool}> */
    public static function differencesToConfirm(): array
    {
        return [
            'an accent' => ['Lea', '2020-06-01', false],
            'a birth date' => ['Léa', '2020-06-02', false],
            'a member before the request' => ['Léa', '2020-06-01', true],
        ];
    }

    /** The child the import just created: nothing to confirm, addresses taken over by default. */
    public function testANewMemberWithTheSameIdentityNeedsNoConfirmation(): void
    {
        $id = $this->createRequest();
        $this->newMember('DESK2');
        $addressId = $this->confirmedAddress($id, 'autre@example.com');

        $body = (string) $this->postLink($id, 'link', ['desk_id' => 'DESK2'])->getBody();
        $this->assertStringNotContainsString('data-link-warning', $body);
        $this->assertStringNotContainsString('name="same_child"', $body);
        $this->assertMatchesRegularExpression('/value="take_over" checked/', $body);

        $this->confirmLink($id, 'DESK2', ['addresses' => 'take_over', 'address_ids' => [(string) $addressId]]);
        $this->assertSame(1, $this->memberEmailCount());
    }

    /**
     * Only what the page showed is taken over: an address confirmed after
     * the page was read stays behind, and so does everything when the form
     * says nothing about the addresses.
     */
    public function testOnlyTheAddressesShownAreTakenOver(): void
    {
        $id = $this->createRequest();
        $this->newMember('DESK2');
        $shown = $this->confirmedAddress($id, 'vue@example.com');
        $this->confirmedAddress($id, 'apres@example.com');

        $this->confirmLink($id, 'DESK2', ['addresses' => 'take_over', 'address_ids' => [(string) $shown, '9999']]);

        $this->assertSame(1, $this->memberEmailCount());
        $row = $this->journalRow('registration_request_migrated');
        $this->assertSame('security', $row['level']);
        $this->assertSame(1, json_decode((string) $row['context'], true)['addresses_taken_over']);
        foreach (['example.com', 'Dupont', 'Léa', 'DESK2'] as $personal) {
            $this->assertStringNotContainsString($personal, $row['description'] . $row['context']);
        }
    }

    public function testAFormSilentAboutTheAddressesTakesNoneOver(): void
    {
        $id = $this->createRequest();
        $this->newMember('DESK2');
        $addressId = $this->confirmedAddress($id, 'autre@example.com');

        $this->confirmLink($id, 'DESK2', ['address_ids' => [(string) $addressId]]);

        $this->assertSame('encoded', $this->requestRepository->findById($id)->status);
        $this->assertSame(0, $this->memberEmailCount());
    }

    /** Another member, or the same one renamed by an import since the page was shown. */
    public function testAConfirmationForAnotherIdentityShowsThePageAgain(): void
    {
        $id = $this->createRequest();
        $memberId = $this->oldMember('DESK2', 'Dupont', 'Lea', '2020-06-01');
        $shown = $this->shownFor($id, 'DESK2');
        $this->pdo->prepare('UPDATE member_years SET first_name_encrypted = ? WHERE member_id = ?')
            ->execute([$this->encryption->encrypt('Tom', 'member_years.first_name'), $memberId]);

        $response = $this->confirmLink($id, 'DESK2', ['shown' => $shown, 'same_child' => '1']);

        $this->assertStringContainsString('le membre trouvé a changé', (string) $response->getBody());
        $this->assertStringContainsString('<td>Tom</td>', (string) $response->getBody());
        $this->assertNothingLinked($id);
    }

    /** Linked by an import or another admin while the page was open: never moved. */
    public function testARequestLinkedInTheMeantimeIsNotMovedToAnotherMember(): void
    {
        $id = $this->createRequest();
        $this->newMember('DESK2');
        $shown = $this->shownFor($id, 'DESK2');
        $first = $this->newMember('DESK3');
        $this->requestRepository->linkToMemberAndEncode($id, $first, new \DateTimeImmutable());

        $this->confirmLink($id, 'DESK2', ['shown' => $shown]);

        $this->assertStringContainsString('déjà liée à un autre membre', \Core\Http\FlashMessage::get()['message'] ?? '');
        $this->assertSame($first, $this->requestRepository->findById($id)->linkedMemberId);
    }

    public function testAMemberOfAnotherRequestIsRefusedBeforeThePage(): void
    {
        $first = $this->createRequest();
        $memberId = $this->newMember('DESK2');
        $this->requestRepository->linkToMemberAndEncode($first, $memberId, new \DateTimeImmutable());
        $id = $this->createRequest('2020-07-01');

        $this->assertSame(302, $this->postLink($id, 'link', ['desk_id' => 'DESK2'])->getStatusCode());
        $this->assertStringContainsString('déjà lié', \Core\Http\FlashMessage::get()['message'] ?? '');
    }

    public function testConfirmingWithoutATokenLinksNothing(): void
    {
        $id = $this->createRequest();
        $this->newMember('DESK2');
        $shown = $this->shownFor($id, 'DESK2');

        $this->postLink($id, 'link/confirm', ['_csrf_token' => 'bad', 'desk_id' => 'DESK2', 'shown' => $shown]);

        $this->assertNothingLinked($id);
    }

    // ── The members a child resembles (issue #2029) ─────────────────────

    #[\PHPUnit\Framework\Attributes\DataProvider('resemblances')]
    public function testTheFicheNamesTheMemberTheChildResembles(
        string $lastName,
        string $firstName,
        string $birthDate,
        bool $warned
    ): void {
        $id = $this->createRequest();
        $this->oldMember('DESK2', $lastName, $firstName, $birthDate);

        $body = (string) $this->controller->show(
            new Request('GET', "/config/inscriptions/demandes/{$id}", [], [], [], []),
            ['id' => (string) $id]
        )->getBody();

        $this->assertSame($warned, str_contains($body, 'data-resembling-members'));
        // Never the family page, which refuses the staff (issue #2207).
        $this->assertSame($warned, str_contains($body, 'href="/admin/members/'));
        $this->assertStringNotContainsString('href="/members/', $body);
    }

    /** @return array<string, array{string, string, string, bool}> the request is « Léa Dupont », 1 June 2020 */
    public static function resemblances(): array
    {
        return [
            'one more first name' => ['Dupont', 'Léa Marie', '2020-06-01', true],
            'a hyphenated first name' => ['Dupont', 'Marie-Léa', '2020-06-01', true],
            'a second surname' => ['Dupont-Martin', 'Léa', '2020-06-01', true],
            'a second surname, the first one split' => ['Du-pont Martin', 'Léa', '2020-06-01', true],
            'the day after' => ['Dupont', 'Léa', '2020-06-02', true],
            'the day before, the month before' => ['Dupont', 'Léa', '2020-05-31', true],
            'swapped' => ['Léa', 'Dupont', '2020-06-01', true],
            'an accent' => ['DUPONT', 'LEA', '2020-06-01', true],
            'the same child' => ['Dupont', 'Léa', '2020-06-01', true],
            'two days apart' => ['Dupont', 'Léa', '2020-06-03', false],
            'a twin' => ['Dupont', 'Tom', '2020-06-01', false],
            'another family' => ['Durand', 'Léa', '2020-06-01', false],
        ];
    }

    /**
     * The warning stays on a decided request, for the linking; the word
     * that it waits for a decision only on a pending one (review of #2083).
     */
    public function testOnlyAPendingRequestIsSaidToWaitForADecision(): void
    {
        $id = $this->createRequest();
        $this->oldMember('DESK2', 'Dupont', 'Léa', '2020-06-01');
        $show = fn(): string => (string) $this->controller->show(
            new Request('GET', "/config/inscriptions/demandes/{$id}", [], [], [], []),
            ['id' => (string) $id]
        )->getBody();

        $this->assertStringContainsString('elle attend votre décision', $show());

        $this->pdo->prepare("UPDATE registration_requests SET status = 'accepted' WHERE id = ?")->execute([$id]);
        $accepted = $show();
        $this->assertStringContainsString('data-resembling-members', $accepted);
        $this->assertStringNotContainsString('elle attend votre décision', $accepted);
    }

    /** One unreadable member must not close the page, nor pass for « nobody resembles ». */
    public function testAnUnreadableMemberLeavesThePageOpenAndSaysSo(): void
    {
        $id = $this->createRequest();
        $memberId = $this->oldMember('DESK2', 'Durand', 'Tom', '2015-01-01');
        $this->pdo->prepare('UPDATE member_years SET last_name_encrypted = ? WHERE member_id = ?')
            ->execute([str_repeat('x', 60), $memberId]);

        $response = $this->controller->show(
            new Request('GET', "/config/inscriptions/demandes/{$id}", [], [], [], []),
            ['id' => (string) $id]
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('data-resemblance-unknown', (string) $response->getBody());
    }

    /**
     * Issue #2076: the unreadable member is left out and said, and the
     * members that can be read are still compared — a resembling one is
     * still named, with the word that the site will not accept it alone.
     */
    public function testAnUnreadableMemberDoesNotHideAResemblingOne(): void
    {
        $id = $this->createRequest();
        $this->oldMember('DESK2', 'Dupont', 'Léa', '2020-06-01');
        $broken = $this->oldMember('DESK3', 'Durand', 'Tom', '2015-01-01');
        $this->pdo->prepare('UPDATE member_years SET last_name_encrypted = ? WHERE member_id = ?')
            ->execute([str_repeat('x', 60), $broken]);

        $body = (string) $this->controller->show(
            new Request('GET', "/config/inscriptions/demandes/{$id}", [], [], [], []),
            ['id' => (string) $id]
        )->getBody();

        $this->assertStringContainsString('data-resemblance-unknown', $body);
        $this->assertStringContainsString('data-resembling-members', $body);
        $this->assertStringContainsString('Le site ne l', $body);
    }

    /** A member whose name cannot be read cannot be compared: said in French, on both steps, and nothing linked. */
    public function testAnUnreadableMemberCannotBeLinkedAndSaysSo(): void
    {
        $id = $this->createRequest();
        $memberId = $this->oldMember('DESK2', 'Dupont', 'Léa', '2020-06-01');
        $shown = $this->shownFor($id, 'DESK2');
        $this->pdo->prepare('UPDATE member_years SET last_name_encrypted = ? WHERE member_id = ?')
            ->execute([str_repeat('x', 60), $memberId]);

        foreach (['link' => [], 'link/confirm' => ['shown' => $shown]] as $step => $extra) {
            $response = $this->postLink($id, $step, $extra + ['desk_id' => 'DESK2']);

            $this->assertSame(302, $response->getStatusCode());
            $this->assertStringContainsString('illisible', \Core\Http\FlashMessage::get()['message'] ?? '');
        }
        $this->assertNothingLinked($id);
    }

    /** The import linked it to the same member first: the choice made here did not apply, and is not said to. */
    public function testALinkAlreadyMadeToTheSameMemberSaysTheChoiceDidNotApply(): void
    {
        $id = $this->createRequest();
        $memberId = $this->newMember('DESK2');
        $shown = $this->shownFor($id, 'DESK2');
        $this->requestRepository->linkToMemberAndEncode($id, $memberId, new \DateTimeImmutable());

        $this->confirmLink($id, 'DESK2', ['shown' => $shown, 'addresses' => 'leave']);

        $flash = \Core\Http\FlashMessage::get();
        $this->assertSame('warning', $flash['type'] ?? null);
        $this->assertStringContainsString('déjà liée à ce membre', $flash['message'] ?? '');
    }

    private function newMember(
        string $deskId,
        string $lastName = 'Dupont',
        string $firstName = 'Léa',
        string $birthDate = '2020-06-01'
    ): int {
        $memberId = RegistrationTestHelper::insertMember($this->pdo, $deskId, new \DateTimeImmutable('+1 hour'));
        RegistrationTestHelper::insertMemberYearRow(
            $this->pdo, $this->encryption, $memberId, $this->targetYearId, $lastName, $firstName, $birthDate
        );

        return $memberId;
    }

    private function oldMember(string $deskId, string $lastName, string $firstName, string $birthDate): int
    {
        $memberId = RegistrationTestHelper::insertMember($this->pdo, $deskId, new \DateTimeImmutable('-1 year'));
        RegistrationTestHelper::insertMemberYearRow(
            $this->pdo, $this->encryption, $memberId, $this->publicYearId, $lastName, $firstName, $birthDate
        );

        return $memberId;
    }

    private function confirmedAddress(int $requestId, string $email): int
    {
        return (new RegistrationSecondaryEmailRepository($this->pdo, $this->encryption))
            ->createImported($requestId, $email, 'valid');
    }

    private function pendingAddress(int $requestId, string $email): int
    {
        return (new RegistrationSecondaryEmailRepository($this->pdo, $this->encryption))
            ->createImported($requestId, $email, 'pending');
    }

    /** @param array<string, mixed> $extra */
    private function postLink(int $id, string $step, array $extra): \Core\Http\Response
    {
        $request = new Request(
            'POST', "/config/inscriptions/demandes/{$id}/{$step}", [], $this->csrfBody($extra), [], []
        );

        return $step === 'link'
            ? $this->controller->link($request, ['id' => (string) $id])
            : $this->controller->confirmLink($request, ['id' => (string) $id]);
    }

    /** @param array<string, mixed> $extra */
    private function confirmLink(int $id, string $deskId, array $extra = []): \Core\Http\Response
    {
        $extra['shown'] ??= $this->shownFor($id, $deskId);

        return $this->postLink($id, 'link/confirm', $extra + ['desk_id' => $deskId]);
    }

    /** What the first page puts in its form about the member. */
    private function shownFor(int $id, string $deskId): string
    {
        $body = (string) $this->postLink($id, 'link', ['desk_id' => $deskId])->getBody();
        $this->assertSame(1, preg_match('/name="shown" value="([0-9a-f]{64})"/', $body, $match));

        return $match[1];
    }

    private function memberEmailCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM member_emails')->fetchColumn();
    }

    private function assertNothingLinked(int $id): void
    {
        $request = $this->requestRepository->findById($id);
        $this->assertSame('pending', $request->status);
        $this->assertNull($request->linkedMemberId);
        $this->assertSame(0, $this->memberEmailCount());
        $stmt = $this->pdo->query(
            "SELECT COUNT(*) FROM event_log WHERE event_type = 'registration_request_migrated'"
        );
        $this->assertSame(0, (int) $stmt->fetchColumn());
    }

    /** @return array{level: string, description: string, context: ?string} */
    private function journalRow(string $type): array
    {
        $stmt = $this->pdo->prepare('SELECT level, description, context FROM event_log WHERE event_type = ?');
        $stmt->execute([$type]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row);

        return $row;
    }

    /**
     * The fiche is a sub-page of « Demandes » (issue #843, D1): the
     * module's title, its rail with « Demandes » selected, the request's
     * number as the last step of the trail, and the manual link offered as
     * « Lier à un membre Desk » — the word it used to carry is gone.
     */
    public function testTheFicheIsASubPageOfTheRequests(): void
    {
        $id = $this->createRequest();
        $this->requestRepository->updateStatus($id, 'accepted', null);

        $body = (string) $this->controller->show(
            new Request('GET', "/config/inscriptions/demandes/{$id}", [], [], [], []),
            ['id' => (string) $id]
        )->getBody();

        $this->assertMatchesRegularExpression('/<h1[^>]*>\s*Formulaire d&#039;inscription\s*</', $body);
        $this->assertMatchesRegularExpression(
            '#<a href="/config/inscriptions/demandes"[^>]*aria-current="page"[^>]*>\s*<span>Demandes</span>#',
            $body
        );
        $this->assertStringContainsString('Léa Dupont — demande #' . $id, $body);
        $this->assertStringContainsString("<title>Demande #{$id} — Formulaire d'inscription", $body);
        $this->assertStringContainsString('Lier à un membre Desk', $body);
        $this->assertStringNotContainsString('rapproch', mb_strtolower($body));
    }

    // ── The automatic sending (issue #843, IT-09) ───────────────────────

    /**
     * Switching the automatic sending off cancels nothing: an e-mail
     * planned before still shows « Prévu le … », the block says it will
     * leave all the same, and « Envoyer maintenant » is offered.
     */
    public function testAPlannedEmailAfterTheSwitchWasTurnedOffSaysItStillLeaves(): void
    {
        $id = $this->createRequest();
        $this->writeBodies();
        RegistrationTestHelper::enableAutomaticDecisionEmails($this->settingService);
        $this->controller->accept(
            new Request('POST', "/config/inscriptions/demandes/{$id}/accept", [], $this->csrfBody(), [], []),
            ['id' => (string) $id]
        );
        RegistrationTestHelper::enableAutomaticDecisionEmails($this->settingService, 24, false);

        $block = $this->emailBlock($id);

        $this->assertSame(['scheduled'], $this->states($id));
        $this->assertMatchesRegularExpression('#<span class="badge text-bg-warning">Prévu le [^<]+</span>#', $block);
        $this->assertStringContainsString(
            "L'envoi automatique est désormais désactivé, mais cet e-mail, planifié avant, partira quand même",
            $block
        );
        $this->assertStringContainsString('Envoyer maintenant</button>', $block);
        $this->assertStringContainsString('/e-mail/envoyer"', $block);

        // And « Envoyer maintenant » sends that very e-mail, once.
        $this->emailAction($id, 'sendNow');
        $this->assertCount(1, $this->sentMails);
        $this->assertSame(['sent'], $this->states($id));
    }

    /**
     * With the automatic sending on, a decision taken on the fiche is
     * planned for now + the delay, and the confirmation says when it
     * leaves; changing the decision before then cancels it and plans the
     * new one with a FULL delay again.
     */
    public function testADecisionOnTheFicheIsPlannedAndAChangeReplansWithAFullDelay(): void
    {
        $id = $this->createRequest();
        $this->writeBodies();
        RegistrationTestHelper::enableAutomaticDecisionEmails($this->settingService, 24);

        $before = new \DateTimeImmutable('+24 hours');
        $this->controller->accept(
            new Request('POST', "/config/inscriptions/demandes/{$id}/accept", [], $this->csrfBody(), [], []),
            ['id' => (string) $id]
        );
        $flash = \Core\Http\FlashMessage::get();
        $this->assertSame('success', $flash['type'] ?? null);
        $this->assertMatchesRegularExpression(
            "#^Demande acceptée\. L'e-mail d'acceptation partira le \d{2}/\d{2}/\d{4} à \d{2}:\d{2} ; d'ici là, "
                . 'vous pouvez changer la décision sans que rien ne soit envoyé\. La famille voit « en attente » '
                . 'jusque-là\.$#',
            $flash['message'] ?? ''
        );
        $accepted = (new DecisionEmailRepository($this->pdo))->findForRequest($id);
        $this->assertCount(1, $accepted);
        $this->assertSame('scheduled', $accepted[0]->state);
        $this->assertGreaterThanOrEqual($before->getTimestamp() - 1, $accepted[0]->dueAt?->getTimestamp());
        $this->assertLessThanOrEqual(
            (new \DateTimeImmutable('+24 hours'))->getTimestamp(),
            $accepted[0]->dueAt?->getTimestamp()
        );

        // A change of decision an hour later — simulated by moving the
        // first planning back — still restarts the full 24 hours.
        $this->pdo->exec("UPDATE registration_decision_emails SET created_at = datetime(created_at, '-1 hour'), "
            . "due_at = datetime(due_at, '-1 hour')");
        $this->controller->refuse(
            new Request('POST', "/config/inscriptions/demandes/{$id}/refuse", [], $this->csrfBody([
                'refusal_reason' => 'other',
            ]), [], []),
            ['id' => (string) $id]
        );

        $rows = (new DecisionEmailRepository($this->pdo))->findForRequest($id);
        $this->assertSame(
            ['cancelled', 'scheduled'],
            array_map(static fn(DecisionEmail $e): string => $e->state, $rows)
        );
        $this->assertSame('refused', $rows[1]->decision);
        $this->assertGreaterThanOrEqual(
            (new \DateTimeImmutable('+24 hours'))->getTimestamp() - 5,
            $rows[1]->dueAt?->getTimestamp()
        );
        $this->assertSame([], $this->sentMails);

        // The block shows the new planning, the cancellation in the history.
        $block = $this->emailBlock($id);
        $this->assertStringContainsString('E-mail de refus', $block);
        $this->assertMatchesRegularExpression('#Prévu le [^<]+</span>#', $block);
        $this->assertStringContainsString('Annulé</span>', $block);
    }

    /**
     * A decision taken while the automatic sending was off is not planned
     * when it is switched on afterwards — the block says no e-mail is
     * planned for it, and only a manual send makes it leave.
     */
    public function testADecisionTakenBeforeTheActivationStaysUnplanned(): void
    {
        $id = $this->createRequest();
        $this->writeBodies();
        $this->controller->accept(
            new Request('POST', "/config/inscriptions/demandes/{$id}/accept", [], $this->csrfBody(), [], []),
            ['id' => (string) $id]
        );
        RegistrationTestHelper::enableAutomaticDecisionEmails($this->settingService, 24);

        $block = $this->emailBlock($id);

        $this->assertSame([], $this->states($id));
        $this->assertStringContainsString('Non planifié</span>', $block);
        $this->assertStringContainsString(
            "Aucun envoi n'est prévu pour cette décision : seules les décisions prises depuis l'activation de",
            $block
        );
        $this->assertStringNotContainsString("L'envoi automatique est désactivé", $block);
        $this->assertStringContainsString('Envoyer maintenant</button>', $block);
    }

    /**
     * « Annulé suite à un changement de décision » with the automatic
     * sending on: the new decision was taken before the activation, so
     * the block does not promise an e-mail nobody planned.
     */
    public function testACancelledEmailWithTheAutomaticSendingOnSaysTheNewDecisionIsNotPlanned(): void
    {
        $id = $this->acceptedRequest();
        $this->writeBodies();
        $this->decisionEmails->schedule($this->requestRepository->findById($id), new \DateTimeImmutable('+1 day'));
        $this->statusService->refuse($this->requestRepository->findById($id), 'other', null);
        RegistrationTestHelper::enableAutomaticDecisionEmails($this->settingService, 24);

        $block = $this->emailBlock($id);

        $this->assertStringContainsString('Annulé suite à un changement de décision</span>', $block);
        $this->assertStringContainsString("aucun envoi n'est prévu pour la", $block);
        $this->assertStringNotContainsString("Celui de la nouvelle décision s'envoie à la main ; d'ici là", $block);
        $this->assertStringContainsString('Envoyer maintenant</button>', $block);
    }
}
