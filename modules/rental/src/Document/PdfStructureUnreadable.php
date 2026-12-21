<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Document;

/**
 * FPDI's parser could not read a PDF's structure (PdfStructure, issue
 * #1955): a caller deciding whether a copy is clean treats it as not.
 */
final class PdfStructureUnreadable extends \RuntimeException
{
}
