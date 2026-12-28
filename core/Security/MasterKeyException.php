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
 * blaming the database for it: every message built with it is French, names
 * the file, and says what to do.
 */
class MasterKeyException extends \RuntimeException implements UserFacingException
{
}
