<?php

declare(strict_types=1);

namespace Tests\Core\Http\Controller;

use Core\Http\Controller\EditableContentController;
use Core\Http\Request;
use Tests\RequestWithInput;
use Core\Security\AuthSession;
use Core\View\ConfigurationMode;
use Core\View\EditableContentRepository;
use Core\View\EditableContentService;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

#[\PHPUnit\Framework\Attributes\Group('database')]
class EditableContentControllerTest extends TestCase
{
    private \PDO $pdo;
    private EditableContentController $controller;
    private EditableContentService $service;

    protected function setUp(): void
    {
        $this->pdo = new \PDO('sqlite::memory:');
        $this->pdo->exec("CREATE TABLE editable_contents (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            content_key TEXT NOT NULL UNIQUE,
            content_type TEXT NOT NULL,
            content_value TEXT,
            module_id TEXT,
            text_page_id INTEGER NULL,
            modified_at TEXT,
            modified_by INTEGER
        )");

        $this->service = new EditableContentService(new EditableContentRepository($this->pdo));
        $this->controller = new EditableContentController(new Environment(new ArrayLoader([])), $this->service);

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        AuthSession::login(1, 'superadmin@test.be', 'superadmin');
        ConfigurationMode::deactivate();
    }

    protected function tearDown(): void
    {
        ConfigurationMode::deactivate();
        AuthSession::logout();
    }

    private function csrfToken(): string
    {
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;
        return $token;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function jsonRequest(array $data): Request
    {
        $request = new RequestWithInput('POST', '/x', [], [], [], [], json_encode($data));
        return $request;
    }

    public function testUpdateFieldSucceedsWithoutConfigurationModeActive(): void
    {
        $token = $this->csrfToken();

        $response = $this->controller->updateField(
            $this->jsonRequest(['key' => 'banner_content_1', 'value' => '<p>Hi</p>', 'type' => 'rich_text', '_csrf_token' => $token]),
            []
        );

        $decoded = json_decode($response->getBody(), true);
        $this->assertTrue($decoded['success']);
        $this->assertStringContainsString('Hi', $this->service->get('banner_content_1'));
    }

    public function testUpdateFieldValidatesCsrf(): void
    {
        $response = $this->controller->updateField(
            $this->jsonRequest(['key' => 'banner_content_1', 'value' => '<p>Hi</p>', '_csrf_token' => 'bad']),
            []
        );

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testUpdateFieldRejectsMissingKey(): void
    {
        $token = $this->csrfToken();

        $response = $this->controller->updateField(
            $this->jsonRequest(['value' => '<p>Hi</p>', '_csrf_token' => $token]),
            []
        );

        $decoded = json_decode($response->getBody(), true);
        $this->assertFalse($decoded['success']);
    }

    public function testUpdateFieldRejectsInvalidType(): void
    {
        $token = $this->csrfToken();

        $response = $this->controller->updateField(
            $this->jsonRequest(['key' => 'x', 'value' => 'y', 'type' => 'bogus', '_csrf_token' => $token]),
            []
        );

        $decoded = json_decode($response->getBody(), true);
        $this->assertFalse($decoded['success']);
    }

    public function testUpdateRejectsWhenConfigurationModeInactive(): void
    {
        $token = $this->csrfToken();

        $response = $this->controller->update(
            $this->jsonRequest(['key' => 'home.intro', 'value' => '<p>Hi</p>', '_csrf_token' => $token]),
            []
        );

        $decoded = json_decode($response->getBody(), true);
        $this->assertFalse($decoded['success']);
    }

    public function testUpdateSucceedsWhenConfigurationModeActive(): void
    {
        ConfigurationMode::activate('superadmin');
        $token = $this->csrfToken();

        $response = $this->controller->update(
            $this->jsonRequest(['key' => 'home.intro', 'value' => '<p>Hi</p>', '_csrf_token' => $token]),
            []
        );

        $decoded = json_decode($response->getBody(), true);
        $this->assertTrue($decoded['success']);
    }

    /**
     * Both writing routes answer with the STORED string, not the sent one.
     * `public/assets/js/editable.js` and `rich-text-field.js` repaint the
     * page with it; repainting with their own copy is what left a heading
     * on screen that the next page load did not have (issue #306).
     */
    public function testUpdateAnswersWithTheStoredValue(): void
    {
        ConfigurationMode::activate('superadmin');
        $token = $this->csrfToken();

        $response = $this->controller->update(
            $this->jsonRequest([
                'key' => 'home.intro',
                'value' => '<h2>Titre</h2><span class="x">Texte</span>',
                '_csrf_token' => $token,
            ]),
            []
        );

        $decoded = json_decode($response->getBody(), true);
        $this->assertTrue($decoded['success']);
        $this->assertSame('<h2>Titre</h2>Texte', $decoded['value']);
    }

    public function testUpdateFieldAnswersWithTheStoredValue(): void
    {
        $token = $this->csrfToken();

        $response = $this->controller->updateField(
            $this->jsonRequest([
                'key' => 'rental.contract',
                'value' => '<p>Contrat <font color="red">signé</font></p>',
                '_csrf_token' => $token,
            ]),
            []
        );

        $decoded = json_decode($response->getBody(), true);
        $this->assertTrue($decoded['success']);
        $this->assertSame('<p>Contrat signé</p>', $decoded['value']);
    }

    /**
     * A chief d'unité (admin, not superadmin) saves in-place edited content.
     * ConfigurationMode has been admin-or-higher since the toggle left the
     * Configuration menu, but this route stayed superadmin, so the save this
     * exercises used to be refused by the RBAC guard one layer up — the
     * boundary itself is pinned by Tests\Core\Http\Controller\
     * EditableContentRbacTest.
     */
    public function testUpdateSucceedsForAdminInConfigurationMode(): void
    {
        AuthSession::login(7, 'chef-unite@test.be', 'admin');
        ConfigurationMode::activate('admin');
        $token = $this->csrfToken();

        $response = $this->controller->update(
            $this->jsonRequest(['key' => 'home.intro', 'value' => '<p>Par le chef</p>', '_csrf_token' => $token]),
            []
        );

        $decoded = json_decode($response->getBody(), true);
        $this->assertTrue($decoded['success']);
        $this->assertStringContainsString('Par le chef', $this->service->get('home.intro'));
    }

    /**
     * The same for the rich-text-field endpoint, whose host pages (banner
     * config, registration config, the leadership module's unit note) are
     * all role_min: admin.
     */
    public function testUpdateFieldSucceedsForAdmin(): void
    {
        AuthSession::login(7, 'chef-unite@test.be', 'admin');
        $token = $this->csrfToken();

        $response = $this->controller->updateField(
            $this->jsonRequest(['key' => 'leadership.unit_note', 'value' => '<p>Note</p>', '_csrf_token' => $token]),
            []
        );

        $decoded = json_decode($response->getBody(), true);
        $this->assertTrue($decoded['success']);
        $this->assertStringContainsString('Note', $this->service->get('leadership.unit_note'));
    }

    /**
     * The policy text is published as it is stored (chantier RGPD, IT-07):
     * the generic endpoints, open to a « chef d'unité » for the banners and
     * notes, must not write it nor its old key — Configuration › RGPD ›
     * Politique, a superadmin's page, is the only way in.
     *
     * @return array<string, array{string, string}>
     */
    public static function reservedPolicyKeys(): array
    {
        return [
            'in-place editing, the text' => ['update', 'privacy.policy_text'],
            'rich text field, the text' => ['updateField', 'privacy.policy_text'],
            'rich text field, another case' => ['updateField', 'Privacy.Policy_Text'],
            'rich text field, the old key' => ['updateField', 'rgpd.text'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('reservedPolicyKeys')]
    public function testAnAdminCannotWriteThePolicyThroughTheGenericEndpoints(string $action, string $key): void
    {
        AuthSession::login(7, 'chef-unite@test.be', 'admin');
        ConfigurationMode::activate('admin');
        $token = $this->csrfToken();

        $response = $this->controller->{$action}(
            $this->jsonRequest(['key' => $key, 'value' => '<p>Par le chef</p>', 'type' => 'rich_text', '_csrf_token' => $token]),
            []
        );

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM editable_contents')->fetchColumn());
    }
}
