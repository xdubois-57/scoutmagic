<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Mail\Feedback\Bounce;

use Core\Mail\Feedback\Bounce\BounceStateRepository;
use Core\Mail\Feedback\Bounce\SuspendedAddressAttentionProvider;
use Core\Member\MemberService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/** What the Staff d'U reads about suspended addresses (issue #1920). */
#[\PHPUnit\Framework\Attributes\Group('database')]
class SuspendedAddressAttentionProviderTest extends TestCase
{
    private \PDO $pdo;
    private int $yearId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->pdo->exec("INSERT INTO scout_years (label, start_date, end_date)
            VALUES ('2026-2027', '2026-09-01', '2027-08-31')");
        $this->yearId = (int) $this->pdo->lastInsertId();
    }

    private function member(string $email, bool $active = true): int
    {
        $this->pdo->exec("INSERT INTO members (desk_id) VALUES ('" . bin2hex(random_bytes(4)) . "')");
        $memberId = (int) $this->pdo->lastInsertId();
        // Ids of the two tables must differ, or the link could use either.
        $this->pdo->prepare(
            'INSERT INTO member_years (id, member_id, scout_year_id, is_active, first_name_encrypted,
                last_name_encrypted, email_blind_index) VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([$memberId + 100, $memberId, $this->yearId, $active ? 1 : 0, 'x', 'x', self::index($email)]);

        return $memberId;
    }

    private function bounceState(string $email, bool $blocked = true): void
    {
        $this->pdo->prepare(
            "INSERT INTO mail_bounce_states (email_encrypted, email_blind_index, category, severity, status_code,
                failures, first_seen_at, last_seen_at, blocked_at)
             VALUES ('x', ?, 'refused', 'permanent', '5.7.1', 2, '2026-12-01', '2026-12-02', ?)"
        )->execute([self::index($email), $blocked ? '2026-12-02 10:00:00' : null]);
    }

    private static function index(string $email): string
    {
        return self::encryption()->blindIndex($email, 'email');
    }

    private static function encryption(): \Core\Security\EncryptionService
    {
        return new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
    }

    /** @return \Core\Attention\AttentionPoint[] */
    private function collect(): array
    {
        $members = $this->createStub(MemberService::class);
        $members->method('findNamesForMembers')->willReturnCallback(
            static fn(array $ids): array => array_combine(
                $ids,
                array_map(static fn(int $id): string => "Membre $id", $ids)
            )
        );

        return (new SuspendedAddressAttentionProvider(
            new BounceStateRepository($this->pdo, self::encryption()),
            $members
        ))->collect($this->yearId);
    }

    public function testOneSuspendedAddressLeadsToThatMembersPage(): void
    {
        $memberId = $this->member('parent@exemple.be');
        $this->bounceState('parent@exemple.be');

        $points = $this->collect();

        $this->assertCount(1, $points);
        $this->assertSame('1 membre a une adresse e-mail suspendue', $points[0]->title);
        $this->assertStringContainsString("Membre $memberId", $points[0]->why);
        $this->assertStringNotContainsString('@', $points[0]->why);
        $this->assertSame('/admin/members/' . ($memberId + 100), $points[0]->actionUrl);
    }

    /** An address that only bounced once, a former member, an unconfirmed claim: nothing to act on. */
    public function testNothingIsSaidWhenNobodyConcernedIsCutOff(): void
    {
        $this->member('une-fois@exemple.be');
        $this->bounceState('une-fois@exemple.be', false);
        $this->member('ancien@exemple.be', false);
        $this->bounceState('ancien@exemple.be');
        $claimant = $this->member('autre@exemple.be');
        $this->secondaryAddress($claimant, 'revendiquee@exemple.be', 'pending');
        $this->bounceState('revendiquee@exemple.be');

        $this->assertSame([], $this->collect());
    }

    public function testSeveralMembersAreCountedAndTheFirstOnesNamed(): void
    {
        for ($i = 0; $i < SuspendedAddressAttentionProvider::NAMED + 2; $i++) {
            $this->member('fratrie@exemple.be');
        }
        $this->bounceState('fratrie@exemple.be');
        $this->secondaryAddress($this->member('desk@exemple.be'), 'second@exemple.be', 'valid');
        $this->bounceState('second@exemple.be');

        $points = $this->collect();

        $this->assertSame('8 membres ont une adresse e-mail suspendue', $points[0]->title);
        $this->assertStringContainsString(' et 3 de plus', $points[0]->why);
        $this->assertSame('/admin/members', $points[0]->actionUrl);
    }

    private function secondaryAddress(int $memberId, string $email, string $status): void
    {
        $this->pdo->prepare(
            "INSERT INTO member_emails (member_id, email_encrypted, email_blind_index, status, source)
             VALUES (?, 'x', ?, ?, 'manual')"
        )->execute([$memberId, self::index($email), $status]);
    }
}
