<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Seo;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\Page\TextPageRepository;
use Core\Page\TextPageService;
use Core\Seo\CoreSeoPages;
use Core\Seo\HomeDescription;
use Core\Seo\SeoPage;
use Core\View\EditableContentRepository;
use Core\View\MenuBuilder;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * The core's pages offered to search engines (#2191): the home page, and
 * each active text page a visitor reads without signing in — never one of
 * a members' or chiefs' section, never a deactivated one. Each described
 * (lot C), and each answering about itself exactly as the list does.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class CoreSeoPagesTest extends TestCase
{
    private TextPageRepository $pages;
    private EditableContentRepository $contents;
    private TextPageService $service;
    private SettingService $settings;

    protected function setUp(): void
    {
        $pdo = DatabaseTestHelper::createTestDatabase();
        $this->pages = new TextPageRepository($pdo);
        $this->contents = new EditableContentRepository($pdo);
        $this->service = new TextPageService($this->pages, $this->contents);
        $this->settings = new SettingService(new SettingRepository($pdo));
        $this->settings->register('site_name', '', 'text', 'Nom de l\'unité', '');
        HomeDescription::register($this->settings);
    }

    private function provider(): CoreSeoPages
    {
        return new CoreSeoPages($this->pages, $this->contents, $this->settings);
    }

    public function testTheHomePageAndThePublicTextPages(): void
    {
        $public = $this->service->create('ASBL', 'Notre ASBL', MenuBuilder::MENU_NOTRE_UNITE, null);
        $members = $this->service->create('Infos', 'Infos aux parents', MenuBuilder::MENU_ESPACE_ANIMES, 'unite');
        $chiefs = $this->service->create('Réunions', 'Réunions de staff', MenuBuilder::MENU_ESPACE_CHEFS, 'ma_section');
        $off = $this->service->create('Ancien', 'Ancienne page', MenuBuilder::MENU_NOTRE_UNITE, null);
        $this->service->setActive($off->id, false);
        $this->assertSame('public', $public->roleMin());
        $this->assertNotSame('public', $members->roleMin());
        $this->assertNotSame('public', $chiefs->roleMin());

        $offered = $this->provider()->seoPages();

        $this->assertSame(
            ['/', $public->path()],
            array_map(static fn (SeoPage $page): string => $page->path, $offered)
        );
        $this->assertNull($offered[0]->lastModified, 'the home page has no single date');
        $this->assertSame(
            $this->contents->findByKey($public->contentKey())['modified_at'] ?? null,
            $offered[1]->lastModified?->format('Y-m-d H:i:s'),
            'a text page is dated by its text'
        );
        foreach ([$members, $chiefs, $off] as $hidden) {
            $this->assertNull($this->provider()->seoPage($hidden->path()), $hidden->path());
        }
        foreach (['/pages/inconnue', '/pages', '/contact', '/pages/' . $public->slug . '/x'] as $path) {
            $this->assertNull($this->provider()->seoPage($path), $path);
        }
    }

    public function testEachPageIsDescribedAndAnswersAboutItselfAsTheListDoes(): void
    {
        $this->settings->set('site_name', 'Unité Saint-Exemple');
        $page = $this->service->create('ASBL', 'Notre ASBL', MenuBuilder::MENU_NOTRE_UNITE, null);
        $this->contents->upsert(
            $page->contentKey(),
            'html',
            '<h2>Notre ASBL</h2><p>Elle gère les locaux &amp; le matériel.</p>',
            null,
            1
        );
        $empty = $this->service->create('Vide', 'Page vide', MenuBuilder::MENU_NOTRE_UNITE, null);

        $offered = $this->provider()->seoPages();

        $this->assertSame('Unité Saint-Exemple, unité de la fédération Les Scouts.', $offered[0]->description);
        $this->assertSame('Notre ASBL Elle gère les locaux & le matériel.', $offered[1]->description);
        $this->assertSame($empty->path(), $offered[2]->path);
        $this->assertNull($offered[2]->description, 'no text, no description');
        foreach ($offered as $listed) {
            $this->assertEquals($listed, $this->provider()->seoPage($listed->path), $listed->path);
        }
    }
}
