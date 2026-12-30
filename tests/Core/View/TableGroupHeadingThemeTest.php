<?php

declare(strict_types=1);

namespace Tests\Core\View;

use PHPUnit\Framework\TestCase;

/**
 * #2163 — a table's group heading row follows the theme. Bootstrap's table
 * variants (`.table-light` and its siblings) set literal colours, so the row
 * class has to hand the theme's variables to the cells itself.
 */
final class TableGroupHeadingThemeTest extends TestCase
{
    public function testTheHeadingRowTakesItsColoursFromTheTheme(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 3) . '/public/assets/css/app.css');

        $this->assertSame(1, preg_match('/^\.table-group-heading \{([^}]*)\}/m', $css, $rule));
        $this->assertStringContainsString('--bs-table-bg: var(--bs-tertiary-bg);', $rule[1]);
        $this->assertStringContainsString('--bs-table-color: var(--bs-body-color);', $rule[1]);
        $this->assertDoesNotMatchRegularExpression('/#[0-9a-f]{3,8}\b|rgb\(/i', $rule[1]);
    }
}
