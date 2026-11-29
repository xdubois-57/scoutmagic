<?php

declare(strict_types=1);

namespace Tests\Core\Member;

use Core\Mail\Feedback\Bounce\BounceCategory;
use Core\Mail\Feedback\Bounce\BounceSeverity;
use Core\Mail\Feedback\Bounce\BounceState;
use Core\Member\MemberEmailBounceNotice;
use PHPUnit\Framework\TestCase;

/**
 * The one reading of a bounce state that the member's own page and the
 * Staff d'Unité's page of that member share (issue #1497).
 */
class MemberEmailBounceNoticeTest extends TestCase
{
    private function state(BounceCategory $category, ?\DateTimeImmutable $blockedAt): BounceState
    {
        return new BounceState(
            id: 7,
            email: 'rebond@example.com',
            category: $category,
            severity: BounceSeverity::Permanent,
            statusCode: '5.1.1',
            failures: 2,
            firstSeenAt: new \DateTimeImmutable('2026-03-01 09:01:00'),
            lastSeenAt: new \DateTimeImmutable('2026-09-01 09:01:00'),
            blockedAt: $blockedAt
        );
    }

    /** « Suspendue depuis le … » is the block, never the newest refusal. */
    public function testABlockedStateIsDatedFromTheBlock(): void
    {
        $notice = MemberEmailBounceNotice::fromState(
            $this->state(BounceCategory::NoSuchAddress, new \DateTimeImmutable('2026-03-08 09:02:00'))
        );

        $this->assertTrue($notice->blocked);
        $this->assertSame('2026-03-08', $notice->since->format('Y-m-d'));
        $this->assertSame(BounceCategory::NoSuchAddress->label(), $notice->label);
    }

    /** A failure that blocked nothing is dated from the last time it was seen. */
    public function testAnUnblockedStateIsDatedFromItsLastFailure(): void
    {
        $notice = MemberEmailBounceNotice::fromState($this->state(BounceCategory::MailboxFull, null));

        $this->assertFalse($notice->blocked);
        $this->assertSame('2026-09-01', $notice->since->format('Y-m-d'));
    }

    /**
     * The member's template reads these keys, and nothing in them is the
     * address, the code or a state id.
     */
    public function testTheArrayShapeIsTheOneTheMembersPageReads(): void
    {
        $array = MemberEmailBounceNotice::fromState(
            $this->state(BounceCategory::Refused, new \DateTimeImmutable('2026-03-08'))
        )->toArray();

        $this->assertSame(['blocked', 'label', 'guidance', 'reactivation_hint', 'since'], array_keys($array));
        $this->assertSame(BounceCategory::Refused->guidance(), $array['guidance']);
        $this->assertSame(BounceCategory::Refused->reactivationHint(), $array['reactivation_hint']);
        $this->assertStringNotContainsString('rebond@example.com', serialize($array));
        $this->assertStringNotContainsString('5.1.1', serialize($array));
    }
}
