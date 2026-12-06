<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy\Retention;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Database\Connection;
use Core\Http\Controller\PrivacyRetentionController;
use Core\Http\Request;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Privacy\ModulePrivacySource;
use Core\Privacy\Retention\FormerMemberRetention;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\UserAccountRepository;
use Core\Scheduler\TaskContext;
use Core\View\TwigFactory;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Privacy\ModulePrivacyTestCase;

/**
 * The preview page of the retention purge (RGPD IT-04): it shows numbers,
 * never a name, journals that it was shown, and the confirmation stores
 * exactly the duration that was on the screen.
 */
#[Group('database')]
final class PrivacyRetentionControllerOnMysqlTest extends ModulePrivacyTestCase
{
    private SettingService $settings;

    private PrivacyRetentionController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }
        $_SESSION = [];
        $_POST = [];
        AuthSession::login(1, 'superadmin@test.be', 'superadmin');
        $this->settings = new SettingService(new SettingRepository($this->pdo));
        $this->settings->register(FormerMemberRetention::SETTING_KEY, '5', 'number', 'Conservation', 'Années.', null, '^[1-9][0-9]*$');
        $this->settings->register(FormerMemberRetention::CONFIRMED_SETTING_KEY, '', 'text', 'Confirmé', 'Années.', null, '^([1-9][0-9]*)?$', null, false);
        $twig = TwigFactory::create(dirname(__DIR__, 4) . '/core/View/templates', false);
        $twig->addGlobal('site_name', 'Unité Test');
        $twig->addGlobal('is_authenticated', true);
        $twig->addGlobal('current_user_role', 'superadmin');
        $twig->addGlobal('config_mode', false);
        $twig->addGlobal('cookie_consent_given', true);
        $twig->addGlobal('menus', null);
        $twig->addGlobal('route_breadcrumb', ['label' => 'Effacement des anciens membres', 'parents' => ['Configuration']]);
        $twig->addGlobal('route_breadcrumb_ancestors', [['label' => 'RGPD', 'url' => '/config/rgpd']]);
        $context = new TaskContext(
            Connection::withPdo($this->pdo),
            $this->encryption,
            $this->createStub(MailService::class),
            new JournalService(new JournalRepository($this->pdo)),
            $this->settings,
            new UserAccountRepository($this->pdo, $this->encryption),
            sys_get_temp_dir(),
            privacySource: new class () implements ModulePrivacySource {
                public function modulePrivacyEntries(): array
                {
                    return [];
                }
            }
        );
        $this->controller = new PrivacyRetentionController($twig, $context, $this->settings);
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        $_POST = [];
    }

    public function testThePreviewShowsNumbersNeverANameAndIsJournaled(): void
    {
        // A member of 2026-2027: past the duration only years from now —
        // the page still renders, with nobody concerned.
        $this->member('DESK-1', 'Dupont', 'Léa');

        $response = $this->controller->index(new Request('GET', PrivacyRetentionController::PATH, [], [], [], []), []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Confirmer l\'effacement après 5 ans', $response->getBody());
        $this->assertStringNotContainsString('Dupont', $response->getBody());
        $this->assertSame(1, $this->countWhere('event_log', "event_type = 'privacy_erasure_previewed' AND level = 'info'"));
    }

    public function testTheConfirmationStoresTheDurationShownAndRefusesAnother(): void
    {
        $this->controller->confirm($this->form(['years' => '7']), []);
        $this->assertNull((new FormerMemberRetention($this->pdo, new SettingService(new SettingRepository($this->pdo))))->confirmedYears());

        $response = $this->controller->confirm($this->form(['years' => '5']), []);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(5, (new FormerMemberRetention($this->pdo, new SettingService(new SettingRepository($this->pdo))))->confirmedYears());
        $this->assertSame(1, $this->countWhere('event_log', "event_type = 'privacy_retention_confirmed' AND level = 'security'"));
    }

    public function testAConfirmationWithoutAValidTokenStoresNothing(): void
    {
        $this->controller->confirm(new Request('POST', '/config/rgpd/purge/confirm', [], ['years' => '5'], [], []), []);

        $this->assertNull((new FormerMemberRetention($this->pdo, new SettingService(new SettingRepository($this->pdo))))->confirmedYears());
    }

    /** @param array<string, string> $fields */
    private function form(array $fields): Request
    {
        $token = CsrfGuard::generateToken();
        $_POST['_csrf_token'] = $token;

        return new Request('POST', '/config/rgpd/purge/confirm', [], $fields + ['_csrf_token' => $token], [], []);
    }
}
