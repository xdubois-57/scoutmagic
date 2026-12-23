<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental\Ai;

use Modules\Rental\Ai\BookingFile;
use Modules\Rental\Ai\FactState;
use Modules\Rental\Ai\MissingTopic;
use Modules\Rental\Booking\BookingMilestones;
use PHPUnit\Framework\TestCase;

/**
 * What the model is told of a booking when asked what is left to ask
 * (#2002): states, never the renter's identity, and the rule its answer is
 * held to.
 */
class BookingFileTest extends TestCase
{
    public function testTheFileSaysWhatTheSiteKnowsWithoutSayingIt(): void
    {
        $text = BookingFiles::reportedCase()->text();

        foreach ([BookingFiles::NAME, BookingFiles::EMAIL, '495', 'Nulle Part', 'LOC-K7Q2M4'] as $leak) {
            $this->assertStringNotContainsString($leak, $text);
        }
        $this->assertStringContainsString('Nom du locataire : renseigné', $text);
        $this->assertStringContainsString('Téléphone du locataire : renseigné', $text);
        $this->assertStringContainsString('Coordonnées de facturation : renseigné', $text);
    }

    /** The reported case, as the model now reads it: every fact it lacked. */
    public function testTheReportedCaseTellsTheModelEverythingItLacked(): void
    {
        $text = BookingFiles::reportedCase()->text();

        $this->assertStringContainsString('Demande reçue le : 10/01/2027', $text);
        $this->assertStringContainsString('arrivée à 16:00, départ à 11:00', $text);
        $this->assertStringContainsString('Personnes annoncées : 20', $text);
        $this->assertStringContainsString('Type d\'organisation : Mouvement de jeunesse', $text);
        $this->assertStringContainsString('acceptées par le locataire le 10/01/2027', $text);
        $this->assertMatchesRegularExpression('/Contrat contresigné[^\n]* : fait/u', $text);
        $this->assertMatchesRegularExpression('/Acompte[^\n]* : à venir/u', $text);
        $this->assertMatchesRegularExpression('/Prochaine étape : Acompte/u', $text);
    }

    /** Steps by their name and state: never the amounts or dates the dashboard shows beside them. */
    public function testTheStepsGoWithoutTheirDetails(): void
    {
        $booking = BookingFiles::booking();
        $file = BookingFile::of(
            $booking,
            'Local',
            null,
            null,
            null,
            false,
            FactState::PRESENT,
            BookingFiles::countersignedAwaitingTheDeposit($booking)
        );

        // The signed copy's date is a detail of « Dates bloquées fermement », a state.
        $this->assertStringNotContainsString('20/01/2027', $file->text());
        $this->assertStringNotContainsString('Dates bloquées', $file->text());
    }

    public function testAStepNotApplicableIsSaidSo(): void
    {
        $booking = BookingFiles::booking();
        $milestones = BookingMilestones::for($booking, new \DateTimeImmutable('2027-01-25'), [
            BookingMilestones::CONTRACT_GENERATED => true,
        ]);

        $text = BookingFile::of($booking, 'Local', null, null, null, false, FactState::PRESENT, $milestones)->text();

        $this->assertMatchesRegularExpression('/Caution[^\n]* : sans objet/u', $text);
    }

    public function testStepsThatCouldNotBeReadAreUnknownNotMissing(): void
    {
        $file = BookingFile::of(BookingFiles::booking(), 'Local', null, null, null, false, FactState::UNKNOWN, null);

        $this->assertStringContainsString('Étapes du dossier : inconnues.', $file->text());
        $this->assertStringContainsString('Coordonnées de facturation : inconnu', $file->text());
        $this->assertFalse($file->lets(MissingTopic::BILLING));
    }

    public function testNoAcceptanceOnRecordIsNotSaidToBeARefusal(): void
    {
        $file = BookingFiles::reportedCase(BookingFiles::booking(['conditionsAcceptedAt' => null]));

        $this->assertStringContainsString('aucune acceptation enregistrée par le site', $file->text());
        $this->assertFalse($file->lets(MissingTopic::CONDITIONS));
    }

    public function testOnlyAFieldTheBookingLacksMayBeAsked(): void
    {
        $file = BookingFiles::reportedCase(BookingFiles::booking(['renterPhone' => null, 'estimatedPersons' => null]));

        $this->assertTrue($file->lets(MissingTopic::PHONE));
        $this->assertTrue($file->lets(MissingTopic::PERSONS));
        foreach ([MissingTopic::NAME, MissingTopic::EMAIL, MissingTopic::ORGANISATION, MissingTopic::BILLING,
            MissingTopic::DATES, MissingTopic::HOURS, MissingTopic::CATEGORY, MissingTopic::PURPOSE] as $known) {
            $this->assertFalse($file->lets($known), $known->value);
        }
        $this->assertStringContainsString('Personnes annoncées : non renseigné', $file->text());
    }

    public function testAStepIsNeverAskedOfTheRenter(): void
    {
        $file = BookingFile::of(BookingFiles::booking(), 'Local', null, null, null, true, FactState::ABSENT, null);

        foreach (MissingTopic::cases() as $topic) {
            if ($topic->isStep()) {
                $this->assertFalse($file->lets($topic), $topic->value);
            }
        }
        $this->assertTrue($file->lets(MissingTopic::OTHER));
    }

    public function testATypeOfOrganisationIsNotAskedOnAnAssetThatPricesWithoutOne(): void
    {
        $booking = BookingFiles::booking(['renterCategoryId' => null]);

        $without = BookingFile::of($booking, 'Local', null, null, null, false, FactState::PRESENT, null);
        $with = BookingFile::of($booking, 'Local', null, null, null, true, FactState::PRESENT, null);

        $this->assertSame(FactState::NOT_APPLICABLE, $without->state(MissingTopic::CATEGORY));
        $this->assertFalse($without->lets(MissingTopic::CATEGORY));
        $this->assertTrue($with->lets(MissingTopic::CATEGORY));
    }

    /** A category deleted since the booking named it was chosen: unknown, never asked. */
    public function testACategoryTheAssetNoLongerHasIsUnknownNotMissing(): void
    {
        $file = BookingFile::of(BookingFiles::booking(), 'Local', null, null, null, true, FactState::PRESENT, null);

        $this->assertSame(FactState::UNKNOWN, $file->state(MissingTopic::CATEGORY));
        $this->assertFalse($file->lets(MissingTopic::CATEGORY));
        $this->assertStringContainsString('Type d\'organisation : inconnu', $file->text());
    }

    /** An asset that fixes one hour leaves the other to ask. */
    public function testHoursAreKnownOnlyWhenTheAssetFixesBoth(): void
    {
        $booking = BookingFiles::booking();
        $both = BookingFile::of($booking, 'Local', '16:00', '11:00', null, false, FactState::PRESENT, null);
        $arrival = BookingFile::of($booking, 'Local', '16:00', null, null, false, FactState::PRESENT, null);
        $departure = BookingFile::of($booking, 'Local', null, '11:00', null, false, FactState::PRESENT, null);

        $this->assertFalse($both->lets(MissingTopic::HOURS));
        $this->assertTrue($arrival->lets(MissingTopic::HOURS));
        $this->assertTrue($departure->lets(MissingTopic::HOURS));
        $this->assertStringContainsString('fixées par le bien : arrivée à 16:00', $arrival->text());
    }

    public function testHoursTheAssetDoesNotFixMayBeAsked(): void
    {
        $file = BookingFile::of(BookingFiles::booking(), 'Local', null, ' ', null, false, FactState::PRESENT, null);

        $this->assertTrue($file->lets(MissingTopic::HOURS));
        $this->assertStringContainsString('fixées par le bien : non renseigné', $file->text());
    }

    /**
     * The renter's words are masked and come last, bounded: however long
     * they wrote, the facts before them reach the model whole.
     */
    public function testTheRentersWordsAreMaskedBoundedAndLast(): void
    {
        $comment = 'Je suis ' . BookingFiles::NAME . ', joignable au 0495 11 22 33. '
            . str_repeat('bla ', 1000) . 'FIN';
        $text = BookingFiles::reportedCase(BookingFiles::booking(['renterComment' => $comment]))->text();

        $this->assertStringNotContainsString(BookingFiles::NAME, $text);
        $this->assertStringContainsString('[téléphone]', $text);
        $this->assertStringNotContainsString('FIN', $text);
        $this->assertStringEndsWith('[…]', $text);
        $this->assertLessThan(4000, mb_strlen($text));
        $this->assertLessThan(strpos($text, 'Message du locataire'), strpos($text, 'Prochaine étape'));
    }
}
