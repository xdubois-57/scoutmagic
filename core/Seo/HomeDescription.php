<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Seo;

use Core\Config\SettingService;
use Core\Config\UnitAddresses;

/**
 * The home page's description for search engines (#2191, decision D4).
 *
 * The unit writes it — « Description pour les moteurs de recherche », in
 * the settings, cut at a word before 160 characters — or, while
 * nobody has, a sentence built from what the site already says publicly:
 * the unit's name, its federation, and the locality of its premises when
 * their address ends with a postcode and a locality. Nothing private,
 * nothing guessed: a part that is not there is left out.
 *
 * Declared by the class that reads it, as Core\Config\UnitAddresses is, so
 * a test registers the real thing.
 */
final class HomeDescription
{
    public const SETTING = 'seo_home_description';

    public static function register(SettingService $settingService): void
    {
        $settingService->register(
            self::SETTING,
            '',
            'text',
            'Description pour les moteurs de recherche',
            'Facultatif : la phrase qu\'un moteur de recherche affiche sous le nom du site, 160 caractères '
                . 'au plus (au-delà, elle est coupée au dernier mot entier). Vide, le site en compose une avec le '
                . 'nom de l\'unité, sa fédération et la localité de ses locaux.',
            null,
            null,
            null,
            true,
            25
        );
    }

    public static function of(SettingService $settingService): string
    {
        // Cut, not refused: a validation_regex is also the field's HTML
        // `pattern`, and no pattern both PCRE and the browser read counts
        // characters the same way (#1520) — the cut is the one rule both
        // sides agree on, and the help text says it.
        $written = Excerpt::of(htmlspecialchars((string) ($settingService->get(self::SETTING) ?? '')));
        if ($written !== null) {
            return $written;
        }

        $name = trim((string) ($settingService->get('site_name') ?? ''));
        $sentence = ($name !== '' ? $name . ', unité' : 'Unité') . ' de la fédération Les Scouts';
        $locality = self::locality(
            UnitAddresses::premisesAddress($settingService) ?? UnitAddresses::postalAddress($settingService)
        );

        return $sentence . ($locality !== null ? ', à ' . $locality : '') . '.';
    }

    /**
     * The locality of a Belgian address — the words after a four-digit
     * postcode on its last such line (« 5000 Namur », « B-1348
     * Louvain-la-Neuve », « 1420 Braine-l’Alleud » with either apostrophe)
     * — or null when no line reads that way.
     */
    public static function locality(?string $address): ?string
    {
        if ($address === null) {
            return null;
        }
        $locality = null;
        foreach (preg_split('/\R/u', $address) ?: [] as $line) {
            if (preg_match('/^\s*(?:B-?\s*)?\d{4}\s+(\p{L}[\p{L}\p{M}\'’ .-]*\p{L})\s*$/u', $line, $m) === 1) {
                $locality = $m[1];
            }
        }

        return $locality;
    }
}
