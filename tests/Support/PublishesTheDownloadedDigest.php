<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Support;

use Core\Scheduler\TaskContext;

/**
 * For a test subclass of Core\Maintenance\Task\InstallUpdateHandler that
 * fakes the download: stands in for GitHub by publishing the digest of
 * whatever the fake wrote, so a test about something else passes the
 * digest check (issue #2044) instead of reaching the real API. The tests
 * of that check itself publish their own digest.
 */
trait PublishesTheDownloadedDigest
{
    protected function publishedDigest(string $downloadUrl, string $artifactPath, TaskContext $context): ?string
    {
        $digest = @hash_file('sha256', $artifactPath);

        return $digest === false ? null : $digest;
    }
}
