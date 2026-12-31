<?php

declare(strict_types=1);

namespace Tests\Core\Member\Controller;

use Core\Http\FlashMessage;
use Core\Http\Request;
use Core\Import\MemberYearRepository;
use Core\Member\Controller\MemberSignInController;
use Core\Security\AuthSession;
use Core\Security\CsrfGuard;
use Core\Security\MemberSignInOutcome;
use Core\Security\MemberSignInRefusedException;
use Core\Security\MemberSignInService;
use Core\Security\StrongAuthRequirementService;
use PHPUnit\Framework\TestCase;
use Tests\RequestWithInput;
use Tests\TestTwig;

if (!defined('AUTHZ_SUPPORT_TEST')) {
    define('AUTHZ_SUPPORT_TEST', true);
}
require_once dirname(__DIR__, 4) . '/scripts/authz-support.php';

/**
 * The unit staff's routes of the connexion renforcée (issue #2261, part D):
 * every one `admin`, every write behind the form's token and a recent
 * sign-in, the member id of the URL mapped to the person, and the service's
 * refusal shown rather than turned into an error page.
 */
final class MemberSignInControllerTest extends TestCase
{
    /** @var list<array{list<string>, int}> */
    private array $saved = [];

    /** @var list<array{string, int, int, int, bool}> */
    private array $acted = [];

    private ?int $savedAnswer = 0;
    private ?string $refusal = null;
    private MemberSignInOutcome $outcome = MemberSignInOutcome::Unchanged;
    private bool $linkSent = true;

    protected function setUp(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            ini_set('session.use_cookies', '0');
            ini_set('session.cache_limiter', '');
            session_start();
        }
        $_SESSION = [];
        AuthSession::login(7, 'akela@example.org', 'admin');
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    public function testEveryRouteIsTheUnitStaffs(): void
    {
        $floors = [];
        foreach (\authzCoreRoutes() as $route) {
            $floors[$route['method'] . ' ' . $route['path']] = $route['role_min'];
        }

        foreach ([
            'GET /admin/members/securite',
            'POST /admin/members/securite',
            'POST /admin/members/{id}/connexion/{account_id}/retirer-application',
            'POST /admin/members/{id}/connexion/{account_id}/reinitialiser-mot-de-passe',
        ] as $route) {
            $this->assertSame('admin', $floors[$route] ?? null, $route);
        }
    }

    public function testThePageShowsTheRolesAndTheCounterAndIsNeverCached(): void
    {
        $response = $this->controller(required: ['chief'])->requirement(new Request('GET', '/admin/members/securite', [], [], [], []), []);
        $html = $response->getBody();

        $this->assertSame('private, no-store', $response->getHeaders()['Cache-Control']);
        $this->assertStringContainsString('Connexion renforcée exigée', $html);
        $this->assertStringContainsString('Sécurité de la connexion', $html, 'the sub-page rail');
        $this->assertMatchesRegularExpression('#value="chief"[^>]*data-accounts="3"[^>]*data-saved="1"[^>]*checked#s', $html);
        $this->assertMatchesRegularExpression('#value="identified"[^>]*data-saved="0"\s*>#s', $html, 'nothing else ticked');
        $this->assertMatchesRegularExpression('#data-count="accounts">3<#', $html);
        $this->assertMatchesRegularExpression('#data-count="to_guide">2<#', $html);
        $this->assertStringContainsString('Superadmins', $html);
    }

    public function testSavingNeedsTheFormsToken(): void
    {
        $this->controller()->saveRequirement(new RequestWithInput('POST', '/admin/members/securite', [], ['roles' => ['chief']], [], []), []);

        $this->assertSame([], $this->saved);
    }

    public function testSavingNeedsARecentSignIn(): void
    {
        $_SESSION['_auth']['authenticated_at'] = time() - 3600;

        $response = $this->controller()->saveRequirement($this->post('/admin/members/securite', ['roles' => ['chief']]), []);

        $this->assertSame([], $this->saved);
        $this->assertStringContainsString('reauth=1', (string) ($response->getHeaders()['Location'] ?? ''));
    }

    public function testSavingPassesTheRolesAndAnnouncesTheAccountsGivenTheLinkBack(): void
    {
        $this->savedAnswer = 3;

        $response = $this->controller()->saveRequirement(
            $this->post('/admin/members/securite', ['roles' => ['admin', ['nested'], 'chief']]),
            []
        );

        $this->assertSame([[['admin', 'chief'], 7]], $this->saved);
        $this->assertSame('/admin/members/securite', $response->getHeaders()['Location'] ?? null);
        $this->assertStringContainsString('3 comptes repassent en connexion normale', (string) FlashMessage::get()['message']);
    }

    public function testRemovingTheAppMapsTheMemberYearToThePerson(): void
    {
        $response = $this->controller()->removeApp(
            $this->post('/admin/members/12/connexion/30/retirer-application'),
            ['id' => '12', 'account_id' => '30']
        );

        $this->assertSame([['removeApp', 99, 30, 7, false]], $this->acted);
        $this->assertSame('/admin/members/12#member-sign-in', $response->getHeaders()['Location'] ?? null);
        $flash = FlashMessage::get();
        $this->assertSame('success', $flash['type']);
        $this->assertStringContainsString('sessions fermées', $flash['message']);
    }

    /** Read after the removal: a role that still requires it guides; never « the link comes back ». */
    public function testTheMessageSaysWhatTheNextSignInWillBe(): void
    {
        $this->outcome = MemberSignInOutcome::GuidedToTheApp;
        $this->controller()->removeApp(
            $this->post('/admin/members/12/connexion/30/retirer-application'),
            ['id' => '12', 'account_id' => '30']
        );
        $guided = (string) FlashMessage::get()['message'];
        $this->assertStringContainsString('elle sera guidée pour ajouter une application', $guided);
        $this->assertStringNotContainsString('le lien de connexion revient', $guided);

        $this->outcome = MemberSignInOutcome::LinkBack;
        $this->controller()->removeApp(
            $this->post('/admin/members/12/connexion/30/retirer-application'),
            ['id' => '12', 'account_id' => '30']
        );
        $this->assertStringContainsString('le lien de connexion revient', (string) FlashMessage::get()['message']);
    }

    public function testALinkThatCouldNotLeaveIsSaidSo(): void
    {
        $this->linkSent = false;

        $this->controller()->resetPassword(
            $this->post('/admin/members/12/connexion/30/reinitialiser-mot-de-passe'),
            ['id' => '12', 'account_id' => '30']
        );

        $message = (string) FlashMessage::get()['message'];
        $this->assertStringContainsString('Le lien n\'a pas pu partir', $message);
        $this->assertStringNotContainsString('a été envoyé', $message);
    }

    public function testASuperadminActsAsOne(): void
    {
        AuthSession::login(7, 'akela@example.org', 'superadmin');

        $this->controller()->resetPassword(
            $this->post('/admin/members/12/connexion/30/reinitialiser-mot-de-passe'),
            ['id' => '12', 'account_id' => '30']
        );

        $this->assertSame([['resetPassword', 99, 30, 7, true]], $this->acted);
    }

    public function testTheRefusalIsShownOnTheMembersPage(): void
    {
        $this->refusal = 'C\'est votre propre compte : passez par « Mon compte › Sécurité ».';

        $response = $this->controller()->resetPassword(
            $this->post('/admin/members/12/connexion/7/reinitialiser-mot-de-passe'),
            ['id' => '12', 'account_id' => '7']
        );

        $this->assertSame('/admin/members/12#member-sign-in', $response->getHeaders()['Location'] ?? null);
        $this->assertSame(['type' => 'error', 'message' => $this->refusal], array_intersect_key(FlashMessage::get() ?? [], ['type' => 1, 'message' => 1]));
    }

    public function testTheActionsNeedTheFormsTokenAndARecentSignIn(): void
    {
        $this->controller()->removeApp(
            new RequestWithInput('POST', '/admin/members/12/connexion/30/retirer-application', [], [], [], []),
            ['id' => '12', 'account_id' => '30']
        );
        $_SESSION['_auth']['authenticated_at'] = time() - 3600;
        $this->controller()->resetPassword(
            $this->post('/admin/members/12/connexion/30/reinitialiser-mot-de-passe'),
            ['id' => '12', 'account_id' => '30']
        );

        $this->assertSame([], $this->acted);
    }

    public function testAnUnknownMemberIsNotFound(): void
    {
        $response = $this->controller()->removeApp(
            $this->post('/admin/members/404/connexion/30/retirer-application'),
            ['id' => '404', 'account_id' => '30']
        );

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame([], $this->acted);
    }

    /** @param list<string> $required */
    private function controller(array $required = []): MemberSignInController
    {
        $requirement = $this->createStub(StrongAuthRequirementService::class);
        $requirement->method('requiredRoleValues')->willReturn($required);
        $requirement->method('tally')->willReturn([
            'identified' => ['accounts' => 0, 'enforced' => 0, 'without_password' => 0, 'lifted' => 0],
            'intendant' => ['accounts' => 0, 'enforced' => 0, 'without_password' => 0, 'lifted' => 0],
            'chief' => ['accounts' => 3, 'enforced' => 1, 'without_password' => 1, 'lifted' => 2],
            'admin' => ['accounts' => 0, 'enforced' => 0, 'without_password' => 0, 'lifted' => 0],
            'superadmin' => ['accounts' => 0, 'enforced' => 0, 'without_password' => 0, 'lifted' => 0],
        ]);
        $requirement->method('save')->willReturnCallback(function (array $roles, int $actor): ?int {
            $this->saved[] = [$roles, $actor];

            return $this->savedAnswer;
        });

        $signIn = $this->createStub(MemberSignInService::class);
        $record = function (string $what, int $member, int $account, int $actor, bool $super): void {
            if ($this->refusal !== null) {
                throw new MemberSignInRefusedException($this->refusal);
            }
            $this->acted[] = [$what, $member, $account, $actor, $super];
        };
        $signIn->method('removeApp')->willReturnCallback(
            function (int $member, int $account, int $actor, bool $super) use ($record): MemberSignInOutcome {
                $record('removeApp', $member, $account, $actor, $super);

                return $this->outcome;
            }
        );
        $signIn->method('resetPassword')->willReturnCallback(
            function (int $member, int $account, int $actor, bool $super) use ($record): bool {
                $record('resetPassword', $member, $account, $actor, $super);

                return $this->linkSent;
            }
        );

        $memberYears = $this->createStub(MemberYearRepository::class);
        $memberYears->method('findById')->willReturnCallback(
            static fn(int $id): ?array => $id === 12 ? ['id' => 12, 'member_id' => 99] : null
        );

        return new MemberSignInController(TestTwig::create(), $requirement, $signIn, $memberYears);
    }

    /** @param array<string, mixed> $body */
    private function post(string $path, array $body = []): RequestWithInput
    {
        return new RequestWithInput('POST', $path, [], ['_csrf_token' => CsrfGuard::generateToken()] + $body, [], []);
    }
}
