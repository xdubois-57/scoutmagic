<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Journal;

/**
 * Free text on its way into the journal, with what must not be kept taken
 * out (SECURITY.md §11).
 *
 * The journal is readable by every `admin`, kept for two years and copied
 * into the support package, and a good part of what is written there is
 * text nobody in this application wrote: an exception's message, a
 * driver's error, a provider's answer. Such text quotes whatever it was
 * handed — the address a mail relay refused, the value a unique index
 * rejected, the URL a request went to with its token in the query string,
 * the API key a provider echoes back « sk-…abcd » — and SECURITY.md's rule
 * has no exception for « it was in the error message ».
 *
 * JournalService applies this to every description and to every context
 * value under a free-text key (isFreeTextKey()), so a call site does not
 * have to remember it: the sink is where the check holds for the call
 * sites written later. What stays readable is what diagnoses the problem —
 * the exception class, SQLSTATE and driver codes, an HTTP status, a
 * provider's error code, a host name, the NAMES of query parameters.
 *
 * Never throws, and byte-oriented on purpose: a driver or a relay answers
 * in whatever encoding it likes, and `preg_replace()` with `/u` returns
 * null on a subject that is not UTF-8. The text is made valid UTF-8 first
 * (the destination is JSON), every pattern below works on bytes, and a
 * pattern that still fails (a backtracking limit) yields MARKER rather
 * than the unredacted text.
 */
final class JournalTextRedaction
{
    /**
     * Default bound of a context value, in characters: the longest bound a
     * call site had already chosen (SchedulerRunner::ERROR_MAX).
     */
    public const MAX_LENGTH = 2000;

    /** What replaces a text that could not be redacted at all. */
    public const MARKER = '[texte masqué]';

    /**
     * Context keys whose value is free text: `error`, `reason`, `detail`,
     * `message`, `cause`, `exception`, `body`, `output`, and any key
     * ending in one of them after an underscore (`rollback_error`,
     * `error_detail`, `refusal_reason`, `response_body`). `message_id`,
     * `error_code` or `error_class` do not end in one of them, and stay as
     * they are.
     */
    private const FREE_TEXT_KEY = '/(?:^|_)(?:errors?|reasons?|details?|messages?|causes?|exceptions?|'
        . 'failures?|body|output|stderr)$/';

    /**
     * An e-mail address. The bytes \x80-\xFF belong to every class so an
     * internationalised address is replaced whole — still without `/u`
     * (the same pattern as Core\Mail\MailErrorRedaction).
     */
    private const EMAIL = '/[\w.+\x80-\xFF-]+@[\w\x80-\xFF-]+(?:\.[\w\x80-\xFF-]+)+/';

    /**
     * An absolute URL, up to the first character that cannot be in one —
     * also as a JSON string escapes it, `https:\/\/host\/path`, which is
     * how a provider's error body quotes the URL it was called on.
     */
    private const URL = '~\b[a-z][a-z0-9+.\-]*:(?://|\\\\/\\\\/)[^\s"\'<>`]+~i';

    /**
     * `?name=value` / `&name=value`: the name is kept, the value is not.
     * The value runs to the next `&`, not to a `;`: whether `;` separates
     * parameters is the server's choice, so `?key=abc;def` loses all of
     * `abc;def` rather than keep a part of the value readable.
     */
    private const QUERY_VALUE = '/([?&;][A-Za-z0-9_.\-\[\]%]{1,64}=)[^&#\s"\'<>`]+/';

    /** An HTTP authorisation scheme followed by its credential. */
    private const AUTHORIZATION = '/\b(Bearer|Basic|Token|Digest)\s+[A-Za-z0-9._~+\/=\-]{8,}/i';

    /**
     * The name of a secret, with what separates it from its value, as in
     * `name=value`, `name: value` or `"name": "value"`. The name may follow
     * an underscore (`DB_PASSWORD=`, `MAILGUN_API_KEY=`) — which `\b` would
     * refuse — but not a letter or a digit (`mypassword=`).
     */
    private const SECRET_NAME = '(["\']?(?<![A-Za-z0-9])'
        . '(?:api[_\-]?key|apikey|x-api-key|access[_\-]?token|refresh[_\-]?token|'
        . 'id[_\-]?token|auth[_\-]?token|token|secret|client[_\-]?secret|password|passwd|pwd|passphrase|'
        . 'signature|private[_\-]?key|credentials?)["\']?\s*[:=]\s*)';

    /**
     * A named secret whose value is quoted: the whole quoted value goes,
     * spaces, commas and escaped quotes included, up to its closing quote
     * (or to the end of a text cut inside it). The name is kept.
     */
    private const NAMED_SECRET_QUOTED = '/' . self::SECRET_NAME . '(["\'])(?:(?!\2)[^\\\\]|\\\\.)*(?:\2|\\\\?$)/is';

    /**
     * A named secret whose value is not quoted, up to the first character
     * that ends a bare value. `using password: YES` is MySQL saying whether
     * a password was sent, not the password, and stays.
     */
    private const NAMED_SECRET_BARE = '/' . self::SECRET_NAME . '(?!["\'])(?!(?:YES|NO)\b)[^\s"\'&,;}]+/i';

    /** Key formats with a recognisable prefix: OpenAI/Anthropic `sk-`, Stripe, Google, GitHub, Slack, JWT. */
    private const PREFIXED_SECRET = '/\b(?:(?:sk|pk|rk)[\-_][A-Za-z0-9_\-*]{8,}'
        . '|(?:sk|pk|rk)_(?:live|test)_[A-Za-z0-9*]{8,}'
        . '|AIza[A-Za-z0-9_\-]{20,}'
        . '|gh[pousr]_[A-Za-z0-9]{20,}|github_pat_[A-Za-z0-9_]{20,}'
        . '|xox[abposr]-[A-Za-z0-9\-]{10,}'
        . '|eyJ[A-Za-z0-9_\-]{8,}\.[A-Za-z0-9_\-]{8,}(?:\.[A-Za-z0-9_\-]*)?)/';

    /** A long hexadecimal run: a hash, a key, a session or a capability token. */
    private const LONG_HEX = '/(?<![A-Za-z0-9])[0-9a-fA-F]{32,}(?![A-Za-z0-9])/';

    /**
     * A long run of letters, digits and base64 punctuation. Judged by
     * maskRun() before anything is replaced, so `storage_location_folder_
     * attach_failed`, a class name or a path stay readable.
     */
    private const LONG_RUN = '~(?<![A-Za-z0-9+/=_\-])[A-Za-z0-9+/_\-]{24,}={0,2}(?![A-Za-z0-9+/=_\-])~';

    /**
     * The value a MySQL/MariaDB error quotes back: `Duplicate entry
     * 'jean.dupont' for key …`, `Incorrect integer value: 'Dupont' for
     * column …`. The column, the key and the code stay; the value goes.
     */
    private const SQL_QUOTED_VALUE = '/(Duplicate entry |value:? |for value )\'(?:[^\'\\\\]|\\\\.)*\'/i';

    /**
     * Whether a context value under $key is free text, to be redacted.
     */
    public static function isFreeTextKey(string|int $key): bool
    {
        return is_string($key) && preg_match(self::FREE_TEXT_KEY, strtolower($key)) === 1;
    }

    /**
     * $text with addresses, credentials, tokens and query values masked,
     * made valid UTF-8 and at most $maxLength characters long.
     */
    public static function redact(string $text, int $maxLength = self::MAX_LENGTH): string
    {
        try {
            $redacted = self::mask(mb_scrub($text, 'UTF-8'));
        } catch (\Throwable) {
            return self::MARKER;
        }

        if ($redacted === null) {
            return self::MARKER;
        }

        $redacted = mb_scrub($redacted, 'UTF-8');
        if ($maxLength > 0 && mb_strlen($redacted, 'UTF-8') > $maxLength) {
            return mb_substr($redacted, 0, max(1, $maxLength - 1), 'UTF-8') . '…';
        }

        return $redacted;
    }

    /**
     * Every free-text value of a journal context redacted, at any depth:
     * a value under a free-text key, and every string nested beneath one.
     *
     * @param array<mixed> $context
     * @return array<mixed>
     */
    public static function redactContext(array $context, bool $underFreeTextKey = false): array
    {
        $redacted = [];
        foreach ($context as $key => $value) {
            $freeText = $underFreeTextKey || self::isFreeTextKey($key);
            if (is_string($value) && $freeText) {
                $value = self::redact($value);
            } elseif (is_array($value)) {
                $value = self::redactContext($value, $freeText);
            } elseif ($value instanceof \Throwable && $freeText) {
                // An exception handed over whole would be encoded as `{}`
                // by json_encode(); its class and its redacted message are
                // what the line was meant to carry.
                $value = $value::class . ': ' . self::redact($value->getMessage());
            } elseif (is_object($value) && $freeText) {
                // Any other object is encoded by json_encode() from its
                // public properties or its jsonSerialize(): whatever text
                // that yields is free text like the rest.
                $value = self::redactObject($value);
            }

            // Beneath a free-text key the keys are free text too: a map
            // keyed by address would otherwise keep the address in clear.
            // The context's own, developer-chosen keys are left alone.
            if ($underFreeTextKey && is_string($key)) {
                $key = self::redact($key);
                for ($n = 2, $base = $key; array_key_exists($key, $redacted); $n++) {
                    $key = $base . ' (' . $n . ')';
                }
            }
            $redacted[$key] = $value;
        }

        return $redacted;
    }

    /**
     * An object under a free-text key, as json_encode() would see it, with
     * every string in it redacted; MARKER when it cannot be encoded at all
     * (a jsonSerialize() that throws, a recursion).
     */
    private static function redactObject(object $value): mixed
    {
        try {
            $encoded = json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
            $plain = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return self::MARKER;
        }

        if (is_string($plain)) {
            return self::redact($plain);
        }

        return is_array($plain) ? self::redactContext($plain, true) : $plain;
    }

    /**
     * The substitutions, in an order that matters: URLs before addresses
     * (`https://user:pass@host` is not an address), named secrets before
     * the generic runs (so the name survives), and the generic runs last.
     * Null when a pattern failed.
     */
    private static function mask(string $text): ?string
    {
        $text = preg_replace_callback(self::URL, static fn(array $m): string => self::maskUrl($m[0]), $text);
        if ($text === null) {
            return null;
        }

        $steps = [
            [self::EMAIL, '[adresse]'],
            [self::QUERY_VALUE, '$1…'],
            [self::AUTHORIZATION, '$1 [secret]'],
            [self::NAMED_SECRET_QUOTED, '$1$2[secret]$2'],
            [self::NAMED_SECRET_BARE, '$1[secret]'],
            [self::PREFIXED_SECRET, '[secret]'],
            [self::SQL_QUOTED_VALUE, '$1\'[valeur]\''],
            [self::LONG_HEX, '[secret]'],
        ];
        foreach ($steps as [$pattern, $replacement]) {
            $text = preg_replace($pattern, $replacement, $text);
            if ($text === null) {
                return null;
            }
        }

        return preg_replace_callback(
            self::LONG_RUN,
            static fn(array $m): string => self::maskRun($m[0]),
            $text
        );
    }

    /**
     * A URL kept to what locates the service: scheme, host, port and the
     * path segments that do not look like a token. Credentials in the
     * authority are dropped, query values masked, the fragment dropped.
     */
    private static function maskUrl(string $url): string
    {
        // A URL inside a JSON string has its slashes escaped: it is masked
        // as the URL it stands for, and escaped again so the JSON stays
        // valid.
        if (preg_match('~^[^:]*:\\\\/~', $url) === 1) {
            return str_replace('/', '\\/', self::maskUrl(str_replace('\\/', '/', $url)));
        }

        // Trailing punctuation belongs to the sentence, not to the URL.
        $trail = '';
        if (preg_match('/[.,;:!?)\]]+$/', $url, $m) === 1) {
            $trail = $m[0];
            $url = substr($url, 0, -strlen($trail));
        }

        if (preg_match('~^([a-z][a-z0-9+.\-]*://)([^/?#]*)([^?#]*)(\?[^#]*)?~i', $url, $parts) !== 1) {
            return '[url]' . $trail;
        }

        $authority = $parts[2];
        $at = strrpos($authority, '@');
        if ($at !== false) {
            $authority = '[identifiants]@' . substr($authority, $at + 1);
        }

        $segments = explode('/', $parts[3]);
        foreach ($segments as $i => $segment) {
            if (self::looksLikeTokenSegment($segment)) {
                $segments[$i] = '…';
            }
        }

        $query = $parts[4] ?? '';
        if ($query !== '') {
            $query = (string) preg_replace(self::QUERY_VALUE, '$1…', $query);
        }

        return $parts[1] . $authority . implode('/', $segments) . $query . $trail;
    }

    /**
     * A path segment that is an identifier rather than a word: sixteen
     * characters or more mixing letters and digits (a UUID, a token, a
     * signed id), or an e-mail address.
     */
    private static function looksLikeTokenSegment(string $segment): bool
    {
        if (str_contains($segment, '@') || str_contains(strtolower($segment), '%40')) {
            return true;
        }

        return strlen($segment) >= 16
            && preg_match('/[0-9]/', $segment) === 1
            && preg_match('/[A-Za-z]/', $segment) === 1;
    }

    /**
     * A long run with its random parts masked. A run holding a `/` is a
     * path as often as it is base64: padded or with a `+`, it is base64
     * and goes whole; otherwise each piece between the slashes is judged
     * on its own, so `/var/www/scoutmagic` stays and a token inside a
     * path does not.
     */
    private static function maskRun(string $run): string
    {
        if (str_contains($run, '+') || str_ends_with($run, '=')) {
            return preg_match('/[0-9]/', $run) === 1 && preg_match('/[A-Za-z]/', $run) === 1 ? '[secret]' : $run;
        }

        $pieces = explode('/', $run);
        foreach ($pieces as $i => $piece) {
            if (strlen($piece) >= 24 && self::looksRandom($piece)) {
                $pieces[$i] = '[secret]';
            }
        }

        return implode('/', $pieces);
    }

    /**
     * Whether a run of letters and digits reads as random rather than as
     * words: it mixes upper case, lower case and digits.
     * `storage_location_folder_attach_failed`, `ReceiptMatchingService` or
     * `backup_20261206_full` are not.
     */
    private static function looksRandom(string $run): bool
    {
        return preg_match('/[A-Z]/', $run) === 1
            && preg_match('/[a-z]/', $run) === 1
            && preg_match('/[0-9]/', $run) === 1;
    }
}
