<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\SupportDashboard\Service;

/**
 * Masks, in a web server's configuration, the VALUES that can carry a
 * secret or the name of a person — and nothing else (issue #1535).
 *
 * A `.htaccess` is in the triage extract on purpose: it is what explains a
 * site that answers 403 or 404 to everything, and the rewrite rules, the
 * `DirectoryIndex` and the deny rules must reach the triage byte for byte.
 * What an administrator or a host may have added to it is another matter:
 * `SetEnv API_KEY …`, an `AuthUserFile /home/jdupont/.htpasswd`, a
 * `Require user marie`. The directive and the structure stay; the value
 * is replaced by {@see self::MARKER}, or by a stable token for a user name
 * so that « the same user » is still visible.
 *
 * **What is masked:** the value of `SetEnv`; the `NAME=value` assignments
 * of `SetEnvIf`, `SetEnvIfNoCase`, `BrowserMatch` and `BrowserMatchNoCase`;
 * the value of `RequestHeader set|add|append|merge` (a request header can
 * carry a credential to the backend); the path of `AuthUserFile`,
 * `AuthGroupFile`, `AuthDBMUserFile` and `AuthDBMGroupFile`; the names
 * after `Require user`.
 *
 * **What is not, on purpose:** `Header` — a RESPONSE header is sent to
 * every visitor, so it cannot be a secret, and the `.htaccess` ScoutMagic
 * ships sets its security headers that way and must come out unchanged;
 * `PassEnv`, which names variables and carries no value; comments.
 * Account names inside a path (`/home/<account>/`) are replaced by
 * {@see TriageExtractScrubber}, which runs over the same text afterwards.
 */
final class ServerConfigScrubber
{
    public const MARKER = '[retiré]';

    /** An Apache argument: a quoted string or a run of non-blank characters. */
    private const ARG = '(?:"(?:[^"\\\\]|\\\\.)*"|\'[^\']*\'|\S+)';

    public static function scrub(string $text, TriageExtractScrubber $tokens): string
    {
        $text = (string) preg_replace(
            '/^([ \t]*SetEnv[ \t]+\S+[ \t]+).*$/mi',
            '$1' . self::MARKER,
            $text
        );
        $text = (string) preg_replace_callback(
            '/^([ \t]*(?:SetEnvIf|SetEnvIfNoCase)[ \t]+\S+[ \t]+' . self::ARG . '[ \t]+)(.*)$/mi',
            static fn (array $m): string => $m[1] . self::maskAssignments($m[2]),
            $text
        );
        $text = (string) preg_replace_callback(
            '/^([ \t]*(?:BrowserMatch|BrowserMatchNoCase)[ \t]+' . self::ARG . '[ \t]+)(.*)$/mi',
            static fn (array $m): string => $m[1] . self::maskAssignments($m[2]),
            $text
        );
        $text = (string) preg_replace(
            '/^([ \t]*RequestHeader[ \t]+(?:set|add|append|merge)[ \t]+\S+[ \t]+).*$/mi',
            '$1' . self::MARKER,
            $text
        );
        $text = (string) preg_replace(
            '/^([ \t]*Auth(?:DBM)?(?:User|Group)File[ \t]+).*$/mi',
            '$1' . self::MARKER,
            $text
        );

        return (string) preg_replace_callback(
            '/^([ \t]*Require[ \t]+(?:not[ \t]+)?user[ \t]+)(.*)$/mi',
            static function (array $m) use ($tokens): string {
                $names = preg_split('/[ \t]+/', trim($m[2])) ?: [];

                return $m[1] . implode(' ', array_map(
                    static fn (string $name): string => $tokens->token('user', $name),
                    $names
                ));
            },
            $text
        );
    }

    /** `ENV=value other=value2 flag` → `ENV=[retiré] other=[retiré] flag`. */
    private static function maskAssignments(string $arguments): string
    {
        return (string) preg_replace('/(=)' . self::ARG . '/', '$1' . self::MARKER, $arguments);
    }
}
