<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Finance\Service;

use Modules\Finance\Service\EuroAmount;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What the « Solde après ce relevé » field reads; the file's own shapes are BnpParserTest's. */
final class EuroAmountTest extends TestCase
{
    /** @return array<string, array{string, ?float}> */
    public static function typed(): array
    {
        return [
            'plain' => ['1234,56', 1234.56],
            'thousands dot' => ['1.234,56', 1234.56],
            'thousands space' => ['1 234,56 €', 1234.56],
            'narrow no-break space' => ["1\u{202F}234,56\u{00A0}€", 1234.56],
            'decimal point' => ['1234.56', 1234.56],
            'negative' => ['-12,5', -12.5],
            'whole' => ['0', 0.0],
            'thousands spaces, no cents' => ['1 234 567', 1234567.0],
            'a euro sign inside' => ['12€34', null],
            'a space in the cents' => ['1,2 3', null],
            'groups that are not of three' => ['12 34', null],
            'ambiguous' => ['1.234', null],
            'a word' => ['mille', null],
            'exponent' => ['1e3', null],
            'beyond the column' => ['99999999999,00', null],
        ];
    }

    #[DataProvider('typed')]
    public function testATypedAmountIsReadOrRefusedNeverGuessed(string $raw, ?float $expected): void
    {
        $this->assertSame($expected, EuroAmount::parseTyped($raw));
    }

    public function testAFilesAmountTakesNoSpaceInside(): void
    {
        $this->assertNull(EuroAmount::parse('1 234,56'));
    }
}
