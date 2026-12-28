<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\News\Service;

use Modules\News\Repository\FormResponse;

final class ManualResponseResult
{
    /**
     * @param bool $created false when this dialog had recorded it already
     * @param bool $confirmationFailed the e-mail asked for did not leave
     */
    public function __construct(
        public readonly FormResponse $response,
        public readonly bool $created,
        public readonly bool $confirmationFailed = false
    ) {
    }
}
