<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Covoiturage\Service;

/**
 * Somebody else saved the carpool while this form was open (#1905). Writing
 * over it would drop their events — and, with them, who sees the carpool —
 * without anybody having confirmed it: the form is drawn again on what the
 * carpool holds now.
 */
final class CarpoolChangedException extends CarpoolException
{
}
