<?php

declare(strict_types=1);

namespace Tests\Core\Http\Controller;

use Core\Http\Controller\MemberEmailAddressController;
use Core\Http\Request;
use Core\Mail\MailException;
use Core\Member\MemberEmail;
use Core\Member\MemberEmailAddition;
use Core\Member\MemberEmailAdditionOutcome;
use Core\Member\MemberEmailException;
use Core\Member\MemberEmailService;
use Core\Member\MemberNotFoundException;
use Core\Member\MemberProfile;
use Core\Member\MemberService;
use Core\Security\AuthSession;
use PHPUnit\Framework\TestCase;
use Twig\Environment;

/**
 * Member page "Adresses email" management — self-only, no chief/admin
 * bypass (module addendum). Every action re-verifies the requesting
 * account is linked to the member's current year regardless of the
 * route's role_min, so these tests exercise that boundary directly
 * against the controller rather than through the router.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
// This class builds its doubles once (in setUp() or a shared helper) and
// hands the same ones to every test: some tests set expectations on
// them, the others only need their answers, and PHPUnit would report
// each of those as a mock with no expectation (issue #665).
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class MemberEmailAddressControllerTest extends TestCase
{
    private MemberService&\PHPUnit\Framework\MockObject\MockObject $memberService;
    private MemberEmailService&\PHPUnit\Framework\MockObject\MockObject $memberEmailService;
    private MemberEmailAddressController $controller;

    protected function setUp(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $_SESSION = [];

        $this->memberService = $this->createMock(MemberService::class);
        $this->memberEmailService = $this->createMock(MemberEmailService::class);
        $this->controller = new MemberEmailAddressController(
            $this->createStub(Environment::class),
            $this->memberEmailService,
            $this->memberService
        );
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    private function startSessionWithCsrfToken(): string
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            ini_set('session.use_cookies', '0');
            ini_set('session.cache_limiter', '');
            session_start();
        }
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token'] = $token;
        AuthSession::login(1, 'self@test.example', 'identified');

        return $token;
    }

    private function makeProfile(int $memberId, ?string $email = null): MemberProfile
    {
        return new MemberProfile(
            memberYearId: 1, memberId: $memberId, deskId: 'D1', firstName: 'Jean', lastName: 'Dupont',
            totem: null, quali: null, gender: null, birthDate: null, phone: null, mobile: null, email: $email,
            patrol: null, formationLevel: null, federationMailConsent: false, unitMailConsent: false,
            addresses: [], functions: [], scoutYearLabel: '2025-2026'
        );
    }

    public function testRestoringGroupMailRequiresSelfAccess(): void
    {
        $token = $this->startSessionWithCsrfToken();
        $this->memberService->method('canAccess')->willReturn(false);
        $this->memberEmailService->expects($this->never())->method('restoreGroupMail');
        $response = $this->controller->restoreGroupMail(new Request('POST', '/members/1/emails/5/restore-group-mail',
            [], ['_csrf_token' => $token], [], []), ['id' => '1', 'email_id' => '5']);
        $this->assertSame(403, $response->getStatusCode());
    }

    public function testRestoringGroupMailRejectsAnInvalidCsrfToken(): void
    {
        $this->startSessionWithCsrfToken();
        $this->memberService->method('canAccess')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn($this->makeProfile(42));
        $this->memberEmailService->expects($this->never())->method('restoreGroupMail');
        $response = $this->controller->restoreGroupMail(new Request('POST', '/members/1/emails/5/restore-group-mail',
            [], ['_csrf_token' => 'wrong'], [], []), ['id' => '1', 'email_id' => '5']);
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('error', \Core\Http\FlashMessage::get()['type']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('groupMailEmailIds')]
    public function testRestoringGroupMailUsesTheOwnedAddressAndReportsTheOutcome(int $emailId): void
    {
        $token = $this->startSessionWithCsrfToken();
        $this->memberService->method('canAccess')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn($this->makeProfile(42, 'desk@example.org'));
        $this->memberService->method('currentDeskEmailOf')->willReturn('desk@example.org');
        $this->memberEmailService->expects($this->once())->method('restoreGroupMail')
            ->with(42, $emailId, $emailId === 0 ? 'desk@example.org' : null, 1)->willReturn(true);
        $response = $this->controller->restoreGroupMail(new Request('POST', '/members/1/emails/' . $emailId . '/restore-group-mail',
            [], ['_csrf_token' => $token, 'email' => 'foreign@example.org'], [], []), ['id' => '1', 'email_id' => (string) $emailId]);
        $this->assertSame('/members/1', $response->getHeaders()['Location']);
        $this->assertSame(['type' => 'success', 'message' => 'Les e-mails groupés sont rétablis pour cette adresse.'],
            \Core\Http\FlashMessage::get());
    }

    public static function groupMailEmailIds(): iterable
    {
        yield 'secondary address' => [5];
        yield 'virtual Desk address' => [0];
    }

    public function testRestoringGroupMailFailureCannotDisplaySuccess(): void
    {
        $token = $this->startSessionWithCsrfToken();
        $this->memberService->method('canAccess')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn($this->makeProfile(42));
        $this->memberEmailService->method('restoreGroupMail')->willThrowException(new MemberEmailException('Action impossible.'));
        $this->controller->restoreGroupMail(new Request('POST', '/members/1/emails/5/restore-group-mail',
            [], ['_csrf_token' => $token], [], []), ['id' => '1', 'email_id' => '5']);
        $this->assertSame(['type' => 'error', 'message' => 'Action impossible.'], \Core\Http\FlashMessage::get());
    }

    // --- self-only RBAC boundary (canAccess(..., 'identified')) ---

    public function testAddIsForbiddenWhenNotLinkedToThisMemberYear(): void
    {
        $token = $this->startSessionWithCsrfToken();
        $this->memberService->method('canAccess')->willReturn(false);
        $this->memberEmailService->expects($this->never())->method('addEmail');

        $response = $this->controller->add(
            new Request('POST', '/members/1/emails', [], ['email' => 'new@example.com', '_csrf_token' => $token], [], []),
            ['id' => '1']
        );

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testAddSucceedsForTheMemberThemselves(): void
    {
        $token = $this->startSessionWithCsrfToken();
        $this->memberService->method('canAccess')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn($this->makeProfile(42));
        $this->memberEmailService->expects($this->once())
            ->method('addEmail')
            ->with(42, 'new@example.com', 1)
            ->willReturn($this->addition(MemberEmailAdditionOutcome::Added));

        $response = $this->controller->add(
            new Request('POST', '/members/1/emails', [], ['email' => 'new@example.com', '_csrf_token' => $token], [], []),
            ['id' => '1']
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/members/1', $response->getHeaders()['Location']);
    }

    /** Issue #2143: an e-mail is announced only when one left. */
    #[\PHPUnit\Framework\Attributes\DataProvider('additionMessages')]
    public function testAddSaysWhatBecameOfTheAddress(
        MemberEmailAdditionOutcome $outcome,
        string $type,
        string $message
    ): void {
        $token = $this->startSessionWithCsrfToken();
        $this->memberService->method('canAccess')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn($this->makeProfile(42));
        $this->memberEmailService->method('addEmail')->willReturn($this->addition($outcome));

        $this->controller->add(
            new Request('POST', '/members/1/emails', [], ['email' => 'new@example.com', '_csrf_token' => $token], [], []),
            ['id' => '1']
        );

        $this->assertSame(['type' => $type, 'message' => $message], \Core\Http\FlashMessage::get());
    }

    public static function additionMessages(): iterable
    {
        yield 'new address' => [
            MemberEmailAdditionOutcome::Added,
            'success',
            'Adresse ajoutée — un email de confirmation vient de vous être envoyé.',
        ];
        yield 'sent again' => [
            MemberEmailAdditionOutcome::ConfirmationResent,
            'success',
            'Un nouvel email de confirmation vient de vous être envoyé.',
        ];
        yield 'too soon to send again' => [
            MemberEmailAdditionOutcome::AwaitingConfirmation,
            'warning',
            'Cette adresse attend déjà sa confirmation. Vérifiez votre boîte de réception.',
        ];
        yield 'confirmed' => [
            MemberEmailAdditionOutcome::AlreadyConfirmed, 'warning', 'Cette adresse est déjà confirmée.',
        ];
        yield 'deactivated' => [
            MemberEmailAdditionOutcome::Deactivated,
            'warning',
            'Cette adresse est désactivée. Réactivez-la dans la liste.',
        ];
    }

    private function addition(MemberEmailAdditionOutcome $outcome): MemberEmailAddition
    {
        $row = new MemberEmail(
            5, 42, 'new@example.com', MemberEmail::SOURCE_MANUAL, MemberEmail::STATUS_PENDING,
            null, null, null, null, null, new \DateTimeImmutable()
        );

        return new MemberEmailAddition($row, $outcome);
    }

    // --- a recent login (issue #1531) ---

    /**
     * A confirmed secondary address is a login of its own with the
     * member's role, which « Déconnecter partout » does not touch: a
     * session older than ten minutes confirms who it is first, and comes
     * back to the member page.
     */
    public function testAddFromAnOldLoginAsksToConfirmFirstAndAddsNothing(): void
    {
        $token = $this->startSessionWithCsrfToken();
        $_SESSION['_auth']['authenticated_at'] = time() - \Core\Security\RecentAuthentication::WINDOW_SECONDS - 1;
        $this->memberService->method('canAccess')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn($this->makeProfile(42));
        $this->memberEmailService->expects($this->never())->method('addEmail');

        $response = $this->controller->add(
            new Request('POST', '/members/7/emails', [], ['email' => 'x@example.com', '_csrf_token' => $token], [], []),
            ['id' => '7']
        );

        $this->assertSame(302, $response->getStatusCode());
        $location = $response->getHeaders()['Location'];
        $this->assertStringStartsWith('/login?', $location);
        $this->assertStringContainsString('reauth=1', $location);
        $this->assertStringContainsString(rawurlencode('/members/7'), $location);
    }

    public function testReactivateFromAnOldLoginAsksToConfirmFirstAndReactivatesNothing(): void
    {
        $token = $this->startSessionWithCsrfToken();
        $_SESSION['_auth']['authenticated_at'] = time() - \Core\Security\RecentAuthentication::WINDOW_SECONDS - 1;
        $this->memberService->method('canAccess')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn($this->makeProfile(42));
        $this->memberEmailService->expects($this->never())->method('reactivateEmail');

        $response = $this->controller->reactivate(
            new Request('POST', '/members/7/emails/5/reactivate', [], ['_csrf_token' => $token], [], []),
            ['id' => '7', 'email_id' => '5']
        );

        $this->assertStringContainsString('reauth=1', $response->getHeaders()['Location']);
    }

    /**
     * Removing an address only takes access away: never gated.
     */
    public function testDeleteFromAnOldLoginStillWorks(): void
    {
        $token = $this->startSessionWithCsrfToken();
        $_SESSION['_auth']['authenticated_at'] = time() - \Core\Security\RecentAuthentication::WINDOW_SECONDS - 1;
        $this->memberService->method('canAccess')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn($this->makeProfile(42));
        $this->memberEmailService->expects($this->once())->method('deleteEmail')->with(42, 5, 1);

        $response = $this->controller->delete(
            new Request('POST', '/members/7/emails/5/delete', [], ['_csrf_token' => $token], [], []),
            ['id' => '7', 'email_id' => '5']
        );

        $this->assertSame('/members/7', $response->getHeaders()['Location']);
    }

    public function testAddRejectsAnInvalidCsrfTokenWithoutCallingTheService(): void
    {
        $this->startSessionWithCsrfToken();
        $this->memberService->method('canAccess')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn($this->makeProfile(42));
        $this->memberEmailService->expects($this->never())->method('addEmail');

        $response = $this->controller->add(
            new Request('POST', '/members/1/emails', [], ['email' => 'new@example.com', '_csrf_token' => 'wrong'], [], []),
            ['id' => '1']
        );

        $this->assertSame(302, $response->getStatusCode());
    }

    public function testAddSurfacesAMemberEmailExceptionAsAFlashMessageNotAnError(): void
    {
        $token = $this->startSessionWithCsrfToken();
        $this->memberService->method('canAccess')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn($this->makeProfile(42));
        $this->memberEmailService->method('addEmail')->willThrowException(new MemberEmailException('Adresse email invalide.'));

        $response = $this->controller->add(
            new Request('POST', '/members/1/emails', [], ['email' => 'bad', '_csrf_token' => $token], [], []),
            ['id' => '1']
        );

        $this->assertSame(302, $response->getStatusCode());
        // The 302 alone proves only that nothing escaped: the success path
        // returns one too. What this test is named for is the reason
        // reaching the member, so that is what it now asserts.
        $flash = \Core\Http\FlashMessage::get();
        $this->assertNotNull($flash);
        $this->assertSame('error', $flash['type']);
        $this->assertSame('Adresse email invalide.', $flash['message']);
    }

    public function testDeleteIsForbiddenWhenNotLinkedToThisMemberYear(): void
    {
        $token = $this->startSessionWithCsrfToken();
        $this->memberService->method('canAccess')->willReturn(false);
        $this->memberEmailService->expects($this->never())->method('deleteEmail');

        $response = $this->controller->delete(
            new Request('POST', '/members/1/emails/5/delete', [], ['_csrf_token' => $token], [], []),
            ['id' => '1', 'email_id' => '5']
        );

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testDeleteSucceedsForTheMemberThemselves(): void
    {
        $token = $this->startSessionWithCsrfToken();
        $this->memberService->method('canAccess')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn($this->makeProfile(42));
        $this->memberEmailService->expects($this->once())->method('deleteEmail')->with(42, 5, 1);

        $response = $this->controller->delete(
            new Request('POST', '/members/1/emails/5/delete', [], ['_csrf_token' => $token], [], []),
            ['id' => '1', 'email_id' => '5']
        );

        $this->assertSame(302, $response->getStatusCode());
    }

    public function testResendIsForbiddenWhenNotLinkedToThisMemberYear(): void
    {
        $token = $this->startSessionWithCsrfToken();
        $this->memberService->method('canAccess')->willReturn(false);
        $this->memberEmailService->expects($this->never())->method('resendConfirmation');

        $response = $this->controller->resend(
            new Request('POST', '/members/1/emails/5/resend', [], ['_csrf_token' => $token], [], []),
            ['id' => '1', 'email_id' => '5']
        );

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testReactivateIsForbiddenWhenNotLinkedToThisMemberYear(): void
    {
        $token = $this->startSessionWithCsrfToken();
        $this->memberService->method('canAccess')->willReturn(false);
        $this->memberEmailService->expects($this->never())->method('reactivateEmail');

        $response = $this->controller->reactivate(
            new Request('POST', '/members/1/emails/5/reactivate', [], ['_csrf_token' => $token], [], []),
            ['id' => '1', 'email_id' => '5']
        );

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testReactivateSucceedsForTheMemberThemselves(): void
    {
        $token = $this->startSessionWithCsrfToken();
        $this->memberService->method('canAccess')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn($this->makeProfile(42));
        $this->memberEmailService->expects($this->once())->method('reactivateEmail')->with(42, 5, 1);

        $response = $this->controller->reactivate(
            new Request('POST', '/members/1/emails/5/reactivate', [], ['_csrf_token' => $token], [], []),
            ['id' => '1', 'email_id' => '5']
        );

        $this->assertSame(302, $response->getStatusCode());
    }

    // ── lifting a block the site placed (roadmap IT-05, D19) ─────────

    /**
     * The route half of AGENTS.md's conjunctive rule: an action nobody
     * can reach is an action that does not exist, and the route table
     * lives in a procedural bootstrap no unit test loads — so it is read
     * at source, the same technique as
     * `Tests\Core\Mail\OutboundMailWiringTest`.
     *
     * `identified` and not `admin`: the whole point is that the person
     * inconvenienced can act, and the controller re-checks self-access on
     * every call regardless of what the route says.
     */
    public function testTheUnblockRouteIsRegisteredForTheMemberThemselves(): void
    {
        $source = file_get_contents(dirname(__DIR__, 4) . '/public/index.php');
        self::assertNotFalse($source);

        $position = strpos($source, "'/members/{id}/emails/{email_id}/bounce-unblock'");
        $this->assertNotFalse($position, 'The unblock action must be reachable.');

        $declaration = substr($source, $position, 260);
        $this->assertStringContainsString("'unblockBounce'", $declaration);
        $this->assertStringContainsString("'identified'", $declaration);
    }

    public function testUnblockBounceIsForbiddenWhenNotLinkedToThisMemberYear(): void
    {
        $token = $this->startSessionWithCsrfToken();
        $this->memberService->method('canAccess')->willReturn(false);
        $this->memberEmailService->expects($this->never())->method('unblockBounce');

        $response = $this->controller->unblockBounce(
            new Request('POST', '/members/1/emails/5/bounce-unblock', [], ['_csrf_token' => $token], [], []),
            ['id' => '1', 'email_id' => '5']
        );

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testUnblockBounceSucceedsForTheMemberThemselves(): void
    {
        $token = $this->startSessionWithCsrfToken();
        $this->memberService->method('canAccess')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn($this->makeProfile(42));
        $this->memberEmailService->expects($this->once())->method('unblockBounce')
            ->with(42, 5)->willReturn(true);

        $response = $this->controller->unblockBounce(
            new Request('POST', '/members/1/emails/5/bounce-unblock', [], ['_csrf_token' => $token], [], []),
            ['id' => '1', 'email_id' => '5']
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/members/1', $response->getHeaders()['Location'] ?? null);
        $this->assertSame('success', \Core\Http\FlashMessage::get()['type'] ?? null);
    }

    /**
     * **A no-op is said out loud**, as the admin path already said it.
     *
     * `unblockBounce()` returned `void` and the controller flashed
     * « Adresse réactivée » whatever happened — so a double-submit, a
     * back-button resubmit, a second guardian's stale tab, or a
     * super-admin who lifted the block first all reported a success over
     * nothing. None of those needs any bad intent to reach: the CSRF token
     * is not consumed on use.
     */
    public function testUnblockBounceSaysSoWhenThereWasNothingToLift(): void
    {
        $token = $this->startSessionWithCsrfToken();
        $this->memberService->method('canAccess')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn($this->makeProfile(42));
        $this->memberEmailService->expects($this->once())->method('unblockBounce')
            ->with(42, 5)->willReturn(false);

        $response = $this->controller->unblockBounce(
            new Request('POST', '/members/1/emails/5/bounce-unblock', [], ['_csrf_token' => $token], [], []),
            ['id' => '1', 'email_id' => '5']
        );

        $this->assertSame(302, $response->getStatusCode());

        $flash = \Core\Http\FlashMessage::get();
        $this->assertNotNull($flash);
        $this->assertSame('error', $flash['type'], 'nothing was lifted, so this is not a success.');
        $this->assertStringNotContainsString('réactivée', $flash['message']);
    }

    public function testUnblockBounceRejectsAStaleCsrfTokenWithoutCallingTheService(): void
    {
        $this->startSessionWithCsrfToken();
        $this->memberService->method('canAccess')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn($this->makeProfile(42));
        $this->memberEmailService->expects($this->never())->method('unblockBounce');

        $response = $this->controller->unblockBounce(
            new Request('POST', '/members/1/emails/5/bounce-unblock', [], ['_csrf_token' => 'périmé'], [], []),
            ['id' => '1', 'email_id' => '5']
        );

        $this->assertSame(302, $response->getStatusCode());
    }

    /**
     * **Two buttons, two decisions.** `reactivate` undoes the member's own
     * « je ne veux plus rien recevoir ici »; this undoes a block the site
     * placed after bounces. One action doing both would let a parent
     * silently undo their unsubscribe while meaning to empty their
     * mailbox (D19).
     */
    public function testLiftingABlockNeverReactivatesAnAddressTheMemberSwitchedOff(): void
    {
        $token = $this->startSessionWithCsrfToken();
        $this->memberService->method('canAccess')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn($this->makeProfile(42));
        $this->memberEmailService->expects($this->never())->method('reactivateEmail');
        $this->memberEmailService->expects($this->once())->method('unblockBounce');

        $this->controller->unblockBounce(
            new Request('POST', '/members/1/emails/5/bounce-unblock', [], ['_csrf_token' => $token], [], []),
            ['id' => '1', 'email_id' => '5']
        );
    }

    public function testAddReturns403WhenTheMemberYearDoesNotExist(): void
    {
        $token = $this->startSessionWithCsrfToken();
        $this->memberService->method('canAccess')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willThrowException(new MemberNotFoundException('not found'));
        $this->memberEmailService->expects($this->never())->method('addEmail');

        $response = $this->controller->add(
            new Request('POST', '/members/1/emails', [], ['email' => 'new@example.com', '_csrf_token' => $token], [], []),
            ['id' => '1']
        );

        $this->assertSame(403, $response->getStatusCode());
    }

    // --- confirm() (GET) — public, prefetch-safe: never mutates ---

    public function testConfirmGetNeverConfirmsEvenWithAValidToken(): void
    {
        $this->memberEmailService->expects($this->once())->method('canConfirmEmail')->with(7, 'goodtoken')->willReturn(true);
        $this->memberEmailService->expects($this->never())->method('confirmEmail');
        $twig = $this->createMock(Environment::class);
        $twig->expects($this->once())
            ->method('render')
            ->with('members/email_confirmed.html.twig', ['state' => 'confirm', 'email_id' => 7, 'token' => 'goodtoken'])
            ->willReturn('<html></html>');
        $controller = new MemberEmailAddressController($twig, $this->memberEmailService, $this->memberService);

        $response = $controller->confirm(
            new Request('GET', '/members/emails/confirm/7', ['token' => 'goodtoken'], [], [], []),
            ['id' => '7']
        );

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testConfirmGetRendersInvalidOnFailureWithoutThrowing(): void
    {
        $this->memberEmailService->method('canConfirmEmail')->willReturn(false);
        $this->memberEmailService->expects($this->never())->method('confirmEmail');
        $twig = $this->createMock(Environment::class);
        $twig->expects($this->once())->method('render')
            ->with('members/email_confirmed.html.twig', ['state' => 'invalid', 'email_id' => 999, 'token' => 'wrong'])
            ->willReturn('<html></html>');
        $controller = new MemberEmailAddressController($twig, $this->memberEmailService, $this->memberService);

        $response = $controller->confirm(
            new Request('GET', '/members/emails/confirm/999', ['token' => 'wrong'], [], [], []),
            ['id' => '999']
        );

        $this->assertSame(200, $response->getStatusCode());
    }

    // --- confirmPost() (POST) — the only action that confirms ---

    public function testConfirmPostConfirmsWithABodyToken(): void
    {
        $this->memberEmailService->expects($this->once())
            ->method('confirmEmail')->with(7, 'goodtoken')->willReturn(true);
        $twig = $this->createMock(Environment::class);
        $twig->expects($this->once())
            ->method('render')
            ->with('members/email_confirmed.html.twig', ['state' => 'done'])
            ->willReturn('<html></html>');
        $controller = new MemberEmailAddressController($twig, $this->memberEmailService, $this->memberService);

        $response = $controller->confirmPost(
            new Request('POST', '/members/emails/confirm/7', [], ['token' => 'goodtoken'], [], []),
            ['id' => '7']
        );

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testConfirmPostRendersInvalidOnFailureWithoutThrowing(): void
    {
        $this->memberEmailService->method('confirmEmail')->willReturn(false);
        $twig = $this->createMock(Environment::class);
        $twig->expects($this->once())->method('render')
            ->with('members/email_confirmed.html.twig', ['state' => 'invalid'])
            ->willReturn('<html></html>');
        $controller = new MemberEmailAddressController($twig, $this->memberEmailService, $this->memberService);

        $response = $controller->confirmPost(
            new Request('POST', '/members/emails/confirm/999', [], ['token' => 'wrong'], [], []),
            ['id' => '999']
        );

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testConfirmPostIgnoresAQueryStringToken(): void
    {
        // The token must ride the form body — a bare URL with ?token= that a
        // scanner "posts" without a body must not confirm on this shape.
        $this->memberEmailService->expects($this->never())->method('confirmEmail');
        $twig = $this->createMock(Environment::class);
        $twig->expects($this->once())->method('render')
            ->with('members/email_confirmed.html.twig', ['state' => 'invalid'])
            ->willReturn('<html></html>');
        $controller = new MemberEmailAddressController($twig, $this->memberEmailService, $this->memberService);

        $response = $controller->confirmPost(
            new Request('POST', '/members/emails/confirm/7', ['token' => 'goodtoken'], [], [], []),
            ['id' => '7']
        );

        $this->assertSame(200, $response->getStatusCode());
    }

    // --- what the member reads when it fails (issue #449, lot 3) ---
    //
    // Seven of this controller's nine catch bodies had never been executed by
    // the suite. They exist for one purpose — a member who tried something
    // must learn why it did not work — so each test below asserts the TYPE
    // and the TEXT of what lands on the page, never just the redirect: a 302
    // is also what success returns.
    //
    // The services stay doubled, as everywhere else in this file. For the two
    // `MailException` branches that is not a compromise but the subject: the
    // failure of the mail layer IS what the branch is about. For the
    // `MemberEmailException` ones the double carries the service's own
    // wording, and what is under test is the controller's one job — passing
    // that reason through unchanged, as an error rather than a success.
    // Whether those reasons are the right ones is settled where they are
    // decided, in Tests\Core\Member\MemberEmailServiceTest.

    /**
     * **The one branch here that tells the member something the service
     * never said.** The address IS saved; only the confirmation mail failed.
     *
     * Reporting a plain failure would therefore be false, and it would hide
     * the only remedy that works. Adding the address again is not refused —
     * `MemberEmailService::addEmail()` finds the pending row and returns it,
     * re-sending the confirmation only once the resend cooldown has elapsed,
     * and `MemberEmailRepository::create()` has already stamped
     * `last_confirmation_sent_at`. So a member who retries straight away gets
     * silence: no mail, nothing changed. « Renvoyer » is the way out, which is
     * why the message names it.
     */
    public function testAddSaysTheAddressWasKeptWhenTheConfirmationMailFails(): void
    {
        $token = $this->startSessionWithCsrfToken();
        $this->memberService->method('canAccess')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn($this->makeProfile(42));
        $this->memberEmailService->method('addEmail')
            ->willThrowException(new MailException('SMTP connect() failed'));

        $response = $this->controller->add(
            new Request('POST', '/members/1/emails', [], ['email' => 'new@example.com', '_csrf_token' => $token], [], []),
            ['id' => '1']
        );

        $this->assertSame(302, $response->getStatusCode());
        $flash = \Core\Http\FlashMessage::get();
        $this->assertNotNull($flash);
        $this->assertSame('error', $flash['type']);
        // Both halves, because either one alone lets a wrong message through:
        // "saved AND sent" would satisfy the first two assertions while
        // telling the member to wait for a mail nobody sent.
        $this->assertStringContainsString('a été enregistrée', $flash['message']);
        $this->assertStringContainsString("n'a pas pu être envoyé", $flash['message']);
        $this->assertStringContainsString('Renvoyer', $flash['message'], 'the member is not told what to do next');
        // The mail layer's own words stay off the page.
        $this->assertStringNotContainsString('SMTP', $flash['message']);
    }

    public function testResendPassesTheServiceReasonOnRatherThanASilentRedirect(): void
    {
        $token = $this->startSessionWithCsrfToken();
        $this->memberService->method('canAccess')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn($this->makeProfile(42));
        $this->memberEmailService->method('resendConfirmation')
            ->willThrowException(new MemberEmailException('Veuillez patienter avant de renvoyer un nouvel email de confirmation.'));

        $this->controller->resend(
            new Request('POST', '/members/1/emails/5/resend', [], ['_csrf_token' => $token], [], []),
            ['id' => '1', 'email_id' => '5']
        );

        $flash = \Core\Http\FlashMessage::get();
        $this->assertNotNull($flash, 'the refusal left no message, so the page looks like nothing happened');
        $this->assertSame('error', $flash['type']);
        $this->assertSame('Veuillez patienter avant de renvoyer un nouvel email de confirmation.', $flash['message']);
    }

    /**
     * A resend that failed must not read like one that went out: the member
     * would sit waiting for a mail nobody sent.
     */
    public function testResendSaysTheMailFailedInsteadOfClaimingItWentOut(): void
    {
        $token = $this->startSessionWithCsrfToken();
        $this->memberService->method('canAccess')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn($this->makeProfile(42));
        $this->memberEmailService->method('resendConfirmation')
            ->willThrowException(new MailException('Connection could not be established'));

        $this->controller->resend(
            new Request('POST', '/members/1/emails/5/resend', [], ['_csrf_token' => $token], [], []),
            ['id' => '1', 'email_id' => '5']
        );

        $flash = \Core\Http\FlashMessage::get();
        $this->assertNotNull($flash);
        $this->assertSame('error', $flash['type']);
        $this->assertStringContainsString("n'a pas pu être envoyé", $flash['message']);
        // Not `assertStringNotContainsString('renvoyé', …)`: that would fire
        // on « … n'a pas pu être renvoyé », which is a correct wording. What
        // is meant is that the success sentence is not what appears.
        $this->assertNotSame('Email de confirmation renvoyé.', $flash['message']);
        $this->assertStringNotContainsString('Connection', $flash['message']);
    }

    public function testDeletePassesTheServiceReasonOnRatherThanASilentRedirect(): void
    {
        $token = $this->startSessionWithCsrfToken();
        $this->memberService->method('canAccess')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn($this->makeProfile(42));
        $this->memberEmailService->method('deleteEmail')
            ->willThrowException(new MemberEmailException("L'adresse importée depuis Desk ne peut pas être supprimée."));

        $this->controller->delete(
            new Request('POST', '/members/1/emails/5/delete', [], ['_csrf_token' => $token], [], []),
            ['id' => '1', 'email_id' => '5']
        );

        $flash = \Core\Http\FlashMessage::get();
        $this->assertNotNull($flash, 'the refusal left no message, so the address looks deleted');
        $this->assertSame('error', $flash['type']);
        $this->assertSame("L'adresse importée depuis Desk ne peut pas être supprimée.", $flash['message']);
    }

    public function testReactivatePassesTheServiceReasonOnRatherThanASilentRedirect(): void
    {
        $token = $this->startSessionWithCsrfToken();
        $this->memberService->method('canAccess')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn($this->makeProfile(42));
        $this->memberEmailService->method('reactivateEmail')
            ->willThrowException(new MemberEmailException("Cette adresse n'est pas désinscrite."));

        $this->controller->reactivate(
            new Request('POST', '/members/1/emails/5/reactivate', [], ['_csrf_token' => $token], [], []),
            ['id' => '1', 'email_id' => '5']
        );

        $flash = \Core\Http\FlashMessage::get();
        $this->assertNotNull($flash, 'the refusal left no message, so the address looks reactivated');
        $this->assertSame('error', $flash['type']);
        $this->assertSame("Cette adresse n'est pas désinscrite.", $flash['message']);
    }

    public function testUnblockBouncePassesTheServiceReasonOnRatherThanASilentRedirect(): void
    {
        $token = $this->startSessionWithCsrfToken();
        $this->memberService->method('canAccess')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn($this->makeProfile(42));
        $this->memberEmailService->method('unblockBounce')
            ->willThrowException(new MemberEmailException('Adresse introuvable.'));

        $this->controller->unblockBounce(
            new Request('POST', '/members/1/emails/5/bounce-unblock', [], ['_csrf_token' => $token], [], []),
            ['id' => '1', 'email_id' => '5']
        );

        $flash = \Core\Http\FlashMessage::get();
        $this->assertNotNull($flash, 'the refusal left no message, so the block looks lifted');
        $this->assertSame('error', $flash['type']);
        $this->assertSame('Adresse introuvable.', $flash['message']);
    }

    /**
     * The Desk address reaches the service from the member's own profile,
     * never from the request — an address the browser supplied would let
     * somebody name a mailbox that is not theirs. This pins the value that
     * actually travels, which the rest of this file cannot: its fixture
     * profile carries no email, so `null` there proves nothing.
     */
    public function testTheDeskAddressHandedToTheServiceComesFromTheProfile(): void
    {
        $token = $this->startSessionWithCsrfToken();
        $this->memberService->method('canAccess')->willReturn(true);
        $this->memberService->method('getMemberProfile')
            ->willReturn($this->makeProfile(42, 'desk@example.com'));
        $this->memberService->expects($this->once())->method('currentDeskEmailOf')->with(42)->willReturn('desk@example.com');
        $this->memberEmailService->expects($this->once())->method('unblockBounce')
            ->with(42, 0, 'desk@example.com')
            ->willReturn(true);

        $this->controller->unblockBounce(
            new Request('POST', '/members/1/emails/0/bounce-unblock', [], [
                '_csrf_token' => $token,
                // Supplied by the browser, and ignored on purpose.
                'email' => 'attacker@example.com',
            ], [], []),
            ['id' => '1', 'email_id' => '0']
        );
    }

    /**
     * **A TOCTOU window, and not dead code.** `deskEmailFor()` reads the
     * profile a second time, after `requireOwnMemberId()` has already read
     * it — so a member deleted between the two reads lands in its `catch`.
     * The guard turns what would be a 500 into the ordinary answer with no
     * Desk address. Only id 0 reads the profile that second time (issue
     * #586), so that is the id this posts.
     *
     * Reaching it needs the double to answer differently on the second call.
     * That is not a double lying about the system (§3 of the chantier): a
     * member CAN be deleted mid-request, and this is what happens then.
     */
    public function testAProfileThatDisappearsMidRequestStillGetsAnAnswer(): void
    {
        $token = $this->startSessionWithCsrfToken();
        $this->memberService->method('canAccess')->willReturn(true);
        $reads = 0;
        $this->memberService->method('getMemberProfile')->willReturnCallback(
            function () use (&$reads): MemberProfile {
                if (++$reads === 1) {
                    return $this->makeProfile(42, 'desk@example.com');
                }

                throw new MemberNotFoundException('deleted between the two reads');
            }
        );
        // No Desk address travels, rather than no answer at all.
        $this->memberEmailService->expects($this->once())->method('unblockBounce')
            ->with(42, 0, null)
            ->willReturn(true);

        $response = $this->controller->unblockBounce(
            new Request('POST', '/members/1/emails/0/bounce-unblock', [], ['_csrf_token' => $token], [], []),
            ['id' => '1', 'email_id' => '0']
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/members/1', $response->getHeaders()['Location'] ?? null);
        $this->assertSame(2, $reads, 'id 0 reads the Desk address off the profile');
    }

    /**
     * An address with its own row is found by that row, and the service
     * ignores the Desk address for it: the profile, already read by the
     * self-access check, is not hydrated a second time (issue #586).
     */
    public function testAnAddressWithItsOwnRowDoesNotReadTheProfileAgain(): void
    {
        $token = $this->startSessionWithCsrfToken();
        $this->memberService->method('canAccess')->willReturn(true);
        $this->memberService->expects($this->once())->method('getMemberProfile')
            ->willReturn($this->makeProfile(42, 'desk@example.com'));
        $this->memberEmailService->expects($this->once())->method('unblockBounce')
            ->with(42, 5, null)
            ->willReturn(true);

        $this->controller->unblockBounce(
            new Request('POST', '/members/1/emails/5/bounce-unblock', [], ['_csrf_token' => $token], [], []),
            ['id' => '1', 'email_id' => '5']
        );
    }

    // --- a past year's record bearing another address (issue #1539) ---

    /**
     * Desk replaced parent A's address with B's this year. B opens last
     * year's record — every record of the member is theirs (#1101) — which
     * still prints A's address as the Desk one (id 0). Neither « rétablir
     * les e-mails groupés » nor « réessayer cette adresse » may then act on
     * A's mailbox, nor be silently pointed at B's: id 0 is refused with a
     * sentence that says where to go.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('deskAddressActions')]
    public function testIdZeroIsRefusedOnAPastRecordBearingAFormerAddress(string $action): void
    {
        $token = $this->startSessionWithCsrfToken();
        $this->memberService->method('canAccess')->willReturn(true);
        // Last year's record: A's address. The latest record: B's.
        $this->memberService->method('getMemberProfile')->willReturn($this->makeProfile(42, 'parent-a@example.org'));
        $this->memberService->expects($this->once())->method('currentDeskEmailOf')->with(42)->willReturn('parent-b@example.org');
        $this->memberEmailService->expects($this->never())->method('restoreGroupMail');
        $this->memberEmailService->expects($this->never())->method('unblockBounce');

        $response = $this->controller->$action(
            new Request('POST', '/members/1/emails/0/x', [], ['_csrf_token' => $token], [], []),
            ['id' => '1', 'email_id' => '0']
        );

        $this->assertSame('/members/1', $response->getHeaders()['Location'] ?? null);
        $this->assertSame(
            ['type' => 'error', 'message' => MemberEmailService::FORMER_DESK_ADDRESS_MESSAGE],
            \Core\Http\FlashMessage::get()
        );
    }

    /**
     * A record whose Desk address is still the member's — a past year's
     * record of a member whose address never changed — behaves as before,
     * whatever the case or spacing Desk exported it with.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('deskAddressActions')]
    public function testIdZeroStillActsOnAPastRecordBearingTheCurrentAddress(string $action): void
    {
        $token = $this->startSessionWithCsrfToken();
        $this->memberService->method('canAccess')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn($this->makeProfile(42, ' Parent@Example.org'));
        $this->memberService->method('currentDeskEmailOf')->willReturn('parent@example.org');
        if ($action === 'restoreGroupMail') {
            $this->memberEmailService->expects($this->once())->method('restoreGroupMail')
                ->with(42, 0, 'parent@example.org', 1)->willReturn(true);
        } else {
            $this->memberEmailService->expects($this->once())->method('unblockBounce')
                ->with(42, 0, 'parent@example.org')->willReturn(true);
        }

        $this->controller->$action(
            new Request('POST', '/members/1/emails/0/x', [], ['_csrf_token' => $token], [], []),
            ['id' => '1', 'email_id' => '0']
        );

        $this->assertSame('success', \Core\Http\FlashMessage::get()['type'] ?? null);
    }

    /**
     * Desk REMOVED the address since: the latest record carries none. The
     * old record's address is just as much a former one.
     */
    public function testIdZeroIsRefusedWhenTheLatestRecordCarriesNoAddressAnyMore(): void
    {
        $token = $this->startSessionWithCsrfToken();
        $this->memberService->method('canAccess')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn($this->makeProfile(42, 'parent-a@example.org'));
        $this->memberService->method('currentDeskEmailOf')->willReturn(null);
        $this->memberEmailService->expects($this->never())->method('unblockBounce');

        $this->controller->unblockBounce(
            new Request('POST', '/members/1/emails/0/bounce-unblock', [], ['_csrf_token' => $token], [], []),
            ['id' => '1', 'email_id' => '0']
        );

        $this->assertSame('error', \Core\Http\FlashMessage::get()['type'] ?? null);
    }

    /**
     * The same former address named by the id of its Desk-sourced row,
     * which survives until the next import (issue #1100). The controller
     * hands that id to the service untouched — no Desk address read off
     * the record, no check of its own — and says the service's refusal
     * as it says the one for id 0: nothing changed, go to the current
     * record. The refusal itself is MemberEmailServiceTest's
     * testADeskRowOfAFormerAddress* cases, over a real database.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('deskAddressActions')]
    public function testAPositiveIdOfAFormerDeskRowIsRefusedWithTheSameSentence(string $action): void
    {
        $token = $this->startSessionWithCsrfToken();
        $this->memberService->method('canAccess')->willReturn(true);
        $this->memberService->method('getMemberProfile')->willReturn($this->makeProfile(42, 'parent-b@example.org'));
        $this->memberService->expects($this->never())->method('currentDeskEmailOf');
        $refusal = new MemberEmailException(MemberEmailService::FORMER_DESK_ADDRESS_MESSAGE);
        if ($action === 'restoreGroupMail') {
            $this->memberEmailService->expects($this->once())->method('restoreGroupMail')
                ->with(42, 7, null, 1)->willThrowException($refusal);
        } else {
            $this->memberEmailService->expects($this->once())->method('unblockBounce')
                ->with(42, 7, null)->willThrowException($refusal);
        }

        $response = $this->controller->$action(
            new Request('POST', '/members/1/emails/7/x', [], ['_csrf_token' => $token], [], []),
            ['id' => '1', 'email_id' => '7']
        );

        $this->assertSame('/members/1', $response->getHeaders()['Location'] ?? null);
        $this->assertSame(
            ['type' => 'error', 'message' => MemberEmailService::FORMER_DESK_ADDRESS_MESSAGE],
            \Core\Http\FlashMessage::get()
        );
    }

    public static function deskAddressActions(): iterable
    {
        yield 'rétablir les e-mails groupés' => ['restoreGroupMail'];
        yield 'réessayer cette adresse' => ['unblockBounce'];
    }
}
