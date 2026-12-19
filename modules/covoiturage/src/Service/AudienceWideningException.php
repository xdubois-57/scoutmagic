<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Covoiturage\Service;

/**
 * Saving would turn a carpool linked to events into a trip without an
 * event, which every identified member sees (#1893). Never done silently —
 * an event that vanished from the form, or a chip removed in passing, must
 * not open a carpool to the whole unit: the organiser confirms.
 */
final class AudienceWideningException extends CarpoolException
{
}
