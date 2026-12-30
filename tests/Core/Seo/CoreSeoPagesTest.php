<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Seo;

use Core\Page\TextPageRepository;
use Core\Page\TextPageService;
use Core\Seo\CoreSeoPages;
use Core\Seo\SeoPage;
use Core\View\EditableContentRepository;
use Core\View\MenuBuilder;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * The core's pages offered to search engines (#2191): the home page, and
 * each active text page a visitor reads without signing in — never one of
 * a members' or chiefs' section, never a deactivated one.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class CoreSeoPagesTest extends TestCase
{
    public function testTheHomePageAndThePublicTextPages(): void
    {
        $pdo = DatabaseTestHelper::createTestDatabase();
        $pages = new TextPageRepository($pdo);
        $contents = new EditableContentRepository($pdo);
        $service = new TextPageService($pages, $contents);

        $public = $service->create('ASBL', 'Notre ASBL', MenuBuilder::MENU_NOTRE_UNITE, null);
        $members = $service->create('Infos', 'Infos aux parents', MenuBuilder::MENU_ESPACE_ANIMES, 'unite');
        $chiefs = $service->create('Réunions', 'Réunions de staff', MenuBuilder::MENU_ESPACE_CHEFS, 'ma_section');
        $off = $service->create('Ancien', 'Ancienne page', MenuBuilder::MENU_NOTRE_UNITE, null);
        $service->setActive($off->id, false);
        $this->assertSame('public', $public->roleMin());
        $this->assertNotSame('public', $members->roleMin());
        $this->assertNotSame('public', $chiefs->roleMin());

        $offered = (new CoreSeoPages($pages, $contents))->seoPages();

        $this->assertSame(
            ['/', $public->path()],
            array_map(static fn (SeoPage $page): string => $page->path, $offered)
        );
        $this->assertNull($offered[0]->lastModified, 'the home page has no single date');
        $this->assertSame(
            $contents->findByKey($public->contentKey())['modified_at'] ?? null,
            $offered[1]->lastModified?->format('Y-m-d H:i:s'),
            'a text page is dated by its text'
        );
    }
}
