<?php

declare(strict_types=1);

namespace Tests\Modules\Finance\Mail;

use Core\Badge\BadgeRepository;
use Core\Badge\BadgeService;
use Core\Badge\MemberBadgeRepository;
use Core\Import\MemberYearRepository;
use Core\Member\MemberAccountResolver;
use Core\Member\MemberEmailRepository;
use Core\Notification\NotificationService;
use Core\Security\EncryptionService;
use Core\Security\RoleResolver;
use Core\Security\UserAccountRepository;
use Modules\Finance\Mail\FinanceMailNotifier;
use Modules\Finance\Mail\FinanceMessageConsumer;
use Modules\Finance\Mail\MailPropositionVisibility;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Service\TreasurerScopeService;
use Core\Database\Connection;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Finance\FinanceTestHelper;

/**
 * The treasurers — badge holders this year with an account here — are
 * told of a receipt waiting for them, and told nothing personal. Each is
 * told only of the accounts « Courrier à trier » would show them (#2015).
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class FinanceMailNotifierTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private UserAccountRepository $accounts;
    private int $badgeId;
    private int $chiefFunctionId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        FinanceTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->accounts = new UserAccountRepository($this->pdo, $this->encryption);

        $this->pdo->prepare(
            'INSERT INTO scout_years (id, label, start_date, end_date, is_current)
             VALUES (?, ?, ?, ?, ?), (?, ?, ?, ?, ?)'
        )->execute([1, '2026-2027', '2026-09-01', '2027-08-31', 1, 2, '2025-2026', '2025-09-01', '2026-08-31', 0]);
        $this->pdo->prepare('INSERT INTO badges (name, is_default, is_active) VALUES (?, 1, 1)')
            ->execute([BadgeService::BADGE_TREASURER]);
        $this->badgeId = (int) $this->pdo->lastInsertId();

        $this->pdo->prepare('INSERT INTO age_branches (id, desk_code, label) VALUES (?, ?, ?), (?, ?, ?)')
            ->execute([1, 'LOU', 'Louveteaux', 2, 'ECL', 'Éclaireurs']);
        $this->pdo->prepare(
            'INSERT INTO sections (id, age_branch_id, desk_code, name) VALUES (?, ?, ?, ?), (?, ?, ?, ?)'
        )->execute([1, 1, 'LOU01', 'Louveteaux', 2, 2, 'ECL01', 'Éclaireurs']);
        $this->pdo->prepare('INSERT INTO functions (desk_code, label, role) VALUES (?, ?, ?)')
            ->execute(['CH', 'Chef', 'chief']);
        $this->chiefFunctionId = (int) $this->pdo->lastInsertId();
    }

    /**
     * A chef of $sectionId holding the treasurer badge in $scoutYearId, with
     * or without an account.
     */
    private function treasurer(
        string $email,
        bool $withAccount = true,
        int $scoutYearId = 1,
        int $sectionId = 1
    ): ?int {
        static $memberId = 0;
        $memberId++;

        $this->pdo->prepare('INSERT INTO members (id, desk_id) VALUES (?, ?)')->execute([$memberId, 'T-' . $memberId]);
        $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, email_blind_index, is_active)
             VALUES (?, ?, ?, ?, ?, 1)'
        )->execute([$memberId, $scoutYearId, 'x', 'y', $this->encryption->blindIndex(strtolower($email), 'email')]);
        $memberYearId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO member_badges (member_year_id, badge_id) VALUES (?, ?)')
            ->execute([$memberYearId, $this->badgeId]);
        $this->pdo->prepare('INSERT INTO member_functions (member_year_id, function_id, section_id) VALUES (?, ?, ?)')
            ->execute([$memberYearId, $this->chiefFunctionId, $sectionId]);

        return $withAccount ? $this->accounts->create($email)->id : null;
    }

    /** An active finance account; returns the business reference a proposition carries. */
    private function financeAccount(string $name, ?int $sectionId = null): string
    {
        $this->pdo->prepare(
            'INSERT INTO finance_accounts (name, account_type, section_id, status) VALUES (?, ?, ?, ?)'
        )->execute([$name, 'bank', $sectionId, 'active']);

        return FinanceMessageConsumer::referenceFor((int) $this->pdo->lastInsertId());
    }

    private function notifier(NotificationService $notifications): FinanceMailNotifier
    {
        return new FinanceMailNotifier(
            $notifications,
            $this->pdo,
            new BadgeRepository($this->pdo),
            new MemberBadgeRepository($this->pdo),
            $this->accounts,
            new MemberAccountResolver(
                new MemberYearRepository($this->pdo),
                new MemberEmailRepository($this->pdo, $this->encryption),
                $this->accounts
            ),
            new MailPropositionVisibility(
                new AccountRepository($this->pdo, $this->encryption),
                new TreasurerScopeService(Connection::withPdo($this->pdo), new BadgeRepository($this->pdo)),
                new RoleResolver(
                    new MemberYearRepository($this->pdo),
                    $this->encryption,
                    $this->pdo,
                    new MemberEmailRepository($this->pdo, $this->encryption)
                ),
                1
            ),
            1
        );
    }

    /**
     * Every dispatch, as account ids => the body they were sent; exactly
     * $dispatches of them.
     *
     * @return \ArrayObject<int, string>
     */
    private function recordDispatches(
        NotificationService&\PHPUnit\Framework\MockObject\MockObject $notifications,
        int $dispatches
    ): \ArrayObject {
        $sent = new \ArrayObject();
        $notifications->expects($this->exactly($dispatches))->method('dispatch')->willReturnCallback(
            static function (string $type, array $recipients, array $payload) use ($sent): void {
                foreach ($recipients as $recipient) {
                    $sent[$recipient['userAccountId']] = $payload['body'];
                }
            }
        );

        return $sent;
    }

    public function testThisYearsTreasurersWithAnAccountAreTold(): void
    {
        $unit = $this->financeAccount('Compte courant');
        $told = $this->treasurer('tresorier@unite.be');
        $this->treasurer('sans-compte@unite.be', withAccount: false);
        $this->treasurer('ancien@unite.be', scoutYearId: 2);

        $notifications = $this->createMock(NotificationService::class);
        $notifications->expects($this->once())->method('dispatch')->with(
            FinanceMailNotifier::TYPE_PROPOSITION,
            $this->callback(static fn(array $recipients): bool => array_column($recipients, 'userAccountId') === [$told]),
            $this->callback(static fn(array $payload): bool
                => str_contains($payload['body'], 'compte « Compte courant »') && $payload['url'] === '/finance/receipts')
        );

        $this->notifier($notifications)->proposed([$unit => 'Compte courant'], true);
    }

    /**
     * A treasurer is a member: the account of a confirmed secondary address
     * they sign in with is told too, once (#2015).
     */
    public function testEveryAccountOfATreasurerIsTold(): void
    {
        $unit = $this->financeAccount('Compte courant');
        $desk = $this->treasurer('tresorier@unite.be');
        $statement = $this->pdo->prepare('SELECT MAX(member_id) FROM member_years');
        $statement->execute();
        $memberId = (int) $statement->fetchColumn();
        (new MemberEmailRepository($this->pdo, $this->encryption))
            ->create($memberId, 'perso@unite.be', 'manual', 'valid', null, null);
        $personal = $this->accounts->create('perso@unite.be')->id;

        $notifications = $this->createMock(NotificationService::class);
        $notifications->expects($this->once())->method('dispatch')->with(
            FinanceMailNotifier::TYPE_PROPOSITION,
            $this->callback(static fn(array $recipients): bool
                => array_column($recipients, 'userAccountId') === [$desk, $personal]),
            $this->anything()
        );

        $this->notifier($notifications)->proposed([$unit => 'Compte courant'], true);
    }

    public function testSeveralAccountsAreAllNamed(): void
    {
        $cubs = $this->financeAccount('Louveteaux', 1);
        $this->treasurer('tresorier@unite.be');
        $notifications = $this->createMock(NotificationService::class);
        $notifications->expects($this->once())->method('dispatch')->with(
            $this->anything(),
            $this->anything(),
            $this->callback(static fn(array $payload): bool => str_contains($payload['body'], '« Louveteaux », « Compte inconnu »'))
        );

        $this->notifier($notifications)->proposed(
            [$cubs => 'Louveteaux', FinanceMessageConsumer::REFERENCE_UNKNOWN => 'Compte inconnu'],
            true
        );
    }

    /**
     * A section's account is that section's treasurers' business: the
     * treasurer of another section is not told of it — the receipts page
     * would not show it to them, nor let them confirm it (#2015).
     */
    public function testATreasurerIsToldOnlyOfTheAccountsTheyMaySee(): void
    {
        $cubs = $this->financeAccount('Louveteaux', 1);
        $scouts = $this->financeAccount('Éclaireurs', 2);
        $cubsTreasurer = $this->treasurer('louveteaux@unite.be', sectionId: 1);
        $scoutsTreasurer = $this->treasurer('eclaireurs@unite.be', sectionId: 2);

        $notifications = $this->createMock(NotificationService::class);
        // Two dispatches: each treasurer is named a different account.
        $sent = $this->recordDispatches($notifications, 2);

        $this->notifier($notifications)->proposed([$cubs => 'Louveteaux', $scouts => 'Éclaireurs'], true);

        self::assertSame([$cubsTreasurer, $scoutsTreasurer], array_keys($sent->getArrayCopy()));
        self::assertStringContainsString('compte « Louveteaux »', $sent[$cubsTreasurer]);
        self::assertStringNotContainsString('Éclaireurs', $sent[$cubsTreasurer]);
        self::assertStringContainsString('compte « Éclaireurs »', $sent[$scoutsTreasurer]);
        self::assertStringNotContainsString('Louveteaux', $sent[$scoutsTreasurer]);
    }

    public function testATreasurerWhoMaySeeNoneOfTheAccountsIsToldNothing(): void
    {
        $scouts = $this->financeAccount('Éclaireurs', 2);
        $this->treasurer('louveteaux@unite.be', sectionId: 1);

        $notifications = $this->createMock(NotificationService::class);
        $notifications->expects($this->never())->method('dispatch');

        $this->notifier($notifications)->proposed([$scouts => 'Éclaireurs'], true);
    }

    /** Issue #1121: a proposition about a message whose sender nobody vouched for says so. */
    public function testAPropositionAboutAnUnverifiedSenderSaysSo(): void
    {
        $unit = $this->financeAccount('Compte courant');
        $this->treasurer('tresorier@unite.be');
        $notifications = $this->createMock(NotificationService::class);
        $notifications->expects($this->once())->method('dispatch')->with(
            $this->anything(),
            $this->anything(),
            $this->callback(static fn(array $payload): bool
                => str_ends_with($payload['body'], FinanceMailNotifier::UNVERIFIED_SENDER))
        );

        $this->notifier($notifications)->proposed([$unit => 'Compte courant'], false);
    }

    public function testNoTreasurerOnTheSiteMeansNobodyIsTold(): void
    {
        $unit = $this->financeAccount('Compte courant');
        $this->treasurer('sans-compte@unite.be', withAccount: false);
        $notifications = $this->createMock(NotificationService::class);
        $notifications->expects($this->never())->method('dispatch');

        $this->notifier($notifications)->proposed([$unit => 'Compte courant'], true);
    }
}
