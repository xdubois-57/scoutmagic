<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\View;

use PHPUnit\Framework\TestCase;
use Tests\TestTwig;

/**
 * What base.html.twig says to search engines about the page (#2191, lot
 * C): exactly what the global `seo_meta` (Core\Seo\SeoMeta) answers, and
 * nothing when it answers null or is not there.
 */
final class BaseTemplateSeoMetaTest extends TestCase
{
    /** @param array{canonical: string, description: ?string}|null $answer */
    private static function render(?array $answer): string
    {
        $twig = TestTwig::create();
        $twig->addGlobal('seo_meta', new class ($answer) {
            /** @param array{canonical: string, description: ?string}|null $answer */
            public function __construct(private readonly ?array $answer)
            {
            }

            /** @return array{canonical: string, description: ?string}|null */
            public function current(): ?array
            {
                return $this->answer;
            }
        });

        return $twig->render('base.html.twig');
    }

    public function testAnOfferedPageHasItsCanonicalAndItsDescription(): void
    {
        $html = self::render([
            'canonical' => 'https://unite.example/pages/asbl',
            'description' => 'Locaux "neufs" & <matériel>',
        ]);

        $this->assertSame(1, substr_count($html, '<link rel="canonical"'));
        $this->assertStringContainsString('<link rel="canonical" href="https://unite.example/pages/asbl">', $html);
        $this->assertStringContainsString(
            '<meta name="description" content="Locaux &quot;neufs&quot; &amp; &lt;matériel&gt;">',
            $html,
            'escaped as an attribute'
        );
    }

    public function testAPageWithoutDescriptionKeepsItsCanonicalOnly(): void
    {
        $html = self::render(['canonical' => 'https://unite.example/news/3', 'description' => null]);

        $this->assertStringContainsString('<link rel="canonical" href="https://unite.example/news/3">', $html);
        $this->assertStringNotContainsString('<meta name="description"', $html);
    }

    public function testAPageNoEntryOffersSaysNothing(): void
    {
        foreach ([self::render(null), TestTwig::create()->render('base.html.twig')] as $html) {
            $this->assertStringNotContainsString('rel="canonical"', $html);
            $this->assertStringNotContainsString('<meta name="description"', $html);
        }
    }
}
