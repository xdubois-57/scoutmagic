<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Http\Controller;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Http\Controller\RgpdConfigController;
use Core\Http\Request;
use Core\Journal\JournalService;
use Core\Module\ModuleManager;
use Core\Privacy\Policy\PolicyAcknowledgementRepository;
use Core\Privacy\Policy\PrivacyPolicyVersionRepository;
use Core\Privacy\PrivacyPolicyService;
use Core\Security\AuthSession;
use Core\View\EditableContentRepository;
use Core\View\EditableContentService;
use Core\View\RgpdContentService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * Configuration > RGPD saves the mode and the text as ONE write (chantier
 * RGPD, IT-06, review of #1708). The policy in force is read from the pair
 * — the mode, then the text it selects — and archived as a version on that
 * read: a page reading between the two writes would read the new mode over
 * the old text, and that intermediate text would stay public at a
 * versioned address.
 */
#[Group('database')]
final class RgpdConfigSaveTest extends TestCase
{
    private \PDO $pdo;
    private SettingService $settings;

    protected function setUp(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }
        $_SESSION = [];
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->settings = new SettingService(new SettingRepository($this->pdo));
        // Declared by public/index.php on every web request.
        $this->settings->register('rgpd_generation_mode', 'default', 'select', 'Mode', 'x', null, null, ['default', 'custom', 'ai'], false);
        $this->settings->register('rgpd_custom_prompt', '', 'textarea', 'Prompt', 'x', null, null, null, false);
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    public function testATextThatCannotBeStoredLeavesTheModeAsItWas(): void
    {
        $failing = $this->createStub(EditableContentService::class);
        $failing->method('set')->willThrowException(new \RuntimeException('disque plein'));

        try {
            $this->controller($failing)->save($this->saveRequest('custom', '<p>Notre texte.</p>'), []);
            $this->fail('The failed write reaches the caller.');
        } catch (\RuntimeException $e) {
            $this->assertSame('disque plein', $e->getMessage());
        }

        $this->settings->clearCache();
        $this->assertSame('default', $this->settings->get('rgpd_generation_mode'));
    }

    public function testAStoredTextBringsItsModeAlong(): void
    {
        $editable = new EditableContentService(new EditableContentRepository($this->pdo));

        $response = $this->controller($editable)->save($this->saveRequest('custom', '<p>Notre texte.</p>'), []);

        $this->assertSame(200, $response->getStatusCode());
        $this->settings->clearCache();
        $this->assertSame('custom', $this->settings->get('rgpd_generation_mode'));
        $this->assertSame('<p>Notre texte.</p>', $editable->get('rgpd.text'));
    }

    private function controller(EditableContentService $editable): RgpdConfigController
    {
        $content = $this->createStub(RgpdContentService::class);
        $content->method('getDefaultContent')->willReturn('<h2>Notice</h2>');

        return new RgpdConfigController(
            new Environment(new ArrayLoader([])),
            $editable,
            $content,
            $this->settings,
            $this->createStub(ModuleManager::class),
            $this->createStub(JournalService::class),
            new PrivacyPolicyService(
                $this->settings,
                $editable,
                $content,
                $this->createStub(PrivacyPolicyVersionRepository::class),
                $this->createStub(PolicyAcknowledgementRepository::class)
            )
        );
    }

    private function saveRequest(string $mode, string $content): Request
    {
        AuthSession::login(1, 'super@example.org', 'superadmin');
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;

        return $this->createConfiguredStub(Request::class, [
            'getRawBody' => (string) json_encode([
                '_csrf_token' => $token,
                'mode' => $mode,
                'content' => $content,
                'prompt' => '',
            ]),
        ]);
    }
}
