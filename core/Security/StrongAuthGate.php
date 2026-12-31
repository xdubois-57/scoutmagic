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
 * Modelled on ProfileCompletionGate, with one difference — the first point —, and run
 * after it and after the RBAC guard by the FrontController:
 *
 * - **a public route is reached only if it never reads the account** —
 *   the sign-in pages (the assistant asks for a recent sign-in), the
 *   manifest and the icons, the cookie choice, the privacy notice. Unlike
 *   the profile's gate, a public route is not let through on its declared
 *   `role_min` alone: some answer with what the session's role may see —
 *   `/files/{file}` serves a file reserved to that role —, and the
 *   limited session must see no more than an anonymous visitor;
 * - **the profile's own screen is always reachable**, its gate running
 *   first: otherwise each would send the account to the other;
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

    /** What a limited session may still reach, whatever the route's role. */
    private const ALWAYS_ALLOWED = [
        self::PATH,
        ProfileCompletionGate::PATH,
        '/logout',
        '/account/passkey/register-options',
        '/account/passkey/register',
    ];

    /**
     * The public routes that answer the same to everybody, signed in or
     * not, and that a limited session may therefore still reach: exact
     * paths, and prefixes ending in « / ».
     */
    private const PUBLIC_ALLOWED = [
        '/login',
        '/login/',
        '/auth/',
        '/password-reset/',
        '/cookies',
        '/cookies/',
        '/rgpd',
        '/rgpd/',
        '/manifest.webmanifest',
        '/pwa/',
        '/favicon.ico',
        '/offline',
        '/robots.txt',
        '/api/version',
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
        if (!$this->limited) {
            return false;
        }
        $path = $request->getPath();
        if (in_array($path, self::ALWAYS_ALLOWED, true)) {
            return false;
        }

        return $roleMin !== Role::PUBLIC->value || !self::isSessionIndependent($path);
    }

    private static function isSessionIndependent(string $path): bool
    {
        foreach (self::PUBLIC_ALLOWED as $allowed) {
            $isPrefix = str_ends_with($allowed, '/');
            if ($path === $allowed || ($isPrefix && str_starts_with($path, $allowed))) {
                return true;
            }
        }

        return false;
    }
}
