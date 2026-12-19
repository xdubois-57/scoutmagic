<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Groups\Service;

/**
 * A post or a reply carrying a request token (Support\RequestToken) that
 * the same login has already published with — two copies of one attempt
 * that raced past the controller's own lookup, the second stopped by the
 * UNIQUE index. Never shown to anybody: the controller answers with the
 * message that already exists, exactly as it does when its lookup finds
 * it first.
 */
final class DuplicateRequestException extends \RuntimeException
{
    public function __construct(public readonly int $existingId)
    {
        parent::__construct('Duplicate request token.');
    }
}
