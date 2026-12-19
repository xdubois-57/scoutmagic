<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Document;

use Core\View\EditableContentService;

/**
 * The three rich-text blocks of an asset's public page (§22): its
 * presentation, the free text of its practical information, and what the
 * rental includes.
 *
 * **One list, read by both of the screens that show them** (issue #1891):
 * the public page `/locations/{slug}` renders them through `editable()`,
 * and the « Informations » page of the managed space edits them. Before
 * that page existed the keys and the placeholder texts were written out in
 * the public template alone, and a second copy in the management screen
 * would have drifted from it the first time somebody reworded a default —
 * the manager would then have been editing text the public page no longer
 * showed.
 *
 * **Same storage as ever.** The keys are the `rental_asset_{id}_*` entries
 * of the generic editable-content store the public page has always read, so
 * a text written in the site's configuration mode and one written from the
 * managed space are the same row, and nothing is migrated. The defaults are
 * what `editable()` prints when no row exists, so the form opens on exactly
 * what a visitor sees today.
 *
 * **The client never names a key.** The managed space posts one field per
 * entry of {@see FIELDS} and the controller builds each key from the id of
 * the asset it resolved itself: a body naming another asset's key, or
 * another field, has nowhere to go.
 *
 * Static and taking the store as an argument, like {@see AssetConditions}:
 * there is no state to hold.
 */
final class AssetPresentation
{
    /**
     * Field → [label shown in the managed space, default shown while no
     * text was written]. Order is the order of the public page.
     *
     * @var array<string, array{label: string, default: string}>
     */
    public const FIELDS = [
        'intro' => [
            'label' => 'Présentation du bien',
            'default' => '<p>Présentez ce bien en quelques lignes.</p>',
        ],
        'practical' => [
            'label' => 'Informations pratiques',
            'default' => '<p>Décrivez ici l\'équipement, l\'accès, le parking…</p>',
        ],
        'included' => [
            'label' => 'Ce qui est inclus',
            'default' => '<p>Précisez ce qui est inclus et ce qui ne l\'est pas.</p>',
        ],
    ];

    /** Content type of the three entries, the one `editable()` uses by default. */
    public const CONTENT_TYPE = 'rich_text';

    /** Content key of $field for asset $assetId. */
    public static function key(int $assetId, string $field): string
    {
        if (!isset(self::FIELDS[$field])) {
            throw new \InvalidArgumentException('Unknown presentation field: ' . $field);
        }

        return 'rental_asset_' . $assetId . '_' . $field;
    }

    /**
     * Key and default of every field for $assetId, for the public template
     * to hand to `editable()`.
     *
     * @return array<string, array{key: string, label: string, default: string}>
     */
    public static function blocksFor(int $assetId): array
    {
        $blocks = [];
        foreach (self::FIELDS as $field => $definition) {
            $blocks[$field] = [
                'key' => self::key($assetId, $field),
                'label' => $definition['label'],
                'default' => $definition['default'],
            ];
        }

        return $blocks;
    }

    /**
     * The text a visitor sees for $field today: the stored row, or the
     * default while there is none — exactly what `editable()` prints.
     *
     * An entry stored EMPTY stays empty, as it does on the public page: a
     * manager who cleared « Ce qui est inclus » removed the text on
     * purpose, and the form must not put the placeholder back.
     */
    public static function textFor(EditableContentService $store, int $assetId, string $field): string
    {
        $default = self::FIELDS[$field]['default'] ?? '';

        return (string) ($store->get(self::key($assetId, $field), $default) ?? $default);
    }
}
