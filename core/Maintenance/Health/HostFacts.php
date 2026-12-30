<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Maintenance\Health;

use Core\Scheduler\CronStatus;
use Core\System\CronExecutionFacts;

/**
 * What was measured on this host, and nothing else — HostHealth turns it
 * into lines. Kept apart so the lines can be tested for every state
 * without a host that lacks ffmpeg, sodium or a writable storage/.
 */
final class HostFacts
{
    /**
     * @param list<string> $missingMailExtensions the PHP extensions the IMAP library needs that are not loaded
     */
    public function __construct(
        public readonly CronStatus $cron,
        /** THIS (web) PHP: a shell-execution function is callable (not in disable_functions). */
        public readonly bool $shellDeclared,
        /** And running a command through it actually works (ShellExecutor::probe()). */
        public readonly bool $shellWorks,
        public readonly bool $zipEncryption,
        public readonly bool $sodium,
        public readonly bool $gd,
        public readonly array $missingMailExtensions,
        public readonly string $phpVersion,
        public readonly string $databaseDriver,
        public readonly string $databaseVersion,
        public readonly bool $storageWritable,
        /** The web PHP's execution function, and the probe's exact words (#700). */
        public readonly ?string $shellFunction = null,
        public readonly string $shellDetail = '',
        /**
         * What the CRON's PHP can execute, measured by public/cron.php —
         * null while it never has. Video and PDF compression depend on this, not on the web.
         */
        public readonly ?CronExecutionFacts $cronExecution = null,
        /** Core\Http\InsecureBrowserAccess's last observation, null when never. */
        public readonly ?int $lastInsecureAccessAt = null,
        /** When these facts were measured — what « il y a » counts from. */
        public readonly int $measuredAt = 0,
        /**
         * The first-install files still on the server — `bootstrap.php`,
         * `token.php` — by name, empty when none is (#1582).
         *
         * @var list<string>
         */
        public readonly array $installerLeftovers = [],
        /**
         * Whether Ghostscript answers to THIS (web) PHP (PdfCompressor::
         * ghostscriptAvailable()) — the countersignature of a rental
         * contract runs in a request, not in the cron (#1532). Null when
         * not measured.
         */
        public readonly ?bool $siteGhostscript = null,
        /** The web PHP can give up on a command after a time limit (ShellExecutor::isBounded()). */
        public readonly bool $webCommandsBounded = true,
        /**
         * The site's origin from `base_url` as /sitemap.xml and the
         * canonical addresses use it (Core\Seo\SitemapService::origin()),
         * null while it is missing or unusable (#2191).
         */
        public readonly ?string $siteOrigin = null,
        /**
         * The unit's own robots.txt in the document root, which the web
         * server serves instead of the generated one — its text, or null
         * when there is none (#2191).
         */
        public readonly ?string $customRobotsTxt = null,
    ) {
    }
}
