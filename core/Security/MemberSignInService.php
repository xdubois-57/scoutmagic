<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

use Core\Database\TransactionScope;
use Core\Journal\JournalService;
use Core\Member\MemberAccountResolver;

/**
 * The « Connexion » card of a member's page (issue #2261, decision D16):
 * how each account the member's addresses open is entered, and the two
 * things the unit staff can do for a member who lost their phone or their
 * password — remove the authenticator app, reset the password.
 *
 * **Who may act, on whom.** The routes are the staff's (`admin`). Never on
 * one's own account: that is « Mon compte », where the holder proves who
 * they are. A super-admin's account only by another super-admin — or by the
 * unit staff when it is the only super-admin left, who would otherwise have
 * nobody to turn to. The account must be one this member's addresses open,
 * by the same rule as the sign-in (MemberAccountResolver): a crafted id of
 * somebody else's account is refused as unknown.
 *
 * **What each action does.** It ends every session of the account, tells
 * the holder by the security e-mail who acted (the actor's name, in the
 * e-mail only), and journals at `security` with both ids. Removing the app
 * also forgets the holder's own choice of the connexion renforcée (D16: the
 * link comes back), while a requirement by the role stays and guides them at
 * their next sign-in. Resetting takes the password away and sends the usual
 * reset link, which works for an account without one too: it creates one.
 */
class MemberSignInService
{
    /** @var \Closure(int): Role */
    private \Closure $roleOf;

    /**
     * @param \Closure(int): Role $roleOf the role an account holds now
     */
    public function __construct(
        private MemberAccountResolver $memberAccounts,
        private UserAccountRepository $accounts,
        private StrongAuthPolicy $strongAuth,
        private StrongAuthRepository $strongAuthRepository,
        private AuthenticatorAppRepository $apps,
        private AuthenticatorAppService $appService,
        private WebAuthnCredentialRepository $passkeys,
        private PasswordResetService $passwordReset,
        private AccountAccessRevoker $accessRevoker,
        private \PDO $pdo,
        \Closure $roleOf,
        private ?AccountSecurityAlertService $alerts = null,
        private ?JournalService $journal = null
    ) {
        $this->roleOf = $roleOf;
    }

    /**
     * One row per account the member's addresses open, Desk address first.
     *
     * @return list<array{
     *     account_id: int,
     *     email: string,
     *     has_password: bool,
     *     app_added_at: ?\DateTimeImmutable,
     *     passkeys: int,
     *     strong_auth: string,
     *     strong_auth_cause: ?string,
     *     refusal: ?string
     * }>
     */
    public function accountsOf(int $memberId, int $actorId, bool $actorIsSuperAdmin): array
    {
        $rows = [];
        foreach ($this->memberAccounts->accountIdsForMember($memberId) as $accountId) {
            $account = $this->accounts->findById($accountId);
            if ($account === null) {
                continue;
            }
            $status = $this->strongAuth->statusOf($accountId, ($this->roleOf)($accountId));
            $rows[] = [
                'account_id' => $accountId,
                'email' => $account->email,
                'has_password' => $account->passwordHash !== null,
                'app_added_at' => $this->apps->find($accountId)?->addedAt,
                'passkeys' => $this->passkeys->countByUserAccountId($accountId),
                'strong_auth' => !$status->isOn() ? 'off' : ($status->isEnforced() ? 'on' : 'incomplete'),
                'strong_auth_cause' => $this->causeOf($status),
                'refusal' => $this->refusal($account, $actorId, $actorIsSuperAdmin),
            ];
        }

        return $rows;
    }

    /**
     * Remove the account's authenticator app (D16). The deletion, the
     * forgotten choice and the closed sessions commit together, or none
     * does and a retry can finish; the journal line and the e-mail follow
     * the commit.
     *
     * @throws MemberSignInRefusedException with the sentence to show
     * @return MemberSignInOutcome what the holder's next sign-in will be
     */
    public function removeApp(
        int $memberId,
        int $accountId,
        int $actorId,
        bool $actorIsSuperAdmin
    ): MemberSignInOutcome {
        $account = $this->target($memberId, $accountId, $actorId, $actorIsSuperAdmin);
        $wasOn = $this->strongAuth->statusOf($account->id, ($this->roleOf)($account->id))->isOn();
        $removed = TransactionScope::run($this->pdo, function () use ($account, $actorId): bool {
            if (!$this->apps->delete($account->id)) {
                return false;
            }
            $this->strongAuthRepository->unchoose($account->id);
            $this->endEveryAccess($account->id, $actorId);

            return true;
        });
        if (!$removed) {
            throw new MemberSignInRefusedException('Ce compte n\'a pas d\'application d\'authentification.');
        }
        $this->appService->announceRemovalByStaff($account->id, $actorId, $this->actorName($actorId));

        // Read after the removal, so a role that still requires it says so
        // whatever the holder had chosen (cause « both »).
        if ($this->strongAuth->statusOf($account->id, ($this->roleOf)($account->id))->isOn()) {
            return MemberSignInOutcome::GuidedToTheApp;
        }

        return $wasOn ? MemberSignInOutcome::LinkBack : MemberSignInOutcome::Unchanged;
    }

    /**
     * Take the password away and send the reset link (D16). Refused before
     * anything changes when the address is past the reset link's hourly
     * limit: the password would be gone with no link to choose another.
     *
     * @throws MemberSignInRefusedException with the sentence to show
     * @return bool whether the link was sent — false only when the limit was
     *         reached between the check and the request
     */
    public function resetPassword(int $memberId, int $accountId, int $actorId, bool $actorIsSuperAdmin): bool
    {
        $account = $this->target($memberId, $accountId, $actorId, $actorIsSuperAdmin);
        if ($this->passwordReset->isThrottled($account->email)) {
            throw new MemberSignInRefusedException(
                'Trop de liens de réinitialisation ont été demandés pour ce compte dans la dernière heure. '
                . 'Rien n\'a été changé : réessayez plus tard.'
            );
        }
        TransactionScope::run($this->pdo, function () use ($account, $actorId): void {
            $this->accounts->clearPassword($account->id);
            $this->endEveryAccess($account->id, $actorId);
        });

        try {
            $this->journal?->log(
                'core',
                'password_reset_by_staff',
                'security',
                'Mot de passe d\'un compte réinitialisé par le staff',
                ['user_account_id' => $account->id, 'actor_account_id' => $actorId],
                $actorId
            );
        } catch (\Throwable) {
            // The password is gone; a journal hiccup must not turn that into an error page.
        }
        // The link first, so its own e-mail precedes the alert.
        $sent = $this->passwordReset->requestReset($account->email, $actorId);
        $this->alerts?->report(
            $account->id,
            AccountSecurityChange::PasswordResetByStaff,
            null,
            $this->actorName($actorId)
        );

        return $sent;
    }

    /**
     * Every session, and every lasting way back in: passkeys, device
     * credentials and push devices (AccountAccessRevoker). Someone who held
     * the lost phone's session long enough to register a passkey would
     * otherwise sign straight back in with it, needing neither the password
     * nor the app (issue #1115). Nothing is kept: the staff cannot ask the
     * holder which ones are theirs, and the holder adds their own again.
     */
    private function endEveryAccess(int $accountId, int $actorId): void
    {
        $this->accounts->revokeSessions($accountId);
        $this->accessRevoker->revoke($accountId, [], [], AccountAccessRevoker::REASON_STAFF_RECOVERY, $actorId);
    }

    /** @throws MemberSignInRefusedException */
    private function target(int $memberId, int $accountId, int $actorId, bool $actorIsSuperAdmin): UserAccount
    {
        $account = in_array($accountId, $this->memberAccounts->accountIdsForMember($memberId), true)
            ? $this->accounts->findById($accountId)
            : null;
        if ($account === null) {
            throw new MemberSignInRefusedException('Ce compte n\'ouvre pas la fiche de ce membre.');
        }
        $refusal = $this->refusal($account, $actorId, $actorIsSuperAdmin);
        if ($refusal !== null) {
            throw new MemberSignInRefusedException($refusal);
        }

        return $account;
    }

    /** Why the actor may not act on this account, or null when they may. */
    private function refusal(UserAccount $account, int $actorId, bool $actorIsSuperAdmin): ?string
    {
        if ($account->id === $actorId) {
            return 'C\'est votre propre compte : passez par « Mon compte › Sécurité ».';
        }
        if ($account->isSuperAdmin && !$actorIsSuperAdmin
            && $this->accounts->countUsableSuperAdminsExcept($account->id) > 0) {
            return 'Le compte d\'un superadmin ne peut être débloqué que par un autre superadmin.';
        }

        return null;
    }

    /** 'role', 'choice', 'both', or null when the connexion renforcée is off. */
    private function causeOf(StrongAuthStatus $status): ?string
    {
        if (!$status->isOn()) {
            return null;
        }
        if ($status->isRequired()) {
            return $status->chosen ? 'both' : 'role';
        }

        return 'choice';
    }

    /** The actor as the holder knows them — their name, else their address. In the e-mail only. */
    private function actorName(int $actorId): ?string
    {
        $actor = $this->accounts->findById($actorId);
        if ($actor === null) {
            return null;
        }
        $name = trim(($actor->firstName ?? '') . ' ' . ($actor->lastName ?? ''));

        return $name !== '' ? $name : $actor->email;
    }
}
