<?php

declare(strict_types=1);

namespace Tests\Modules\Finance\Mail;

use Core\Config\ScoutYearService;
use Modules\Finance\Mail\SenderTrust;
use Modules\Finance\Repository\SenderStaffRepository;
use Modules\InboundMail\Api\InboundMessage;
use Modules\InboundMail\Api\LinkOrigin;
use Modules\InboundMail\Api\MessageDirection;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * The rule the maintainer chose for #1526: a receipt from the mail is
 * matched to a movement on its own only when its real `From:` is verified
 * AND is staff in the scout year of the day the site RECEIVED it — never
 * the year its `Date:` header claims.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class SenderTrustTest extends TestCase
{
    private \PDO $pdo;

    /** @var list<array{string, int}> what the staff repository was asked */
    private array $asked = [];

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->pdo->exec("INSERT INTO scout_years (id, label, start_date, end_date, is_current)
                          VALUES (1, '2026-2027', '2026-09-01', '2027-08-31', 1),
                                 (2, '2025-2026', '2025-09-01', '2026-08-31', 0)");
    }

    public function testAVerifiedSenderOfTheReceptionYearsStaffIsVouchedFor(): void
    {
        $this->assertTrue($this->trust(staffIn: [1])->vouchesFor($this->message(verified: true)));
        $this->assertSame([['chef@unite.be', 1]], $this->asked);
    }

    /** The same message, its `From:` unchecked: « se présente comme » is not « est ». */
    public function testAnUnverifiedSenderIsNeverVouchedFor(): void
    {
        $this->assertFalse($this->trust(staffIn: [1])->vouchesFor($this->message(verified: false)));
        $this->assertSame([], $this->asked, 'not even looked up');
    }

    public function testAVerifiedStrangerIsNotVouchedFor(): void
    {
        $this->assertFalse($this->trust(staffIn: [])->vouchesFor($this->message(verified: true)));
    }

    /** A former animateur: staff in 2025-2026, the message received in 2026-2027. */
    public function testAFormerAnimateurIsNotVouchedFor(): void
    {
        $this->assertFalse($this->trust(staffIn: [2])->vouchesFor($this->message(verified: true)));
    }

    /**
     * Back-dated into the year its address still animated: the `Date:`
     * header says 2025-2026, the site received it in 2026-2027, and that
     * is the year asked.
     */
    public function testABackDatedMessageIsJudgedOnItsReceptionYear(): void
    {
        $message = $this->message(verified: true, sentAt: '2026-03-01 10:00:00', receivedAt: '2026-11-20 10:00:00');

        $this->assertFalse($this->trust(staffIn: [2])->vouchesFor($message));
        $this->assertSame([['chef@unite.be', 1]], $this->asked);
    }

    /** Read straight off the server, a message has no stored date: today is its reception. */
    public function testWithoutAStoredDateTodayIsTheReception(): void
    {
        $message = $this->message(verified: true, receivedAt: null);

        $this->assertTrue($this->trust(staffIn: [2], today: '2026-05-04 09:00:00')->vouchesFor($message));
        $this->assertSame([['chef@unite.be', 2]], $this->asked);
    }

    public function testAYearTheSiteHasNoRecordOfVouchesForNobody(): void
    {
        $message = $this->message(verified: true, receivedAt: '2031-10-01 10:00:00');

        $this->assertFalse($this->trust(staffIn: [1, 2])->vouchesFor($message));
    }

    /** A message the box itself sent is nobody sending the unit a receipt. */
    public function testAMessageTheBoxSentIsNotVouchedFor(): void
    {
        $this->assertFalse($this->trust(staffIn: [1])->vouchesFor($this->message(verified: true, sent: true)));
    }

    /**
     * @param list<int> $staffIn the years in which the address is staff
     */
    private function trust(array $staffIn, string $today = '2027-01-15 12:00:00'): SenderTrust
    {
        $staff = $this->createStub(SenderStaffRepository::class);
        $staff->method('isStaffOrTreasurer')->willReturnCallback(
            function (string $email, int $yearId) use ($staffIn): bool {
                $this->asked[] = [$email, $yearId];

                return in_array($yearId, $staffIn, true);
            }
        );

        return new SenderTrust(
            $staff,
            new ScoutYearService($this->pdo),
            static fn(): \DateTimeImmutable => new \DateTimeImmutable($today)
        );
    }

    private function message(
        bool $verified,
        string $sentAt = '2026-11-20 09:00:00',
        ?string $receivedAt = '2026-11-20 09:01:00',
        bool $sent = false
    ): InboundMessage {
        return new InboundMessage(
            id: 1,
            mailboxId: 1,
            consumerId: '',
            businessReference: '',
            linkOrigin: LinkOrigin::MANUAL,
            subject: 'Reçu',
            fromEmail: 'chef@unite.be',
            fromName: null,
            messageId: 'a@b',
            inReplyTo: null,
            sentAt: new \DateTimeImmutable($sentAt),
            bodyText: '',
            bodyHtml: '',
            direction: $sent ? MessageDirection::SENT : MessageDirection::RECEIVED,
            senderVerified: $verified,
            receivedAt: $receivedAt === null ? null : new \DateTimeImmutable($receivedAt)
        );
    }
}
