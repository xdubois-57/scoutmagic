<?php

declare(strict_types=1);

namespace Tests\Core\System;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Two scripts serve the application to the same browser scenarios:
 * `scripts/e2e.sh`, and `scripts/dast.sh`, which replays them through the
 * security scan. A scenario coming from an outside address (#2108) needs
 * `scripts/e2e-client-address.php` in front of both. Loaded by the first
 * alone, it passes on every machine and fails in the scan forty minutes
 * later.
 *
 * Read as text, for the reason `E2eServiceWorkerProjectRatchetTest` gives.
 */
final class E2eClientAddressIsLoadedByBothServersTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function servers(): iterable
    {
        yield 'the browser suite' => ['scripts/e2e.sh'];
        yield 'the security scan' => ['scripts/dast.sh'];
    }

    #[DataProvider('servers')]
    public function testTheServerLoadsIt(string $script): void
    {
        $this->assertStringContainsString(
            '-d "auto_prepend_file=${REPO_ROOT}/scripts/e2e-client-address.php"',
            (string) file_get_contents(dirname(__DIR__, 3) . '/' . $script)
        );
    }
}
