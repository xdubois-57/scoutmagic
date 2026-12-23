<?php

declare(strict_types=1);

namespace Tests\Core\Member;

use Core\Member\NameDobKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The two keys of « the same person » (issue #2029): the exact one, whose
 * stored indexes must never change, and the one that ignores the spelling.
 */
class NameDobKeyTest extends TestCase
{
    private const DOB = '2015-03-04';

    public function testTheExactKeyFoldsCaseAndSpacingAndKeepsTheAccents(): void
    {
        $this->assertSame('dupont|léa|2015-03-04', NameDobKey::normalize(' DUPONT ', 'LÉA', ' 2015-03-04 '));
        $this->assertNotSame(
            NameDobKey::normalize('Dupont', 'Léa', self::DOB),
            NameDobKey::normalize('Dupont', 'Lea', self::DOB)
        );
    }

    #[DataProvider('spellings')]
    public function testTheSpellingKeyIgnoresAccentsHyphensApostrophesAndSpaces(string $last, string $first): void
    {
        $this->assertSame('dupont|lea|2015-03-04', NameDobKey::spelling($last, $first, self::DOB));
    }

    /** @return array<string, array{string, string}> */
    public static function spellings(): array
    {
        return [
            'as registered' => ['Dupont', 'Léa'],
            'capitals' => ['DUPONT', 'LÉA'],
            'no accent' => ['Dupont', 'Lea'],
            'a decomposed accent' => ['Dupont', "Le\u{0301}a"],
            'a hyphen' => ['Du-pont', 'Léa'],
            'an apostrophe' => ["D'upont", 'Léa'],
            'a typographic apostrophe' => ['D’upont', 'Léa'],
            'spaces' => [' Du  pont ', "Lé\u{00A0}a"],
        ];
    }

    public function testAnotherPersonHasAnotherSpellingKey(): void
    {
        $key = NameDobKey::spelling('Dupont', 'Léa', self::DOB);

        $this->assertNotSame($key, NameDobKey::spelling('Dupont', 'Léa Marie', self::DOB));
        $this->assertNotSame($key, NameDobKey::spelling('Dupont', 'Léa', '2015-03-05'));
        $this->assertNotSame($key, NameDobKey::spelling('Léa', 'Dupont', self::DOB));
        // The two halves stay apart: a space moved across them is another name.
        $this->assertNotSame($key, NameDobKey::spelling('Dupontl', 'éa', self::DOB));
    }

    /** Two names without a letter never meet on an empty key; other scripts keep their letters. */
    public function testANameIsNeverReducedToNothing(): void
    {
        $this->assertNotSame(NameDobKey::spelling('-', 'A', self::DOB), NameDobKey::spelling('?', 'A', self::DOB));
        $this->assertNotSame(NameDobKey::spelling('Νίκος', 'A', self::DOB), NameDobKey::spelling('Άννα', 'A', self::DOB));
    }
}
