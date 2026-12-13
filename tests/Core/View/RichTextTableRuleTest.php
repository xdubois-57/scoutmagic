<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\View;

use PHPUnit\Framework\TestCase;

/**
 * Issue #1756 — a table in rich text stays readable on a phone.
 *
 * HtmlSanitizer keeps a table's structure and drops every presentational
 * attribute, so app.css is the only place a stored table gets its look.
 * On a phone, three columns of sentences squeezed to the screen became a
 * stack of single words: the cells keep a minimum width and the text block
 * scrolls sideways rather than the page. The rule is asserted here because
 * losing it shows only on a narrow screen, on a page with a table.
 */
final class RichTextTableRuleTest extends TestCase
{
    private static function css(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/public/assets/css/app.css');
    }

    public function testTheTextBlockScrollsSidewaysRatherThanThePage(): void
    {
        $this->assertMatchesRegularExpression('/\.rich-text\s*\{[^}]*overflow-x:\s*auto/', self::css());
    }

    public function testACellKeepsAReadableWidthAndABorder(): void
    {
        $this->assertMatchesRegularExpression(
            '/\.rich-text th,\s*\.rich-text td\s*\{[^}]*min-width:\s*\d[^}]*border:/',
            self::css()
        );
    }

    public function testTheTableItselfStaysATable(): void
    {
        // `display: block` on the <table> would give the scroll for free
        // and cost the header/cell associations in some screen readers.
        $this->assertDoesNotMatchRegularExpression('/\.rich-text table\s*\{[^}]*display:/', self::css());
    }
}
