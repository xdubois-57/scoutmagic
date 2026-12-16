<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\InboundMail\Client;

use Modules\InboundMail\Mailbox\MailboxCredentials;

/** Shared masking at the protocol boundary and before a diagnostic is journaled. */
final class MailboxResponseRedactor
{
    private const EMAIL_PATTERN = <<<'REGEX'
/(?:"(?:[^"\\\r\n]|\\.)*"|[^\s<>"()\[\],;:]+)@(?:\[[^\]\r\n]+\]|[^\s<>"()\[\],;:]+)/u
REGEX;

    /**
     * Below this length a secret is masked only as a whole word: a four-
     * letter identifier would otherwise mask every word that contains it.
     */
    private const SHORT_SECRET_LENGTH = 8;

    public static function maskKnownSecrets(
        string $text,
        #[\SensitiveParameter] MailboxCredentials $credentials
    ): string {
        return self::maskOverlappingIdentifiers($text, self::knownSecrets($credentials));
    }

    public static function redact(string $text, MailboxCredentials $credentials): string
    {
        $text = self::withoutControls($text);
        // Compare credentials in the same normal form as the response.
        $secrets = array_values(array_filter(
            array_unique(array_map(self::withoutControls(...), self::knownSecrets($credentials))),
            static fn(string $secret): bool => $secret !== ''
        ));
        usort($secrets, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        $text = self::maskOverlappingIdentifiers($text, $secrets);
        return mb_substr($text, 0, 300);
    }

    /** @param list<string> $secrets */
    private static function maskOverlappingIdentifiers(string $text, array $secrets): string
    {
        $ranges = [];
        $matches = [];
        foreach ($secrets as $secret) {
            if ($secret === '') {
                continue;
            }
            // Case-insensitive (#1542): a server echoing « Login FAILED for
            // JEAN.DUPONT » must not slip the identifier past a mask that
            // knew it as jean.dupont. ASCII folding keeps byte offsets
            // exact, which the ranges below depend on.
            $length = strlen($secret);
            $offset = 0;
            while (($start = stripos($text, $secret, $offset)) !== false) {
                $matches[] = [$start, $start + $length, $length >= self::SHORT_SECRET_LENGTH];
                $offset = $start + 1;
            }
        }
        // A short secret is masked as a word only: « scout » must not punch
        // holes in « scoutmagic » and every other word of the diagnostic.
        // Matches that overlap or touch are judged as one group, so an
        // identifier and a password echoed run together stay hidden: a group
        // holding a long secret is always masked, a group of short ones when
        // it stands as a word.
        foreach (self::groups($matches) as [$start, $end, $long]) {
            if ($long || (!self::isWordCharacterBefore($text, $start) && !self::isWordCharacterAt($text, $end))) {
                $ranges[] = [$start, $end];
            }
        }
        // Raw protocol text can contain invalid UTF-8. Byte matching preserves
        // offsets and still hides whole addresses before credential replacement.
        $unicode = mb_check_encoding($text, 'UTF-8') ? 'u' : '';
        $emailPattern = $unicode === '' ? substr(self::EMAIL_PATTERN, 0, -1) : self::EMAIL_PATTERN;
        preg_match_all($emailPattern, $text, $emails, PREG_OFFSET_CAPTURE);
        foreach ($emails[0] as [$email, $start]) {
            $ranges[] = [$start, $start + strlen($email)];
        }
        // Locate command payloads in that same original text: a credential
        // matching part of LOGIN must not prevent its payload from being hidden.
        $gap = '(?:(?![\r\n])[\p{Cc}\p{Cf}])*';
        $verbs = '(?:' . implode(
            '|',
            array_map(
                static fn(string $verb): string => implode($gap, str_split($verb)),
                ['LOGIN', 'AUTHENTICATE']
            )
        ) . ')';
        $commands = [
            // Uppercase commands are hidden even when echoed inside prose.
            '/\b' . $verbs . '\b[ \t]+([^\r\n]+)/' . $unicode,
            // Lower/mixed-case commands need a response position, not "Your login".
            '/^(?:[ \t]*-[ \t]+)?(?:[A-Z]*[0-9]+[ \t]+)?(?:NO|BAD|BYE)(?:[ \t]+\[[^\]\r\n]*\])?[ \t]+'
                . '(?:[A-Z]*[0-9]+[ \t]+)?' . $verbs . '\b[ \t]+([^\r\n]+)/im' . $unicode,
        ];
        foreach ($commands as $pattern) {
            preg_match_all($pattern, $text, $payloads, PREG_OFFSET_CAPTURE);
            foreach ($payloads[1] as [$payload, $start]) {
                $ranges[] = [$start, $start + strlen($payload)];
            }
        }
        $merged = self::merge($ranges);
        $masked = '';
        $offset = 0;
        foreach ($merged as [$start, $end]) {
            // Masking must not join protocol records or move later message
            // content into the first response line retained by diagnostics.
            $lineBreaks = preg_replace('/[^\r\n]/', '', substr($text, $start, $end - $start)) ?? '';
            $masked .= substr($text, $offset, $start - $offset) . '[masqué]' . $lineBreaks;
            $offset = $end;
        }

        return $masked . substr($text, $offset);
    }

    /** @return list<string> */
    private static function knownSecrets(MailboxCredentials $credentials): array
    {
        $secrets = [];
        foreach ([$credentials->username, $credentials->password,
            "\0" . $credentials->username . "\0" . $credentials->password,
            $credentials->username . "\0" . $credentials->username . "\0" . $credentials->password] as $secret) {
            if ($secret !== '') {
                $secrets[] = $secret;
                // A protocol read may end before an echoed multiline credential does.
                foreach (preg_split('/\r\n|\r|\n/', $secret) ?: [] as $part) {
                    if ($part !== '') {
                        $secrets[] = $part;
                    }
                }
                $secrets[] = addcslashes($secret, '\\"');
                $secrets[] = base64_encode($secret);
                // Echoed inside a URL — an OAuth or webmail error page.
                $secrets[] = rawurlencode($secret);
                $secrets[] = urlencode($secret);
            }
        }
        usort($secrets, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));

        return array_values(array_unique($secrets));
    }

    /**
     * @param list<array{int, int}> $ranges
     * @return list<array{int, int}>
     */
    private static function merge(array $ranges): array
    {
        usort($ranges, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        $merged = [];
        foreach ($ranges as [$start, $end]) {
            $last = count($merged) - 1;
            if ($last >= 0 && $start <= $merged[$last][1]) {
                $merged[$last][1] = max($merged[$last][1], $end);
            } else {
                $merged[] = [$start, $end];
            }
        }

        return $merged;
    }

    /**
     * @param list<array{int, int, bool}> $matches
     * @return list<array{int, int, bool}>
     */
    private static function groups(array $matches): array
    {
        usort($matches, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        $groups = [];
        foreach ($matches as [$start, $end, $long]) {
            $last = count($groups) - 1;
            if ($last >= 0 && $start <= $groups[$last][1]) {
                $groups[$last][1] = max($groups[$last][1], $end);
                $groups[$last][2] = $groups[$last][2] || $long;
            } else {
                $groups[] = [$start, $end, $long];
            }
        }

        return $groups;
    }

    /** Whether the character ending just before byte $offset is a letter, digit or `_`. */
    private static function isWordCharacterBefore(string $text, int $offset): bool
    {
        $lead = $offset - 1;
        // Walk back over UTF-8 continuation bytes to the character's first byte.
        while ($lead >= 0 && $lead > $offset - 4 && (ord($text[$lead]) & 0xC0) === 0x80) {
            $lead--;
        }

        return $lead >= 0 && self::isWordCharacter(substr($text, $lead, $offset - $lead));
    }

    /** Whether the character starting at byte $offset is a letter, digit or `_`. */
    private static function isWordCharacterAt(string $text, int $offset): bool
    {
        if ($offset >= strlen($text)) {
            return false;
        }
        $byte = ord($text[$offset]);
        $length = match (true) {
            $byte >= 0xF0 => 4,
            $byte >= 0xE0 => 3,
            $byte >= 0xC0 => 2,
            default => 1,
        };

        return self::isWordCharacter(substr($text, $offset, $length));
    }

    /**
     * Judged by code point, not byte: « s3cr3t » between guillemets is a
     * word of its own, « scoutéclaireur » is not. A byte that is not valid
     * UTF-8 counts as a boundary, so a damaged response masks more, not less.
     */
    private static function isWordCharacter(string $character): bool
    {
        if ($character === '_') {
            return true;
        }

        return preg_match('/^[\p{L}\p{N}\p{M}]$/u', $character) === 1;
    }

    private static function withoutControls(string $text): string
    {
        return preg_replace('/[\p{Cc}\p{Cf}]/u', '', mb_scrub($text, 'UTF-8')) ?? '';
    }
}
