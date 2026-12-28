<?php

declare(strict_types=1);

namespace Tests\Modules\Registration\Controller;

use Core\Config\ScoutYearService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Http\Request;
use Core\Import\MemberYearRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Member\MemberService;
use Core\Member\SectionService;
use Core\ScoutYear\ScoutYearResolver;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\EncryptionService;
use Core\Security\HumanCheck\HumanCheckRateLimitRepository;
use Core\Security\HumanCheck\HumanCheckService;
use Modules\Registration\Controller\PublicRegistrationController;
use Modules\Registration\Repository\AgeBracketRepository;
use Modules\Registration\Repository\ReenrollmentRepository;
use Modules\Registration\Repository\RegistrationRequestRepository;
use Modules\Registration\Repository\RegistrationYearCodeRepository;
use Modules\Registration\Service\RegistrationSubmissionReceipt;
use Modules\Registration\Repository\RegistrationSecondaryEmailRepository;
use Modules\Registration\Repository\SlotCapacityRepository;
use Modules\Registration\Service\ReenrollmentService;
use Modules\Registration\Repository\ImportedMemberRepository;
use Modules\Registration\Service\ExistingMemberGuard;
use Modules\Registration\Service\ExistingMemberProbeLimiter;
use Modules\Registration\Repository\ExistingMemberRefusalRepository;
use Modules\Registration\Service\RegistrationService;
use Modules\Registration\Service\SlotService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Registration\RegistrationTestHelper;
use Core\View\TwigFactory;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;

/**
 * Full-stack tests through the real controller (GET renders the real form,
 * POST submits it) — covers anti-robot gating (mirrors Tests\Modules\News\
 * Controller\NewsFormHumanCheckTest's approach), sibling checkbox behavior,
 * and desired-section validation against the birth-date-derived branch.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class PublicRegistrationControllerTest extends TestCase
{
    private \PDO $pdo;
    private PublicRegistrationController $controller;
    /** The same controller, composed with the « avec qui » question stored. */
    private PublicRegistrationController $withFriendWishes;
    private SettingService $settingService;
    private int $baladinsId;
    private int $louveteauxId;
    private int $baladinsSectionId;
    private int $louveteauxSectionId;
    private int $publicYearId;
    private EncryptionService $encryption;
    /** How many e-mails the submissions sent — none, after a refusal. */
    private int $sentMails = 0;
    /** Breaks the first message in a way nothing expects: not a MailException. */
    private bool $mailBreaks = false;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RegistrationTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        $this->baladinsId = RegistrationTestHelper::insertAgeBranch($this->pdo, 'BALA', 'Baladins', 10);
        $this->louveteauxId = RegistrationTestHelper::insertAgeBranch($this->pdo, 'LOUV', 'Louveteaux', 20);
        $ageBracketRepository = new AgeBracketRepository($this->pdo);

        $stmt = $this->pdo->prepare('INSERT INTO sections (age_branch_id, desk_code, name) VALUES (?, ?, ?)');
        $stmt->execute([$this->baladinsId, 'BALA1', 'Baladins A']);
        $this->baladinsSectionId = (int) $this->pdo->lastInsertId();
        $stmt->execute([$this->louveteauxId, 'LOUV1', 'Louveteaux A']);
        $this->louveteauxSectionId = (int) $this->pdo->lastInsertId();

        $this->settingService = new SettingService(new SettingRepository($this->pdo));
        $this->settingService->register('registration_form_open', '0', 'boolean', 'Ouvert', 'desc', 'registration');
        $this->settingService->register('registration_waitlist_enabled', '0', 'boolean', 'Places', 'desc', 'registration');
        $this->settingService->register('registration_unit_alert_email', '', 'text', 'Alerte', 'desc', 'registration');
        $this->settingService->register(
            'registration_threshold_yes_percent',
            '70',
            'number',
            'Oui',
            'desc',
            'registration'
        );
        $this->settingService->register(
            'registration_threshold_maybe_percent',
            '100',
            'number',
            'Peut-être',
            'desc',
            'registration'
        );
        $this->settingService->register('registration_parcours_image_file_id', '0', 'number', 'Image', 'desc', 'registration');
        $this->settingService->register('human_check_min_delay_seconds', '2', 'number', 'Délai', 'desc');
        $this->settingService->register('human_check_form_validity_seconds', '100', 'number', 'Validité', 'desc');
        $this->settingService->set('registration_form_open', '1', 'registration');

        $this->settingService->register(ScoutYearResolver::SETTING_PUBLIC_YEAR, '0', 'number', 'Public', 'desc', null, '^[0-9]+$', null, false);
        $this->settingService->register(ScoutYearResolver::SETTING_STAFF_YEAR, '0', 'number', 'Staff', 'desc', null, '^[0-9]+$', null, false);
        $scoutYearService = new ScoutYearService($this->pdo);
        $publicYearId = $scoutYearService->ensureYear('2026-2027');
        $this->publicYearId = $publicYearId;
        $this->settingService->setInternal(ScoutYearResolver::SETTING_PUBLIC_YEAR, (string) $publicYearId);
        $scoutYearResolver = new ScoutYearResolver($scoutYearService, $this->settingService, new MemberYearRepository($this->pdo));

        $requestRepository = new RegistrationRequestRepository($this->pdo, $this->encryption);
        $yearCodeRepository = new RegistrationYearCodeRepository($this->pdo);
        $secondaryEmailRepository = new RegistrationSecondaryEmailRepository($this->pdo, $this->encryption);

        $connection = Connection::withPdo($this->pdo);
        $sectionService = new SectionService(
    new SectionRepository($connection),
    new MemberProfileRepository($connection, $this->encryption, new \Core\Badge\MemberBadgeRepository($this->pdo))
);
        $memberService = new MemberService(
    new MemberYearRepository($this->pdo),
    new MemberProfileRepository($connection, $this->encryption)
);

        $slotService = RegistrationTestHelper::slotService($this->pdo, $this->encryption, $this->settingService);
        $journalService = new JournalService(new JournalRepository($this->pdo));
        $mailService = $this->createStub(MailService::class);
        $mailService->method('send')->willReturnCallback(function (): void {
            if ($this->mailBreaks) {
                throw new \LogicException('unexpected');
            }
            $this->sentMails++;
        });

        $registrationService = new RegistrationService(
            $requestRepository,
            new ExistingMemberGuard(new ImportedMemberRepository($this->pdo, $this->encryption), $scoutYearResolver),
            $yearCodeRepository, $scoutYearResolver, $scoutYearService, $this->settingService,
            $mailService, RegistrationTestHelper::emailRenderer($this->pdo, $journalService), $journalService,
            'https://example.com', 'Unité Test'
        );

        $humanCheck = new HumanCheckService(
            $this->encryption, new HumanCheckRateLimitRepository($this->pdo), $this->settingService, $journalService
        );

        $templateDir = dirname(__DIR__, 4) . '/core/View/templates';
        $moduleViews = dirname(__DIR__, 4) . '/modules/registration/views';
        $twig = TwigFactory::create($templateDir, false, ['registration' => $moduleViews]);
        $twig->addGlobal('site_name', 'Unité Test');
        $twig->addGlobal('is_authenticated', false);
        $twig->addGlobal('current_user_role', 'public');
        $twig->addGlobal('config_mode', false);
        $twig->addGlobal('cookie_consent_given', true);
        $twig->addGlobal('menus', null);
        $twig->addGlobal('current_path', '/inscriptions');

        // Composed as public/index.php composes it (#1575 review): the cap on
        // « enfant déjà membre » refusals sits in front of every submission.
        $probeLimiter = new ExistingMemberProbeLimiter(
            $this->pdo,
            new ExistingMemberGuard(new ImportedMemberRepository($this->pdo, $this->encryption), $scoutYearResolver),
            new ExistingMemberRefusalRepository($this->pdo),
            $this->encryption,
            $journalService
        );

        $this->controller = new PublicRegistrationController(
            $twig, $registrationService, $slotService, $sectionService, $ageBracketRepository,
            $scoutYearResolver, $memberService, $this->settingService, $humanCheck,
            probeLimiter: $probeLimiter,
            creations: new \Core\Creation\CreationGuard(new \Core\Creation\CreationClaimRepository($this->pdo))
        );
        $this->withFriendWishes = new PublicRegistrationController(
            $twig, $registrationService, $slotService, $sectionService, $ageBracketRepository,
            $scoutYearResolver, $memberService, $this->settingService, $humanCheck,
            new ReenrollmentService(
                new ReenrollmentRepository($this->pdo, $this->encryption),
                $this->settingService,
                $memberService,
                RegistrationTestHelper::departureLink($this->pdo, $this->encryption, $this->settingService),
                RegistrationTestHelper::projectedPopulation($this->pdo, $this->encryption),
                $sectionService
            ),
            new ReenrollmentRepository($this->pdo, $this->encryption),
            $journalService,
            $probeLimiter
        );

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $_SESSION = [];
        unset($secondaryEmailRepository);
    }

    protected function tearDown(): void
    {
        AuthSession::logout();
        $_SESSION = [];
    }

    /**
     * @return array<string, string>
     */
    private function humanCheckFields(): array
    {
        $response = $this->controller->index(new Request('GET', '/inscriptions', [], [], [], []), []);
        $body = $response->getBody();

        preg_match('/name="human_check_token" value="([^"]+)"/', $body, $tokenMatch);
        preg_match('/class="hc-trap"[^>]*>\s*<label[^>]*>[^<]*<\/label>\s*<input[^>]*id="([^"]+)"/', $body, $trapMatch);

        $this->assertNotEmpty($tokenMatch, 'Page must render a human_check_token field for an anonymous visitor');
        $this->assertNotEmpty($trapMatch, 'Page must render the honeypot trap field');

        return ['human_check_token' => $tokenMatch[1], $trapMatch[1] => ''];
    }

    /**
     * @return array<string, mixed>
     */
    private function baseFields(array $overrides = []): array
    {
        return array_merge([
            '_csrf_token' => CsrfGuard::generateToken(),
            'parent_name' => 'Marie Dupont',
            'child_last_name' => 'Dupont',
            'child_first_name' => 'Léa',
            'gender' => 'F',
            'birth_date' => '2019-06-01',
            'street' => 'Rue de la Paix',
            'number' => '12',
            'postal_code' => '1000',
            'city' => 'Bruxelles',
            'email' => 'marie.dupont@example.com',
            'phone1' => '0470123456',
            // Issue #331 — a required question now, so the baseline answers
            // it. « Non » is the ordinary case and keeps every test below
            // about whatever it was already about.
            'previous_unit_answer' => 'no',
            'policy_acknowledged' => '1',
        ], $overrides);
    }

    /**
     * A submission that went through answers with a redirect, never with
     * the confirmation page itself.
     *
     * The Location matters as much as the status: a rejected CSRF token is
     * also a 302, and asserting the code alone would have let a submission
     * that silently bounced back to /inscriptions pass as accepted.
     */
    private function assertSubmissionAccepted(\Core\Http\Response $response): void
    {
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/inscriptions/envoyee', $response->getHeaders()['Location'] ?? null);
    }

    public function testFormClosedWithoutCodeRejectsWithFriendlyError(): void
    {
        $this->settingService->set('registration_form_open', '0', 'registration');

        $response = $this->controller->submit(new Request('POST', '/inscriptions', [], $this->baseFields(), [], []), []);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('ne sont pas ouvertes', $response->getBody());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM registration_requests')->fetchColumn());
    }

    /**
     * A code attached directly to the main POST /inscriptions body no
     * longer bypasses the closed gate — it must go through the dedicated
     * POST /inscriptions/code verification step first (module spec: the
     * closed page shows only the closed message and a code field, never
     * the full form, until a valid code is verified server-side).
     */
    public function testFormClosedSubmitWithCodeInBodyIsIgnoredWithoutPriorVerification(): void
    {
        $this->settingService->set('registration_form_open', '0', 'registration');
        $code = (new RegistrationYearCodeRepository($this->pdo))->regenerate($this->publicYearId);

        $response = $this->controller->submit(
            new Request('POST', '/inscriptions', [], array_merge($this->baseFields(), ['year_code' => $code]), [], []),
            []
        );

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM registration_requests')->fetchColumn());
    }

    public function testFormClosedShowsClosedMessageAndCodeFieldOnlyNotTheFullForm(): void
    {
        $this->settingService->set('registration_form_open', '0', 'registration');

        $response = $this->controller->index(new Request('GET', '/inscriptions', [], [], [], []), []);
        $body = $response->getBody();

        $this->assertStringContainsString('ne sont pas ouvertes', $body);
        $this->assertStringContainsString('action="/inscriptions/code"', $body);
        $this->assertStringNotContainsString('id="registration-form"', $body);
    }

    public function testVerifyCodeInvalidCsrfIsRejected(): void
    {
        $response = $this->controller->verifyCode(
            new Request('POST', '/inscriptions/code', [], ['_csrf_token' => 'wrong', 'year_code' => 'X'], [], []),
            []
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(
            \Core\Http\Controller\AbstractController::SESSION_EXPIRED_MESSAGE,
            \Core\Http\FlashMessage::get()['message'] ?? null
        );
    }

    public function testVerifyCodeWithInvalidCodeShowsErrorAndKeepsFormClosed(): void
    {
        $this->settingService->set('registration_form_open', '0', 'registration');

        $response = $this->controller->verifyCode(
            new Request('POST', '/inscriptions/code', [], ['_csrf_token' => CsrfGuard::generateToken(), 'year_code' => 'NOPE-NOPE'], [], []),
            []
        );
        $body = $response->getBody();

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('code saisi', $body);
        $this->assertStringNotContainsString('id="registration-form"', $body);
    }

    /**
     * A valid in-year code, verified via POST /inscriptions/code, unlocks
     * the full form for THIS SESSION only (Service\
     * RegistrationYearCodeSession) — a later GET (simulating the browser
     * reloading the page) sees the full form without resubmitting the
     * code, and a submission through it targets the CURRENT public year.
     */
    public function testValidCodeUnlocksFormForSessionAndSubmissionTargetsCurrentYear(): void
    {
        $this->settingService->set('registration_form_open', '0', 'registration');
        $code = (new RegistrationYearCodeRepository($this->pdo))->regenerate($this->publicYearId);

        $verifyResponse = $this->controller->verifyCode(
            new Request('POST', '/inscriptions/code', [], ['_csrf_token' => CsrfGuard::generateToken(), 'year_code' => $code], [], []),
            []
        );
        $this->assertSame(200, $verifyResponse->getStatusCode());
        $this->assertStringContainsString('id="registration-form"', $verifyResponse->getBody());

        // A fresh GET (page reload) still shows the unlocked form, without
        // the code having to be re-submitted.
        $indexResponse = $this->controller->index(new Request('GET', '/inscriptions', [], [], [], []), []);
        $this->assertStringContainsString('id="registration-form"', $indexResponse->getBody());

        $hcFields = $this->humanCheckFields();
        sleep(2);

        $response = $this->controller->submit(
            new Request('POST', '/inscriptions', [], array_merge($this->baseFields(), $hcFields), [], []),
            []
        );

        $this->assertSubmissionAccepted($response);
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM registration_requests')->fetchColumn());
        // Targets the CURRENT public year (in-year code), not next year.
        $this->assertSame($this->publicYearId, (int) $this->pdo->query('SELECT scout_year_id FROM registration_requests ORDER BY id DESC LIMIT 1')->fetchColumn());
    }

    /**
     * Issue #1518 — the attacker of the issue: a signed-in parent files a
     * request in the name and birth date of another family's child, who is
     * an active member of the CURRENT public year while the form targets
     * the next one. Refused, the family's input kept, and nothing written —
     * the whole database compared, not a count of requests (issue #387):
     * no request, no sibling or wish row, no journal line, no e-mail. The
     * one row the refusal leaves is its own counter (#1575 review), which
     * is what caps how many names one account can try.
     */
    public function testAChildWhoIsAMemberOfTheCurrentYearIsRefusedAndNothingIsWritten(): void
    {
        $this->insertActiveMember($this->publicYearId, 'TARGET1', 'DUPONT', 'Léa', '2019-06-01');
        AuthSession::login(1, 'attacker@example.com', 'identified');
        // The page the attacker filled in: rendering it creates the year
        // the form targets (RegistrationService::resolveTargetYear()), as it
        // always has — before the submission, not because of it.
        $this->controller->index(new Request('GET', '/inscriptions', [], [], [], []), []);
        $before = DatabaseTestHelper::snapshot($this->pdo);

        $response = $this->withFriendWishes->submit(new Request('POST', '/inscriptions', [], $this->baseFields([
            'friend_names' => ['Zoé Martin'],
        ]), [], []), []);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('déjà membre de l&#039;unité', $response->getBody());
        $this->assertStringContainsString('Réinscription', $response->getBody());
        // The family's input is kept, as for any other refusal of the form.
        $this->assertStringContainsString('value="marie.dupont@example.com"', $response->getBody());
        $after = DatabaseTestHelper::snapshot($this->pdo);
        $this->assertSame(1, $this->addedRows($before, $after, 'registration_existing_member_refusals'));
        $this->assertSame(
            1,
            (int) $this->pdo->query(
                'SELECT COUNT(*) FROM registration_existing_member_refusals WHERE user_account_id = 1'
            )->fetchColumn(),
            'the refusal is counted on the signed-in account'
        );
        // Besides the refusal's own counter, the request counts on the
        // account's ceiling (#1914), as any request of a signed-in account.
        $this->assertSame(
            $this->withoutTables($before, 'registration_existing_member_refusals', 'human_check_rate_limits'),
            $this->withoutTables($after, 'registration_existing_member_refusals', 'human_check_rate_limits')
        );
        $this->assertSame(0, $this->sentMails);
        $this->assertNull(RegistrationSubmissionReceipt::read());
    }

    /**
     * The request's own year counts as well (Desk may already hold next
     * year's roster), and an anonymous visitor is refused the same way.
     * The only rows the refusal leaves are the two per-address counters —
     * HumanCheck's, for every submission, and the refusals' own (#1575
     * review) — which are exactly what bound how many names one source can
     * try.
     */
    public function testAnAnonymousRequestForAMemberOfTheRequestsYearIsRefusedLeavingOnlyTheRateCounter(): void
    {
        $nextYearId = (new ScoutYearService($this->pdo))->ensureYear('2027-2028');
        $this->insertActiveMember($nextYearId, 'TARGET2', 'Dupont', 'Léa', '2019-06-01');
        $this->settingService->set('human_check_min_delay_seconds', '0');
        $hcFields = $this->humanCheckFields();
        $before = DatabaseTestHelper::snapshot($this->pdo);

        $response = $this->controller->submit(
            new Request(
                'POST',
                '/inscriptions',
                [],
                array_merge($this->baseFields(), $hcFields),
                [],
                ['REMOTE_ADDR' => '203.0.113.7']
            ),
            []
        );

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('déjà membre de l&#039;unité', $response->getBody());
        $after = DatabaseTestHelper::snapshot($this->pdo);
        $this->assertSame(1, $this->addedRows($before, $after, 'human_check_rate_limits'));
        $this->assertSame(1, $this->addedRows($before, $after, 'registration_existing_member_refusals'));
        $this->assertSame(
            1,
            (int) $this->pdo->query(
                'SELECT COUNT(*) FROM registration_existing_member_refusals WHERE user_account_id IS NULL'
            )->fetchColumn(),
            'an anonymous refusal is counted on the address alone'
        );
        $counters = ['human_check_rate_limits', 'registration_existing_member_refusals'];
        $this->assertSame($this->withoutTables($before, ...$counters), $this->withoutTables($after, ...$counters));
        $this->assertSame(0, $this->sentMails);
    }

    /**
     * #1575 review — the oracle closed at the form: once a signed-in
     * account has had ExistingMemberProbeLimiter::LIMIT « déjà membre »
     * refusals in the hour, a member and a non-member get the very same
     * page, and the non-member's request is not filed either. Filed versus
     * refused would otherwise still tell.
     */
    public function testACappedAccountGetsTheSamePageForAMemberAndANonMember(): void
    {
        $this->insertActiveMember($this->publicYearId, 'TARGET4', 'Dupont', 'Léa', '2019-06-01');
        AuthSession::login(1, 'attacker@example.com', 'identified');
        for ($i = 1; $i <= ExistingMemberProbeLimiter::LIMIT; $i++) {
            $refused = $this->submitAs('2019-06-01', '203.0.113.7');
            $this->assertStringContainsString('déjà membre de l&#039;unité', $refused->getBody(), 'probe ' . $i);
        }
        $before = DatabaseTestHelper::snapshot($this->pdo);

        // From another address: the account's cap, not the address's.
        $member = $this->submitAs('2019-06-01', '198.51.100.9');
        $nonMember = $this->submitAs('2019-06-02', '198.51.100.9');

        foreach ([$member, $nonMember] as $response) {
            $this->assertSame(422, $response->getStatusCode());
            $this->assertStringContainsString('Trop de tentatives', $response->getBody());
            $this->assertStringNotContainsString('déjà membre', $response->getBody());
        }
        $this->assertSame(
            $this->withoutFormTokens($member->getBody()),
            $this->withoutFormTokens(str_replace('2019-06-02', '2019-06-01', $nonMember->getBody()))
        );
        // Nothing but the account's own ceiling counts the two requests (#1914),
        // the member's and the non-member's alike.
        $after = DatabaseTestHelper::snapshot($this->pdo);
        $this->assertSame(
            $this->withoutTables($before, 'human_check_rate_limits'),
            $this->withoutTables($after, 'human_check_rate_limits'),
            'a capped answer writes nothing else'
        );
        $this->assertSame(0, $this->sentMails);
    }

    /** Another account, under the cap, still has its real request filed and a member refused. */
    public function testAnotherAccountUnderTheCapStillGetsTheNormalAnswers(): void
    {
        $this->insertActiveMember($this->publicYearId, 'TARGET5', 'Dupont', 'Léa', '2019-06-01');
        AuthSession::login(1, 'attacker@example.com', 'identified');
        for ($i = 1; $i <= ExistingMemberProbeLimiter::LIMIT; $i++) {
            $this->submitAs('2019-06-01', '203.0.113.7');
        }
        AuthSession::logout();
        AuthSession::login(2, 'parent@example.com', 'identified');

        $member = $this->submitAs('2019-06-01', '198.51.100.9');
        $this->assertSame(422, $member->getStatusCode());
        $this->assertStringContainsString('déjà membre de l&#039;unité', $member->getBody());

        $this->assertSubmissionAccepted($this->submitAs('2019-06-02', '198.51.100.9'));
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM registration_requests')->fetchColumn());
    }

    /**
     * The address on its own: refusals from it fill its cap whoever is
     * signed in, and an account never refused is then answered neutrally
     * from it too — its real request included.
     */
    public function testACappedAddressRefusesEverySubmissionFromIt(): void
    {
        $this->insertActiveMember($this->publicYearId, 'TARGET6', 'Dupont', 'Léa', '2019-06-01');
        for ($i = 1; $i <= ExistingMemberProbeLimiter::LIMIT; $i++) {
            AuthSession::login(10 + $i, 'account' . $i . '@example.com', 'identified');
            $this->submitAs('2019-06-01', '203.0.113.7');
            AuthSession::logout();
        }
        AuthSession::login(2, 'parent@example.com', 'identified');

        $response = $this->submitAs('2019-06-02', '203.0.113.7');

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('Trop de tentatives', $response->getBody());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM registration_requests')->fetchColumn());
    }

    /** A signed-in submission of the base form, for $birthDate, from $address. */
    private function submitAs(string $birthDate, string $address): \Core\Http\Response
    {
        return $this->controller->submit(
            new Request(
                'POST',
                '/inscriptions',
                [],
                $this->baseFields(['birth_date' => $birthDate]),
                [],
                ['REMOTE_ADDR' => $address]
            ),
            []
        );
    }

    /** The page minus what differs between any two renders of it: the CSRF, HumanCheck and creation tokens. */
    private function withoutFormTokens(string $body): string
    {
        return (string) preg_replace(
            '/(name="(?:_csrf_token|human_check_token|creation_token)" value=")[^"]*"/',
            '$1"',
            $body
        );
    }

    /**
     * How many rows $table gained between two snapshots.
     *
     * @param array<string, list<string>> $before
     * @param array<string, list<string>> $after
     */
    private function addedRows(array $before, array $after, string $table): int
    {
        return count($after[$table] ?? []) - count($before[$table] ?? []);
    }

    /**
     * A snapshot without $tables, and without their AUTOINCREMENT counters —
     * so that what remains can be compared whole.
     *
     * @param array<string, list<string>> $snapshot
     * @return array<string, list<string>>
     */
    private function withoutTables(array $snapshot, string ...$tables): array
    {
        foreach ($tables as $table) {
            unset($snapshot[$table]);
            $snapshot['sqlite_sequence'] = array_values(array_filter(
                $snapshot['sqlite_sequence'] ?? [],
                static fn (string $row): bool => !str_contains($row, '"' . $table . '"')
            ));
        }

        return $snapshot;
    }

    /** Name AND date of birth: a homonym born another day files their request. */
    public function testAHomonymBornAnotherDayIsAccepted(): void
    {
        $this->insertActiveMember($this->publicYearId, 'TARGET3', 'Dupont', 'Léa', '2019-06-02');
        AuthSession::login(1, 'parent@example.com', 'identified');

        $response = $this->controller->submit(
            new Request('POST', '/inscriptions', [], $this->baseFields(), [], []),
            []
        );

        $this->assertSubmissionAccepted($response);
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM registration_requests')->fetchColumn());
        $this->assertGreaterThan(0, $this->sentMails);
    }

    /**
     * Issue #1914: a signed-in account skips HumanCheck's three barriers but
     * not a ceiling per account (as the rental request has had since
     * #1536). Each request is stored, acknowledged to the address typed and
     * announced to the unit.
     */
    public function testASignedInAccountPastItsCeilingIsRefusedWithoutFilingARequest(): void
    {
        AuthSession::login(1, 'parent@example.com', 'identified');
        $accountHash = $this->encryption->blindIndex('1', 'human_check_account');
        $insert = $this->pdo->prepare(
            'INSERT INTO human_check_rate_limits (ip_hash, form_key, created_at) VALUES (?, ?, ?)'
        );
        for ($i = 0; $i < PublicRegistrationController::MAX_REQUESTS_PER_ACCOUNT_PER_HOUR; $i++) {
            $insert->execute([$accountHash, 'registration_form', date('Y-m-d H:i:s')]);
        }

        $response = $this->controller->submit(
            new Request('POST', '/inscriptions', [], $this->baseFields(), [], []),
            []
        );

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString(
            'Trop de demandes envoyées depuis votre compte cette dernière heure.',
            html_entity_decode($response->getBody(), ENT_QUOTES)
        );
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM registration_requests')->fetchColumn());
        $this->assertSame(0, $this->sentMails);
    }

    /** …and a large family enrolling its children one after the other never meets it. */
    public function testAFamilyEnrollingSeveralChildrenInARowStaysUnderTheCeiling(): void
    {
        AuthSession::login(1, 'parent@example.com', 'identified');

        $children = ['Léa' => '2019-06-01', 'Tom' => '2017-03-04', 'Zoé' => '2015-09-09', 'Jan' => '2013-01-12'];
        foreach ($children as $first => $born) {
            $response = $this->controller->submit(
                new Request('POST', '/inscriptions', [], $this->baseFields([
                    'child_first_name' => $first,
                    'birth_date' => $born,
                    '_csrf_token' => CsrfGuard::generateToken(),
                ]), [], []),
                []
            );
            $this->assertSubmissionAccepted($response);
        }

        $this->assertSame(4, (int) $this->pdo->query('SELECT COUNT(*) FROM registration_requests')->fetchColumn());
    }

    /**
     * The check runs before the fields are validated, so an attempt a
     * validation error turns back counts too — the ceiling leaves room for
     * a family correcting its input (issue #1914 review).
     */
    public function testAttemptsTurnedBackByValidationCountButLeaveRoomForTheCorrection(): void
    {
        AuthSession::login(1, 'parent@example.com', 'identified');

        for ($i = 0; $i < 12; $i++) {
            $response = $this->controller->submit(
                new Request('POST', '/inscriptions', [], $this->baseFields([
                    'child_first_name' => '',
                    '_csrf_token' => CsrfGuard::generateToken(),
                ]), [], []),
                []
            );
            $this->assertSame(422, $response->getStatusCode());
        }
        $this->assertSame(12, (int) $this->pdo->query(
            "SELECT COUNT(*) FROM human_check_rate_limits WHERE form_key = 'registration_form'"
        )->fetchColumn());

        $fields = $this->baseFields(['_csrf_token' => CsrfGuard::generateToken()]);
        $accepted = $this->controller->submit(new Request('POST', '/inscriptions', [], $fields, [], []), []);
        $this->assertSubmissionAccepted($accepted);
    }

    private function insertActiveMember(
        int $scoutYearId,
        string $deskId,
        string $lastName,
        string $firstName,
        string $birthDate
    ): void {
        $memberId = RegistrationTestHelper::insertMember($this->pdo, $deskId);
        RegistrationTestHelper::insertMemberYearRow(
            $this->pdo,
            $this->encryption,
            $memberId,
            $scoutYearId,
            $lastName,
            $firstName,
            $birthDate,
            email: 'target-family@example.com'
        );
    }

    public function testInvalidCsrfTokenIsRejected(): void
    {
        $response = $this->controller->submit(
            new Request('POST', '/inscriptions', [], $this->baseFields(['_csrf_token' => 'wrong']), [], []),
            []
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(
            \Core\Http\Controller\AbstractController::SESSION_EXPIRED_MESSAGE,
            \Core\Http\FlashMessage::get()['message'] ?? null
        );
    }

    public function testHumanSubmissionAfterDelayIsAcceptedAndPersisted(): void
    {
        $hcFields = $this->humanCheckFields();
        sleep(2);

        $response = $this->controller->submit(
            new Request('POST', '/inscriptions', [], array_merge($this->baseFields(), $hcFields), [], []),
            []
        );

        $this->assertSubmissionAccepted($response);
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM registration_requests')->fetchColumn());
    }

    /**
     * The « avec qui » names of a public submission are filed with the
     * request — the control for the test below, which needs this path to
     * reach the write it then makes fail.
     */
    public function testFriendWishesAreFiledWithTheRequest(): void
    {
        $this->settingService->set('human_check_min_delay_seconds', '0');
        $hcFields = $this->humanCheckFields();

        $response = $this->withFriendWishes->submit(new Request('POST', '/inscriptions', [], array_merge(
            $this->baseFields(['friend_names' => ['Zoé Martin', '  ']]),
            $hcFields
        ), [], []), []);

        $this->assertSubmissionAccepted($response);
        $this->assertSame(
            1,
            (int) $this->pdo->query('SELECT COUNT(*) FROM registration_request_friend_wishes')->fetchColumn()
        );
    }

    /**
     * Issue #1544: this form is anonymous and its `maxlength` is the
     * browser's — a friend's name past what the server keeps is refused
     * with the other refusals, and nothing is recorded.
     */
    public function testATooLongFriendNameIsRefusedAndNothingIsRecorded(): void
    {
        $this->settingService->set('human_check_min_delay_seconds', '0');
        $hcFields = $this->humanCheckFields();

        $response = $this->withFriendWishes->submit(new Request('POST', '/inscriptions', [], array_merge(
            $this->baseFields(['friend_names' => ['Zoé Martin', str_repeat('x', 151)]]),
            $hcFields
        ), [], []), []);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString(
            htmlspecialchars("Un nom d'ami ne peut pas dépasser 150 caractères.", ENT_QUOTES),
            $response->getBody()
        );
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM registration_requests')->fetchColumn());
        $this->assertSame(
            0,
            (int) $this->pdo->query('SELECT COUNT(*) FROM registration_request_friend_wishes')->fetchColumn()
        );
    }

    /**
     * A wish that cannot be filed never sinks the inscription it came
     * with: the request is recorded and the family is sent to the
     * confirmation, exactly as without the question — and no half-written
     * wish is left behind.
     */
    public function testAWishThatCannotBeFiledLeavesTheInscriptionStanding(): void
    {
        $this->pdo->exec(
            "CREATE TRIGGER refuse_request_wishes BEFORE INSERT ON registration_request_friend_wishes
             BEGIN SELECT RAISE(ABORT, 'wishes refused'); END"
        );
        $this->settingService->set('human_check_min_delay_seconds', '0');
        $hcFields = $this->humanCheckFields();

        $response = $this->withFriendWishes->submit(new Request('POST', '/inscriptions', [], array_merge(
            $this->baseFields(['friend_names' => ['Zoé Martin']]),
            $hcFields
        ), [], []), []);

        $this->assertSubmissionAccepted($response);
        $this->assertSame(
            ['Léa'],
            array_map(
                fn (array $row): string => $this->encryption->decrypt(
                    (string) $row['child_first_name_encrypted'],
                    'registration_requests.child_first_name'
                ),
                $this->pdo->query('SELECT * FROM registration_requests')->fetchAll(\PDO::FETCH_ASSOC)
            )
        );
        $this->assertSame(
            0,
            (int) $this->pdo->query('SELECT COUNT(*) FROM registration_request_friend_wishes')->fetchColumn()
        );

        // …but the loss is no longer silent (#1236): one warning names the
        // request, so the staff can ask the family what they wanted. Never
        // the names — they are a child's friends — nor the database's words.
        $entries = $this->pdo->query(
            "SELECT category, event_type, level, context FROM event_log
             WHERE event_type = 'registration_friend_wishes_failed'"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $entries);
        $this->assertSame('registration', $entries[0]['category']);
        $this->assertSame('warning', $entries[0]['level']);
        $requestId = (int) $this->pdo->query('SELECT id FROM registration_requests')->fetchColumn();
        $this->assertSame(['request_id' => $requestId], json_decode((string) $entries[0]['context'], true));
        $this->assertStringNotContainsString('Zoé', (string) $entries[0]['context']);
        $this->assertStringNotContainsString('Martin', (string) $entries[0]['context']);
        $this->assertStringNotContainsString('wishes refused', (string) $entries[0]['context']);
    }

    /**
     * Issue #871: the form speaks Desk's own genders — F, H for a boy, X —
     * the three values the Desk import accepts (#854). A boy is stored as
     * H, exactly as a member imported from Desk is.
     */
    public function testTheFormOffersDesksGendersAndStoresABoyAsH(): void
    {
        $body = $this->controller->index(new Request('GET', '/inscriptions', [], [], [], []), [])->getBody();
        $this->assertMatchesRegularExpression('/<option value="H"[^>]*>\s*Garçon\s*</', $body);
        $this->assertStringNotContainsString('<option value="M"', $body);

        $hcFields = $this->humanCheckFields();
        sleep(2);
        $response = $this->controller->submit(
            new Request('POST', '/inscriptions', [], array_merge(
                $this->baseFields(['child_first_name' => 'Hugo', 'gender' => 'H']),
                $hcFields
            ), [], []),
            []
        );

        $this->assertSubmissionAccepted($response);
        $stored = (string) $this->pdo->query(
            'SELECT gender_encrypted FROM registration_requests ORDER BY id DESC LIMIT 1'
        )->fetchColumn();
        $this->assertSame('H', $this->encryption->decrypt($stored, 'registration_requests.gender'));
    }

    /** A forged M — the letter the form used to send — is refused like any unknown gender. */
    public function testAGenderOutsideDesksValuesIsRefused(): void
    {
        $hcFields = $this->humanCheckFields();
        sleep(2);

        $response = $this->controller->submit(
            new Request('POST', '/inscriptions', [], array_merge($this->baseFields(['gender' => 'M']), $hcFields), [], []),
            []
        );

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('Genre invalide.', $response->getBody());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM registration_requests')->fetchColumn());
    }

    public function testBotFillingHoneypotIsRejectedWithoutPersisting(): void
    {
        $hcFields = $this->humanCheckFields();
        $trapFieldName = array_key_last($hcFields);
        $hcFields[$trapFieldName] = 'I am a bot';

        $response = $this->controller->submit(
            new Request('POST', '/inscriptions', [], array_merge($this->baseFields(), $hcFields), [], []),
            []
        );

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM registration_requests')->fetchColumn());
        // Sticky values: the parent's entered data must not be lost.
        $this->assertStringContainsString('Léa', $response->getBody());
    }

    /**
     * Issue #331 — the chief's encoding procedure in Desk differs for
     * somebody the federation already knows, so the public form asks the
     * question and the server keeps the answer.
     */
    public function testPreviousUnitAnswerAndItsNameArePersisted(): void
    {
        $hcFields = $this->humanCheckFields();
        sleep(2);

        $response = $this->controller->submit(
            new Request('POST', '/inscriptions', [], array_merge(
                $this->baseFields([
                    'previous_unit_answer' => 'yes',
                    'previous_unit_name' => '57e Unité Saint-Michel, Etterbeek',
                ]),
                $hcFields
            ), [], []),
            []
        );

        $this->assertSubmissionAccepted($response);
        $request = (new RegistrationRequestRepository($this->pdo, $this->encryption))->findById(1);
        $this->assertNotNull($request);
        $this->assertSame('yes', $request->previousUnitAnswer);
        $this->assertTrue($request->hasPreviousUnit());
        $this->assertSame('57e Unité Saint-Michel, Etterbeek', $request->previousUnitName);
    }

    /**
     * The name is personal data about where a child used to go, so it
     * lands in the database as an encrypted BLOB and never in clear —
     * SECURITY.md § Personal data, checked against the raw column rather
     * than through the Repository that would decrypt it.
     */
    public function testPreviousUnitNameIsEncryptedAtRest(): void
    {
        $hcFields = $this->humanCheckFields();
        sleep(2);

        $this->controller->submit(
            new Request('POST', '/inscriptions', [], array_merge(
                $this->baseFields([
                    'previous_unit_answer' => 'yes',
                    'previous_unit_name' => '57e Unité Saint-Michel',
                ]),
                $hcFields
            ), [], []),
            []
        );

        $stmt = $this->pdo->prepare(
            'SELECT previous_unit_name_encrypted FROM registration_requests ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute();
        $stored = (string) $stmt->fetchColumn();
        $this->assertNotSame('', $stored);
        $this->assertStringNotContainsString('Saint-Michel', $stored);
    }

    /**
     * « Oui » without a unit is a request nobody can act on: the unit is
     * exactly what changes the procedure. Refused rather than stored as a
     * bare yes.
     */
    public function testPreviousUnitYesWithoutAUnitIsRefused(): void
    {
        $hcFields = $this->humanCheckFields();
        sleep(2);

        $response = $this->controller->submit(
            new Request('POST', '/inscriptions', [], array_merge(
                $this->baseFields(['previous_unit_answer' => 'yes', 'previous_unit_name' => '   ']),
                $hcFields
            ), [], []),
            []
        );

        $this->assertSame(422, $response->getStatusCode());
        // The apostrophe reaches the page HTML-escaped, so the assertion
        // stops before it rather than spelling the entity out.
        $this->assertStringContainsString('Merci d&#039;indiquer de quelle unité il s', $response->getBody());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM registration_requests')->fetchColumn());
    }

    /**
     * An unanswered question is refused rather than filed as « non »:
     * NULL in that column means « nobody was asked » and must keep meaning
     * only that (schema.sql).
     */
    public function testSubmissionWithoutAnAnswerAboutAPreviousUnitIsRefused(): void
    {
        $fields = $this->baseFields();
        unset($fields['previous_unit_answer']);
        $hcFields = $this->humanCheckFields();
        sleep(2);

        $response = $this->controller->submit(
            new Request('POST', '/inscriptions', [], array_merge($fields, $hcFields), [], []),
            []
        );

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('une autre unité Les Scouts', $response->getBody());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM registration_requests')->fetchColumn());
    }

    /**
     * A name typed and then corrected back to « Non » is not a claim the
     * family made. Nothing is stored for it — the browser folds the field
     * away, and a POST that carries it anyway is not trusted.
     */
    public function testAUnitNameSubmittedAlongsideNoIsNeverStored(): void
    {
        $hcFields = $this->humanCheckFields();
        sleep(2);

        $response = $this->controller->submit(
            new Request('POST', '/inscriptions', [], array_merge(
                $this->baseFields([
                    'previous_unit_answer' => 'no',
                    'previous_unit_name' => '57e Unité Saint-Michel',
                ]),
                $hcFields
            ), [], []),
            []
        );

        $this->assertSubmissionAccepted($response);
        $request = (new RegistrationRequestRepository($this->pdo, $this->encryption))->findById(1);
        $this->assertNotNull($request);
        $this->assertSame('no', $request->previousUnitAnswer);
        $this->assertFalse($request->hasPreviousUnit());
        $this->assertNull($request->previousUnitName);
    }

    /**
     * The question and its follow-up are both on the public page, and the
     * follow-up is VISIBLE in the HTML: registration-public-form.js folds
     * it away, so a browser running no JavaScript keeps a form a family
     * can complete.
     */
    public function testPublicFormAsksAboutAPreviousUnitWithoutJavaScript(): void
    {
        $body = $this->controller->index(new Request('GET', '/inscriptions', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('name="previous_unit_answer"', $body);
        $this->assertStringContainsString('Déjà membre d&#039;une autre unité Les Scouts ?', $body);
        $this->assertStringContainsString('id="previous-unit-name-zone"', $body);
        $this->assertStringContainsString('name="previous_unit_name"', $body);
        $this->assertStringNotContainsString('id="previous-unit-name-zone" class="d-none"', $body);
    }

    public function testDesiredSectionMustMatchTheBirthDateDerivedBranch(): void
    {
        $hcFields = $this->humanCheckFields();
        sleep(2);

        // Target year is next year (2027-2028) => reference year 2027, its
        // start year (Core\Member\MemberYearService::
        // referenceYearFromScoutYearLabel()). birth_date 2021-06-01 =>
        // age 6 => Baladins (entry age 6). Submitting Louveteaux's section
        // for a Baladins-age child must be silently dropped to "no
        // preference" rather than trusted.
        $response = $this->controller->submit(
            new Request('POST', '/inscriptions', [], array_merge(
                $this->baseFields(['birth_date' => '2021-06-01']),
                $hcFields,
                ['desired_section_id' => (string) $this->louveteauxSectionId]
            ), [], []),
            []
        );

        $this->assertSubmissionAccepted($response);
        $row = $this->pdo->query('SELECT desired_section_id FROM registration_requests ORDER BY id DESC LIMIT 1')->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotSame((string) $this->louveteauxSectionId, (string) $row['desired_section_id']);
    }

    public function testSiblingIdsAreIgnoredWhenNotIdentified(): void
    {
        $memberId = RegistrationTestHelper::insertMember($this->pdo, 'M1');
        $hcFields = $this->humanCheckFields();
        sleep(2);

        $response = $this->controller->submit(
            new Request('POST', '/inscriptions', [], array_merge(
                $this->baseFields(),
                $hcFields,
                ['sibling_member_ids' => [(string) $memberId]]
            ), [], []),
            []
        );

        $this->assertSubmissionAccepted($response);
        $requestId = (int) $this->pdo->query('SELECT id FROM registration_requests ORDER BY id DESC LIMIT 1')->fetchColumn();
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM registration_request_siblings WHERE registration_request_id = ' . $requestId)->fetchColumn());
    }

    /**
     * An identified visitor may only declare members their OWN email is
     * linked to — the very list the form offered as checkboxes. A forged id
     * pointing at somebody else's child used to be inserted as-is, turning
     * into a fabricated "fratrie" shown with name and section to the staff
     * on the Passage page and on the fiche.
     */
    public function testSiblingIdsOutsideTheVisitorsOwnMembersAreDropped(): void
    {
        $email = 'parent@example.com';
        $ownMemberId = $this->insertLinkedMember($email, 'OWN1', 'Ana', 'Dupont');
        $strangerMemberId = RegistrationTestHelper::insertMember($this->pdo, 'STRANGER1');

        // No human-check fields: HumanCheckService::verify() short-circuits
        // for an identified session ("aucune des trois barrières ne
        // s'applique"), and the form doesn't render them for one either.
        AuthSession::login(1, $email, 'identified');

        $this->controller->submit(
            new Request('POST', '/inscriptions', [], array_merge(
                $this->baseFields(),
                ['sibling_member_ids' => [(string) $ownMemberId, (string) $strangerMemberId]]
            ), [], []),
            []
        );

        $requestId = (int) $this->pdo->query('SELECT id FROM registration_requests ORDER BY id DESC LIMIT 1')->fetchColumn();
        $linked = $this->pdo->query(
            'SELECT member_id FROM registration_request_siblings WHERE registration_request_id = ' . $requestId
        )->fetchAll(\PDO::FETCH_COLUMN);

        $this->assertSame([$ownMemberId], array_map('intval', $linked));
    }

    /**
     * A sibling id that no longer matches any member must not take the whole
     * submission down with it: it used to violate fk_rrs_member and surface
     * as a 500 *after* the request row had been inserted, leaving a request
     * in base whose family never received the receipt email.
     */
    public function testUnknownSiblingIdDoesNotBreakTheSubmission(): void
    {
        AuthSession::login(1, 'parent@example.com', 'identified');

        $response = $this->controller->submit(
            new Request('POST', '/inscriptions', [], array_merge(
                $this->baseFields(),
                ['sibling_member_ids' => ['999999']]
            ), [], []),
            []
        );

        $this->assertSubmissionAccepted($response);
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM registration_requests')->fetchColumn());
    }

    // ── The confirmation is a GET (POST-redirect-GET) ───────────────────

    public function testTheConfirmationPageNamesTheChildAndIsReachableTwice(): void
    {
        $hcFields = $this->humanCheckFields();
        sleep(2);
        $this->controller->submit(
            new Request('POST', '/inscriptions', [], array_merge($this->baseFields(), $hcFields), [], []),
            []
        );

        // Twice, deliberately: reloading a confirmation must confirm
        // again. That is the whole reason the page is a GET — and what
        // rendering it as the POST's own response made impossible without
        // the browser re-posting the form.
        foreach ([1, 2] as $visit) {
            $response = $this->controller->submitted(new Request('GET', '/inscriptions/envoyee', [], [], [], []), []);

            $this->assertSame(200, $response->getStatusCode(), "visit {$visit}");
            $this->assertStringContainsString('Demande envoyée', $response->getBody());
            $this->assertStringContainsString('Léa', $response->getBody());
        }

        // And no second request was created by any of it.
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM registration_requests')->fetchColumn());
    }

    public function testTheConfirmationPageWithNothingToConfirmGoesBackToTheForm(): void
    {
        // A bookmark, a shared link, a tab reopened tomorrow. « Merci ! »
        // for a request that may belong to somebody else's browser is
        // worse than the registration page.
        $response = $this->controller->submitted(new Request('GET', '/inscriptions/envoyee', [], [], [], []), []);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/inscriptions', $response->getHeaders()['Location'] ?? null);
    }

    public function testAStaleConfirmationExpiresRatherThanLingering(): void
    {
        RegistrationSubmissionReceipt::remember('Léa', 42, time() - 7200);

        $this->assertNull(RegistrationSubmissionReceipt::read());
        $this->assertSame(
            302,
            $this->controller->submitted(new Request('GET', '/inscriptions/envoyee', [], [], [], []), [])->getStatusCode()
        );
    }

    private function insertLinkedMember(string $email, string $deskId, string $firstName, string $lastName): int
    {
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('{$deskId}')");
        $memberId = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, email_encrypted, email_blind_index)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $memberId, $this->publicYearId,
            $this->encryption->encrypt($firstName, 'member_years.first_name'), $this->encryption->encrypt($lastName, 'member_years.last_name'),
            $this->encryption->encrypt($email, 'member_years.email'), $this->encryption->blindIndex(strtolower($email), 'email'),
        ]);

        return $memberId;
    }

    /**
     * Desk-imported names are frequently stored ALL CAPS — every other
     * screen in the app (trombinoscope, staffs...) shows them through
     * |normalize_name (Core\Service\TextNormalizerService), and the
     * sibling checkbox list on this form must match that same convention
     * rather than exposing the raw stored casing.
     */
    public function testSiblingCandidateNamesAreDisplayedNormalized(): void
    {
        $email = 'parent@example.com';
        $blindIndex = $this->encryption->blindIndex(strtolower($email), 'email');
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('SIB1')");
        $memberId = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, email_encrypted, email_blind_index)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $memberId, $this->publicYearId,
            $this->encryption->encrypt('MARTIN', 'member_years.first_name'), $this->encryption->encrypt('VAN DEN BERG', 'member_years.last_name'),
            $this->encryption->encrypt($email, 'member_years.email'), $blindIndex,
        ]);

        AuthSession::login(1, $email, 'identified');

        $response = $this->controller->index(new Request('GET', '/inscriptions', [], [], [], []), []);

        $this->assertStringContainsString('Martin van den Berg', $response->getBody());
        $this->assertStringNotContainsString('MARTIN VAN DEN BERG', $response->getBody());
    }

    /**
     * The birth-date branch preview reuses birth_year_slots (Service\
     * SlotService::birthYearSlotsForPublic(), the same year-in-branch +
     * waitlist-tier data derived from the same age-bracket configuration
     * used elsewhere on the page) — confirms the JS gets real
     * server-computed data for this exact target year, rather than a
     * stale or hardcoded copy.
     */
    public function testBirthDateFieldExposesBranchDataForTheDynamicPreview(): void
    {
        $response = $this->controller->index(new Request('GET', '/inscriptions', [], [], [], []), []);
        $body = $response->getBody();

        $this->assertStringContainsString('id="birth-date-branch-hint"', $body);
        $this->assertStringContainsString('"branch_label":"Baladins"', $body);
        $this->assertStringContainsString('"branch_label":"Louveteaux"', $body);
        $this->assertStringContainsString('"year_in_branch"', $body);
    }

    /**
     * When the waitlist display setting is on, the public page must expose
     * each birth year's level (yes/maybe/no) both in the static
     * "nés en..." grid and in the JS data feeding the dynamic hint — but
     * never the raw capacity/projected/accepted counts behind it (those
     * are staff-only, shown on /config/inscriptions).
     */
    public function testBirthYearSlotsIncludeThePublicLevelWhenEnabled(): void
    {
        $this->settingService->set('registration_waitlist_enabled', '1', 'registration');
        $capacityRepository = new SlotCapacityRepository($this->pdo);
        $capacityRepository->upsert($this->baladinsId, 1, 0);

        $response = $this->controller->index(new Request('GET', '/inscriptions', [], [], [], []), []);
        $body = $response->getBody();

        $this->assertStringContainsString('"level":"no"', $body);
        $this->assertStringNotContainsString('"capacity"', $body);
        $this->assertStringNotContainsString('"accepted"', $body);
    }

    /**
     * @return array<string, array{int, string, string}>
     */
    public static function publicLevelCases(): array
    {
        return [
            // accepted requests against 10 places, threshold « Oui », level
            '70 % is still Disponible' => [7, '70', 'yes'],
            'just over 70 % is Limitée' => [8, '70', 'maybe'],
            'every place taken is still Limitée' => [10, '70', 'maybe'],
            'over capacity is Complet' => [11, '70', 'no'],
            'the same 80 % under « Oui jusqu\'à 80 % » is Disponible' => [8, '80', 'yes'],
        ];
    }

    /**
     * The level a family reads (Disponible / Limitée / Complet) is the
     * occupancy read through EXACTLY the thresholds the chief sets for the
     * recommendation — « Oui jusqu'à … % », « Peut-être jusqu'à … % » —
     * bound included.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('publicLevelCases')]
    public function testThePublicLevelReadsTheSameThresholdsAsTheRecommendation(
        int $accepted,
        string $yesPercent,
        string $expectedLevel
    ): void {
        $this->settingService->set('registration_waitlist_enabled', '1', 'registration');
        $this->settingService->set('registration_threshold_yes_percent', $yesPercent, 'registration');
        (new SlotCapacityRepository($this->pdo))->upsert($this->baladinsId, 1, 10);
        $targetYearId = (new \Core\Config\ScoutYearService($this->pdo))->ensureYear('2027-2028');
        $requests = new RegistrationRequestRepository($this->pdo, $this->encryption);
        for ($i = 0; $i < $accepted; $i++) {
            // Born 2021: six in 2027, Baladins 1st year.
            $created = $requests->create($targetYearId, [
                'parent_name' => 'P', 'child_last_name' => 'L', 'child_first_name' => 'Enfant' . $i,
                'gender' => 'F', 'birth_date' => '2021-06-01', 'street' => 'S', 'number' => '1',
                'postal_code' => '1000', 'city' => 'V', 'email' => 'famille' . $i . '@example.com',
                'phone1' => '000', 'phone2' => null, 'remarks' => null,
            ], null, []);
            $requests->updateStatus($created['id'], 'accepted', null);
        }

        $body = $this->controller->index(new Request('GET', '/inscriptions', [], [], [], []), [])->getBody();

        $this->assertStringContainsString(
            '"birth_year":2021,"age_branch_id":' . $this->baladinsId
                . ',"branch_label":"Baladins","year_in_branch":1,"level":"' . $expectedLevel . '"',
            $body
        );
    }

    /**
     * The "nés en..." grid shows each year's availability inline (one
     * readable badge per year) instead of a separate "Disponibilité des
     * places" summary section — the summary section must be gone entirely
     * once the per-year info carries the same content.
     */
    public function testWaitlistInfoIsShownInlinePerYearNotAsASeparateSection(): void
    {
        $this->settingService->set('registration_waitlist_enabled', '1', 'registration');
        $capacityRepository = new SlotCapacityRepository($this->pdo);
        $capacityRepository->upsert($this->baladinsId, 1, 0);
        $capacityRepository->upsert($this->louveteauxId, 1, 999);

        $response = $this->controller->index(new Request('GET', '/inscriptions', [], [], [], []), []);
        $body = $response->getBody();

        $this->assertStringNotContainsString('Disponibilité des places', $body);
        $this->assertStringContainsString('>Complet<', $body);
        $this->assertStringContainsString('>Disponible<', $body);
    }

    /**
     * The card's own title switches between the plain "Année scoute..."
     * heading and "Disponibilités..." depending on whether the waitlist
     * display is on — the "Disponibilités" framing only makes sense once
     * there's actually a per-year availability badge to look at.
     */
    public function testCardTitleReflectsWaitlistSetting(): void
    {
        $responseDisabled = $this->controller->index(new Request('GET', '/inscriptions', [], [], [], []), []);
        $this->assertStringContainsString('Année scoute 2027-2028</h2>', $responseDisabled->getBody());
        $this->assertStringNotContainsString('Disponibilités', $responseDisabled->getBody());

        $this->settingService->set('registration_waitlist_enabled', '1', 'registration');
        $responseEnabled = $this->controller->index(new Request('GET', '/inscriptions', [], [], [], []), []);
        $this->assertStringContainsString('Disponibilités 2027-2028</h2>', $responseEnabled->getBody());
    }

    /**
     * Issue #843: the recommendation is the staff's alone. The public form
     * shows a level per birth year — « Disponible », « Limitée »,
     * « Complet » — and nothing about any request: not its recommendation,
     * not its explanation, not why an earlier one was refused.
     */
    public function testThePublicFormNeverShowsARequestsRecommendation(): void
    {
        $this->settingService->set('registration_waitlist_enabled', '1', 'registration');
        (new SlotCapacityRepository($this->pdo))->upsert($this->baladinsId, 1, 10);
        $scoutYears = new ScoutYearService($this->pdo);
        $pastYearId = $scoutYears->ensureYear('2025-2026');
        $targetYearId = $scoutYears->ensureYear('2027-2028');
        $requests = new RegistrationRequestRepository($this->pdo, $this->encryption);
        $fields = [
            'parent_name' => 'P', 'child_last_name' => 'Mertens', 'child_first_name' => 'Lucas',
            'gender' => 'H', 'birth_date' => '2021-06-01', 'street' => 'S', 'number' => '1',
            'postal_code' => '1000', 'city' => 'V', 'email' => 'mertens@example.com',
            'phone1' => '000', 'phone2' => null, 'remarks' => null,
        ];
        $old = $requests->create($pastYearId, $fields, null, [])['id'];
        $requests->updateStatus($old, 'refused', new \DateTimeImmutable(), 'no_room');
        $pending = $requests->create($targetYearId, $fields, null, [])['id'];

        $service = new \Modules\Registration\Service\RecommendationService(
            $requests,
            RegistrationTestHelper::slotService($this->pdo, $this->encryption, $this->settingService),
            new AgeBracketRepository($this->pdo),
            $scoutYears,
            new ScoutYearResolver($scoutYears, $this->settingService, new MemberYearRepository($this->pdo)),
            new \Modules\Registration\Service\PriorityOrderService($this->settingService)
        );
        $explanation = $service->forYear($targetYearId)[$pending]->explanation ?? '';
        $this->assertStringContainsString('ancienne demande restée sans place (2025-2026)', $explanation);

        $body = (string) $this->controller->index(new Request('GET', '/inscriptions', [], [], [], []), [])->getBody();

        $this->assertStringContainsString('>Disponible<', $body, 'the level per birth year is there');
        $this->assertStringNotContainsString($explanation, $body);
        $staffOnly = ['Toujours Oui', 'Classement favorisé', 'restée sans place', 'Pas de place', 'no_room'];
        foreach ($staffOnly as $text) {
            $this->assertStringNotContainsString($text, $body);
        }
        $this->assertStringNotContainsString('recommandation', mb_strtolower($body));
    }

    /**
     * Issue #2144: a double tap is one request, one receipt and one alert.
     * The second send carries the same human-check token, which the first
     * has already used: it must not be judged again.
     */
    public function testTheSameSendTwiceIsOneRequestAndOneReceipt(): void
    {
        $body = $this->baseFields(['creation_token' => \Core\Creation\CreationToken::draw()]);
        $body += $this->humanCheckFields();
        sleep(2);

        $this->assertSubmissionAccepted($this->send($body));
        $mails = $this->sentMails;
        $this->assertGreaterThan(0, $mails);
        \Modules\Registration\Service\RegistrationSubmissionReceipt::forget();
        $this->assertSubmissionAccepted($this->send($body));

        $this->assertSame(1, $this->requestCount());
        $this->assertSame($mails, $this->sentMails, 'the family is written to once');
        $confirmation = $this->controller->submitted(new Request('GET', '/inscriptions/envoyee', [], [], [], []), []);
        $this->assertStringContainsString('Léa', $confirmation->getBody());
    }

    public function testARefusedRequestIsCorrectedAndSentAgainWithTheSameToken(): void
    {
        AuthSession::login(1, 'parent@example.com', 'identified');
        $token = \Core\Creation\CreationToken::draw();

        $refused = $this->send($this->baseFields(['creation_token' => $token, 'child_first_name' => '']));
        $this->assertSame(422, $refused->getStatusCode());

        $this->assertSubmissionAccepted($this->send($this->baseFields(['creation_token' => $token])));
        $this->assertSame(1, $this->requestCount());
    }

    /**
     * The request is filed, then its e-mail breaks the page: the family that
     * tries again is led to its request, never given a second one.
     */
    public function testAFailureAfterTheRequestIsFiledNeverMakesASecondOne(): void
    {
        AuthSession::login(1, 'parent@example.com', 'identified');
        $body = $this->baseFields(['creation_token' => \Core\Creation\CreationToken::draw()]);
        $this->mailBreaks = true;
        try {
            $this->send($body);
            $this->fail('the failure must reach the caller');
        } catch (\LogicException) {
        }

        $this->mailBreaks = false;
        $this->assertSubmissionAccepted($this->send($body));
        $this->assertSame(1, $this->requestCount());
    }

    /** The token belongs to the browser session: another family's is another request. */
    public function testTheSameTokenFromAnotherSessionIsAnotherRequest(): void
    {
        AuthSession::login(1, 'parent@example.com', 'identified');
        $token = \Core\Creation\CreationToken::draw();
        $this->assertSubmissionAccepted($this->send($this->baseFields(['creation_token' => $token])));

        $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
        $this->assertSubmissionAccepted($this->send($this->baseFields(['creation_token' => $token])));
        $this->assertSame(2, $this->requestCount());
    }

    /** @param array<string, mixed> $body */
    private function send(array $body): \Core\Http\Response
    {
        return $this->controller->submit(new Request('POST', '/inscriptions', [], $body, [], []), []);
    }

    private function requestCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM registration_requests')->fetchColumn();
    }
}
