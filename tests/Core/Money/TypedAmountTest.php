<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Money;

use Core\Money\TypedAmount;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The table every screen shares (#2152): what is read, and what is refused rather than guessed. */
final class TypedAmountTest extends TestCase
{
    /** @return array<string, array{string, int}> */
    public static function read(): array
    {
        return [
            'whole' => ['2450', 245000],
            'one decimal' => ['2450,5', 245050],
            'comma' => ['2450,50', 245050],
            'point' => ['2450.50', 245050],
            'space' => ['2 450', 245000],
            'space and cents' => ['2 450,50', 245050],
            'no-break space' => ["2\u{00A0}450,50", 245050],
            'narrow no-break space' => ["2\u{202F}450", 245000],
            'thin space' => ["2\u{2009}450", 245000],
            'dot and comma' => ['2.450,00', 245000],
            'several dots' => ['1.234.567', 123456700],
            'several spaces' => ['1 234 567', 123456700],
            'euro after' => ['45 €', 4500],
            'euro stuck after' => ['45€', 4500],
            'euro before' => ['€ 38,25', 3825],
            'euro stuck before' => ['€38,25', 3825],
            'spaces around' => [' 50 ', 5000],
            'below one euro' => ['0,05', 5],
            'zero' => ['0', 0],
            'negative' => ['-12,5', -1250],
            'leading zeros' => ['007', 700],
        ];
    }

    #[DataProvider('read')]
    public function testAnAmountWithOneReadingIsRead(string $raw, int $expected): void
    {
        $this->assertSame($expected, TypedAmount::cents($raw));
    }

    /** @return array<string, array{string, string}> */
    public static function ambiguous(): array
    {
        return [
            'dot' => ['2.450', 'écrivez 2450 ou 2,45.'],
            'comma' => ['2,450', 'écrivez 2450 ou 2,45.'],
            'three real decimals' => ['31.875', 'écrivez 31875 ou 31,88.'],
            'carried over' => ['999,999', 'écrivez 999999 ou 1000,00.'],
            'with a euro sign' => ['2.450 €', 'écrivez 2450 ou 2,45.'],
            'negative' => ['-1.050', 'écrivez -1050 ou -1,05.'],
        ];
    }

    #[DataProvider('ambiguous')]
    public function testAnAmountWithTwoReadingsIsRefusedAndBothAreOffered(string $raw, string $advice): void
    {
        $this->assertNull(TypedAmount::cents($raw));
        $this->assertSame(
            'Le montant « ' . $raw . ' » peut se lire de deux façons : ' . $advice,
            TypedAmount::refusal($raw)
        );
    }

    /** @return array<string, array{string}> */
    public static function unreadable(): array
    {
        return [
            'text around' => ['45 (payé 20)'],
            'two amounts' => ['10 ou 15'],
            'a multiplication' => ['25€ x2'],
            'four decimals' => ['12,3456'],
            'three decimals below one' => ['0,005'],
            'versions' => ['1.2.3'],
            'exponent' => ['1e3'],
            'hexadecimal' => ['0x1A'],
            'groups that are not of three' => ['1 2 3'],
            'a space in the cents' => ['1,2 3'],
            'a euro sign inside' => ['12€34'],
            'a euro sign on both sides' => ['€ 12 €'],
            'comma thousands' => ['1,234,567'],
            'no cents after the comma' => ['45,'],
            'other digits' => ["\u{0661}\u{0662}"],
            'a word' => ['gratuit'],
            'more digits than any amount' => ['12345678901234567890'],
        ];
    }

    #[DataProvider('unreadable')]
    public function testAnythingElseIsRefusedWithAnExample(string $raw): void
    {
        $this->assertNull(TypedAmount::cents($raw));
        $this->assertSame(
            'Le montant « ' . $raw . ' » n\'est pas lisible : écrivez-le comme 1234,56.',
            TypedAmount::refusal($raw)
        );
    }

    public function testNothingTypedIsNoAmount(): void
    {
        $this->assertNull(TypedAmount::cents(''));
        $this->assertNull(TypedAmount::cents(" \u{00A0}"));
        $this->assertNull(TypedAmount::cents('€'));
    }

    public function testTheRefusalQuotesAtMostFortyCharactersOfValidText(): void
    {
        $long = TypedAmount::refusal(str_repeat('é', 41));
        $this->assertStringContainsString('« ' . str_repeat('é', 39) . '… »', $long);
        $this->assertNull(TypedAmount::cents("45\xFF"));
        $this->assertTrue(mb_check_encoding(TypedAmount::refusal("45\xFF"), 'UTF-8'));
    }

    /**
     * Without PCRE's JIT, trimming costs the square of the spaces inside,
     * and a form field has no length limit: a text no amount can be is
     * refused before any pattern reads it, even one that would trim to 45.
     */
    public function testATextTooLongToBeAnAmountIsRefusedUnread(): void
    {
        $long = str_repeat(' ', 100) . '45';

        $this->assertNull(TypedAmount::cents($long));
        $this->assertSame(
            'Le montant « 45 » n\'est pas lisible : écrivez-le comme 1234,56.',
            TypedAmount::refusal($long)
        );
        $this->assertSame(4500, TypedAmount::cents(str_repeat(' ', 98) . '45'));
    }

    public function testAMachinesAmountTakesNeitherSpaceNorEuroSign(): void
    {
        $this->assertSame(123456, TypedAmount::bareCents('1.234,56'));
        $this->assertSame(-3598, TypedAmount::bareCents('-35.98'));
        $this->assertNull(TypedAmount::bareCents('1 234,56'));
        $this->assertNull(TypedAmount::bareCents('35,98 €'));
        $this->assertNull(TypedAmount::bareCents("35,98\n"));
    }
}
