<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

/**
 * « Ce compte est-il en connexion renforcée ? » (issue #2261, decisions D2,
 * D6 to D9) — the one service that answers, for the sign-in, the limited
 * session, the magic link and « Mon compte ».
 *
 * Two sources, kept apart on purpose (D9): the holder's own choice, stored
 * on the account (StrongAuthRepository), and the unit's requirement, which
 * is never stored per account but read from the role the account holds
 * NOW against the setting `strong_auth_required_roles` — the roles the unit
 * staff ticked on /admin/members/securite. Unticking a role therefore gives
 * the magic link back, on their next request, to exactly those who had not
 * chosen it themselves, and a role lost at the next import ends the
 * requirement the same way. Nothing is ticked by default (D7).
 *
 * The setting is read through a closure so that this class stays free of
 * the settings layer; the closure answers the stored value, a comma list of
 * Role values. An unknown value in it is ignored rather than trusted, and
 * `public` can never be required: an anonymous visitor has no account.
 *
 * Also the holder's guard on removing the app (decision D8): while the
 * connexion renforcée is on, the app can only be replaced.
 */
class StrongAuthPolicy implements AuthenticatorAppRemovalGuard
{
    /** The setting holding the required roles, written by the unit staff's screen. */
    public const SETTING_REQUIRED_ROLES = 'strong_auth_required_roles';

    /** The roles the unit staff may require it for (D7), in the screen's order, with their labels. */
    public const REQUIRABLE_ROLES = [
        'identified' => 'membres et parents',
        'intendant' => 'intendants',
        'chief' => 'animateurs',
        'admin' => 'staff d\'unité',
        'superadmin' => 'superadmins',
    ];

    /** @var \Closure(): string */
    private \Closure $storedRoles;

    /** @var \Closure(int): string */
    private \Closure $roleOf;

    /**
     * @param \Closure(): string $storedRoles the setting's stored value
     * @param \Closure(int): string $roleOf the current role of an account,
     *        for the callers that ask about an account not signed in here
     *        (the guard on removing the app asks about the session's own)
     */
    public function __construct(
        private StrongAuthRepository $repository,
        \Closure $storedRoles,
        ?\Closure $roleOf = null
    ) {
        $this->storedRoles = $storedRoles;
        $this->roleOf = $roleOf ?? static fn(int $userAccountId): string => AuthSession::getRole();
    }

    /** @return list<Role> the roles the unit currently requires it for */
    public function requiredRoles(): array
    {
        $roles = [];
        foreach (explode(',', ($this->storedRoles)()) as $value) {
            $value = trim($value);
            if (array_key_exists($value, self::REQUIRABLE_ROLES)) {
                $roles[$value] = Role::from($value);
            }
        }

        return array_values($roles);
    }

    public function isRequiredFor(Role $role): bool
    {
        return in_array($role, $this->requiredRoles(), true);
    }

    /** Where $userAccountId stands, for the role it holds now. */
    public function statusOf(int $userAccountId, Role $role): StrongAuthStatus
    {
        $facts = $this->repository->factsOf($userAccountId);
        if ($facts === null) {
            return StrongAuthStatus::off();
        }

        return new StrongAuthStatus(
            $facts['chosen'],
            $this->isRequiredFor($role) ? $role : null,
            $facts['has_password'],
            $facts['has_app']
        );
    }

    /** The sentence « Mon compte » shows under the greyed switch (D8). */
    public static function requirementReason(Role $role): string
    {
        return 'Exigée par l\'unité pour les ' . (self::REQUIRABLE_ROLES[$role->value] ?? $role->value) . '.';
    }

    public function refusal(int $userAccountId): ?string
    {
        $status = $this->statusOf($userAccountId, Role::fromString(($this->roleOf)($userAccountId)));
        if (!$status->isOn()) {
            return null;
        }

        return 'Votre application d\'authentification est nécessaire à la connexion renforcée : '
            . 'elle ne peut pas être retirée tant que celle-ci est active. Vous pouvez changer de téléphone.';
    }

    /**
     * « Déconnecter partout » (issue #2261): the account's own choice and its
     * authenticator app go with everything else an intruder could have added.
     * A connexion renforcée the unit requires stays required, by the role.
     */
    public function retire(int $userAccountId): void
    {
        $this->repository->retire($userAccountId);
    }
}
