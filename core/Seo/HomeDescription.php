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
 * The unit writes it — « Description pour les moteurs de recherche », 160
 * characters at most, next to the unit's name in the settings — or, while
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

    /** One line, 160 characters at most, counted as characters and not bytes. */
    private const PATTERN = '(*UTF)^.{0,160}$';

    public static function register(SettingService $settingService): void
    {
        $settingService->register(
            self::SETTING,
            '',
            'text',
            'Description pour les moteurs de recherche',
            'Facultatif, 160 caractères au plus : la phrase qu\'un moteur de recherche affiche sous le nom '
                . 'du site. Vide, le site en compose une avec le nom de l\'unité, sa fédération et la '
                . 'localité de ses locaux.',
            null,
            self::PATTERN,
            null,
            true,
            25
        );
    }

    public static function of(SettingService $settingService): string
    {
        $written = trim((string) ($settingService->get(self::SETTING) ?? ''));
        if ($written !== '') {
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
