<?php

declare(strict_types=1);

namespace Tests\Core\Member;

use Core\Config\ScoutYearService;
use Core\Database\Connection;
use Core\Import\MemberYearRepository;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Mail\MailService;
use Core\Member\AccountSecondaryEmailService;
use Core\Member\MemberEmail;
use Core\Member\MemberEmailRepository;
use Core\Member\MemberEmailService;
use Core\Member\MemberService;
use Core\Member\Repository\MemberProfileRepository;
use Core\Member\Repository\SectionRepository;
use Core\Member\SectionService;
use Core\Security\EncryptionService;
use PHPUnit\Framework\TestCase;
use Tests\Core\Mail\Template\EmailTemplateRendererFactory;
use Tests\DatabaseTestHelper;

/**
 * Issue #1531: the secondary addresses « Déconnecter partout » and the
 * password-reset page list for an account — those on the records its
 * address reaches NOW, never its own, never another family's — and the
 * removal that only ever takes an address that list holds.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class AccountSecondaryEmailServiceTest extends TestCase
{
    private const ACCOUNT = 'parent@example.com';

    private \PDO $pdo;
    private EncryptionService $encryption;
    private MemberEmailRepository $emails;
    private AccountSecondaryEmailService $service;
    private int $currentYear;
    private int $previousYear;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->emails = new MemberEmailRepository($this->pdo, $this->encryption);
        $connection = Connection::withPdo($this->pdo);
        $memberService = new MemberService(
            new MemberYearRepository($this->pdo),
            new MemberProfileRepository($connection, $this->encryption),
            memberEmailRepo: $this->emails
        );
        $mail = $this->createStub(MailService::class);
        $memberEmailService = new MemberEmailService(
            $this->emails,
            $mail,
            EmailTemplateRendererFactory::overTestDatabase($this->pdo, \Tests\TestTwig::create()),
            new JournalService(new JournalRepository($this->pdo)),
            new SectionService(
                new SectionRepository($connection),
                new MemberProfileRepository($connection, $this->encryption)
            ),
            $memberService,
            new ScoutYearService($this->pdo),
            'https://example.test',
            'Test Unité'
        );
        $this->service = new AccountSecondaryEmailService($memberService, $this->emails, $memberEmailService);

        $this->pdo->exec(
            "INSERT INTO scout_years (label, start_date, end_date, is_current) "
                . "VALUES ('2024-2025', '2024-09-01', '2025-08-31', 0)"
        );
        $this->previousYear = (int) $this->pdo->lastInsertId();
        $this->pdo->exec(
            "INSERT INTO scout_years (label, start_date, end_date, is_current) "
                . "VALUES ('2025-2026', '2025-09-01', '2026-08-31', 1)"
        );
        $this->currentYear = (int) $this->pdo->lastInsertId();
    }

    private function member(string $deskId, string $firstName, ?string $deskEmail, ?int $year = null): int
    {
        $this->pdo->prepare('INSERT INTO members (desk_id) VALUES (?)')->execute([$deskId]);
        $memberId = (int) $this->pdo->lastInsertId();
        $this->record($memberId, $firstName, $deskEmail, $year ?? $this->currentYear);

        return $memberId;
    }

    private function record(int $memberId, string $firstName, ?string $deskEmail, int $year): void
    {
        $this->pdo->prepare('INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted,
            last_name_encrypted, email_encrypted, email_blind_index) VALUES (?, ?, ?, ?, ?, ?)')->execute([
                $memberId,
                $year,
                $this->encryption->encrypt($firstName, 'member_years.first_name'),
                $this->encryption->encrypt('Dupont', 'member_years.last_name'),
                $deskEmail !== null ? $this->encryption->encrypt($deskEmail, 'member_years.email') : null,
                $deskEmail !== null ? $this->encryption->blindIndex($deskEmail, 'email') : null,
            ]);
    }

    private function secondary(int $memberId, string $email, string $status = MemberEmail::STATUS_VALID): int
    {
        $id = $this->emails->create(
            $memberId,
            $email,
            MemberEmail::SOURCE_MANUAL,
            MemberEmail::STATUS_PENDING,
            null,
            null
        );
        if ($status === MemberEmail::STATUS_VALID) {
            $this->emails->markValid($id);
        } elseif ($status === MemberEmail::STATUS_INACTIVE) {
            $this->emails->markValid($id);
            $this->emails->markInactive($id);
        }

        return $id;
    }

    public function testItListsTheSecondaryAddressesOfTheRecordsTheAccountReaches(): void
    {
        $child = $this->member('D1', 'Léa', self::ACCOUNT);
        $attacker = $this->secondary($child, 'x@attacker.example');
        $pending = $this->secondary($child, 'pending@example.com', MemberEmail::STATUS_PENDING);
        // A member this account reaches as a confirmed secondary address.
        $nephew = $this->member('D2', 'Tom', 'other-family@example.com');
        $this->secondary($nephew, self::ACCOUNT);
        $aunt = $this->secondary($nephew, 'aunt@example.com');
        // Somebody else's family.
        $stranger = $this->member('D3', 'Zoé', 'stranger@example.com');
        $this->secondary($stranger, 'not-mine@example.com');

        $listed = $this->service->listForAccount('Parent@Example.com');

        $byId = array_column($listed, null, 'id');
        ksort($byId);
        $this->assertSame([$attacker, $pending, $aunt], array_keys($byId));
        $this->assertSame(['valid', 'pending', 'valid'], array_column($byId, 'status'));
        $this->assertSame(['Léa Dupont', 'Léa Dupont', 'Tom Dupont'], array_column($byId, 'member_name'));
        $this->assertSame([$child, $child, $nephew], array_column($byId, 'member_id'));
        $this->assertNotContains(self::ACCOUNT, array_column($listed, 'email'), 'never the account\'s own address');
    }

    /**
     * Desk replaced the address on the member's latest record: the old one
     * reaches that member no more (issue #1101), so lists nothing of theirs.
     */
    public function testAFormerDeskAddressListsNothing(): void
    {
        $child = $this->member('D1', 'Léa', self::ACCOUNT, $this->previousYear);
        $this->record($child, 'Léa', 'new-desk@example.com', $this->currentYear);
        $this->secondary($child, 'x@attacker.example');

        $this->assertSame([], $this->service->listForAccount(self::ACCOUNT));
    }

    /**
     * The secondary address alone is no proof of anything once it is
     * removed: an inactive one no longer reaches the member.
     */
    public function testAnInactiveSecondaryAddressOfTheAccountReachesNothing(): void
    {
        $nephew = $this->member('D2', 'Tom', 'other-family@example.com');
        $this->secondary($nephew, self::ACCOUNT, MemberEmail::STATUS_INACTIVE);
        $this->secondary($nephew, 'aunt@example.com');

        $this->assertSame([], $this->service->listForAccount(self::ACCOUNT));
    }

    /**
     * The access rule (canAccess() → isCurrentAddressOf()) has no year and
     * no is_active filter: a member whose latest record is years old, or
     * inactive, is still managed by the address on it — so its secondary
     * addresses are listed, and removable, too.
     */
    public function testAMemberWhoseLatestRecordIsOldOrInactiveIsStillListed(): void
    {
        $this->pdo->exec(
            "INSERT INTO scout_years (label, start_date, end_date, is_current) "
                . "VALUES ('2021-2022', '2021-09-01', '2022-08-31', 0)"
        );
        $longAgo = (int) $this->pdo->lastInsertId();
        $former = $this->member('D4', 'Ana', self::ACCOUNT, $longAgo);
        $oldOnes = $this->secondary($former, 'old-family@example.com');
        $inactive = $this->member('D5', 'Paul', self::ACCOUNT);
        $this->pdo->prepare('UPDATE member_years SET is_active = 0 WHERE member_id = ?')->execute([$inactive]);
        $inactiveOnes = $this->secondary($inactive, 'x@attacker.example');

        $listed = array_column($this->service->listForAccount(self::ACCOUNT), 'id');
        sort($listed);

        $this->assertSame([$oldOnes, $inactiveOnes], $listed);
        $this->assertSame(2, $this->service->removeForAccount(self::ACCOUNT, [$oldOnes, $inactiveOnes], 1));
        $this->assertNull($this->emails->findById($inactiveOnes));
    }

    /**
     * An old record of the member still carrying the account's address is
     * a candidate, never an answer: the latest record carries another one,
     * so the address is not the member's now and lists nothing.
     */
    public function testAnOldRecordWhoseAddressIsNoLongerCurrentListsNothing(): void
    {
        $this->pdo->exec(
            "INSERT INTO scout_years (label, start_date, end_date, is_current) "
                . "VALUES ('2021-2022', '2021-09-01', '2022-08-31', 0)"
        );
        $member = $this->member('D6', 'Eva', self::ACCOUNT, (int) $this->pdo->lastInsertId());
        $this->record($member, 'Eva', 'someone-else@example.com', $this->previousYear);
        $notMine = $this->secondary($member, 'their-family@example.com');

        $this->assertSame([], $this->service->listForAccount(self::ACCOUNT));
        $this->assertSame(0, $this->service->removeForAccount(self::ACCOUNT, [$notMine], 1));
        $this->assertNotNull($this->emails->findById($notMine));
    }

    public function testRemovalTakesOnlyTheNamedAddressesAmongThoseListed(): void
    {
        $child = $this->member('D1', 'Léa', self::ACCOUNT);
        $attacker = $this->secondary($child, 'x@attacker.example');
        $otherParent = $this->secondary($child, 'parent2@example.com');
        $stranger = $this->member('D3', 'Zoé', 'stranger@example.com');
        $notMine = $this->secondary($stranger, 'not-mine@example.com');

        $removed = $this->service->removeForAccount(self::ACCOUNT, [$attacker, $notMine], 99);

        $this->assertSame(1, $removed);
        $this->assertNull($this->emails->findById($attacker));
        $this->assertNotNull($this->emails->findById($otherParent), 'not named: kept');
        $this->assertNotNull($this->emails->findById($notMine), 'not the account\'s to remove');
        $journal = $this->pdo->query("SELECT user_account_id FROM event_log WHERE event_type = 'member_email_deleted'")
            ->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame([99], array_map('intval', $journal));
    }

    public function testNothingNamedRemovesNothing(): void
    {
        $child = $this->member('D1', 'Léa', self::ACCOUNT);
        $kept = $this->secondary($child, 'parent2@example.com');

        $this->assertSame(0, $this->service->removeForAccount(self::ACCOUNT, [], 1));
        $this->assertNotNull($this->emails->findById($kept));
    }
}
