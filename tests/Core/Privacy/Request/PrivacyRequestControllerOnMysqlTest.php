<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy\Request;

use Core\Config\AppConfig;
use Core\Http\Controller\PrivacyRequestController;
use Core\Http\FlashMessage;
use Core\Http\FrontController;
use Core\Http\Request;
use Core\Http\Router;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Privacy\PrivacySubjectRepository;
use Core\Privacy\Request\PrivacyRequestRepository;
use Core\Privacy\Request\Copy\PrivacyExportRepository;
use Core\Privacy\Request\PrivacyRequestService;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Core\Http\Controller\PrivacyRequestControllerRbacTest;
use Tests\TestTwig;
use Tests\UsesProductionEngine;

/**
 * Configuration › RGPD › Demandes (chantier RGPD, IT-10) through its
 * controller, on the engine production runs: a filing is journaled with
 * its id, type and status only; a refusal re-renders the form with 422 on
 * what was typed and journals nothing; a stale follow-up shows the request
 * as it now stands with what was typed beside it.
 */
#[Group('database')]
final class PrivacyRequestControllerOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    /** Names somebody, with markup: escaped on the page, never journaled. */
    private const DETAILS = 'Retirer les photos de <b>Léa</b> Dupont';

    private \PDO $pdo;

    private PrivacyRequestService $service;

    private PrivacyRequestController $controller;

    private int $accountId;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }
        $_SESSION = [];
        $_POST = [];

        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $accounts = new UserAccountRepository($this->pdo, $encryption);
        $this->accountId = $accounts->create('demandes@test.be', true)->id;
        AuthSession::login($this->accountId, 'demandes@test.be', 'superadmin');

        $this->service = new PrivacyRequestService(
            new PrivacyRequestRepository($this->pdo, $encryption),
            new PrivacySubjectRepository($this->pdo, $encryption),
            $accounts
        );
        $twig = TestTwig::create();
        $twig->addGlobal('is_authenticated', true);
        $twig->addGlobal('current_user_role', 'superadmin');
        $twig->addGlobal('current_path', PrivacyRequestController::PATH);
        $twig->addGlobal('route_breadcrumb', ['label' => 'Demandes RGPD', 'parents' => ['Configuration']]);
        $twig->addGlobal('route_breadcrumb_ancestors', [['label' => 'RGPD', 'url' => '/config/rgpd']]);

        $this->controller = new PrivacyRequestController($twig, $this->service, new JournalService(new JournalRepository($this->pdo)));
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        $_POST = [];
    }

    public function testTheEmptyPageOffersTheFormAndTheRail(): void
    {
        $body = $this->index();

        $this->assertMatchesRegularExpression('#href="/config/rgpd/demandes"[^>]*aria-current="page"|aria-current="page"[^>]*href="/config/rgpd/demandes"#', $body);
        $this->assertStringContainsString('Aucune demande enregistrée.', $body);
        $this->assertMatchesRegularExpression('#<details class="card mb-4" id="rgpd-request-add" open>#', $body);
        $this->assertStringContainsString('data-search-url="/config/rgpd/demandes/membres"', $body);
        $this->assertStringContainsString('Portabilité (article 20)', $body);
        $this->assertStringContainsString('7 jours avant son échéance', $body);
    }

    public function testAFilingIsJournaledWithItsIdTypeAndStatusOnlyAndOpensItsPage(): void
    {
        $response = $this->controller->create($this->form('/nouvelle', $this->filing()), []);

        $this->assertSame(302, $response->getStatusCode());
        $id = (int) $this->pdo->query('SELECT MAX(id) FROM privacy_requests')->fetchColumn();
        $this->assertSame(PrivacyRequestController::PATH . '/' . $id, $response->getHeaders()['Location'] ?? null);
        $this->assertSame('success', FlashMessage::get()['type'] ?? null);
        $lines = $this->journal('privacy_request_created');
        $this->assertCount(1, $lines);
        $this->assertSame('info', $lines[0]['level']);
        $this->assertSame($this->accountId, (int) $lines[0]['user_account_id']);
        $this->assertEquals(['request_id' => $id, 'type' => 'erasure', 'status' => 'received'], json_decode((string) $lines[0]['context'], true));
        $this->assertStringNotContainsString('Dupont', $lines[0]['description'] . $lines[0]['context']);
        $this->assertStringNotContainsString('example.org', $lines[0]['description'] . $lines[0]['context']);

        $page = $this->show($id);
        $this->assertStringContainsString('Retirer les photos de &lt;b&gt;Léa&lt;/b&gt; Dupont', $page, 'Escaped.');
        $this->assertStringNotContainsString('<b>Léa</b>', $page);
        $this->assertStringContainsString('lea@example.org', $page);
        $this->assertStringContainsString('name="revision" value="1"', $page);
        $this->assertStringContainsString('Effacement', $page);

        $list = $this->index();
        $this->assertStringContainsString('href="/config/rgpd/demandes/' . $id . '"', $list);
        $this->assertDoesNotMatchRegularExpression('#id="rgpd-request-add" open#', $list, 'The form closes once a request exists.');
    }

    public function testARefusedFilingReRendersTheFormWith422OnWhatWasTypedAndJournalsNothing(): void
    {
        $response = $this->controller->create($this->form('/nouvelle', ['received_on' => '2999-01-01'] + $this->filing()), []);

        $this->assertSame(422, $response->getStatusCode());
        $body = $response->getBody();
        $this->assertStringContainsString('La date de réception ne peut pas être dans le futur.', $body);
        $this->assertStringContainsString('value="2999-01-01"', $body);
        $this->assertStringContainsString('Retirer les photos de &lt;b&gt;Léa&lt;/b&gt; Dupont', $body, 'What was typed, escaped.');
        $this->assertStringContainsString('value="lea@example.org"', $body);
        $this->assertMatchesRegularExpression('#id="rgpd-request-subject-email"[^>]*checked#', $body);
        $this->assertMatchesRegularExpression('#id="rgpd-request-add" open#', $body);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM privacy_requests')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type LIKE 'privacy_request%'")->fetchColumn());
        $this->assertSame([], $_SESSION['flash'] ?? [], 'Nothing parked in the session.');
    }

    public function testAStatusChangeIsJournaledAndAFieldChangeNamesItsKeysOnly(): void
    {
        $id = $this->filed();

        $response = $this->controller->update($this->form('/suivi', $this->followUp($id, 1, ['status' => 'completed', 'details' => 'Autre <i>texte</i>'])), []);

        $this->assertSame(302, $response->getStatusCode());
        $status = $this->journal('privacy_request_status_changed');
        $this->assertCount(1, $status);
        $this->assertEquals(['request_id' => $id, 'type' => 'erasure', 'status' => 'completed'], json_decode((string) $status[0]['context'], true));
        $fields = $this->journal('privacy_request_updated');
        $this->assertCount(1, $fields);
        $this->assertEquals(
            ['request_id' => $id, 'type' => 'erasure', 'status' => 'completed', 'fields' => ['details']],
            json_decode((string) $fields[0]['context'], true)
        );
        $this->assertStringNotContainsString('texte', $fields[0]['description'] . $fields[0]['context']);
        $this->assertStringContainsString('clôturée le', $this->show($id));
    }

    public function testAnUnchangedSaveJournalsNothing(): void
    {
        $id = $this->filed();

        $this->controller->update($this->form('/suivi', $this->followUp($id, 1, [])), []);

        $this->assertSame('warning', FlashMessage::get()['type'] ?? null);
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type <> 'privacy_request_created'")->fetchColumn());
    }

    public function testAStaleFollowUpShowsTheRequestAsItNowStandsWithWhatWasTypedBeside(): void
    {
        $id = $this->filed();
        $this->controller->update($this->form('/suivi', $this->followUp($id, 1, ['status' => 'in_progress'])), []);

        $response = $this->controller->update($this->form('/suivi', $this->followUp($id, 1, ['status' => 'refused', 'details' => 'Ma version'])), []);

        $this->assertSame(422, $response->getStatusCode());
        $body = $response->getBody();
        $this->assertStringContainsString('a été modifiée depuis l&#039;affichage de la page', $body);
        $this->assertStringContainsString('Ce que vous aviez saisi', $body);
        $this->assertStringContainsString('Ma version', $body);
        $this->assertStringContainsString('name="revision" value="2"', $body, 'The form now carries the request as it stands.');
        $this->assertMatchesRegularExpression('#<option value="in_progress" selected>#', $body);
        $this->assertSame('in_progress', $this->pdo->query('SELECT status FROM privacy_requests')->fetchColumn());
        $this->assertCount(1, $this->journal('privacy_request_status_changed'), 'Only the first save.');
    }

    public function testAnInvalidFollowUpKeepsThePostedRevisionAndValues(): void
    {
        $id = $this->filed();

        $response = $this->controller->update($this->form('/suivi', $this->followUp($id, 1, ['extension_notified_on' => '2026-01-01', 'details' => 'Gardé'])), []);

        $this->assertSame(422, $response->getStatusCode());
        $body = $response->getBody();
        $this->assertStringContainsString('La prolongation doit être annoncée', $body);
        $this->assertStringContainsString('name="revision" value="1"', $body);
        $this->assertStringContainsString('>Gardé</textarea>', $body);
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type <> 'privacy_request_created'")->fetchColumn());
    }

    public function testANoteIsJournaledWithoutItsTextAndAnEmptyOneIsRefused(): void
    {
        $id = $this->filed();

        $refused = $this->controller->addNote($this->form('/note', ['id' => (string) $id, 'note' => '   ']), []);
        $this->assertSame(422, $refused->getStatusCode());
        $this->assertStringContainsString('Écrivez la note avant de l&#039;ajouter.', $refused->getBody());

        $this->controller->addNote($this->form('/note', ['id' => (string) $id, 'note' => 'Appelé <b>Marie</b>']), []);
        $lines = $this->journal('privacy_request_note_added');
        $this->assertCount(1, $lines);
        $this->assertStringNotContainsString('Marie', $lines[0]['description'] . $lines[0]['context']);
        $this->assertStringContainsString('Appelé &lt;b&gt;Marie&lt;/b&gt;', $this->show($id));
    }

    public function testAMissingRequestIs404AndAFormWithoutAValidTokenRecordsNothing(): void
    {
        $response = $this->controller->show(new Request('GET', PrivacyRequestController::PATH . '/999', [], [], [], []), ['id' => '999']);
        $this->assertSame(404, $response->getStatusCode());

        $this->controller->create(new Request('POST', PrivacyRequestController::PATH . '/nouvelle', [], $this->filing(), [], []), []);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM privacy_requests')->fetchColumn());
    }

    public function testARoutedFilingFromAnAdminIsRefusedAndRecordsNothing(): void
    {
        AuthSession::login(2, 'chef-unite@test.be', 'admin');
        $path = '/config/rgpd/demandes/nouvelle';
        $route = PrivacyRequestControllerRbacTest::registeredRoute('POST', $path);
        $router = new Router();
        $router->addRoute('POST', $path, PrivacyRequestController::class, $route['action'], $route['role']);
        $configFile = sys_get_temp_dir() . '/test_privacy_request_config_' . uniqid() . '.php';
        file_put_contents($configFile, "<?php\nreturn ['site_name' => 'Test', 'debug' => false];");
        $front = new FrontController($router, TestTwig::create(), new AppConfig($configFile));
        $front->registerController(PrivacyRequestController::class, $this->controller);
        @unlink($configFile);

        $response = $front->handle($this->form('/nouvelle', $this->filing()));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM privacy_requests')->fetchColumn());
    }

    // ── Deleting a request filed by mistake (IT-12) ────────────────────

    public function testAReceivedRequestWithoutANoteOffersItsDeletionBehindAConfirmation(): void
    {
        $page = $this->show($this->filed());

        $this->assertStringContainsString('id="rgpd-request-delete"', $page);
        $this->assertMatchesRegularExpression(
            '#<form method="post" action="/config/rgpd/demandes/supprimer"\s+data-confirm="Supprimer cette demande \?[^"]+"#',
            $page
        );
        $this->assertStringContainsString('name="_csrf_token"', $page);
    }

    public function testTheDeletionIsJournaledWithTheRequestIdAndTheAccountOnly(): void
    {
        $id = $this->filed();

        $response = $this->controller->delete($this->form('/supprimer', ['id' => (string) $id, 'revision' => '1']), []);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(PrivacyRequestController::PATH, $response->getHeaders()['Location'] ?? null);
        $this->assertSame('success', FlashMessage::get()['type'] ?? null);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM privacy_requests')->fetchColumn());
        $lines = $this->journal('privacy_request_deleted');
        $this->assertCount(1, $lines);
        $this->assertSame('security', $lines[0]['level']);
        $this->assertSame($this->accountId, (int) $lines[0]['user_account_id']);
        $context = json_decode((string) $lines[0]['context'], true);
        $this->assertIsArray($context);
        ksort($context);
        $this->assertSame(['request_id' => $id], $context);
        foreach (['Dupont', 'Léa', 'lea@example.org', 'photos'] as $personal) {
            $this->assertStringNotContainsString($personal, $lines[0]['description'] . $lines[0]['context']);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function statusesPastReceived(): array
    {
        return ['en cours' => ['in_progress'], 'traitée' => ['completed'], 'refusée' => ['refused'], 'retirée' => ['withdrawn']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('statusesPastReceived')]
    public function testARequestPastReceivedHidesTheDeletionAndRefusesItIn422(string $status): void
    {
        $id = $this->filed();
        $this->controller->update($this->form('/suivi', $this->followUp($id, 1, ['status' => $status])), []);
        $this->assertStringNotContainsString('id="rgpd-request-delete"', $this->show($id));

        $response = $this->controller->delete($this->form('/supprimer', ['id' => (string) $id, 'revision' => '2']), []);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('Seule une demande au statut « Reçue » peut être supprimée.', html_entity_decode($response->getBody(), ENT_QUOTES | ENT_HTML5));
        $this->assertStringNotContainsString('action="/config/rgpd/demandes/supprimer"', $response->getBody());
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM privacy_requests')->fetchColumn());
        $this->assertSame([], $this->journal('privacy_request_deleted'));
    }

    public function testARequestWithANoteHidesTheDeletionAndRefusesIt(): void
    {
        $id = $this->filed();
        $this->controller->addNote($this->form('/note', ['id' => (string) $id, 'note' => 'Appelé Marie']), []);
        $this->assertStringNotContainsString('id="rgpd-request-delete"', $this->show($id));

        $response = $this->controller->delete($this->form('/supprimer', ['id' => (string) $id, 'revision' => '1']), []);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('Une demande qui a une note de suivi ne peut pas être supprimée', html_entity_decode($response->getBody(), ENT_QUOTES | ENT_HTML5));
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM privacy_requests')->fetchColumn());
        $this->assertSame([], $this->journal('privacy_request_deleted'));
    }

    public function testWhileACopyExistsThePageSendsToTheCopyInsteadOfOfferingTheDeletion(): void
    {
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $exports = new PrivacyExportRepository($this->pdo, $encryption);
        $controller = new PrivacyRequestController(
            TestTwig::create(),
            new PrivacyRequestService(
                new PrivacyRequestRepository($this->pdo, $encryption),
                new PrivacySubjectRepository($this->pdo, $encryption),
                new UserAccountRepository($this->pdo, $encryption),
                null,
                $exports
            ),
            new JournalService(new JournalRepository($this->pdo))
        );
        $id = $this->filed();
        $exports->create($id, null, str_repeat('0', 64), '{}', 'secret', \Core\Config\AppClock::now());

        $page = $controller->show(new Request('GET', PrivacyRequestController::PATH . '/' . $id, [], [], [], []), ['id' => (string) $id])->getBody();

        $this->assertStringContainsString('id="rgpd-request-delete-copy-first"', $page);
        $this->assertStringContainsString('href="/config/rgpd/demandes/' . $id . '/copie"', $page);
        $this->assertStringNotContainsString('action="/config/rgpd/demandes/supprimer"', $page);

        $response = $controller->delete($this->form('/supprimer', ['id' => (string) $id, 'revision' => '1']), []);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('Une copie des données existe pour cette demande', html_entity_decode($response->getBody(), ENT_QUOTES | ENT_HTML5));
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM privacy_requests')->fetchColumn());
        $this->assertSame([], $this->journal('privacy_request_deleted'));
    }

    public function testADeletionFromAStalePageIsRefusedAndShowsTheRequestAsItStands(): void
    {
        $id = $this->filed();
        $this->controller->update($this->form('/suivi', $this->followUp($id, 1, ['details' => 'Autre'])), []);

        $response = $this->controller->delete($this->form('/supprimer', ['id' => (string) $id, 'revision' => '1']), []);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('elle n&#039;a pas été supprimée', $response->getBody());
        $this->assertStringContainsString('name="revision" value="2"', $response->getBody());
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM privacy_requests')->fetchColumn());
        $this->assertSame([], $this->journal('privacy_request_deleted'));
    }

    public function testADeletionWithoutAValidTokenOrOfAMissingRequestDeletesNothing(): void
    {
        $id = $this->filed();
        $_POST = [];

        $this->controller->delete(new Request('POST', PrivacyRequestController::PATH . '/supprimer', [], ['id' => (string) $id, 'revision' => '1'], [], []), []);
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM privacy_requests')->fetchColumn());

        $missing = $this->controller->delete($this->form('/supprimer', ['id' => (string) ($id + 1000), 'revision' => '1']), []);
        $this->assertSame(302, $missing->getStatusCode());
        $this->assertSame('warning', FlashMessage::get()['type'] ?? null);
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM privacy_requests')->fetchColumn());
        $this->assertSame([], $this->journal('privacy_request_deleted'));
    }

    public function testARoutedDeletionFromAnAdminIsRefusedAndDeletesNothing(): void
    {
        $id = $this->filed();
        AuthSession::login(2, 'chef-unite@test.be', 'admin');
        $path = '/config/rgpd/demandes/supprimer';
        $route = PrivacyRequestControllerRbacTest::registeredRoute('POST', $path);
        $router = new Router();
        $router->addRoute('POST', $path, PrivacyRequestController::class, $route['action'], $route['role']);
        $configFile = sys_get_temp_dir() . '/test_privacy_request_config_' . uniqid() . '.php';
        file_put_contents($configFile, "<?php\nreturn ['site_name' => 'Test', 'debug' => false];");
        $front = new FrontController($router, TestTwig::create(), new AppConfig($configFile));
        $front->registerController(PrivacyRequestController::class, $this->controller);
        @unlink($configFile);

        $response = $front->handle($this->form('/supprimer', ['id' => (string) $id, 'revision' => '1']));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM privacy_requests')->fetchColumn());
    }

    public function testTheMemberSearchAnswersInThePickersShape(): void
    {
        $response = $this->controller->searchMembers(new Request('GET', PrivacyRequestController::PATH . '/membres', ['q' => 'du'], [], [], []), []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['success' => true, 'results' => []], json_decode($response->getBody(), true));
    }

    private function filed(): int
    {
        $this->controller->create($this->form('/nouvelle', $this->filing()), []);

        return (int) $this->pdo->query('SELECT MAX(id) FROM privacy_requests')->fetchColumn();
    }

    /** @return array<string, string> */
    private function filing(): array
    {
        return [
            'type' => 'erasure',
            'subject_kind' => 'email',
            'subject_member_id' => '',
            'subject_email' => 'lea@example.org',
            'requester' => '',
            'details' => self::DETAILS,
            'received_on' => \Core\Config\AppClock::now()->format('Y-m-d'),
            'extension_notified_on' => '',
        ];
    }

    /**
     * @param array<string, string> $fields
     * @return array<string, string>
     */
    private function followUp(int $id, int $revision, array $fields): array
    {
        return $fields + [
            'id' => (string) $id,
            'revision' => (string) $revision,
            'type' => 'erasure',
            'status' => 'received',
            'received_on' => \Core\Config\AppClock::now()->format('Y-m-d'),
            'extension_notified_on' => '',
            'requester' => '',
            'details' => self::DETAILS,
        ];
    }

    private function index(): string
    {
        $response = $this->controller->index(new Request('GET', PrivacyRequestController::PATH, [], [], [], []), []);
        $this->assertSame(200, $response->getStatusCode());

        return $response->getBody();
    }

    private function show(int $id): string
    {
        $response = $this->controller->show(new Request('GET', PrivacyRequestController::PATH . '/' . $id, [], [], [], []), ['id' => (string) $id]);
        $this->assertSame(200, $response->getStatusCode());

        return $response->getBody();
    }

    /** @return list<array<string, mixed>> */
    private function journal(string $event): array
    {
        $statement = $this->pdo->prepare(
            'SELECT event_type, level, description, context, user_account_id FROM event_log WHERE event_type = ? ORDER BY id'
        );
        $statement->execute([$event]);

        return $statement->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** @param array<string, string> $fields */
    private function form(string $suffix, array $fields): Request
    {
        $token = CsrfGuard::generateToken();
        $_POST['_csrf_token'] = $token;

        return new Request('POST', PrivacyRequestController::PATH . $suffix, [], $fields + ['_csrf_token' => $token], [], []);
    }
}
