<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Calendar\Service;

use Core\Service\TextNormalizerService;

/**
 * Takes a calendar's own name off the front of a title copied from another
 * site (#2264): « [Dauphins] Réunion » in the Dauphins' calendar becomes
 * « Réunion », since the feeds write that name themselves.
 *
 * Used by the ICS import and by the one-off cleanup of what was imported
 * before (ImportedTitleCleanup) — never on a title typed on this site.
 *
 * **Only a name this site knows to be that calendar's**: the section's name
 * or its Desk code, a supplementary calendar's name. Case, accents and
 * punctuation do not count (symbols do), unless two calendars' names would then read the
 * same. Anything else between brackets — « [Annulé] », another section, a
 * former name — is part of the title as far as this class can tell.
 */
final class ImportedTitleNormalizer
{
    /** @var array<int, array{names: list<string>, keys: list<string>}>|null */
    private ?array $known = null;

    public function __construct(private CalendarService $calendarService)
    {
    }

    /** The title without its calendar's name, or as given when nothing certain is there to take off. */
    public function normalize(int $calendarId, string $title): string
    {
        $known = $this->known()[$calendarId] ?? null;
        if ($known === null) {
            return $title;
        }

        $current = trim($title);
        while (($rest = $this->withoutPrefix($known, $current)) !== null) {
            $current = $rest;
        }

        return $current === trim($title) ? $title : $current;
    }

    /**
     * @param array{names: list<string>, keys: list<string>} $known
     * @return string|null null when no known name starts the title, or when
     *         nothing would be left of it
     */
    private function withoutPrefix(array $known, string $title): ?string
    {
        if (!str_starts_with($title, '[')) {
            return null;
        }

        // Every « ] » is tried, nearest first: a name may hold one itself,
        // and is then not cut at its own.
        $end = 0;
        while (($end = strpos($title, ']', $end + 1)) !== false) {
            $label = trim(substr($title, 1, $end - 1));
            $isWhole = substr_count($label, '[') === substr_count($label, ']');
            if (
                in_array($label, $known['names'], true)
                || ($isWhole && in_array($this->key($label), $known['keys'], true))
            ) {
                $rest = trim(substr($title, $end + 1));

                return $rest === '' ? null : $rest;
            }
        }

        return null;
    }

    /**
     * For each calendar, its names as written and the keys only it answers
     * to. Read once: an import checks thousands of titles.
     *
     * @return array<int, array{names: list<string>, keys: list<string>}>
     */
    private function known(): array
    {
        if ($this->known !== null) {
            return $this->known;
        }

        $names = $this->calendarService->ownNamesByCalendarId();
        $owners = [];
        foreach ($names as $calendarId => $own) {
            foreach ($own as $name) {
                $owners[$this->key($name)][$calendarId] = true;
            }
        }

        $known = [];
        foreach ($names as $calendarId => $own) {
            $keys = [];
            foreach ($own as $name) {
                $key = $this->key($name);
                if ($key !== '' && count($owners[$key]) === 1) {
                    $keys[] = $key;
                }
            }
            $known[$calendarId] = ['names' => $own, 'keys' => $keys];
        }

        return $this->known = $known;
    }

    /**
     * placeKey() rather than fold(): it keeps every script's letters. The
     * symbols it drops are put back — « Camp 🦊 » is not « Camp 🦁 ».
     */
    private function key(string $name): string
    {
        $symbols = (string) preg_replace('/[^\p{S}]+/u', '', $name);

        return trim(TextNormalizerService::placeKey($name) . ' ' . $symbols);
    }
}
