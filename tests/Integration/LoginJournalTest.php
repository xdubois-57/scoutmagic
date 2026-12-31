<?php

declare(strict_types=1);

namespace Tests\Integration;

use Core\Config\ScoutYearService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Http\Controller\AuthController;
use Core\Http\Request;
use Core\Http\Response;
use Core\Import\MemberYearRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Privacy\Policy\PolicyAcknowledgementRepository;
use Core\Privacy\Policy\PrivacyPolicyVersion;
use Core\Privacy\Policy\PrivacyPolicyVersionRepository;
use Core\Privacy\PrivacyPolicyService;
use Core\Member\MemberEmailRepository;
use Core\ScoutYear\AuthorizationYearService;
use Core\ScoutYear\ScoutYearResolver;
use Core\Security\AuthService;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\EncryptionService;
use Core\Security\LoginThrottler;
use Core\Security\PasskeyRejection;
use Core\Security\PasswordAuthMethod;
use Core\Security\PendingMagicLink;
use Core\Security\RoleResolver;
use Core\Security\UserAccountRepository;
use Core\Security\WebAuthnCredentialRepository;
use Core\Security\WebAuthnService;
use Core\View\EditableContentRepository;
use Core\View\EditableContentService;
use Core\View\RgpdContentService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Core\Mail\Template\EmailTemplateRendererFactory;
use Tests\DatabaseTestHelper;
use Tests\RequestWithInput;
use Tests\SessionGenerationFixture;
use Tests\TestTwig;

/**
 * « Qui s'est connecté ? » and « pourquoi X n'arrive pas à se connecter ? »
 * have one answer per login, whatever the method (issue #1458).
 *
 * The three methods used to leave three different traces: the magic link
 * and the password wrote `login_success` as soon as the credential checked
 * out — before the active-member gate, so a former member refused at the
 * door read as a success —, the passkey wrote nothing at all, and only the
 * magic link stamped `last_login_at`, so the usage statistics counted an
 * animateur who signs in every week by password as inactive.
 *
 * Driven end to end through the real controller, services and login gate,
 * because each defect lived in the seam between a service and the
 * controller: a test of either alone would not see it.
 */
#[Group('database')]
class LoginJournalTest extends TestCase
{
    private const MEMBER = 'animateur@test.com';
    private const FORMER = 'ancien@test.com';
    private const PASSWORD = 'Un mot de passe solide 42';
    private const AUTHENTICATION_FAILED = ['success' => false, 'error' => 'L\'authentification a échoué.'];
    private const POLICY_IN_FORCE = '<p>La politique en vigueur.</p>';
    private const NO_ACTIVE_MEMBER = 'Aucun membre actif n\'est associé à cette adresse email. '
        . 'Contactez un(e) responsable de l\'unité.';

    private \PDO $pdo;
    private EncryptionService $encryption;
    private AuthController $controller;
    private WebAuthnCredentialRepository $credentialRepo;
    private int $scoutYearId;
    private int $memberAccountId;
    private int $formerAccountId;
    /** @var array{to: string, body: string}|null */
    private ?array $sentMail = null;
    private string $matchCode = '';
    private string $pollToken = '';

    protected function setUp(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $_SESSION = [];
        // This browser declined « Connectez-vous d'un geste » (#2261, D15):
        // these tests are about the journal, so a sign-in goes straight on.
        // AuthControllerPasskeyOfferTest covers the offer itself.
        $_COOKIE[\Core\Security\PasskeyOfferCookie::NAME] = 'never';
        $this->startTestSession();

        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        [$label, $yearStart, $yearEnd] = DatabaseTestHelper::scoutYear();
        $this->pdo->exec(
            "INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES ('{$label}', '{$yearStart}', '{$yearEnd}', 1)"
        );
        $this->scoutYearId = (int) $this->pdo->lastInsertId();

        $connection = Connection::withPdo($this->pdo);
        $userRepo = new UserAccountRepository($this->pdo, $this->encryption);
        $memberEmailRepo = new MemberEmailRepository($this->pdo, $this->encryption);
        $memberYearRepo = new MemberYearRepository($this->pdo);
        $journal = new JournalService(new JournalRepository($this->pdo));

        // An animateur of the unit, and a former member whose account is
        // still there but whose address no member carries any more.
        $this->memberAccountId = $userRepo->create(self::MEMBER, false)->id;
        $this->createMember('ANIMATEUR', self::MEMBER);
        $this->formerAccountId = $userRepo->create(self::FORMER, false)->id;
        $hash = password_hash(self::PASSWORD, PASSWORD_DEFAULT);
        $userRepo->updatePasswordHash($this->memberAccountId, $hash);
        $userRepo->updatePasswordHash($this->formerAccountId, $hash);

        $mailService = $this->createStub(MailService::class);
        $mailService->method('send')->willReturnCallback(
            function (string $to, string $subject, string $bodyHtml, string $bodyText): void {
                $this->sentMail = ['to' => $to, 'body' => $bodyText !== '' ? $bodyText : $bodyHtml];
            }
        );

        $twig = TestTwig::create();
        $twig->addGlobal('site_name', 'Test Unit');
        $twig->addGlobal('is_authenticated', false);
        $twig->addGlobal('current_user_email', null);
        $twig->addGlobal('current_user_role', 'public');
        $twig->addGlobal('cookie_consent_given', true);

        $authService = new AuthService(
            $connection,
            $this->encryption,
            $mailService,
            EmailTemplateRendererFactory::overTestDatabase($this->pdo, $twig),
            'https://example.test',
            'Test Unit'
        );
        $authService->setJournalService($journal);

        $passwordAuth = new PasswordAuthMethod($userRepo, $this->encryption, new LoginThrottler($connection, $this->encryption));
        $passwordAuth->setJournalService($journal);

        $this->credentialRepo = new WebAuthnCredentialRepository($this->pdo);
        $webAuthn = new WebAuthnService($this->credentialRepo, $userRepo, 'localhost', 'Test Unit', 'https://localhost');
        $webAuthn->setJournalService($journal);

        $this->controller = new AuthController(
            $twig,
            $authService,
            SessionGenerationFixture::forPdo($this->pdo),
            new RoleResolver($memberYearRepo, $this->encryption, $this->pdo, $memberEmailRepo),
            new ScoutYearResolver(
                new ScoutYearService($this->pdo),
                new SettingService(new SettingRepository($this->pdo)),
                $memberYearRepo
            ),
            null,
            // The real login gate, judged over the set of years as in
            // production.
            new AuthorizationYearService(
                new ScoutYearService($this->pdo),
                new SettingService(new SettingRepository($this->pdo))
            )
        );
        $this->controller->setPasswordAuth($passwordAuth);
        $this->controller->setWebAuthnService($webAuthn);

        // The privacy policy in force is a fixed notice here; the box's
        // version is recorded when the session opens (chantier RGPD, IT-06).
        $notice = $this->createStub(RgpdContentService::class);
        $notice->method('getDefaultContent')->willReturn(self::POLICY_IN_FORCE);
        $this->controller->setPrivacyPolicy(new PrivacyPolicyService(
            new SettingService(new SettingRepository($this->pdo)),
            new EditableContentService(new EditableContentRepository($this->pdo)),
            $notice,
            new PrivacyPolicyVersionRepository($this->pdo),
            new PolicyAcknowledgementRepository($this->pdo, $this->encryption),
            $journal
        ));
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        $_POST = [];
        unset($_COOKIE[\Core\Security\PasskeyOfferCookie::NAME]);
    }

    // ---------------------------------------------------------------
    // Magic link
    // ---------------------------------------------------------------

    /**
     * The same-phone flow: the button signs this session in, and its own
     * poll — the tab still waiting — must not write the login a second time.
     */
    public function testAMagicLinkConfirmedInTheSessionThatAskedIsOneLogin(): void
    {
        $id = $this->requestLink(self::MEMBER);

        $this->confirm($id, null);
        $this->assertTrue(AuthSession::isAuthenticated());
        $this->assertTrue($this->poll($id));

        $this->assertSame([['magic_link', $this->memberAccountId]], $this->lines('login_success'));
        $this->assertNotNull($this->lastLoginAt($this->memberAccountId));
        $this->assertNoAddressInTheJournal();
    }

    /**
     * Confirmed from another browser, the login happens when the window
     * that asked collects the link — and not before: a link confirmed and
     * never collected opened no session, and is no login.
     */
    public function testAMagicLinkConfirmedElsewhereIsALoginWhenThePollOpensTheSession(): void
    {
        $id = $this->requestLink(self::MEMBER);
        $requestingSession = $_SESSION;

        $_SESSION = [];
        $this->assertStringContainsString('Connexion confirmée', $this->confirm($id, $this->matchCode)->getBody());
        $this->assertSame([], $this->lines('login_success'), 'confirming is not logging in');
        $this->assertNull($this->lastLoginAt($this->memberAccountId));

        $_SESSION = $requestingSession;
        $this->assertTrue($this->poll($id));
        $this->assertTrue(AuthSession::isAuthenticated());

        $this->assertSame([['magic_link', $this->memberAccountId]], $this->lines('login_success'));
        $this->assertNotNull($this->lastLoginAt($this->memberAccountId));
        $this->assertNoAddressInTheJournal();
    }

    public function testAMagicLinkForAFormerMemberIsARefusalNotALogin(): void
    {
        $id = $this->requestLink(self::FORMER);

        $page = $this->confirm($id, null);

        $this->assertStringContainsString('Aucun membre actif', $page->getBody());
        $this->assertFalse(AuthSession::isAuthenticated());
        $this->assertSame([], $this->lines('login_success'));
        $this->assertSame([['magic_link', $this->formerAccountId]], $this->lines('login_refused_no_active_member'));
        $this->assertNull($this->lastLoginAt($this->formerAccountId));

        // The waiting tab is told, and refuses nothing a second time.
        $this->poll($id);
        $this->assertCount(1, $this->lines('login_refused_no_active_member'));
        $this->assertNoAddressInTheJournal();
    }

    /**
     * Confirmed from another browser, the confirmation page says « aucun
     * membre actif » to whoever pressed it; the refusal is the window that
     * asked being turned away, and is written once, by its poll.
     */
    public function testAMagicLinkForAFormerMemberConfirmedElsewhereIsRefusedOnceByThePoll(): void
    {
        $id = $this->requestLink(self::FORMER);
        $requestingSession = $_SESSION;

        $_SESSION = [];
        $this->assertStringContainsString('Aucun membre actif', $this->confirm($id, $this->matchCode)->getBody());
        $this->assertSame([], $this->lines('login_refused_no_active_member'));

        $_SESSION = $requestingSession;
        $this->poll($id);

        $this->assertFalse(AuthSession::isAuthenticated());
        $this->assertSame([], $this->lines('login_success'));
        $this->assertSame([['magic_link', $this->formerAccountId]], $this->lines('login_refused_no_active_member'));
        $this->assertNoAddressInTheJournal();
    }

    /**
     * « Confirmez votre identité » (issue #1115) by a link opened on
     * another device: the poll renews the signed-in session's proof, and
     * that is the one line — the confirmation wrote none.
     */
    /**
     * A link asked from a signed-in session names the account that asked
     * (issue #1536); one asked anonymously names nobody.
     */
    public function testTheLinkRequestJournalsTheSignedInAccountThatAskedAndNobodyOtherwise(): void
    {
        $this->requestLink(self::MEMBER);
        AuthSession::login($this->memberAccountId, self::MEMBER, 'identified');
        $this->requestLink(self::MEMBER);

        $accounts = $this->pdo->query(
            "SELECT user_account_id FROM event_log WHERE event_type = 'magic_link_requested' ORDER BY id"
        )->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame([null, $this->memberAccountId], array_map(
            static fn(mixed $id): ?int => $id === null ? null : (int) $id,
            $accounts
        ));
    }

    public function testASignedInSessionReconfirmingByALinkOpenedElsewhereIsOneLogin(): void
    {
        AuthSession::login($this->memberAccountId, self::MEMBER, 'identified');
        $_SESSION['_auth']['authenticated_at'] = time() - 3600;
        $id = $this->requestLink(self::MEMBER);
        $requestingSession = $_SESSION;

        $_SESSION = [];
        $this->confirm($id, $this->matchCode);
        $this->assertSame([], $this->lines('login_success'));

        $_SESSION = $requestingSession;
        $this->assertTrue($this->poll($id));

        $this->assertTrue(\Core\Security\RecentAuthentication::isRecent());
        $this->assertSame([['magic_link', $this->memberAccountId]], $this->lines('login_success'));
        $this->assertNoAddressInTheJournal();
    }

    /**
     * The race: the session that asked is signed out — another tab, « Déconnecter
     * partout » — between the confirmation and its poll. The stamp is not written
     * (markAuthenticatedNow() answers false), so neither is a login.
     */
    public function testAReconfirmationWhoseSessionWasSignedOutMeanwhileIsNoLogin(): void
    {
        AuthSession::login($this->memberAccountId, self::MEMBER, 'identified');
        $id = $this->requestLink(self::MEMBER);
        $requestingSession = $_SESSION;

        $_SESSION = [];
        $this->confirm($id, $this->matchCode);

        // The poll's request read the session while it was still signed in;
        // another request then signed it out in the store.
        $_SESSION = $requestingSession;
        $sessionId = (string) session_id();
        session_write_close();
        session_id($sessionId);
        session_start();
        $_SESSION = [];
        session_write_close();
        $_SESSION = $requestingSession;

        $this->poll($id);

        $this->assertFalse(AuthSession::isAuthenticated());
        $this->assertSame([], $this->lines('login_success'));
        $this->assertNull($this->lastLoginAt($this->memberAccountId));
    }

    /** The same, confirmed in this very browser with the code: the button is the login, the poll adds nothing. */
    public function testASignedInSessionReconfirmingInTheSameBrowserIsOneLogin(): void
    {
        AuthSession::login($this->memberAccountId, self::MEMBER, 'identified');
        $id = $this->requestLink(self::MEMBER);

        $this->confirm($id, $this->matchCode);
        $this->assertTrue($this->poll($id));

        $this->assertSame([['magic_link', $this->memberAccountId]], $this->lines('login_success'));
    }

    // ---------------------------------------------------------------
    // Password
    // ---------------------------------------------------------------

    public function testAPasswordLoginIsJournaledWithItsMethodAndStampsTheLastLogin(): void
    {
        $answer = $this->json($this->passwordLogin(self::MEMBER));

        $this->assertSame(['success' => true, 'redirect' => '/'], $answer);
        $this->assertSame([['password', $this->memberAccountId]], $this->lines('login_success'));
        $this->assertNotNull($this->lastLoginAt($this->memberAccountId), 'the usage statistics count this login');
        $this->assertNoAddressInTheJournal();
    }

    public function testARightPasswordForAFormerMemberIsARefusalNotALogin(): void
    {
        $answer = $this->json($this->passwordLogin(self::FORMER));

        $this->assertSame(['success' => false, 'error' => self::NO_ACTIVE_MEMBER], $answer);
        $this->assertFalse(AuthSession::isAuthenticated());
        $this->assertSame([], $this->lines('login_success'));
        $this->assertSame([['password', $this->formerAccountId]], $this->lines('login_refused_no_active_member'));
        $this->assertNull($this->lastLoginAt($this->formerAccountId));
        $this->assertNoAddressInTheJournal();
    }

    public function testAWrongPasswordIsNeitherALoginNorARefusal(): void
    {
        $request = $this->passwordRequest(self::MEMBER, 'pas le bon');

        $this->assertSame(
            ['success' => false, 'error' => 'Identifiants invalides.'],
            $this->json($this->controller->loginWithPassword($request, []))
        );
        $this->assertSame([], $this->lines('login_success'));
        $this->assertSame([], $this->lines('login_refused_no_active_member'));
    }

    // ---------------------------------------------------------------
    // Passkey
    // ---------------------------------------------------------------

    public function testAPasskeyLoginIsJournaledWithItsMethodAndStampsTheLastLogin(): void
    {
        $key = $this->registerPasskey($this->memberAccountId);

        $answer = $this->json($this->passkeyLogin($this->assertion($key, signCount: 1)));

        $this->assertSame(['success' => true, 'redirect' => '/'], $answer);
        $this->assertSame([['passkey', $this->memberAccountId]], $this->lines('login_success'));
        $this->assertNotNull($this->lastLoginAt($this->memberAccountId), 'the usage statistics count this login');
        $this->assertSame([], $this->lines('passkey_assertion_rejected'));
        $this->assertNoAddressInTheJournal();
    }

    public function testAValidPasskeyOfAFormerMemberIsARefusalNotALogin(): void
    {
        $key = $this->registerPasskey($this->formerAccountId);

        $answer = $this->json($this->passkeyLogin($this->assertion($key, signCount: 1)));

        $this->assertSame(['success' => false, 'error' => self::NO_ACTIVE_MEMBER], $answer);
        $this->assertFalse(AuthSession::isAuthenticated());
        $this->assertSame([], $this->lines('login_success'));
        $this->assertSame([['passkey', $this->formerAccountId]], $this->lines('login_refused_no_active_member'));
        $this->assertNull($this->lastLoginAt($this->formerAccountId));
        $this->assertNoAddressInTheJournal();
    }

    /**
     * Each rejection writes its reason — and the visitor's answer is the one
     * it always was, whichever check failed.
     *
     * @return iterable<string, array{string, int, array<string, mixed>, bool}>
     */
    public static function rejectedAssertions(): iterable
    {
        yield 'unknown credential' => ['unknown', 200, self::AUTHENTICATION_FAILED, false];
        yield 'bad signature' => ['bad_signature', 200, self::AUTHENTICATION_FAILED, true];
        yield 'counter regression' => ['counter_regression', 200, self::AUTHENTICATION_FAILED, true];
        yield 'challenge mismatch' => ['challenge_mismatch', 200, self::AUTHENTICATION_FAILED, true];
        yield 'user not verified' => ['user_not_verified', 200, self::AUTHENTICATION_FAILED, true];
        yield 'no pending challenge' => ['no_challenge', 200, self::AUTHENTICATION_FAILED, false];
        yield 'expired challenge' => [
            'expired',
            200,
            ['success' => false, 'error' => 'Le délai est dépassé. Veuillez réessayer.'],
            false,
        ];
        yield 'malformed request' => ['malformed', 400, ['success' => false, 'error' => 'Requête invalide.'], false];
    }

    /**
     * @param array<string, mixed> $expectedAnswer
     */
    #[DataProvider('rejectedAssertions')]
    public function testARejectedPasskeyAssertionIsJournaledWithItsReason(
        string $case,
        int $expectedStatus,
        array $expectedAnswer,
        bool $namesTheAccount
    ): void {
        $key = $this->registerPasskey($this->memberAccountId);
        // A first login sets the stored counter to 5, which a replayed or
        // cloned key's lower counter then goes back on.
        $this->passkeyLogin($this->assertion($key, signCount: 5));
        $this->pdo->exec('DELETE FROM event_log');
        AuthSession::logout();

        $expectedReason = match ($case) {
            'unknown' => PasskeyRejection::UnknownCredential,
            'bad_signature' => PasskeyRejection::BadSignature,
            'counter_regression' => PasskeyRejection::CounterRegression,
            'challenge_mismatch' => PasskeyRejection::ChallengeMismatch,
            'user_not_verified' => PasskeyRejection::UserNotVerified,
            'no_challenge' => PasskeyRejection::NoPendingChallenge,
            'expired' => PasskeyRejection::ChallengeExpired,
            'malformed' => PasskeyRejection::MalformedRequest,
        };
        $body = match ($case) {
            'unknown' => $this->assertion(['id' => random_bytes(16)] + $key, signCount: 6),
            'bad_signature' => $this->assertion($key, signCount: 6, corruptSignature: true),
            'counter_regression' => $this->assertion($key, signCount: 3),
            'challenge_mismatch' => $this->assertion($key, signCount: 6, signedChallenge: random_bytes(32)),
            'user_not_verified' => $this->assertion($key, signCount: 6, flags: "\x01"),
            'no_challenge' => $this->assertion($key, signCount: 6, storeChallenge: false),
            'expired' => $this->assertion($key, signCount: 6, issuedAt: time() - WebAuthnService::CHALLENGE_TTL_SECONDS - 1),
            'malformed' => ['rawId' => 7, 'response' => 'abc', 'policy_acknowledged' => true],
        };

        $response = $this->passkeyLogin($body);

        $this->assertSame($expectedStatus, $response->getStatusCode());
        $this->assertSame($expectedAnswer, $this->json($response));
        $this->assertFalse(AuthSession::isAuthenticated());
        $this->assertSame(
            [[$expectedReason->value, $namesTheAccount ? $this->memberAccountId : null]],
            $this->lines('passkey_assertion_rejected', 'reason')
        );
        $this->assertSame([], $this->lines('login_success'));
        $this->assertNoAddressInTheJournal();
    }

    /**
     * A body that is not even JSON is answered 400 by the controller before
     * the service reads it — and journaled all the same, without the body.
     */
    public function testAnUnreadablePasskeyBodyIsJournaledAsMalformed(): void
    {
        $_SESSION['webauthn_auth_challenge'] = ['challenge' => base64_encode(random_bytes(32)), 'issued_at' => time()];

        $response = $this->controller->passkeyVerify(
            new RequestWithInput('POST', '/login/passkey/verify', [], [], [], [], '{"rawId":'),
            []
        );

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(['success' => false, 'error' => 'Requête invalide.'], $this->json($response));
        $this->assertSame([['malformed_request', null]], $this->lines('passkey_assertion_rejected', 'reason'));
        $context = $this->pdo->query("SELECT context FROM event_log WHERE event_type = 'passkey_assertion_rejected'")
            ->fetchColumn();
        $this->assertSame('{"reason":"malformed_request"}', $context, 'nothing of the body is kept');
        $this->assertArrayNotHasKey('webauthn_auth_challenge', $_SESSION, 'the challenge is spent');
    }

    /**
     * A sign-in never fails on a journal hiccup (CodeRabbit on #1609): the
     * session is open by the time the line is written, so a journal that
     * cannot be written leaves the login standing and the answer normal.
     *
     * @return iterable<string, array{string}>
     */
    public static function methodsWithAnAnswer(): iterable
    {
        yield 'password' => ['password'];
        yield 'passkey' => ['passkey'];
        yield 'magic link' => ['magic_link'];
    }

    #[DataProvider('methodsWithAnAnswer')]
    public function testALoginStandsWhenItsJournalLineCannotBeWritten(string $method): void
    {
        $key = $method === 'passkey' ? $this->registerPasskey($this->memberAccountId) : null;
        $linkId = $method === 'magic_link' ? $this->requestLink(self::MEMBER) : 0;
        $this->pdo->exec('DROP TABLE event_log');

        if ($method === 'magic_link') {
            $this->assertStringContainsString('continuer sur ce navigateur', $this->confirm($linkId, null)->getBody());
        } else {
            $answer = $this->json($key !== null
                ? $this->passkeyLogin($this->assertion($key, signCount: 1))
                : $this->passwordLogin(self::MEMBER));
            $this->assertSame(['success' => true, 'redirect' => '/'], $answer);
        }

        $this->assertTrue(AuthSession::isAuthenticated());
        $this->assertSame($this->memberAccountId, AuthSession::getUserAccountId());
        $this->assertNotNull($this->lastLoginAt($this->memberAccountId), 'the stamp is written before the line');
    }

    public function testARefusalIsAnsweredAsUsualWhenItsJournalLineCannotBeWritten(): void
    {
        $this->pdo->exec('DROP TABLE event_log');

        $this->assertSame(
            ['success' => false, 'error' => self::NO_ACTIVE_MEMBER],
            $this->json($this->passwordLogin(self::FORMER))
        );
        $this->assertFalse(AuthSession::isAuthenticated());
    }

    // ---------------------------------------------------------------
    // The privacy policy's acknowledgement (chantier RGPD, IT-06)
    // ---------------------------------------------------------------

    /**
     * The box carries the version the page showed; a stale one blocks
     * nothing and is what is recorded, when the session opens — with the
     * account, the address (encrypted, under the core's `email` index) and
     * the time. No journal line: the table holds it.
     */
    public function testAPasswordLoginRecordsTheVersionTheBoxCarriedEvenAStaleOne(): void
    {
        $stale = $this->archiveOlderVersion();

        $answer = $this->json($this->passwordLogin(self::MEMBER, $stale));

        $this->assertSame(['success' => true, 'redirect' => '/'], $answer);
        $this->assertSame([[$this->memberAccountId, self::MEMBER, $stale]], $this->acknowledgements());
        $this->assertSame(
            ['login_success'],
            $this->pdo->query("SELECT event_type FROM event_log WHERE event_type <> 'privacy_policy_version_created'")
                ->fetchAll(\PDO::FETCH_COLUMN),
            'one line for the login, none for the acknowledgement'
        );
        $this->assertNoAddressInTheJournal();
    }

    /** A box from a page older than the versions (« true », « 1 ») stands for the version in force. */
    public function testAPasskeyLoginWithABoxThatNamesNoVersionRecordsTheVersionInForce(): void
    {
        $key = $this->registerPasskey($this->memberAccountId);

        $this->json($this->passkeyLogin($this->assertion($key, signCount: 1)));

        $this->assertSame([[$this->memberAccountId, self::MEMBER, $this->versionInForce()]], $this->acknowledgements());
    }

    /** Nor can a forged version that names none be recorded: the version in force is. */
    public function testAVersionThatDoesNotExistIsRecordedAsTheVersionInForce(): void
    {
        $this->json($this->passwordLogin(self::MEMBER, '0123456789ab'));

        $this->assertSame([[$this->memberAccountId, self::MEMBER, $this->versionInForce()]], $this->acknowledgements());
    }

    /**
     * For a magic link, the version travels in the link's row: nothing is
     * recorded when the link is asked for, nor when it is confirmed in
     * another browser, but when the window that asked opens its session.
     */
    public function testAMagicLinkCarriesTheVersionInItsRowUntilThePollOpensTheSession(): void
    {
        $stale = $this->archiveOlderVersion();
        $id = $this->requestLink(self::MEMBER, $stale);
        $requestingSession = $_SESSION;

        $this->assertSame($stale, $this->pdo->query('SELECT policy_version FROM magic_links WHERE id = ' . $id)->fetchColumn());
        $_SESSION = [];
        $this->confirm($id, $this->matchCode);
        $this->assertSame([], $this->acknowledgements(), 'confirming is not opening a session');

        $_SESSION = $requestingSession;
        $this->assertTrue($this->poll($id));

        $this->assertSame([[$this->memberAccountId, self::MEMBER, $stale]], $this->acknowledgements());
    }

    /** Confirmed in the session that asked, the button opens the session and records it, once. */
    public function testAMagicLinkConfirmedInTheSessionThatAskedRecordsOnce(): void
    {
        $id = $this->requestLink(self::MEMBER);

        $this->confirm($id, null);
        $this->poll($id);

        $this->assertSame([[$this->memberAccountId, self::MEMBER, $this->versionInForce()]], $this->acknowledgements());
    }

    /** A refused login opens no session, and records no acknowledgement. */
    public function testARefusedLoginRecordsNothing(): void
    {
        $this->passwordLogin(self::FORMER);
        $id = $this->requestLink(self::FORMER);
        $this->confirm($id, null);

        $this->assertSame([], $this->acknowledgements());
    }

    /** Without the box, nothing is attempted, by any method. */
    public function testWithoutTheBoxEveryMethodIsRefusedBeforeAnythingElse(): void
    {
        $key = $this->registerPasskey($this->memberAccountId);
        $assertion = $this->assertion($key, signCount: 1);
        unset($assertion['policy_acknowledged']);

        foreach ([
            $this->passwordLogin(self::MEMBER, false),
            $this->passkeyLogin($assertion),
            $this->controller->requestMagicLink(new Request('POST', '/login/magic-link', [], [
                'email' => self::MEMBER,
                '_csrf_token' => CsrfGuard::generateToken(),
            ], [], []), []),
        ] as $response) {
            $this->assertSame(
                ['success' => false, 'error' => AuthController::POLICY_NOT_ACKNOWLEDGED],
                $this->json($response)
            );
        }
        $this->assertFalse(AuthSession::isAuthenticated());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM magic_links')->fetchColumn());
    }

    /** Best-effort, like the journal: a login stands when its acknowledgement cannot be written. */
    public function testALoginStandsWhenItsAcknowledgementCannotBeWritten(): void
    {
        $this->pdo->exec('DROP TABLE privacy_policy_acknowledgements');

        $this->assertSame(['success' => true, 'redirect' => '/'], $this->json($this->passwordLogin(self::MEMBER)));
        $this->assertTrue(AuthSession::isAuthenticated());
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    /** An earlier text of the policy, archived a year ago; its version. */
    private function archiveOlderVersion(): string
    {
        $version = PrivacyPolicyVersion::of('<p>Une ancienne politique.</p>', new \DateTimeImmutable('-1 year'));
        (new PrivacyPolicyVersionRepository($this->pdo))->insert($version);

        return $version->version;
    }

    private function versionInForce(): string
    {
        return PrivacyPolicyVersion::versionOf(PrivacyPolicyVersion::hashOf(self::POLICY_IN_FORCE));
    }

    /** @return list<array{int|null, string, string}> account, address, version — oldest first */
    private function acknowledgements(): array
    {
        $rows = $this->pdo->query(
            'SELECT user_account_id, email_encrypted, email_blind_index, policy_version
             FROM privacy_policy_acknowledgements ORDER BY id'
        )->fetchAll(\PDO::FETCH_ASSOC);

        return array_map(function (array $row): array {
            $email = $this->encryption->decrypt((string) $row['email_encrypted'], PolicyAcknowledgementRepository::EMAIL_CONTEXT);
            $this->assertSame($this->encryption->blindIndex($email, 'email'), $row['email_blind_index']);

            return [
                $row['user_account_id'] === null ? null : (int) $row['user_account_id'],
                $email,
                (string) $row['policy_version'],
            ];
        }, $rows);
    }

    /**
     * Every line of $eventType, oldest first, as [context[$key], account id].
     *
     * @return list<array{mixed, int|null}>
     */
    private function lines(string $eventType, string $key = 'method'): array
    {
        $stmt = $this->pdo->prepare('SELECT context, user_account_id FROM event_log WHERE event_type = ? ORDER BY id');
        $stmt->execute([$eventType]);

        return array_map(static function (array $row) use ($key): array {
            $context = json_decode((string) $row['context'], true);

            return [
                is_array($context) ? ($context[$key] ?? null) : null,
                $row['user_account_id'] === null ? null : (int) $row['user_account_id'],
            ];
        }, $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    private function assertNoAddressInTheJournal(): void
    {
        $rows = $this->pdo->query('SELECT event_type, description, context FROM event_log')->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertNotEmpty($rows);
        foreach ($rows as $row) {
            $text = $row['description'] . ' ' . $row['context'];
            $this->assertDoesNotMatchRegularExpression('/[^\s@"]+@[^\s@"]+/', $text, $row['event_type'] . ' carries an address');
        }
    }

    private function lastLoginAt(int $accountId): ?string
    {
        $stmt = $this->pdo->prepare('SELECT last_login_at FROM user_accounts WHERE id = ?');
        $stmt->execute([$accountId]);
        $value = $stmt->fetchColumn();

        return $value === false || $value === null ? null : (string) $value;
    }

    /** @return array<string, mixed> */
    private function json(Response $response): array
    {
        $body = json_decode($response->getBody(), true);
        $this->assertIsArray($body);

        return $body;
    }

    private function passwordRequest(string $email, string $password, string|bool $policy = true): Request
    {
        return new RequestWithInput('POST', '/login/password', [], [], [], [], (string) json_encode([
            'email' => $email,
            'password' => $password,
            '_csrf_token' => CsrfGuard::generateToken(),
            'policy_acknowledged' => $policy,
        ]));
    }

    private function passwordLogin(string $email, string|bool $policy = true): Response
    {
        return $this->controller->loginWithPassword($this->passwordRequest($email, self::PASSWORD, $policy), []);
    }

    /** @param array<string, mixed> $body */
    private function passkeyLogin(array $body): Response
    {
        return $this->controller->passkeyVerify(
            new RequestWithInput('POST', '/login/passkey/verify', [], [], [], [], (string) json_encode($body)),
            []
        );
    }

    /**
     * An ES256 passkey registered for $accountId, as a real authenticator
     * would hold it: the private key, and the credential id.
     *
     * @return array{id: string, key: \OpenSSLAsymmetricKey}
     */
    private function registerPasskey(int $accountId): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->assertNotFalse($key);
        $details = openssl_pkey_get_details($key);
        $this->assertIsArray($details);
        $x = str_pad($details['ec']['x'], 32, "\x00", STR_PAD_LEFT);
        $y = str_pad($details['ec']['y'], 32, "\x00", STR_PAD_LEFT);
        // COSE EC2 key: {1: 2, 3: -7, -1: 1, -2: x, -3: y}
        $cose = "\xA5\x01\x02\x03\x26\x20\x01\x21\x58\x20" . $x . "\x22\x58\x20" . $y;
        $credentialId = random_bytes(16);
        $this->credentialRepo->create($accountId, $credentialId, $cose, 'Téléphone');

        return ['id' => $credentialId, 'key' => $key];
    }

    /**
     * The body navigator.credentials.get() posts, signed by $passkey over a
     * challenge stored in this session as the options request stores it.
     *
     * @param array{id: string, key: \OpenSSLAsymmetricKey} $passkey
     * @return array<string, mixed>
     */
    private function assertion(
        array $passkey,
        int $signCount,
        bool $corruptSignature = false,
        ?string $signedChallenge = null,
        string $flags = "\x05",
        bool $storeChallenge = true,
        ?int $issuedAt = null
    ): array {
        $challenge = random_bytes(32);
        if ($storeChallenge) {
            $_SESSION['webauthn_auth_challenge'] = [
                'challenge' => base64_encode($challenge),
                'issued_at' => $issuedAt ?? time(),
            ];
        } else {
            unset($_SESSION['webauthn_auth_challenge']);
        }

        $clientData = (string) json_encode([
            'type' => 'webauthn.get',
            'challenge' => self::b64url($signedChallenge ?? $challenge),
            'origin' => 'https://localhost',
        ]);
        $authenticatorData = hash('sha256', 'localhost', true) . $flags . pack('N', $signCount);
        $signature = '';
        openssl_sign($authenticatorData . hash('sha256', $clientData, true), $signature, $passkey['key'], OPENSSL_ALGO_SHA256);
        if ($corruptSignature) {
            $signature = $signature . "\x00";
            $signature[10] = chr(ord($signature[10]) ^ 0xFF);
        }

        return [
            'rawId' => self::b64url($passkey['id']),
            'response' => [
                'clientDataJSON' => self::b64url($clientData),
                'authenticatorData' => self::b64url($authenticatorData),
                'signature' => self::b64url($signature),
            ],
            'policy_acknowledged' => true,
        ];
    }

    private static function b64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private function requestLink(string $email, string $policy = '1'): int
    {
        $this->sentMail = null;
        $response = $this->controller->requestMagicLink(
            new Request('POST', '/login/magic-link', [], [
                'email' => $email,
                '_csrf_token' => CsrfGuard::generateToken(),
                'policy_acknowledged' => $policy,
            ], [], []),
            []
        );

        $body = $this->json($response);
        $this->assertTrue($body['success'], 'magic link request refused: ' . ($body['error'] ?? ''));
        $this->matchCode = (string) $body['match_code'];
        $this->pollToken = (string) $body['poll_token'];

        return (int) $body['poll_id'];
    }

    /** The confirmation page's POST from the current session, after the GET that renders it. */
    private function confirm(int $magicLinkId, ?string $code): Response
    {
        $this->assertNotNull($this->sentMail, 'no magic link email was sent');
        preg_match('/token=([a-f0-9]+)&(?:amp;)?id=(\d+)/', $this->sentMail['body'], $matches);
        $this->assertNotEmpty($matches, 'the email carried no usable magic link URL');
        $this->controller->verifyMagicLink(
            new Request('GET', '/auth/verify', ['token' => $matches[1], 'id' => $matches[2]], [], [], []),
            []
        );

        $body = ['token' => $matches[1], 'id' => (string) $magicLinkId, '_csrf_token' => CsrfGuard::generateToken()];
        if ($code !== null) {
            $body['match_code'] = $code;
        }
        $_POST = $body;

        try {
            return $this->controller->confirmLink(new Request('POST', '/auth/verify', [], $body, [], []), []);
        } finally {
            $_POST = [];
        }
    }

    private function poll(int $magicLinkId): bool
    {
        $response = $this->controller->pollMagicLink(
            new Request('GET', '/auth/poll/' . $magicLinkId, [], [], [], [PendingMagicLink::POLL_TOKEN_HEADER => $this->pollToken]),
            ['id' => (string) $magicLinkId]
        );

        return (bool) $this->json($response)['confirmed'];
    }

    private function createMember(string $deskId, string $email): void
    {
        $this->pdo->prepare('INSERT INTO members (desk_id) VALUES (?)')->execute([$deskId]);
        $memberId = (int) $this->pdo->lastInsertId();

        $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, email_encrypted, email_blind_index)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            $memberId,
            $this->scoutYearId,
            $this->encryption->encrypt($deskId, 'member_years.first_name'),
            $this->encryption->encrypt('Test', 'member_years.last_name'),
            $this->encryption->encrypt($email, 'member_years.email'),
            $this->encryption->blindIndex($email, 'email'),
        ]);
    }

    private function startTestSession(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            ini_set('session.use_cookies', '0');
            ini_set('session.cache_limiter', '');
            session_start();
        }
    }
}
