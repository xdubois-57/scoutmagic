<?php

declare(strict_types=1);

namespace Tests\Modules\Rental\Service;

use Modules\Rental\Ai\ThreadTranscript;
use PHPUnit\Framework\TestCase;

/**
 * The eligibility policy of the managers' AI helpers (#1836): the
 * correspondence and model round-trips are covered end to end in
 * `RentalAiControllerTest`; this pins the rules the service owns.
 */
class RentalAiAdvisorTest extends TestCase
{
    public function testASummaryNeedsAConversationNotAMessage(): void
    {
        $this->assertGreaterThanOrEqual(2, ThreadTranscript::MIN_MESSAGES);
    }
}
