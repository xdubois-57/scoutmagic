<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Url\Redirect;

use Core\Http\Controller\UrlRedirectController;
use Core\Http\Response;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Security\AuthSession;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\RequestWithInput;
use Tests\TestTwig;

/**
 * @group database
 */
#[Group('database')]
final class UrlRedirectControllerTest extends TestCase
{
    private RedirectSite $site;
    private UrlRedirectController $controller;

    protected function setUp(): void
    {
        $pdo = DatabaseTestHelper::createTestDatabase();
        $this->site = new RedirectSite($pdo);

        $twig = TestTwig::create();
        foreach (['site_name' => 'Test', 'is_authenticated' => true, 'current_user_role' => 'superadmin'] as $k => $v) {
            $twig->addGlobal($k, $v);
        }
        foreach (['current_user_email' => null, 'menus' => null, 'cookie_consent_given' => true] as $k => $v) {
            $twig->addGlobal($k, $v);
        }
        $this->controller = new UrlRedirectController(
            $twig,
            $this->site->service,
            new JournalService(new JournalRepository($pdo))
        );

        $pdo->exec(
            "INSERT INTO user_accounts (id, email_encrypted, email_blind_index, is_super_admin) "
            . "VALUES (7, 'x', 'superadmin@test.be', 1)"
        );
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $_SESSION = ['_csrf_token' => 'jeton-de-test'];
        AuthSession::login(7, 'superadmin@test.be', 'superadmin');
        $_SESSION['_csrf_token'] = 'jeton-de-test';
    }

    protected function tearDown(): void
    {
        AuthSession::logout();
        $_SESSION = [];
    }

    public function testEveryRouteIsForSuperadminsOnly(): void
    {
        $root = (string) file_get_contents(dirname(__DIR__, 4) . '/public/index.php');
        $found = preg_match_all(
            "#addRoute\\(\\s*'(GET|POST)',\\s*'(/config/redirections[^']*)',[^;]*?'(\\w+)',\\s*'(\\w+)',#",
            $root,
            $routes,
            PREG_SET_ORDER
        );

        $this->assertSame(6, $found);
        foreach ($routes as $route) {
            $this->assertSame('superadmin', $route[4], $route[2]);
        }
    }

    public function testTheScreenListsEachRuleWithItsState(): void
    {
        $used = $this->site->insert('/v4/nouvelles.php', ['uuid' => 'A"<b>']);
        $this->site->rules->countUse($used, '2026-12-28');
        $this->site->insert('/v5', [], '/articles', false);
        $this->site->insert('/news');

        $html = $this->controller->index(new RequestWithInput('GET', '/config/redirections', [], [], [], []), [])
            ->getBody();

        $this->assertStringContainsString(
            '/v4/nouvelles.php<span class="text-body-secondary">?uuid=A%22%3Cb%3E',
            $html
        );
        $this->assertStringNotContainsString('<b>', $html);
        $this->assertStringContainsString('utilisée 1 fois, la dernière le 28/12/2026', $html);
        $this->assertStringContainsString('aria-label="Désactiver la redirection de /v4/nouvelles.php', $html);
        $this->assertStringContainsString('aria-label="Activer la redirection de /v5"', $html);
        $this->assertStringContainsString('(module Actualités) : elle l&#039;emporte.', $html);
        // The page wins whatever the switch says: nothing to switch.
        $this->assertStringNotContainsString('activer la redirection de /news"', strtolower($html));
        $this->assertStringContainsString('aria-label="Supprimer la redirection de /news"', $html);
    }

    public function testAnEmptyScreenSaysSo(): void
    {
        $html = $this->controller->index(new RequestWithInput('GET', '/config/redirections', [], [], [], []), [])
            ->getBody();

        $this->assertStringContainsString('Aucune redirection.', $html);
    }

    public function testNothingIsDoneWithoutTheToken(): void
    {
        $id = $this->site->insert('/v4');

        foreach (['readLink', 'check', 'save', 'toggleActive', 'delete'] as $action) {
            $response = $this->post($action, ['id' => $id, '_csrf_token' => 'autre']);
            $this->assertSame(403, $response->getStatusCode(), $action);
        }
        $this->assertTrue($this->site->service->find($id)->isActive);
        $this->assertSame(400, $this->controller->save(
            new RequestWithInput('POST', '/config/redirections/enregistrement', [], [], [], [], 'rien'),
            []
        )->getStatusCode());
    }

    public function testAPastedLinkFillsTheForm(): void
    {
        $answer = self::json($this->post('readLink', ['link' => RedirectSite::ORIGIN . '/v4?uuid=A&xsrf_token=z']));

        $this->assertSame('/v4', $answer['source']);
        $this->assertSame([['name' => 'uuid', 'value' => 'A']], $answer['params']);
    }

    public function testALinkWithUnreadableBytesIsARefusalAndNotAnError(): void
    {
        foreach (['/v4?nom=Andr%E9', '/v4?%C3=%A9', '/%2Ecach%E9'] as $link) {
            $response = $this->post('readLink', ['link' => $link]);
            $this->assertSame(422, $response->getStatusCode(), $link);
            $this->assertSame('link', self::json($response)['field']);
        }
        $response = $this->post('check', $this->fields(['source' => '/%2Ecach%E9']));
        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('source', self::json($response)['field']);
    }

    public function testARefusalNamesItsField(): void
    {
        $response = $this->post('check', $this->fields(['source' => '/articles']));

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('source', self::json($response)['field']);
    }

    public function testCheckingWritesNothing(): void
    {
        $answer = self::json($this->post('check', $this->fields()));

        $this->assertSame('/articles/12', $answer['destination']);
        $this->assertSame('Article', $answer['destination_label']);
        $this->assertSame([], $this->site->rules->findAll());
    }

    public function testARuleIsCreatedChangedSwitchedAndDeletedAndEachIsJournaled(): void
    {
        $this->assertTrue(self::json($this->post('save', $this->fields()))['success']);
        $id = $this->site->rules->findAll()[0]->id;

        $this->post('save', $this->fields(['id' => $id, 'destination' => '/articles']));
        $this->assertSame('/articles', $this->site->service->find($id)->destination);
        $this->assertCount(1, $this->site->rules->findAll());

        $this->post('toggleActive', ['id' => $id, 'active' => false]);
        $this->assertFalse($this->site->service->find($id)->isActive);
        $this->post('toggleActive', ['id' => $id, 'active' => true]);
        $this->assertTrue($this->site->service->find($id)->isActive);

        $this->post('delete', ['id' => $id]);
        $this->assertSame([], $this->site->rules->findAll());

        $stmt = $this->site->pdo->query('SELECT * FROM event_log ORDER BY id');
        $this->assertNotFalse($stmt);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertSame(
            [
                'url_redirect_created',
                'url_redirect_updated',
                'url_redirect_deactivated',
                'url_redirect_activated',
                'url_redirect_deleted',
            ],
            array_column($rows, 'event_type')
        );
        // An address of the former site may have been a private link.
        $this->assertStringNotContainsString('/v4', json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private function fields(array $changes = []): array
    {
        return $changes + [
            'id' => 0,
            'source' => '/v4/nouvelles.php',
            'params' => [['name' => 'uuid', 'value' => 'A']],
            'destination' => '/articles/12',
            'active' => true,
        ];
    }

    /** @param array<string, mixed> $body */
    private function post(string $action, array $body): Response
    {
        return $this->controller->{$action}(new RequestWithInput(
            'POST',
            '/config/redirections',
            [],
            [],
            [],
            [],
            json_encode($body + ['_csrf_token' => 'jeton-de-test'], JSON_THROW_ON_ERROR)
        ), []);
    }

    /** @return array<string, mixed> */
    private static function json(Response $response): array
    {
        $data = json_decode($response->getBody(), true, 16, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }
}
