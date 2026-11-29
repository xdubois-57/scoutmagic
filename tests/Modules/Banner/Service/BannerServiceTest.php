<?php

declare(strict_types=1);

namespace Tests\Modules\Banner\Service;

use Core\View\EditableContentRepository;
use Core\View\EditableContentService;
use Modules\Banner\Repository\BannerRepository;
use Modules\Banner\Service\BannerException;
use Modules\Banner\Service\BannerService;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Banner\BannerTestHelper;

#[\PHPUnit\Framework\Attributes\Group('database')]
class BannerServiceTest extends TestCase
{
    private \PDO $pdo;
    private BannerService $service;

    protected function setUp(): void
    {
        $this->pdo = new \PDO('sqlite::memory:');
        BannerTestHelper::createTables($this->pdo);
        $this->pdo->exec("CREATE TABLE editable_contents (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            content_key TEXT NOT NULL UNIQUE,
            content_type TEXT NOT NULL,
            content_value TEXT,
            module_id TEXT,
            text_page_id INTEGER NULL,
            modified_at TEXT,
            modified_by INTEGER
        )");

        $editableContentService = new EditableContentService(new EditableContentRepository($this->pdo));
        $this->service = new BannerService(new BannerRepository($this->pdo), $editableContentService);
    }

    private function setContent(int $bannerId, string $html): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO editable_contents (content_key, content_type, content_value) VALUES (?, ?, ?)');
        $stmt->execute(['banner_content_' . $bannerId, 'rich_text', $html]);
    }

    public function testGetRandomBannerHtmlReturnsNullWhenNoBanners(): void
    {
        $this->assertNull($this->service->getRandomBannerHtml('public'));
    }

    public function testGetRandomBannerHtmlReturnsNullWhenAllInactive(): void
    {
        $banner = $this->service->create();
        $this->setContent($banner->id, '<p>Hello</p>');
        $this->service->setActive($banner->id, false);

        $this->assertNull($this->service->getRandomBannerHtml('public'));
    }

    public function testGetRandomBannerHtmlReturnsContentOfAnActiveBanner(): void
    {
        $banner = $this->service->create();
        $this->setContent($banner->id, '<p>Hello</p>');

        $this->assertSame('<p>Hello</p>', $this->service->getRandomBannerHtml('public'));
    }

    public function testGetRandomBannerHtmlOnlyEverPicksActiveBanners(): void
    {
        $active = $this->service->create();
        $this->setContent($active->id, '<p>Active</p>');
        $inactive = $this->service->create();
        $this->setContent($inactive->id, '<p>Inactive</p>');
        $this->service->setActive($inactive->id, false);

        for ($i = 0; $i < 20; $i++) {
            $this->assertSame('<p>Active</p>', $this->service->getRandomBannerHtml('public'));
        }
    }

    public function testGetRandomBannerHtmlNewBannerDefaultsToPublicVisibility(): void
    {
        $banner = $this->service->create();
        $this->setContent($banner->id, '<p>Hello</p>');

        $this->assertSame('<p>Hello</p>', $this->service->getRandomBannerHtml('public'));
    }

    public function testGetRandomBannerHtmlHidesChiefOnlyBannerFromPublicVisitor(): void
    {
        $banner = $this->service->create();
        $this->setContent($banner->id, '<p>Réservé chefs</p>');
        $this->service->setRoleMin($banner->id, 'chief');

        $this->assertNull($this->service->getRandomBannerHtml('public'));
        $this->assertNull($this->service->getRandomBannerHtml('identified'));
    }

    public function testGetRandomBannerHtmlShowsChiefOnlyBannerToAChief(): void
    {
        $banner = $this->service->create();
        $this->setContent($banner->id, '<p>Réservé chefs</p>');
        $this->service->setRoleMin($banner->id, 'chief');

        $this->assertSame('<p>Réservé chefs</p>', $this->service->getRandomBannerHtml('chief'));
        $this->assertSame('<p>Réservé chefs</p>', $this->service->getRandomBannerHtml('admin'));
    }

    public function testGetRandomBannerHtmlOnlyEverPicksVisibleBanners(): void
    {
        $public = $this->service->create();
        $this->setContent($public->id, '<p>Public</p>');
        $chiefOnly = $this->service->create();
        $this->setContent($chiefOnly->id, '<p>Chefs</p>');
        $this->service->setRoleMin($chiefOnly->id, 'chief');

        for ($i = 0; $i < 20; $i++) {
            $this->assertSame('<p>Public</p>', $this->service->getRandomBannerHtml('identified'));
        }
    }

    /**
     * A banner just created is active and empty until somebody writes it
     * (issue #1485). The draw used to be made among the active ones and
     * only THEN found the chosen one empty, so with an unwritten banner
     * among three written ones the home page showed nothing on one visit in
     * four. The draw is now among the banners that have something to show.
     */
    public function testAnUnwrittenBannerAmongWrittenOnesNeverHidesTheBanner(): void
    {
        $written = [];
        foreach (['Un', 'Deux', 'Trois'] as $label) {
            $banner = $this->service->create();
            $this->setContent($banner->id, '<p>' . $label . '</p>');
            $written[] = '<p>' . $label . '</p>';
        }
        // « Ajouter », then given up on without writing a word.
        $this->service->create();

        $seen = [];
        for ($i = 0; $i < 400; $i++) {
            $html = $this->service->getRandomBannerHtml('public');
            $this->assertNotNull($html, 'a written banner is always rendered (draw ' . $i . ')');
            $this->assertContains($html, $written);
            $seen[$html] = true;
        }
        $this->assertCount(3, $seen, 'every written banner still comes up');
    }

    public function testABannerWhoseContentWasEmptiedIsNotDrawnEither(): void
    {
        $written = $this->service->create();
        $this->setContent($written->id, '<p>Rédigée</p>');
        $emptied = $this->service->create();
        $this->setContent($emptied->id, '');

        for ($i = 0; $i < 50; $i++) {
            $this->assertSame('<p>Rédigée</p>', $this->service->getRandomBannerHtml('public'));
        }
    }

    /**
     * The editor saves an empty line as `<p><br></p>`, and a cleared text
     * can leave exactly that: not an empty string, but nothing to show
     * either (review of issue #1485). Such a banner is no more drawn than
     * an unwritten one — while one made of an image alone, which has no
     * text, is content.
     *
     * @dataProvider markupWithNothingToShow
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('markupWithNothingToShow')]
    public function testAVisuallyEmptyBannerIsNotDrawn(string $markup): void
    {
        $written = $this->service->create();
        $this->setContent($written->id, '<p>Rédigée</p>');
        $blank = $this->service->create();
        $this->setContent($blank->id, $markup);

        for ($i = 0; $i < 100; $i++) {
            $this->assertSame('<p>Rédigée</p>', $this->service->getRandomBannerHtml('public'));
        }
    }

    /** @return array<string, array{string}> */
    public static function markupWithNothingToShow(): array
    {
        return [
            'an empty line' => ['<p><br></p>'],
            'a lone line break' => ['<br>'],
            'spaces in a paragraph' => ['<p>   </p>'],
            'a non-breaking space' => ['<p>&nbsp;</p>'],
            'several empty paragraphs' => ["<p><br></p>\n<p></p>"],
        ];
    }

    public function testABannerMadeOfAnImageAloneIsStillDrawn(): void
    {
        $markup = '<p><img src="/files/12" alt="Camp d\'été"></p>';
        $image = $this->service->create();
        $this->setContent($image->id, $markup);

        $this->assertSame($markup, $this->service->getRandomBannerHtml('public'));
    }

    public function testNothingIsShownWhenNoBannerHasAnyContent(): void
    {
        $this->service->create();
        $emptied = $this->service->create();
        $this->setContent($emptied->id, '');

        $this->assertNull($this->service->getRandomBannerHtml('public'));
    }

    /** The two rules together: a written banner the visitor may not see does not stand in for the one they may. */
    public function testTheDrawIsAmongTheBannersTheVisitorMaySeeAndThatHaveContent(): void
    {
        $visibleWritten = $this->service->create();
        $this->setContent($visibleWritten->id, '<p>Pour tous</p>');
        $visibleEmpty = $this->service->create();
        $chiefWritten = $this->service->create();
        $this->setContent($chiefWritten->id, '<p>Chefs</p>');
        $this->service->setRoleMin($chiefWritten->id, 'chief');
        unset($visibleEmpty);

        for ($i = 0; $i < 50; $i++) {
            $this->assertSame('<p>Pour tous</p>', $this->service->getRandomBannerHtml('identified'));
        }
    }

    public function testSetRoleMinRejectsUnknownBanner(): void
    {
        $this->expectException(BannerException::class);
        $this->service->setRoleMin(999, 'chief');
    }

    public function testSetRoleMinRejectsInvalidValue(): void
    {
        $banner = $this->service->create();

        $this->expectException(BannerException::class);
        $this->service->setRoleMin($banner->id, 'superadmin');
    }

    public function testGetAllForConfigIncludesContentAndActiveState(): void
    {
        $banner = $this->service->create();
        $this->setContent($banner->id, '<p>Text</p>');

        $items = $this->service->getAllForConfig();

        $this->assertCount(1, $items);
        $this->assertSame($banner->id, $items[0]['id']);
        $this->assertTrue($items[0]['is_active']);
        $this->assertSame('public', $items[0]['role_min']);
        $this->assertSame('<p>Text</p>', $items[0]['content']);
    }

    public function testGetAllForConfigDefaultsContentToEmptyStringForNewBanner(): void
    {
        $this->service->create();

        $items = $this->service->getAllForConfig();

        $this->assertSame('', $items[0]['content']);
    }

    public function testSetActiveRejectsUnknownBanner(): void
    {
        $this->expectException(BannerException::class);
        $this->service->setActive(999, true);
    }

    public function testDeleteRejectsUnknownBanner(): void
    {
        $this->expectException(BannerException::class);
        $this->service->delete(999);
    }

    public function testDeleteRemovesBothTheBannerAndItsContent(): void
    {
        $banner = $this->service->create();
        $this->setContent($banner->id, '<p>Bye</p>');

        $this->service->delete($banner->id);

        $this->assertSame([], $this->service->getAllForConfig());
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM editable_contents WHERE content_key = ?');
        $stmt->execute(['banner_content_' . $banner->id]);
        $this->assertSame(0, (int) $stmt->fetchColumn());
    }

    public function testReorderDelegatesToRepository(): void
    {
        $first = $this->service->create();
        $second = $this->service->create();

        $this->service->reorder([$second->id, $first->id]);

        $items = $this->service->getAllForConfig();
        $this->assertSame($second->id, $items[0]['id']);
        $this->assertSame($first->id, $items[1]['id']);
    }
}
