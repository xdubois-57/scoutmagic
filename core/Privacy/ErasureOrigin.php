<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy;

/**
 * Why an erasure happens — the `origin` the journal lines of IT-04 carry.
 */
enum ErasureOrigin: string
{
    /** The retention purge: a former member past the configured duration (D1, D2). */
    case Retention = 'retention';

    /** A request a superadmin recorded (IT-10, IT-11). */
    case Request = 'request';
}
