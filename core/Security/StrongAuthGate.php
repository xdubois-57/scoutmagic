<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

use Core\Http\Request;

/**
 * The limited session of the « connexion renforcée » (issue #2261, decision
 * D14): an account the unit requires it of — or that chose it and has lost
 * a piece since — and that has no password or no authenticator app yet is
 * signed in, but may go nowhere else than « Protégez votre compte ».
 *
 * Modelled on ProfileCompletionGate, for the same three reasons, and run
 * after it and after the RBAC guard by the FrontController:
 *
 * - **a public route is never intercepted** — the screen loads the
 *   manifest and the icons, and anything an anonymous visitor reaches
 *   grants nothing new — decided from the route's declared `role_min`;
 * - **logging out is always possible**;
 * - **adding a digital key is always possible**: the assistant's first,
 *   optional step registers one through the usual two endpoints, and a key
 *   signs in without a password or a code, so it is no way around the gate.
 *
 * What the limited session cannot do is precisely what it would need the
 * missing pieces for: read the members' data, change anything else.
 */
final class StrongAuthGate
{
    /** « Protégez votre compte » — its GET and its POST. */
    public const PATH = '/account/strong-auth';

    /** Beyond the public routes, what a limited session may still reach. */
    private const ALWAYS_ALLOWED = [
        self::PATH,
        '/logout',
        '/account/passkey/register-options',
        '/account/passkey/register',
    ];

    public function __construct(private readonly bool $limited)
    {
    }

    /** Built from the signed-in account's status, or from null for nobody signed in. */
    public static function forStatus(?StrongAuthStatus $status): self
    {
        return new self($status !== null && $status->isIncomplete());
    }

    public function isLimited(): bool
    {
        return $this->limited;
    }

    /** Whether this request must be sent to the assistant instead of where it asked. */
    public function blocks(Request $request, string $roleMin): bool
    {
        if (!$this->limited || $roleMin === Role::PUBLIC->value) {
            return false;
        }

        return !in_array($request->getPath(), self::ALWAYS_ALLOWED, true);
    }
}
