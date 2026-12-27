<?php

declare(strict_types=1);

namespace Tests\Modules\Finance\Parser;

use Modules\Finance\Parser\SpreadsheetRounding;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Issue #2159 — what a spreadsheet leaves of a long communication, and when
 * the bank's original is the number it rounded.
 */
class SpreadsheetRoundingTest extends TestCase
{
    public function testScientificNotationIsRecognisedAndNothingElse(): void
    {
        foreach (['1,03195E+11', '1.03195e+011', ' 2E5 ', '-2E+5'] as $rounded) {
            $this->assertTrue(SpreadsheetRounding::isRounded($rounded), $rounded);
        }
        foreach (['103195123456', 'Facture 1E+5 du 3 mars', 'E+11', '1,03195', '+++103/1951/23456+++', ''] as $text) {
            $this->assertFalse(SpreadsheetRounding::isRounded($text), $text);
        }
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function roundings(): array
    {
        return [
            'rounded down' => ['1,03195E+11', '103195123456', true],
            'rounded up' => ['1,03196E+11', '103195623456', true],
            'a carry through the digits' => ['1E+11', '099999999999', false],
            'a leading zero the number dropped' => ['1,23457E+10', '012345678901', true],
            'other digits' => ['1,03195E+11', '103196000000', false],
            'one digit too many' => ['1,03195E+11', '1031951234567', false],
            'one digit too few' => ['1,03195E+11', '10319512345', false],
            'not digits' => ['1,03195E+11', '+++103/1951/23456+++', false],
            'a negative number' => ['-1,03195E+11', '103195123456', false],
            'nothing rounded' => ['103195123456', '103195123456', false],
        ];
    }

    #[DataProvider('roundings')]
    public function testTheOriginalIsOnlyTheNumberThatRoundsToWhatWasKept(string $rounded, string $exact, bool $is): void
    {
        $this->assertSame($is, SpreadsheetRounding::isRoundingOf($rounded, $exact));
    }
}
