<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental\Ai;

use Modules\Rental\Ai\MissingInformation;
use PHPUnit\Framework\TestCase;

/**
 * The model's answer held to the booking (#2002): a point on something the
 * site has, or on a step it follows, never reaches the screen — whatever
 * the model wrote.
 */
class MissingInformationTest extends TestCase
{
    /** @param list<array{topic: string, text: string}> $points */
    private static function answer(array $points): string
    {
        return (string) json_encode(['points' => $points], JSON_UNESCAPED_UNICODE);
    }

    /**
     * The reported case: the model asks again for the name, the contact
     * details, the date of the request, the hours and the deposit, and
     * says the house rules were not accepted. None of it survives.
     */
    public function testTheReportedCaseAsksTheRenterNothingTheFileAlreadyHas(): void
    {
        $found = MissingInformation::fromAnswer(self::answer([
            ['topic' => 'name', 'text' => 'Quel est votre nom ?'],
            ['topic' => 'phone', 'text' => 'Quel est votre numéro de téléphone ?'],
            ['topic' => 'email', 'text' => 'Quelle est votre adresse e-mail ?'],
            ['topic' => 'request_date', 'text' => 'Quand avez-vous fait la demande ?'],
            ['topic' => 'hours', 'text' => 'À quelle heure arriverez-vous ?'],
            ['topic' => 'security_deposit', 'text' => 'Quel est le montant de la caution ?'],
            ['topic' => 'conditions', 'text' => 'Avez-vous accepté le règlement intérieur ?'],
            ['topic' => 'payment', 'text' => "Avez-vous versé l'acompte ?"],
            ['topic' => 'contract', 'text' => 'Avez-vous signé le contrat ?'],
        ]), BookingFiles::reportedCase());

        $this->assertFalse($found->failed);
        $this->assertTrue($found->isNone());
        $this->assertSame([], $found->items);
        $this->assertSame('', $found->draft());
    }

    public function testAFieldTheBookingLacksAndAQuestionOfSubstanceAreKept(): void
    {
        $file = BookingFiles::reportedCase(BookingFiles::booking(['estimatedPersons' => null]));

        $found = MissingInformation::fromAnswer(self::answer([
            ['topic' => 'persons', 'text' => 'Combien de personnes serez-vous ?'],
            ['topic' => 'other', 'text' => 'Prévoyez-vous de faire un feu de camp ?'],
            ['topic' => 'name', 'text' => 'Quel est votre nom ?'],
        ]), $file);

        $this->assertSame(
            ['Combien de personnes serez-vous ?', 'Prévoyez-vous de faire un feu de camp ?'],
            $found->items
        );
        $this->assertStringContainsString('- Prévoyez-vous de faire un feu de camp ?', $found->draft());
        $this->assertStringStartsWith('Bonjour,', $found->draft());
    }

    public function testAnEmptyListIsAnAnswerThatNothingIsLeftToAsk(): void
    {
        $found = MissingInformation::fromAnswer('{"points": []}', BookingFiles::reportedCase());

        $this->assertFalse($found->failed);
        $this->assertTrue($found->isNone());
    }

    /** No answer, or one not of the shape asked for, is a failure — never « nothing is missing ». */
    public function testNoAnswerOrAMalformedOneIsAFailureNotACompleteFile(): void
    {
        foreach ([null, '', 'Le nombre de nuits', '{"points": "aucun"}', '{"items": []}', '[1, 2]',
            '{"points": {"a": {"topic": "other", "text": "x"}}}'] as $answer) {
            $found = MissingInformation::fromAnswer($answer, BookingFiles::reportedCase());

            $this->assertTrue($found->failed, var_export($answer, true));
            $this->assertFalse($found->isNone(), var_export($answer, true));
        }
    }

    /**
     * Points none of which has the shape asked for are an answer nobody can
     * read — a failure; points the booking rules out are an answer — none.
     */
    public function testOnlyMalformedPointsAreAFailureAndRuledOutOnesAreNone(): void
    {
        foreach (['{"points": [null]}', '{"points": [{"topic": "other"}]}',
            '{"points": [{"topic": "iban", "text": "Votre IBAN ?"}, {"topic": "other", "text": " "}]}'] as $answer) {
            $this->assertTrue(MissingInformation::fromAnswer($answer, BookingFiles::reportedCase())->failed, $answer);
        }

        $ruledOut = MissingInformation::fromAnswer(
            self::answer([['topic' => 'name', 'text' => 'Votre nom ?']]),
            BookingFiles::reportedCase()
        );
        $this->assertTrue($ruledOut->isNone());
    }

    public function testTwoQuestionsInOnePointAreTwoPoints(): void
    {
        $found = MissingInformation::fromAnswer(
            self::answer([['topic' => 'other', 'text' => 'Faut-il des draps ? Faut-il des essuies ?']]),
            BookingFiles::reportedCase()
        );

        $this->assertSame(['Faut-il des draps ?', 'Faut-il des essuies ?'], $found->items);
    }

    public function testTwoPointsCutToTheSameTextAreOne(): void
    {
        $prefix = 'Q' . str_repeat('x', MissingInformation::MAX_POINT_LENGTH);
        $found = MissingInformation::fromAnswer(self::answer([
            ['topic' => 'other', 'text' => $prefix . 'A'],
            ['topic' => 'other', 'text' => $prefix . 'B'],
        ]), BookingFiles::reportedCase());

        $this->assertCount(1, $found->items);
    }

    public function testAnAnswerInACodeFenceIsStillRead(): void
    {
        $found = MissingInformation::fromAnswer(
            "```json\n" . self::answer([['topic' => 'other', 'text' => 'Des draps ?']]) . "\n```",
            BookingFiles::reportedCase()
        );

        $this->assertSame(['Des draps ?'], $found->items);
    }

    public function testAPointWithAnUnknownCodeOrNoTextIsDropped(): void
    {
        $found = MissingInformation::fromAnswer((string) json_encode(['points' => [
            ['topic' => 'iban', 'text' => 'Quel est votre IBAN ?'],
            ['topic' => 'other', 'text' => '   '],
            ['topic' => 'other'],
            'Une ligne seule',
            ['topic' => 'other', 'text' => ['liste']],
            ['topic' => ' other ', 'text' => "- Faut-il\nprévoir   des draps ?"],
        ]]), BookingFiles::reportedCase());

        $this->assertSame(['Faut-il prévoir des draps ?'], $found->items);
    }

    public function testThePointsAreFewOneSentenceEachAndNeverTwice(): void
    {
        $points = [['topic' => 'other', 'text' => 'Des draps ?'], ['topic' => 'other', 'text' => 'des DRAPS ?']];
        for ($index = 1; $index <= 10; $index++) {
            $points[] = ['topic' => 'other', 'text' => 'Question ' . $index . ' ' . str_repeat('x', 400)];
        }

        $found = MissingInformation::fromAnswer(self::answer($points), BookingFiles::reportedCase());

        $this->assertCount(MissingInformation::MAX_POINTS, $found->items);
        $this->assertSame('Des draps ?', $found->items[0]);
        $this->assertStringStartsWith('Question 1 ', $found->items[1]);
        $this->assertSame(MissingInformation::MAX_POINT_LENGTH, mb_strlen($found->items[1]));
    }

    public function testTheNextStepIsCarriedAsTheSiteWroteIt(): void
    {
        $found = MissingInformation::fromAnswer('{"points": []}', BookingFiles::reportedCase())
            ->withNextStep("En attente de l'acompte.");

        $this->assertSame("En attente de l'acompte.", $found->nextStep);
        $this->assertTrue($found->isNone());
    }
}
