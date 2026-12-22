<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Retro\Service;

use Core\Security\Role;
use Core\Security\RoleResolver;
use Core\ScoutYear\AuthorizationYearService;

/**
 * Whom a board may send its results to when it closes (issue #1934): the
 * account setting it, or somebody of the staff — intendant or above, the
 * audience that opens the boards. The message carries every visible
 * comment, so a free address was a way out of the unit.
 */
class NotifyAddressPolicy
{
    public const REFUSED = 'L\'adresse de notification doit être la vôtre ou celle d\'un membre du staff '
        . '(intendant, animateur ou Staff d\'U).';

    public function __construct(
        private RoleResolver $roles,
        private AuthorizationYearService $years
    ) {
    }

    public function accepts(string $address, ?string $ownAddress): bool
    {
        $address = mb_strtolower(trim($address));
        if ($ownAddress !== null && $address === mb_strtolower(trim($ownAddress))) {
            return true;
        }

        return Role::fromString($this->roles->resolveAcrossYears($address, $this->years->resolve()))
            ->hasAccess(Role::INTENDANT);
    }
}
