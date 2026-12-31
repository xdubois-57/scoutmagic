<?php

declare(strict_types=1);

namespace Tests\Core\Security;

use Core\ScoutYear\AuthorizationYears;
use Core\Import\MemberYearRepository;
use Core\Security\AuthSession;
use Core\Security\EncryptionService;
use Core\Security\RoleResolver;
use Core\Security\SessionManager;
use Core\Security\SessionRevalidator;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class SessionRevalidatorTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private UserAccountRepository $userRepo;
    private SessionRevalidator $revalidator;
    private int $scoutYearId;

    protected function setUp(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            ini_set('session.use_cookies', '0');
            ini_set('session.cache_limiter', '');
            @session_start();
        }
        $_SESSION = [];

        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->userRepo = new UserAccountRepository($this->pdo, $this->encryption);

        $resolver = new RoleResolver(new MemberYearRepository($this->pdo), $this->encryption, $this->pdo);
        $this->revalidator = new SessionRevalidator($this->userRepo, $resolver, \Tests\SessionGenerationFixture::forPdo($this->pdo));

        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES ('2025-2026', '2025-09-01', '2026-08-31', 1)");
        $this->scoutYearId = (int) $this->pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    /**
     * One year, and it is the public one — the shape of every day of the
     * year outside a transition. The set that actually has two years in it
     * is exercised by Tests\Integration\ScoutYearTransitionAccessTest,
     * which is where the A/B scenario lives.
     */
    private function authorizationYears(): AuthorizationYears
    {
        return new AuthorizationYears($this->scoutYearId, [$this->scoutYearId]);
    }

    public function testAnUntouchedSessionSurvives(): void
    {
        $account = $this->userRepo->create('member@test.com', true);
        AuthSession::login($account->id, $account->email, 'superadmin', \Tests\SessionGenerationFixture::forPdo($this->pdo)->current());

        $this->assertTrue($this->revalidator->revalidate(fn(): AuthorizationYears => $this->authorizationYears()));
        $this->assertTrue(AuthSession::isAuthenticated());
        $this->assertSame('superadmin', AuthSession::getRole());
    }

    public function testNoSessionIsNothingToRevalidate(): void
    {
        $this->assertTrue($this->revalidator->revalidate(fn(): AuthorizationYears => $this->authorizationYears()));
        $this->assertFalse(AuthSession::isAuthenticated());
    }

    public function testAReusedAccountIdCannotChangeTheAuthenticatedIdentity(): void
    {
        AuthSession::login(1, 'previous-installation@example.com', 'superadmin', \Tests\SessionGenerationFixture::forPdo($this->pdo)->current());
        \Core\Security\LoginReturn::remember('/previous-account');
        \Core\ScoutYear\ScoutYearSession::setPreview(3);
        \Core\Member\TemporaryMemberSession::set(17);
        \Core\Help\Assistant\AssistantSession::remember('A previous question', 'A previous answer');
        $replacement = $this->userRepo->create('new-installation@example.com', true);
        $this->assertSame(1, $replacement->id);

        $survived = $this->revalidator->revalidate(fn(): AuthorizationYears => $this->authorizationYears());

        $this->assertSame([false, false, null], [
            $survived,
            AuthSession::isAuthenticated(),
            AuthSession::getUserAccountId(),
        ]);
        $this->assertSame(['/', null, null, []], [
            \Core\Security\LoginReturn::target(),
            \Core\ScoutYear\ScoutYearSession::getPreviewId(),
            \Core\Member\TemporaryMemberSession::get(),
            \Core\Help\Assistant\AssistantSession::history(),
        ]);
    }

    public function testEveryOldBrowserIsRejectedEvenWhenTheEmailAndIdAreReused(): void
    {
        $account = $this->userRepo->create('same@example.com', true);
        $generation = \Tests\SessionGenerationFixture::forPdo($this->pdo);
        AuthSession::login($account->id, $account->email, 'superadmin', $generation->current());
        $firstBrowser = $_SESSION;
        AuthSession::login($account->id, $account->email, 'superadmin', $generation->current());
        $secondBrowser = $_SESSION;

        $generation->rotate();
        $results = [];
        foreach ([$firstBrowser, $secondBrowser] as $browser) {
            $_SESSION = $browser;
            $results[] = [
                $this->revalidator->revalidate(fn(): AuthorizationYears => $this->authorizationYears()),
                AuthSession::getEmail(),
            ];
        }
        AuthSession::login($account->id, $account->email, 'superadmin', $generation->current());
        $results[] = [
            $this->revalidator->revalidate(fn(): AuthorizationYears => $this->authorizationYears()),
            AuthSession::getEmail(),
        ];

        $this->assertSame([[false, null], [false, null], [true, 'same@example.com']], $results);
    }

    public function testEquivalentEmailCaseAndWhitespaceDoNotChangeTheIdentity(): void
    {
        $account = $this->userRepo->create('same@example.com', true);
        AuthSession::login($account->id, ' SAME@EXAMPLE.COM ', 'superadmin',
            \Tests\SessionGenerationFixture::forPdo($this->pdo)->current());

        $this->assertTrue($this->revalidator->revalidate(fn(): AuthorizationYears => $this->authorizationYears()));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidGenerations')]
    public function testLegacyAndMalformedSessionsAreRevoked(mixed $generation): void
    {
        $account = $this->userRepo->create('same@example.com', true);
        AuthSession::login($account->id, $account->email, 'superadmin');
        $_SESSION['_auth']['generation'] = $generation;

        $this->assertSame([false, false], [
            $this->revalidator->revalidate(fn(): AuthorizationYears => $this->authorizationYears()),
            AuthSession::isAuthenticated(),
        ]);
    }

    public static function invalidGenerations(): iterable
    {
        yield 'legacy' => [null];
        yield 'wrong type' => [[]];
        yield 'truncated' => ['abc'];
        yield 'different installation' => [str_repeat('f', 64)];
    }

    /**
     * The point of the whole mechanism: a password reset is supposed to
     * recover a compromised account, but an attacker's existing session
     * used to survive it untouched — PHP's file-based sessions give no way
     * to enumerate and destroy another session directly.
     */
    public function testASessionIssuedBeforeAPasswordChangeIsRevoked(): void
    {
        $account = $this->userRepo->create('victim@test.com', true);

        // The attacker's session, established before the reset.
        AuthSession::login($account->id, $account->email, 'superadmin', \Tests\SessionGenerationFixture::forPdo($this->pdo)->current());
        $this->assertTrue(AuthSession::isAuthenticated());

        // The real owner resets their password a moment later.
        $_SESSION['_auth']['issued_at'] = time() - 60;
        $this->userRepo->updatePasswordHash($account->id, password_hash('BrandNewPassword1!', PASSWORD_DEFAULT));

        $this->assertFalse($this->revalidator->revalidate(fn(): AuthorizationYears => $this->authorizationYears()));
        $this->assertFalse(AuthSession::isAuthenticated());
        $this->assertNull(AuthSession::getUserAccountId());
    }

    /**
     * The member who performed the change keeps the tab they did it in —
     * AccountController re-stamps this session straight after the write.
     */
    public function testASessionRestampedAfterThePasswordChangeSurvives(): void
    {
        $account = $this->userRepo->create('owner@test.com', true);
        AuthSession::login($account->id, $account->email, 'superadmin', \Tests\SessionGenerationFixture::forPdo($this->pdo)->current());

        $_SESSION['_auth']['issued_at'] = time() - 60;
        $stampedAt = $this->userRepo->updatePasswordHashFromSession(
            $account->id,
            password_hash('BrandNewPassword1!', PASSWORD_DEFAULT),
            time()
        );
        $this->assertNotNull($stampedAt);
        AuthSession::refreshIssuedAt($stampedAt);

        $this->assertTrue($this->revalidator->revalidate(fn(): AuthorizationYears => $this->authorizationYears()));
        $this->assertTrue(AuthSession::isAuthenticated());
    }

    /**
     * Review of #1374, the sequence of the one second where it mattered, with
     * FIXED instants instead of the clock: a session issued at T, a « Déconnecter
     * partout » whose stamp is dated T + 1, then a write that stamps an instant
     * BEFORE that — what a reset link used in the same second does with « now ».
     * The stamp must stay at T + 1, so the session issued at T is still revoked
     * when it is revalidated. T is put in the future so that « now » is always
     * earlier than the sign-out's stamp, whatever second the suite runs in.
     */
    public function testAWriteDatedBeforeASignOutStampDoesNotReviveTheSession(): void
    {
        $account = $this->userRepo->create('sequence@test.com', true);
        AuthSession::login($account->id, $account->email, 'superadmin', \Tests\SessionGenerationFixture::forPdo($this->pdo)->current());
        $issuedAt = time() + 1000;
        $_SESSION['_auth']['issued_at'] = $issuedAt;
        $signOutStamp = date('Y-m-d H:i:s', $issuedAt + 1);
        $set = $this->pdo->prepare('UPDATE user_accounts SET sessions_valid_from = ? WHERE id = ?');
        $set->execute([$signOutStamp, $account->id]);

        // The reset's own stamp is « now », well before the sign-out's.
        $this->userRepo->updatePasswordHash($account->id, password_hash('BrandNewPassword1!', PASSWORD_DEFAULT));

        $this->assertSame(
            $signOutStamp,
            $this->userRepo->findById($account->id)?->sessionsValidFrom?->format('Y-m-d H:i:s'),
            'the stamp did not move back'
        );
        $this->assertFalse($this->revalidator->revalidate(fn(): AuthorizationYears => $this->authorizationYears()));
        $this->assertFalse(AuthSession::isAuthenticated(), 'the session issued before the stamp stays revoked');
    }

    /**
     * A session predating the revocation mechanism can't prove it is newer
     * than the stamp, so it loses the benefit of the doubt — but only once
     * the account actually carries a stamp.
     */
    public function testASessionWithNoIssueTimestampIsRevokedOnlyOnceAStampExists(): void
    {
        $account = $this->userRepo->create('legacy@test.com', true);
        AuthSession::login($account->id, $account->email, 'superadmin', \Tests\SessionGenerationFixture::forPdo($this->pdo)->current());
        unset($_SESSION['_auth']['issued_at']);

        // No password ever set → no stamp → nothing to revoke against.
        $this->assertTrue($this->revalidator->revalidate(fn(): AuthorizationYears => $this->authorizationYears()));
        $this->assertTrue(AuthSession::isAuthenticated());

        $this->userRepo->updatePasswordHash($account->id, password_hash('BrandNewPassword1!', PASSWORD_DEFAULT));
        unset($_SESSION['_auth']['issued_at']);

        $this->assertFalse($this->revalidator->revalidate(fn(): AuthorizationYears => $this->authorizationYears()));
        $this->assertFalse(AuthSession::isAuthenticated());
    }

    /**
     * The cookie lives 30 days in the browser; a copy of the session id
     * must not outlive it on the server, where PHP may never collect the
     * file (issue #1537).
     */
    public function testASessionOlderThanItsCookieLifetimeIsRevoked(): void
    {
        $account = $this->userRepo->create('ancien@test.com', true);
        AuthSession::login($account->id, $account->email, 'superadmin', \Tests\SessionGenerationFixture::forPdo($this->pdo)->current());
        $_SESSION['_auth']['authenticated_at'] = time() - SessionManager::COOKIE_LIFETIME_SECONDS - 1;

        $this->assertFalse($this->revalidator->revalidate(fn(): AuthorizationYears => $this->authorizationYears()));
        $this->assertFalse(AuthSession::isAuthenticated());
    }

    /**
     * Counted from the cookie, not from the last request or the last
     * revocation stamp: a session within its 30 days survives, one whose
     * revocation stamp was refreshed does not get a longer life from it.
     */
    public function testASessionWithinItsCookieLifetimeSurvivesAndARefreshedStampDoesNotExtendIt(): void
    {
        $account = $this->userRepo->create('recent@test.com', true);
        AuthSession::login($account->id, $account->email, 'superadmin', \Tests\SessionGenerationFixture::forPdo($this->pdo)->current());
        $_SESSION['_auth']['authenticated_at'] = time() - SessionManager::COOKIE_LIFETIME_SECONDS + 3600;

        $this->assertTrue($this->revalidator->revalidate(fn(): AuthorizationYears => $this->authorizationYears()));

        $_SESSION['_auth']['authenticated_at'] = time() - SessionManager::COOKIE_LIFETIME_SECONDS - 60;
        $_SESSION['_auth']['issued_at'] = time();

        $this->assertFalse($this->revalidator->revalidate(fn(): AuthorizationYears => $this->authorizationYears()));
    }

    /** A session carrying neither stamp cannot be shown to be young enough. */
    public function testASessionWithNoTimeToCountFromIsRevoked(): void
    {
        $account = $this->userRepo->create('sans-date@test.com', true);
        AuthSession::login($account->id, $account->email, 'superadmin', \Tests\SessionGenerationFixture::forPdo($this->pdo)->current());
        unset($_SESSION['_auth']['authenticated_at'], $_SESSION['_auth']['issued_at']);

        $this->assertFalse($this->revalidator->revalidate(fn(): AuthorizationYears => $this->authorizationYears()));
    }

    /**
     * Issue #2261 (D17): in the installed application the session lives 90
     * days after its last use, whatever its sign-in's age.
     */
    public function testAnInstalledAppSessionLivesNinetyDaysAfterItsLastUse(): void
    {
        $account = $this->pwaSession('pwa@test.com', 29);

        $this->assertTrue($this->revalidate(installedApp: true));
        $extendedAt = AuthSession::cookieExtendedAt();
        $this->assertNotNull($extendedAt, 'a use in the installed application extends the session');
        $this->assertGreaterThanOrEqual(time() - 5, $extendedAt);

        // Long past the browser's 30 days, last used 89 days ago.
        $_SESSION['_auth']['authenticated_at'] = time() - 200 * 86400;
        $_SESSION[AuthSession::COOKIE_EXTENDED_KEY] = time() - 89 * 86400;
        $this->assertTrue($this->revalidate(installedApp: true));
        $this->assertSame($account->id, AuthSession::getUserAccountId());
    }

    /** Beyond 90 days without a use, it is over, standalone cookie or not. */
    public function testAnInstalledAppSessionIdleForNinetyDaysIsRevoked(): void
    {
        $this->pwaSession('idle@test.com', 200);
        $_SESSION[AuthSession::COOKIE_EXTENDED_KEY] = time() - SessionManager::INSTALLED_APP_IDLE_LIFETIME_SECONDS - 1;

        $this->assertFalse($this->revalidate(installedApp: true));
        $this->assertFalse(AuthSession::isAuthenticated());
        $this->assertNull(AuthSession::cookieExtendedAt(), 'nothing extended a session being revoked');
    }

    /** The cookie is sent again at most once a day. */
    public function testTheExtensionIsRenewedAtMostOnceADay(): void
    {
        $this->pwaSession('daily@test.com', 40);
        $anHourAgo = time() - 3600;
        $_SESSION[AuthSession::COOKIE_EXTENDED_KEY] = $anHourAgo;

        $this->assertTrue($this->revalidate(installedApp: true));
        $this->assertSame($anHourAgo, AuthSession::cookieExtendedAt(), 'not renewed within the day');

        $_SESSION[AuthSession::COOKIE_EXTENDED_KEY] = time() - 86400;
        $this->assertTrue($this->revalidate(installedApp: true));
        $this->assertGreaterThanOrEqual(time() - 5, AuthSession::cookieExtendedAt(), 'renewed after a day');
    }

    /** A browser keeps 30 days from the sign-in, however much it is used. */
    public function testABrowserSessionEndsThirtyDaysAfterItsSignInEvenWhenUsed(): void
    {
        $this->pwaSession('browser@test.com', 29);
        for ($use = 0; $use < 3; $use++) {
            $this->assertTrue($this->revalidate(installedApp: false));
        }
        $this->assertNull(AuthSession::cookieExtendedAt(), 'a browser use extends nothing');

        $_SESSION['_auth']['authenticated_at'] = time() - SessionManager::COOKIE_LIFETIME_SECONDS - 1;
        $this->assertFalse($this->revalidate(installedApp: false));
    }

    /**
     * The client writes the standalone cookie itself: it never opens a
     * session, nor revives one already past the browser's 30 days.
     */
    public function testTheStandaloneCookieAloneNeverOpensOrRevivesASession(): void
    {
        $this->assertTrue($this->revalidate(installedApp: true));
        $this->assertFalse(AuthSession::isAuthenticated());
        $this->assertArrayNotHasKey(AuthSession::COOKIE_EXTENDED_KEY, $_SESSION);

        $this->pwaSession('expired@test.com', 31);
        $this->assertFalse($this->revalidate(installedApp: true));
        $this->assertFalse(AuthSession::isAuthenticated());
        $this->assertNull(AuthSession::cookieExtendedAt());
    }

    /** @return array<string, array{callable(UserAccountRepository, int): void}> */
    public static function revocations(): array
    {
        return [
            '« Déconnecter partout »' => [
                static fn(UserAccountRepository $repo, int $id) => $repo->revokeSessions($id),
            ],
            'a password change' => [
                static fn(UserAccountRepository $repo, int $id) => $repo->updatePasswordHash(
                    $id,
                    password_hash('BrandNewPassword1!', PASSWORD_DEFAULT)
                ),
            ],
        ];
    }

    /**
     * An extended session is still judged on its sign-in: « Déconnecter
     * partout » and a password change end it, extension or not.
     *
     * @param callable(UserAccountRepository, int): void $revoke
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('revocations')]
    public function testARevocationEndsAnExtendedSession(callable $revoke): void
    {
        $account = $this->pwaSession('revoked@test.com', 1);
        $_SESSION['_auth']['issued_at'] = time() - 86400;
        $this->assertTrue($this->revalidate(installedApp: true));
        $this->assertNotNull(AuthSession::cookieExtendedAt());

        $revoke($this->userRepo, $account->id);

        $this->assertFalse($this->revalidate(installedApp: true));
        $this->assertFalse(AuthSession::isAuthenticated());
        $this->assertNull(AuthSession::cookieExtendedAt());
    }

    /** A signed-in session whose cookie was issued $daysAgo days ago. */
    private function pwaSession(string $email, int $daysAgo): \Core\Security\UserAccount
    {
        $account = $this->userRepo->create($email, true);
        AuthSession::login(
            $account->id,
            $account->email,
            'superadmin',
            \Tests\SessionGenerationFixture::forPdo($this->pdo)->current()
        );
        $_SESSION['_auth']['authenticated_at'] = time() - $daysAgo * 86400;

        return $account;
    }

    private function revalidate(bool $installedApp): bool
    {
        return $this->revalidator->revalidate(fn(): AuthorizationYears => $this->authorizationYears(), $installedApp);
    }

    public function testASessionForADeletedAccountIsRevoked(): void
    {
        $account = $this->userRepo->create('ghost@test.com', true);
        AuthSession::login($account->id, $account->email, 'superadmin', \Tests\SessionGenerationFixture::forPdo($this->pdo)->current());

        $this->pdo->prepare('DELETE FROM user_accounts WHERE id = ?')->execute([$account->id]);

        $this->assertFalse($this->revalidator->revalidate(fn(): AuthorizationYears => $this->authorizationYears()));
        $this->assertFalse(AuthSession::isAuthenticated());
    }

    /**
     * Issue #1932: a session revoked while an admin is acting as a member
     * ends that mode, and the journal says so — it is the exit nobody
     * chose, and the one a bound on the time spent as the member needs.
     */
    public function testARevokedSessionJournalsTheExitFromTheTemporaryMember(): void
    {
        $this->revalidator->setJournalService(new \Core\Journal\JournalService(new \Core\Journal\JournalRepository($this->pdo)));
        $account = $this->userRepo->create('ghost2@test.com', true);
        AuthSession::login($account->id, $account->email, 'superadmin', \Tests\SessionGenerationFixture::forPdo($this->pdo)->current());
        \Core\Member\TemporaryMemberSession::set(42);
        $this->pdo->prepare('DELETE FROM user_accounts WHERE id = ?')->execute([$account->id]);

        $this->assertFalse($this->revalidator->revalidate(fn(): AuthorizationYears => $this->authorizationYears()));

        $this->assertNull(\Core\Member\TemporaryMemberSession::get());
        $rows = $this->pdo->query("SELECT context FROM event_log WHERE event_type = 'temporary_member_removed'")
            ->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertCount(1, $rows);
        $this->assertSame('session_revoked', json_decode((string) $rows[0], true)['cause']);
    }

    /**
     * Role staleness: the role was decided once at login and then trusted
     * for up to the 30-day session lifetime, so losing a function didn't
     * actually reduce anyone's access until they next signed in.
     */
    public function testADemotionTakesEffectOnTheNextRequest(): void
    {
        $this->createMemberWithFunction('chief@test.com', 'Animateur', 'chief');
        $account = $this->userRepo->create('chief@test.com');

        AuthSession::login($account->id, $account->email, 'chief', \Tests\SessionGenerationFixture::forPdo($this->pdo)->current());
        $this->assertSame('chief', AuthSession::getRole());

        // The function is taken away mid-session.
        $this->pdo->exec('DELETE FROM member_functions');

        $this->assertTrue($this->revalidator->revalidate(fn(): AuthorizationYears => $this->authorizationYears()));
        $this->assertTrue(AuthSession::isAuthenticated());
        $this->assertSame('identified', AuthSession::getRole());
    }

    /**
     * A preview was chosen under the old role (issue #1124): a role that
     * changes drops it, so an admin demoted to chief does not keep the
     * year they were looking at.
     */
    public function testARoleChangeDropsTheYearPreview(): void
    {
        $this->createMemberWithFunction('chief@test.com', 'Animateur', 'chief');
        $account = $this->userRepo->create('chief@test.com');
        AuthSession::login($account->id, $account->email, 'admin', \Tests\SessionGenerationFixture::forPdo($this->pdo)->current());
        \Core\ScoutYear\ScoutYearSession::setPreview(42);

        $this->assertTrue($this->revalidator->revalidate(fn(): AuthorizationYears => $this->authorizationYears()));

        $this->assertSame('chief', AuthSession::getRole());
        $this->assertNull(\Core\ScoutYear\ScoutYearSession::getPreviewId());
    }

    /** An unchanged role keeps the preview: revalidation runs on every request. */
    public function testAnUnchangedRoleKeepsTheYearPreview(): void
    {
        $this->createMemberWithFunction('chief@test.com', 'Animateur', 'chief');
        $account = $this->userRepo->create('chief@test.com');
        AuthSession::login($account->id, $account->email, 'chief', \Tests\SessionGenerationFixture::forPdo($this->pdo)->current());
        \Core\ScoutYear\ScoutYearSession::setPreview(42);

        $this->assertTrue($this->revalidator->revalidate(fn(): AuthorizationYears => $this->authorizationYears()));

        $this->assertSame(42, \Core\ScoutYear\ScoutYearSession::getPreviewId());
    }

    /**
     * And the same machinery must not strand a promotion either.
     */
    public function testAPromotionAlsoTakesEffectOnTheNextRequest(): void
    {
        $this->createMemberWithFunction('rising@test.com', 'Equipier', 'identified');
        $account = $this->userRepo->create('rising@test.com');
        AuthSession::login($account->id, $account->email, 'identified', \Tests\SessionGenerationFixture::forPdo($this->pdo)->current());

        $this->pdo->exec("UPDATE functions SET role = 'admin' WHERE desk_code = 'Equipier'");

        $this->assertTrue($this->revalidator->revalidate(fn(): AuthorizationYears => $this->authorizationYears()));
        $this->assertSame('admin', AuthSession::getRole());
    }

    /**
     * The login gate refuses an address that matches no member this year;
     * an existing session must not outlive that gate by up to 30 days.
     */
    public function testASessionForSomeoneNoLongerAMemberIsRevoked(): void
    {
        $this->createMemberWithFunction('leaver@test.com', 'Animateur', 'chief');
        $account = $this->userRepo->create('leaver@test.com');
        AuthSession::login($account->id, $account->email, 'chief', \Tests\SessionGenerationFixture::forPdo($this->pdo)->current());

        // They drop out of the unit entirely.
        $this->pdo->exec('DELETE FROM member_functions');
        $this->pdo->exec('DELETE FROM member_years');

        $this->assertFalse($this->revalidator->revalidate(fn(): AuthorizationYears => $this->authorizationYears()));
        $this->assertFalse(AuthSession::isAuthenticated());
    }

    /**
     * Super-admins run the site and are not necessarily Desk members, so
     * the membership check must never lock them out (same carve-out
     * RoleResolver::isEmailAuthorizedToLogin() makes at login).
     */
    public function testASuperAdminWithNoMemberRecordIsNotRevoked(): void
    {
        $account = $this->userRepo->create('operator@test.com', true);
        AuthSession::login($account->id, $account->email, 'superadmin', \Tests\SessionGenerationFixture::forPdo($this->pdo)->current());

        $this->assertTrue($this->revalidator->revalidate(fn(): AuthorizationYears => $this->authorizationYears()));
        $this->assertTrue(AuthSession::isAuthenticated());
        $this->assertSame('superadmin', AuthSession::getRole());
    }

    private function createMemberWithFunction(string $email, string $functionCode, string $role): void
    {
        $normalizedEmail = strtolower($email);
        $blindIndex = $this->encryption->blindIndex($normalizedEmail, 'email');

        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('desk_" . uniqid() . "')");
        $memberId = (int) $this->pdo->lastInsertId();

        $stmt = $this->pdo->prepare(
            'INSERT OR IGNORE INTO functions (desk_code, label, role, confirmed) VALUES (?, ?, ?, 1)'
        );
        $stmt->execute([$functionCode, $functionCode, $role]);
        $fnStmt = $this->pdo->prepare('SELECT id FROM functions WHERE desk_code = ?');
        $fnStmt->execute([$functionCode]);
        $functionId = (int) $fnStmt->fetchColumn();

        $stmt = $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, email_encrypted, email_blind_index)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $memberId, $this->scoutYearId,
            $this->encryption->encrypt('Test', 'member_years.first_name'), $this->encryption->encrypt('User', 'member_years.last_name'),
            $this->encryption->encrypt($normalizedEmail, 'member_years.email'), $blindIndex,
        ]);
        $memberYearId = (int) $this->pdo->lastInsertId();

        $stmt = $this->pdo->prepare(
            'INSERT INTO member_functions (member_year_id, function_id, is_main_function) VALUES (?, ?, 1)'
        );
        $stmt->execute([$memberYearId, $functionId]);
    }

    /**
     * A deactivation that only closed the door for the NEXT login would
     * leave the account fully usable in whatever tab is already open, for
     * up to the 30 days of the session cookie. deactivate() stamps
     * sessions_valid_from precisely so it does not.
     */
    public function testDeactivatingAnAccountDropsItsLiveSessionOnTheNextRequest(): void
    {
        $account = $this->userRepo->create('admin@test.com', true);
        AuthSession::login($account->id, $account->email, 'superadmin', \Tests\SessionGenerationFixture::forPdo($this->pdo)->current());
        $this->assertTrue($this->revalidator->revalidate(fn(): AuthorizationYears => $this->authorizationYears()));

        $this->userRepo->deactivate($account->id);

        $this->assertFalse($this->revalidator->revalidate(fn(): AuthorizationYears => $this->authorizationYears()));
        $this->assertFalse(AuthSession::isAuthenticated());
    }

    public function testAnActiveAccountsSessionIsUnaffectedByTheNewColumn(): void
    {
        $account = $this->userRepo->create('admin@test.com', true);
        AuthSession::login($account->id, $account->email, 'superadmin', \Tests\SessionGenerationFixture::forPdo($this->pdo)->current());

        $this->assertTrue($this->revalidator->revalidate(fn(): AuthorizationYears => $this->authorizationYears()));
        $this->assertTrue($this->revalidator->revalidate(fn(): AuthorizationYears => $this->authorizationYears()));
        $this->assertTrue(AuthSession::isAuthenticated());
    }

    /**
     * Reactivation deliberately leaves sessions_valid_from alone, so the
     * sessions the deactivation revoked stay revoked — but a session
     * opened afterwards works normally.
     */
    public function testASessionOpenedAfterReactivationSurvives(): void
    {
        $account = $this->userRepo->create('admin@test.com', true);
        $this->userRepo->deactivate($account->id);
        $this->userRepo->reactivate($account->id);

        // From the stamp on: what was issued before it stays revoked
        // (issue #2099).
        AuthSession::login(
            $account->id,
            $account->email,
            'superadmin',
            \Tests\SessionGenerationFixture::forPdo($this->pdo)->current(),
            time() + 2
        );

        $this->assertTrue($this->revalidator->revalidate(fn(): AuthorizationYears => $this->authorizationYears()));
        $this->assertTrue(AuthSession::isAuthenticated());
    }

    /**
     * Issue #2099: a session opened in the very second of the write that was
     * meant to end it survived, the stamp being « now » and the comparison
     * strict.
     *
     * @param callable(UserAccountRepository, int): mixed $write
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('writesThatEndSessions')]
    public function testASessionOpenedInTheSecondOfTheWriteIsRevoked(callable $write): void
    {
        $account = $this->userRepo->create('admin@test.com', true);
        AuthSession::login($account->id, $account->email, 'superadmin', \Tests\SessionGenerationFixture::forPdo($this->pdo)->current());

        $write($this->userRepo, $account->id);
        // A deactivated account is refused for that alone: give it back its
        // access, so that only the stamp answers.
        $this->userRepo->reactivate($account->id);

        $this->assertFalse($this->revalidator->revalidate(fn(): AuthorizationYears => $this->authorizationYears()));
        $this->assertFalse(AuthSession::isAuthenticated());
    }

    /**
     * @return iterable<string, array{callable(UserAccountRepository, int): mixed}>
     */
    public static function writesThatEndSessions(): iterable
    {
        yield 'a password reset' => [
            static fn(UserAccountRepository $repo, int $id) => $repo->updatePasswordHash($id, 'hash'),
        ];
        yield 'a password change from another session' => [
            static fn(UserAccountRepository $repo, int $id) => $repo->updatePasswordHashFromSession($id, 'hash', time()),
        ];
        yield 'a deactivation' => [static fn(UserAccountRepository $repo, int $id) => $repo->deactivate($id)];
    }
}
