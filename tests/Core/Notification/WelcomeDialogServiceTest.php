<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Notification;

use Core\Notification\PushInvitationRepository;
use Core\Notification\WelcomeDialogService;
use Core\Notification\WelcomeOffers;
use Core\Security\PasskeyInvitationRepository;
use Core\Security\WebAuthnCredentialRepository;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * Which requests carry the welcome dialog, and with which proposals
 * (ARCHITECTURE.md §8.111, #1810).
 *
 * Every case here is a "no" the browser would never get to correct, which
 * is what makes them worth pinning: the client half of the decision can
 * only ever drop a proposal or refuse to open a dialog the server put in
 * the page, so a page that ships a proposal when it should not is a
 * proposal nothing stops.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class WelcomeDialogServiceTest extends TestCase
{
    private const KEY = 'BFakeVapidPublicKey';

    private \PDO $pdo;
    private PushInvitationRepository $invitations;
    private PasskeyInvitationRepository $passkeyInvitations;
    private WebAuthnCredentialRepository $passkeys;
    private int $accountId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->invitations = new PushInvitationRepository($this->pdo);
        $this->passkeyInvitations = new PasskeyInvitationRepository($this->pdo);
        $this->passkeys = new WebAuthnCredentialRepository($this->pdo);

        $stmt = $this->pdo->prepare('INSERT INTO user_accounts (email_encrypted, email_blind_index) VALUES (?, ?)');
        $stmt->execute(['parent@test.be', hash('sha256', 'parent@test.be')]);
        $this->accountId = (int) $this->pdo->lastInsertId();
    }

    private function service(string $vapidPublicKey = self::KEY): WelcomeDialogService
    {
        return new WelcomeDialogService($this->invitations, $this->passkeyInvitations, $this->passkeys, $vapidPublicKey);
    }

    /**
     * Whether the page carries the dialog at all — the gate both proposals
     * share, read the way base.html.twig reads it.
     */
    private function offered(?int $accountId, string $method, string $path, bool $cookies, bool $profile): bool
    {
        return $this->offers($accountId, $method, $path, $cookies, $profile)->any();
    }

    private function offers(
        ?int $accountId,
        string $method = 'GET',
        string $path = '/',
        bool $cookies = true,
        bool $profile = true,
        bool $recent = true
    ): WelcomeOffers {
        return $this->service()->offersForRequest($accountId, $method, $path, $cookies, $profile, $recent);
    }

    public function testAnOrdinaryPageOfASignedInAccountCarriesTheInvitation(): void
    {
        $this->assertTrue($this->offered($this->accountId, 'GET', '/', true, true));
    }

    public function testAVisitorWithNoAccountIsNeverAsked(): void
    {
        $this->assertFalse($this->offered(null, 'GET', '/', true, true));
    }

    /**
     * No VAPID key pair means the installation has no Web Push at all —
     * the dialog would ask for something nothing can deliver, and the
     * browser's permission prompt would be spent for nothing.
     */
    public function testAnInstallationWithoutAVapidKeyPairNeverOffersPush(): void
    {
        $this->assertFalse($this->service('')->offersForRequest($this->accountId, 'GET', '/', true, true, true)->push);
    }

    /**
     * A modal backdrop over the consent banner swallows every click aimed
     * at the decision the site is asking for, and the reader's only way
     * out — dismissing the dialog — answers « Plus tard » for good. The
     * gate is *answered*, either way, never *accepted*.
     */
    public function testNothingIsOfferedWhileTheCookieBannerIsStillUnanswered(): void
    {
        $this->assertFalse($this->offered($this->accountId, 'GET', '/', false, true));
    }

    /**
     * #1777. Until the account has given its name every non-public page is
     * a redirect to the completion form, so the dialog's answer could not
     * be recorded. `/account` is excluded already; the public pages the
     * gate lets through are not, so the rule is its own. Nothing is
     * recorded by withholding it, and it is offered again once the profile
     * is complete.
     */
    public function testNothingIsOfferedWhileTheProfileIsIncompleteAndNothingIsRecorded(): void
    {
        foreach (['/', '/rgpd', '/members/12', '/account/complete-profile'] as $path) {
            $this->assertFalse($this->offered($this->accountId, 'GET', $path, true, false), $path);
        }
        $this->assertNull($this->invitations->dismissedAt($this->accountId));
        $this->assertTrue($this->offered($this->accountId, 'GET', '/', true, true));
    }

    public function testAnAccountThatAnsweredPlusTardToPushIsNeverOfferedPushAgain(): void
    {
        $this->invitations->dismiss($this->accountId);

        $offers = $this->offers($this->accountId);
        $this->assertFalse($offers->push);
        // Declining the notifications says nothing about the key (#1810).
        $this->assertTrue($offers->passkey);
    }

    // --- Connexion simplifiée (#1810) ----------------------------------

    public function testAnAccountWithNoKeyIsOfferedOneRightAfterSigningIn(): void
    {
        $this->assertTrue($this->offers($this->accountId)->passkey);
    }

    /**
     * The maintainer's rule: the dialog offers the account's FIRST key and
     * nothing more. A key count does not prove a key is usable on this
     * device, and the site does not pretend to know; the next keys are
     * « Mon compte »'s.
     */
    public function testAnAccountThatAlreadyHasAKeyIsNeverOfferedAnother(): void
    {
        $this->passkeys->create($this->accountId, 'cred-1', 'public-key', 'Téléphone');

        $offers = $this->offers($this->accountId);
        $this->assertFalse($offers->passkey);
        $this->assertTrue($offers->push);
    }

    public function testAnAccountThatAnsweredPlusTardToTheKeyIsNeverOfferedItAgain(): void
    {
        $this->passkeyInvitations->dismiss($this->accountId);

        $offers = $this->offers($this->accountId);
        $this->assertFalse($offers->passkey);
        // And the reverse: declining the key leaves push on offer.
        $this->assertTrue($offers->push);
    }

    /**
     * A key can only be added within ten minutes of a sign-in (#1115).
     * Outside that window the proposal is not shown — and nothing is
     * recorded, so the next sign-in brings it back.
     */
    public function testTheKeyIsOnlyOfferedWhileTheSignInIsRecent(): void
    {
        $this->assertFalse($this->offers($this->accountId, recent: false)->passkey);
        $this->assertNull($this->passkeyInvitations->dismissedAt($this->accountId));
        $this->assertTrue($this->offers($this->accountId, recent: true)->passkey);
    }

    public function testNothingShipsOnceBothProposalsAreSettled(): void
    {
        $this->invitations->dismiss($this->accountId);
        $this->passkeys->create($this->accountId, 'cred-1', 'public-key', 'Téléphone');

        $this->assertFalse($this->offers($this->accountId)->any());
    }

    public function testTheKeyIsOfferedEvenOnAnInstallationWithoutWebPush(): void
    {
        $offers = $this->service('')->offersForRequest($this->accountId, 'GET', '/', true, true, true);

        $this->assertFalse($offers->push);
        $this->assertTrue($offers->passkey);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function excludedPaths(): array
    {
        return [
            // The « Notifications push » switch the dialog sends the
            // reader to is ON this page.
            'mon compte' => ['/account'],
            'une sous-page du compte' => ['/account/passkeys'],
            'une réponse JSON' => ['/api/push-subscription'],
            'les préférences cookies' => ['/cookies'],
            'la page de connexion' => ['/login'],
            'la proposition de clé numérique' => ['/connexion/cle-numerique'],
            'la page hors connexion' => ['/offline'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('excludedPaths')]
    public function testTheInvitationNeverShipsOnAnExcludedPage(string $path): void
    {
        $this->assertFalse($this->offered($this->accountId, 'GET', $path, true, true));
    }

    /**
     * Prefix, then boundary — the same rule as §8.95's, and the same trap:
     * a page whose path merely starts with the same letters is not the
     * excluded page.
     */
    public function testAPageWhoseNameOnlyStartsLikeAnExcludedOneStillCarriesIt(): void
    {
        $this->assertTrue($this->offered($this->accountId, 'GET', '/accounts-a-nous', true, true));
    }

    public function testNothingIsOfferedOnAWrite(): void
    {
        $this->assertFalse($this->offered($this->accountId, 'POST', '/', true, true));
    }

    public function testTheMethodIsReadCaseInsensitively(): void
    {
        $this->assertTrue($this->offered($this->accountId, 'get', '/', true, true));
    }
}
