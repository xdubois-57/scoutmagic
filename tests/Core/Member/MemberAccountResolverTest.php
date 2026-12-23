<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Member;

use Core\Import\MemberYearRepository;
use Core\Member\MemberAccountResolver;
use Core\Member\MemberEmail;
use Core\Member\MemberEmailRepository;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * Who is told about a member: the accounts behind the member's addresses
 * as they are NOW (issue #1543, the rule of #1101) — the Desk address of
 * the latest record, read even when that record carries none, then every
 * confirmed secondary address.
 */
#[Group('database')]
final class MemberAccountResolverTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private UserAccountRepository $accounts;
    private MemberEmailRepository $secondary;
    private MemberAccountResolver $resolver;
    private int $olderYear;
    private int $currentYear;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->accounts = new UserAccountRepository($this->pdo, $this->encryption);
        $this->secondary = new MemberEmailRepository($this->pdo, $this->encryption);
        $this->resolver = new MemberAccountResolver(
            new MemberYearRepository($this->pdo),
            $this->secondary,
            $this->accounts
        );

        $this->pdo->exec(
            "INSERT INTO scout_years (label, start_date, end_date, is_current) VALUES
             ('2024-2025', '2024-09-01', '2025-08-31', 0), ('2025-2026', '2025-09-01', '2026-08-31', 1)"
        );
        [$this->olderYear, $this->currentYear] = array_map(
            'intval',
            $this->pdo->query('SELECT id FROM scout_years ORDER BY start_date')->fetchAll(\PDO::FETCH_COLUMN)
        );
    }

    public function testAnAddressDeskRemovedIsToldNothingMore(): void
    {
        $removed = $this->accounts->create('removed-parent@test.com')->id;
        $member = $this->member([$this->olderYear => 'removed-parent@test.com', $this->currentYear => null]);

        $this->assertNotContains($removed, $this->resolver->accountIdsForMember($member));
        $this->assertSame([], $this->resolver->accountIdsForMember($member));
        $this->assertNull($this->resolver->accountIdForMember($member));
    }

    public function testAFamilyThatLeftKeepsItsLastAddress(): void
    {
        $parent = $this->accounts->create('left@test.com')->id;
        $member = $this->member([$this->olderYear => 'left@test.com']);

        $this->assertSame([$parent], $this->resolver->accountIdsForMember($member));
    }

    public function testAnAddressDeskReplacedReachesTheNewOneOnly(): void
    {
        $old = $this->accounts->create('old@test.com')->id;
        $new = $this->accounts->create('new@test.com')->id;
        $member = $this->member([$this->olderYear => 'old@test.com', $this->currentYear => 'new@test.com']);

        $ids = $this->resolver->accountIdsForMember($member);
        $this->assertSame([$new], $ids);
        $this->assertNotContains($old, $ids);
    }

    /** A confirmed secondary address still reaches the member when Desk has none. */
    public function testAConfirmedSecondaryAddressStillReachesAMemberWithoutDeskAddress(): void
    {
        $this->accounts->create('removed-parent@test.com');
        $kept = $this->accounts->create('co-parent@test.com')->id;
        $member = $this->member([$this->olderYear => 'removed-parent@test.com', $this->currentYear => null]);
        $this->secondary->create(
            $member,
            'co-parent@test.com',
            MemberEmail::SOURCE_MANUAL,
            MemberEmail::STATUS_VALID,
            null,
            null
        );

        $this->assertSame([$kept], $this->resolver->accountIdsForMember($member));
    }

    /**
     * A Desk address the member's record marks inactive does not sign in as
     * that member (Core\Security\RoleResolver), so it is not told about them
     * either (#2015); their confirmed secondary address still is.
     */
    public function testADeskAddressMarkedInactiveForTheMemberIsNotTheirs(): void
    {
        $this->accounts->create('former@test.com');
        $kept = $this->accounts->create('own@test.com')->id;
        $member = $this->member([$this->currentYear => 'former@test.com']);
        $this->address($member, 'former@test.com', MemberEmail::SOURCE_DESK, MemberEmail::STATUS_INACTIVE);
        $this->address($member, 'own@test.com', MemberEmail::SOURCE_MANUAL, MemberEmail::STATUS_VALID);

        $this->assertSame([$kept], $this->resolver->accountIdsForMember($member));
        $this->assertSame([$member => [$kept]], $this->resolver->accountIdsForMembers([$member]));
    }

    /**
     * The batched answer is the singular one, member by member: Desk first,
     * then each confirmed secondary address; a pending one, or a member with
     * no account, gives nothing; an account two members share is listed
     * under each.
     */
    public function testTheBatchedAnswerIsTheSingularOneForEachMember(): void
    {
        $desk = $this->accounts->create('desk@test.com')->id;
        $second = $this->accounts->create('second@test.com')->id;
        $this->accounts->create('pending@test.com');
        $both = $this->member([$this->currentYear => 'desk@test.com']);
        $this->address($both, 'second@test.com', MemberEmail::SOURCE_MANUAL, MemberEmail::STATUS_VALID);
        $this->address($both, 'pending@test.com', MemberEmail::SOURCE_MANUAL, MemberEmail::STATUS_PENDING);
        $sibling = $this->member([$this->currentYear => 'desk@test.com']);
        $nobody = $this->member([$this->currentYear => 'no-account@test.com']);

        $batched = $this->resolver->accountIdsForMembers([$both, $sibling, $nobody, $both]);

        $this->assertSame([$both => [$desk, $second], $sibling => [$desk]], $batched);
        foreach ([$both, $sibling, $nobody] as $member) {
            $this->assertSame($this->resolver->accountIdsForMember($member), $batched[$member] ?? []);
        }
        $this->assertSame([], $this->resolver->accountIdsForMembers([]));
    }

    private function address(int $member, string $email, string $source, string $status): void
    {
        $this->secondary->create($member, $email, $source, $status, null, null);
    }

    /**
     * @param array<int, string|null> $addressByYear scout year id => Desk address
     */
    private function member(array $addressByYear): int
    {
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('D" . uniqid() . "')");
        $memberId = (int) $this->pdo->lastInsertId();
        $insert = $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted,
                                       email_encrypted, email_blind_index) VALUES (?, ?, ?, ?, ?, ?)'
        );
        foreach ($addressByYear as $yearId => $address) {
            $insert->execute([
                $memberId,
                $yearId,
                $this->encryption->encrypt('Jean', 'member_years.first_name'),
                $this->encryption->encrypt('Dupont', 'member_years.last_name'),
                $address !== null ? $this->encryption->encrypt($address, 'member_years.email') : null,
                $address !== null ? $this->encryption->blindIndex(strtolower($address), 'email') : null,
            ]);
        }

        return $memberId;
    }
}
