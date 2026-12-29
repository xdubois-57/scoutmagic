<?php

declare(strict_types=1);

namespace Tests\Core\View;

use Core\Http\Controller\HelpController;
use Core\View\MarkdownRenderer;
use PHPUnit\Framework\TestCase;

class MarkdownRendererTest extends TestCase
{
    public function testRendersHeadingsBoldInlineCodeAndParagraphs(): void
    {
        $html = MarkdownRenderer::toHtml("## Résumé\n\nCorrige `--skip-deployment-check` et **améliore** la détection.");

        $this->assertStringContainsString('<h6 class="fw-semibold mt-2 mb-1">Résumé</h6>', $html);
        $this->assertStringContainsString('<code>--skip-deployment-check</code>', $html);
        $this->assertStringContainsString('<strong>améliore</strong>', $html);
        $this->assertStringContainsString('<p>Corrige', $html);
    }

    public function testRendersBulletListsAndHorizontalRules(): void
    {
        $html = MarkdownRenderer::toHtml("- **Sécurité** : vérifié\n- **Tests** : vérifié\n\n---\n\n## Fin");

        $this->assertStringContainsString('<ul class="ps-3 mb-2"><li><strong>Sécurité</strong> : vérifié</li><li><strong>Tests</strong> : vérifié</li></ul>', $html);
        $this->assertStringContainsString('<hr>', $html);
        $this->assertStringContainsString('<h6 class="fw-semibold mt-2 mb-1">Fin</h6>', $html);
    }

    public function testRendersMarkdownLinksWithHttpsSchemeOnly(): void
    {
        $html = MarkdownRenderer::toHtml('Voir [la release](https://github.com/x/y/releases/tag/v1.0.0).');

        $this->assertStringContainsString('<a href="https://github.com/x/y/releases/tag/v1.0.0" target="_blank" rel="noopener">la release</a>', $html);
    }

    public function testDoesNotLinkifyANonHttpScheme(): void
    {
        $html = MarkdownRenderer::toHtml('Voir [ceci](javascript:alert(1)).');

        $this->assertStringNotContainsString('<a href="javascript:', $html);
    }

    /**
     * Every line is HTML-escaped before any Markdown markup is
     * reintroduced (Core\View\MarkdownRenderer's own docblock) — a plain
     * commit message containing raw HTML-looking text must never end up
     * unescaped in the output, regardless of who pushed the commit.
     */
    public function testEscapesRawHtmlInTheSource(): void
    {
        $html = MarkdownRenderer::toHtml('<script>alert(1)</script>');

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }

    public function testRendersAPlainCommitMessageAsOrdinaryParagraphs(): void
    {
        $html = MarkdownRenderer::toHtml("Corrige la pagination du Trombinoscope\n\nDétails de la correction.");

        $this->assertSame('<p>Corrige la pagination du Trombinoscope</p><p>Détails de la correction.</p>', $html);
    }

    public function testReturnsEmptyStringForEmptyInput(): void
    {
        $this->assertSame('', MarkdownRenderer::toHtml(''));
        $this->assertSame('', MarkdownRenderer::toHtml("   \n  "));
    }

    private const IMAGES = ['allow_asset_images' => true];

    /**
     * Issue #1540: the image rule ran first, then the link rule ran over
     * the <img> it had just written, so a link spelled in the alt text
     * closed the alt attribute and added `onmouseover=…` to the <img>.
     */
    public function testALinkSpelledAcrossAnImageAltTextCannotInjectAnAttribute(): void
    {
        $html = MarkdownRenderer::toHtml(
            '![x [y](/assets/z.png) foo](https://e/onmouseover=location=name//)',
            self::IMAGES
        );

        $this->assertSame(
            '<p><img src="/assets/z.png" alt="x [y" class="img-fluid rounded my-2"> foo](https://e/onmouseover=location=name//)</p>',
            $html
        );
        $this->assertOnlyAllowedMarkup($html);
    }

    public function testALinkInsideAltTextStaysText(): void
    {
        $html = MarkdownRenderer::toHtml('![voir [la doc](https://example.org/doc)](/assets/a.png)', self::IMAGES);

        $this->assertStringNotContainsString('alt="voir <a', $html);
        $this->assertOnlyAllowedMarkup($html);
        // Not an image at all (its target is not under /assets/ once the
        // alt text ends at the first `]`): the link rule reads it as a
        // plain link, as it always has, and no <img> is written.
        $this->assertSame(
            '<p>!<a href="https://example.org/doc" target="_blank" rel="noopener">voir [la doc</a>](/assets/a.png)</p>',
            $html
        );
    }

    public function testAnImageInsideALinkTextStillRendersInsideTheLink(): void
    {
        $html = MarkdownRenderer::toHtml('[![capture](/assets/help/x.png)](https://example.org/)', self::IMAGES);

        $this->assertSame(
            '<p><a href="https://example.org/" target="_blank" rel="noopener">'
                . '<img src="/assets/help/x.png" alt="capture" class="img-fluid rounded my-2"></a></p>',
            $html
        );
    }

    public function testBoldItalicAndCodeNeverRenderInsideAltText(): void
    {
        $html = MarkdownRenderer::toHtml('![**gras** *penché* `code`](/assets/a.png)', self::IMAGES);

        $this->assertSame(
            '<p><img src="/assets/a.png" alt="**gras** *penché* `code`" class="img-fluid rounded my-2"></p>',
            $html
        );
    }

    public function testBoldItalicAndCodeNeverRenderInsideAUrl(): void
    {
        $html = MarkdownRenderer::toHtml('[t](https://example.org/*a*/**b**/`c`) et ![i](/assets/*x*.png)', self::IMAGES);

        $this->assertStringContainsString('href="https://example.org/*a*/**b**/`c`"', $html);
        $this->assertStringContainsString('src="/assets/*x*.png"', $html);
        $this->assertOnlyAllowedMarkup($html);
    }

    public function testFormattingAroundAndInsideLinkTextStillRenders(): void
    {
        $this->assertSame(
            '<p><strong><a href="https://example.org" target="_blank" rel="noopener">un <em>lien</em></a></strong> et <code>x</code></p>',
            MarkdownRenderer::toHtml('**[un *lien*](https://example.org)** et `x`')
        );
    }

    public function testAQuoteOrAnEventHandlerInAUrlStaysInsideTheHref(): void
    {
        foreach (
            [
                '[t](https://example.org/a"onmouseover=alert(1)//)',
                '[t](https://example.org/?x=1&quot;onmouseover=alert(1))',
                "[t](https://example.org/a'onmouseover=alert(1))",
                '![a"onerror=alert(1)](/assets/a"onerror=alert(1).png)',
            ] as $source
        ) {
            $this->assertOnlyAllowedMarkup(MarkdownRenderer::toHtml($source, self::IMAGES), $source);
        }
    }

    public function testTheSourceCannotSpellAnInternalMarker(): void
    {
        $html = MarkdownRenderer::toHtml("![a](/assets/a.png) \x000\x00 [l](https://example.org) \x001\x00", self::IMAGES);

        $this->assertSame(1, substr_count($html, '<img'));
        $this->assertSame(1, substr_count($html, '<a '));
        $this->assertStringNotContainsString("\x00", $html);
    }

    /**
     * A DOM reading of hostile sources: whatever the Markdown, the output
     * parses into the renderer's own tags only, each with its own
     * attributes only, no attribute value carries markup, and every URL
     * keeps the scheme or path its rule allows.
     */
    public function testHostileSourcesOnlyEverProduceTheRenderersOwnMarkup(): void
    {
        $sources = [
            '![x [y](/assets/z.png) foo](https://e/onmouseover=location=name//)',
            '![[a](https://e/x) [b](https://e/y)](/assets/z.png)',
            '[a ![b [c](https://e/"x=y) d](/assets/e.png) f](https://e/g)',
            '![`[x](https://e/a)`](/assets/a.png) **![*b*](/assets/b.png)**',
            '[`a`](https://e/`b`onclick=1`) *[i](https://e/*j*)*',
            '<img src=x onerror=alert(1)> [x](javascript:alert(1)) ![y](https://e/y.png)',
            '**`*[a](https://e/**b**)*`** ![c**](/assets/**d.png) ![e](/assets/f.png)**',
        ];
        $options = HelpController::RENDER_OPTIONS;
        foreach ($sources as $source) {
            $this->assertOnlyAllowedMarkup(MarkdownRenderer::toHtml($source, $options), $source);
            $this->assertOnlyAllowedMarkup(MarkdownRenderer::toHtml('- ' . $source . "\n  > " . $source, $options), $source);

            // The same inside table cells (#2158): header, body, delimiter.
            $table = '| ' . $source . " | b |\n|:--|--:|\n| " . $source . ' | ' . $source . " |\n" . $source . ' |';
            $html = MarkdownRenderer::toHtml($table, MarkdownRenderer::RELEASE_NOTES_OPTIONS);
            $this->assertStringContainsString('<table', $html, $source);
            $this->assertOnlyAllowedMarkup($html, $source);
        }
    }

    /** Every shipped help topic, rendered as HelpController renders it. */
    public function testEveryHelpTopicOnlyProducesTheRenderersOwnMarkup(): void
    {
        $root = dirname(__DIR__, 3);
        $files = array_merge(
            glob($root . '/docs/help/*.md') ?: [],
            glob($root . '/modules/*/help/*.md') ?: []
        );
        $this->assertNotEmpty($files);

        foreach ($files as $file) {
            $body = \Core\Help\HelpFrontMatterParser::extractBody($file);
            $this->assertOnlyAllowedMarkup(MarkdownRenderer::toHtml($body, HelpController::RENDER_OPTIONS), $file);
        }
    }

    private function assertOnlyAllowedMarkup(string $html, string $context = ''): void
    {
        $allowed = [
            'p' => [], 'blockquote' => [], 'li' => [], 'hr' => [],
            'strong' => [], 'em' => [], 'code' => [],
            'ul' => ['class'], 'ol' => ['class'],
            'h1' => ['class'], 'h2' => ['class'], 'h3' => ['class'],
            'h4' => ['class'], 'h5' => ['class'], 'h6' => ['class'],
            'a' => ['href', 'target', 'rel'],
            'img' => ['src', 'alt', 'class'],
            'div' => ['class'], 'table' => ['class'], 'thead' => [], 'tbody' => [], 'tr' => [],
            'th' => ['scope', 'class'], 'td' => ['class'],
        ];

        $document = \Dom\HTMLDocument::createFromString(
            '<!doctype html><html><head></head><body>' . $html . '</body></html>',
            LIBXML_NOERROR,
            'UTF-8'
        );
        $body = $document->body;
        $this->assertNotNull($body);

        foreach ($body->querySelectorAll('*') as $element) {
            $tag = strtolower($element->tagName);
            $this->assertArrayHasKey($tag, $allowed, $context . ' — unexpected <' . $tag . '>');
            foreach ($element->attributes as $attribute) {
                $name = strtolower($attribute->name);
                $this->assertContains($name, $allowed[$tag], $context . ' — unexpected ' . $name . ' on <' . $tag . '>');
                $this->assertStringNotContainsString('<', $attribute->value, $context . ' — markup inside ' . $name);
                $this->assertStringNotContainsString('>', $attribute->value, $context . ' — markup inside ' . $name);
            }
            if ($tag === 'a') {
                $this->assertMatchesRegularExpression('#^https?://#i', $element->getAttribute('href') ?? '', $context);
                $this->assertSame('_blank', $element->getAttribute('target'), $context);
                $this->assertSame('noopener', $element->getAttribute('rel'), $context);
            }
            if ($tag === 'img') {
                $this->assertStringStartsWith('/assets/', $element->getAttribute('src') ?? '', $context);
                $this->assertSame('img-fluid rounded my-2', $element->getAttribute('class'), $context);
            }
        }
    }
}
