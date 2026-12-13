<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Http\Controller;

use Core\Config\AppClock;
use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Help\Discovery\DiscoveryService;
use Core\Help\Discovery\SeenTopicRepository;
use Core\Help\HelpRegistry;
use Core\Help\HelpService;
use Core\Http\Controller\WelcomeDialogController;
use Core\Http\Request;
use Core\Notification\PushInvitationRepository;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\PasskeyInvitationRepository;
use PHPUnit\Framework\TestCase;
use Tests\Core\Help\HelpTopicFileFixtures;
use Tests\DatabaseTestHelper;
use Tests\TestTwig;

/**
 * What the welcome dialog writes back when it closes (ARCHITECTURE.md
 * §8.111, #1810).
 *
 * The facts worth pinning: only the proposals the browser lists as
 * declined are remembered against the account, each in its own column
 * and never one for the other; and whatever was declined — nothing
 * included — the day's tips step aside, which is the requirement « si ce
 * dialogue est affiché on n'affiche pas les astuces ce jour-là » outliving
 * the page the dialog was shown on.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class WelcomeDialogControllerTest extends TestCase
{
    use HelpTopicFileFixtures;

    private \PDO $pdo;
    private string $topicDir;
    private PushInvitationRepository $invitations;
    private PasskeyInvitationRepository $passkeyInvitations;
    private SeenTopicRepository $seenTopics;
    private SettingService $settings;
    private int $accountId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->invitations = new PushInvitationRepository($this->pdo);
        $this->passkeyInvitations = new PasskeyInvitationRepository($this->pdo);
        $this->seenTopics = new SeenTopicRepository($this->pdo);
        $this->settings = new SettingService(new SettingRepository($this->pdo));
        $this->settings->register(DiscoveryService::SETTING_INTERVAL_HOURS, '24', 'number', 'T', 'T');

        $this->topicDir = $this->makeTopicDir();
        $this->writeTopic($this->topicDir, 'installer-application', ['role_min' => 'identified']);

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
        $this->cleanupTopicDirs();
    }

    // --- What is declined ----------------------------------------------

    public function testDecliningBothRemembersBoth(): void
    {
        $response = $this->controller()->answer($this->request(['declined' => ['push', 'passkey']]), []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($this->decode($response->getBody())['success']);
        $this->assertNotNull($this->invitations->dismissedAt($this->accountId));
        $this->assertNotNull($this->passkeyInvitations->dismissedAt($this->accountId));
    }

    /**
     * Each proposal is decided on its own (#1810): declining the
     * notifications is not declining the key, and the reverse.
     */
    public function testDecliningPushLeavesTheKeyOpen(): void
    {
        $this->controller()->answer($this->request(['declined' => ['push']]), []);

        $this->assertNotNull($this->invitations->dismissedAt($this->accountId));
        $this->assertNull($this->passkeyInvitations->dismissedAt($this->accountId));
    }

    public function testDecliningTheKeyLeavesPushOpen(): void
    {
        $this->controller()->answer($this->request(['declined' => ['passkey']]), []);

        $this->assertNull($this->invitations->dismissedAt($this->accountId));
        $this->assertNotNull($this->passkeyInvitations->dismissedAt($this->accountId));
    }

    /**
     * Everything configured — or only failures and device refusals — is an
     * empty list. A subscription belongs to one device and a key is a row
     * of its own, so nothing about the account is written here.
     */
    public function testDecliningNothingRecordsNoRefusal(): void
    {
        $response = $this->controller()->answer($this->request(['declined' => []]), []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNull($this->invitations->dismissedAt($this->accountId));
        $this->assertNull($this->passkeyInvitations->dismissedAt($this->accountId));
    }

    /**
     * « Si ce dialogue est affiché on n'affiche pas les astuces ce
     * jour-là » — whichever way it was answered, and for the whole
     * interval rather than for the page it was answered on.
     *
     * A key alone included.
     *
     * @return array<string, array{0: list<string>}>
     */
    public static function answers(): array
    {
        return [
            'tout configuré' => [[]],
            'tout reporté' => [['push', 'passkey']],
            'la clé seule' => [['passkey']],
            'le push seul' => [['push']],
        ];
    }

    /**
     * @param list<string> $declined
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('answers')]
    public function testEveryAnswerHoldsTheDaysTipsBack(array $declined): void
    {
        $this->controller()->answer($this->request(['declined' => $declined]), []);

        $until = $this->seenTopics->snoozedUntil($this->accountId);
        $this->assertNotNull($until);
        $this->assertSame(
            AppClock::now()->modify('+24 hours')->format('Y-m-d H'),
            $until->format('Y-m-d H')
        );
    }

    /**
     * **A delay already running is never shortened.** « Pas avant une
     * semaine » is an explicit choice, and answering an unrelated dialog
     * must not undo it: somebody who postponed the tips in their browser,
     * then installed the application and answered its invitation, keeps
     * their seven days. The bug this pins wrote 24 hours over them.
     */
    public function testAnswerNeverShortensADelayTheAccountAlreadyChose(): void
    {
        $inAWeek = AppClock::now()->modify('+7 days');
        $this->seenTopics->snooze($this->accountId, $inAWeek);

        $this->controller()->answer($this->request(['declined' => ['push', 'passkey']]), []);

        $until = $this->seenTopics->snoozedUntil($this->accountId);
        $this->assertNotNull($until);
        $this->assertSame(
            $inAWeek->format('Y-m-d H:i'),
            $until->format('Y-m-d H:i'),
            'answering the invitation must not bring the tips back sooner than the account asked'
        );
    }

    /**
     * And the other direction, so the guard is a comparison rather than a
     * blanket refusal to write: a delay that runs out before the ordinary
     * interval is pushed out to it.
     */
    public function testAnswerStillPushesOutADelayShorterThanTheOrdinaryInterval(): void
    {
        $this->seenTopics->snooze($this->accountId, AppClock::now()->modify('+1 hour'));

        $this->controller()->answer($this->request(['declined' => ['push', 'passkey']]), []);

        $until = $this->seenTopics->snoozedUntil($this->accountId);
        $this->assertNotNull($until);
        $this->assertSame(
            AppClock::now()->modify('+24 hours')->format('Y-m-d H'),
            $until->format('Y-m-d H')
        );
    }

    /**
     * Holding the tips back consumes nothing: no tip was shown, so no tip
     * is marked seen. Getting this wrong would spend somebody's first
     * batch on a dialog that was not about the help at all.
     */
    public function testHoldingTheTipsBackMarksNoTipAsSeen(): void
    {
        $this->controller()->answer($this->request(['declined' => ['push', 'passkey']]), []);

        $this->assertSame([], $this->seenTopics->findSeenIds($this->accountId));
    }

    // --- What is refused ----------------------------------------------

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function unreadablePayloads(): array
    {
        return [
            'rien' => [[]],
            'une proposition inconnue' => [['declined' => ['push', 'never']]],
            'pas une liste' => [['declined' => 'push']],
            'une liste indexée par nom' => [['declined' => ['a' => 'push']]],
            'une valeur non textuelle' => [['declined' => [1]]],
            // The pre-#1810 shape, from a page cached before the release.
            "l'ancienne forme" => [['action' => 'later']],
        ];
    }

    /**
     * A payload this endpoint cannot read is not an answer: nothing is
     * declined and the tips are not held back either.
     *
     * @param array<string, mixed> $payload
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unreadablePayloads')]
    public function testAnUnreadableAnswerIsRefusedAndRecordsNothing(array $payload): void
    {
        $response = $this->controller()->answer($this->request($payload), []);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertNull($this->invitations->dismissedAt($this->accountId));
        $this->assertNull($this->passkeyInvitations->dismissedAt($this->accountId));
        $this->assertNull($this->seenTopics->snoozedUntil($this->accountId));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function objectsInsteadOfLists(): array
    {
        return [
            'un objet vide' => ['{}'],
            'un objet aux clés numériques' => ['{"0":"passkey"}'],
        ];
    }

    /**
     * A JSON object where the list belongs is refused, even one PHP's
     * associative decoding would turn into a perfectly good list — while
     * an empty JSON array stays a valid « nothing declined » (above).
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('objectsInsteadOfLists')]
    public function testAJsonObjectIsNotAList(string $declined): void
    {
        $token = (string) json_encode(CsrfGuard::generateToken());
        $response = $this->controller()->answer(
            $this->rawRequest('{"_csrf_token":' . $token . ',"declined":' . $declined . '}'),
            []
        );

        $this->assertSame(400, $response->getStatusCode());
        $this->assertNull($this->passkeyInvitations->dismissedAt($this->accountId));
        $this->assertNull($this->seenTopics->snoozedUntil($this->accountId));
    }

    public function testWithoutAValidTokenNothingIsRecorded(): void
    {
        $response = $this->controller()->answer($this->request(['declined' => ['push', 'passkey']], withToken: false), []);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertNull($this->invitations->dismissedAt($this->accountId));
        $this->assertNull($this->passkeyInvitations->dismissedAt($this->accountId));
        $this->assertNull($this->seenTopics->snoozedUntil($this->accountId));
    }

    // --- Plumbing ------------------------------------------------------

    private function controller(): WelcomeDialogController
    {
        $twig = TestTwig::create();

        return new WelcomeDialogController(
            $twig,
            $this->invitations,
            $this->passkeyInvitations,
            new DiscoveryService(
                new HelpService(new HelpRegistry($this->topicDir)),
                $this->seenTopics,
                $this->settings
            )
        );
    }

    /**
     * A real Request with its raw body swapped, not a mock: the CSRF
     * guard reads the parsed body and the superglobals off this same
     * object, and a stub answering only getRawBody() would let it pass
     * for the wrong reason.
     *
     * @param array<string, mixed> $payload
     */
    private function request(array $payload, bool $withToken = true): Request
    {
        if ($withToken) {
            $payload['_csrf_token'] = CsrfGuard::generateToken();
        }

        return $this->rawRequest((string) json_encode($payload));
    }

    /**
     * The same request from a body written by hand — the only way to send
     * a JSON object where PHP's encoder would write an array.
     */
    private function rawRequest(string $raw): Request
    {
        return new class ('POST', '/api/welcome/answer', [], [], [], [], $raw) extends Request
        {
            /**
             * @param array<string, mixed> $query
             * @param array<string, mixed> $body
             * @param array<string, mixed> $cookies
             * @param array<string, mixed> $server
             */
            public function __construct(
                string $method,
                string $path,
                array $query,
                array $body,
                array $cookies,
                array $server,
                private string $raw
            ) {
                parent::__construct($method, $path, $query, $body, $cookies, $server);
            }

            public function getRawBody(): string
            {
                return $this->raw;
            }
        };
    }

    /** @return array<string, mixed> */
    private function decode(string $json): array
    {
        $decoded = json_decode($json, true);

        return is_array($decoded) ? $decoded : [];
    }
}
