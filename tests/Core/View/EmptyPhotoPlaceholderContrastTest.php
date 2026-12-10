<?php

declare(strict_types=1);

namespace Tests\Core\View;

use PHPUnit\Framework\TestCase;

/**
 * #1767 — the empty photo placeholder (section_photo(), editable_image(),
 * config mode, no photo yet) is drawn with `bg-body-secondary` and
 * `text-body-secondary`. Both are Bootstrap's theme variables, so the pair
 * is only readable if, in each theme, the text colour reads against the
 * fill at the WCAG AA ratio for body text.
 *
 * The rendering tests prove which classes are emitted; this one reads the
 * vendored Bootstrap CSS and computes the ratio, so an upgrade that moved
 * either variable in a way that breaks the pair is caught here and not by
 * a reader squinting at the Staffs page. The text colour is translucent
 * (alpha 0.75), so it is composited over the fill before the ratio is taken.
 */
final class EmptyPhotoPlaceholderContrastTest extends TestCase
{
    private const AA_BODY_TEXT = 4.5;

    private string $css;

    protected function setUp(): void
    {
        $this->css = (string) file_get_contents(
            dirname(__DIR__, 3) . '/public/assets/vendor/bootstrap/css/bootstrap.min.css'
        );
    }

    public function testTheLightThemePairIsReadable(): void
    {
        $this->assertGreaterThanOrEqual(self::AA_BODY_TEXT, $this->ratioFor(':root,[data-bs-theme=light]'));
    }

    public function testTheDarkThemePairIsReadable(): void
    {
        $this->assertGreaterThanOrEqual(self::AA_BODY_TEXT, $this->ratioFor('[data-bs-theme=dark]'));
    }

    public function testTheClassesTheMarkupUsesFollowTheThemeVariables(): void
    {
        $this->assertStringContainsString(
            '.bg-body-secondary{--bs-bg-opacity:1;background-color:rgba(var(--bs-secondary-bg-rgb)',
            $this->css
        );
        $this->assertStringContainsString(
            '.text-body-secondary{--bs-text-opacity:1;color:var(--bs-secondary-color)',
            $this->css
        );
    }

    private function ratioFor(string $selector): float
    {
        $found = preg_match('/' . preg_quote($selector, '/') . '\{([^}]*)\}/', $this->css, $block);
        $this->assertSame(1, $found, 'Bootstrap theme block ' . $selector . ' not found.');

        $this->assertSame(1, preg_match('/--bs-secondary-bg-rgb:(\d+),(\d+),(\d+)/', $block[1], $bg));
        $this->assertSame(
            1,
            preg_match('/--bs-secondary-color:rgba\((\d+), (\d+), (\d+), ([0-9.]+)\)/', $block[1], $fg)
        );

        $fill = [(int) $bg[1], (int) $bg[2], (int) $bg[3]];
        $alpha = (float) $fg[4];
        $text = [];
        foreach ([1, 2, 3] as $i => $index) {
            $text[$i] = (int) round((int) $fg[$index] * $alpha + $fill[$i] * (1 - $alpha));
        }

        $a = $this->luminance($fill);
        $b = $this->luminance($text);

        return (max($a, $b) + 0.05) / (min($a, $b) + 0.05);
    }

    /** @param array{0:int,1:int,2:int} $rgb */
    private function luminance(array $rgb): float
    {
        $channels = array_map(static function (int $value): float {
            $c = $value / 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, $rgb);

        return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
    }
}
