<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

use Core\Exception\UserFacingException;

/**
 * The master key cannot be created or used (issue #2138).
 *
 * Its own class so that the installation wizard says so, instead of
 * blaming the database for it: every message built with it is French, says
 * which key is concerned and what to do, and carries no path.
 */
class MasterKeyException extends \RuntimeException implements UserFacingException
{
}
