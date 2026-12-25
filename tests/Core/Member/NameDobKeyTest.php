<?php

declare(strict_types=1);

namespace Tests\Core\Member;

use Core\Member\NameDobKey;
use Core\Service\TextNormalizerService;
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

    /**
     * Latin letters with no decomposition (issue #2076): neither the maps
     * nor `Normalizer` reached them, so « Michał » passed for another child
     * than « Michal ». Read through the map alone as well, which is all a
     * host without ext-intl has.
     */
    #[DataProvider('lettersWithoutDecomposition')]
    public function testLettersWithoutADecompositionMeetTheirPlainForm(string $typed, string $plain): void
    {
        $this->assertSame(
            NameDobKey::spelling('Nom', $plain, self::DOB),
            NameDobKey::spelling('Nom', $typed, self::DOB)
        );
        $this->assertSame(
            NameDobKey::spelling($plain, 'Prénom', self::DOB),
            NameDobKey::spelling(mb_strtoupper($typed, 'UTF-8'), 'Prénom', self::DOB)
        );
        $map = (new \ReflectionClassConstant(NameDobKey::class, 'NO_DECOMPOSITION'))->getValue();
        $this->assertIsArray($map);
        $folded = strtr(mb_strtolower($typed, 'UTF-8'), $map);
        $this->assertSame([], array_intersect(mb_str_split($folded, 1, 'UTF-8'), array_keys($map)));
    }

    /** @return array<string, array{string, string}> */
    public static function lettersWithoutDecomposition(): array
    {
        return [
            'ł' => ['Michał', 'Michal'],
            'Ł' => ['Łukasz', 'Lukasz'],
            'ı' => ['Yıldız', 'Yildiz'],
            'đ' => ['Đorđević', 'Dordevic'],
            'þ' => ['Þór', 'Thor'],
            'ð' => ['Guðrún', 'Gudrun'],
            // Each letter of the map has its pair, so none can leave it
            // unnoticed (audit review of #2083).
            'ħ' => ['Ħamrun', 'Hamrun'],
            'ŧ' => ['Ŧomas', 'Tomas'],
            'ŀ' => ['Paŀlarès', 'Pallarès'],
        ];
    }

    /** The map holds only letters `Normalizer` cannot reach: none decomposes. */
    public function testTheLettersWithoutDecompositionHaveNone(): void
    {
        if (!class_exists(\Normalizer::class)) {
            $this->markTestSkipped('ext-intl gives the reference to compare with.');
        }
        $map = (new \ReflectionClassConstant(NameDobKey::class, 'NO_DECOMPOSITION'))->getValue();
        $this->assertIsArray($map);
        foreach (array_keys($map) as $letter) {
            $this->assertSame($letter, \Normalizer::normalize((string) $letter, \Normalizer::FORM_D));
        }
    }

    /** What #2029 already brought together still is (issue #2076). */
    public function testThePairsAlreadyBroughtTogetherStillAre(): void
    {
        $pairs = [['Léa', 'Lea'], ['Müller', 'Muller'], ['Søren', 'Soren'], ['Straße', 'Strasse'], ['Æsa', 'Aesa']];
        foreach ($pairs as [$typed, $plain]) {
            $this->assertSame(
                NameDobKey::spelling('Nom', $plain, self::DOB),
                NameDobKey::spelling('Nom', $typed, self::DOB),
                $typed
            );
        }
        // The exact key keeps every letter, these included.
        $this->assertNotSame(
            NameDobKey::normalize('Nom', 'Michal', self::DOB),
            NameDobKey::normalize('Nom', 'Michał', self::DOB)
        );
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

    /**
     * Without ext-intl the two maps are all there is (#2029): they must
     * fold every accented Latin-1 and Latin Extended-A letter, and the
     * Romanian comma-below ones, exactly as `Normalizer` would.
     */
    public function testTheAccentMapsAloneFoldWhatNormalizerFolds(): void
    {
        if (!class_exists(\Normalizer::class)) {
            $this->markTestSkipped('ext-intl gives the reference to compare with.');
        }
        $shared = (new \ReflectionClassConstant(TextNormalizerService::class, 'FOLD'))->getValue();
        $more = (new \ReflectionClassConstant(NameDobKey::class, 'MORE_ACCENTS'))->getValue();
        $this->assertIsArray($shared);
        $this->assertIsArray($more);
        $map = $shared + $more;

        foreach ([...range(0x00E0, 0x017F), 0x0219, 0x021B] as $code) {
            $letter = mb_chr($code, 'UTF-8');
            if (mb_strtolower($letter, 'UTF-8') !== $letter) {
                continue;
            }
            $base = preg_replace('/\p{Mn}+/u', '', (string) \Normalizer::normalize($letter, \Normalizer::FORM_D));
            if (is_string($base) && $base !== $letter && preg_match('/^[a-z]$/', $base) === 1) {
                $this->assertSame($base, $map[$letter] ?? null, "« {$letter} » is in neither map.");
            }
        }
    }
}
