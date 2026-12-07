<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Request\Copy;

/**
 * The review a superadmin posted no longer describes the data: a block, a
 * line or a file appeared, went or changed since the page was shown. Its
 * page is shown again on the data as it now stands, with the passages
 * typed beside it to be copied — never applied to data nobody reviewed.
 */
final class PrivacyExportStaleException extends PrivacyExportException
{
}
