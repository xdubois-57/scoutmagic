<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Document;

/**
 * A renter's PDF beyond what a contract can be (issue #1955): more pages,
 * or a larger page, than CountersignedContract imports. Thrown before the
 * page that crosses the limit is imported, so a crafted file costs no more
 * than a real contract would.
 */
final class PdfBeyondLimits extends \RuntimeException
{
}
