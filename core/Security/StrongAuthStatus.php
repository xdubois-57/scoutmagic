<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

/**
 * Where one account stands with the « connexion renforcée » (issue #2261),
 * for the role it holds now. Built by StrongAuthPolicy, the one place that
 * answers the question.
 *
 * Three states matter, and the difference between the last two is the
 * point of the class:
 *
 * - **off** — neither chosen nor required: nothing changes (decision D1);
 * - **on and complete** — a password and an app are set: the magic link is
 *   refused (D2, D11), the code is asked after the password;
 * - **on and incomplete** — required by the role, or chosen and a piece
 *   lost since (« Déconnecter partout » takes the password): the magic link
 *   still opens a session, otherwise nobody could ever get in to complete
 *   it, and that session is limited to « Protégez votre compte » (D14).
 */
final class StrongAuthStatus
{
    public function __construct(
        public readonly bool $chosen,
        /** The role that requires it, null when the current role does not. */
        public readonly ?Role $requiredBy,
        public readonly bool $hasPassword,
        public readonly bool $hasApp
    ) {
    }

    public static function off(): self
    {
        return new self(false, null, false, false);
    }

    public function isRequired(): bool
    {
        return $this->requiredBy !== null;
    }

    public function isOn(): bool
    {
        return $this->chosen || $this->isRequired();
    }

    /** On, with both pieces: the state in which the magic link is refused. */
    public function isEnforced(): bool
    {
        return $this->isOn() && $this->hasPassword && $this->hasApp;
    }

    /** On, with a piece missing: the session is limited to the assistant. */
    public function isIncomplete(): bool
    {
        return $this->isOn() && !($this->hasPassword && $this->hasApp);
    }
}
