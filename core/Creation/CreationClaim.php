<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Creation;

/**
 * One creation in progress, handed to the callback that creates.
 *
 * {@see created()} is called as soon as the object exists — inside its own
 * transaction when it has one — rather than at the end of the request: what
 * follows (an e-mail, a notification, a journal line) can fail, and a retry
 * must then lead to the object instead of making a second one.
 */
final class CreationClaim
{
    /** @param \Closure(int): void|null $record null when the request carries no token */
    public function __construct(private readonly ?\Closure $record = null)
    {
    }

    public function created(int $objectId): void
    {
        if ($this->record !== null) {
            ($this->record)($objectId);
        }
    }
}
