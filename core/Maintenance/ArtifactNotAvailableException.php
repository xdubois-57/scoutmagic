<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Maintenance;

/**
 * GitHub answered 404 to the download of an update archive.
 *
 * A distinct type, because on the development channel that answer is not
 * always final (issue #1884). The archive is published a minute or two after
 * the push, and GitHub's asset hosts have been seen to keep answering 404 for
 * more than a minute after the publication — and to answer the existence
 * probe (HEAD) and the download (GET) differently. Whether the answer ends
 * the install or only postpones it is decided by the caller, from the
 * deadline the payload carries, not by the message.
 */
class ArtifactNotAvailableException extends UpdateException
{
}
