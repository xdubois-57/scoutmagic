<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\InboundMail\Service;

use Core\Exception\UserFacingException;

/**
 * An edit that kept the stored password while the box no longer points
 * at the server it was typed for — the form changed it, or another save
 * did meanwhile (#1542). Nothing was written. The message is always
 * `MailboxAdminService::PASSWORD_REQUIRED_FOR_NEW_SERVER`, a fixed French
 * sentence, so it may be shown as is.
 */
final class MailboxPasswordRequiredException extends \InvalidArgumentException implements UserFacingException
{
    public function __construct()
    {
        parent::__construct(MailboxAdminService::PASSWORD_REQUIRED_FOR_NEW_SERVER);
    }
}
