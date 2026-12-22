<?php

declare(strict_types=1);

namespace Tests\Modules\Registration\Controller;

use Tests\Core\Mail\Template\EmailTemplateRendererFactory;

use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailException;
use Core\Mail\MailService;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\EncryptionService;
use Core\View\TwigFactory;
use Modules\Registration\Controller\TrackingController;
use Modules\Registration\Repository\ConfirmationSendRepository;
use Modules\Registration\Repository\RegistrationRequestRepository;
use Modules\Registration\Repository\RegistrationSecondaryEmailRepository;
use Modules\Registration\Service\ConfirmationSendLimiter;
use Modules\Registration\Service\RequestStatusService;
use Modules\Registration\Service\SecondaryEmailService;
use Modules\Registration\Service\TrackingService;
use Core\Http\FlashMessage;
use Core\Http\Request;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Registration\RegistrationTestHelper;

/**
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class TrackingControllerTest extends TestCase
{
    private \PDO $pdo;
    private int $expiringRequests = 0;
    private TrackingController $controller;
    private array $created;
    private EncryptionService $encryption;
    private RegistrationRequestRepository $requestRepository;
    private bool $mailRefuses = false;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RegistrationTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        $requestRepository = new RegistrationRequestRepository($this->pdo, $this->encryption);
        $this->requestRepository = $requestRepository;
        $secondaryEmailRepository = new RegistrationSecondaryEmailRepository($this->pdo, $this->encryption);
        $trackingService = new TrackingService($requestRepository, $secondaryEmailRepository, $this->encryption);

        $mailService = $this->createStub(MailService::class);
        // One switch for the tests that need the transport to refuse: it is
        // read when the e-mail is sent, not when the stub is built.
        $mailService->method('send')->willReturnCallback(function (): void {
            if ($this->mailRefuses) {
                throw new MailException('SMTP refused');
            }
        });
        $twig = TwigFactory::create(dirname(__DIR__, 4) . '/core/View/templates', false, [
            'registration' => dirname(__DIR__, 4) . '/modules/registration/views',
        ]);
        $twig->addGlobal('site_name', 'Unité Test');
        $twig->addGlobal('is_authenticated', false);
        $twig->addGlobal('config_mode', false);
        $twig->addGlobal('menus', null);
        $twig->addGlobal('current_path', '/inscriptions/suivi');
        $journalService = new JournalService(new JournalRepository($this->pdo));
        $secondaryEmailService = new SecondaryEmailService(
            $secondaryEmailRepository,
            $mailService,
            EmailTemplateRendererFactory::shippedOnlyForModule($twig, 'registration'),
            $journalService,
            'https://example.com',
            'Unité Test',
            new ConfirmationSendLimiter(new ConfirmationSendRepository($this->pdo))
        );

        $statusService = new RequestStatusService($requestRepository, $journalService);

        $this->controller = new TrackingController(
            $twig, $trackingService, $secondaryEmailService, $requestRepository, $statusService
        );

        $scoutYearId = RegistrationTestHelper::insertScoutYear($this->pdo, '2026-2027', '2026-09-01', '2027-08-31');
        $this->created = $requestRepository->create($scoutYearId, [
            'parent_name' => 'Marie Dupont', 'child_last_name' => 'Dupont', 'child_first_name' => 'Léa',
            'gender' => 'F', 'birth_date' => '2019-01-01', 'street' => 'S', 'number' => '1',
            'postal_code' => '1000', 'city' => 'V', 'email' => 'marie@example.com',
            'phone1' => '000', 'phone2' => null, 'remarks' => null,
        ], null, []);

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        AuthSession::logout();
        $_SESSION = [];
    }

    public function testShowByTokenSucceedsWithCorrectToken(): void
    {
        $response = $this->controller->showByToken(
            new Request('GET', '/inscriptions/suivi/' . $this->created['id'] . '/' . $this->created['tracking_token'], [], [], [], []),
            ['id' => (string) $this->created['id'], 'token' => $this->created['tracking_token']]
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Léa', $response->getBody());
        // Minimal view: never the parent's contact details.
        $this->assertStringNotContainsString('Dupont', $response->getBody());
    }

    public function testShowByTokenFailsWithWrongToken(): void
    {
        $response = $this->controller->showByToken(
            new Request('GET', '/inscriptions/suivi/' . $this->created['id'] . '/wrong', [], [], [], []),
            ['id' => (string) $this->created['id'], 'token' => 'wrong']
        );

        $this->assertSame(404, $response->getStatusCode());
    }

    private function showByToken(int $id, string $token): \Core\Http\Response
    {
        return $this->controller->showByToken(
            new Request('GET', '/inscriptions/suivi/' . $id . '/' . $token, [], [], [], []),
            ['id' => (string) $id, 'token' => $token]
        );
    }

    /**
     * A request whose link expires $modifier from now, written on the row
     * itself (issue #1648).
     *
     * The tests used to file the request « 18 months ago, plus an hour » and
     * let the repository add the 18 months back. Calendar months are not a
     * fixed length: on 30 November at 23:22 that is 31 May 00:22, and
     * 31 May + 18 months clamps to 30 November 00:22 — already past, so
     * « just before its expiry » answered 404. What these tests mean is
     * « expires in an hour » and « expired an hour ago », which no month
     * arithmetic can get wrong. TrackingLinkValidity::expiresAt() has its own
     * tests.
     *
     * @return array{id: int, tracking_token: string}
     */
    private function requestExpiringAt(string $modifier): array
    {
        $request = $this->requestRepository->create(
            $this->scoutYearIdOf($this->created['id']),
            $this->fields('expiry' . $this->expiringRequests++ . '@example.com'),
            null,
            []
        );
        $this->pdo->prepare('UPDATE registration_requests SET tracking_expires_at = ? WHERE id = ?')
            ->execute([(new \DateTimeImmutable($modifier))->format('Y-m-d H:i:s'), $request['id']]);

        return $request;
    }

    /**
     * Issue #932: past its expiry the link answers exactly what a wrong
     * token or an unknown request answers — the same 404, the same body —
     * so nothing tells an expired link from one that never existed.
     */
    public function testAnExpiredLinkAnswersTheSame404AsAWrongTokenOrAnUnknownRequest(): void
    {
        $expired = $this->requestExpiringAt('-1 hour');

        $answers = [
            'expired' => $this->showByToken($expired['id'], $expired['tracking_token']),
            'wrong token' => $this->showByToken($this->created['id'], 'wrong'),
            'unknown request' => $this->showByToken(999999, $this->created['tracking_token']),
        ];

        foreach ($answers as $label => $response) {
            $this->assertSame(404, $response->getStatusCode(), $label);
            $this->assertSame($answers['wrong token']->getBody(), $response->getBody(), $label);
            $this->assertStringNotContainsString('Léa', $response->getBody(), $label);
        }
    }

    public function testTheLinkStillWorksJustBeforeItsExpiry(): void
    {
        $almost = $this->requestExpiringAt('+1 hour');

        $this->assertSame(200, $this->showByToken($almost['id'], $almost['tracking_token'])->getStatusCode());
    }

    /**
     * The identified access by e-mail address is another door: an expired
     * token link changes nothing about it (issue #932).
     */
    public function testTheIdentifiedAccessIgnoresTheLinkExpiry(): void
    {
        $this->pdo->exec('UPDATE registration_requests SET tracking_expires_at = \'2000-01-01 00:00:00\' WHERE id = '
            . $this->created['id']);
        AuthSession::login(1, 'marie@example.com', 'identified');

        $this->assertSame(404, $this->showByToken($this->created['id'], $this->created['tracking_token'])->getStatusCode());

        $response = $this->controller->showLinked(
            new Request('GET', '/inscriptions/suivi/demande/' . $this->created['id'], [], [], [], []),
            ['id' => (string) $this->created['id']]
        );
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Léa', $response->getBody());
    }

    public function testADeletedRequestHasNoLinkLeft(): void
    {
        $this->pdo->exec('DELETE FROM registration_requests WHERE id = ' . $this->created['id']);

        $this->assertSame(404, $this->showByToken($this->created['id'], $this->created['tracking_token'])->getStatusCode());
    }

    /**
     * @return array<string, mixed>
     */
    private function fields(string $email): array
    {
        return [
            'parent_name' => 'Marie Dupont', 'child_last_name' => 'Dupont', 'child_first_name' => 'Léa',
            'gender' => 'F', 'birth_date' => '2019-01-01', 'street' => 'S', 'number' => '1',
            'postal_code' => '1000', 'city' => 'V', 'email' => $email,
            'phone1' => '000', 'phone2' => null, 'remarks' => null,
        ];
    }

    private function scoutYearIdOf(int $requestId): int
    {
        return (int) $this->pdo->query('SELECT scout_year_id FROM registration_requests WHERE id = ' . $requestId)
            ->fetchColumn();
    }

    /**
     * The module spec's own rule: a parent must not discover an acceptance
     * before the acceptance email has actually been sent (a chief deciding
     * on Friday and sending on Monday). Both tracking views used to render
     * the raw `status` column, which bypassed
     * Service\RequestStatusService::visibleStatus() entirely.
     */
    public function testTokenViewHidesAnAcceptanceUntilItsEmailIsSent(): void
    {
        $this->requestRepository->updateStatus($this->created['id'], 'accepted', null);

        $body = $this->controller->showByToken(
            new Request('GET', '/inscriptions/suivi/' . $this->created['id'] . '/' . $this->created['tracking_token'], [], [], [], []),
            ['id' => (string) $this->created['id'], 'token' => $this->created['tracking_token']]
        )->getBody();

        // The label now flows through the shared status_badge partial, whose
        // {{ label }} output escapes the apostrophe.
        $this->assertStringContainsString('En attente d&#039;examen', $body);
        $this->assertStringNotContainsString('Acceptée', $body);
        // The raw enum must never reach a parent-facing surface either.
        $this->assertStringNotContainsString('accepted', $body);
    }

    public function testTokenViewShowsTheAcceptanceOnceItsEmailWentOut(): void
    {
        $this->requestRepository->updateStatus($this->created['id'], 'accepted', null);
        RegistrationTestHelper::recordDecisionEmailSent($this->pdo, $this->created['id'], 'accepted');

        $body = $this->controller->showByToken(
            new Request('GET', '/inscriptions/suivi/' . $this->created['id'] . '/' . $this->created['tracking_token'], [], [], [], []),
            ['id' => (string) $this->created['id'], 'token' => $this->created['tracking_token']]
        )->getBody();

        $this->assertStringContainsString('Acceptée', $body);
    }

    /**
     * R3 on the family's own page: the acceptance e-mail went out, then the
     * unit refused. Both views go back to « en attente » — the acceptance
     * e-mail says nothing about the refusal — until the refusal e-mail
     * itself leaves.
     */
    public function testAChangedDecisionStaysHiddenUntilItsOwnEmailLeaves(): void
    {
        $this->requestRepository->updateStatus($this->created['id'], 'accepted', null);
        RegistrationTestHelper::recordDecisionEmailSent($this->pdo, $this->created['id'], 'accepted');
        $this->assertStringContainsString('Acceptée', $this->tokenView());

        $this->requestRepository->updateStatus($this->created['id'], 'refused', new \DateTimeImmutable());
        foreach (['token' => $this->tokenView(), 'linked' => $this->linkedView()] as $view => $body) {
            $this->assertStringContainsString('En attente d&#039;examen', $body, $view);
            $this->assertStringNotContainsString('Refusée', $body, $view);
            $this->assertStringNotContainsString('Acceptée', $body, $view);
        }

        RegistrationTestHelper::recordDecisionEmailSent($this->pdo, $this->created['id'], 'refused');
        foreach (['token' => $this->tokenView(), 'linked' => $this->linkedView()] as $view => $body) {
            $this->assertStringContainsString('Refusée', $body, $view);
        }
    }

    public function testFullViewHidesARefusalUntilItsEmailIsSent(): void
    {
        AuthSession::login(1, 'marie@example.com', 'identified');
        $this->requestRepository->updateStatus($this->created['id'], 'refused', new \DateTimeImmutable());

        $body = $this->controller->showLinked(
            new Request('GET', '/inscriptions/suivi/demande/' . $this->created['id'], [], [], [], []),
            ['id' => (string) $this->created['id']]
        )->getBody();

        // The label now flows through the shared status_badge partial, whose
        // {{ label }} output escapes the apostrophe.
        $this->assertStringContainsString('En attente d&#039;examen', $body);
        $this->assertStringNotContainsString('Refusée', $body);
    }

    public function testShowLinkedRejectsAnUnauthenticatedVisitor(): void
    {
        $response = $this->controller->showLinked(
            new Request('GET', '/inscriptions/suivi/demande/' . $this->created['id'], [], [], [], []),
            ['id' => (string) $this->created['id']]
        );

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testShowLinkedRejectsAnIdentifiedVisitorWithAnUnrelatedEmail(): void
    {
        AuthSession::login(1, 'stranger@example.com', 'identified');

        $response = $this->controller->showLinked(
            new Request('GET', '/inscriptions/suivi/demande/' . $this->created['id'], [], [], [], []),
            ['id' => (string) $this->created['id']]
        );

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testShowLinkedSucceedsForTheOriginEmail(): void
    {
        AuthSession::login(1, 'marie@example.com', 'identified');

        $response = $this->controller->showLinked(
            new Request('GET', '/inscriptions/suivi/demande/' . $this->created['id'], [], [], [], []),
            ['id' => (string) $this->created['id']]
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Dupont', $response->getBody());
    }

    public function testAddEmailRejectsAnUnrelatedVisitor(): void
    {
        AuthSession::login(1, 'stranger@example.com', 'identified');

        $response = $this->controller->addEmail(
            new Request('POST', '/inscriptions/suivi/demande/' . $this->created['id'] . '/emails', [], [
                '_csrf_token' => CsrfGuard::generateToken(), 'email' => 'secondary@example.com',
            ], [], []),
            ['id' => (string) $this->created['id']]
        );

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM registration_secondary_emails')->fetchColumn());
    }

    /**
     * Issue #1126: past the five-address cap, the linked family is told so
     * in French and nothing is written.
     */
    public function testAddEmailPastTheCapFlashesTheRefusalAndWritesNothing(): void
    {
        AuthSession::login(1, 'marie@example.com', 'identified');
        $add = fn(string $email) => $this->controller->addEmail(
            new Request('POST', '/inscriptions/suivi/demande/' . $this->created['id'] . '/emails', [], [
                '_csrf_token' => CsrfGuard::generateToken(), 'email' => $email,
            ], [], []),
            ['id' => (string) $this->created['id']]
        );
        for ($i = 1; $i <= SecondaryEmailService::MAX_SECONDARY_EMAILS; $i++) {
            $add("secondary{$i}@example.com");
        }
        FlashMessage::get();

        $response = $add('one-too-many@example.com');

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('error', FlashMessage::get()['type'] ?? null);
        $this->assertSame(
            SecondaryEmailService::MAX_SECONDARY_EMAILS,
            (int) $this->pdo->query('SELECT COUNT(*) FROM registration_secondary_emails')->fetchColumn()
        );
    }

    /**
     * Issue #1915: a session older than the recent-login window confirms who
     * it is before it can give an address the child's access.
     */
    public function testAddEmailWithAnOldSessionAsksToSignInAgain(): void
    {
        AuthSession::login(1, 'marie@example.com', 'identified');
        $_SESSION['_auth']['authenticated_at'] = time() - 3600;

        $response = $this->controller->addEmail(
            new Request('POST', '/inscriptions/suivi/demande/' . $this->created['id'] . '/emails', [], [
                '_csrf_token' => CsrfGuard::generateToken(), 'email' => 'secondary@example.com',
            ], [], []),
            ['id' => (string) $this->created['id']]
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertStringContainsString('reauth=1', (string) ($response->getHeaders()['Location'] ?? ''));
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM registration_secondary_emails')->fetchColumn());
    }

    private function addAddressAsTheLinkedFamily(string $address): void
    {
        AuthSession::login(1, 'marie@example.com', 'identified');
        $this->controller->addEmail(
            new Request('POST', '/inscriptions/suivi/demande/' . $this->created['id'] . '/emails', [], [
                '_csrf_token' => CsrfGuard::generateToken(), 'email' => $address,
            ], [], []),
            ['id' => (string) $this->created['id']]
        );
    }

    public function testAddEmailSaysTheConfirmationWasSentWhenItWas(): void
    {
        $this->addAddressAsTheLinkedFamily('secondary@example.com');

        $this->assertSame(
            ['type' => 'success', 'message' => 'Adresse ajoutée — un email de confirmation vient d\'être envoyé.'],
            FlashMessage::get()
        );
    }

    /**
     * The transport refuses the e-mail: the address is kept, pending, but
     * the family is no longer told a confirmation « vient d'être envoyé »
     * (#1236) — it did not, and nothing else would tell them.
     */
    public function testAddEmailDoesNotClaimAConfirmationThatDidNotLeave(): void
    {
        $this->mailRefuses = true;

        $this->addAddressAsTheLinkedFamily('secondary@example.com');

        $flash = FlashMessage::get();
        $this->assertSame('success', $flash['type'] ?? null, 'the address was added: this is not an error');
        $this->assertSame(
            'Adresse ajoutée, mais l\'email de confirmation n\'a pas pu partir — réessayez plus tard.',
            $flash['message'] ?? null
        );
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM registration_secondary_emails')->fetchColumn());
    }

    /**
     * A family linked to two requests cannot remove the address of one
     * through the other's page: the address is not found there, the
     * family is told so, and the row stays.
     */
    public function testRemovingAnAddressOfAnotherRequestIsRefusedAndKeepsIt(): void
    {
        $sibling = $this->requestRepository->create(
            $this->scoutYearIdOf($this->created['id']),
            $this->fields('marie@example.com'),
            null,
            []
        );
        $siblingAddressId = (new RegistrationSecondaryEmailRepository($this->pdo, $this->encryption))->create(
            $sibling['id'],
            'papa@example.com',
            str_repeat('0', 64),
            new \DateTimeImmutable('+48 hours')
        );
        AuthSession::login(1, 'marie@example.com', 'identified');

        $response = $this->controller->removeEmail(
            new Request(
                'POST',
                '/inscriptions/suivi/demande/' . $this->created['id'] . '/emails/' . $siblingAddressId . '/remove',
                [],
                ['_csrf_token' => CsrfGuard::generateToken()],
                [],
                []
            ),
            ['id' => (string) $this->created['id'], 'email_id' => (string) $siblingAddressId]
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(
            '/inscriptions/suivi/demande/' . $this->created['id'],
            $response->getHeaders()['Location'] ?? null
        );
        $this->assertSame(['type' => 'error', 'message' => 'Adresse introuvable.'], FlashMessage::get());
        $this->assertSame(
            1,
            (int) $this->pdo->query('SELECT COUNT(*) FROM registration_secondary_emails')->fetchColumn()
        );
    }

    /**
     * Issue #843: the recommendation, its explanation and the refusal
     * reason are the staff's alone. Neither tracking view — by token, or
     * linked to the visitor's account — shows any of them, even when the
     * request has a recommendation and, once refused for either reason, a
     * visible refusal (« Autre » completed by IT-11).
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusalReasons')]
    public function testNeitherTrackingViewShowsTheRecommendationOrTheRefusalReason(string $reason): void
    {
        $explanation = $this->recommendationFor($this->created['id']);
        $this->assertStringStartsWith('Oui — ', $explanation, 'the request has a recommendation to hide');

        $pages = [
            $this->tokenView(),
            $this->linkedView(),
        ];
        $this->requestRepository->updateStatus($this->created['id'], 'refused', new \DateTimeImmutable(), $reason);
        RegistrationTestHelper::recordDecisionEmailSent($this->pdo, $this->created['id'], 'refused');
        $refusedPages = [$this->tokenView(), $this->linkedView()];
        foreach ($refusedPages as $body) {
            $this->assertStringContainsString('Refusée', $body, 'the refusal itself is visible once its e-mail left');
        }

        $label = \Modules\Registration\Repository\RegistrationRequest::REFUSAL_REASON_LABELS[$reason];
        foreach (array_merge($pages, $refusedPages) as $body) {
            $this->assertStringNotContainsString($explanation, $body);
            $this->assertStringNotContainsString('Toujours Oui', $body);
            $this->assertStringNotContainsString('Pas de place', $body);
            $this->assertStringNotContainsString('no_room', $body);
            $this->assertStringNotContainsString('recommandation', mb_strtolower($body));
            // The reason as the fiche shows it (« Motif : … »), whichever
            // it is — « Autre » as a word of its own, since the full view
            // legitimately says « Autre unité Les Scouts ».
            $this->assertStringNotContainsString('Motif', $body);
            $this->assertDoesNotMatchRegularExpression('/(>|:)\s*' . preg_quote($label, '/') . '\s*</u', $body);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function refusalReasons(): array
    {
        return [
            'Pas de place' => [\Modules\Registration\Repository\RegistrationRequest::REFUSAL_NO_ROOM],
            'Autre' => [\Modules\Registration\Repository\RegistrationRequest::REFUSAL_OTHER],
        ];
    }

    /**
     * Issue #843, IT-10/IT-11: an acceptance the site took on its own is,
     * for the family, an acceptance like any other — hidden until its
     * e-mail left, then « Acceptée », and nothing more: neither tracking
     * view says it was automatic, nor why the site took it.
     */
    public function testAnAutomaticAcceptanceReadsToTheFamilyAsAPlainAcceptance(): void
    {
        $explanation = $this->recommendationFor($this->created['id']);
        $request = $this->requestRepository->findById($this->created['id']);
        $this->assertNotNull($request);
        $journal = new JournalService(new JournalRepository($this->pdo));

        (new RequestStatusService($this->requestRepository, $journal))->accept($request, null, automatic: true);
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM event_log WHERE event_type = ? AND context LIKE ?');
        $stmt->execute(['registration_request_status_changed', '%"automatic":true%']);
        $marked = $stmt->fetchColumn();
        $this->assertSame(1, (int) $marked, 'the staff side does mark the acceptance automatic');
        $before = [$this->tokenView(), $this->linkedView()];
        RegistrationTestHelper::recordDecisionEmailSent($this->pdo, $this->created['id'], 'accepted');
        $after = [$this->tokenView(), $this->linkedView()];

        foreach ($before as $body) {
            $this->assertStringContainsString('En attente d&#039;examen', $body, 'hidden until its e-mail left');
        }
        foreach ($after as $body) {
            $this->assertStringContainsString('Acceptée', $body);
        }
        foreach (array_merge($before, $after) as $body) {
            $this->assertStringNotContainsString('automatique', $body);
            $this->assertStringNotContainsString($explanation, $body);
            $this->assertStringNotContainsString('Toujours Oui', $body);
            $this->assertStringNotContainsString('recommandation', mb_strtolower($body));
        }
    }

    /**
     * Issue #843, IT-04: what the decision dialog writes — the internal
     * note, the refusal reason — stays on the staff side. Refused from the
     * dialog with a note and « Pas de place », then its e-mail gone, the
     * request shows « Refusée » to the family, and nothing else of the
     * decision: neither tracking view carries the note or the reason.
     */
    public function testNothingTheDecisionDialogWritesReachesEitherTrackingView(): void
    {
        $note = 'Famille rappelée : pas de place chez les Baladins';
        $settings = new \Core\Config\SettingService(new \Core\Config\SettingRepository($this->pdo));
        RegistrationTestHelper::registerManifestSettings($settings);
        foreach ([
            \Core\ScoutYear\ScoutYearResolver::SETTING_PUBLIC_YEAR => 'Public',
            \Core\ScoutYear\ScoutYearResolver::SETTING_STAFF_YEAR => 'Staff',
        ] as $key => $label) {
            $settings->register($key, '0', 'number', $label, 'desc', null, '^[0-9]+$', null, false);
        }
        $request = $this->requestRepository->findById($this->created['id']);
        $this->assertNotNull($request);
        $settings->setInternal(\Core\ScoutYear\ScoutYearResolver::SETTING_PUBLIC_YEAR, (string) $request->scoutYearId);
        $journal = new JournalService(new JournalRepository($this->pdo));
        $decisions = RegistrationTestHelper::decisionService(
            $this->pdo,
            $this->encryption,
            $settings,
            new RequestStatusService($this->requestRepository, $journal)
        );

        $decisions->decide(
            $request,
            'refuse',
            $note,
            \Modules\Registration\Repository\RegistrationRequest::REFUSAL_NO_ROOM,
            null
        );
        $this->assertSame($note, $this->requestRepository->findById($this->created['id'])?->internalNotes);
        $before = [$this->tokenView(), $this->linkedView()];
        RegistrationTestHelper::recordDecisionEmailSent($this->pdo, $this->created['id'], 'refused');
        $after = [$this->tokenView(), $this->linkedView()];

        foreach ($after as $body) {
            $this->assertStringContainsString('Refusée', $body, 'the refusal itself is visible once its e-mail left');
        }
        foreach (array_merge($before, $after) as $body) {
            $this->assertStringNotContainsString('Famille rappelée', $body);
            $this->assertStringNotContainsString('Pas de place', $body);
            $this->assertStringNotContainsString('no_room', $body);
            $this->assertStringNotContainsString('Note interne', $body);
        }
    }

    private function tokenView(): string
    {
        $path = '/inscriptions/suivi/' . $this->created['id'] . '/' . $this->created['tracking_token'];

        return (string) $this->controller->showByToken(
            new Request('GET', $path, [], [], [], []),
            ['id' => (string) $this->created['id'], 'token' => $this->created['tracking_token']]
        )->getBody();
    }

    private function linkedView(): string
    {
        AuthSession::login(1, 'marie@example.com', 'identified');
        try {
            return (string) $this->controller->showLinked(
                new Request('GET', '/inscriptions/suivi/demande/' . $this->created['id'], [], [], [], []),
                ['id' => (string) $this->created['id']]
            )->getBody();
        } finally {
            AuthSession::logout();
        }
    }

    /**
     * The explanation the staff would read for request $id — computed by the
     * real service, on a slot with room left.
     */
    private function recommendationFor(int $id): string
    {
        $settings = new \Core\Config\SettingService(new \Core\Config\SettingRepository($this->pdo));
        RegistrationTestHelper::registerManifestSettings($settings);
        foreach ([
            \Core\ScoutYear\ScoutYearResolver::SETTING_PUBLIC_YEAR => 'Public',
            \Core\ScoutYear\ScoutYearResolver::SETTING_STAFF_YEAR => 'Staff',
        ] as $key => $label) {
            $settings->register($key, '0', 'number', $label, 'desc', null, '^[0-9]+$', null, false);
        }
        $request = $this->requestRepository->findById($id);
        $this->assertNotNull($request);
        $settings->setInternal(\Core\ScoutYear\ScoutYearResolver::SETTING_PUBLIC_YEAR, (string) $request->scoutYearId);
        $baladins = RegistrationTestHelper::insertAgeBranch($this->pdo, 'BALA', 'Baladins', 10);
        (new \Modules\Registration\Repository\SlotCapacityRepository($this->pdo))->upsert($baladins, 2, 15);

        $scoutYears = new \Core\Config\ScoutYearService($this->pdo);
        $service = new \Modules\Registration\Service\RecommendationService(
            $this->requestRepository,
            RegistrationTestHelper::slotService($this->pdo, $this->encryption, $settings),
            new \Modules\Registration\Repository\AgeBracketRepository($this->pdo),
            $scoutYears,
            new \Core\ScoutYear\ScoutYearResolver(
                $scoutYears,
                $settings,
                new \Core\Import\MemberYearRepository($this->pdo)
            ),
            new \Modules\Registration\Service\PriorityOrderService($settings)
        );

        return (string) $service->forRequest($request)?->explanation;
    }
}
