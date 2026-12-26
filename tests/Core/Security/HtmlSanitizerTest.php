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

    public function testOnlyAbsoluteAddressesAreKept(): void
    {
        $safe = '<p>É &amp; <a href="https://exemple.org">un</a> <a href="mailto:a@exemple.org">deux</a><br>'
            . '<a href="tel:+3225550100">trois</a><img src="https://exemple.org/a.png"></p>';
        $this->assertSame($safe, $this->sanitizer->withAbsoluteAddressesOnly($safe));
        $this->assertSame('<p>rien</p>', $this->sanitizer->withAbsoluteAddressesOnly('<p>rien</p>'));

        $this->assertSame(
            '<p>É <a>un</a> <a href="https://exemple.org">deux</a></p>',
            $this->sanitizer->withAbsoluteAddressesOnly(
                '<p>É <a href="java&#9;script:alert(1)">un</a> <a href="https://exemple.org">deux</a></p>'
            )
        );
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['.'])]
    #[\PHPUnit\Framework\Attributes\TestWith([''])]
    #[\PHPUnit\Framework\Attributes\TestWith(['/etc/passwd'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['//exemple.org/a'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['https:a'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['file:///etc/passwd'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['data:image/svg+xml;base64,PHN2Zz4='])]
    #[\PHPUnit\Framework\Attributes\TestWith(['Marie Dupont'])]
    public function testAnAddressThatIsNotAbsoluteIsRemoved(string $address): void
    {
        $this->assertSame(
            '<p><a>lien</a> fin</p>',
            $this->sanitizer->withAbsoluteAddressesOnly(
                '<p><a href="' . $address . '">lien</a><img src="' . $address . '"> fin</p>'
            )
        );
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

    /**
     * Issue #2041: `<` and `>` left inside a value let any later pattern
     * take the attribute for a tag, cut its quote, and make markup.
     */
    public function testAnAttributeValueHoldsNoRawBracket(): void
    {
        $html = '<p>a &lt; b<a title="{<b" href="/x?a=1&amp;b=&quot;><script>">c</a><img src="/a.png" alt="1 > 0"></p>';

        $result = $this->sanitizer->sanitize($html);

        $this->assertSame(
            '<p>a &lt; b<a title="{&lt;b" href="/x?a=1&amp;b=&quot;&gt;&lt;script&gt;">c</a>'
                . '<img src="/a.png" alt="1 &gt; 0"></p>',
            $result
        );
        $this->assertSame($result, $this->sanitizer->sanitize($result), 'a second pass changes nothing');
    }

    /**
     * What a browser reads does not change: the same elements with the same
     * decoded values as the serialiser alone would give.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('existingContents')]
    public function testEscapingAValueChangesNothingABrowserReads(string $html): void
    {
        $result = $this->sanitizer->sanitize($html);

        $this->assertSame($result, $this->sanitizer->sanitize($result));
        $this->assertSame(self::tree($html), self::tree($result));
    }

    /** @return array<string, array{string}> */
    public static function existingContents(): array
    {
        return [
            'text with quotes and brackets' => ['<p>« L\'année » : 3 &lt; 4 &amp; "5" &gt; 2</p>'],
            'a link with a query' => ['<p><a href="https://example.be/?a=1&amp;b=2" title="l\'aide">x</a></p>'],
            'a value holding a tag' => ['<p><a href="/x" title="<strong>gras</strong>">x</a></p>'],
            'an image' => ['<p><img src="/files/abc/md" alt="Camp 2026 -> photo" width="10" height="20"></p>'],
            'a table' => ['<table><tbody><tr><th scope="col">A</th><td colspan="2">B</td></tr></tbody></table>'],
            'a keyword in a link' => ['<p><a href="{{ lien_suivi }}">Suivre</a> {{ prix_total }}</p>'],
        ];
    }

    /** @return list<string> every element with its decoded attributes, and the whole text last */
    private static function tree(string $html): array
    {
        $body = \Dom\HTMLDocument::createFromString(
            '<!doctype html><html><head></head><body>' . $html . '</body></html>',
            LIBXML_NOERROR,
            'UTF-8'
        )->body;
        self::assertNotNull($body);
        $tree = [];
        foreach ($body->querySelectorAll('*') as $element) {
            $line = $element->localName;
            foreach ($element->attributes as $attribute) {
                $line .= ' ' . $attribute->name . '=' . $attribute->value;
            }
            $tree[] = $line;
        }
        $tree[] = (string) $body->textContent;

        return $tree;
    }

    /**
     * Issue #2041: the steps that edit the HTML string after the sanitizer
     * may remove elements; none may bring one, or an attribute, that the
     * sanitizer had not left there.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('laterStringSteps')]
    public function testNoLaterStringStepMakesMarkup(\Closure $step): void
    {
        foreach (self::hostileBodies() as $name => $body) {
            $clean = $this->sanitizer->sanitize($body);
            $after = $step($clean);

            $this->assertSame([], array_values(array_diff(self::markup($after), self::markup($clean))), $name);
        }
    }

    /** @return array<string, array{\Closure(string): string}> */
    public static function laterStringSteps(): array
    {
        $identifiers = new \Core\Template\TokenEngine(\Core\Template\TokenSyntax::identifiers());
        $freeText = new \Core\Template\TokenEngine(\Core\Template\TokenSyntax::freeText());

        return [
            'embedded images removed from a mail' => [
                static fn(string $html): string => \Core\Mail\InlineImageGuard::strip($html)['html'],
            ],
            'split keywords repaired' => [$identifiers->repairTokensSplitByMarkup(...)],
            'split column names repaired' => [$freeText->repairTokensSplitByMarkup(...)],
            'page whitespace compacted' => [\Core\View\CompactHtmlExtension::compact(...)],
        ];
    }

    /** @return array<string, string> */
    private static function hostileBodies(): array
    {
        // Each body makes a step remove an odd number of quotes, so the value
        // left open closes at the next link's own title — and what that
        // title holds is then read as markup.
        $next = '<a title="><form action=https://evil.example/><input style=color:red><script>alert(1)</script>">z</a>';

        return [
            'an image tag in a title' => '<p><a title="<img src=data:a y=\'">x\'<b>k</b></a>' . $next . '</p>',
            'half an opening brace pair' => '<p><a title="{<b">{ k</a>' . $next . '</p>',
            'half a closing brace pair' => '<p><a title="}<i">} k</a>' . $next . '</p>',
            'a keyword cut by an attribute' => '<p>{{ pri<a title="<b">x_total }}</a>' . $next . '</p>',
        ];
    }

    /** @return list<string> element names, and element@attribute */
    private static function markup(string $html): array
    {
        $markup = [];
        foreach (array_slice(self::tree($html), 0, -1) as $line) {
            $parts = explode(' ', $line, 2);
            $markup[] = $parts[0];
        }
        $body = \Dom\HTMLDocument::createFromString(
            '<!doctype html><html><head></head><body>' . $html . '</body></html>',
            LIBXML_NOERROR,
            'UTF-8'
        )->body;
        self::assertNotNull($body);
        foreach ($body->querySelectorAll('*') as $element) {
            foreach ($element->attributes as $attribute) {
                $markup[] = $element->localName . '@' . $attribute->name;
            }
        }

        return array_values(array_unique($markup));
    }

    public function testAStrayBracketLosesNothingOfATextTooLargeToParse(): void
    {
        $tags = str_repeat('<i></i>', 16_000);

        $result = $this->sanitizer->sanitize(
            '<p>Prix <5 €, <= 10 enfants</p><? x ?><!DOCTYPE x></5><p>à < 2 ans <b>fin</b></p>' . $tags
        );

        $this->assertSame('<p>Prix &lt;5 €, &lt;= 10 enfants à &lt; 2 ans fin</p>', $result);
    }

    /**
     * Issue #2102: the parser keeps a record of each error, two hundred
     * bytes for one of input. None of these holds many tags.
     */
    #[\PHPUnit\Framework\Attributes\TestWith(['<'])]
    #[\PHPUnit\Framework\Attributes\TestWith(["\0"])]
    #[\PHPUnit\Framework\Attributes\TestWith(['&amp'])]
    public function testARunOfErrorsIsNeverHandedToTheParser(string $error): void
    {
        $this->assertTrue($this->sanitizer->exceedsParsingBounds(str_repeat($error, 1_000_000)));
        $this->assertFalse($this->sanitizer->exceedsParsingBounds('<p>' . str_repeat($error, 1_000) . '</p>'));
    }

    public function testARunOfQuotesInATagIsNeverHandedToTheParser(): void
    {
        $this->assertTrue($this->sanitizer->exceedsParsingBounds('<a ' . str_repeat('"', 1_000_000) . '>x</a>'));
        $this->assertTrue($this->sanitizer->exceedsParsingBounds('<a b=c' . str_repeat("'", 1_000_000) . '>x</a>'));
        $this->assertTrue($this->sanitizer->exceedsParsingBounds('<a ' . str_repeat('/', 1_000_000) . '>x</a>'));
        $this->assertTrue($this->sanitizer->exceedsParsingBounds('<a b=c' . str_repeat('`', 1_000_000) . '>x</a>'));
        $this->assertFalse($this->sanitizer->exceedsParsingBounds(
            '<a href="' . str_repeat('/', 1_000_000) . '">x</a>'
        ));
    }

    /** What grows on its way through is held several times over. */
    #[\PHPUnit\Framework\Attributes\TestWith(['>'])]
    #[\PHPUnit\Framework\Attributes\TestWith(["\u{A0}"])]
    #[\PHPUnit\Framework\Attributes\TestWith(["\xff"])]
    public function testWhatGrowsIsCountedForWhatItBecomes(string $character): void
    {
        $this->assertTrue($this->sanitizer->exceedsParsingBounds(str_repeat($character, 5_000_000)));
        $this->assertFalse($this->sanitizer->exceedsParsingBounds(str_repeat($character, 500_000)));
    }

    /**
     * The estimate against the parser itself: every character, repeated
     * where an attribute, a value or a text stands, stays under it.
     */
    #[\PHPUnit\Framework\Attributes\TestWith(['', ''])]
    #[\PHPUnit\Framework\Attributes\TestWith(['<a ', '>x</a>'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['<a href=x', '>x</a>'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['<a title="', '">x</a>'])]
    public function testNoCharacterCostsMoreThanItIsCountedFor(string $before, string $after): void
    {
        for ($code = 0; $code < 128; $code++) {
            $html = $before . str_repeat(chr($code), 400_000) . $after;
            if ($this->sanitizer->exceedsParsingBounds($html)) {
                continue;
            }
            memory_reset_peak_usage();
            $held = memory_get_usage();
            $this->sanitizer->sanitize($html);
            $this->assertLessThan(64 * 1024 * 1024, memory_get_peak_usage() - $held, 'character ' . $code);
        }
    }

    public function testAVeryLongValueIsEscapedWhole(): void
    {
        // `<1>`, not a tag name: the parsing bound counts every `<b` in the
        // input, quoted or not.
        $result = $this->sanitizer->sanitize('<p><a href="/x" title="' . str_repeat('<1>12345678', 200_000)
            . '">x</a></p>');

        $this->assertStringNotContainsString('<1>', $result);
        $this->assertSame(200_000, substr_count($result, '&lt;1&gt;'));
    }

    /**
     * Issue #2065: nesting written by a stranger overflowed the call stack
     * and killed the process. In a process of its own, so that a regression
     * is one red test and not the end of the run.
     */
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\TestWith(['b', true])]
    #[\PHPUnit\Framework\Attributes\TestWith(['b', false])]
    #[\PHPUnit\Framework\Attributes\TestWith(['blockquote', true])]
    #[\PHPUnit\Framework\Attributes\TestWith(['blockquote', false])]
    #[\PHPUnit\Framework\Attributes\TestWith(['div', true])]
    #[\PHPUnit\Framework\Attributes\TestWith(['div', false])]
    public function testAHundredThousandNestedTagsComeOutAsText(string $tag, bool $closed): void
    {
        $html = str_repeat("<{$tag}>", 100_000) . 'Bonjour &lt;script&gt;'
            . ($closed ? str_repeat("</{$tag}>", 100_000) : '');

        $started = hrtime(true);
        $this->assertSame('<p>Bonjour &lt;script&gt;</p>', $this->sanitizer->sanitize($html));
        $this->assertSame('<p>Bonjour &lt;script&gt;</p>', $this->sanitizer->sanitizeWithoutImages($html));
        $this->assertLessThan(5.0, (hrtime(true) - $started) / 1e9);
    }

    /**
     * Under the bound the input is parsed and walked: that walk is what
     * recursed. Elements below the depth kept are unwrapped, text included.
     */
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\TestWith(['b'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['blockquote'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['span'])]
    public function testNestingUnderTheParsingBoundIsCutAtTheDepthKept(string $tag): void
    {
        $html = str_repeat("<{$tag}>", 29_000) . 'fond <img src="javascript:x" onerror="y">';

        $result = $this->sanitizer->sanitize($html);

        $this->assertStringContainsString('fond', $result);
        $this->assertStringNotContainsString('onerror', $result);
        $this->assertSame($tag === 'span' ? 0 : 100, substr_count($result, "<{$tag}>"));
    }

    public function testOrdinaryNestingComesOutUnchanged(): void
    {
        $html = str_repeat('<blockquote><table><tbody><tr><td><ul><li><b>', 8)
            . 'texte' . str_repeat('</b></li></ul></td></tr></tbody></table></blockquote>', 8);

        $this->assertSame($html, $this->sanitizer->sanitize($html));
    }

    /**
     * Formatting tags left open are opened again by the parser in each block
     * that follows: thirty kilobytes became four million elements.
     */
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function testFormattingTagsLeftOpenAreNotReopenedInEveryBlock(): void
    {
        $opened = '';
        for ($i = 0; $i < 2_000; $i++) {
            $opened .= "<b x={$i}>";
        }

        $result = $this->sanitizer->sanitize('<p>' . $opened . '</p>' . str_repeat('<p>x</p>', 2_000));

        $this->assertStringContainsString(str_repeat('<p>x</p>', 2_000), $result);
        $this->assertLessThan(40_000, strlen($result));
        $this->assertStringNotContainsString('sm-fmt', $result);
    }

    /** One link with a long address was copied into every following block. */
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function testALongLinkLeftOpenIsNotCopiedIntoEveryBlock(): void
    {
        $address = 'https://exemple.org/' . str_repeat('a', 200_000);

        $result = $this->sanitizer->sanitize('<p><a href="' . $address . '"></p>' . str_repeat('<p>x</p>', 2_000));

        $this->assertLessThan(250_000, strlen($result));
        $this->assertStringContainsString($address, $result);
    }

    /**
     * Two small bodies that still exhausted the 128 MiB a shared host gives
     * a pass: one open link with many attributes, copied into each block,
     * and comments, which no bound on tags counted.
     */
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function testASmallBodyCannotExhaustTheMemory(): void
    {
        ini_set('memory_limit', '128M');
        $attributes = implode(' ', array_map(static fn(int $i): string => "a{$i}", range(1, 500)));

        $result = $this->sanitizer->sanitize('<p><a ' . $attributes . '></p>' . str_repeat('<p>x</p>', 2_000));
        $this->assertSame('<p><a></a></p>' . str_repeat('<p>x</p>', 2_000), $result);

        foreach (['a<!>', 'a</ >', 'a<?>'] as $comment) {
            $this->assertStringStartsWith('<p>a a a', $this->sanitizer->sanitize(str_repeat($comment, 100_000)));
        }
    }

    /**
     * The parser compares each attribute of a tag with the ones before it and
     * keeps them all: one tag with tens of thousands took many seconds, and
     * a few megabytes of them the whole memory.
     */
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function testTooManyAttributesAreNotParsed(): void
    {
        ini_set('memory_limit', '128M');
        $attributes = static fn(int $count): string => implode(
            ' ',
            array_map(static fn(int $i): string => "a{$i}", range(1, $count))
        );

        // One tag, then many tags that only break the bound together.
        $oneTag = '<p ' . $attributes(60_000) . '>texte</p>';
        $inTotal = str_repeat('<p ' . $attributes(1_000) . '>a</p>', 400);

        $this->assertSame('<p>texte</p>', $this->sanitizer->sanitize($oneTag));
        $this->assertSame('<p>' . trim(str_repeat('a ', 400)) . '</p>', $this->sanitizer->sanitize($inTotal));
    }

    public function testAttributesUpToTheBoundAreParsed(): void
    {
        $attribute = static fn(int $i): string => "a{$i}=\"x\"";
        $tag = static fn(int $count, string $between): string => '<p '
            . implode($between, array_map($attribute, range(1, $count))) . '><b>x</b></p>';

        foreach ([' ', '/', ''] as $between) {
            $this->assertSame('<p><b>x</b></p>', $this->sanitizer->sanitize($tag(1_000, $between)));
            $this->assertSame('<p>x</p>', $this->sanitizer->sanitize($tag(1_001, $between)));
        }
    }

    /**
     * Every `<` is read as a possible tag: a tag cannot be hidden behind a
     * quote opened in a comment, nor the reading be made to cost its square.
     */
    public function testTheAttributeBoundCannotBeSteppedAround(): void
    {
        $many = implode(' ', array_map(static fn(int $i): string => "a{$i}", range(1, 1_001)));

        $this->assertTrue($this->sanitizer->exceedsParsingBounds('<!-- <a href=" --><p ' . $many . '>x</p>'));
        $this->assertTrue($this->sanitizer->exceedsParsingBounds('<p ' . $many));
        $this->assertTrue($this->sanitizer->exceedsParsingBounds(str_repeat('<a', 20_000)));
        $this->assertFalse($this->sanitizer->exceedsParsingBounds(
            str_repeat('<div data-html="<p>a</p><p>b</p>">x</div>', 500)
        ));
    }

    /** The names are changed for the parser only. */
    public function testWellFormedFormattingComesOutUnchanged(): void
    {
        $html = str_repeat(
            '<p><b>gras</b> <em>penché</em> <u>souligné</u> '
                . '<a href="https://exemple.org" title="t" target="_blank" rel="noopener noreferrer">lien</a></p>',
            200
        );

        $this->assertSame($html, $this->sanitizer->sanitize($html));
    }

    public function testARenamedTagQuotedInAValueKeepsItsSpelling(): void
    {
        $html = '<p><a title="&lt;b&gt; et &lt;/i&gt;">x</a></p>';
        $many = str_repeat('<p><b>y</b></p>', 200);

        $this->assertSame(
            $html . $many,
            $this->sanitizer->sanitize('<p><a title="<b> et </i>">x</a></p>' . $many)
        );
    }

    /** A sender's own `sm-fmt-…` tags and texts are not the sanitizer's. */
    #[\PHPUnit\Framework\Attributes\TestWith(['<sm-fmt->Bonjour</sm-fmt->'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['<sm-fmt-1>Bonjour</sm-fmt-1>'])]
    #[\PHPUnit\Framework\Attributes\TestWith(["<b\x0B>Bonjour</b\x0B>"])]
    public function testATagThatOnlyLooksRenamedIsUnwrappedLikeAnyOther(string $written): void
    {
        foreach (['', str_repeat('<p><b>y</b></p>', 200)] as $after) {
            $this->assertStringStartsWith('Bonjour', $this->sanitizer->sanitize($written . $after));
        }
    }

    public function testAPrefixedNameWrittenAsTextKeepsItsSpelling(): void
    {
        $html = '<p>&lt;sm-fmt-b&gt;exemple&lt;/sm-fmt-b&gt;</p>' . str_repeat('<p><b>y</b></p>', 200);

        $this->assertSame($html, $this->sanitizer->sanitize($html));
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['<!-- <script> -->'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['<!-- <style> -->'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['<a title="<script>">lien</a>'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['<!--><!---><style>p { content: "<!--" }</style>'])]
    public function testAnOversizedInputKeepsTheTextAfterWhatOnlyLooksLikeAScript(string $before): void
    {
        $result = $this->sanitizer->sanitize($before . str_repeat('<p>mot</p>', 30_001));

        $this->assertSame(30_001, substr_count($result, 'mot'));
        $this->assertStringNotContainsString('content', $result);
    }

    public function testAnOversizedInputDropsTheContentOfScriptAndStyle(): void
    {
        $html = '<style>p { color: red }</style><script>alert("</p>")</script>'
            . str_repeat('<p>mot</p>', 30_001);

        $result = $this->sanitizer->sanitize($html);

        $this->assertStringStartsWith('<p>mot mot', $result);
        $this->assertStringNotContainsString('color', $result);
        $this->assertStringNotContainsString('alert', $result);
    }
}
