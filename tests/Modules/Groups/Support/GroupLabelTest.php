<?php

declare(strict_types=1);

namespace Tests\Modules\Groups\Support;

use Modules\Groups\Repository\DiscussionGroup;
use Modules\Groups\Support\GroupLabel;
use PHPUnit\Framework\TestCase;

/**
 * How a group is named on screen — always with its OWN year (issue #1685);
 * see Support\GroupLabel's own docblock.
 */
class GroupLabelTest extends TestCase
{
    public function testAGroupTiedToAYearCarriesItAfterItsName(): void
    {
        $this->assertSame('Louveteaux (2025-2026)', GroupLabel::withYear($this->group('Louveteaux', 4), '2025-2026'));
    }

    /**
     * Two years' groups of one section — next year's prepared one, or two
     * archives — used to share a bare « Louveteaux ». Each now says its own
     * year.
     */
    public function testTwoYearsOfTheSameSectionAreToldApart(): void
    {
        $this->assertSame('Louveteaux (2026-2027)', GroupLabel::withYear($this->group('Louveteaux', 5), '2026-2027'));
        $this->assertSame('Louveteaux (2027-2028)', GroupLabel::withYear($this->group('Louveteaux', 6), '2027-2028'));
        $this->assertSame('Louveteaux (2024-2025)', GroupLabel::withYear($this->group('Louveteaux', 3), '2024-2025'));
    }

    public function testAGroupTiedToNoYearAtAllIsNamedByItsNameAlone(): void
    {
        $this->assertSame('Coordination camp', GroupLabel::withYear($this->group('Coordination camp', null), null));
    }

    public function testAGroupAlreadyNamedAfterTheYearDoesNotSayItTwice(): void
    {
        $this->assertSame(
            'Louveteaux 2025-2026',
            GroupLabel::withYear($this->group('Louveteaux 2025-2026', 4), '2025-2026')
        );
    }

    /** A year that no longer resolves, or an empty label, adds nothing rather than « () ». */
    public function testAnUnknownOrEmptyYearLabelAddsNothing(): void
    {
        $this->assertSame('Louveteaux', GroupLabel::withYear($this->group('Louveteaux', 4), null));
        $this->assertSame('Louveteaux', GroupLabel::withYear($this->group('Louveteaux', 4), '  '));
    }

    private function group(string $name, ?int $scoutYearId): DiscussionGroup
    {
        return new DiscussionGroup(1, $name, $scoutYearId, null, null, '2026-01-01 10:00:00', null, '2026-01-01 10:00:00');
    }
}
