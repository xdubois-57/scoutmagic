<?php

declare(strict_types=1);

namespace Tests\Modules\Rental\Ai;

use Modules\Rental\Ai\ClarificationDraft;
use Modules\Rental\Ai\PersonalDataMask;
use Modules\Rental\Ai\ThreadTranscript;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What leaves the site for the AI provider (#1836): addresses and phone
 * numbers masked in free text, a thread cut to its recent end, a draft
 * composed from a list.
 */
class PersonalDataMaskTest extends TestCase
{
    public function testAnEmailAddressIsMasked(): void
    {
        $this->assertSame(
            'Écrivez à [adresse e-mail] svp.',
            PersonalDataMask::mask('Écrivez à jeanne.martin+loc@exemple.be svp.')
        );
    }

    /** @return array<string, array{string}> */
    public static function phones(): array
    {
        return [
            'international' => ['+32 495 11 22 33'],
            'slashes' => ['0495/11.22.33'],
            'landline' => ['02 123 45 67'],
            'dashes' => ['0495-11-22-33'],
            'brackets' => ['(0495) 11 22 33'],
        ];
    }

    #[DataProvider('phones')]
    public function testAPhoneNumberIsMasked(string $phone): void
    {
        $this->assertSame('Appelez [téléphone] demain.', PersonalDataMask::mask('Appelez ' . $phone . ' demain.'));
    }

    public function testADateAPriceAndAnIndexAreLeftAlone(): void
    {
        $text = 'Du 12/07/2028 au 19/07/2028, 450 euros, index 1234567, 25 personnes.';

        $this->assertSame($text, PersonalDataMask::mask($text));
    }

    public function testADashSeparatedRangeOfDatesIsLeftAlone(): void
    {
        $ranges = ['12/07/2028 - 19/07/2028', '12/07/2028-19/07/2028', '12/07 - 19/07', '12.07.28 - 19.07.28'];
        foreach ($ranges as $range) {
            $text = 'Nous louons du ' . $range . ' pour 25 personnes.';
            $this->assertSame($text, PersonalDataMask::mask($text), $range);
        }
    }

    public function testAPhoneNumberWrittenWithNonBreakingSpacesIsMasked(): void
    {
        foreach (["0495\u{00A0}11\u{00A0}22\u{00A0}33", "+32\u{202F}495\u{202F}11\u{202F}22\u{202F}33"] as $phone) {
            $this->assertSame('Appelez [téléphone] demain.', PersonalDataMask::mask('Appelez ' . $phone . ' demain.'));
        }
    }

    public function testATextWithNothingPersonalIsUnchanged(): void
    {
        $this->assertSame('', PersonalDataMask::mask(''));
        $this->assertSame('Nous venons à vingt.', PersonalDataMask::mask('Nous venons à vingt.'));
    }

    public function testTheRentersKnownNameIsReplacedWhereverAMessageRepeatsIt(): void
    {
        $text = PersonalDataMask::names(
            'Bonjour Jeanne Martin, merci. JEANNE confirme pour les Scouts de Nulle Part ; ma voisine Martine reste.',
            ['Jeanne Martin', 'Scouts de Nulle Part']
        );

        $this->assertStringNotContainsString('Jeanne', $text);
        $this->assertStringNotContainsString('Martin,', $text);
        $this->assertStringNotContainsString('Nulle Part', $text);
        $this->assertStringContainsString('Martine', $text);
        $this->assertStringContainsString('Bonjour [nom], merci.', $text);
    }

    public function testOrdinaryWordsOfAnOrganisationNameAreKeptWhenAlone(): void
    {
        $text = PersonalDataMask::names(
            'Nous venons les 3 jours, à part le samedi. Les Scouts de Nulle Part confirment.',
            ['Les Scouts de Nulle Part']
        );

        $this->assertStringContainsString('les 3 jours, à part le samedi', $text);
        $this->assertStringNotContainsString('Nulle', $text);
        $this->assertStringNotContainsString('Scouts', $text);
    }

    public function testAThreadNeverCarriesTheRentersName(): void
    {
        $text = ThreadTranscript::of([
            ['direction' => 'sent', 'at' => new \DateTimeImmutable('2028-03-02'), 'text' => 'Bonjour Jeanne Martin,'],
        ], ['Jeanne Martin']);

        $this->assertSame('Gestionnaire (02/03/2028) : Bonjour [nom],', $text);
    }

    // ── The thread ──────────────────────────────────────────────────────

    public function testAThreadReadsOldestFirstWithEverythingMasked(): void
    {
        $text = ThreadTranscript::of([
            ['direction' => 'sent', 'at' => new \DateTimeImmutable('2028-03-02'), 'text' => 'Voici le contrat.'],
            ['direction' => 'received', 'at' => new \DateTimeImmutable('2028-03-01'), 'text' => 'Mon mail : a@b.be, tél 0495 11 22 33'],
        ]);

        $this->assertLessThan(strpos($text, 'Voici le contrat'), strpos($text, 'Mon mail'));
        $this->assertStringContainsString('Locataire (01/03/2028)', $text);
        $this->assertStringContainsString('Gestionnaire (02/03/2028)', $text);
        $this->assertStringNotContainsString('a@b.be', $text);
        $this->assertStringNotContainsString('0495', $text);
    }

    public function testAThreadIsCutToItsMostRecentEightThousandCharacters(): void
    {
        $text = ThreadTranscript::of([
            ['direction' => 'received', 'at' => new \DateTimeImmutable('2028-03-01'), 'text' => 'PREMIER ' . str_repeat('a', 9000)],
            ['direction' => 'received', 'at' => new \DateTimeImmutable('2028-03-02'), 'text' => 'DERNIER'],
        ]);

        $this->assertSame(ThreadTranscript::MAX_CHARACTERS, mb_strlen($text));
        $this->assertStringEndsWith('DERNIER', $text);
        $this->assertStringNotContainsString('PREMIER', $text);
    }

    public function testAnEmptyMessageIsLeftOutOfTheThread(): void
    {
        $this->assertSame('', ThreadTranscript::of([
            ['direction' => 'received', 'at' => new \DateTimeImmutable('2028-03-01'), 'text' => '   '],
        ]));
    }

    // ── The draft ───────────────────────────────────────────────────────

    public function testTheModelsAnswerIsSplitIntoItsPointsWhateverTheBullets(): void
    {
        $this->assertSame(
            ['Le nombre de nuits', "L'objet du séjour", 'Un contact sur place'],
            ClarificationDraft::items("- Le nombre de nuits\n2. L'objet du séjour\n• Un contact sur place\n\n")
        );
    }

    public function testTheDraftListsEveryPointAndNamesNobody(): void
    {
        $message = ClarificationDraft::message(['Le nombre de nuits', "L'objet du séjour"]);

        $this->assertStringStartsWith('Bonjour,', $message);
        $this->assertStringContainsString("- Le nombre de nuits\n- L'objet du séjour", $message);
    }
}
