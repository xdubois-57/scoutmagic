<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\News\Service;

/**
 * A response added by hand refused because of the structured communication
 * typed, or of the bank movements that carry it (issue #2201): the dialog
 * shows the sentence there, and checks the communication again.
 */
class CommunicationRefusedException extends NewsException
{
}
