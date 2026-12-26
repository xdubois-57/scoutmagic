<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall;

use Core\Exception\UserFacingException;

/** An entry « Jamais freinées » cannot take: every message is the French sentence the superadmin reads. */
final class FirewallAllowlistException extends \RuntimeException implements UserFacingException
{
}
