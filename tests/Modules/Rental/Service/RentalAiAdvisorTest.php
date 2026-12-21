<?php

declare(strict_types=1);

namespace Tests\Modules\Rental\Service;

use Modules\Rental\Ai\ThreadTranscript;
use Modules\Rental\Booking\BookingStatus;
use Modules\Rental\Service\RentalAiAdvisor;
use PHPUnit\Framework\TestCase;

/**
 * The eligibility policy of the managers' AI helpers (#1836): the
 * correspondence and model round-trips are covered end to end in
 * `RentalAiControllerTest`; this pins the rules the service owns.
 */
class RentalAiAdvisorTest extends TestCase
{
    public function testOnlyARequestStillWaitingForAnAnswerCanBeAskedAbout(): void
    {
        foreach (BookingStatus::cases() as $status) {
            // « Informations demandées » is no longer reached (#1966, D2).
            $expected = $status === BookingStatus::RECEIVED;
            $this->assertSame($expected, RentalAiAdvisor::canAskForPrecisions($status), $status->name);
        }
    }

    public function testASummaryNeedsAConversationNotAMessage(): void
    {
        $this->assertGreaterThanOrEqual(2, ThreadTranscript::MIN_MESSAGES);
    }
}
