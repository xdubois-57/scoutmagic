<?php

declare(strict_types=1);

namespace Tests\Modules\Presences\Family;

use Modules\Presences\Family\EffectivePresence;
use Modules\Presences\Repository\FamilyNote;
use Modules\Presences\Value\PresenceStatus;
use PHPUnit\Framework\TestCase;

/** Issue #1713, D4: the staff's pointing wins; otherwise the family's excuse; otherwise nothing. */
final class EffectivePresenceTest extends TestCase
{
    private function note(bool $excused): FamilyNote
    {
        return new FamilyNote(1, 1, $excused, null, null, $excused ? null : 'Mot', null, null);
    }

    public function testTheStaffsPointingAlwaysWins(): void
    {
        foreach ([PresenceStatus::PRESENT, PresenceStatus::ABSENT, PresenceStatus::EXCUSED] as $status) {
            self::assertSame($status, EffectivePresence::of($status, $this->note(true)));
            self::assertFalse(EffectivePresence::isFamilyExcuse($status, $this->note(true)));
        }
    }

    public function testWithoutPointingTheFamilysExcuseCounts(): void
    {
        self::assertSame(PresenceStatus::EXCUSED, EffectivePresence::of(PresenceStatus::UNSET, $this->note(true)));
        self::assertTrue(EffectivePresence::isFamilyExcuse(PresenceStatus::UNSET, $this->note(true)));
    }

    public function testAWordAloneIsNoExcuse(): void
    {
        self::assertSame(PresenceStatus::UNSET, EffectivePresence::of(PresenceStatus::UNSET, $this->note(false)));
        self::assertSame(PresenceStatus::UNSET, EffectivePresence::of(PresenceStatus::UNSET, null));
        self::assertFalse(EffectivePresence::isFamilyExcuse(PresenceStatus::UNSET, null));
    }
}
