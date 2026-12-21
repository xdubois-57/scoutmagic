<?php

declare(strict_types=1);

namespace Tests\Core\Http\Controller;

use Core\Database\Connection;
use Core\Http\Controller\PasswordResetController;
use Core\Http\Request;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\EncryptionService;
use Core\Security\PasswordResetService;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Tests\Core\Mail\Template\EmailTemplateRendererFactory;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class PasswordResetControllerTest extends TestCase
{
    private PasswordResetController $controller;
    private PasswordResetService $service;
    private UserAccountRepository $userRepo;
    private \PDO $pdo;
    private EncryptionService $encryption;

    protected function setUp(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            ini_set('session.use_cookies', '0');
            ini_set('session.cache_limiter', '');
            session_start();
        }
        $_SESSION = [];

        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->userRepo = new UserAccountRepository($this->pdo, $this->encryption);

        $mailService = $this->createStub(\Core\Mail\MailService::class);
        $twig = new Environment(new ArrayLoader([
            'email/password_reset.html.twig' => '{{ reset_url }}',
            'email/password_reset.text.twig' => '{{ reset_url }}',
            'auth/password_reset.html.twig' => 'RESET_PAGE id={{ reset_id }} csrf={{ csrf_token }}',
        ]));
        $twig->addGlobal('site_name', 'Test Unit');
        $twig->addGlobal('csp_nonce', 'x');

        $connection = $this->createStub(Connection::class);
        $connection->method('getPdo')->willReturn($this->pdo);

        $this->service = new PasswordResetService($connection, $this->encryption, $mailService, EmailTemplateRendererFactory::overTestDatabase($this->pdo, $twig), 'https://example.com', 'Test Unit');
        $this->controller = new PasswordResetController($twig, $this->service);
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    public function testRequestRejectsInvalidCsrf(): void
    {
        $request = new Request('POST', '/password-reset/request', [], ['email' => 'a@test.com', '_csrf_token' => 'bad'], [], []);
        $response = $this->controller->request($request, []);

        $this->assertSame(403, $response->getStatusCode());
    }

    /**
     * Issue #1458: past the hourly limit the answer is the same generic one,
     * for an address with an account and one without, and the refusal is
     * journaled once per address without the address.
     */
    public function testPastTheLimitTheAnswerIsUnchangedAndTheRefusalIsJournaledOncePerAddress(): void
    {
        $this->service->setJournalService(
            new \Core\Journal\JournalService(new \Core\Journal\JournalRepository($this->pdo))
        );
        $this->userRepo->create('known@test.com');

        $answers = [];
        foreach (['known@test.com', 'nobody@test.com'] as $email) {
            for ($i = 0; $i < 8; $i++) {
                $response = $this->controller->request(new Request('POST', '/password-reset/request', [], [
                    'email' => $email,
                    '_csrf_token' => CsrfGuard::generateToken(),
                ], [], []), []);
                $answers[$email][] = [$response->getStatusCode(), $response->getBody()];
            }
        }

        $this->assertSame(array_fill(0, 8, [200, '{"success":true}']), $answers['known@test.com']);
        $this->assertSame($answers['known@test.com'], $answers['nobody@test.com']);
        $lines = $this->pdo->query(
            "SELECT context, user_account_id FROM event_log WHERE event_type = 'login_request_throttled'"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertSame(
            [
                ['context' => '{"mechanism":"password_reset"}', 'user_account_id' => null],
                ['context' => '{"mechanism":"password_reset"}', 'user_account_id' => null],
            ],
            $lines
        );
    }

    /**
     * CodeRabbit on #1609: a journal that cannot be written — past the limit
     * or not — never turns the generic answer into a 500.
     */
    public function testAJournalThatCannotBeWrittenLeavesTheGenericAnswer(): void
    {
        $journal = $this->createStub(\Core\Journal\JournalService::class);
        $journal->method('log')->willThrowException(new \RuntimeException('journal down'));
        $this->service->setJournalService($journal);

        for ($i = 0; $i < 7; $i++) {
            $response = $this->controller->request(new Request('POST', '/password-reset/request', [], [
                'email' => 'nobody@test.com',
                '_csrf_token' => CsrfGuard::generateToken(),
            ], [], []), []);

            $this->assertSame([200, '{"success":true}'], [$response->getStatusCode(), $response->getBody()]);
        }
    }

    private function withHumanCheck(int $minDelaySeconds = 0): \Core\Security\HumanCheck\HumanCheckService
    {
        $settings = new \Core\Config\SettingService(new \Core\Config\SettingRepository($this->pdo));
        $settings->register('human_check_min_delay_seconds', (string) $minDelaySeconds, 'number', 'D', 'D');
        $settings->register('human_check_form_validity_seconds', '3600', 'number', 'D', 'D');
        $humanCheck = new \Core\Security\HumanCheck\HumanCheckService(
            $this->encryption,
            new \Core\Security\HumanCheck\HumanCheckRateLimitRepository($this->pdo),
            $settings,
            new \Core\Journal\JournalService(new \Core\Journal\JournalRepository($this->pdo))
        );
        $this->controller->setHumanCheck($humanCheck);

        return $humanCheck;
    }

    private function resetTokenCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM password_reset_tokens')->fetchColumn();
    }

    public function testRequestWithFilledHoneypotDoesNoWorkButStillReturnsGenericSuccess(): void
    {
        $humanCheck = $this->withHumanCheck();
        $challenge = $humanCheck->generateChallenge(PasswordResetController::HUMAN_CHECK_FORM_KEY);
        $token = CsrfGuard::generateToken();

        // A bot fills the honeypot trap field. The response must still be the
        // indistinguishable "success", but no bcrypt hash / token row is paid
        // (audit M3).
        $request = new Request('POST', '/password-reset/request', [], [
            'email' => 'someone@test.com',
            '_csrf_token' => $token,
            'human_check_token' => $challenge->tokenValue,
            $challenge->trapField => 'i-am-a-bot',
        ], [], ['REMOTE_ADDR' => '203.0.113.7']);

        $response = $this->controller->request($request, []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue(json_decode($response->getBody(), true)['success']);
        $this->assertSame(0, $this->resetTokenCount(), 'a honeypot-tripped request must never create a reset token');
    }

    public function testRequestThatPassesTheHumanCheckProceeds(): void
    {
        $humanCheck = $this->withHumanCheck();
        $challenge = $humanCheck->generateChallenge(PasswordResetController::HUMAN_CHECK_FORM_KEY);
        $token = CsrfGuard::generateToken();

        // Empty honeypot, valid token — the request is accepted and (per the
        // anti-enumeration contract) a token row is created even for an
        // unknown address.
        $request = new Request('POST', '/password-reset/request', [], [
            'email' => 'unknown@test.com',
            '_csrf_token' => $token,
            'human_check_token' => $challenge->tokenValue,
            $challenge->trapField => '',
        ], [], ['REMOTE_ADDR' => '203.0.113.8']);

        $response = $this->controller->request($request, []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue(json_decode($response->getBody(), true)['success']);
        $this->assertSame(1, $this->resetTokenCount());
    }

    public function testRequestAlwaysReturnsSuccessRegardlessOfEmailExistence(): void
    {
        $token = CsrfGuard::generateToken();
        $request = new Request('POST', '/password-reset/request', [], ['email' => 'nobody@test.com', '_csrf_token' => $token], [], []);
        $response = $this->controller->request($request, []);

        $data = json_decode($response->getBody(), true);
        $this->assertTrue($data['success']);
    }

    /**
     * The token now travels in the URL fragment, which browsers never send
     * — so this request genuinely cannot see it, and the page renders the
     * same neutral shell whatever the token turns out to be. That is the
     * property worth pinning: the GET must not become a place where a
     * token in the query string would still be honoured.
     */
    public function testShowRendersTheSameShellRegardlessOfAnyTokenInTheQueryString(): void
    {
        $this->userRepo->create('valid-token@test.com');
        [$id, $rawToken] = $this->createRawToken('valid-token@test.com');

        $withRealToken = $this->controller->show(
            new Request('GET', '/password-reset/' . $id, ['token' => $rawToken], [], [], []),
            ['id' => (string) $id]
        );
        $withBogusToken = $this->controller->show(
            new Request('GET', '/password-reset/' . $id, ['token' => 'bogus'], [], [], []),
            ['id' => (string) $id]
        );
        $withNoToken = $this->controller->show(
            new Request('GET', '/password-reset/' . $id, [], [], [], []),
            ['id' => (string) $id]
        );

        $this->assertStringContainsString('RESET_PAGE id=' . $id, $withNoToken->getBody());
        $this->assertSame($withNoToken->getBody(), $withRealToken->getBody());
        $this->assertSame($withNoToken->getBody(), $withBogusToken->getBody());
    }

    public function testCheckReportsAGenuineTokenValidWithoutConsumingIt(): void
    {
        $this->userRepo->create('checkable@test.com');
        [$id, $rawToken] = $this->createRawToken('checkable@test.com');
        $csrf = CsrfGuard::generateToken();

        $request = new Request('POST', '/password-reset/' . $id . '/check', [], [
            'token' => $rawToken, '_csrf_token' => $csrf,
        ], [], []);
        $response = $this->controller->check($request, ['id' => (string) $id]);

        $this->assertTrue(json_decode($response->getBody(), true)['valid']);
        // Checking must never burn the token — the member still has to use it.
        $this->assertTrue($this->service->checkToken($id, $rawToken));
    }

    public function testCheckReportsAnUnknownOrExpiredTokenInvalid(): void
    {
        $csrf = CsrfGuard::generateToken();

        $request = new Request('POST', '/password-reset/999/check', [], [
            'token' => 'bogus', '_csrf_token' => $csrf,
        ], [], []);
        $response = $this->controller->check($request, ['id' => '999']);

        $this->assertFalse(json_decode($response->getBody(), true)['valid']);
    }

    /**
     * Without CSRF the endpoint would be a cross-origin oracle for whether
     * a guessed token is live.
     */
    public function testCheckRejectsInvalidCsrf(): void
    {
        $request = new Request('POST', '/password-reset/1/check', [], [
            'token' => 'whatever', '_csrf_token' => 'wrong',
        ], [], []);
        $response = $this->controller->check($request, ['id' => '1']);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertFalse(json_decode($response->getBody(), true)['valid']);
    }

    public function testSubmitSetsNewPasswordAndRedirectsToLogin(): void
    {
        $this->userRepo->create('submit@test.com');
        [$id, $rawToken] = $this->createRawToken('submit@test.com');
        $csrfToken = CsrfGuard::generateToken();

        $request = new Request('POST', '/password-reset/' . $id, [], [
            '_csrf_token' => $csrfToken,
            'token' => $rawToken,
            'new_password' => 'MyNewSecureP@ss1',
            'confirm_password' => 'MyNewSecureP@ss1',
        ], [], []);

        $response = $this->controller->submit($request, ['id' => (string) $id]);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/login', $response->getHeaders()['Location']);
        $this->assertFalse($this->service->checkToken($id, $rawToken));
    }

    public function testSubmitRejectsMismatchedConfirmation(): void
    {
        $this->userRepo->create('mismatch@test.com');
        [$id, $rawToken] = $this->createRawToken('mismatch@test.com');
        $csrfToken = CsrfGuard::generateToken();

        $request = new Request('POST', '/password-reset/' . $id, [], [
            '_csrf_token' => $csrfToken,
            'token' => $rawToken,
            'new_password' => 'MyNewSecureP@ss1',
            'confirm_password' => 'Different1@Pass',
        ], [], []);

        $this->controller->submit($request, ['id' => (string) $id]);

        // Token still valid — the mismatch was caught before consuming it.
        $this->assertTrue($this->service->checkToken($id, $rawToken));
    }

    /**
     * Issue #1115: a good link answers with the account's passkeys and
     * live devices, for the form to list each ticked; a dead link lists
     * nothing at all.
     */
    public function testCheckListsTheAccountsPasskeysAndDevicesForAGoodLinkOnly(): void
    {
        $account = $this->userRepo->create('listed@test.com');
        $this->withRevoker();
        $key = $this->passkeys->create($account->id, random_bytes(16), 'pk', 'Mon téléphone');
        $device = $this->devices->create($account->id, 'Ordinateur', 's')->id;
        [$id, $rawToken] = $this->createRawToken('listed@test.com');
        $csrf = CsrfGuard::generateToken();

        $good = json_decode($this->controller->check(
            new Request('POST', '/x', [], ['token' => $rawToken, '_csrf_token' => $csrf], [], []),
            ['id' => (string) $id]
        )->getBody(), true);
        $this->assertSame(
            [
                'valid' => true,
                'passkeys' => [['id' => $key, 'label' => 'Mon téléphone']],
                'devices' => [['id' => $device, 'label' => 'Ordinateur']],
                // No secondary-address service wired here: none listed.
                'secondary_emails' => [],
            ],
            $good
        );

        $dead = json_decode($this->controller->check(
            new Request('POST', '/x', [], ['token' => 'wrong', '_csrf_token' => $csrf], [], []),
            ['id' => (string) $id]
        )->getBody(), true);
        $this->assertSame(['valid' => false], $dead);
    }

    /**
     * The holder unticks the passkey they recognise: it stays, the device
     * still ticked goes, and the message says something was disconnected.
     */
    public function testSubmitKeepsWhatWasListedAndUntickedAndRevokesTheRest(): void
    {
        $account = $this->userRepo->create('keep@test.com');
        $this->withRevoker();
        $mine = $this->passkeys->create($account->id, random_bytes(16), 'pk', 'Le mien');
        $theirs = $this->passkeys->create($account->id, random_bytes(16), 'pk', 'Inconnu');
        $device = $this->devices->create($account->id, 'Inconnu', 's')->id;
        [$id, $rawToken] = $this->createRawToken('keep@test.com');

        $this->controller->submit($this->submitRequest($id, $rawToken, [
            'listed_passkeys' => [(string) $mine, (string) $theirs],
            'revoke_passkeys' => [(string) $theirs],
            'listed_devices' => [(string) $device],
            'revoke_devices' => [(string) $device],
        ]), ['id' => (string) $id]);

        $this->assertSame(
            [$mine],
            array_map(static fn(array $r): int => (int) $r['id'], $this->passkeys->findByUserAccountId($account->id))
        );
        $this->assertTrue($this->devices->findById($device)?->isRevoked());
        $message = (string) (\Core\Http\FlashMessage::get()['message'] ?? '');
        $this->assertStringContainsString('ont été déconnectés', $message);
    }

    /**
     * A form that arrives without its list — no JavaScript, a tampered
     * request — keeps nothing: an access the holder never saw is revoked.
     * An unticked box for an id that was never listed keeps nothing either.
     */
    public function testSubmitWithoutTheListRevokesEverything(): void
    {
        $account = $this->userRepo->create('nolist@test.com');
        $this->withRevoker();
        $this->passkeys->create($account->id, random_bytes(16), 'pk', 'Clé');
        $device = $this->devices->create($account->id, 'Appareil', 's')->id;
        [$id, $rawToken] = $this->createRawToken('nolist@test.com');

        $this->controller->submit($this->submitRequest($id, $rawToken, [
            'revoke_passkeys' => [],
            'listed_devices' => 'not-a-list',
        ]), ['id' => (string) $id]);

        $this->assertSame([], $this->passkeys->findByUserAccountId($account->id));
        $this->assertTrue($this->devices->findById($device)?->isRevoked());
    }

    /**
     * Malformed identifiers are ignored, never cast into an id: « 1abc »
     * must not keep passkey 1.
     */
    public function testSubmitIgnoresIdentifiersThatAreNotPlainPositiveIntegers(): void
    {
        $account = $this->userRepo->create('junk@test.com');
        $this->withRevoker();
        $key = $this->passkeys->create($account->id, random_bytes(16), 'pk', 'Clé');
        [$id, $rawToken] = $this->createRawToken('junk@test.com');

        $this->controller->submit($this->submitRequest($id, $rawToken, [
            'listed_passkeys' => [$key . 'abc', ' ' . $key, '-' . $key, [(string) $key]],
        ]), ['id' => (string) $id]);

        $this->assertSame([], $this->passkeys->findByUserAccountId($account->id));
    }

    /**
     * Nothing to take back, or everything kept: the plain message, with no
     * claim that anything was disconnected.
     */
    public function testSubmitSaysNothingWasDisconnectedWhenNothingWas(): void
    {
        $account = $this->userRepo->create('plain@test.com');
        $this->withRevoker();
        $key = $this->passkeys->create($account->id, random_bytes(16), 'pk', 'Clé');
        [$id, $rawToken] = $this->createRawToken('plain@test.com');

        $this->controller->submit($this->submitRequest($id, $rawToken, [
            'listed_passkeys' => [(string) $key],
        ]), ['id' => (string) $id]);

        $this->assertCount(1, $this->passkeys->findByUserAccountId($account->id));
        $message = (string) (\Core\Http\FlashMessage::get()['message'] ?? '');
        $this->assertStringContainsString('réinitialisé', $message);
        $this->assertStringNotContainsString('déconnectés', $message);
    }

    /**
     * Either kind alone is enough for the message: here only a passkey
     * goes, and then only a device.
     *
     * @return iterable<string, array{0: bool}>
     */
    public static function oneKindOnly(): iterable
    {
        yield 'a passkey only' => [true];
        yield 'a device only' => [false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('oneKindOnly')]
    public function testSubmitSaysSoWhenOnlyOneKindWasDisconnected(bool $passkey): void
    {
        $account = $this->userRepo->create('one@test.com');
        $this->withRevoker();
        if ($passkey) {
            $this->passkeys->create($account->id, random_bytes(16), 'pk', 'Clé');
        } else {
            $this->devices->create($account->id, 'Appareil', 's');
        }
        [$id, $rawToken] = $this->createRawToken('one@test.com');

        $this->controller->submit($this->submitRequest($id, $rawToken, []), ['id' => (string) $id]);

        $message = (string) (\Core\Http\FlashMessage::get()['message'] ?? '');
        $this->assertStringContainsString('ont été déconnectés', $message);
    }

    /**
     * A refused submission (here: an already used link) revokes nothing.
     */
    public function testARefusedSubmissionRevokesNothing(): void
    {
        $account = $this->userRepo->create('refused@test.com');
        $this->withRevoker();
        $this->passkeys->create($account->id, random_bytes(16), 'pk', 'Clé');
        [$id, $rawToken] = $this->createRawToken('refused@test.com');
        $this->pdo->prepare('UPDATE password_reset_tokens SET used = 1 WHERE id = ?')->execute([$id]);

        $this->controller->submit($this->submitRequest($id, $rawToken, []), ['id' => (string) $id]);

        $this->assertCount(1, $this->passkeys->findByUserAccountId($account->id));
    }

    /**
     * Issue #1531: the check lists the secondary addresses of the
     * account's records (address and record only), and the submit removes
     * exactly the ones that came back ticked.
     */
    public function testTheSecondaryAddressesAreListedAndOnlyTheTickedOnesRemoved(): void
    {
        $this->userRepo->create('parent@test.com');
        $secondary = $this->createMock(\Core\Member\AccountSecondaryEmailService::class);
        $secondary->method('listForAccount')->willReturn([
            ['id' => 4, 'email' => 'x@attacker.example', 'status' => 'valid', 'member_id' => 9,
                'member_name' => 'Léa'],
        ]);
        $secondary->expects($this->once())->method('removeForAccount')->with('parent@test.com', [4], $this->isInt());
        $this->service->setSecondaryEmails($secondary);
        [$id, $rawToken] = $this->createRawToken('parent@test.com');

        $checked = json_decode($this->controller->check(
            new Request('POST', '/x', [], ['token' => $rawToken, '_csrf_token' => CsrfGuard::generateToken()], [], []),
            ['id' => (string) $id]
        )->getBody(), true);
        $this->assertSame(
            [['id' => 4, 'email' => 'x@attacker.example', 'member_name' => 'Léa']],
            $checked['secondary_emails']
        );

        $this->controller->submit(
            $this->submitRequest($id, $rawToken, ['remove_secondary_emails' => ['4', 'nope']]),
            ['id' => (string) $id]
        );
        $this->assertStringContainsString('adresses secondaires', \Core\Http\FlashMessage::get()['message'] ?? '');
    }

    /**
     * The addresses are removed after the password and the link are
     * committed: a failure there must not read as a failed reset the holder
     * could not retry. The reset succeeds, the page says what was not done
     * and where to do it, and the journal records it.
     */
    public function testAFailedRemovalOfTheTickedAddressesStillReportsTheResetAndSaysWhatWasNotDone(): void
    {
        $this->userRepo->create('parent@test.com');
        $this->service->setJournalService(
            new \Core\Journal\JournalService(new \Core\Journal\JournalRepository($this->pdo))
        );
        $secondary = $this->createStub(\Core\Member\AccountSecondaryEmailService::class);
        $secondary->method('removeForAccount')->willThrowException(new \PDOException('deadlock'));
        $this->service->setSecondaryEmails($secondary);
        [$id, $rawToken] = $this->createRawToken('parent@test.com');

        $response = $this->controller->submit(
            $this->submitRequest($id, $rawToken, ['remove_secondary_emails' => ['4']]),
            ['id' => (string) $id]
        );

        $this->assertSame('/login', $response->getHeaders()['Location'] ?? null);
        $this->assertFalse($this->service->checkToken($id, $rawToken), 'the link is spent: the reset happened');
        $flash = \Core\Http\FlashMessage::get();
        $this->assertSame('warning', $flash['type'] ?? null);
        $this->assertStringContainsString('réinitialisé', $flash['message'] ?? '');
        $this->assertStringContainsString('n\'ont toutefois pas pu être retirées', $flash['message'] ?? '');
        $this->assertStringContainsString('« Mon compte »', $flash['message'] ?? '');
        $logged = $this->pdo->query(
            "SELECT level FROM event_log WHERE event_type = 'password_reset_secondary_email_removal_failed'"
        )->fetchColumn();
        $this->assertSame('warning', $logged);
    }

    private \Core\Security\WebAuthnCredentialRepository $passkeys;
    private \Core\Contact\Device\DeviceCredentialRepository $devices;

    /**
     * Issue #1932: a completed reset ends the session it was made from, and
     * with it the temporary member mode — journaled with its cause, and not
     * left in the session for the sign-in the reset points to.
     */
    public function testAResetJournalsAndDropsTheTemporaryMember(): void
    {
        $this->userRepo->create('parent@test.com');
        $this->controller->setTemporaryMemberExitJournal(
            new \Core\Member\TemporaryMemberExitJournal(
                new \Core\Journal\JournalService(new \Core\Journal\JournalRepository($this->pdo))
            )
        );
        [$id, $rawToken] = $this->createRawToken('parent@test.com');
        \Core\Member\TemporaryMemberSession::set(42);

        $response = $this->controller->submit($this->submitRequest($id, $rawToken, []), ['id' => (string) $id]);

        $this->assertSame('/login', $response->getHeaders()['Location'] ?? null);
        $this->assertNull(\Core\Member\TemporaryMemberSession::get());
        $rows = $this->pdo->query("SELECT context FROM event_log WHERE event_type = 'temporary_member_removed'")
            ->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertCount(1, $rows);
        $context = json_decode((string) $rows[0], true);
        $this->assertSame(42, $context['member_year_id']);
        $this->assertSame('password_reset', $context['cause']);
    }

    private function withRevoker(): void
    {
        $this->passkeys = new \Core\Security\WebAuthnCredentialRepository($this->pdo);
        $this->devices = new \Core\Contact\Device\DeviceCredentialRepository($this->pdo);
        $this->service->setAccessRevoker(new \Core\Security\AccountAccessRevoker(
            $this->passkeys,
            $this->devices,
            new \Core\Journal\JournalService(new \Core\Journal\JournalRepository($this->pdo))
        ));
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function submitRequest(int $id, string $rawToken, array $extra): Request
    {
        return new Request('POST', '/password-reset/' . $id, [], [
            '_csrf_token' => CsrfGuard::generateToken(),
            'token' => $rawToken,
            'new_password' => 'MyNewSecureP@ss1',
            'confirm_password' => 'MyNewSecureP@ss1',
        ] + $extra, [], []);
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function createRawToken(string $email): array
    {
        $blindIndex = $this->encryption->blindIndex(strtolower($email), 'email');
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = password_hash($rawToken, PASSWORD_DEFAULT);
        $expiresAt = (new \DateTimeImmutable('+60 minutes'))->format('Y-m-d H:i:s');

        $stmt = $this->pdo->prepare(
            'INSERT INTO password_reset_tokens (email_blind_index, token_hash, expires_at) VALUES (?, ?, ?)'
        );
        $stmt->execute([$blindIndex, $tokenHash, $expiresAt]);

        return [(int) $this->pdo->lastInsertId(), $rawToken];
    }

    /**
     * As on the magic-link form (issue #1536): a signed-in session asks for
     * a reset of its own address only, and is told why otherwise.
     */
    public function testASignedInSessionMayAskForAResetOnlyForItsOwnAddress(): void
    {
        AuthSession::login(5, 'me@test.com', 'identified');
        $send = function (string $email): array {
            $request = new Request('POST', '/password-reset/request', [], [
                'email' => $email,
                '_csrf_token' => CsrfGuard::generateToken(),
            ], [], ['REMOTE_ADDR' => '203.0.113.9']);

            return json_decode($this->controller->request($request, [])->getBody(), true);
        };

        $refused = $send('a-family@test.com');
        $this->assertFalse($refused['success']);
        $this->assertSame(\Core\Http\Controller\AuthController::OTHER_ADDRESS_WHILE_SIGNED_IN, $refused['error']);
        $this->assertSame(0, $this->resetTokenCount());

        $this->assertTrue($send('ME@test.com')['success']);
        $this->assertSame(1, $this->resetTokenCount());
    }

    /** The journal line names the signed-in account that asked (issue #1536). */
    public function testTheResetRequestJournalsTheAccountThatAsked(): void
    {
        $this->service->setJournalService(
            new \Core\Journal\JournalService(new \Core\Journal\JournalRepository($this->pdo))
        );

        $account = $this->userRepo->create('me@test.com');

        $this->service->requestReset('me@test.com', $account->id);

        $userId = $this->pdo
            ->query("SELECT user_account_id FROM event_log WHERE event_type = 'password_reset_requested'")
            ->fetchColumn();
        $this->assertSame($account->id, (int) $userId);
    }
}
