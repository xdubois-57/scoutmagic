<?php

declare(strict_types=1);

namespace Tests\Core\Service;

use Core\Service\TextNormalizerService;
use PHPUnit\Framework\TestCase;

class TextNormalizerServiceTest extends TestCase
{
    /**
     * @dataProvider nameProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('nameProvider')]
    public function testNormalizeName(string $input, string $expected): void
    {
        $this->assertSame($expected, TextNormalizerService::normalizeName($input));
    }

    /** @return array<string, array{string, string}> */
    public static function nameProvider(): array
    {
        return [
            'all caps simple' => ['DUPONT', 'Dupont'],
            'all lowercase' => ['jean dupont', 'Jean Dupont'],
            'mixed case' => ['jEaN dUpOnT', 'Jean Dupont'],
            'particle van den' => ['VAN DEN BERG', 'Van den Berg'],
            'particle de' => ['DE SMET', 'De Smet'],
            'particle de la mid' => ['MARIE DE LA CROIX', 'Marie de la Croix'],
            'first word particle capitalized' => ['de smet', 'De Smet'],
            'hyphenated first name' => ['JEAN-PHILIPPE', 'Jean-Philippe'],
            'apostrophe' => ["D'HONDT", "D'Hondt"],
            'apostrophe mid lowercased only for particle' => ["JEAN D'ARC", "Jean D'Arc"],
            'collapse spaces' => ['  van   der   meer ', 'Van der Meer'],
            'empty' => ['', ''],
            'accented' => ['NOËL', 'Noël'],
        ];
    }

    /**
     * @dataProvider totemProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('totemProvider')]
    public function testNormalizeTotem(string $input, string $expected): void
    {
        $this->assertSame($expected, TextNormalizerService::normalizeTotem($input));
    }

    /** @return array<string, array{string, string}> */
    public static function totemProvider(): array
    {
        return [
            'all caps two words' => ['RENARD ESPIÈGLE', 'Renard espiègle'],
            'lowercase' => ['renard', 'Renard'],
            'mixed' => ['ReNaRd', 'Renard'],
            'collapse and trim' => ['  loup   agile  ', 'Loup agile'],
            'empty' => ['', ''],
        ];
    }

    /**
     * @dataProvider phoneProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('phoneProvider')]
    public function testNormalizePhone(string $input, string $expected): void
    {
        $this->assertSame($expected, TextNormalizerService::normalizePhone($input));
    }

    /** @return array<string, array{string, string}> */
    public static function phoneProvider(): array
    {
        return [
            'mobile with 0 and spaces' => ['0476 12 34 56', '+32 476 12 34 56'],
            'mobile no separators' => ['0476123456', '+32 476 12 34 56'],
            'mobile already international' => ['+32 476 12 34 56', '+32 476 12 34 56'],
            'mobile with dots' => ['0476.12.34.56', '+32 476 12 34 56'],
            'mobile with slash' => ['0476/12.34.56', '+32 476 12 34 56'],
            'mobile starting 32 no plus' => ['32476123456', '+32 476 12 34 56'],
            'brussels landline' => ['02 345 67 89', '+32 2 345 67 89'],
            'namur landline 2-digit' => ['081 22 33 44', '+32 81 22 33 44'],
            'antwerp landline 1-digit' => ['03 123 45 67', '+32 3 123 45 67'],
            'foreign number' => ['+33 1 23 45 67 89', '+33 1 23 45 67 89'],
            'foreign number with 00' => ['0033 6 12 34 56 78', '+33 6 12 34 56 78'],
            'three-digit country code' => ['+352 691 123 456', '+352 691 123 456'],
            'empty' => ['', ''],
            'only separators' => ['--/--', ''],
            // #1474: not one number → as typed, never reinterpreted.
            'two numbers' => ['0475 12 34 56 ou 02 123 45 67', '0475 12 34 56 ou 02 123 45 67'],
            'number with a note, trimmed' => ['  +33 6 12 34 56 78 (après 18h) ', '+33 6 12 34 56 78 (après 18h)'],
            'incomplete number' => ['081/12.34', '081/12.34'],
        ];
    }

    /**
     * @dataProvider addressProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('addressProvider')]
    public function testNormalizeAddress(string $input, string $expected): void
    {
        $this->assertSame($expected, TextNormalizerService::normalizeAddress($input));
    }

    /** @return array<string, array{string, string}> */
    public static function addressProvider(): array
    {
        return [
            'street with particle' => ['RUE DE LA STATION', 'Rue de la Station'],
            'avenue' => ['AVENUE LOUISE', 'Avenue Louise'],
            'chaussee accented' => ['CHAUSSÉE DE WATERLOO', 'Chaussée de Waterloo'],
            'keeps house number' => ['RUE DU MOULIN 12', 'Rue du Moulin 12'],
            'keeps postal code and city' => ['PLACE VERTE 1000 BRUXELLES', 'Place Verte 1000 Bruxelles'],
            'alphanumeric number kept' => ['RUE HAUTE 12A', 'Rue Haute 12A'],
            'leading number moved after street with postal/city' => ['12 RUE DE LA PAIX, 1000 BRUXELLES', 'Rue de la Paix 12, 1000 Bruxelles'],
            'leading number moved after street with postal, no comma' => ['12 RUE DE LA PAIX 1000 BRUXELLES', 'Rue de la Paix 12 1000 Bruxelles'],
            'leading number moved to the end when street stands alone' => ['12 RUE DE LA PAIX', 'Rue de la Paix 12'],
            'leading alphanumeric number moved after street' => ['12A RUE HAUTE, 1000 BRUXELLES', 'Rue Haute 12A, 1000 Bruxelles'],
            'bare leading number with no street left untouched' => ['12', '12'],
            'empty' => ['', ''],
        ];
    }

    // ── fold() ──────────────────────────────────────────────────────────

    /**
     * @dataProvider foldProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('foldProvider')]
    public function testFold(?string $raw, string $expected): void
    {
        $this->assertSame($expected, TextNormalizerService::fold($raw));
    }

    /** @return array<string, array{?string, string}> */
    public static function foldProvider(): array
    {
        return [
            'null' => [null, ''],
            'blank' => ['   ', ''],
            'lowercases and trims' => ['  Domaine DE Mozet ', 'domaine de mozet'],
            'strips accents' => ['Deuxième étape', 'deuxieme etape'],
            'middle dot is not a word' => ['Candidat·e Animateur', 'candidat e animateur'],
            'hyphen reads as a space' => ['CANDIDAT-ANIMATEUR', 'candidat animateur'],
            'parenthesis collapses' => ['Ferme du Moulin (asbl)', 'ferme du moulin asbl'],
            'ligatures expand' => ['Cœur & Sœur', 'coeur soeur'],
            'eszett expands' => ['Straße', 'strasse'],
            'digits survive' => ['POST2015', 'post2015'],
            'runs collapse to one space' => ["A --  B\u{a0}C", 'a b c'],
        ];
    }

    /**
     * The whole reason the explicit map exists rather than
     * iconv('ASCII//TRANSLIT'), whose output depends on the C library and
     * the locale: the same input must fold the same way on every host.
     */
    public function testFoldNeverEmitsPunctuationForAnAccentedLetter(): void
    {
        $this->assertSame('eeae', TextNormalizerService::fold('ÉÈÆ'));
    }

    /**
     * The accent half of fold() alone: punctuation, spaces and case are left
     * as they are, and a ligature folds by the map, which `Normalizer` would
     * not decompose anyway.
     */
    public function testWithoutAccentsFoldsOnlyTheAccents(): void
    {
        $this->assertSame("rue de l'eglise _oeuvre-3", TextNormalizerService::withoutAccents("rue de l'église _œuvre-3"));
    }

    /** A decomposed accent (letter + combining mark) needs no ext-intl to go. */
    public function testWithoutAccentsDropsCombiningMarks(): void
    {
        $this->assertSame('eglise', TextNormalizerService::withoutAccents("e\u{0301}glise"));
    }

    /** Two spellings of one place fold together — the duplicate detector's job. */
    public function testTwoSpellingsOfOnePlaceFoldTogether(): void
    {
        $this->assertSame(
            TextNormalizerService::fold('Domaine de Mozet'),
            TextNormalizerService::fold('DOMAINE-DE-MOZET  ')
        );
    }

    /** #1894: a place's key keeps every script, where fold() keeps a-z. */
    public function testPlaceKeyKeepsNonLatinLettersAndFoldsTheRest(): void
    {
        $this->assertSame('', TextNormalizerService::fold('Αθήνα'));
        $this->assertSame('αθηνα', TextNormalizerService::placeKey('  ΑΘΉΝΑ '));
        $this->assertNotSame(TextNormalizerService::placeKey('Αθήνα'), TextNormalizerService::placeKey('Σπάρτη'));
        $this->assertSame(TextNormalizerService::placeKey('Les Marnières (Ohain)'), TextNormalizerService::placeKey('les marnieres - ohain'));
    }

    /**
     * Without ext-intl the explicit map is all there is (#2029): it must
     * fold every accented Latin-1 and Latin Extended-A letter, and the
     * Romanian comma-below ones, exactly as `Normalizer` would.
     */
    public function testTheAccentMapAloneFoldsWhatNormalizerFolds(): void
    {
        if (!class_exists(\Normalizer::class)) {
            $this->markTestSkipped('ext-intl gives the reference to compare with.');
        }
        $map = (new \ReflectionClassConstant(TextNormalizerService::class, 'FOLD'))->getValue();
        $this->assertIsArray($map);

        foreach ([...range(0x00E0, 0x017F), 0x0219, 0x021B] as $code) {
            $letter = mb_chr($code, 'UTF-8');
            if (mb_strtolower($letter, 'UTF-8') !== $letter) {
                continue;
            }
            $base = preg_replace('/\p{Mn}+/u', '', (string) \Normalizer::normalize($letter, \Normalizer::FORM_D));
            if (is_string($base) && $base !== $letter && preg_match('/^[a-z]$/', $base) === 1) {
                $this->assertSame($base, $map[$letter] ?? null, "« {$letter} » is not in the map.");
            }
        }
    }
}
