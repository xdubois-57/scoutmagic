<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Http\Controller;

use Core\GettingStarted\GettingStartedRepository;
use Core\GettingStarted\GettingStartedStep;
use Core\Http\Controller\GettingStartedController;
use Core\Http\Request;
use Core\Http\Response;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\TestTwig;

/**
 * The answers of the « Bien démarrer dans votre unité » card
 * (ARCHITECTURE.md §8.131, #1812): « Ne plus afficher » and « C'est fait » /
 * « Pas utile », always against the session's own account, always behind
 * the CSRF token, and only for a step the card can offer.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class GettingStartedControllerTest extends TestCase
{
    private \PDO $pdo;
    private GettingStartedRepository $repository;
    private int $accountId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->repository = new GettingStartedRepository($this->pdo);

        if (session_status() !== PHP_SESSION_ACTIVE) {
            ini_set('session.use_cookies', '0');
            ini_set('session.cache_limiter', '');
            @session_start();
        }
        $_SESSION = [];

        $stmt = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $stmt->execute(['parent@test.be', hash('sha256', 'parent@test.be')]);
        $this->accountId = (int) $this->pdo->lastInsertId();

        AuthSession::login($this->accountId, 'parent@test.be', 'identified');
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    public function testNePlusAfficherHidesTheCardAndReturnsHome(): void
    {
        $response = $this->controller()->hide($this->request('/getting-started/hide'), []);

        $this->assertRedirectsHome($response);
        $this->assertTrue($this->repository->isHidden($this->accountId));
    }

    public function testCestFaitSettlesTheCalendarStep(): void
    {
        $response = $this->controller()->settle($this->request('/getting-started/steps/calendar'), ['step' => 'calendar']);

        $this->assertRedirectsHome($response);
        $this->assertSame([GettingStartedStep::Calendar], $this->repository->settledSteps($this->accountId));
    }

    public function testTheFamilyStepCanBeSettledToo(): void
    {
        $this->controller()->settle($this->request('/getting-started/steps/family_email'), ['step' => 'family_email']);

        $this->assertSame([GettingStartedStep::FamilyEmail], $this->repository->settledSteps($this->accountId));
    }

    /**
     * The three device steps are deduced every time: a mark there could
     * only contradict what the site already knows, so none is accepted.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('stepsThatCannotBeMarked')]
    public function testAStepTheCardNeverOffersToMarkIsA404(string $step): void
    {
        $response = $this->controller()->settle($this->request('/getting-started/steps/' . $step), ['step' => $step]);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame([], $this->repository->settledSteps($this->accountId));
    }

    /** @return array<string, array{string}> */
    public static function stepsThatCannotBeMarked(): array
    {
        return [
            'install' => ['install'],
            'passkey' => ['passkey'],
            'push' => ['push'],
            'empty' => [''],
            'not a step' => ['../hide'],
        ];
    }

    public function testWithoutTheCsrfTokenNothingIsHidden(): void
    {
        $response = $this->controller()->hide($this->request('/getting-started/hide', withToken: false), []);

        $this->assertRedirectsHome($response);
        $this->assertFalse($this->repository->isHidden($this->accountId));
    }

    public function testWithoutTheCsrfTokenNothingIsSettled(): void
    {
        $this->controller()->settle($this->request('/getting-started/steps/calendar', withToken: false), ['step' => 'calendar']);

        $this->assertSame([], $this->repository->settledSteps($this->accountId));
    }

    public function testTheAnswerIsRecordedForTheSessionsAccountOnly(): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $stmt->execute(['autre@test.be', hash('sha256', 'autre@test.be')]);
        $other = (int) $this->pdo->lastInsertId();

        $this->controller()->hide($this->request('/getting-started/hide', ['user_account_id' => (string) $other]), []);

        $this->assertTrue($this->repository->isHidden($this->accountId));
        $this->assertFalse($this->repository->isHidden($other));
    }

    public function testASessionThatEndedIsSentToTheLoginPage(): void
    {
        $_SESSION = [];

        $response = $this->controller()->hide($this->request('/getting-started/hide'), []);

        $this->assertSame('/login', $response->getHeaders()['Location'] ?? null);
        $this->assertFalse($this->repository->isHidden($this->accountId));
    }

    private function controller(): GettingStartedController
    {
        return new GettingStartedController(TestTwig::create(), $this->repository);
    }

    /** @param array<string, string> $extra */
    private function request(string $path, array $extra = [], bool $withToken = true): Request
    {
        $body = $extra;
        if ($withToken) {
            $body['_csrf_token'] = CsrfGuard::generateToken();
        }

        return new Request('POST', $path, [], $body, [], []);
    }

    private function assertRedirectsHome(Response $response): void
    {
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/', $response->getHeaders()['Location'] ?? null);
    }
}
