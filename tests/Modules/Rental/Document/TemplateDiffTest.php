<?php

declare(strict_types=1);

namespace Tests\Modules\Rental\Document;

use Modules\Rental\Document\TemplateDiff;
use PHPUnit\Framework\TestCase;

class TemplateDiffTest extends TestCase
{
    public function testSaysWhichParagraphsWentAndCame(): void
    {
        $diff = TemplateDiff::lines(
            '<h2>Titre</h2><p>Payez sous 10 jours.</p><p>Fin.</p>',
            '<h2>Titre</h2><p>Payez sous 30 jours.</p><p>Fin.</p><p>Ajout.</p>'
        );

        $this->assertSame(
            [
                ['kind' => 'same', 'text' => 'Titre'],
                ['kind' => 'removed', 'text' => 'Payez sous 10 jours.'],
                ['kind' => 'added', 'text' => 'Payez sous 30 jours.'],
                ['kind' => 'same', 'text' => 'Fin.'],
                ['kind' => 'added', 'text' => 'Ajout.'],
            ],
            $diff
        );
    }

    public function testTableCellsAreComparedOneByOne(): void
    {
        $diff = TemplateDiff::lines(
            '<table><tr><td>Caution</td><td>500 €</td></tr></table>',
            '<table><tr><td>Caution</td><td>600 €</td></tr></table>'
        );

        $this->assertSame(
            [
                ['kind' => 'same', 'text' => 'Caution'],
                ['kind' => 'removed', 'text' => '500 €'],
                ['kind' => 'added', 'text' => '600 €'],
            ],
            $diff
        );
    }

    public function testALineBreakInTheSourceChangesNothing(): void
    {
        $diff = TemplateDiff::lines("<p>Payez sous\n10 jours.</p>", '<p>Payez sous 10 jours.</p>');

        $this->assertSame([['kind' => 'same', 'text' => 'Payez sous 10 jours.']], $diff);
    }

    public function testVeryLongTextsAreShownWhole(): void
    {
        $long = str_repeat('<p>x</p>', 801);

        $diff = TemplateDiff::lines($long, '<p>y</p>');

        $this->assertCount(802, $diff);
        $this->assertSame(['kind' => 'added', 'text' => 'y'], $diff[801]);
    }
}
