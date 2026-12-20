<?php

declare(strict_types=1);

namespace Tests\Core\Geo;

use Core\Geo\GeoPoint;
use Core\Geo\GeoPointException;
use Core\Geo\PointSubmission;
use PHPUnit\Framework\TestCase;

/**
 * What a form carrying the core's point picker meant (#1353): the carpool's
 * rules (#642, #692), now the core's so that every module reads its point
 * the same way.
 */
final class PointSubmissionTest extends TestCase
{
    private const ADDRESS = 'Rue des Grottes 12, Han';

    public function testAPointTypedWithoutTheScriptIsAHumansPoint(): void
    {
        $submission = PointSubmission::fromInput(['latitude' => '50,125', 'longitude' => '5.187'], self::ADDRESS);

        $this->assertSame('50.125000, 5.187000', $submission->point?->line());
        $this->assertTrue($submission->given);
        $this->assertFalse($submission->automatic);
        $this->assertFalse($submission->reset);
    }

    public function testAFormWithoutTheFieldsCarriesNoPoint(): void
    {
        $submission = PointSubmission::fromInput(['address' => self::ADDRESS], self::ADDRESS);

        $this->assertNull($submission->point);
        $this->assertFalse($submission->given);
        $this->assertFalse($submission->changes(new GeoPoint(50.0, 4.0), false, true));
    }

    public function testAnAutomaticPinFoundForThisAddressIsKeptAsAutomatic(): void
    {
        $submission = PointSubmission::fromInput([
            'latitude' => '50.125', 'longitude' => '5.187',
            'point_automatic' => '1', 'point_address' => 'rue des grottes 12, HAN',
        ], self::ADDRESS);

        $this->assertNotNull($submission->point);
        $this->assertTrue($submission->given);
        $this->assertTrue($submission->automatic);
    }

    /** Sent before the lookup of the new address answered: not this address's point. */
    public function testAnAutomaticPinFoundForAnotherAddressIsDropped(): void
    {
        $submission = PointSubmission::fromInput([
            'latitude' => '50.125', 'longitude' => '5.187',
            'point_automatic' => '1', 'point_address' => 'Plaine de Basse-Wavre',
        ], self::ADDRESS);

        $this->assertNull($submission->point);
        $this->assertFalse($submission->given);
        $this->assertFalse($submission->reset);
    }

    /**
     * Two non-Latin places are two places (#1894): fold() reduces both to
     * an empty string, placeKey() keeps their letters.
     */
    public function testAnAutomaticPinFoundForANonLatinPlaceIsDroppedForAnother(): void
    {
        $submission = PointSubmission::fromInput([
            'latitude' => '37.98', 'longitude' => '23.72',
            'point_automatic' => '1', 'point_address' => 'Αθήνα',
        ], 'Σπάρτη');

        $this->assertNull($submission->point);
        $this->assertFalse($submission->given);
    }

    /** Case, accents and punctuation do not make another place. */
    public function testAnAutomaticPinKeptDespiteCaseAndAccents(): void
    {
        $submission = PointSubmission::fromInput([
            'latitude' => '37.98', 'longitude' => '23.72',
            'point_automatic' => '1', 'point_address' => 'ΑΘΗΝΑ',
        ], 'Αθήνα');

        $this->assertNotNull($submission->point);
    }

    /**
     * « Réinitialiser » after the lookup found this address (#1678): the
     * lock is lifted and the address's point is the one written.
     */
    public function testResetCarriesTheAddresssPoint(): void
    {
        $submission = PointSubmission::fromInput([
            'latitude' => '50.125', 'longitude' => '5.187', 'point_automatic' => '1',
            'point_address' => self::ADDRESS, 'point_manual' => '0', 'point_reset' => '1',
        ], self::ADDRESS);

        $this->assertTrue($submission->reset);
        $this->assertTrue($submission->automatic);
        $this->assertSame('50.125000, 5.187000', $submission->point?->line());
        $this->assertTrue($submission->changes(new GeoPoint(50.2, 5.0), true, false), 'a human\'s point replaced');
        $this->assertTrue(
            $submission->changes(new GeoPoint(50.125, 5.187), true, false),
            'a human\'s pin on the very spot: the lock alone is lifted'
        );
        $this->assertFalse(
            $submission->changes(new GeoPoint(50.125, 5.187), false, false),
            'already the automatic point: nothing to do'
        );
    }

    /** « Réinitialiser » on an address the lookup could not find: no point, lock lifted. */
    public function testResetWithoutAFoundPointCarriesNone(): void
    {
        $submission = PointSubmission::fromInput([
            'latitude' => '', 'longitude' => '', 'point_automatic' => '1',
            'point_address' => '', 'point_manual' => '0', 'point_reset' => '1',
        ], self::ADDRESS);

        $this->assertTrue($submission->reset);
        $this->assertNull($submission->point);
        $this->assertTrue($submission->changes(new GeoPoint(50.2, 5.0), true, false));
        $this->assertTrue($submission->changes(null, true, false), 'the « no point » « Retirer » used to lock');
        $this->assertTrue($submission->changes(new GeoPoint(50.2, 5.0), false, false), 'an automatic point dropped');
        $this->assertFalse($submission->changes(null, false, false), 'nothing saved, nothing locked');
    }

    /** The pin found before the address changed is stale — the reset itself stands. */
    public function testResetWithAStalePinKeepsTheResetAndDropsThePin(): void
    {
        $submission = PointSubmission::fromInput([
            'latitude' => '50.125', 'longitude' => '5.187', 'point_automatic' => '1',
            'point_address' => 'Plaine de Basse-Wavre', 'point_reset' => '1',
        ], self::ADDRESS);

        $this->assertTrue($submission->reset);
        $this->assertTrue($submission->given);
        $this->assertNull($submission->point);
        $this->assertTrue($submission->changes(new GeoPoint(50.2, 5.0), true, true));
    }

    /** A pin placed after « Réinitialiser » is a human's again, and wins over the reset. */
    public function testAPinPlacedAfterResetIsAHumansPoint(): void
    {
        $submission = PointSubmission::fromInput([
            'latitude' => '50.3', 'longitude' => '5.1', 'point_automatic' => '0',
            'point_manual' => '1', 'point_reset' => '1',
        ], self::ADDRESS);

        $this->assertFalse($submission->reset);
        $this->assertTrue($submission->manual);
        $this->assertSame('50.300000, 5.100000', $submission->point?->line());
    }

    /**
     * Both coordinates emptied by hand — with the script or without — mean
     * the same as « Réinitialiser » (#1678): never a human's « no point »
     * locked for ever, the « Retirer » that wrote one is gone.
     */
    public function testEmptiedCoordinatesAreAReset(): void
    {
        foreach ([
            'without the script' => ['latitude' => '', 'longitude' => ''],
            'with the script' => ['latitude' => '', 'longitude' => '', 'point_automatic' => '0', 'point_manual' => '1'],
        ] as $case => $input) {
            $submission = PointSubmission::fromInput($input, self::ADDRESS);

            $this->assertTrue($submission->reset, $case);
            $this->assertFalse($submission->manual, $case);
            $this->assertNull($submission->point, $case);
            $this->assertTrue($submission->changes(new GeoPoint(50.2, 5.0), true, false), $case . ': point emptied');
            $this->assertFalse(
                $submission->changes(null, true, false),
                $case . ': an empty row sent back as it opened lifts nothing'
            );
        }
    }

    /** An automatic pin dropped for a stale address posts empty fields: no reset. */
    public function testEmptyAutomaticFieldsAreNotAReset(): void
    {
        $submission = PointSubmission::fromInput([
            'latitude' => '', 'longitude' => '', 'point_automatic' => '1', 'point_manual' => '0',
        ], self::ADDRESS);

        $this->assertFalse($submission->reset);
        $this->assertFalse($submission->manual);
    }

    /**
     * Without the script: fields emptied, the form refused and shown again
     * with `point_reset` set (showsReset()), then coordinates typed back.
     * The typed point is a human's and wins over the stale reset.
     */
    public function testATypedPointWinsOverAResetCarriedByARefusal(): void
    {
        $submission = PointSubmission::fromInput([
            'latitude' => '50.3', 'longitude' => '5.1', 'point_automatic' => '0',
            'point_manual' => '0', 'point_reset' => '1',
        ], self::ADDRESS);

        $this->assertFalse($submission->reset);
        $this->assertSame('50.300000, 5.100000', $submission->point?->line());
        $this->assertTrue($submission->changes(new GeoPoint(50.5, 5.2), true, false), 'the new point is written');
    }

    public function testThePointPostedBackUntouchedChangesNothing(): void
    {
        $saved = new GeoPoint(50.125, 5.187);
        $submission = PointSubmission::fromInput(['latitude' => '50.125000', 'longitude' => '5.187000'], self::ADDRESS);

        $this->assertFalse($submission->changes($saved, false, false));
        $this->assertTrue(
            PointSubmission::fromInput(['latitude' => '50.2', 'longitude' => '5.187'], self::ADDRESS)
                ->changes($saved, false, false)
        );
    }

    /** After a change of address, the module forgot the old point: an automatic one is written back. */
    public function testAnAutomaticPointForANewAddressIsWrittenEvenOnTheSameSpot(): void
    {
        $saved = new GeoPoint(50.125, 5.187);
        $submission = PointSubmission::fromInput([
            'latitude' => '50.125', 'longitude' => '5.187',
            'point_automatic' => '1', 'point_address' => self::ADDRESS,
        ], self::ADDRESS);

        $this->assertTrue($submission->changes($saved, false, true));
        $this->assertFalse($submission->changes($saved, false, false));
    }

    /** Dragged away and back onto the task's point: still a human's, the row is locked. */
    public function testAHumansPinOnTheSavedAutomaticSpotLocksIt(): void
    {
        $saved = new GeoPoint(50.125, 5.187);
        $submission = PointSubmission::fromInput([
            'latitude' => '50.125000', 'longitude' => '5.187000', 'point_automatic' => '0', 'point_manual' => '1',
        ], self::ADDRESS);

        $this->assertTrue($submission->manual);
        $this->assertTrue($submission->changes($saved, false, false));
        $this->assertFalse($submission->changes($saved, true, false), 'already a human\'s, same spot: nothing to do');
    }

    public function testRefusedCoordinatesAreSaidByGeoPoint(): void
    {
        $this->expectException(GeoPointException::class);

        PointSubmission::fromInput(['latitude' => '50.1', 'longitude' => ''], self::ADDRESS);
    }

    public function testShowsManual(): void
    {
        $saved = new GeoPoint(50.125, 5.187);

        $this->assertTrue(PointSubmission::showsManual([], null, true), 'a saved human\'s point');
        $this->assertFalse(PointSubmission::showsManual([], $saved, false), 'a first display of an automatic point');
        $this->assertTrue(PointSubmission::showsManual(['point_manual' => '1'], null, false), 'the script said so');
        $this->assertFalse(
            PointSubmission::showsManual(
                ['latitude' => '50.2', 'longitude' => '5.1', 'point_automatic' => '1'],
                $saved,
                false
            ),
            'an automatic pin'
        );
        $this->assertFalse(PointSubmission::showsManual(['latitude' => ''], $saved, false), 'no point posted');
        $this->assertFalse(
            PointSubmission::showsManual(['latitude' => '50.125000', 'longitude' => '5.187000'], $saved, false),
            'the saved automatic point posted back without the script'
        );
        $this->assertTrue(
            PointSubmission::showsManual(['latitude' => '50.2', 'longitude' => '5.1'], $saved, false),
            'typed without the script'
        );
        $this->assertTrue(
            PointSubmission::showsManual(['latitude' => '50.2', 'longitude' => 'x'], $saved, false),
            'unreadable, and not the saved point'
        );
        $this->assertFalse(
            PointSubmission::showsManual(['latitude' => '', 'longitude' => '', 'point_reset' => '1'], $saved, true),
            'reset on the refused form: the saved lock is being lifted'
        );
        $this->assertFalse(
            PointSubmission::showsManual(['latitude' => '', 'longitude' => ''], $saved, true),
            'both fields emptied on the refused form'
        );
        $emptiedByHand = ['latitude' => '', 'longitude' => '', 'point_manual' => '1', 'point_automatic' => '0'];
        $this->assertFalse(PointSubmission::fromInput($emptiedByHand, self::ADDRESS)->manual);
        $this->assertFalse(
            PointSubmission::showsManual($emptiedByHand, $saved, true),
            'a human\'s point emptied without the script: a reset, as saving it would read it'
        );
        $this->assertTrue(
            PointSubmission::showsManual(['latitude' => '', 'longitude' => ''], null, true),
            'an empty locked row sent back as it opened: still a human\'s « no point », as saving it would keep it'
        );
        $this->assertFalse(
            PointSubmission::showsManual(['latitude' => '', 'longitude' => '', 'point_reset' => '1'], null, true),
            'the same row with « Réinitialiser »: the lock is lifted'
        );
    }

    /**
     * A human's point emptied without the script, then the form refused
     * for another reason: shown again, the reset it meant must survive —
     * or the opening lookup's pin would be saved as a plain automatic one,
     * which the store's lock refuses.
     */
    public function testShowsReset(): void
    {
        $saved = new GeoPoint(50.125, 5.187);

        $this->assertFalse(PointSubmission::showsReset([], $saved, true), 'a first display');
        $this->assertTrue(PointSubmission::showsReset(['point_reset' => '1'], $saved, true), 'posted as such');
        $this->assertTrue(
            PointSubmission::showsReset(['latitude' => '', 'longitude' => '', 'point_manual' => '1'], $saved, true),
            'a human\'s point emptied: the reset it means'
        );
        $this->assertFalse(
            PointSubmission::showsReset(['latitude' => '', 'longitude' => ''], null, true),
            'an empty locked row: only « Réinitialiser » itself lifts it'
        );
        $this->assertFalse(
            PointSubmission::showsReset(['latitude' => '', 'longitude' => ''], $saved, false),
            'an automatic point emptied: no lock to lift'
        );
        $this->assertFalse(
            PointSubmission::showsReset(['latitude' => '50.2', 'longitude' => '5.1'], $saved, true),
            'a point posted'
        );
        $this->assertTrue(
            PointSubmission::showsManual(
                ['latitude' => '50.2', 'longitude' => '5.1', 'point_reset' => '0'],
                $saved,
                true
            ),
            'a saved human\'s point posted back'
        );
    }
}
