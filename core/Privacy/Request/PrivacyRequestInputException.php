<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Request;

/**
 * A data-subject request the superadmin typed that cannot be kept as it is
 * — a required field empty, a date that is not one, an extension announced
 * too late, a member or an account that does not exist, a page that went
 * stale (chantier RGPD, IT-10).
 *
 * Marked user-facing because every message is a French sentence written at
 * its `throw` site in {@see PrivacyRequestService}, naming a field of the
 * form and never what was typed in it: a request names a person, and a
 * message is no place for it.
 */
class PrivacyRequestInputException extends \InvalidArgumentException implements \Core\Exception\UserFacingException
{
}
