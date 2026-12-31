<?php

declare(strict_types=1);

namespace Tests\Integration;

use Core\Config\ScoutYearService;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Http\Controller\AuthController;
use Core\Http\Request;
use Core\Import\MemberYearRepository;
use Core\Mail\MailService;
use Core\Member\MemberEmailRepository;
use Core\ScoutYear\ScoutYearResolver;
use Core\Security\AuthService;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\EncryptionService;
use Core\Security\RoleResolver;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\TestCase;
use Tests\TestTwig;
use Twig\Environment;
use Tests\Core\Mail\Template\EmailTemplateRendererFactory;

/**
 * Confirming a magic link is not logging in — and opening one confirms
 * nothing (issue #1099).
 *
 * A magic link travels by email, and an email is opened wherever the mail
 * happens to be read: a shared family tablet, a work laptop, a webmail on
 * somebody else's machine, a corporate link scanner that follows every
 * URL before the human ever sees it. GET /auth/verify used to create a
 * session right there, so each of those ended up holding a live session
 * for the address — silently, and for as long as the session lasted —
 * while the person who actually asked to log in got their own session
 * too.
 *
 * The session now belongs to the WINDOW THAT ASKED for the link, and to
 * nothing else: /auth/verify confirms the address and says so, and
 * GET /auth/poll/{id} — which only the requesting session may call
 * (Core\Security\PendingMagicLink) — is what establishes the identity.
 * The one exception is the same session doing both, which is the
 * ordinary "ask on my phone, open the mail app on my phone" case and
 * grants nothing that session was not already about to collect.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class MagicLinkWindowIdentityTest extends TestCase
{
    private const EMAIL = 'parent@test.com';

    private \PDO $pdo;
    private EncryptionService $encryption;
    private AuthController $controller;
    private int $scoutYearId;
    /** @var array{to: string, subject: string, body: string}|null */
    private ?array $sentMail = null;
    /** The code the requesting window was shown for the last link. */
    private ?string $matchCode = null;
    /** The poll token only the requesting page holds (issue #1115). */
    private string $pollToken = '';

    protected function setUp(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $_SESSION = [];

        $this->pdo = \Tests\DatabaseTestHelper::createTestDatabase();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        [$label, $yearStart, $yearEnd] = \Tests\DatabaseTestHelper::scoutYear();
        $this->pdo->exec(
            "INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES ('{$label}', '{$yearStart}', '{$yearEnd}', 1)"
        );
        $this->scoutYearId = (int) $this->pdo->lastInsertId();

        $connection = Connection::withPdo($this->pdo);
        $userRepo = new UserAccountRepository($this->pdo, $this->encryption);
        $memberEmailRepo = new MemberEmailRepository($this->pdo, $this->encryption);
        $memberYearRepo = new MemberYearRepository($this->pdo);

        $userRepo->create(self::EMAIL, false);
        $this->createMember('CHILD_A', self::EMAIL);

        $mailService = $this->createStub(MailService::class);
        $mailService->method('send')->willReturnCallback(
            function (string $to, string $subject, string $bodyHtml, string $bodyText): void {
                $this->sentMail = ['to' => $to, 'subject' => $subject, 'body' => $bodyText !== '' ? $bodyText : $bodyHtml];
            }
        );

        $twig = $this->buildTwig();

        $authService = new AuthService(
            $connection,
            $this->encryption,
            $mailService,
            EmailTemplateRendererFactory::overTestDatabase($this->pdo, $twig),
            'https://example.test',
            'Test Unit'
        );
        $authService->setJournalService(
            new \Core\Journal\JournalService(new \Core\Journal\JournalRepository($this->pdo))
        );

        $this->controller = new AuthController(
            $twig,
            $authService,
            \Tests\SessionGenerationFixture::forPdo($this->pdo),
            new RoleResolver($memberYearRepo, $this->encryption, $this->pdo, $memberEmailRepo),
            new ScoutYearResolver(
                new ScoutYearService($this->pdo),
                new SettingService(new SettingRepository($this->pdo)),
                $memberYearRepo
            ),
            null,
            // Wired so the login gate below is the real one. Omitted, this
            // controller resolves the role and the membership check in a
            // single year instead of the set — which proves less than this
            // test looks like it proves.
            new \Core\ScoutYear\AuthorizationYearService(
                new ScoutYearService($this->pdo),
                new SettingService(new SettingRepository($this->pdo))
            )
        );
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        $this->sentMail = null;
    }

    /**
     * Issue #1099, the scanner: a mail filter that follows every URL
     * performs a plain GET. That GET must confirm nothing — the link stays
     * unused, and the window that asked is not identified.
     */
    public function testOpeningTheLinkConfirmsNothing(): void
    {
        $this->startTestSession();
        $magicLinkId = $this->requestLink(self::EMAIL);
        $requestingSession = $_SESSION;

        $_SESSION = [];
        $page = $this->controller->verifyMagicLink($this->verifyRequestFor($magicLinkId), []);

        $this->assertStringContainsString('Confirmer la connexion', $page->getBody());
        $this->assertStringContainsString('name="match_code"', $page->getBody());
        $this->assertFalse(AuthSession::isAuthenticated());
        $this->assertSame(0, $this->usedFlag($magicLinkId));

        $_SESSION = $requestingSession;
        $this->assertFalse($this->poll($magicLinkId));
        $this->assertFalse(AuthSession::isAuthenticated());
    }

    /**
     * Issue #1099, the attack: a window types somebody else's address. The
     * owner of the mailbox — who asked for nothing — opens the link and
     * presses the button, with no code or with a guess: nothing is
     * confirmed, and three wrong codes spend the link for good, the right
     * code included.
     */
    public function testWithoutTheCodeAnotherBrowserConfirmsNothingAndThreeWrongCodesSpendTheLink(): void
    {
        $this->startTestSession();
        $magicLinkId = $this->requestLink(self::EMAIL);
        $rightCode = (string) $this->matchCode;
        $requestingSession = $_SESSION;

        $_SESSION = [];
        $asked = $this->confirm($magicLinkId, '');
        $this->assertStringContainsString('Saisissez le code', $asked->getBody());

        $wrong = $rightCode === '000000' ? '111111' : '000000';
        for ($i = 1; $i < \Core\Security\AuthService::MAX_MATCH_ATTEMPTS; $i++) {
            $this->assertStringContainsString(
                'Ce code ne correspond pas',
                $this->confirm($magicLinkId, $wrong)->getBody()
            );
        }
        $this->assertStringContainsString('Lien annulé', $this->confirm($magicLinkId, $wrong)->getBody());
        $this->assertStringContainsString('Lien invalide', $this->confirm($magicLinkId, $rightCode)->getBody());
        $this->assertFalse(AuthSession::isAuthenticated());

        $_SESSION = $requestingSession;
        $this->assertFalse($this->poll($magicLinkId));
        $this->assertFalse(AuthSession::isAuthenticated());
    }

    /**
     * The other device, done right: the link opened on a phone, the code
     * typed from the computer's screen. The phone stays anonymous, the
     * window that asked is identified, and the journal says it was
     * confirmed elsewhere.
     */
    public function testWithTheCodeTheWindowThatAskedIsIdentifiedAndNotTheOtherBrowser(): void
    {
        $this->startTestSession();
        $magicLinkId = $this->requestLink(self::EMAIL);
        $code = (string) $this->matchCode;
        $requestingSession = $_SESSION;

        $_SESSION = [];
        $response = $this->confirm($magicLinkId, substr($code, 0, 3) . ' ' . substr($code, 3));
        $this->assertStringContainsString('Connexion confirmée', $response->getBody());
        $this->assertStringContainsString('Retournez à la fenêtre', $response->getBody());
        $this->assertFalse(AuthSession::isAuthenticated());

        $_SESSION = $requestingSession;
        $this->assertFalse(AuthSession::isAuthenticated());
        $this->assertTrue($this->poll($magicLinkId));
        $this->assertTrue(AuthSession::isAuthenticated());
        $this->assertSame(self::EMAIL, AuthSession::getEmail());

        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM event_log WHERE event_type = ?');
        $stmt->execute(['magic_link_confirmed_elsewhere']);
        $this->assertSame(1, (int) $stmt->fetchColumn());
    }

    /**
     * Opening the link in the very session that asked for it — request on
     * a phone, open the mail app on the same phone — needs no code: one
     * button, and that session is signed in. It grants nothing new: its
     * own poll was about to do exactly this.
     */
    public function testTheSessionThatAskedForTheLinkConfirmsWithOneButton(): void
    {
        $this->startTestSession();
        $magicLinkId = $this->requestLink(self::EMAIL);

        $page = $this->controller->verifyMagicLink($this->verifyRequestFor($magicLinkId), []);
        $this->assertStringNotContainsString('name="match_code"', $page->getBody());
        $this->assertFalse(AuthSession::isAuthenticated());

        $response = $this->confirm($magicLinkId, null);

        $this->assertTrue(AuthSession::isAuthenticated());
        $this->assertSame(self::EMAIL, AuthSession::getEmail());
        $this->assertStringContainsString('continuer sur ce navigateur', $response->getBody());
    }

    /**
     * **A session that is already signed in must type the code too**
     * (#1256). The one button was for a window that asked while signed out:
     * what it grants, its own poll was about to collect. A signed-in session
     * asking for a link is a reconfirmation — it wins a fresh « connexion
     * récente » window — and a copy of its cookie in somebody else's hands
     * is exactly the case the window exists to keep out. Whoever presses the
     * button in the same browser as that copy must read the code off the
     * screen that asked.
     */
    public function testASignedInSessionConfirmingItsOwnLinkMustTypeTheCode(): void
    {
        $this->startTestSession();
        AuthSession::login(7, self::EMAIL, 'identified');
        $stale = time() - 3600;
        $_SESSION['_auth']['authenticated_at'] = $stale;
        $magicLinkId = $this->requestLink(self::EMAIL);
        $code = (string) $this->matchCode;

        $page = $this->controller->verifyMagicLink($this->verifyRequestFor($magicLinkId), []);
        $this->assertStringContainsString('name="match_code"', $page->getBody(), 'the page asks for the code');

        $withoutCode = $this->confirm($magicLinkId, null);
        $this->assertStringContainsString('Saisissez le code', $withoutCode->getBody());
        $this->assertSame(0, $this->usedFlag($magicLinkId), 'one button confirms nothing here');
        $this->assertSame($stale, AuthSession::authenticatedAt());

        $wrong = $code === '000000' ? '111111' : '000000';
        $this->assertStringContainsString(
            'Ce code ne correspond pas',
            $this->confirm($magicLinkId, $wrong)->getBody()
        );
        $this->assertSame(0, $this->usedFlag($magicLinkId));

        $this->assertStringContainsString('Connexion confirmée', $this->confirm($magicLinkId, $code)->getBody());
        $this->assertSame(1, $this->usedFlag($magicLinkId), 'the right code confirms it');
    }

    /**
     * AND THE TAB IT LEFT BEHIND STOPS WAITING (issue #263): on a phone the
     * link opens in a new tab of the same browser, so the tab still showing
     * « En attente de confirmation… » holds the same session — and its next
     * poll has to say so.
     */
    public function testTheWaitingWindowIsToldWhenTheSameBrowserConfirmsTheLink(): void
    {
        $this->startTestSession();
        $magicLinkId = $this->requestLink(self::EMAIL);

        $this->confirm($magicLinkId, null);

        $this->assertTrue(
            $this->poll($magicLinkId),
            'The window that asked for the link is still being told to wait, in a session that is already '
            . 'signed in — so it shows « En attente de confirmation… » until the visitor reloads by hand.'
        );
        $this->assertTrue(AuthSession::isAuthenticated());
        $this->assertSame(self::EMAIL, AuthSession::getEmail());
    }

    /**
     * Issue #1530: the shared-computer attack. Somebody notes the cookie of
     * a signed-out browser, asks from home for a link to the chef's
     * address with it, and keeps polling. The chef, in that browser, sees
     * one button and confirms. A poll that loaded the session before the
     * button renewed its id still holds the pending link and the poll
     * token — and must not open a second session: the button collected the
     * link when it confirmed it.
     */
    public function testAPollHoldingTheSessionFromBeforeTheButtonOpensNoSession(): void
    {
        $this->startTestSession();
        $magicLinkId = $this->requestLink(self::EMAIL);
        $loadedByTheSuspendedPoll = $_SESSION;

        $this->confirm($magicLinkId, null);
        $this->assertTrue(AuthSession::isAuthenticated(), 'the browser that confirmed is signed in');

        $_SESSION = $loadedByTheSuspendedPoll;
        $this->poll($magicLinkId);

        $this->assertFalse(AuthSession::isAuthenticated());
        $this->assertNull(AuthSession::getUserAccountId());
    }

    /**
     * Issue #1530: a link confirmed from another browser, with the code, is
     * collected by ONE poll. A second one holding the same session as it
     * stood before the first signed in gets nothing.
     */
    public function testAConfirmedLinkIsCollectedByOnePollOnly(): void
    {
        $this->startTestSession();
        $magicLinkId = $this->requestLink(self::EMAIL);
        $code = (string) $this->matchCode;
        $requestingSession = $_SESSION;

        $_SESSION = [];
        $this->confirm($magicLinkId, $code);

        $_SESSION = $requestingSession;
        $this->assertTrue($this->poll($magicLinkId));
        $this->assertTrue(AuthSession::isAuthenticated());

        $_SESSION = $requestingSession;
        $this->poll($magicLinkId);
        $this->assertFalse(AuthSession::isAuthenticated());
    }

    /**
     * A second browser cannot collect what the first one asked for: the
     * poll endpoint answers "not confirmed yet" to anyone but the
     * requesting session, whatever the id (Core\Security\PendingMagicLink).
     */
    public function testAnotherBrowserCannotCollectTheSessionByPolling(): void
    {
        $this->startTestSession();
        $magicLinkId = $this->requestLink(self::EMAIL);
        $code = (string) $this->matchCode;

        $_SESSION = [];
        $this->confirm($magicLinkId, $code);

        $this->assertFalse($this->poll($magicLinkId));
        $this->assertFalse(AuthSession::isAuthenticated());
    }

    /**
     * The link stays single-use: once confirmed, replaying the same
     * confirmation identifies nobody, in any session — including the one
     * that asked.
     */
    public function testAConfirmedLinkCannotBeReplayed(): void
    {
        $this->startTestSession();
        $magicLinkId = $this->requestLink(self::EMAIL);
        $code = (string) $this->matchCode;
        $requestingSession = $_SESSION;

        $_SESSION = [];
        $this->confirm($magicLinkId, $code);

        $_SESSION = $requestingSession;
        $response = $this->confirm($magicLinkId, null);

        $this->assertStringContainsString('Lien invalide', $response->getBody());
        $this->assertFalse(AuthSession::isAuthenticated());
    }

    /**
     * Issue #1099: a link confirmed in time but collected after it expired
     * is not collected — the requesting session's life is thirty days, the
     * link's fifteen minutes.
     */
    public function testAConfirmedLinkIsNotCollectedOnceExpired(): void
    {
        $this->startTestSession();
        $magicLinkId = $this->requestLink(self::EMAIL);
        $code = (string) $this->matchCode;
        $requestingSession = $_SESSION;

        $_SESSION = [];
        $this->confirm($magicLinkId, $code);
        $this->pdo->prepare('UPDATE magic_links SET expires_at = ? WHERE id = ?')
            ->execute([(new \DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s'), $magicLinkId]);

        $_SESSION = $requestingSession;
        $this->assertFalse($this->poll($magicLinkId));
        $this->assertFalse(AuthSession::isAuthenticated());
    }

    /**
     * The confirmation page's POST, from whatever session is current,
     * after the GET that renders it (which hands that session its CSRF
     * token). $code null sends no code field at all.
     */

    /**
     * A link asked for before the connexion renforcée was turned on (issue
     * #2261, D11) is spent without opening a session: not by its button in
     * the browser that asked, not by the waiting window's poll.
     */
    public function testALinkAskedForBeforeTheConnexionRenforceeOpensNoSession(): void
    {
        $this->startTestSession();
        $magicLinkId = $this->requestLink(self::EMAIL);
        $requestingSession = $_SESSION;
        $this->turnOnStrongAuth(chosen: true);

        $page = $this->confirm($magicLinkId, null);

        $this->assertStringContainsString('La connexion renforcée est active sur ce compte', $page->getBody());
        $this->assertFalse(AuthSession::isAuthenticated());
        $_SESSION = $requestingSession;
        $this->poll($magicLinkId);
        $this->assertFalse(AuthSession::isAuthenticated());
    }

    /**
     * The collection itself refuses (issue #2261): confirmed from another
     * browser before the connexion renforcée was turned on, the link is
     * still waiting to be collected — the poll of the browser that asked,
     * afterwards, opens no session.
     */
    public function testALinkConfirmedElsewhereBeforeTheConnexionRenforceeIsNotCollected(): void
    {
        $this->startTestSession();
        $magicLinkId = $this->requestLink(self::EMAIL);
        $code = (string) $this->matchCode;
        $requestingSession = $_SESSION;

        $_SESSION = [];
        $this->confirm($magicLinkId, $code);
        $this->turnOnStrongAuth(chosen: true);

        $_SESSION = $requestingSession;
        $this->poll($magicLinkId);
        $this->assertFalse(AuthSession::isAuthenticated());
    }

    /** D4: an app without the connexion renforcée changes nothing for the link. */
    public function testAnAppAloneLeavesTheLinkWorking(): void
    {
        $this->startTestSession();
        $magicLinkId = $this->requestLink(self::EMAIL);
        $this->turnOnStrongAuth(chosen: false);

        $this->confirm($magicLinkId, null);

        $this->assertTrue(AuthSession::isAuthenticated());
    }

    private function turnOnStrongAuth(bool $chosen): void
    {
        $accounts = new UserAccountRepository($this->pdo, $this->encryption);
        $id = (int) $accounts->findByEmail(self::EMAIL)?->id;
        $this->pdo->prepare('UPDATE user_accounts SET password_hash = ? WHERE id = ?')
            ->execute([password_hash('Synthetique-2026!', PASSWORD_DEFAULT), $id]);
        (new \Core\Security\AuthenticatorAppRepository($this->pdo, $this->encryption))
            ->save($id, random_bytes(\Core\Security\Totp::SECRET_BYTES), 1);
        $choices = new \Core\Security\StrongAuthRepository($this->pdo);
        if ($chosen) {
            $choices->choose($id, new \DateTimeImmutable());
        }
        $this->controller->setStrongAuth(new \Core\Security\StrongAuthPolicy($choices, static fn(): string => ''));
    }
    private function confirm(int $magicLinkId, ?string $code): \Core\Http\Response
    {
        $get = $this->verifyRequestFor($magicLinkId);
        $this->controller->verifyMagicLink($get, []);
        $body = [
            'token' => (string) $get->getQuery('token', ''),
            'id' => (string) $magicLinkId,
            '_csrf_token' => CsrfGuard::generateToken(),
        ];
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
            new Request(
                'GET',
                '/auth/poll/' . $magicLinkId,
                [],
                [],
                [],
                [\Core\Security\PendingMagicLink::POLL_TOKEN_HEADER => $this->pollToken]
            ),
            ['id' => (string) $magicLinkId]
        );

        return (bool) json_decode($response->getBody(), true)['confirmed'];
    }

    private function usedFlag(int $magicLinkId): int
    {
        $stmt = $this->pdo->prepare('SELECT used FROM magic_links WHERE id = ?');
        $stmt->execute([$magicLinkId]);

        return (int) $stmt->fetchColumn();
    }

    private function requestLink(string $email): int
    {
        $this->sentMail = null;
        $csrfToken = CsrfGuard::generateToken();

        $response = $this->controller->requestMagicLink(
            new Request('POST', '/login/magic-link', [], [
                'email' => $email,
                '_csrf_token' => $csrfToken,
                'policy_acknowledged' => '1',
            ], [], []),
            []
        );

        $body = json_decode($response->getBody(), true);
        $this->assertTrue($body['success'], 'magic link request refused: ' . ($body['error'] ?? ''));
        $this->matchCode = (string) $body['match_code'];
        $this->pollToken = (string) ($body['poll_token'] ?? '');
        $this->assertMatchesRegularExpression('/^\d{6}$/', $this->matchCode);

        return (int) $body['poll_id'];
    }

    /**
     * The URL exactly as the mail carried it — token read back out of the
     * rendered email, never from the database.
     */
    private function verifyRequestFor(int $magicLinkId): Request
    {
        $this->assertNotNull($this->sentMail, 'no magic link email was sent');
        preg_match('/token=([a-f0-9]+)&(?:amp;)?id=(\d+)/', (string) $this->sentMail['body'], $matches);
        $this->assertNotEmpty($matches, 'the email carried no usable magic link URL');
        $this->assertSame($magicLinkId, (int) $matches[2]);

        return new Request('GET', '/auth/verify', ['token' => $matches[1], 'id' => $matches[2]], [], [], []);
    }

    private function createMember(string $deskId, string $email): int
    {
        $stmt = $this->pdo->prepare('INSERT INTO members (desk_id) VALUES (?)');
        $stmt->execute([$deskId]);
        $memberId = (int) $this->pdo->lastInsertId();

        $stmt = $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, email_encrypted, email_blind_index)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $memberId,
            $this->scoutYearId,
            $this->encryption->encrypt($deskId, 'member_years.first_name'),
            $this->encryption->encrypt('Test', 'member_years.last_name'),
            $this->encryption->encrypt($email, 'member_years.email'),
            $this->encryption->blindIndex($email, 'email'),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function buildTwig(): Environment
    {
        $twig = TestTwig::create();

        $twig->addGlobal('site_name', 'Test Unit');
        $twig->addGlobal('is_authenticated', false);
        $twig->addGlobal('current_user_email', null);
        $twig->addGlobal('current_user_role', 'public');
        $twig->addGlobal('cookie_consent_given', true);

        return $twig;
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
