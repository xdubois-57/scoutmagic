<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Ai;

/**
 * A booking's exchange with the renter as the text the summary reads
 * (#1836): oldest first, the addresses and phone numbers masked, never an
 * attachment, and cut to {@see MAX_CHARACTERS} **keeping the most recent**
 * — the end of a long exchange is what the manager picking it up needs.
 */
final class ThreadTranscript
{
    public const MAX_CHARACTERS = 8000;

    /** The summary is offered from this many messages on. */
    public const MIN_MESSAGES = 4;

    /**
     * @param list<array{direction: string, at: \DateTimeImmutable, text: string}> $messages in any order
     * @param list<string> $names the renter's known name and organisation, never sent
     */
    public static function of(array $messages, array $names = []): string
    {
        usort($messages, static fn(array $a, array $b): int => $a['at'] <=> $b['at']);

        $lines = [];
        foreach ($messages as $message) {
            $masked = PersonalDataMask::names(PersonalDataMask::mask($message['text']), $names);
            $text = trim((string) preg_replace('/\s+/u', ' ', $masked));
            if ($text === '') {
                continue;
            }
            $lines[] = ($message['direction'] === 'sent' ? 'Gestionnaire' : 'Locataire')
                . ' (' . $message['at']->format('d/m/Y') . ') : ' . $text;
        }

        return self::lastCharacters(implode("\n\n", $lines));
    }

    /** The end of $text, at most $max characters long ({@see MAX_CHARACTERS} by default). */
    public static function lastCharacters(string $text, int $max = self::MAX_CHARACTERS): string
    {
        return mb_strlen($text) > $max ? mb_substr($text, -$max) : $text;
    }
}
