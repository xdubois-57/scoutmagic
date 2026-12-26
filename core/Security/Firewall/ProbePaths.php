<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall;

/**
 * The addresses only a scanner asks this site for (#2108, first detector).
 *
 * Every entry is something ScoutMagic does NOT serve, now or behind any
 * placeholder: Tests\Core\Security\Firewall\ProbePathsTest matches each
 * declared route against the whole list.
 *
 * `/wp-content/` is deliberately absent. A unit that moved here from
 * WordPress still has its old photos and PDF linked from search engines and
 * other sites: a person follows those.
 */
final class ProbePaths
{
    /** Label (what the journal and the screen may show) => expression on the decoded path. */
    private const PATTERNS = [
        '/wp-login.php' => '#^/(?:[^/]+/)?wp-login\.php$#i',
        '/wp-admin/' => '#^/(?:[^/]+/)?wp-admin(?:/|$)#i',
        '/wp-includes/' => '#^/(?:[^/]+/)?wp-includes/#i',
        '/wp-config.php' => '#/wp-config\.[^/]*$#i',
        '/wlwmanifest.xml' => '#/wlwmanifest\.xml$#i',
        '/xmlrpc.php' => '#/xmlrpc\.php$#i',
        '/.env' => '#/\.env(?:[._~-][^/]*)?$#i',
        '/.git/' => '#/\.git(?:/|$|config$|-credentials$)#i',
        '/.svn/' => '#/\.(?:svn|hg|bzr)(?:/|$)#i',
        '/.aws/' => '#/\.(?:aws|ssh|docker|kube)(?:/|$)#i',
        '/.vscode/' => '#/\.(?:vscode|idea)/#i',
        '/.htpasswd' => '#/\.ht(?:passwd|access)[^/]*$#i',
        '/phpmyadmin/' => '#^/(?:[^/]+/)?(?:phpmyadmin|pma|myadmin|mysqladmin)[\d._-]*(?:/|$)#i',
        '/adminer.php' => '#/adminer[^/]*\.php$#i',
        '/cgi-bin/' => '#^/cgi-bin(?:/|$)#i',
        '/phpinfo.php' => '#/(?:php_?info|info|test|shell|cmd|c99|r57|wso|alfa)\.php$#i',
        '/vendor/phpunit/' => '#/phpunit/.*eval-stdin\.php$#i',
        '/actuator/' => '#^/actuator(?:/|$)#i',
        '/server-status' => '#^/server-(?:status|info)$#i',
        '/HNAP1/' => '#^/(?:HNAP1|boaform|GponForm|_ignition|solr|jenkins)(?:/|$)#i',
        // Backups left at the root, never deeper: a document of the unit may
        // well be a ZIP, and is served under /files or /documents.
        '/*.sql, /*.zip' => '#^/[^/]+\.(?:sql|zip|tar|tgz|gz|bz2|rar|7z|bak|old|swp)$#i',
    ];

    /**
     * An address of the unit's former WordPress site, which search engines
     * and other sites still link to: it answers 404 and that is all. A
     * crawler checking thirty of them is doing its work.
     */
    public static function isLeftover(string $path): bool
    {
        return preg_match('#^/(?:[^/]+/)?wp-content/uploads/#i', self::normalize($path)) === 1;
    }

    /** The label of the entry this path matches, or null. */
    public static function match(string $path): ?string
    {
        $path = self::normalize($path);
        foreach (self::PATTERNS as $label => $pattern) {
            if (preg_match($pattern, $path) === 1) {
                return $label;
            }
        }

        return null;
    }

    private static function normalize(string $path): string
    {
        return (string) preg_replace('#/{2,}#', '/', rawurldecode($path));
    }
}
