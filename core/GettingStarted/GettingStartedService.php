<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\GettingStarted;

use Core\Cookie\CookieConsentService;
use Core\Member\MemberProfile;
use Core\Member\MemberService;
use Core\Member\TemporaryMemberProviderInterface;
use Core\Module\GettingStartedCalendarProvider;
use Core\Module\HookRegistry;
use Core\Notification\PushInvitationRepository;
use Core\ScoutYear\ScoutYearResolver;
use Core\ScoutYear\ScoutYearSession;
use Core\Security\AuthSession;
use Core\Security\PasskeyInvitationRepository;
use Core\Security\ProfileCompletionGate;
use Core\Security\Role;
use Core\Security\UserAccountRepository;
use Core\Security\WebAuthnCredentialRepository;

/**
 * Whether the home page carries the « Bien démarrer dans votre unité »
 * card, and which of its lines the account still needs (ARCHITECTURE.md
 * §8.131, #1812).
 *
 * **A set of shortcuts, never a second welcome dialog.** Every line leads
 * to a screen that already exists; the card opens nothing by itself and
 * offers nothing the installed application's welcome dialog (§8.111) was
 * told « Plus tard » about — a refusal there settles the same step here.
 *
 * **Each step is deduced, and only two can be marked.** A key exists or it
 * does not; a refused proposal is on the account. The calendar and the
 * family addresses are the two the site cannot see the end of, so they
 * alone take « C'est fait » / « Pas utile » (GettingStartedStep).
 */
class GettingStartedService
{
    public function __construct(
        private readonly GettingStartedRepository $repository,
        private readonly PushInvitationRepository $pushInvitations,
        private readonly PasskeyInvitationRepository $passkeyInvitations,
        private readonly WebAuthnCredentialRepository $passkeys,
        private readonly MemberService $members,
        private readonly string $vapidPublicKey,
        private readonly ?HookRegistry $hooks = null,
        private readonly ?TemporaryMemberProviderInterface $temporaryMemberProvider = null,
        private readonly ?UserAccountRepository $accounts = null,
        private readonly ?ScoutYearResolver $scoutYears = null,
        private readonly ?CookieConsentService $cookieConsent = null,
    ) {
    }

    /**
     * The card for whoever this request is signed in as — the home page's
     * call. Like the home page's other providers, it resolves the caller
     * from the session itself and answers null for anybody it has nothing
     * to say to, an anonymous visitor included.
     */
    public function cardForCurrentUser(): ?GettingStartedCard
    {
        $accountId = AuthSession::getUserAccountId();
        $email = AuthSession::getEmail();
        if ($accountId === null || $email === null) {
            return null;
        }

        $account = $this->accounts?->findById($accountId);
        if ($account === null || $this->scoutYears === null || $this->cookieConsent === null) {
            return null;
        }

        // The year the visitor is browsing, like the « Espace membres »
        // entries and Core\Offline\LinkedMemberPages: a member's page is
        // named after the member's year.
        $scoutYearId = $this->scoutYears->getEffectiveYear(
            ScoutYearSession::getPreviewId(),
            Role::fromString(AuthSession::getRole())
        )->id;

        return $this->cardFor(
            $accountId,
            $email,
            $scoutYearId,
            $this->cookieConsent->hasConsented(),
            ProfileCompletionGate::isComplete($account)
        );
    }

    /**
     * The decision itself, from values rather than from the session.
     *
     * The card waits behind everything the site must ask first, in the
     * order the welcome dialog does: an answered cookie banner and a
     * complete profile. Hidden for the account, it is gone for good.
     */
    public function cardFor(
        int $accountId,
        string $email,
        int $scoutYearId,
        bool $cookieBannerAnswered,
        bool $profileComplete
    ): ?GettingStartedCard {
        if (!$cookieBannerAnswered || !$profileComplete || $this->repository->isHidden($accountId)) {
            return null;
        }

        $settled = $this->repository->settledSteps($accountId);

        return new GettingStartedCard(
            passkey: $this->passkeyInvitations->dismissedAt($accountId) === null
                && $this->passkeys->countByUserAccountId($accountId) === 0,
            push: $this->vapidPublicKey !== ''
                && $this->pushInvitations->dismissedAt($accountId) === null,
            vapidPublicKey: $this->vapidPublicKey,
            calendarUrl: in_array(GettingStartedStep::Calendar, $settled, true)
                ? null
                : $this->hooks?->getOptional(GettingStartedCalendarProvider::class)?->subscriptionPageUrl(),
            familyMembers: in_array(GettingStartedStep::FamilyEmail, $settled, true)
                ? []
                : $this->familyMembers($email, $scoutYearId),
        );
    }

    /**
     * The members whose addresses this account manages: the ones its own
     * address is linked to this year — exactly the members whose page shows
     * it « Adresses email » (MemberService::canAccess() with no role
     * bypass). A temporary member (§8.42) is left out, as in
     * Core\Offline\LinkedMemberPages: it is the visitor's own provisional
     * identity, not a member of the family.
     *
     * @return list<array{member_year_id: int, first_name: string}>
     */
    private function familyMembers(string $email, int $scoutYearId): array
    {
        $temporaryMemberYearId = $this->temporaryMemberProvider?->resolveMemberYearId($email);

        return array_values(array_map(
            static fn (MemberProfile $member): array => [
                'member_year_id' => $member->memberYearId,
                'first_name' => $member->firstName,
            ],
            array_filter(
                $this->members->getLinkedMembers($email, $scoutYearId),
                // The same test as the member page's own `is_self`
                // (MemberController::show()), which is what renders the
                // « Adresses email » card the link opens: a member linked
                // through a past year's Desk address is not one this
                // account manages addresses for any more.
                fn (MemberProfile $member): bool => $member->memberYearId !== $temporaryMemberYearId
                    && $this->members->canAccess($email, $member->memberYearId, 'identified')
            )
        ));
    }
}
