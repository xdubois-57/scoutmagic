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
 * of `SetEnvIf`, `SetEnvIfNoCase`, `SetEnvIfExpr`, `BrowserMatch` and `BrowserMatchNoCase`;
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
    private const ARG = '(?:"(?:[^"\\\\\n]|\\\\(?:\r?\n|.))*"|\'[^\'\n]*\'|\S+)';

    /** Blanks between two arguments, a backslash-newline continuation included. */
    private const SEP = '(?:[ \t]|\\\\\r?\n)+';

    /** The rest of a LOGICAL directive: every line that ends in a backslash continues it. */
    private const REST = '(?:[^\n]*\\\\\r?\n)*[^\n]*';

    /** One `SetEnvIf` / `BrowserMatch` argument; an assignment's value may be quoted. */
    private const ASSIGNMENT_ARG = '(?:"(?:[^"\\\\\n]|\\\\(?:\r?\n|.))*"|\'[^\'\n]*\''
        . '|[^\s"\'=]*=(?:"(?:[^"\\\\\n]|\\\\(?:\r?\n|.))*"|\'[^\'\n]*\'|(?:\\\\\r?\n|\S)*)|(?:\\\\\r?\n|\S)+)';

    public static function scrub(string $text, TriageExtractScrubber $tokens): string
    {
        $text = (string) preg_replace(
            '/^([ \t]*SetEnv' . self::SEP . '\S+' . self::SEP . ')' . self::REST . '$/mi',
            '$1' . self::MARKER,
            $text
        );
        $text = (string) preg_replace_callback(
            '/^([ \t]*(?:SetEnvIf|SetEnvIfNoCase)' . self::SEP . '\S+' . self::SEP . self::ARG . self::SEP . ')'
                . '(' . self::REST . ')$/mi',
            static fn (array $m): string => $m[1] . self::maskAssignments($m[2]),
            $text
        );
        // `SetEnvIfExpr <expression> NAME=value …`: one expression, then the assignments.
        $setEnvIfExpr = '/^([ \t]*SetEnvIfExpr' . self::SEP . self::ARG . self::SEP . ')(' . self::REST . ')$/mi';
        $text = (string) preg_replace_callback(
            $setEnvIfExpr,
            static fn (array $m): string => $m[1] . self::maskAssignments($m[2]),
            $text
        );
        $text = (string) preg_replace_callback(
            '/^([ \t]*(?:BrowserMatch|BrowserMatchNoCase)' . self::SEP . self::ARG . self::SEP . ')'
                . '(' . self::REST . ')$/mi',
            static fn (array $m): string => $m[1] . self::maskAssignments($m[2]),
            $text
        );
        $requestHeader = '/^([ \t]*RequestHeader' . self::SEP . '(?:set|add|append|merge|setifempty|edit\*?)'
            . self::SEP . '\S+' . self::SEP . ')' . self::REST . '$/mi';
        $text = (string) preg_replace($requestHeader, '$1' . self::MARKER, $text);
        $text = (string) preg_replace(
            '/^([ \t]*(?:Auth(?:DBM)?(?:User|Group)File|auth_basic_user_file)' . self::SEP . ')' . self::REST . '$/mi',
            '$1' . self::MARKER,
            $text
        );

        $text = self::maskSecretDirectives($text);

        $requireUser = '/^([ \t]*Require' . self::SEP . '(?:not' . self::SEP . ')?user' . self::SEP . ')('
            . self::REST . ')$/mi';

        $maskNames = static function (array $m) use ($tokens): string {
            $names = preg_split('/(?:[ \t]|\\\\\r?\n)+/', trim($m[2])) ?: [];
            $masked = [];
            foreach ($names as $name) {
                if ($name !== '' && $name !== '\\') {
                    $masked[] = $tokens->token('user', $name);
                }
            }

            return $m[1] . implode(' ', $masked);
        };

        return (string) preg_replace_callback($requireUser, $maskNames, $text);
    }

    /**
     * The directives of an nginx or Apache configuration that hold a value
     * under a name which says it is a secret: `fastcgi_param DB_PASSWORD "x";`,
     * `proxy_set_header Authorization "Bearer x";`, `env API_TOKEN=x;`,
     * `set $api_key x;`, `Define API_TOKEN x`, and a directive whose own name
     * is one (`AuthLDAPBindPassword x`). The name stays, the value goes.
     */
    private static function maskSecretDirectives(string $text): string
    {
        $secret = '(?:pass(?:word|wd)|secret|token|api[_-]?key|credential|authorization|cookie|bearer|dsn|salt)';
        // A value stops at `;` or at the end of its LOGICAL line: a backslash continues it.
        $value = '("(?:[^"\\\\\n]|\\\\(?:\r?\n|.))*"|\'[^\'\n]*\'|(?:[^;\n\\\\]|\\\\(?:\r?\n|.))*?)'
            . '(?=[ \t]*(?:;|$))';
        $named = '/^([ \t]*(?:fastcgi_param|uwsgi_param|scgi_param|proxy_set_header|set|env|Define)'
            . self::SEP . '\$?[^\s;=]*' . $secret . '[^\s;=]*(?:' . self::SEP . '|=))' . $value . '/mi';
        $text = (string) preg_replace($named, '$1' . self::MARKER, $text);

        $ownName = '(?:pass(?:word|wd)|secret|token|api[_-]?key|credential|salt)';
        $byDirective = '/^([ \t]*[A-Za-z_]*' . $ownName . '[A-Za-z_]*' . self::SEP . ')' . $value . '/mi';

        return (string) preg_replace($byDirective, '$1' . self::MARKER, $text);
    }

    /**
     * `ENV=value other="v w" "quoted=value with blanks" flag`
     * → `ENV=[retiré] other=[retiré] "quoted=[retiré]" flag`.
     */
    private static function maskAssignments(string $arguments): string
    {
        return (string) preg_replace_callback(
            '/' . self::ASSIGNMENT_ARG . '/',
            static function (array $m): string {
                $arg = $m[0];
                $quote = $arg[0] === '"' || $arg[0] === "'" ? $arg[0] : '';
                $inner = $quote === '' ? $arg : substr($arg, 1, -1);
                $equals = strpos($inner, '=');
                if ($equals === false) {
                    return $arg;
                }

                return $quote . substr($inner, 0, $equals + 1) . self::MARKER . $quote;
            },
            $arguments
        );
    }
}
