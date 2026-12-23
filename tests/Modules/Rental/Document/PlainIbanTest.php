<?php

declare(strict_types=1);

namespace Tests\Modules\Rental\Document;

use Modules\Rental\Document\PlainIban;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PlainIbanTest extends TestCase
{
    /** @return iterable<string, array{string, list<string>}> */
    public static function texts(): iterable
    {
        yield 'spaced' => ['<p>BE68 5390 0754 7034</p>', ['BE68539007547034']];
        yield 'compact, lower case' => ['be68539007547034', ['BE68539007547034']];
        yield 'dots and hyphens' => ['BE68.5390-0754.7034', ['BE68539007547034']];
        yield 'non-breaking spaces' => ['BE68&nbsp;5390&nbsp;0754&nbsp;7034', ['BE68539007547034']];
        yield 'cut by markup' => ['BE68 <strong>5390</strong> 0754 7034', ['BE68539007547034']];
        yield 'followed by words' => ['FR14 2004 1010 0505 0001 3M02 606 au nom', ['FR1420041010050500013M02606']];
        yield 'two of them' => [
            '<p>BE68 5390 0754 7034</p><p>BE71 0961 2345 6769</p>',
            ['BE68539007547034', 'BE71096123456769'],
        ];
        yield 'broken over two source lines' => ["<p>BE68\n5390 0754 7034</p>", ['BE68539007547034']];
        yield 'soft hyphens and joiners' => ['BE68&shy;5390&zwnj;0754&#8288;7034', ['BE68539007547034']];
        yield 'a soft hyphen inside the country code' => ['B&shy;E68 5390 0754 7034', ['BE68539007547034']];
        yield 'a Turkish one' => ['TR33 0006 1005 1978 6457 8413 26', ['TR330006100519786457841326']];
        yield 'wrong checksum' => ['BE68 5390 0754 7035', []];
        yield 'a phone number and a reference' => ['+32 495 11 22 33, réf. LOC-K7Q2M4', []];
        yield 'the keyword' => ['{{ iban }}', []];
    }

    /** @param list<string> $expected */
    #[DataProvider('texts')]
    public function testFindsTheIbansWrittenInClear(string $html, array $expected): void
    {
        $this->assertSame($expected, PlainIban::foundIn($html));
    }

    public function testTheAccountsOwnIbanIsNotAnother(): void
    {
        $this->assertFalse(PlainIban::statesAnotherThan('BE68 5390 0754 7034', 'BE68 5390 0754 7034'));
        $this->assertTrue(PlainIban::statesAnotherThan('BE68 5390 0754 7034', null));
    }
}
