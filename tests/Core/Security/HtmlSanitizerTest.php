<?php

declare(strict_types=1);

namespace Tests\Core\Security;

use Core\Security\HtmlSanitizer;
use PHPUnit\Framework\TestCase;

class HtmlSanitizerTest extends TestCase
{
    private HtmlSanitizer $sanitizer;

    protected function setUp(): void
    {
        $this->sanitizer = new HtmlSanitizer();
    }

    public function testTrackingLinkSurvivesHtml5Parsing(): void
    {
        $html = $this->sanitizer->sanitize('<p><a href="{{ lien_suivi }}">Suivre</a></p>');
        $this->assertStringContainsString('href="{{ lien_suivi }}"', $html);
    }

    public function testAllowedTagsPassThrough(): void
    {
        $html = '<p>Hello <strong>world</strong></p>';
        $result = $this->sanitizer->sanitize($html);
        $this->assertStringContainsString('<p>', $result);
        $this->assertStringContainsString('<strong>', $result);
    }

    public function testAnchorTagWithAllowedAttributes(): void
    {
        $html = '<a href="https://example.com" title="Example">Link</a>';
        $result = $this->sanitizer->sanitize($html);
        $this->assertStringContainsString('href="https://example.com"', $result);
        $this->assertStringContainsString('title="Example"', $result);
    }

    public function testUlOlLiAllowed(): void
    {
        $html = '<ul><li>Item 1</li><li>Item 2</li></ul>';
        $result = $this->sanitizer->sanitize($html);
        $this->assertStringContainsString('<ul>', $result);
        $this->assertStringContainsString('<li>', $result);
    }

    public function testScriptTagRemoved(): void
    {
        $html = '<p>Text</p><script>alert(1)</script>';
        $result = $this->sanitizer->sanitize($html);
        $this->assertStringNotContainsString('<script>', $result);
        $this->assertStringNotContainsString('alert(1)', $result);
    }

    public function testStyleTagRemoved(): void
    {
        $html = '<style>.foo{color:red}</style><p>Text</p>';
        $result = $this->sanitizer->sanitize($html);
        $this->assertStringNotContainsString('<style>', $result);
        $this->assertStringNotContainsString('.foo', $result);
    }

    public function testIframeTagRemoved(): void
    {
        $html = '<iframe src="evil.com"></iframe><p>Text</p>';
        $result = $this->sanitizer->sanitize($html);
        $this->assertStringNotContainsString('<iframe>', $result);
    }

    public function testFormTagRemoved(): void
    {
        $html = '<form action="/steal"><input></form><p>Text</p>';
        $result = $this->sanitizer->sanitize($html);
        $this->assertStringNotContainsString('<form>', $result);
    }

    public function testEventHandlersStripped(): void
    {
        $html = '<p onclick="alert(1)" onerror="alert(2)">Text</p>';
        $result = $this->sanitizer->sanitize($html);
        $this->assertStringNotContainsString('onclick', $result);
        $this->assertStringNotContainsString('onerror', $result);
        $this->assertStringContainsString('Text', $result);
    }

    public function testJavascriptUriRemovedFromHref(): void
    {
        $html = '<a href="javascript:alert(1)">Click</a>';
        $result = $this->sanitizer->sanitize($html);
        $this->assertStringNotContainsString('javascript:', $result);
        $this->assertStringContainsString('Click', $result);
    }

    public function testDataUriRemovedFromHref(): void
    {
        $html = '<a href="data:text/html,<script>alert(1)</script>">Click</a>';
        $result = $this->sanitizer->sanitize($html);
        $this->assertStringNotContainsString('data:', $result);
    }

    public function testVbscriptUriRemovedFromHref(): void
    {
        // The old blocklist only caught javascript:/data:; vbscript: survived.
        $result = $this->sanitizer->sanitize('<a href="vbscript:msgbox(1)">Click</a>');
        $this->assertStringNotContainsString('vbscript:', $result);
        $this->assertStringContainsString('Click', $result);
    }

    public function testTabSplitSchemeInHrefIsRemoved(): void
    {
        $result = $this->sanitizer->sanitize("<a href=\"java\tscript:alert(1)\">Click</a>");
        $this->assertStringNotContainsString('script:', $result);
    }

    public function testImageWithASafeSrcIsKept(): void
    {
        $result = $this->sanitizer->sanitize('<p><img src="/files/42" alt="reçu"></p>');
        $this->assertStringContainsString('<img', $result);
        $this->assertStringContainsString('src="/files/42"', $result);
        $this->assertStringContainsString('alt="reçu"', $result);
    }

    public function testImageWithADangerousSrcIsDropped(): void
    {
        $result = $this->sanitizer->sanitize('<p>before<img src="javascript:alert(1)" alt="x">after</p>');
        $this->assertStringNotContainsString('<img', $result);
        $this->assertStringNotContainsString('javascript:', $result);
        $this->assertStringContainsString('before', $result);
        $this->assertStringContainsString('after', $result);
    }

    public function testImageStripsEventHandlerAttributes(): void
    {
        $result = $this->sanitizer->sanitize('<img src="/files/7" onerror="alert(1)">');
        $this->assertStringNotContainsString('onerror', $result);
        $this->assertStringContainsString('src="/files/7"', $result);
    }

    public function testProcessingInstructionIsRemoved(): void
    {
        $result = $this->sanitizer->sanitize('<p>hello</p><?php echo "x"; ?>');
        $this->assertStringNotContainsString('<?php', $result);
        $this->assertStringNotContainsString('echo', $result);
        $this->assertStringContainsString('hello', $result);
    }

    public function testTargetBlankGetsRelNoopener(): void
    {
        $html = '<a href="https://example.com" target="_blank">Link</a>';
        $result = $this->sanitizer->sanitize($html);
        $this->assertStringContainsString('rel="noopener noreferrer"', $result);
    }

    /** Issue #1937: a named target hands the opened page the tab it came from. */
    public function testANamedTargetAndTheAuthorsRelAreRemoved(): void
    {
        $result = $this->sanitizer->sanitize('<a href="https://example.com" target="suite" rel="opener">Link</a>');

        $this->assertSame('<a href="https://example.com">Link</a>', trim($result));
    }

    public function testAnInternalLinkKeepsNeitherTargetNorRel(): void
    {
        $result = $this->sanitizer->sanitize('<a href="/actualites" target="_top" rel="opener">Link</a>');

        $this->assertSame('<a href="/actualites">Link</a>', trim($result));
    }

    public function testDeeplyNestedDisallowedTagsRemoved(): void
    {
        $html = '<p><strong><em><script>alert(1)</script></em></strong></p>';
        $result = $this->sanitizer->sanitize($html);
        $this->assertStringNotContainsString('<script>', $result);
        $this->assertStringNotContainsString('alert(1)', $result);
    }

    public function testEmptyInputReturnsEmpty(): void
    {
        $this->assertSame('', $this->sanitizer->sanitize(''));
        $this->assertSame('', $this->sanitizer->sanitize('   '));
    }

    public function testContentOutsideAllowedTagsIsPreserved(): void
    {
        $html = '<div>Hello <span>world</span></div>';
        $result = $this->sanitizer->sanitize($html);
        // div and span are not in allowed list, but text content should remain
        $this->assertStringContainsString('Hello', $result);
        $this->assertStringContainsString('world', $result);
        $this->assertStringNotContainsString('<div>', $result);
        $this->assertStringNotContainsString('<span>', $result);
    }

    public function testDisallowedAttributesOnAllowedTags(): void
    {
        $html = '<p class="foo" style="color:red" id="bar">Text</p>';
        $result = $this->sanitizer->sanitize($html);
        $this->assertStringNotContainsString('class=', $result);
        $this->assertStringNotContainsString('style=', $result);
        $this->assertStringNotContainsString('id=', $result);
        $this->assertStringContainsString('Text', $result);
    }

    public function testHeadingTagsAllowed(): void
    {
        $html = '<h2>Title</h2><h3>Subtitle</h3><h4>Sub-subtitle</h4>';
        $result = $this->sanitizer->sanitize($html);
        $this->assertStringContainsString('<h2>', $result);
        $this->assertStringContainsString('<h3>', $result);
        $this->assertStringContainsString('<h4>', $result);
    }

    public function testBlockquoteAllowed(): void
    {
        $html = '<blockquote>A quote</blockquote>';
        $result = $this->sanitizer->sanitize($html);
        $this->assertStringContainsString('<blockquote>', $result);
    }

    /**
     * A control character before or inside a disallowed scheme used to hide
     * it from the scheme check — the value read as relative — while the
     * serialised attribute came out without it, as a working `javascript:`
     * link. Any control character other than tab/CR/LF now refuses the URL.
     */
    public function testAControlCharacterCannotHideADisallowedScheme(): void
    {
        foreach (["\x01javascript:alert(1)", "java\x01script:alert(1)", " \x1Fjavascript:alert(1)", "\x7Fjavascript:alert(1)"] as $href) {
            $result = $this->sanitizer->sanitize('<a href="' . $href . '">x</a>');
            $this->assertStringNotContainsStringIgnoringCase('javascript', $result, bin2hex($href));
            $this->assertStringNotContainsString('href=', $result, bin2hex($href));
        }

        $image = $this->sanitizer->sanitize('<p><img src="' . "\x01javascript:alert(1)" . '">x</p>');
        $this->assertStringNotContainsString('<img', $image);
    }

    public function testALinkWithoutControlCharactersIsUntouched(): void
    {
        $this->assertSame(
            '<a href="https://lesscouts.be/unite?x=1#ancre">x</a>',
            $this->sanitizer->sanitize('<a href="https://lesscouts.be/unite?x=1#ancre">x</a>')
        );
    }

    /**
     * A comment placed directly inside an element the sanitizer unwraps
     * used to be hoisted into the parent untouched (issue #1540, point 5):
     * replaceWithChildren() only looked at the element children it moved,
     * while walkNode() keeps text nodes alone.
     */
    public function testACommentDirectlyInsideAnUnwrappedElementIsRemoved(): void
    {
        $this->assertSame('', $this->sanitizer->sanitize('<div><!-- x --></div>'));
        $this->assertSame('', $this->sanitizer->sanitize('<div><section><!-- y --></section></div>'));
        $this->assertSame('ab', $this->sanitizer->sanitize('<span>a<!-- x -->b</span>'));
    }

    public function testAProcessingInstructionInsideAnUnwrappedElementIsRemoved(): void
    {
        $result = $this->sanitizer->sanitize('<div><?php echo 1 ?>texte</div>');

        $this->assertSame('texte', $result);
    }

    /**
     * Issue #1756: the AI is asked for its purposes and retention as
     * tables, and every cell used to be unwrapped into its text —
     * « FinalitéDonnéesBase légale » on one line.
     */
    public function testATableKeepsItsRowsHeadersAndCells(): void
    {
        $html = '<table><caption>Finalités</caption><thead><tr><th scope="col">Finalité</th>'
            . '<th scope="col">Données</th></tr></thead><tbody><tr><td>Inscription</td>'
            . '<td><strong>Nom</strong>, <a href="https://exemple.be">prénom</a></td></tr></tbody>'
            . '<tfoot><tr><td colspan="2">Fin</td></tr></tfoot></table>';

        $this->assertSame($html, $this->sanitizer->sanitize($html));
    }

    /** `scope` is an enumerated attribute: its case does not matter. */
    public function testAHeaderScopeIsKeptWhateverItsCase(): void
    {
        $this->assertSame(
            '<table><tbody><tr><th scope="col">x</th></tr></tbody></table>',
            $this->sanitizer->sanitize('<table><tr><th scope=" COL ">x</th></tr></table>')
        );
    }

    public function testATableIsStableAcrossASecondPass(): void
    {
        // Sanitised when the draft is stored, and again when it is
        // published (EditableContentService::set()): the second pass must
        // not change what the superadmin read.
        $once = $this->sanitizer->sanitize(
            '<table><tr><th>A</th><td rowspan="2">B</td></tr><tr><td>C</td></tr></table>'
        );

        $this->assertStringContainsString('<tbody>', $once);
        $this->assertSame($once, $this->sanitizer->sanitize($once));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function tableAttributesThatGo(): iterable
    {
        yield 'a style' => ['<table style="width:9999px"><tr><td>x</td></tr></table>', 'style'];
        yield 'a class' => ['<table class="table"><tr><td>x</td></tr></table>', 'class'];
        yield 'a border' => ['<table border="1"><tr><td>x</td></tr></table>', 'border'];
        yield 'a background image' => [
            '<table><tr><td background="https://traceur.exemple/bg.png">x</td></tr></table>',
            'traceur',
        ];
        yield 'an event handler' => ['<table><tr><td onclick="alert(1)">x</td></tr></table>', 'onclick'];
        yield 'a huge span' => ['<table><tr><td colspan="9999">x</td></tr></table>', 'colspan'];
        yield 'a span past the ceiling' => ['<table><tr><td rowspan="51">x</td></tr></table>', 'rowspan'];
        yield 'a zero span' => ['<table><tr><td colspan="0">x</td></tr></table>', 'colspan'];
        // `$` would accept it before a final newline; the editor would not,
        // and the cell would lose its span on reopening.
        yield 'a span with a trailing newline' => ["<table><tr><td colspan=\"2\n\">x</td></tr></table>", 'colspan'];
        yield 'a span that is not a number' => ['<table><tr><td colspan="2x">x</td></tr></table>', 'colspan'];
        yield 'an unknown scope' => ['<table><tr><th scope="javascript:alert(1)">x</th></tr></table>', 'scope'];
        yield 'a scope on a data cell' => ['<table><tr><td scope="col">x</td></tr></table>', 'scope'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('tableAttributesThatGo')]
    public function testATableAttributeOutsideTheAllowlistGoes(string $html, string $absent): void
    {
        $result = $this->sanitizer->sanitize($html);

        $this->assertStringContainsString('<td', str_replace('<th', '<td', $result));
        $this->assertStringNotContainsString($absent, $result);
    }

    public function testAScriptInACellIsRemovedWithItsContent(): void
    {
        $result = $this->sanitizer->sanitize(
            '<table><tr><td>Nom<script>alert(1)</script><img src="x" onerror="alert(2)"></td></tr></table>'
        );

        $this->assertStringContainsString('<td>Nom', $result);
        $this->assertStringNotContainsString('script', $result);
        $this->assertStringNotContainsString('onerror', $result);
    }

    public function testAMalformedTableIsRepairedRatherThanTrusted(): void
    {
        // Cells with no row, a row with no table, a table never closed: the
        // HTML parser repairs them the way a browser would, and nothing the
        // input left open swallows what follows.
        $result = $this->sanitizer->sanitize(
            '<table><td>A</td><td>B</td><p>Après</p><tr><th>C</th>'
        );

        $this->assertStringContainsString('<td>A</td><td>B</td>', $result);
        $this->assertStringContainsString('<p>Après</p>', $result);
        $this->assertStringNotContainsString('<table><td>', $result);
        $this->assertSame($result, $this->sanitizer->sanitize($result));
    }
}
