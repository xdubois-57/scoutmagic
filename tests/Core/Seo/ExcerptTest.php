<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Seo;

use Core\Seo\Excerpt;
use PHPUnit\Framework\TestCase;

/** The start of a page's text, as its description (#2191, D5). */
final class ExcerptTest extends TestCase
{
    public function testTheTextWithoutItsMarkup(): void
    {
        $this->assertSame(
            'Bienvenue Une unité & ses sections.',
            Excerpt::of("<h2>Bienvenue</h2>\n<p>Une <em>unité</em> &amp; ses\n  sections.</p>")
        );
        $this->assertSame('Texte', Excerpt::of('<p>Texte</p><script>alert(1)</script><style>p{}</style>'));
    }

    public function testNoTextNoDescription(): void
    {
        foreach ([null, '', '   ', '<p></p>', '<p>&nbsp;</p>', '<img src="x.png" alt="">'] as $html) {
            $this->assertNull(Excerpt::of($html), var_export($html, true));
        }
    }

    public function testALongTextIsCutAtAWordWithinTheLimit(): void
    {
        $text = str_repeat('Les éclaireurs campent, ', 20);

        $excerpt = Excerpt::of('<p>' . $text . '</p>');

        $this->assertNotNull($excerpt);
        $this->assertLessThanOrEqual(Excerpt::MAX_LENGTH, mb_strlen($excerpt));
        $kept = mb_substr($excerpt, 0, -1);
        $this->assertStringEndsWith('…', $excerpt);
        $this->assertStringStartsWith($kept, $text);
        $this->assertMatchesRegularExpression('/\p{L}$/u', $kept, 'no dangling comma or space');
        $this->assertContains(mb_substr($text, mb_strlen($kept), 1), [' ', ','], 'cut between two words');
    }

    public function testAWordLongerThanHalfTheLimitIsCutInside(): void
    {
        $excerpt = Excerpt::of(str_repeat('a', 300), 20);

        $this->assertSame(str_repeat('a', 19) . '…', $excerpt);
    }

    public function testAShortTextIsKeptWhole(): void
    {
        $exact = str_repeat('é', Excerpt::MAX_LENGTH);

        $this->assertSame($exact, Excerpt::of($exact), 'characters, not bytes');
    }
}
