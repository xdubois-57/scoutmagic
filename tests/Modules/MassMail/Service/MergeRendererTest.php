<?php

declare(strict_types=1);

namespace Tests\Modules\MassMail\Service;

use Modules\MassMail\Service\MergeRenderer;
use PHPUnit\Framework\TestCase;

class MergeRendererTest extends TestCase
{
    public function testNumericHeadersSurvivePhpIntegerArrayKeys(): void
    {
        $renderer = new MergeRenderer();

        $this->assertSame('Automne', $renderer->renderText('{{2026}}', [2026 => 'Automne']));
        $this->assertSame('<p>A &amp; B</p>', $renderer->renderHtml('<p>{{2026}}</p>', [2026 => 'A & B']));
        $this->assertSame('Automne', $renderer->renderText('{{#2026}}Automne{{/2026}}', [2026 => 'oui']));
        $this->assertSame('', $renderer->renderText('{{#2026}}Automne{{/2026}}', [2026 => '']));
        $this->assertSame(['2026'], $renderer->findMissingValues('{{2026}}', [2026 => '']));
    }

    private MergeRenderer $renderer;

    protected function setUp(): void
    {
        $this->renderer = new MergeRenderer();
    }

    public function testRenderHtmlSubstitutesTokens(): void
    {
        $result = $this->renderer->renderHtml(
            '<p>Cher {{Prenom}}, tu devras payer {{Montant}} €.</p>',
            ['Prenom' => 'Louis', 'Montant' => '145']
        );

        $this->assertSame('<p>Cher Louis, tu devras payer 145 €.</p>', $result);
    }

    // ── a column name the editor stores HTML-encoded (issue #2189) ──────

    /**
     * The body as the editor saves it: « & », « < » and « > » reach the
     * renderer as entities, the column headers do not.
     */
    public function testAColumnNameWithHtmlCharactersIsReplacedInSubjectAndBody(): void
    {
        $columns = ['Montant & frais', 'Remarque <b>', 'A > B'];
        $data = ['Montant & frais' => '80,1', 'Remarque <b>' => 'vu', 'A > B' => 'oui'];
        $body = (new \Core\Security\HtmlSanitizer())->sanitize(
            '<p>{{Montant &amp; frais}} | {{Remarque &lt;b&gt;}} | {{A &gt; B}}</p>'
        );
        $this->assertStringContainsString('&amp;', $body, 'the stored form is the encoded one');

        $this->assertSame('<p>80,1 | vu | oui</p>', $this->renderer->renderHtml($body, $data));
        $this->assertSame('80,1 vu', $this->renderer->renderText('{{Montant & frais}} {{Remarque <b>}}', $data));
        $this->assertSame([], $this->renderer->findUnknownTokens($body, $columns, true));
    }

    public function testAConditionalBlockWorksOnSuchAColumn(): void
    {
        $body = '<p>a{{#Montant &amp; frais}} dû : {{Montant &amp; frais}}{{/Montant &amp; frais}}</p>';

        $this->assertSame('<p>a dû : 3</p>', $this->renderer->renderHtml($body, ['Montant & frais' => '3']));
        $this->assertSame('<p>a</p>', $this->renderer->renderHtml($body, ['Montant & frais' => '']));
        $this->assertSame([], $this->renderer->findUnknownTokens($body, ['Montant & frais'], true));
    }

    public function testAnUnknownOrEmptyVariableIsReportedUnderItsRealName(): void
    {
        $body = '<p>{{Frais &amp; taxes}} {{Montant &amp; frais}}</p>';

        $this->assertSame(
            ['Frais & taxes'],
            $this->renderer->findUnknownTokens($body, ['Montant & frais'], true)
        );
        $this->assertSame(
            ['Montant & frais'],
            $this->renderer->findMissingValues($body, ['Montant & frais' => ''], true)
        );
    }

    /** The subject is plain text: there, « &amp; » is what somebody typed. */
    public function testThePlainTextSubjectIsNotEntityDecoded(): void
    {
        $data = ['Montant & frais' => '3'];

        $this->assertSame('{{Montant &amp; frais}}', $this->renderer->renderText('{{Montant &amp; frais}}', $data));
        $this->assertSame(
            ['Montant &amp; frais'],
            $this->renderer->findUnknownTokens('{{Montant &amp; frais}}', ['Montant & frais'])
        );
    }

    public function testAValueStaysTextWhateverTheColumnIsCalled(): void
    {
        $this->assertSame(
            '<p>&lt;script&gt;alert(1)&lt;/script&gt;</p>',
            $this->renderer->renderHtml('<p>{{A &amp; B}}</p>', ['A & B' => '<script>alert(1)</script>'])
        );
    }

    /** An editor writes a no-break space as soon as two spaces follow each other. */
    public function testADoubleSpaceInAColumnNameStillMatches(): void
    {
        $this->assertSame(
            '<p>3</p>',
            $this->renderer->renderHtml('<p>{{Montant &nbsp;dû}}</p>', ['Montant  dû' => '3'])
        );
    }

    public function testABlockPairsItsMarkersWhicheverSpaceTheyCarry(): void
    {
        $this->assertSame(
            '<p>a</p>',
            $this->renderer->renderHtml(
                '<p>a{{#Montant &nbsp;dû}}PAY{{/Montant  dû}}</p>',
                ['Montant  dû' => '']
            )
        );
    }

    public function testTokensMatchCaseInsensitivelyWithWhitespace(): void
    {
        $result = $this->renderer->renderHtml('<p>{{ prenom }} et {{PRENOM}}</p>', ['Prenom' => 'Louis']);

        $this->assertSame('<p>Louis et Louis</p>', $result);
    }

    /**
     * The values come from a chief-uploaded Excel file — arbitrary input.
     * Without escaping, a cell containing markup would be injected
     * verbatim into the email body that HtmlSanitizer already cleaned.
     */
    public function testRenderHtmlEscapesSubstitutedValues(): void
    {
        $result = $this->renderer->renderHtml('<p>{{Nom}}</p>', ['Nom' => '<script>alert(1)</script>']);

        $this->assertStringNotContainsString('<script>', $result);
        $this->assertStringContainsString('&lt;script&gt;', $result);
    }

    public function testRenderTextDoesNotHtmlEscape(): void
    {
        $result = $this->renderer->renderText('Infos {{Qui}}', ['Qui' => "L'équipe & co"]);

        $this->assertSame("Infos L'équipe & co", $result);
    }

    public function testUnknownTokenIsLeftUntouched(): void
    {
        $result = $this->renderer->renderHtml('<p>{{Inconnu}} et {{Prenom}}</p>', ['Prenom' => 'Louis']);

        $this->assertSame('<p>{{Inconnu}} et Louis</p>', $result);
    }

    public function testEmptyValueSubstitutesToEmptyString(): void
    {
        $result = $this->renderer->renderHtml('<p>x{{Montant}}y</p>', ['Montant' => '']);

        $this->assertSame('<p>xy</p>', $result);
    }

    public function testFindUnknownTokens(): void
    {
        $unknown = $this->renderer->findUnknownTokens(
            'Cher {{Prenom}}, {{Montnat}} € — {{ montnat }}',
            ['Prenom', 'Montant']
        );

        $this->assertSame(['Montnat', 'montnat'], $unknown);
    }

    public function testFindMissingValuesOnlyReportsUsedEmptyColumns(): void
    {
        $missing = $this->renderer->findMissingValues(
            '<p>{{Prenom}} {{Montant}}</p>',
            ['Prenom' => 'Louis', 'Montant' => '', 'Autre' => '']
        );

        // 'Autre' is empty too but the template never uses it.
        $this->assertSame(['Montant'], $missing);
    }

    public function testLiteralPercentBytesRemainInMissingValueWarnings(): void
    {
        $this->assertSame(
            ['Taux %FFtotal'],
            $this->renderer->findMissingValues('{{Taux %FFtotal}}', ['Taux %FFtotal' => ''])
        );
    }

    public function testLiteralPercentNamesCannotResolveAnotherColumn(): void
    {
        $data = ['Remise %20' => '10', 'Remise' => '20'];
        $this->assertSame('10', $this->renderer->renderText('{{Remise %20}}', $data));
    }

    public function testLiteralPercentNamesRemainInHtmlSubstitution(): void
    {
        $data = ['Code %41' => '<10>', 'Code A' => '<20>'];
        $this->assertSame('<p>&lt;10&gt;</p>', $this->renderer->renderHtml('<p>{{Code %41}}</p>', $data));
    }

    public function testLiteralPercentNamesRemainInMissingWarningsWhenTheOtherColumnIsFilled(): void
    {
        $this->assertSame(['Remise %20'], $this->renderer->findMissingValues(
            '{{Remise %20}}',
            ['Remise %20' => '', 'Remise' => '20']
        ));
    }

    public function testLiteralPercentNamesRemainInUnknownWarningsWhenTheOtherColumnExists(): void
    {
        $this->assertSame(['Code %41'], $this->renderer->findUnknownTokens('{{Code %41}}', ['Code A']));
    }

    public function testALiteralPercentSectionUsesItsOwnColumnsCondition(): void
    {
        $this->assertSame('AB', $this->renderer->renderText(
            'A{{#Code %41}}X{{/Code %41}}B',
            ['Code %41' => '', 'Code A' => 'filled']
        ));
    }

    public function testAnUnknownLiteralPercentSectionCannotUseAnotherColumn(): void
    {
        $template = 'A{{#Code %41}}X{{/Code %41}}B';
        $this->assertSame($template, $this->renderer->renderText($template, ['Code A' => 'filled']));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('percentHeaderLinks')]
    public function testSanitizingAndRenderingPreserveTheExactPercentHeaderInALink(string $token): void
    {
        $stored = (new \Core\Security\HtmlSanitizer())->sanitize('<a href="' . $token . '">Ouvrir</a>');
        $rendered = $this->renderer->renderHtml($stored, [
            'Lien %41' => 'https://unit.example/litteral',
            'Lien A' => 'https://unit.example/autre-colonne',
        ]);
        $document = \Dom\HTMLDocument::createFromString($rendered, LIBXML_NOERROR, 'UTF-8');

        $this->assertSame('https://unit.example/litteral', $document->getElementsByTagName('a')[0]?->getAttribute('href'));
    }

    /** @return iterable<string, array{string}> */
    public static function percentHeaderLinks(): iterable
    {
        yield 'literal HTML5 placeholder' => ['{{Lien %41}}'];
        yield 'historical encoded placeholder' => ['%7B%7BLien%20%2541%7D%7D'];
    }

    /** @param array<string, string> $data */
    #[\PHPUnit\Framework\Attributes\DataProvider('sectionRecoveryCases')]
    public function testStrayAndNestedSectionsPreserveTheEstablishedSinglePass(
        string $template,
        array $data,
        string $expected
    ): void {
        $this->assertSame($expected, $this->renderer->renderHtml($template, $data));
    }

    /** @return iterable<string, array{string, array<string, string>, string}> */
    public static function sectionRecoveryCases(): iterable
    {
        yield 'stray opener before a filled section' => [
            '{{#Remarque}} texte {{#Note}}corps{{/Note}}',
            ['Remarque' => 'oui', 'Note' => 'oui'],
            '{{#Remarque}} texte corps',
        ];
        yield 'stray opener before an empty section' => [
            '{{#Remarque}} texte {{#Note}}corps{{/Note}}',
            ['Remarque' => 'oui', 'Note' => ''],
            // The merged body goes through the sanitizer last (#1929), which trims it.
            '{{#Remarque}} texte',
        ];
        yield 'nested markers remain literal inside a filled outer section' => [
            '{{#Remarque}}avant {{#Note}}interne{{/Note}} après{{/Remarque}}',
            ['Remarque' => 'oui', 'Note' => 'oui'],
            'avant {{#Note}}interne{{/Note}} après',
        ];
        yield 'empty outer section drops the complete nested block' => [
            '{{#Remarque}}avant {{#Note}}interne{{/Note}} après{{/Remarque}}',
            ['Remarque' => '', 'Note' => 'oui'],
            '',
        ];
        yield 'unknown outer section keeps its whole block' => [
            '{{#Remarque}}avant {{#Note}}interne{{/Note}} après{{/Remarque}}',
            ['Note' => 'oui'],
            '{{#Remarque}}avant {{#Note}}interne{{/Note}} après{{/Remarque}}',
        ];
        yield 'stray opener before an encoded valid section' => [
            '{{#Remarque}} texte %7B%7B%23%4Eote%7D%7Dcorps%7B%7B%2FNote%7D%7D',
            ['Remarque' => 'oui', 'Note' => 'oui'],
            '{{#Remarque}} texte corps',
        ];
    }

    // ── sections: {{#Colonne}} … {{/Colonne}} ───────────────────────────

    /**
     * The reason sections exist: a personalised body is not the same
     * LENGTH for everybody. A payment reminder carries one block per
     * receivable, and a household with one child must not receive the
     * empty blocks the household with three needs.
     */
    public function testASectionIsKeptWhenItsColumnHasAValue(): void
    {
        $rendered = $this->renderer->renderHtml(
            '<p>{{Prénom 1}}</p>{{#Prénom 2}}<p>{{Prénom 2}}</p>{{/Prénom 2}}',
            ['Prénom 1' => 'Lucie', 'Prénom 2' => 'Antoine']
        );

        $this->assertSame('<p>Lucie</p><p>Antoine</p>', $rendered);
    }

    public function testASectionDisappearsWhenItsColumnIsEmptyForThisRow(): void
    {
        $rendered = $this->renderer->renderHtml(
            '<p>{{Prénom 1}}</p>{{#Prénom 2}}<p>{{Prénom 2}}</p>{{/Prénom 2}}',
            ['Prénom 1' => 'Lucie', 'Prénom 2' => '']
        );

        $this->assertSame('<p>Lucie</p>', $rendered);
    }

    public function testAWhitespaceOnlyValueCountsAsEmpty(): void
    {
        $rendered = $this->renderer->renderHtml(
            '{{#Bloc}}visible{{/Bloc}}',
            ['Bloc' => "  \n "]
        );

        $this->assertSame('', $rendered);
    }

    /**
     * Same rule as an unknown token: a section naming no column stays
     * visible in the preview rather than swallowing its block silently.
     */
    public function testASectionNamingNoColumnIsLeftUntouchedAndReported(): void
    {
        $template = '{{#Inconnue}}bloc{{/Inconnue}}';

        $this->assertSame($template, $this->renderer->renderHtml($template, ['Prénom' => 'Lucie']));
        $this->assertSame(['Inconnue'], $this->renderer->findUnknownTokens($template, ['Prénom']));
    }

    public function testSeveralSiblingSectionsAreResolvedIndependently(): void
    {
        $rendered = $this->renderer->renderHtml(
            '{{#A}}[a]{{/A}}{{#B}}[b]{{/B}}{{#C}}[c]{{/C}}',
            ['A' => 'x', 'B' => '', 'C' => 'z']
        );

        $this->assertSame('[a][c]', $rendered);
    }

    public function testASectionWorksInThePlainTextSubjectToo(): void
    {
        $this->assertSame(
            'Rappel',
            $this->renderer->renderText('Rappel{{#Suite}} et suite{{/Suite}}', ['Suite' => ''])
        );
    }

    /**
     * A column used only to open a section is EXPECTED to be empty for
     * some rows — warning about it would flag the mechanism itself on
     * every single-child family.
     */
    public function testAnEmptyColumnUsedOnlyAsASectionIsNotReportedAsMissing(): void
    {
        $this->assertSame(
            [],
            $this->renderer->findMissingValues('{{#Prénom 2}}<p>{{Prénom 2}}</p>{{/Prénom 2}}', ['Prénom 2' => ''])
        );
    }

    public function testAnEmptyColumnUsedOUTSIDEASectionIsStillReportedAsMissing(): void
    {
        $this->assertSame(
            ['Montant'],
            $this->renderer->findMissingValues('<p>{{Montant}}</p>', ['Montant' => ''])
        );
    }

    /**
     * Escaping is not relaxed inside a section: the values are still a
     * chief's spreadsheet.
     */
    public function testAValueInsideASectionIsEscapedLikeAnyOther(): void
    {
        $rendered = $this->renderer->renderHtml(
            '{{#Nom}}<p>{{Nom}}</p>{{/Nom}}',
            ['Nom' => '<script>alert(1)</script>']
        );

        $this->assertStringNotContainsString('<script>', $rendered);
    }

    // ── a section cut must not make markup out of text (issue #1929) ────

    /**
     * Resolving a section cuts the HTML STRING between two positions. With
     * the opening marker inside an attribute and the closing one after it,
     * the cut removes the end of the attribute and its tag, and the text the
     * save-time sanitizer had read as text (quotes and `onmouseover=` in a
     * paragraph) lands inside a tag. The merged body is sanitized again, so
     * whatever the cut produces is read as HTML before it is trusted.
     *
     * The bodies are what an author types; the test stores them the way the
     * save does — through the real sanitizer — so each one is a body the
     * application would really hold. Each shape puts its payload in a TEXT
     * node (where the quotes are not escaped): a payload inside an attribute
     * value is stored entity-escaped and stays inert whatever the cut does,
     * so it would not exercise the fix. Each case fails without it.
     *
     * @return iterable<string, array{string}>
     */
    public static function bodiesWhoseSectionsCutAcrossAnAttribute(): iterable
    {
        yield 'marker in a link, closing marker in the text after it' => [
            '<p><a href="{{#c}}">x</a>{{/c}}" onmouseover=alert(1) data-x="a">fin</p>',
        ];
        yield 'marker in an image source, closing marker in the text after it' => [
            '<p><img src="{{#c}}" alt="a">{{/c}}" onerror=alert(1) data-x="b">fin</p>',
        ];
        yield 'marker in a title, closing marker in the text after the link' => [
            '<p><a title="{{#c}}" href="https://example.org">l</a>{{/c}}" onfocus=alert(1) data-y="b">z</p>',
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('bodiesWhoseSectionsCutAcrossAnAttribute')]
    public function testASectionCutAcrossAnAttributeNeverYieldsLiveMarkup(string $authorText): void
    {
        $stored = (new \Core\Security\HtmlSanitizer())->sanitize($authorText);

        foreach ([['c' => ''], ['c' => 'rempli']] as $row) {
            $this->assertNoLiveMarkupBeyondTheSanitizersAllowlist($this->renderer->renderHtml($stored, $row));
        }
    }

    /** A value placed in a link is read for its scheme too: the cell is a stranger's. */
    public function testAValueWithAScriptSchemeNeverReachesALink(): void
    {
        $values = ['javascript:alert(1)', 'JaVa' . "\t" . 'Script:alert(1)', 'vbscript:x', 'data:text/html,<b>x</b>'];
        foreach ($values as $value) {
            $rendered = $this->renderer->renderHtml('<p><a href="{{Lien}}">ici</a></p>', ['Lien' => $value]);

            $this->assertStringNotContainsStringIgnoringCase('script:', $rendered, $value);
            $this->assertStringNotContainsString('data:', $rendered, $value);
            $this->assertStringContainsString('ici', $rendered);
        }
    }

    public function testAnOrdinaryLinkValueIsKept(): void
    {
        $rendered = $this->renderer->renderHtml(
            '<p><a href="{{Lien}}">ici</a></p>',
            ['Lien' => 'https://example.org/page?a=1&b=2']
        );

        $this->assertSame('<p><a href="https://example.org/page?a=1&amp;b=2">ici</a></p>', $rendered);
    }

    /** A body that was already clean comes out of the merge as it went in. */
    public function testACleanBodyIsLeftAsItIsByTheFinalSanitization(): void
    {
        $body = '<p>Bonjour <strong>{{Nom}}</strong>,</p><ul><li>un</li><li>deux</li></ul>'
            . '<p><a href="https://example.org" title="Site">lien</a> &amp; <em>fin</em></p>'
            . '{{#Solde}}<p>Solde : {{Solde}}</p>{{/Solde}}';

        $this->assertSame(
            '<p>Bonjour <strong>Élise</strong>,</p><ul><li>un</li><li>deux</li></ul>'
            . '<p><a href="https://example.org" title="Site">lien</a> &amp; <em>fin</em></p><p>Solde : 12 EUR</p>',
            $this->renderer->renderHtml($body, ['Nom' => 'Élise', 'Solde' => '12 EUR'])
        );
    }

    /**
     * What the sanitizer itself would leave alone: running it over the
     * merged body changes nothing. Derived from HtmlSanitizer rather than
     * from a list of this test's own — every element, attribute and URL
     * scheme it refuses (`javascript:` in a href included) fails here.
     */
    private function assertNoLiveMarkupBeyondTheSanitizersAllowlist(string $html): void
    {
        $this->assertSame(
            $html,
            (new \Core\Security\HtmlSanitizer())->sanitize($html),
            'the merged body is not what the sanitizer lets through: ' . $html
        );
    }

    // ── tokens that went through a URL attribute ────────────────────────

    /**
     * A token inside an href or a src comes back percent-encoded: the
     * rich-text sanitizer parses the body with DOMDocument, which
     * URL-encodes every URI attribute on the way out. Left unrecognised
     * the variable would never substitute and the recipient would get a
     * broken link — silently, which is the worst of both.
     */
    public function testAPercentEncodedTokenInAnAttributeStillSubstitutes(): void
    {
        $rendered = $this->renderer->renderHtml(
            '<img src="%7B%7BQR%201%7D%7D" alt="">',
            ['QR 1' => 'https://scoutmagic.test/finance/qr/1/abc']
        );

        $this->assertSame('<img src="https://scoutmagic.test/finance/qr/1/abc" alt="">', $rendered);
    }

    public function testAPercentEncodedTokenIsReportedWhenItNamesNoColumn(): void
    {
        $this->assertSame(
            ['QR 1'],
            $this->renderer->findUnknownTokens('<img src="%7B%7BQR%201%7D%7D">', ['Prénom'])
        );
    }

    public function testAnUnknownEncodedNameCannotUndoSanitization(): void
    {
        $encoded = rawurlencode('<img src=x onerror="alert(1)">');
        $stored = (new \Core\Security\HtmlSanitizer())->sanitize('<p>{{' . $encoded . '}}</p>');

        $this->assertSame('<p>{{' . $encoded . '}}</p>', $this->renderer->renderHtml($stored, []));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('encodedSections')]
    public function testEncodedSectionsKeepTheirConditionsAndResolveNamesInMemory(string $opening, string $closing): void
    {
        $template = '{{Autre}} ' . $opening . '<p>{{Nom}}</p>' . $closing;

        $this->assertSame([
            'filled' => '{{Autre}} <p>Élise &lt;&amp;&gt;</p>',
            'empty' => '{{Autre}}',
            'missing' => [],
        ], [
            'filled' => $this->renderer->renderHtml($template, ['Prénom 1' => 'Camille', 'Nom' => 'Élise <&>']),
            'empty' => $this->renderer->renderHtml($template, ['Prénom 1' => '', 'Nom' => 'Élise <&>']),
            'missing' => $this->renderer->findMissingValues($template, ['Prénom 1' => '', 'Nom' => '']),
        ]);
    }

    /** @return array<string, array{string, string}> */
    public static function encodedSections(): array
    {
        return [
            'literal' => ['{{#Prénom 1}}', '{{/Prénom 1}}'],
            'historical' => ['%7B%7B%23Pr%C3%A9nom%201%7D%7D', '%7B%7B%2FPr%C3%A9nom%201%7D%7D'],
            'different encodings of the same name' => ['%7B%7B#Pr%C3%A9nom%201%7D%7D', '{{/Prénom 1}}'],
            'encoded padding and markers' => ['%7B%7B%20%23%20Pr%C3%A9nom%201%20%7D%7D', '%7B%7B%20%2f%20Prénom 1%20%7D%7D'],
        ];
    }

    public function testADifferentlySpelledClosingSectionStillStaysVisible(): void
    {
        $template = '{{#Pr%C3%A9nom}}Texte{{/pr%C3%A9nom}}';

        $stored = str_replace(['{{', '}}'], ['%7B%7B', '%7D%7D'], $template);
        $this->assertSame($template, $this->renderer->renderHtml($stored, ['Prénom' => 'Camille']));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidEncodedSections')]
    public function testAnInvalidDecodedSectionNameStaysEncoded(string $opening, string $closing): void
    {
        $template = '{{#' . $opening . '}}Texte{{/' . $closing . '}}';

        $stored = str_replace(['{{', '}}'], ['%7B%7B', '%7D%7D'], $template);
        $this->assertSame($template, $this->renderer->renderHtml($stored, [
            'Nom' => 'Camille', 'Nom{' => 'Camille', 'Nom#' => 'Camille', 'Nom/' => 'Camille',
        ]));
    }

    /** @return array<string, array{string, string}> */
    public static function invalidEncodedSections(): array
    {
        return [
            'brace in opening name' => ['Nom%7B', 'Nom'],
            'brace in closing name' => ['Nom', 'Nom%7B'],
            'encoded nested marker' => ['Nom%23', 'Nom%23'],
            'encoded closing marker inside a name' => ['Nom%2F', 'Nom%2F'],
        ];
    }
}
