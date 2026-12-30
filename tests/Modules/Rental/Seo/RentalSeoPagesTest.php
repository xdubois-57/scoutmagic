<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental\Seo;

use Core\Security\EncryptionService;
use Core\Seo\SeoPage;
use Core\View\EditableContentRepository;
use Core\View\EditableContentService;
use Modules\Rental\Document\AssetPresentation;
use Modules\Rental\Repository\RentalAssetRepository;
use Modules\Rental\Seo\RentalSeoPages;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Rental\RentalTestHelper;

/**
 * The rentals offered to search engines (#2191): what the public site
 * shows, nothing else, each described by the start of its presentation.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class RentalSeoPagesTest extends TestCase
{
    private RentalAssetRepository $assets;
    private EditableContentService $contents;
    private RentalSeoPages $provider;

    protected function setUp(): void
    {
        $pdo = DatabaseTestHelper::createTestDatabase();
        RentalTestHelper::createTables($pdo);
        $this->assets = new RentalAssetRepository(
            $pdo,
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );
        $this->contents = new EditableContentService(new EditableContentRepository($pdo));
        $this->provider = new RentalSeoPages($this->assets, $this->contents);
    }

    private function create(string $slug, bool $isPublic): int
    {
        return $this->assets->create('Local', 'Local ' . $slug, $slug, 60, 1, '17:00', '11:00', null, $isPublic);
    }

    public function testTheListAndEveryAssetThePublicSiteShows(): void
    {
        $this->create('chalet-des-bois', true);
        $this->create('reserve-interne', false);
        $this->assets->setArchived($this->create('ancien-local', true), true);

        $paths = array_map(static fn (SeoPage $page): string => $page->path, $this->provider->seoPages());

        $this->assertSame(['/locations', '/locations/chalet-des-bois'], $paths);
        $this->assertNull($this->provider->seoPage('/locations/reserve-interne'));
        $this->assertNull($this->provider->seoPage('/locations/ancien-local'));
        $this->assertNull($this->provider->seoPage('/locations/inconnu'));
        $this->assertNull($this->provider->seoPage('/locations/chalet-des-bois/demande'));
    }

    public function testAnAssetIsDescribedByItsPresentationAndTheSameWayEverywhere(): void
    {
        $id = $this->create('chalet-des-bois', true);
        $this->create('grange', true);
        $this->contents->set(
            AssetPresentation::key($id, 'intro'),
            '<p>Un chalet <strong>en bois</strong> au milieu des sapins.</p>',
            'html',
            1
        );

        $listed = $this->provider->seoPages();

        $this->assertSame('Un chalet en bois au milieu des sapins.', $listed[1]->description);
        $this->assertNull($listed[2]->description, 'the placeholder of an empty presentation describes nothing');
        foreach ($listed as $page) {
            $this->assertEquals($page, $this->provider->seoPage($page->path), $page->path);
        }
    }
}
