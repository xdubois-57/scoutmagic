<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\SupportDashboard\Service;

use Core\Support\LogTokenRedaction;

/**
 * Replaces what identifies a person in a diagnostic archive with stable,
 * meaningless tokens (ARCHITECTURE.md §8.49sexies).
 *
 * **Stable, not masked.** An IP address becomes `ip-3` — the same `ip-3`
 * on every line it appears on, so a reader can still tell that twelve
 * failed logins came from one client and not twelve, which is exactly
 * the kind of pattern a triage needs. Truncating the last octet would
 * keep the address personal data (a pseudonym is still a pseudonym); a
 * per-run counter with no stored mapping keeps nothing that leads back.
 * The map lives in this object, and this object lives for one extract.
 *
 * What is replaced, in the order it runs:
 *
 *   - e-mail addresses, first, because they carry dots and would
 *     otherwise be cut in half by the address rule below — plain, with
 *     an accented letter, or with its `@` percent-encoded (`%40`) in a
 *     message that is not a URL (issue #1535);
 *   - the address a web server's `[client …:PORT]` / `[remote …:PORT]`
 *     writes: Apache 2.4 puts the port after the address with no
 *     brackets, and for IPv6 the last `:N` is the port (an address
 *     written the same way anywhere else cannot be told from one, which
 *     the extract's README says);
 *   - an IPv6 address carrying an IPv4 one (`::ffff:192.0.2.33`,
 *     `2001:db8::192.0.2.33`) as ONE address — `::ffff:` shares the token
 *     of the IPv4 it maps — and `ip-192-0-2-33` hostnames of a hosting
 *     provider;
 *   - IPv4 addresses, and IPv6 ones under two shapes — the eight-group
 *     form, and any compressed `::` form made of hexadecimal groups.
 *     `Foo::bar` survives because `o` is not hexadecimal; a class whose
 *     name is four hexadecimal letters (`Cafe::add`) would not, and that
 *     is the right side to err on: over-replacing costs a reader one
 *     odd token, under-replacing costs somebody an address;
 *   - long hexadecimal identifiers (32 characters and more): session
 *     ids, password-reset tokens, file ids — none of them personal by
 *     themselves, all of them worth nothing to a triage;
 *   - every capability token Core\Support\LogTokenRedaction masks in the
 *     generating installation — a tokenised route's segment (a retro
 *     board, a calendar feed, a short link, a file id), a token-shaped
 *     path segment, a fragment, a long mixed run, `token=…`. Applied
 *     here AGAIN because the archive is another installation's: one
 *     running a version from before that masking sends its access log
 *     as the server wrote it, and the extract must be at least as strict
 *     as the archive a current version would have sent;
 *   - the internal identifier of a person where it is recognisable as
 *     one: the numeric segment after `/members/`, `/membres/`,
 *     `/users/`, `/comptes/` and their kin in a path, and the value of
 *     a JSON or `key=value` field whose name ends in `_id` or names a
 *     member, a user or an account. A member id means nothing without
 *     the unit's database, but the unit's own RGPD text treats it as a
 *     pseudonym and this extract must not carry what that text says it
 *     does not;
 *   - the VALUE of every query-string parameter that is not a bare
 *     number: a search box, a name filter and a reset token all travel
 *     that way, and the triage needs the page, not what was typed into
 *     it. A bare number of nine digits or more is a phone number or a
 *     national identifier, never a page number, and is tokenised too;
 *   - the account name of a hosting path — `/home/<account>/`,
 *     `/var/www/vhosts/<account>/` — and the remote user a combined
 *     access log writes after the client address.
 *
 * What is deliberately not touched: page paths themselves, user agents,
 * timestamps, plain numbers outside the shapes above, and version
 * numbers — `8.4.1.2` is four dotted groups like an address and is
 * replaced as one, a known limit the README names (issue #1535). A path is what the
 * bug is about; a site's own address, where a log path or a server
 * summary carries it, names an organisation and not a person, and the
 * extract's README says so rather than claiming otherwise.
 */
final class TriageExtractScrubber
{
    /** @var array<string, array<string, string>> kind => (original => token) */
    private array $tokens = [];

    /** @var array<string, int> kind => next counter */
    private array $counters = [];

    /**
     * `\x80-\xFF` admits the bytes of an accented letter without `/u`: a
     * log that is not valid UTF-8 would make a `/u` pattern return null and
     * the scrub would hand back nothing at all.
     */
    private const EMAIL = '/[A-Za-z0-9._%+\-\x80-\xFF]+@[A-Za-z0-9.\-\x80-\xFF]+\.[A-Za-z\x80-\xFF]{2,}/';

    /** The same address with its `@` written `%40`, in free text (a URL path is masked elsewhere). */
    private const EMAIL_ENCODED = '/[A-Za-z0-9._+\-\x80-\xFF]+%40[A-Za-z0-9.\-\x80-\xFF]+\.[A-Za-z\x80-\xFF]{2,}/i';

    /**
     * The address of an Apache `[client ADDRESS:PORT]` or `[remote …]`
     * field that has a colon in it — an IPv6 one — lazily, so the port is
     * the last `:N` before the closing bracket or space.
     */
    private const CLIENT_FIELD = '/(\[(?:client|remote)\s+)([0-9a-f:.]+?):(\d{1,5})(?=[\]\s])/i';

    /**
     * An IPv6 address that ends in a dotted IPv4 one: some groups, or a
     * `::`, then four decimal groups.
     */
    private const IPV6_EMBEDDED = '/(?<![\w:])'
        . '(?:(?:[0-9a-f]{1,4}:){2,6}|(?:[0-9a-f]{1,4}(?::[0-9a-f]{1,4}){0,5})?::(?:[0-9a-f]{1,4}:){0,5})'
        . '((?:\d{1,3}\.){3}\d{1,3})(?!\.\d)(?!\w)/i';

    /** The `ip-192-0-2-33.dyn.example` hostname some providers give a server. */
    private const HYPHENATED_IPV4 = '/(?<![0-9A-Za-z])ip[-_]((?:\d{1,3}-){3}\d{1,3})(?![0-9])/i';

    /**
     * Four dotted groups, not glued to a longer dotted number on either
     * side — a full stop closing the sentence is not a fifth group. A dot
     * may be escaped (`^203\.0\.113\.7$`, how a rewrite rule or a
     * `SetEnvIf` writes an address in a regular expression): it is the same
     * address and gets the same token.
     */
    private const IPV4 = '/(?<!\d\.)(?<!\d\\\\\.)(?<![0-9A-Za-z])'
        . '(?:\d{1,3}\\\\?\.){3}\d{1,3}(?!\\\\?\.\d)(?![0-9A-Za-z])/';

    /** Eight hexadecimal groups, seven colons. */
    private const IPV6_FULL = '/(?<![\w:])(?:[0-9a-f]{1,4}:){7}[0-9a-f]{1,4}(?![\w:])/i';

    /**
     * A compressed form: some groups, a `::`, some groups, every group
     * hexadecimal. No digit is required — `dead:beef::cafe` is an
     * address too — so a class name of four hexadecimal letters before a
     * `::` is replaced as well; see the class comment for why that is
     * the acceptable side.
     */
    private const IPV6_COMPRESSED = '/(?<![\w:])'
        . '(?:[0-9a-f]{1,4}(?::[0-9a-f]{1,4}){0,6})?'
        . '::'
        . '(?:[0-9a-f]{1,4}(?::[0-9a-f]{1,4}){0,6})?'
        . '(?![\w:])/i';

    private const LONG_HEX = '/\b[0-9a-f]{32,}\b/i';

    /**
     * The id after a path segment that names a person's record —
     * `/members/{id}`, `/passage/membre/{id}`, `/mass-mail/recipients/{id}`,
     * `/inscriptions/suivi/demande/{id}`, `/password-reset/{id}` and their
     * kin, read off the routes this codebase declares. Deliberately not
     * `/finance/accounts/{id}` or `/gallery/{id}`: an account or an album
     * is not a person, and a log that keeps those numbers is a log a
     * triage can still follow. (`/files/{file}` is masked anyway, by
     * LogTokenRedaction: a file's address is a capability.)
     */
    private const PERSON_PATH_ID = '~(/(?:'
        . 'members?|membres?|users?|utilisateurs?|comptes?|user-accounts?'
        . '|recipients?|contacts?|demandes?|attestations?|departs|password-reset'
        . '|animateurs?|parents?|families|familles?|households?|menages?|staff'
        . ')/)(\d+)(?=[/?#\s"\'<>]|$)~i';

    /**
     * A JSON or `key=value` field whose name says it holds a person's
     * id: `"member_id": 42`, `user_account_id=7`, `"user": 3` — and the
     * camel-cased spellings a JavaScript payload uses, `memberId`,
     * `userAccountId`, matched case-sensitively so that `valid` is not
     * read as `val` + `id`.
     */
    private const PERSON_FIELD_ID = '/((?:"|\b)(?:[a-z_]*_id|(?-i:[a-zA-Z]*[a-z]Id)|member|user|account|parent|chef)'
        . '"?\s*[:=]\s*"?)'
        . '(\d+)(?="?(?:[,}\s&]|$))/i';

    /**
     * Every query-string value that is not a bare number. `?page=2` keeps
     * its 2; `?q=Dupont`, `?token=…` and `?email=…` lose what was typed.
     * The name is anything up to the `=`, so a dotted `filter.name` or a
     * percent-encoded `%66ilter` is a name too.
     */
    private const QUERY_VALUE = '/([?&][^=&\s"\'<>]+=)(?!\d+(?:[&\s"\'<>]|$))[^&\s"\'<>]+/';

    /** A hosting path whose next segment is an account name. */
    private const ACCOUNT_PATH = '~(/(?:home\d*|Users|var/www/vhosts)/)([^/\s"\'<>:]+)~';

    /** A bare number nine digits long or more, as a query-string value. */
    private const LONG_NUMBER_VALUE = '/([?&][^=&\s"\'<>]+=)(\d{9,})(?=[&\s"\'<>]|$)/';

    /**
     * The remote user an access log writes right before its date, after the
     * identd field — `203.0.113.7 - jdupont [06/Sep/2026:…`, and the same
     * with the virtual host in front (`vhost_combined`). No field before the
     * user starts with `[`: the real date does, so a date-shaped text a
     * visitor puts in the Referer or the User-Agent, further right, can never
     * be taken for the anchor.
     */
    private const REMOTE_USER = '~^((?:[^\s\[]\S* )+)(?!-(?= \[))([^\s\[]\S*)(?= \[\d{1,2}/[A-Za-z]{3}/\d{4}:)~m';

    /**
     * A web server's configuration — a `.htaccess`, an `apache2.conf` —
     * with what identifies a person replaced and nothing else touched:
     * addresses, e-mail addresses, long identifiers and account names in a
     * path. The rules for a log (a URL's token, a query value, a member id,
     * a remote user) are about what a visitor sent and would only rewrite a
     * comment or a rule here, while the file has to reach the triage exactly
     * as written (issue #1535).
     */
    public function scrubConfiguration(string $text): string
    {
        return LogTokenRedaction::redactSecrets($this->replaceAccountPaths($this->scrubIdentity($text)));
    }

    public function scrub(string $text): string
    {
        $text = $this->scrubIdentity($text);
        $text = LogTokenRedaction::redactLines($text);
        $text = (string) preg_replace_callback(
            self::PERSON_PATH_ID,
            fn (array $m): string => $m[1] . $this->token('id', $m[2]),
            $text
        );
        $text = (string) preg_replace_callback(
            self::PERSON_FIELD_ID,
            fn (array $m): string => $m[1] . $this->token('id', $m[2]),
            $text
        );

        $text = (string) preg_replace(self::QUERY_VALUE, '$1…', $text);
        $text = (string) preg_replace_callback(
            self::LONG_NUMBER_VALUE,
            fn (array $m): string => $m[1] . $this->token('num', $m[2]),
            $text
        );
        $text = $this->replaceAccountPaths($text);

        return (string) preg_replace_callback(
            self::REMOTE_USER,
            fn (array $m): string => $m[1] . $this->token('remote-user', $m[2]),
            $text
        );
    }

    /** Everything that identifies a machine or a mailbox, in any text. */
    private function scrubIdentity(string $text): string
    {
        $text = (string) preg_replace_callback(
            self::EMAIL,
            fn (array $m): string => $this->token('email', strtolower($m[0])),
            $text
        );
        $text = (string) preg_replace_callback(
            self::EMAIL_ENCODED,
            fn (array $m): string => $this->token('email', strtolower(str_ireplace('%40', '@', $m[0]))),
            $text
        );
        $text = (string) preg_replace_callback(
            self::CLIENT_FIELD,
            // The last `:N` is a port only when what precedes it is an address
            // by itself: `2001:db8::1` has no port, `2001:db8::1:443` has one.
            fn (array $m): string => filter_var($m[2], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
                ? $m[1] . $this->ipv6Token($m[2]) . ':' . $m[3]
                : $m[0],
            $text
        );
        $text = (string) preg_replace_callback(
            self::IPV6_EMBEDDED,
            fn (array $m): string => $this->ipv6Token($m[0]),
            $text
        );
        $text = (string) preg_replace_callback(
            self::HYPHENATED_IPV4,
            fn (array $m): string => $this->token('ip', str_replace('-', '.', $m[1])),
            $text
        );
        $text = (string) preg_replace_callback(
            self::IPV4,
            fn (array $m): string => $this->token('ip', str_replace('\\', '', $m[0])),
            $text
        );
        $text = (string) preg_replace_callback(
            self::IPV6_FULL,
            fn (array $m): string => $this->ipv6Token($m[0]),
            $text
        );
        $text = (string) preg_replace_callback(
            self::IPV6_COMPRESSED,
            fn (array $m): string => $this->ipv6Token($m[0]),
            $text
        );
        $text = (string) preg_replace_callback(
            self::LONG_HEX,
            fn (array $m): string => $this->token('hex', strtolower($m[0])),
            $text
        );

        return $text;
    }

    private function replaceAccountPaths(string $text): string
    {
        return (string) preg_replace_callback(
            self::ACCOUNT_PATH,
            fn (array $m): string => $m[1] . $this->token('account', $m[2]),
            $text
        );
    }

    /**
     * The token of an IPv6 address, lowercased. The `::ffff:` form of an
     * IPv4 address shares that address's token, so a client that reaches
     * the server both ways is still one client.
     */
    private function ipv6Token(string $address): string
    {
        $address = strtolower($address);
        if (preg_match('/^(?:0{0,4}:){1,6}ffff:((?:\d{1,3}\.){3}\d{1,3})$/', $address, $m) === 1) {
            return $this->token('ip', $m[1]);
        }

        return $this->token('ip', $address);
    }

    /**
     * The stable token for one value of one kind — `ip-1`, `user-4` —
     * allocated on first sight. Public so a caller that knows a whole
     * column is a user id can tokenise it without the value having to
     * look like anything.
     */
    public function token(string $kind, string $value): string
    {
        if (isset($this->tokens[$kind][$value])) {
            return $this->tokens[$kind][$value];
        }

        $this->counters[$kind] = ($this->counters[$kind] ?? 0) + 1;

        return $this->tokens[$kind][$value] = $kind . '-' . $this->counters[$kind];
    }

    /**
     * How many distinct values of one kind were replaced — for the
     * extract's own README, which says what was done rather than asking
     * to be trusted.
     */
    public function count(string $kind): int
    {
        return $this->counters[$kind] ?? 0;
    }
}
