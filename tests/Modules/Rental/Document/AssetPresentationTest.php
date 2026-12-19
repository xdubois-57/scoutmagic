<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental\Document;

use Modules\Rental\Document\AssetPresentation;
use PHPUnit\Framework\TestCase;

/**
 * The one list of an asset's public-page texts (issue #1891), read by the
 * public template and by the managed space's « Informations » page.
 */
final class AssetPresentationTest extends TestCase
{
    /** The keys the public page has always read: nothing to migrate. */
    public function testTheKeysAreTheOnesThePublicPageHasAlwaysRead(): void
    {
        $this->assertSame('rental_asset_7_intro', AssetPresentation::key(7, 'intro'));
        $this->assertSame('rental_asset_7_practical', AssetPresentation::key(7, 'practical'));
        $this->assertSame('rental_asset_7_included', AssetPresentation::key(7, 'included'));
    }

    /** A field outside the list has no key: the conditions are not one of them. */
    public function testAnUnknownFieldHasNoKey(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        AssetPresentation::key(7, 'conditions');
    }

    /** The public template gets key, label and default for each field, in page order. */
    public function testBlocksCarryKeyLabelAndDefaultInPageOrder(): void
    {
        $blocks = AssetPresentation::blocksFor(3);

        $this->assertSame(['intro', 'practical', 'included'], array_keys($blocks));
        $this->assertSame('rental_asset_3_practical', $blocks['practical']['key']);
        $this->assertSame('Ce qui est inclus', $blocks['included']['label']);
        $this->assertSame(AssetPresentation::FIELDS['intro']['default'], $blocks['intro']['default']);
    }

    /**
     * The public template no longer spells a key or a default out: they
     * come from this list, so the two screens cannot drift apart.
     */
    public function testThePublicTemplateReadsTheBlocksFromTheList(): void
    {
        $template = (string) file_get_contents(
            dirname(__DIR__, 4) . '/modules/rental/views/public/show.html.twig'
        );

        foreach (array_keys(AssetPresentation::FIELDS) as $field) {
            $this->assertStringContainsString(
                'editable(presentation.' . $field . '.key, presentation.' . $field . '.default)',
                $template
            );
        }
        foreach (AssetPresentation::FIELDS as $definition) {
            $this->assertStringNotContainsString(strip_tags($definition['default']), $template);
        }
    }
}
